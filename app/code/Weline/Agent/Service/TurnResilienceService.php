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
        if (str_contains($msg, 'timeout') || str_contains($msg, 'timed out') || str_contains($msg, 'deadline')) {
            return self::ERR_TIMEOUT;
        }
        if (str_contains($msg, 'curl') || str_contains($msg, 'connection') || str_contains($msg, 'network')
            || str_contains($msg, 'dns') || str_contains($msg, 'ssl') || str_contains($msg, 'reset by peer')
            || str_contains($msg, 'could not resolve') || str_contains($msg, 'eof')) {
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
            usleep((int)round($sec * 1_000_000));
        };
        $maxAttempts = max(1, min(8, $maxAttempts));
        $last = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $fn();
            } catch (\Throwable $e) {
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
