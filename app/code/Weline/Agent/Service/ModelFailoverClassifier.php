<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Ai\Exception\AiBillingException;

/**
 * 模型调用故障分类（OPS server.py _QUOTA_HINTS/_CONN_HINTS/_CTX_OVER_HINTS 对齐）。
 *
 * 用途：压缩摘要降级链（SessionOpsService::compact）与后续回合级兜底共用。
 * - failoverEligible：额度/计费 或 连接/超时/5xx 类 → 值得换一个模型重试；
 * - ctxOverflow：上下文超限类 → 触发 need_big_model 指引，但不触发降级重试
 *   （更小模型只会更装不下）；
 * - quota：纯额度/计费类（含 AiBillingException 全部 code，PROVIDER_UNAVAILABLE
 *   在框架归连接类故障，同样值得换模型）。
 */
class ModelFailoverClassifier
{
    /** 额度/计费类错误（OPS _QUOTA_HINTS 对齐） */
    public static function isQuotaError(\Throwable $e): bool
    {
        if ($e instanceof AiBillingException) {
            return true;
        }
        $m = mb_strtolower($e->getMessage());
        foreach ([
            'quota', 'insufficient', 'billing', 'credit', '余额', '额度',
            '429', 'rate limit', 'rate_limit', 'rate-limit',
            'usage limit', 'limit reached', 'limit exceeded',
        ] as $h) {
            if (str_contains($m, $h)) {
                return true;
            }
        }
        return false;
    }

    /** 额度/连接类故障可降级（OPS _failover_eligible 对齐） */
    public static function isFailoverEligible(\Throwable $e): bool
    {
        if (self::isQuotaError($e)) {
            return true;
        }
        $m = mb_strtolower($e->getMessage());
        foreach ([
            '连不上', 'timeout', 'timed out', 'http 5',
            'failed to connect', 'connection refused',
            // BUG-211（2026-12-01 R97）：中文界面下 OpenAiProvider/AnthropicProvider
            // 超时错误全程本地化（「AI请求超时（已设置超时时间为 %d 秒）」），
            // 英文词表 'timeout' 永远匹配不上——超时类故障 failover 级联从未生效，
            // 完工汇报等长回合 480s 超时直接判死（72h 失败聚类 4/10 实证）。
            // '超时' 同时覆盖「请求超时」「连接超时」「执行超时」全族；
            // '连接失败'/'无法连接' 覆盖 LocalProviderDiscovery 等连接层中文错误。
            '超时', '连接失败', '无法连接',
            // BUG-18（2026-11-28 立法）：magpie 网关上游渠道层故障特征——
            // 「ZCode did not stream」是网关对上游流式中断的包装，同渠道重试
            // 无意义，换模型（换上游路由）是唯一出路
            'did not stream', 'unexpected reply',
            // 空成功（run#75 立法）：200 但零输出零工具调用——免费渠道路由假完成，
            // 换上游路由（换模型）比同渠道死磕有意义
            'empty_success', 'empty success',
            // BUG-359（2026-12-04）：字节静默死刑——HTTP 200 保活但字节流死亡
            // （grok-4.7 实证 40.9s 零字节空烧），CurlStreamPump/executeStreamCurl
            // 静默超阈落账 'empty_stream_idle' 前缀。与 empty_success 同族语义：
            // 上游连接活性≠内容活性，换上游是正确响应而非同渠道死等
            'empty_stream_idle',
            // BUG-234（2026-12-01 R124）：预算烧干型空响应（推理模型 CoT 烧干
            // max_tokens 零正文）——本模型无救但 failover 换模型是核心出路
            // （链上非推理模型无此病灶），必须保有降级资格
            'empty_budget',
            // 认证失败（run#83 accept_report 立法）：deepseek key 无效 401
            // 「Authentication Fails」——auth 错对单模型是粘性故障（配错的 key 重试
            // 一万次不会自愈），但对链上其他模型无传染性：grok 配额烧穿级联到
            // deepseek 撞 401 后，继续烧剩余位置比直接判死有意义。熔断器记住
            // 该病模型后，后续所有迭代零探测跳过——本回合降级与跨回合记忆两全。
            'authentication', 'invalid api key', 'unauthorized', 'invalid_api_key',
            'incorrect api key', 'api key invalid', 'http 401', ' 401 ', '401 ',
            // BUG-300（2026-12-02 R181）：上游会话续签/拒签族——grok「couldn't renew
            // the sign-in」、workbuddy「refused this account's sign-in (401)」。
            // 与 auth 同语义：单上游粘性故障（会话过期重试不自愈）但不传染链上其他
            // 上游——sess2714 实证 glm 烧穿 failover 到 grok 撞 sign-in 后链上
            // ernie/lightning/ultra/auto-free 四个健康位置从未被走过（hop=1 即弃，
            // 6 例生产死亡全在此族）。归并到 auth 立法同族可降级。
            'sign-in', 'signin',
            // run#174-n5（2026-12-09）：路由组/模型码失效 404——「magpie knows no
            // model "agy-cli/gpt-oss-120b"」。组配置错配/模型下架是粘性单模型故障
            // （重试一万次同样的错），但对链上其他码零传染——判死等于把一个坏配置位
            // 升级成全节点死刑，必须级联到链上下一候选。
            'knows no model', 'not_found_error',
            // 2026-12-11 run#195/n1 实证：免费池模型下架，供应商回
            // 「Cline: {"error":"model not supported"} (HTTP 404)」——与上一族同语义
            // （单模型粘性故障、不传染链上其他候选），必须继续级联而不是判死整节点。
            'model not supported', 'model_not_supported', 'http 404',
        ] as $h) {
            if (str_contains($m, $h)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 显式链游标纯选择（run#166，2026-12-08）：返回链上「当前位置之后」第一个
     * 不在已试集、不在熔断集中的候选码。当前位置不在链上时从链首取（游标 -1）。
     * 纯函数无副作用——DB active/账户可行性门禁仍由 AgentEngine 逐候选过滤。
     *
     * @param string[] $chain        failover_model_codes 显式链
     * @param string[] $triedCodes   本轮已试过的模型码（含当前模型与门禁不过者）
     * @param string[] $brokenCodes  熔断中的模型码
     */
    public static function nextChainCandidate(array $chain, string $current, array $triedCodes, array $brokenCodes): ?string
    {
        $current = trim($current);
        $skip = [];
        foreach (array_merge($triedCodes, $brokenCodes) as $c) {
            $t = trim((string)$c);
            if ($t !== '') {
                $skip[$t] = true;
            }
        }
        $currentIdx = -1;
        foreach ($chain as $i => $cv) {
            if (trim((string)$cv) === $current) {
                $currentIdx = (int)$i;
                break;
            }
        }
        $len = count($chain);
        for ($i = $currentIdx + 1; $i < $len; $i++) {
            $cand = trim((string)$chain[$i]);
            if ($cand === '' || $cand === $current || isset($skip[$cand])) {
                continue;
            }
            return $cand;
        }
        return null;
    }

    /** 上下文超限类错误（OPS _CTX_OVER_HINTS 对齐）：不降级，指引换大模型 */
    public static function isCtxOverflow(\Throwable $e): bool
    {
        $m = mb_strtolower($e->getMessage());
        foreach ([
            'context length', 'context_length', 'maximum context', 'too many tokens',
            'token limit', 'exceeds the context', 'context window',
            'prompt is too long', 'prompt too long', 'reduce the length',
            // 2026-12-24 实测：pollinations 免费接口对超长提示词回 HTTP 413
            // 「Prompt too long for the free Classic API」——与上下文超限同语义，
            // 继续向更小模型降级只会重复失败。
            'http 413',
            '上下文长度', '超出上下文',
        ] as $h) {
            if (str_contains($m, $h)) {
                return true;
            }
        }
        return false;
    }
}
