<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Cache\Adapter;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Contract\SharedCacheStateInterface;
use Weline\Framework\Cache\Exception\AtomicWriteOutcomeUnknownException;
use Weline\Framework\Runtime\RequestExitException;
use Weline\Server\Cache\Adapter\WlsMemoryAdapter;

/**
 * RequestExitException is Worker control flow (exit()/die() in WLS), not a
 * cache transport failure. A broad catch(\Throwable) in the adapter that
 * converts it into a cache miss leaves the request Fiber running, so the
 * Worker can never unwind it and quarantines itself later.
 */
final class WlsMemoryAdapterRequestExitTest extends TestCase
{
    protected function setUp(): void
    {
        WlsMemoryAdapter::clearAllMemory();
    }

    protected function tearDown(): void
    {
        WlsMemoryAdapter::clearAllMemory();
        parent::tearDown();
    }

    public function testRequestExitFromSharedReadPropagatesInsteadOfBecomingAMiss(): void
    {
        $adapter = new WlsMemoryAdapter(
            'request_exit_read_' . \bin2hex(\random_bytes(4)),
            [],
            new ThrowableSharedCacheStateDouble(),
        );

        $this->expectException(RequestExitException::class);
        $adapter->getFresh('key');
    }

    public function testWrappedRequestExitFromCompareAndSetPropagatesAsRequestExit(): void
    {
        $double = new ThrowableSharedCacheStateDouble();
        $double->failure = new AtomicWriteOutcomeUnknownException(
            'Atomic write response was not confirmed.',
            0,
            new RequestExitException(),
        );
        $adapter = new WlsMemoryAdapter(
            'wrapped_request_exit_' . \bin2hex(\random_bytes(4)),
            [],
            $double,
        );

        $this->expectException(RequestExitException::class);
        $adapter->compareAndSet('key', null, 'value');
    }

    public function testTransportFailureStillDegradesToMiss(): void
    {
        $double = new ThrowableSharedCacheStateDouble();
        $double->failure = new \RuntimeException('shared_cache_unavailable');
        $adapter = new WlsMemoryAdapter(
            'transport_failure_' . \bin2hex(\random_bytes(4)),
            [],
            $double
        );

        self::assertNull($adapter->getFresh('key'));
    }
}

final class ThrowableSharedCacheStateDouble implements SharedCacheStateInterface
{
    public ?\Throwable $failure = null;

    private function fail(): never
    {
        throw $this->failure ?? new RequestExitException();
    }

    public function get(string $namespace, string $key): mixed
    {
        $this->fail();
    }

    public function set(string $namespace, string $key, mixed $value, int $ttl = 0): bool
    {
        $this->fail();
    }

    public function delete(string $namespace, string $key): bool
    {
        $this->fail();
    }

    public function exists(string $namespace, string $key): bool
    {
        $this->fail();
    }

    public function incr(string $namespace, string $key, int $delta = 1, int $ttl = 0): ?int
    {
        $this->fail();
    }

    public function cas(string $namespace, string $key, mixed $expected, mixed $value, int $ttl = 0): bool
    {
        $this->fail();
    }

    public function clearNamespace(string $namespace): bool
    {
        $this->fail();
    }

    public function getCache(string $poolIdentity, string $key): mixed
    {
        $this->fail();
    }

    public function setCache(string $poolIdentity, string $key, mixed $value, int $ttl = 0): bool
    {
        $this->fail();
    }

    public function deleteCache(string $poolIdentity, string $key): bool
    {
        $this->fail();
    }

    public function hasCache(string $poolIdentity, string $key): bool
    {
        $this->fail();
    }

    public function clearCache(string $poolIdentity): bool
    {
        $this->fail();
    }

    public function compareAndSetCache(string $poolIdentity, string $key, mixed $expected, mixed $value, int $ttl = 0): bool
    {
        $this->fail();
    }

    public function disconnect(): void
    {
    }
}
