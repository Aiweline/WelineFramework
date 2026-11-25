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
        ] as $h) {
            if (str_contains($m, $h)) {
                return true;
            }
        }
        return false;
    }

    /** 上下文超限类错误（OPS _CTX_OVER_HINTS 对齐）：不降级，指引换大模型 */
    public static function isCtxOverflow(\Throwable $e): bool
    {
        $m = mb_strtolower($e->getMessage());
        foreach ([
            'context length', 'context_length', 'maximum context', 'too many tokens',
            'token limit', 'exceeds the context', 'context window',
            'prompt is too long', 'reduce the length',
            '上下文长度', '超出上下文',
        ] as $h) {
            if (str_contains($m, $h)) {
                return true;
            }
        }
        return false;
    }
}
