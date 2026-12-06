<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\View\TemplateCacheManager;
use Weline\Framework\Support\Php84;
use Weline\Framework\Runtime\WlsConcurrency;
use Weline\Server\Service\WorkerResponseMemoryGuard;
use Weline\Server\Service\MemoryCacheService;
use Weline\Theme\Block\Partials;
use Weline\Widget\Service\WidgetData;

final class WorkerResponseMemoryGuardCompactionTest extends TestCase
{
    public function testRatchetRetirementKeepsHttp2DrainWindow(): void
    {
        self::assertSame(120, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('zend_mm_ratchet', 10));
        self::assertSame(120, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('zend_mm_ratchet', 120));
        // D-FW-27b 阶段二（裁决 2026-12-06）：fiber_output_buffer_overflow 转 planned 族，
        // 内存类排水窗统一 max(120)——废除立即 10s 自排水屠戮窗（受害者输出已弃，
        // 在途兄弟姐妹从容排水）；去重判定同步扩族，排水中重复 overflow 不重启时钟。
        self::assertSame(120, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('fiber_output_buffer_overflow', 120));
        self::assertSame(120, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('fiber_output_buffer_overflow', 10));
        self::assertSame(120, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('memory_pressure_drain', 30));
        self::assertFalse(WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse('zend_mm_ratchet', true));
        self::assertTrue(WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse('zend_mm_ratchet', false));
        self::assertFalse(WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse('fiber_output_buffer_overflow', true));
        self::assertTrue(WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse('fiber_output_buffer_overflow', false));
        // 非内存族存量语义不动：min(10) 硬窗 + 排水中重复仍重启。
        self::assertSame(10, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('request_fiber_resume_failure', 30));
        self::assertTrue(WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse('request_fiber_resume_failure', true));
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!\defined('BP')) {
            \define('BP', \dirname(__DIR__, 7) . \DIRECTORY_SEPARATOR);
        }
        if (!\defined('DS')) {
            \define('DS', \DIRECTORY_SEPARATOR);
        }
        WlsConcurrency::setOtherSuspendedFiberCountProvider(null);
    }

    protected function tearDown(): void
    {
        WlsConcurrency::setOtherSuspendedFiberCountProvider(null);
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        WorkerResponseMemoryGuard::resetThresholdCache();
        $this->resetProbeCaches();
        parent::tearDown();
    }

    public function testCompactRuntimeCachesClearsRebuildableProcessCaches(): void
    {
        $this->writeStaticProperty(TemplateCacheManager::class, 'memoryCache', [
            'tpl' => ['compiled_at' => \time()],
        ]);
        $this->writeStaticProperty(WidgetData::class, 'typeValidationCache', ['card' => true]);
        $this->writeStaticProperty(WidgetData::class, 'typeWidgetsCache', ['card' => ['demo' => ['disabled' => false]]]);
        $this->writeStaticProperty(Partials::class, 'partialsMetaCache', ['frontend|head' => ['title' => 'demo']]);
        $this->writeStaticProperty(Php84::class, 'lazyObjectCache', ['lazy' => new \stdClass()]);
        $this->writeStaticProperty(MemoryCacheService::class, 'cache', [
            'resp' => ['response' => 'demo', 'headers' => [], 'created_at' => \time(), 'ttl' => 300, 'last_access' => \time()],
        ]);
        $this->writeStaticProperty(MemoryCacheService::class, 'metadata', [
            'resp' => ['tags' => ['demo'], 'host' => 'localhost', 'url' => '/demo'],
        ]);
        $this->writeStaticProperty(MemoryCacheService::class, 'tagIndex', ['demo' => ['resp']]);
        $this->writeStaticProperty(MemoryCacheService::class, 'hostIndex', ['localhost' => ['resp']]);
        $this->writeStaticProperty(MemoryCacheService::class, 'stats', [
            'hits' => 1,
            'misses' => 0,
            'sets' => 1,
            'purges' => 0,
            'size' => 4,
            'evictions' => 0,
            'emergency_cleanups' => 0,
        ]);

        $result = WorkerResponseMemoryGuard::compactRuntimeCaches(true);

        self::assertSame([], $this->readStaticProperty(TemplateCacheManager::class, 'memoryCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeValidationCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeWidgetsCache'));
        self::assertSame([], $this->readStaticProperty(Partials::class, 'partialsMetaCache'));
        self::assertSame([], $this->readStaticProperty(Php84::class, 'lazyObjectCache'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'cache'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'metadata'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'tagIndex'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'hostIndex'));
        self::assertGreaterThanOrEqual(5, $result['cleared_process_caches']);
    }

    public function testCompactRuntimeCachesSoftModeLeavesAggressiveCachesAlone(): void
    {
        $this->seedProbeCaches();

        $result = WorkerResponseMemoryGuard::compactRuntimeCaches(false);

        self::assertSame([], $this->readStaticProperty(TemplateCacheManager::class, 'memoryCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeValidationCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeWidgetsCache'));
        self::assertSame([], $this->readStaticProperty(Partials::class, 'partialsMetaCache'));
        self::assertNotSame([], $this->readStaticProperty(Php84::class, 'lazyObjectCache'));
        self::assertNotSame([], $this->readStaticProperty(MemoryCacheService::class, 'cache'));
        self::assertGreaterThanOrEqual(3, $result['cleared_process_caches']);
    }

    public function testCompactUsesSoftThresholdForRebuildableCachesOnly(): void
    {
        $this->seedProbeCaches();
        $this->writeStaticProperty(WorkerResponseMemoryGuard::class, 'runtimeCacheThresholds', [
            'soft' => 0.70,
            'hard' => 0.85,
        ]);

        $result = $this->withMemoryPressure(0.78, static fn (): array => WorkerResponseMemoryGuard::compact());

        self::assertSame([], $this->readStaticProperty(TemplateCacheManager::class, 'memoryCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeValidationCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeWidgetsCache'));
        self::assertSame([], $this->readStaticProperty(Partials::class, 'partialsMetaCache'));
        self::assertNotSame([], $this->readStaticProperty(Php84::class, 'lazyObjectCache'));
        self::assertNotSame([], $this->readStaticProperty(MemoryCacheService::class, 'cache'));
        self::assertGreaterThanOrEqual(
            3,
            $result['runtime_cache_compactions']['cleared_process_caches']
        );
    }

    public function testCompactUsesHardThresholdForAggressiveCaches(): void
    {
        $this->seedProbeCaches();
        $this->writeStaticProperty(WorkerResponseMemoryGuard::class, 'runtimeCacheThresholds', [
            'soft' => 0.70,
            'hard' => 0.85,
        ]);

        $result = $this->withMemoryPressure(0.86, static fn (): array => WorkerResponseMemoryGuard::compact());

        self::assertSame([], $this->readStaticProperty(TemplateCacheManager::class, 'memoryCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeValidationCache'));
        self::assertSame([], $this->readStaticProperty(WidgetData::class, 'typeWidgetsCache'));
        self::assertSame([], $this->readStaticProperty(Partials::class, 'partialsMetaCache'));
        self::assertSame([], $this->readStaticProperty(Php84::class, 'lazyObjectCache'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'cache'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'metadata'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'tagIndex'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'hostIndex'));
        self::assertGreaterThanOrEqual(
            5,
            $result['runtime_cache_compactions']['cleared_process_caches']
        );
    }

    public function testCompactSkipsCycleCollectorWithoutWorkerDrainAtHardPressure(): void
    {
        $this->seedProbeCaches();
        $this->writeStaticProperty(WorkerResponseMemoryGuard::class, 'runtimeCacheThresholds', [
            'soft' => 0.70,
            'hard' => 0.85,
        ]);

        $result = $this->withMemoryPressure(
            0.90,
            static fn (): array => WorkerResponseMemoryGuard::compact()
        );

        // Hard = in-process aggressive reclaim; must NOT retire the Worker for Master replace.
        self::assertTrue($result['cycle_collection_skipped']);
        self::assertFalse($result['drain_requested']);
        self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
        self::assertSame([], $this->readStaticProperty(TemplateCacheManager::class, 'memoryCache'));
        self::assertSame([], $this->readStaticProperty(MemoryCacheService::class, 'cache'));
        self::assertGreaterThanOrEqual(
            5,
            $result['runtime_cache_compactions']['cleared_process_caches']
        );
    }

    public function testCompactAfterRequestFiberReleasedRespectsActiveFiberGate(): void
    {
        // BUG-291（2026-12 行为变更）：fiber 活跃期不再整体放弃 compaction——
        // 降级执行 fiber-safe 子集（locale 冷桶/热缓存/内存店 + allocator 整理），
        // 对象态缓存（模板/AST/模块 resetter）仍保持 fiber-gated。
        // 旧断言「恒 null」已随该变更失效，更新为「fiber-safe 部分回收」语义。
        WlsConcurrency::setOtherSuspendedFiberCountProvider(static fn (): int => 1);
        $fiberActiveResult = WorkerResponseMemoryGuard::compactAfterRequestFiberReleased(1024);
        self::assertIsArray($fiberActiveResult);
        self::assertTrue($fiberActiveResult['fiber_safe_partial']);

        WlsConcurrency::setOtherSuspendedFiberCountProvider(null);
        $this->writeStaticProperty(WorkerResponseMemoryGuard::class, 'runtimeCacheThresholds', [
            'soft' => 0.70,
            'hard' => 0.85,
        ]);
        $result = $this->withMemoryPressure(
            0.78,
            static fn (): ?array => WorkerResponseMemoryGuard::compactAfterRequestFiberReleased(1024)
        );
        self::assertIsArray($result);
    }

    public function testCompactForNewRequestHeadroomRunsWithPeerFibersAndDoesNotDrain(): void
    {
        WlsConcurrency::setOtherSuspendedFiberCountProvider(static fn (): int => 3);
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();

        // force=true: loop-layer shed must run even with peers; do not lower ini
        // (loading Phrase/HotCache under a synthetic tiny limit OOMs the suite).
        $result = WorkerResponseMemoryGuard::compactForNewRequestHeadroom(true);

        self::assertTrue($result['triggered']);
        self::assertGreaterThan(0, WlsConcurrency::getOtherSuspendedRequestFiberCount());
        self::assertFalse(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest());
        self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
        WlsConcurrency::setOtherSuspendedFiberCountProvider(null);
    }

    public function testCompactForNewRequestHeadroomTriggersOnAbsoluteHeadroom(): void
    {
        WlsConcurrency::setOtherSuspendedFiberCountProvider(static fn (): int => 2);
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        // Tiny pressure denominator → absolute headroom < 64MiB while ratio stays low.
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes(48 * 1024 * 1024);

        $result = WorkerResponseMemoryGuard::compactForNewRequestHeadroom(false);

        self::assertTrue($result['triggered']);
        self::assertArrayHasKey('allocator_trimmed_bytes', $result);
        self::assertFalse(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest());
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes(0);
        WlsConcurrency::setOtherSuspendedFiberCountProvider(null);
    }

    public function testForceAggressiveClearsRebuildableProcessCaches(): void
    {
        $this->seedProbeCaches();
        WlsConcurrency::setOtherSuspendedFiberCountProvider(null);
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();

        $result = WorkerResponseMemoryGuard::compact(true, true);

        self::assertGreaterThanOrEqual(
            5,
            $result['runtime_cache_compactions']['cleared_process_caches']
        );
        self::assertSame([], $this->readStaticProperty(TemplateCacheManager::class, 'memoryCache'));
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
    }

    public function testShouldDrainForZendRatchetWithConfiguredPressureAndCandidate(): void
    {
        $mib = 1024 * 1024;
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes(256 * $mib);
        $shellDrain256 = WorkerResponseMemoryGuard::zendShellDrainBytesForLimit(256 * $mib);
        self::assertSame(48 * $mib, $shellDrain256);
        // shell=10MiB < 48 → no shell drain; baseline overrun but ratio 80/256 < soft → false
        self::assertFalse(WorkerResponseMemoryGuard::shouldDrainForZendRatchet(
            80 * $mib,
            70 * $mib,
            64 * $mib,
            true
        ));
        // shell=92MiB ≥ 48 → true even when real/limit (0.75) would have been the old gate
        self::assertTrue(WorkerResponseMemoryGuard::shouldDrainForZendRatchet(
            192 * $mib,
            100 * $mib,
            64 * $mib,
            true
        ));
        // Cold-scan shape: real below soft ratio, shell ≥ 48MiB → true
        self::assertTrue(WorkerResponseMemoryGuard::shouldDrainForZendRatchet(
            158 * $mib,
            30 * $mib,
            null,
            true
        ));
        // shell=20MiB < 48; baseline overrun 120≥64+32 but ratio 120/256 < soft → false
        self::assertFalse(WorkerResponseMemoryGuard::shouldDrainForZendRatchet(
            120 * $mib,
            100 * $mib,
            64 * $mib,
            true
        ));
        self::assertFalse(WorkerResponseMemoryGuard::shouldDrainForZendRatchet(
            192 * $mib,
            100 * $mib,
            null,
            false
        ));

        // 1024M：空壳线≈153MiB；旧「~60MiB 就退役」不再触发
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes(1024 * $mib);
        $shellDrain1g = WorkerResponseMemoryGuard::zendShellDrainBytesForLimit(1024 * $mib);
        self::assertSame((int) \floor(1024 * $mib * 0.15), $shellDrain1g);
        self::assertFalse(WorkerResponseMemoryGuard::shouldDrainForZendRatchet(
            120 * $mib,
            60 * $mib,
            null,
            true
        ));
        self::assertTrue(WorkerResponseMemoryGuard::shouldDrainForZendRatchet(
            220 * $mib,
            60 * $mib,
            null,
            true
        ));
    }

    public function testHardPressureCompactStillDoesNotRequestDrain(): void
    {
        $this->seedProbeCaches();
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        $this->writeStaticProperty(WorkerResponseMemoryGuard::class, 'runtimeCacheThresholds', [
            'soft' => 0.70,
            'hard' => 0.85,
        ]);

        $result = $this->withMemoryPressure(
            0.90,
            static fn (): array => WorkerResponseMemoryGuard::compact()
        );

        self::assertTrue($result['cycle_collection_skipped']);
        self::assertFalse($result['drain_requested']);
        self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
    }

    public function testCompactIfPressureSkipsBelowThreshold(): void
    {
        $result = $this->withMemoryPressure(
            0.60,
            static fn (): ?array => WorkerResponseMemoryGuard::compactIfPressure(0.70)
        );

        self::assertNull($result);
    }

    public function testCompactIfPressureCompactsAtThreshold(): void
    {
        $this->seedProbeCaches();
        $this->writeStaticProperty(WorkerResponseMemoryGuard::class, 'runtimeCacheThresholds', [
            'soft' => 0.70,
            'hard' => 0.85,
        ]);

        $result = $this->withMemoryPressure(
            0.78,
            static fn (): ?array => WorkerResponseMemoryGuard::compactIfPressure(0.70)
        );

        self::assertIsArray($result);
        self::assertSame([], $this->readStaticProperty(TemplateCacheManager::class, 'memoryCache'));
        self::assertGreaterThanOrEqual(
            3,
            $result['runtime_cache_compactions']['cleared_process_caches']
        );
    }

    public function testDrainAfterResponseReasonIsOneShot(): void
    {
        WorkerResponseMemoryGuard::requestDrainAfterResponse('fiber_output_buffer_overflow');

        self::assertTrue(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest());
        self::assertSame('fiber_output_buffer_overflow', WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
        self::assertFalse(WorkerResponseMemoryGuard::hasDrainAfterResponseRequest());
        self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
    }

    private function readStaticProperty(string $class, string $property): mixed
    {
        $reflection = new \ReflectionProperty($class, $property);
        $reflection->setAccessible(true);

        return $reflection->getValue();
    }

    private function writeStaticProperty(string $class, string $property, mixed $value): void
    {
        $reflection = new \ReflectionProperty($class, $property);
        $reflection->setAccessible(true);
        $reflection->setValue(null, $value);
    }

    private function seedProbeCaches(): void
    {
        $this->writeStaticProperty(TemplateCacheManager::class, 'memoryCache', [
            'tpl' => ['compiled_at' => \time()],
        ]);
        $this->writeStaticProperty(WidgetData::class, 'typeValidationCache', ['card' => true]);
        $this->writeStaticProperty(WidgetData::class, 'typeWidgetsCache', ['card' => ['demo' => ['disabled' => false]]]);
        $this->writeStaticProperty(Partials::class, 'partialsMetaCache', ['frontend|head' => ['title' => 'demo']]);
        $this->writeStaticProperty(Php84::class, 'lazyObjectCache', ['lazy' => new \stdClass()]);
        $this->writeStaticProperty(MemoryCacheService::class, 'cache', [
            'resp' => ['response' => 'demo', 'headers' => [], 'created_at' => \time(), 'ttl' => 300, 'last_access' => \time()],
        ]);
        $this->writeStaticProperty(MemoryCacheService::class, 'metadata', [
            'resp' => ['tags' => ['demo'], 'host' => 'localhost', 'url' => '/demo'],
        ]);
        $this->writeStaticProperty(MemoryCacheService::class, 'tagIndex', ['demo' => ['resp']]);
        $this->writeStaticProperty(MemoryCacheService::class, 'hostIndex', ['localhost' => ['resp']]);
        $this->writeStaticProperty(MemoryCacheService::class, 'stats', [
            'hits' => 1,
            'misses' => 0,
            'sets' => 1,
            'purges' => 0,
            'size' => 4,
            'evictions' => 0,
            'emergency_cleanups' => 0,
        ]);
    }

    private function resetProbeCaches(): void
    {
        $this->writeStaticProperty(TemplateCacheManager::class, 'memoryCache', []);
        $this->writeStaticProperty(WidgetData::class, 'typeValidationCache', []);
        $this->writeStaticProperty(WidgetData::class, 'typeWidgetsCache', []);
        $this->writeStaticProperty(Partials::class, 'partialsMetaCache', []);
        $this->writeStaticProperty(Php84::class, 'lazyObjectCache', []);
        $this->writeStaticProperty(MemoryCacheService::class, 'cache', []);
        $this->writeStaticProperty(MemoryCacheService::class, 'metadata', []);
        $this->writeStaticProperty(MemoryCacheService::class, 'tagIndex', []);
        $this->writeStaticProperty(MemoryCacheService::class, 'hostIndex', []);
        $this->writeStaticProperty(MemoryCacheService::class, 'stats', [
            'hits' => 0,
            'misses' => 0,
            'sets' => 0,
            'purges' => 0,
            'size' => 0,
            'evictions' => 0,
            'emergency_cleanups' => 0,
        ]);
    }

    private function withMemoryPressure(float $pressure, callable $callback): mixed
    {
        $previousLimit = \ini_get('memory_limit');
        \gc_collect_cycles();
        if (\function_exists('gc_mem_caches')) {
            \gc_mem_caches();
        }
        $usage = \memory_get_usage(true);
        $targetLimit = \max(
            (int) \ceil($usage / $pressure),
            $usage + 1024 * 1024
        );

        if (@\ini_set('memory_limit', (string)$targetLimit) === false) {
            self::markTestSkipped('Unable to lower memory_limit for memory pressure test.');
        }

        try {
            return $callback();
        } finally {
            if ($previousLimit !== false) {
                @\ini_set('memory_limit', (string)$previousLimit);
            }
        }
    }
}
