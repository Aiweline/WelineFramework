<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Edge\Nginx;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Edge\Nginx\ManagedNginxPaths;
use Weline\Server\Service\Edge\Nginx\ManagedNginxService;

/**
 * reload 节流（debounce）契约测试。
 *
 * 2026-11-26 长安汉服事故：60s 内连续 3 次 -s reload 把 nginx master 打死。
 * lifecycle lock 挡得住并发挡不住背靠背串行调用，必须跨进程去抖。
 */
final class ManagedNginxReloadDebounceTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        // macOS 上 /tmp 是 /private/tmp 的软链；NginxConfigPublication 用 realpath 校验
        // 路径恒等，所以这里必须用真实路径作为项目根，否则构造 ConfigWriter 会失败。
        $raw = \sys_get_temp_dir() . '/wls-nginx-debounce-test-' . \bin2hex(\random_bytes(4));
        \mkdir($raw, 0750, true);
        $resolved = \realpath($raw);
        self::assertIsString($resolved);
        $this->tempRoot = $resolved;
        // 路径必须与 ManagedNginxPaths::runtimeRoot() 计算一致：
        // {projectRoot}/var/server/nginx-{platformScope}/run|conf|logs
        $paths = new ManagedNginxPaths($this->tempRoot);
        foreach ([$paths->runDir(), $paths->confDir(), $paths->runtimeRoot() . '/logs'] as $dir) {
            if (!\is_dir($dir)) {
                \mkdir($dir, 0750, true);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tempRoot);
    }

    public function testLastReloadFileLivesUnderRunDir(): void
    {
        $paths = new ManagedNginxPaths($this->tempRoot);
        self::assertStringEndsWith(
            'run' . DIRECTORY_SEPARATOR . 'managed-nginx.last-reload.json',
            $paths->lastReloadFile(),
        );
    }

    public function testNoStateFileAllowsReload(): void
    {
        $service = $this->makeService();
        $decision = $this->invokePrivate($service, 'reloadDebounceDecision');
        self::assertNull($decision, 'missing state file must not block reload');
    }

    public function testRecentSuccessfulReloadSkips(): void
    {
        $service = $this->makeService();
        $stateFile = $this->stateFilePath();
        \file_put_contents($stateFile, \json_encode([
            'last_reload_at' => \time() - 5,
            'outcome' => 'ok',
        ]));
        $decision = $this->invokePrivate($service, 'reloadDebounceDecision');
        self::assertIsArray($decision);
        self::assertTrue($decision['ok']);
        self::assertTrue($decision['debounce_skipped']);
        self::assertStringContainsString('debounce', $decision['message']);
    }

    public function testOldSuccessfulReloadAllows(): void
    {
        $service = $this->makeService();
        $stateFile = $this->stateFilePath();
        \file_put_contents($stateFile, \json_encode([
            'last_reload_at' => \time() - 60,
            'outcome' => 'ok',
        ]));
        $decision = $this->invokePrivate($service, 'reloadDebounceDecision');
        self::assertNull($decision, 'successful reload older than 30s must not block new reload');
    }

    public function testRecentFailureBacksOff(): void
    {
        $service = $this->makeService();
        $stateFile = $this->stateFilePath();
        \file_put_contents($stateFile, \json_encode([
            'last_reload_at' => \time() - 10,
            'outcome' => 'failed',
        ]));
        $decision = $this->invokePrivate($service, 'reloadDebounceDecision');
        self::assertIsArray($decision);
        self::assertFalse($decision['ok']);
        self::assertTrue($decision['debounce_skipped']);
        self::assertStringContainsString('backoff', $decision['message']);
    }

    public function testOldFailureAllowsRetry(): void
    {
        $service = $this->makeService();
        $stateFile = $this->stateFilePath();
        \file_put_contents($stateFile, \json_encode([
            'last_reload_at' => \time() - 90,
            'outcome' => 'failed',
        ]));
        $decision = $this->invokePrivate($service, 'reloadDebounceDecision');
        self::assertNull($decision, 'failure older than 60s must allow retry');
    }

    public function testWriteReloadDebounceStateRoundtrip(): void
    {
        $service = $this->makeService();
        $this->invokePrivate($service, 'writeReloadDebounceState', true);
        $stateFile = $this->stateFilePath();
        self::assertFileExists($stateFile);
        $state = \json_decode((string)\file_get_contents($stateFile), true);
        self::assertSame('ok', $state['outcome']);
        self::assertGreaterThan(\time() - 5, $state['last_reload_at']);

        $this->invokePrivate($service, 'writeReloadDebounceState', false);
        $state = \json_decode((string)\file_get_contents($stateFile), true);
        self::assertSame('failed', $state['outcome']);
    }

    public function testCorruptedStateFileAllowsReload(): void
    {
        $service = $this->makeService();
        \file_put_contents($this->stateFilePath(), '{invalid json');
        $decision = $this->invokePrivate($service, 'reloadDebounceDecision');
        self::assertNull($decision, 'corrupted state file must not block reload');
    }

    private function stateFilePath(): string
    {
        $paths = new ManagedNginxPaths($this->tempRoot);
        return $paths->lastReloadFile();
    }

    private function makeService(): ManagedNginxService
    {
        $paths = new ManagedNginxPaths($this->tempRoot);
        // 只用 paths 构造，其它依赖不会被 debounce 逻辑触发。
        $ref = new \ReflectionClass(ManagedNginxService::class);
        /** @var ManagedNginxService $service */
        $service = $ref->newInstanceArgs([
            $paths,
            new \Weline\Server\Service\Edge\Nginx\ManagedNginxInstaller($paths),
            new \Weline\Server\Service\Edge\Nginx\ManagedNginxConfigWriter($paths),
            new \Weline\Server\Service\Edge\Nginx\ManagedNginxProcessManager($paths),
            new \Weline\Server\Service\Edge\Nginx\ManagedNginxPortAllocator($paths),
        ]);
        return $service;
    }

    /**
     * @return mixed
     */
    private function invokePrivate(object $target, string $method, mixed ...$args): mixed
    {
        $ref = new \ReflectionMethod($target, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($target, $args);
    }

    private function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                @\rmdir($path);
            } else {
                @\unlink($path);
            }
        }
        @\rmdir($dir);
    }
}
