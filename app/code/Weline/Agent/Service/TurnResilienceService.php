<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * 回合韧性服务（P0.1 · 对标 Claude Code 重试内核）
 *
 * 职责：LLM 调用的分类重试 + 指数退避 + Retry-After 尊重 + 事件可观测。
 * 不做的事：故障级联换模型（调用方既有逻辑保留，本服务重试耗尽后再走级联）。
 *
 * 错误分类：
 * - 可重试：rate_limit(429) / overloaded(529/503) / server(5xx) / network / timeout
 * - 不可重试：auth(401/403) / invalid_request(400/422) / context_overflow —— 直接抛给上层
 *
 * 退避：0.5s→1s→2s→4s（封顶 8s）±25% 抖动，默认最多 4 次尝试（含首试）；
 * 响应携带 Retry-After 时以其为准（封顶 30s 防供应商恶意长眠）。
 */
class TurnResilienceService
{
    public const ERR_RATE_LIMIT = 'rate_limit';
    public const ERR_OVERLOADED = 'overloaded';
    public const ERR_SERVER = 'server';
    public const ERR_NETWORK = 'network';
    public const ERR_TIMEOUT = 'timeout';
    public const ERR_AUTH = 'auth';
    public const ERR_INVALID = 'invalid_request';
    public const ERR_CONTEXT_OVERFLOW = 'context_overflow';
    // 迭代上限耗尽（BUG-216）：确定性配置缺陷——提示词/技能面导致回合在
    // max_iterations 内收不了尾，同参数重试 N 万次结果不变。必须显式分类
    // 防落入 unknown：FlowRunner 节点级重试对 unknown 网开一面（渠道杂错
    // 值得再试），iteration-cap 混进去后节点白烧 2 轮完整 30-迭代循环
    // （72h 实证 23/59 次 flow_node_retry 是本类，单案 flow49 节点三连烧穿）。
    public const ERR_ITERATION_CAP = 'iteration_cap';
    // 推理预算烧干型空响应（BUG-234，2026-12-01 R124）：推理模型 CoT+正文共享
    // max_tokens 预算，长推理烧干后零正文收场（finish=length/reasoning_len>0）。
    // 与 iteration_cap 同为「同参重试无果」的确定性失败但病灶不同源——独立类别
    // 防监控归因混淆；不可重试（参数不变推理长度随机性彩票不值得 70s 一注），
    // 出路在上层 failover 级联换模型/后续推理预算治理。
    public const ERR_EMPTY_BUDGET = 'empty_budget';
    // 假完成型空响应（BUG-254，2026-12-01 R147）：上游 200 但 content 空且零
    // tool_calls。原按 overloaded 走同渠道退避重试——R147 实证否定：24h 账
    // empty_success 141 次烧 1.31M tokens，同节点连环空是常态（汉服生产线
    // run130-n1 单节点 117 次连环空烧 1.08M），同参重试的「渠道轮换自愈窗口」
    // 实为概率彩票（p50 73s/注 均摊 9k prompt）；failover 第一跳换模型才有
    // 「换上游路由」的信息量。不可重试，直接抛给上层 failover 级联。
    // 注意 ERR_OVERLOADED 本真语义保留（529/503 真过载仍退避重试）。
    public const ERR_EMPTY_SUCCESS = 'empty_success';
    public const ERR_UNKNOWN = 'unknown';

    /** 可重试类别 */
    private const RETRYABLE = [
        self::ERR_RATE_LIMIT,
        self::ERR_OVERLOADED,
        self::ERR_SERVER,
        self::ERR_NETWORK,
        self::ERR_TIMEOUT,
    ];

    /**
     * 错误分类：从异常消息/状态码提取类别。
     * 判定顺序有讲究——context_overflow 优先于 invalid（413/400 都可能报长度）；
     * rate_limit/overloaded 优先于 server（429/529 数字含在 5xx 段附近但语义不同）。
     */
    public function classify(\Throwable $e): string
    {
        $msg = strtolower((string)$e->getMessage());
        $code = (int)$e->getCode();

        // 迭代上限耗尽最先判（BUG-216）：消息含 "maximum iteration count"——
        // 若放后判会被下方 'invalid' 无关词面抢先的风险为零，但显式置顶语义最清：
        // 确定性失败不归任何瞬时故障桶
        if (str_contains($msg, 'maximum iteration') || str_contains($msg, 'iteration count')
            || str_contains($msg, 'max_iterations') || str_contains($msg, 'iteration_cap')) {
            return self::ERR_ITERATION_CAP;
        }
        // context overflow：窗口打满——不可重试，上层应走压缩路径
        if (str_contains($msg, 'context length') || str_contains($msg, 'context window')
            || str_contains($msg, 'maximum context') || str_contains($msg, 'too many tokens')
            || str_contains($msg, 'context_overflow') || str_contains($msg, 'prompt is too long')) {
            return self::ERR_CONTEXT_OVERFLOW;
        }
        if ($code === 429 || str_contains($msg, '429') || str_contains($msg, 'rate limit')
            || str_contains($msg, 'rate_limit') || str_contains($msg, 'too many requests')
            || str_contains($msg, 'usage limit') || str_contains($msg, 'quota')) {
            return self::ERR_RATE_LIMIT;
        }
        if ($code === 529 || str_contains($msg, 'overloaded') || str_contains($msg, '529')) {
            return self::ERR_OVERLOADED;
        }
        if ($code === 401 || $code === 403 || str_contains($msg, '401') || str_contains($msg, 'unauthorized')
            || str_contains($msg, 'invalid api key') || str_contains($msg, 'authentication')) {
            return self::ERR_AUTH;
        }
        if ($code >= 500 && $code < 600) {
            return self::ERR_SERVER;
        }
        if (str_contains($msg, '500') || str_contains($msg, '502') || str_contains($msg, '503')
            || str_contains($msg, '504') || str_contains($msg, 'internal server error')
            || str_contains($msg, 'bad gateway') || str_contains($msg, 'service unavailable')
            || str_contains($msg, 'gateway timeout')) {
            return self::ERR_SERVER;
        }
        // BUG-18（2026-11-28 立法）：上游网关渠道层故障（magpie「did not stream」
        // 包装上游流式中断）按 timeout 类可重试——同渠道退避重试给上游轮换留
        // 自愈窗口；重试耗尽后上层 ModelFailoverClassifier 亦判可 failover 换模型
        if (str_contains($msg, 'did not stream') || str_contains($msg, 'unexpected reply')) {
            return self::ERR_TIMEOUT;
        }
        // BUG-234（2026-12-01 R124 立法）：预算烧干型空响应先于假完成型判定——
        // 推理模型 CoT 烧干 max_tokens 后零正文（finish=length/reasoning_len>0 签名），
        // 同参重试是概率彩票且每注 70s+数万 prompt 推理重烧（sess2667 实证 retry
        // 行原样重烧 8479/9723/10689 prompt）。不可重试，直接抛给上层 failover
        // 级联——换模型（尤其换非推理模型）才是有效出路
        if (str_contains($msg, 'empty_budget')) {
            return self::ERR_EMPTY_BUDGET;
        }
        // 空成功（BUG-254，2026-12-01 R147 修章）：上游 200 但 content 空且零
        // tool_calls——免费渠道路由的 endemic 假完成。旧制按 overloaded 同参重试，
        // R147 实证否定（类注释 ERR_EMPTY_SUCCESS）：独立类别，不加入 RETRYABLE，
        // 由上层 failover 级联直接换模型——第一跳信息量远超同参第三注
        if (str_contains($msg, 'empty_success') || str_contains($msg, 'empty success')) {
            return self::ERR_EMPTY_SUCCESS;
        }
        if (str_contains($msg, 'timeout') || str_contains($msg, 'timed out') || str_contains($msg, 'deadline')
            // BUG-211 同族（2026-12-01 R97）：provider 超时错误本地化「AI请求超时
            // （已设置超时时间为 %d 秒）」——纯英文词表致分类落入 unknown 不可重试，
            // 同渠道退避重试对超时类故障同样从未生效。「超时」覆盖请求/连接/执行全族
            || str_contains($msg, '超时')) {
            return self::ERR_TIMEOUT;
        }
        if (str_contains($msg, 'curl') || str_contains($msg, 'connection') || str_contains($msg, 'network')
            || str_contains($msg, 'dns') || str_contains($msg, 'ssl') || str_contains($msg, 'reset by peer')
            || str_contains($msg, 'could not resolve') || str_contains($msg, 'eof')
            // BUG-211 同族：LocalProviderDiscovery 等连接层中文错误「连接失败/无法连接」
            || str_contains($msg, '连接失败') || str_contains($msg, '无法连接')) {
            return self::ERR_NETWORK;
        }
        if ($code === 400 || $code === 422 || str_contains($msg, '400') || str_contains($msg, 'invalid')) {
            return self::ERR_INVALID;
        }
        return self::ERR_UNKNOWN;
    }

    public function isRetryable(string $category): bool
    {
        return in_array($category, self::RETRYABLE, true);
    }

    /** 从异常消息提取 Retry-After 秒数（供应商常放正文），无则 null */
    public function extractRetryAfter(\Throwable $e): ?float
    {
        $msg = (string)$e->getMessage();
        if (preg_match('/retry[- ]after[:\s]+(\d+(?:\.\d+)?)/i', $msg, $m)) {
            return min(30.0, (float)$m[1]);
        }
        return null;
    }

    /** 退避秒数：0.5/1/2/4 封顶 8s ±25% 抖动；Retry-After 优先（封顶 30s） */
    public function backoffSeconds(int $attempt, ?float $retryAfter = null): float
    {
        if ($retryAfter !== null && $retryAfter > 0) {
            return min(30.0, $retryAfter);
        }
        $base = min(8.0, 0.5 * (2 ** ($attempt - 1)));
        $jitter = $base * 0.25 * (mt_rand(-100, 100) / 100);
        return max(0.1, $base + $jitter);
    }

    /**
     * 分类重试执行器。
     *
     * @param callable $fn        业务调用（无参，抛异常视为失败）
     * @param callable $onRetry   重试事件回调 function(int $attempt, string $category, float $sleepSec, \Throwable $e)
     * @param int      $maxAttempts 最大尝试次数（含首试），默认 4
     * @param callable $sleeper   睡眠实现（测试可注入假睡眠）；生产 usleep
     * @return mixed 业务返回值
     * @throws \Throwable 重试耗尽或不可重试时抛最后一次异常
     */
    public function execute(callable $fn, ?callable $onRetry = null, int $maxAttempts = 4, ?callable $sleeper = null): mixed
    {
        $sleeper ??= static function (float $sec): void {
            \Weline\Framework\Runtime\SchedulerSystem::usleep((int)round($sec * 1_000_000));
        };
        $maxAttempts = max(1, min(8, $maxAttempts));
        $last = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $fn();
            } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $stopEx) {
                // BUG-215 同族（2026-12-01 R106）：协作停止是控制流不是瞬时故障——
                // 落入通用 catch 会被 classify 判成 unknown 而 unknown 不在 RETRYABLE
                // 倒也无妨（仍原样抛），但显式穿透语义最清：停止绝不参与重试决策，
                // 未来 RETRYABLE 面扩到 unknown 时这里不会跟着腐蚀。
                throw $stopEx;
            } catch (\Throwable $e) {
                // 保险网（BUG-254 R147）：裸 RuntimeException 携带分类标记串但未经
                // classify 预归类的路径（防御性——正常路径 thrower 已带归类），
                // 在此统一重抛为分类异常防落入 unknown 桶污染重试决策与监控归因
                if ($e instanceof \RuntimeException
                    && !in_array($e->getCode(), [2001, 2002, 2003], true)) {
                    $cat = $this->classify($e);
                    $wrapped = null;
                    if ($cat === self::ERR_EMPTY_SUCCESS) {
                        $wrapped = new \Weline\Agent\Exception\EmptySuccessRuntimeException($e->getMessage(), 2003, $e);
                    } elseif ($cat === self::ERR_EMPTY_BUDGET) {
                        $wrapped = new \Weline\Agent\Exception\EmptyBudgetRuntimeException($e->getMessage(), 2001, $e);
                    } elseif ($cat === self::ERR_ITERATION_CAP) {
                        $wrapped = new \Weline\Agent\Exception\IterationCapRuntimeException($e->getMessage(), 2002, $e);
                    }
                    if ($wrapped !== null) {
                        // BUG-145 同族护账：原异常 realUsage（200 响应真实 token 账）
                        // 必须随迁包装——否则 empty 类失败的真实烧费记账静默丢失
                        if (is_array($e->realUsage ?? null)) {
                            $wrapped->realUsage = $e->realUsage;
                        }
                        throw $wrapped;
                    }
                }
                $last = $e;
                $category = $this->classify($e);
                if (!$this->isRetryable($category) || $attempt >= $maxAttempts) {
                    throw $e;
                }
                $sleep = $this->backoffSeconds($attempt, $this->extractRetryAfter($e));
                if ($onRetry !== null) {
                    try {
                        $onRetry($attempt, $category, $sleep, $e);
                    } catch (\Throwable) {
                        // 事件回调失败不阻断重试
                    }
                }
                $sleeper($sleep);
            }
        }
        throw $last ?? new \RuntimeException('resilience executor exhausted');
    }
}
