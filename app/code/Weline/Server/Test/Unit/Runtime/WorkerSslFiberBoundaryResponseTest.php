<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\ResponseTerminateException;
use Weline\Framework\Runtime\RequestExitException;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\WorkerResponseMemoryGuard;

require_once __DIR__ . '/../../../../Server/bin/worker_runtime_common.php';

/**
 * worker_ssl.php 请求 Fiber 终止边界响应解析测试。
 *
 * 缺陷：worker_ssl.php 三处 isTerminated 收尾均 catch (\Throwable) {} 把 getReturn() 异常吞成 ''，
 * 既把 \Error（如运行中类版本混跑触发 undefined method）当成默认 200 继续写回，
 * 又漏掉 worker.php 已有的 204（RequestExitException）/ 500 + request_fiber_boundary_failure 排水隔离。
 */
final class WorkerSslFiberBoundaryResponseTest extends TestCase
{
    protected function setUp(): void
    {
        WlsLogger::reset();
        WlsLogger::getInstance()->setStdoutEnabled(false)->setFileEnabled(false);
        $this->drainPendingGuardReason();
    }

    protected function tearDown(): void
    {
        $this->drainPendingGuardReason();
        WlsLogger::reset();
    }

    public function testNormalFiberReturnIsPassedThroughUnchanged(): void
    {
        [$fiber, $failure] = $this->startTerminatingFiber(static fn (): string => "HTTP/1.1 201 Created\r\nContent-Length: 0\r\n\r\n");
        $response = wlsResolveTerminatedFiberResponse($fiber, $failure);

        self::assertStringStartsWith('HTTP/1.1 201 Created', $response);
        self::assertFalse(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest(), '正常返回不得触发 Worker 排水');
    }

    public function testRequestExitExceptionMapsToExplicit204CloseWithoutDrainingWorker(): void
    {
        [$fiber, $failure] = $this->startTerminatingFiber(static function (): string {
            throw new RequestExitException(0);
        });
        $response = wlsResolveTerminatedFiberResponse($fiber, $failure);

        self::assertStringStartsWith('HTTP/1.1 204 No Content', $response);
        self::assertTrue(
            WorkerResponseMemoryGuard::responseRequestsConnectionClose($response),
            'RequestExitException 语义为关闭当前连接，响应必须带 Connection: close',
        );
        self::assertFalse(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest(), '正常请求退出控制流不得退役整个 Worker');
    }

    public function testResponseTerminateExceptionPreservesItsOwnHttpResponseViaRecordedMap(): void
    {
        $terminate = new ResponseTerminateException(302, 'found-body', ['Location' => 'https://example.test/next']);
        [$fiber, $failure] = $this->startTerminatingFiber(static function () use ($terminate): string {
            throw $terminate;
        });
        // 模拟 activeFibers 路径：onResumeFailure / 闭包 catch 先登记原异常，收尾只传 Fiber 对象。
        wlsRecordFiberBoundaryFailure($fiber, $failure);
        $response = wlsResolveTerminatedFiberResponse($fiber);

        self::assertStringStartsWith('HTTP/1.1 302', $response);
        self::assertStringContainsString('Location: https://example.test/next', $response);
        self::assertFalse(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest(), 'ResponseTerminateException 是合法控制流，不应退役 Worker');
    }

    public function testUncaughtErrorReturnsExplicit500CloseAndRequestsWorkerDrain(): void
    {
        [$fiber, $failure] = $this->startTerminatingFiber(static function (): string {
            throw new \Error('Call to undefined method Weline\\Framework\\App\\Env::stateScope()');
        });
        $response = wlsResolveTerminatedFiberResponse($fiber, $failure);

        self::assertNotSame('', $response, 'Fiber 边界异常绝不能解析为空响应串');
        self::assertStringStartsWith('HTTP/1.1 500 Internal Server Error', $response);
        self::assertTrue(WorkerResponseMemoryGuard::responseRequestsConnectionClose($response));
        self::assertTrue(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest(), '未捕获 \Error 后请求上下文不可信，必须请求响应后排水隔离 Worker');
        self::assertSame('request_fiber_boundary_failure', WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
    }

    public function testUnrecordedFiberErrorFromGetReturnStillDegradesTo500AndDrain(): void
    {
        [$fiber] = $this->startTerminatingFiber(static function (): string {
            throw new \Error('unrecorded boundary error');
        });
        // PHP getReturn() 对已抛异常终止的 Fiber 只抛 FiberError；即便漏登记也绝不能回空串 200。
        $response = wlsResolveTerminatedFiberResponse($fiber, null);

        self::assertStringStartsWith('HTTP/1.1 500 Internal Server Error', $response);
        self::assertTrue(WorkerResponseMemoryGuard::responseRequestsConnectionClose($response));
        self::assertSame('request_fiber_boundary_failure', WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
    }

    public function testExceptionFromFiberFinallyCleanupOverridesReturnIntoExplicit500AndDrain(): void
    {
        [$fiber, $failure] = $this->startTerminatingFiber(static function (): string {
            try {
                return "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok";
            } finally {
                throw new \RuntimeException('wlsFiberRequestContextLeave failed');
            }
        });
        $response = wlsResolveTerminatedFiberResponse($fiber, $failure);

        self::assertStringStartsWith('HTTP/1.1 500 Internal Server Error', $response);
        self::assertSame('request_fiber_boundary_failure', WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
    }

    public function testWorkerSslHasNoSilentGetReturnCatchAndUsesSharedResolverAtAllThreeSites(): void
    {
        $source = (string)\file_get_contents(__DIR__ . '/../../../../Server/bin/worker_ssl.php');
        self::assertSame(
            0,
            \preg_match_all('/->getReturn\(\)[^}]*\}\s*catch\s*\(\\\\Throwable\)\s*\{\s*\}/', $source),
            'worker_ssl.php 不得残留把 getReturn() 异常静默吞成空串的 catch (\\Throwable) {}',
        );
        self::assertGreaterThanOrEqual(
            3,
            \substr_count($source, 'wlsResolveTerminatedFiberResponse('),
            'HTTP/3 立即终止、activeFibers 恢复终止、H1/H2 立即终止三处都必须走统一边界解析器',
        );
    }

    /** @return array{0:\Fiber, 1:\Throwable|null} */
    private function startTerminatingFiber(\Closure $body): array
    {
        $fiber = new \Fiber($body);
        $captured = null;
        try {
            $fiber->start();
        } catch (\Throwable $failure) {
            // 与 worker_ssl.php 一致：Fiber start 阶段抛出的原异常由外层捕获，再交给 isTerminated 收尾。
            $captured = $failure;
        }
        self::assertTrue($fiber->isTerminated(), '测试前提：Fiber 已终止');
        return [$fiber, $captured];
    }

    private function drainPendingGuardReason(): void
    {
        for ($i = 0; $i < 5 && WorkerResponseMemoryGuard::hasDrainAfterResponseRequest(); $i++) {
            WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        }
    }
}
