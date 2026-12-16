<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Shared\Client;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Weline\Framework\Cache\Exception\AtomicWriteOutcomeUnknownException;
use Weline\Framework\Context;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\RequestExitException;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeInterface;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Runtime\WlsFiberContext;
use Weline\Server\Scheduler\FiberScheduler;
use Weline\Server\Session\Server\SessionProtocol;
use Weline\Server\Shared\Client\SharedStateClient;
use Weline\Server\Shared\Contract\ConnectionPoolInterface;
use Weline\Server\Shared\Contract\PooledConnectionInterface;

require_once BP . 'app/code/Weline/Server/bin/worker_runtime_common.php';

/**
 * RequestExitException is Worker control flow, never a shared-state transport
 * result. Converting it into a protocol failure (or a plain null) keeps the
 * request Fiber running; a caller that retries the shared-state call can then
 * re-suspend on every cancellation throw, so the Worker can never unwind the
 * Fiber and quarantines itself.
 */
final class SharedStateClientRequestExitTest extends TestCase
{
    protected function setUp(): void
    {
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        SchedulerSystem::disableScheduler();
        SchedulerSystem::disableIoWait();
        SchedulerSystem::setWaitDispatcher(null);
    }

    protected function tearDown(): void
    {
        SchedulerSystem::disableScheduler();
        SchedulerSystem::disableIoWait();
        SchedulerSystem::setWaitDispatcher(null);
        RequestContext::cleanup();
        Context::leave();
        Runtime::resetModeCache();
        parent::tearDown();
    }

    public function testCompareAndSetReadCancellationPropagatesAsRequestExit(): void
    {
        $conn = $this->createMock(PooledConnectionInterface::class);
        $conn->method('send')->willReturn(true);
        $conn->method('read')->willThrowException(new RequestExitException());

        $client = $this->createClientWithPool($this->poolReturning($conn));

        $this->expectException(RequestExitException::class);
        $client->request(SessionProtocol::CMD_COMPARE_SET, [
            'ns' => 'cache:fixture',
            'key' => 'key',
            'expected' => null,
            'val' => 'value',
        ]);
    }

    public function testReadCancellationPropagatesInsteadOfBecomingNull(): void
    {
        $conn = $this->createMock(PooledConnectionInterface::class);
        $conn->method('send')->willReturn(true);
        $conn->method('read')->willThrowException(new RequestExitException());

        $client = $this->createClientWithPool($this->poolReturning($conn));

        $this->expectException(RequestExitException::class);
        $client->request(SessionProtocol::CMD_GET, ['ns' => 'sess', 'key' => 'key']);
    }

    public function testSendCancellationPropagatesInsteadOfBecomingNull(): void
    {
        $conn = $this->createMock(PooledConnectionInterface::class);
        $conn->method('send')->willThrowException(new RequestExitException());

        $client = $this->createClientWithPool($this->poolReturning($conn));

        $this->expectException(RequestExitException::class);
        $client->request(SessionProtocol::CMD_GET, ['ns' => 'sess', 'key' => 'key']);
    }

    public function testCancellationUnwindsFiberThatRetriesTheSharedStateRead(): void
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$readStream, $writeStream] = $pair;

        $scheduler = new FiberScheduler();
        SchedulerSystem::enableScheduler();
        SchedulerSystem::enableIoWait();
        SchedulerSystem::setWaitDispatcher(
            static function (string $type, array $params) use ($scheduler): void {
                $fiber = $params['fiber'] ?? \Fiber::getCurrent();
                if (!$fiber instanceof \Fiber) {
                    return;
                }
                $stream = $params['stream'] ?? null;
                $timeout = (float) ($params['timeout'] ?? 1.0);
                if ($type === 'io_readable' && \is_resource($stream)) {
                    $scheduler->addReadableWaiter($fiber, $stream, $timeout);
                } elseif ($type === 'io_writable' && \is_resource($stream)) {
                    $scheduler->addWritableWaiter($fiber, $stream, $timeout);
                } else {
                    $scheduler->addYieldTimer($fiber);
                }
            }
        );

        $conn = $this->createMock(PooledConnectionInterface::class);
        $conn->method('send')->willReturn(true);
        $conn->method('read')->willReturnCallback(
            static function () use ($readStream): ?array {
                SchedulerSystem::awaitReadable($readStream, 30.0);
                return null;
            }
        );

        $client = $this->createClientWithPool($this->poolReturning($conn));
        $fiber = new \Fiber(static function () use ($client): void {
            Context::enter(new Context(['meta' => ['id' => 'request-exit-retry']]));
            try {
                // Best-effort shared-state caller: every protocol failure is
                // swallowed and the operation is retried.
                while (true) {
                    try {
                        $client->request(SessionProtocol::CMD_COMPARE_SET, [
                            'ns' => 'cache:fixture',
                            'key' => 'key',
                            'expected' => null,
                            'val' => 'value',
                        ]);
                    } catch (AtomicWriteOutcomeUnknownException) {
                    }
                }
            } finally {
                RequestContext::cleanup();
                Context::leave();
            }
        });

        self::assertNull($fiber->start());
        self::assertTrue($fiber->isSuspended());
        $snapshot = WlsFiberContext::captureForFiber($fiber);

        try {
            self::assertTrue(
                wlsUnwindRequestFiberForCancellation($fiber, $snapshot, 'unit_test_shared_state_retry')
            );
            self::assertTrue($fiber->isTerminated());
        } finally {
            \fclose($writeStream);
            if (\is_resource($readStream)) {
                \fclose($readStream);
            }
        }
    }

    private function poolReturning(PooledConnectionInterface $conn): ConnectionPoolInterface
    {
        $pool = $this->createMock(ConnectionPoolInterface::class);
        $pool->method('acquire')->willReturn($conn);
        $pool->method('release');
        $pool->method('invalidate');
        $pool->method('healthCheck')->willReturn(true);

        return $pool;
    }

    private function createClientWithPool(ConnectionPoolInterface $pool): SharedStateClient
    {
        $reflection = new ReflectionClass(SharedStateClient::class);
        /** @var SharedStateClient $client */
        $client = $reflection->newInstanceWithoutConstructor();

        $reflection->getProperty('pool')->setValue($client, $pool);
        $reflection->getProperty('acquireTimeout')->setValue($client, 0.2);

        return $client;
    }
}
