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

    /**
     * BUG-211 同族（2026-12-01 R98/R99）：provider 超时错误本地化
     * 「AI请求超时（已设置超时时间为 %d 秒）」，纯英文词表致分类落入 unknown
     * 不可重试——同渠道退避重试对超时类故障从未生效（ModelFailoverClassifier
     * 同病灶已修，本服务为重试内核侧同一词表漂移）。
     */
    public function testClassifyChineseTimeoutAndConnErrors(): void
    {
        foreach ([
            'AI请求超时（已设置超时时间为 480 秒）。这可能是因为：1) 网络连接较慢',
            'API调用失败（已重试3次）: AI请求超时（已设置超时时间为 480 秒）',
            '连接超时，请稍后重试',
        ] as $msg) {
            $this->assertSame(
                'timeout',
                $this->svc->classify(new \RuntimeException($msg)),
                '中文超时错误应分类为 timeout 可重试: ' . mb_substr($msg, 0, 30)
            );
        }
        foreach ([
            '连接失败: curl 7',
            '无法连接本机服务 127.0.0.1:3425',
        ] as $msg) {
            $this->assertSame(
                'network',
                $this->svc->classify(new \RuntimeException($msg)),
                '中文连接错误应分类为 network 可重试: ' . mb_substr($msg, 0, 30)
            );
        }
        // 反向护栏：中文参数/模型错不得被「超时/连接」词表误吞
        foreach ([
            '模型不存在',
            '请求参数错误',
            '上下文长度超出限制',
        ] as $msg) {
            $cat = $this->svc->classify(new \RuntimeException($msg));
            $this->assertNotSame('timeout', $cat, "不应误吞为 timeout: {$msg}");
            $this->assertNotSame('network', $cat, "不应误吞为 network: {$msg}");
        }
        // 分类契约闭环：timeout/network 均为可重试类别
        $this->assertTrue($this->svc->isRetryable('timeout'));
        $this->assertTrue($this->svc->isRetryable('network'));
    }

    public function testClassifyNonRetryable(): void
    {
        $this->assertSame('auth', $this->svc->classify(new \RuntimeException('401 unauthorized')));
        $this->assertSame('context_overflow', $this->svc->classify(new \RuntimeException('maximum context length exceeded')));
        $this->assertFalse($this->svc->isRetryable('auth'));
        $this->assertFalse($this->svc->isRetryable('context_overflow'));
        $this->assertTrue($this->svc->isRetryable('rate_limit'));
    }

    /**
     * BUG-216（2026-12-01 R106）：迭代上限耗尽是确定性配置缺陷——同参数
     * 重试结果不变，必须显式分类防落入 unknown 被 FlowRunner 节点级重试
     * 「网开一面」白烧 2 轮完整 30-迭代循环（72h 实证 23/59 次 retry）。
     */
    public function testClassifyIterationCapAsNonRetryable(): void
    {
        $msg = 'The AI tool loop exceeded the maximum iteration count. Please simplify the role skills or prompt.';
        $this->assertSame('iteration_cap', $this->svc->classify(new \RuntimeException($msg)));
        $this->assertFalse($this->svc->isRetryable('iteration_cap'), 'iteration_cap 不可重试——确定性失败');
        // 反向护栏：普通 unknown 错误不得被误吞为 iteration_cap
        $cat = $this->svc->classify(new \RuntimeException('some random upstream weirdness'));
        $this->assertNotSame('iteration_cap', $cat);
    }

    /**
     * BUG-215 同族（2026-12-01 R106）：协作停止是控制流不是瞬时故障——
     * 绝不参与重试决策，原样穿透不降级为 RuntimeException 包装。
     */
    public function testCooperativeStopPassesThroughWithoutRetry(): void
    {
        $calls = 0;
        $stopEx = new \Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException();
        try {
            $this->svc->execute(
                function () use (&$calls, $stopEx) {
                    $calls++;
                    throw $stopEx;
                },
                null,
                4,
                function () {
                }
            );
            $this->fail('should throw');
        } catch (\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $e) {
            $this->assertSame(1, $calls, '协作停止绝不重试——一次即穿透');
            $this->assertSame($stopEx, $e, '原样穿透不得包装');
        }
        // Task 变体同口径
        $calls2 = 0;
        try {
            $this->svc->execute(
                function () use (&$calls2) {
                    $calls2++;
                    throw new \Weline\Framework\Runtime\Resumable\TaskStopRequestedException('task-x', 'test');
                },
                null,
                4,
                function () {
                }
            );
            $this->fail('should throw');
        } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException) {
            $this->assertSame(1, $calls2);
        }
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

    /**
     * BUG-234（2026-12-01 R124）+ BUG-254（2026-12-01 R147）：empty_budget
     * （推理烧干 max_tokens 零正文）与 empty_success（渠道假完成）双双独立
     * 分型且均不可同参重试——前者 70s/次概率彩票，后者 R147 实证 24h 烧
     * 1.31M tokens/141 次、同节点连环空是常态（「渠道轮换自愈窗口」证伪），
     * 两者出路都在上层 failover 级联换模型而非同参续注。
     */
    public function testEmptyBudgetIsNotRetryableAndDistinctFromEmptySuccess(): void
    {
        $budgetMsg = 'empty_budget: provider returned HTTP success with empty content and zero tool calls'
            . ' (model: grok/grok-4.7, finish=length, reasoning_len=3210, max_tokens=4096)';
        $cat = $this->svc->classify(new \RuntimeException($budgetMsg));
        $this->assertSame(TurnResilienceService::ERR_EMPTY_BUDGET, $cat, '预算烧干型必须独立分型');
        $this->assertFalse($this->svc->isRetryable($cat), '预算烧干型同参重试禁止（每注 70s+全尺寸 prompt）');

        $fakeMsg = 'empty_success: provider returned HTTP success with empty content and zero tool calls'
            . ' (model: auto/free, finish=stop, reasoning_len=0, max_tokens=4096)';
        $cat2 = $this->svc->classify(new \RuntimeException($fakeMsg));
        $this->assertSame(TurnResilienceService::ERR_EMPTY_SUCCESS, $cat2, 'R147：假完成独立分型不再混 overloaded');
        $this->assertFalse($this->svc->isRetryable($cat2), 'R147：同参重试经济学实证否定——直接走 failover 级联');

        // empty_budget 不得被 empty_success 子串抢先误吞（分类顺序契约）
        $this->assertNotSame(TurnResilienceService::ERR_EMPTY_SUCCESS, $cat);
        // ERR_OVERLOADED 本真语义保留：529/503 真过载仍退避重试
        $this->assertSame(TurnResilienceService::ERR_OVERLOADED, $this->svc->classify(new \RuntimeException('overloaded', 529)));
        $this->assertTrue($this->svc->isRetryable(TurnResilienceService::ERR_OVERLOADED), '真过载仍退避重试');
    }

    /**
     * BUG-254 保险网：execute() 内裸 RuntimeException 携带 empty_success/
     * empty_budget/iteration_cap 标记串时统一重抛为分类异常（code 2001/2002/2003），
     * 防未经 classify 的路径落入 unknown 桶污染重试决策与监控归因。
     */
    public function testExecuteWrapsRawMarkerExceptions(): void
    {
        foreach ([
            ['empty_success: provider returned HTTP success with empty content', 2003, 'empty_success'],
            ['empty_budget: provider returned HTTP success with empty content', 2001, 'empty_budget'],
            ['The AI tool loop exceeded the maximum iteration count.', 2002, 'iteration_cap'],
        ] as [$msg, $expectCode, $label]) {
            $calls = 0;
            try {
                $this->svc->execute(
                    function () use (&$calls, $msg) {
                        $calls++;
                        throw new \RuntimeException($msg);
                    },
                    null,
                    4,
                    function () {
                    }
                );
                $this->fail('should throw: ' . $label);
            } catch (\RuntimeException $e) {
                $this->assertSame($expectCode, $e->getCode(), $label . ' 裸异常应被包装为分类异常');
                $this->assertSame(1, $calls, $label . ' 分类异常不可重试——一次即抛');
            }
        }
        // 反向护栏：普通 RuntimeException 不得被误包装
        $calls = 0;
        try {
            $this->svc->execute(
                function () use (&$calls) {
                    $calls++;
                    throw new \RuntimeException('some random upstream weirdness');
                },
                null,
                2,
                function () {
                }
            );
            $this->fail('should throw');
        } catch (\RuntimeException $e) {
            $this->assertSame(0, $e->getCode(), 'unknown 裸异常不得被包装分类码');
        }
    }
}
