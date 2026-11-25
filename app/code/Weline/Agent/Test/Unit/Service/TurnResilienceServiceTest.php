<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\TurnResilienceService;

class TurnResilienceServiceTest extends TestCase
{
    private TurnResilienceService $svc;

    protected function setUp(): void
    {
        $this->svc = new TurnResilienceService();
    }

    public function testClassifyRateLimit(): void
    {
        $this->assertSame('rate_limit', $this->svc->classify(new \RuntimeException('HTTP 429 too many requests')));
        $this->assertSame('rate_limit', $this->svc->classify(new \RuntimeException('Cline usage limit exceeded')));
    }

    public function testClassifyServerAndNetwork(): void
    {
        $this->assertSame('server', $this->svc->classify(new \RuntimeException('502 bad gateway')));
        $this->assertSame('server', $this->svc->classify(new \RuntimeException('x', 503)));
        $this->assertSame('network', $this->svc->classify(new \RuntimeException('cURL error 6: could not resolve host')));
        $this->assertSame('timeout', $this->svc->classify(new \RuntimeException('Operation timed out')));
    }

    public function testClassifyNonRetryable(): void
    {
        $this->assertSame('auth', $this->svc->classify(new \RuntimeException('401 unauthorized')));
        $this->assertSame('context_overflow', $this->svc->classify(new \RuntimeException('maximum context length exceeded')));
        $this->assertFalse($this->svc->isRetryable('auth'));
        $this->assertFalse($this->svc->isRetryable('context_overflow'));
        $this->assertTrue($this->svc->isRetryable('rate_limit'));
    }

    public function testRetryExhaustionThenThrow(): void
    {
        $calls = 0;
        $retries = [];
        $sleepLog = [];
        try {
            $this->svc->execute(
                function () use (&$calls) {
                    $calls++;
                    throw new \RuntimeException('HTTP 429 rate limit');
                },
                function ($a, $c, $s) use (&$retries) {
                    $retries[] = [$a, $c];
                },
                3,
                function ($sec) use (&$sleepLog) {
                    $sleepLog[] = $sec;
                }
            );
            $this->fail('should throw');
        } catch (\RuntimeException $e) {
            $this->assertSame(3, $calls);
            $this->assertCount(2, $retries);
            $this->assertSame('rate_limit', $retries[0][1]);
            $this->assertCount(2, $sleepLog);
        }
    }

    public function testSuccessOnSecondAttempt(): void
    {
        $calls = 0;
        $r = $this->svc->execute(
            function () use (&$calls) {
                $calls++;
                if ($calls < 2) {
                    throw new \RuntimeException('503 service unavailable');
                }
                return 'ok';
            },
            null,
            4,
            function () {
            }
        );
        $this->assertSame('ok', $r);
        $this->assertSame(2, $calls);
    }

    public function testNonRetryableThrowsImmediately(): void
    {
        $calls = 0;
        try {
            $this->svc->execute(
                function () use (&$calls) {
                    $calls++;
                    throw new \RuntimeException('401 unauthorized');
                },
                null,
                4,
                function () {
                }
            );
            $this->fail('should throw');
        } catch (\RuntimeException) {
            $this->assertSame(1, $calls);
        }
    }

    public function testRetryAfterRespected(): void
    {
        $e = new \RuntimeException('HTTP 429 retry-after: 12');
        $this->assertSame(12.0, $this->svc->extractRetryAfter($e));
        // 封顶 30s
        $e2 = new \RuntimeException('retry-after: 999');
        $this->assertSame(30.0, $this->svc->extractRetryAfter($e2));
        $this->assertSame(12.0, $this->svc->backoffSeconds(1, 12.0));
    }

    public function testBackoffMonotonicWithCap(): void
    {
        // 无 jitter 干扰验证趋势：多次采样中位数递增且封顶 8
        $b1 = [];
        $b3 = [];
        for ($i = 0; $i < 30; $i++) {
            $b1[] = $this->svc->backoffSeconds(1);
            $b3[] = $this->svc->backoffSeconds(3);
        }
        sort($b1);
        sort($b3);
        $this->assertLessThan($b3[15], $b1[15]);
        $this->assertLessThanOrEqual(8.0 * 1.25, max($b3));
    }
}
