<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\Server\Service\WorkerResponseMemoryGuard;

/**
 * 预热收尾堆释放契约（2026-12-13）：
 *
 * 协助预热在单个 HTTP 请求里跑完（整站 loc 清单十万级常驻 + 渲染 HTML 流），
 * 实测 Worker 峰值 ~900MB。常驻 Worker 请求结束不归还竞技场，若不主动退役会停在
 * 「准入拒绝带」对新请求回 503（2026-12-13 生产实测 2/4 worker 卡死、站点约 50% 503）。
 *
 * 契约：
 *  - 预热收尾（finally，成功/失败/中断）在持久运行时里申请 planned recycle，
 *    reason 必须是 memory_pressure_ 内存族前缀（Master 新优先接管，不掐在途兄弟请求）；
 *  - CLI 预热（非持久运行时）绝不写退役意向。
 */
final class WarmHeapReleaseContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 清掉同进程其它测试可能遗留的退役意向。
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
    }

    protected function tearDown(): void
    {
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        parent::tearDown();
    }

    public function testWarmFinallyRequestsPlannedRecycleInPersistentRuntime(): void
    {
        $ref = new \ReflectionMethod(FpcWarmAssistService::class, 'warm');
        $src = (string) \file_get_contents((string) $ref->getFileName());

        $warmBody = $this->methodBody($src, 'warm');
        self::assertStringContainsString('finally {', $warmBody, 'warm() 必须在 finally 中收尾（异常/中断也要恢复池与退役）');
        self::assertStringContainsString('$this->releaseWarmHeapInHostWorker()', $warmBody);

        $releaseBody = $this->methodBody($src, 'releaseWarmHeapInHostWorker');
        self::assertStringContainsString('Runtime::isPersistent()', $releaseBody, 'CLI 预热必须被持久运行时判定挡住');
        self::assertStringContainsString('requestDrainAfterResponse(', $releaseBody);
        self::assertStringContainsString("'memory_pressure_warm_release'", $releaseBody);
        self::assertStringContainsString('memory_pressure_', $releaseBody, 'reason 必须是内存类退役族前缀');
    }

    public function testCliWarmDoesNotRequestWorkerRecycle(): void
    {
        self::assertFalse(
            \Weline\Framework\Runtime\Runtime::isPersistent(),
            '本测试进程是 CLI（非 WLS），前提不成立则本用例无意义'
        );

        $service = new FpcWarmAssistService(BP);
        $method = new \ReflectionMethod($service, 'releaseWarmHeapInHostWorker');
        $method->invoke($service);

        self::assertFalse(
            WorkerResponseMemoryGuard::hasDrainAfterResponseRequest(),
            'CLI 进程没有 Worker 可退役，不得写入退役意向'
        );
    }

    private function methodBody(string $source, string $method): string
    {
        $pos = \strpos($source, 'function ' . $method . '(');
        self::assertNotFalse($pos, '方法未找到: ' . $method);
        $tail = \substr($source, (int) $pos);
        $next = \strpos($tail, "\n    /**", 1);
        $nextFn = \strpos($tail, "\n    private function ", 1);
        $nextPub = \strpos($tail, "\n    public function ", 1);
        $cuts = \array_filter([$next, $nextFn, $nextPub], static fn ($v): bool => \is_int($v) && $v > 0);

        return $cuts === [] ? $tail : \substr($tail, 0, \min($cuts));
    }
}
