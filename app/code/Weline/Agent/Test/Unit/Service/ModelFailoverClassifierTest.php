<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\ModelFailoverClassifier;
use Weline\Ai\Exception\AiBillingException;

final class ModelFailoverClassifierTest extends TestCase
{
    /* ---------- isQuotaError ---------- */

    public function testAiBillingExceptionIsQuota(): void
    {
        $this->assertTrue(ModelFailoverClassifier::isQuotaError(
            new AiBillingException('余额不足', AiBillingException::CODE_INSUFFICIENT_BALANCE)
        ));
        $this->assertTrue(ModelFailoverClassifier::isQuotaError(
            new AiBillingException('provider unavailable', AiBillingException::CODE_PROVIDER_UNAVAILABLE)
        ));
    }

    public function testQuotaHints(): void
    {
        foreach ([
            'Error 429: rate limit exceeded',
            'insufficient_quota for this key',
            'billing hard limit reached',
            'user quota exhausted',
            '账户余额不足，请充值',
            'API 额度不足',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isQuotaError(new \RuntimeException($msg)),
                "应判定为额度类: {$msg}"
            );
        }
    }

    public function testNonQuotaErrors(): void
    {
        foreach ([
            'Invalid API key provided',
            'model not found',
            'context length exceeded',
        ] as $msg) {
            $this->assertFalse(
                ModelFailoverClassifier::isQuotaError(new \RuntimeException($msg)),
                "不应判定为额度类: {$msg}"
            );
        }
    }

    /* ---------- isFailoverEligible ---------- */

    public function testConnErrorsEligible(): void
    {
        foreach ([
            'cURL error 28: Connection timed out',
            'HTTP 502 Bad Gateway',
            '连不上供应商',
            'Failed to connect to host',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
                "应判定可降级: {$msg}"
            );
        }
    }

    public function testParamErrorsNotEligible(): void
    {
        foreach ([
            'Invalid request: max_tokens too large',
            'model xyz does not exist',
            'context length exceeded',   // 上下文超限不走降级重试
        ] as $msg) {
            $this->assertFalse(
                ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
                "不应判定可降级: {$msg}"
            );
        }
    }

    /* ---------- isCtxOverflow ---------- */

    public function testCtxOverflowHints(): void
    {
        foreach ([
            'This model\'s maximum context length is 8192 tokens',
            'context_length_exceeded',
            'prompt is too long: 150000 tokens',
            'reduce the length of the messages',
            '输入超出上下文长度限制',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isCtxOverflow(new \RuntimeException($msg)),
                "应判定上下文超限: {$msg}"
            );
        }
    }

    public function testNonCtxOverflow(): void
    {
        foreach ([
            '429 rate limit',
            '余额不足',
            'Invalid API key',
        ] as $msg) {
            $this->assertFalse(
                ModelFailoverClassifier::isCtxOverflow(new \RuntimeException($msg)),
                "不应判定上下文超限: {$msg}"
            );
        }
    }
}
