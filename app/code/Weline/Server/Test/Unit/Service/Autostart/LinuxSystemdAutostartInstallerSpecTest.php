<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Autostart;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Autostart\LinuxSystemdAutostartInstaller;
use Weline\Server\Service\Runtime\EffectiveTopology;
use Weline\Server\Service\Runtime\RequestedTopology;
use Weline\Server\Service\Runtime\RuntimeSelection;

/**
 * systemd 自启单元必须跟随**已解析的运行时拓扑**，而不是 env 里的
 * `wls.dispatcher` 调优数组（该数组恒非空，曾让自启单元恒定带 --dispatcher）。
 */
final class LinuxSystemdAutostartInstallerSpecTest extends TestCase
{
    public function testDispatcherTuningArrayDoesNotSelectDispatcherTopology(): void
    {
        $spec = $this->buildSpec([
            'worker_count' => 2,
            'worker_memory_limit' => '512M',
            'dispatcher' => [
                'max_accept_per_loop' => 16,
                'worker_connect_select_timeout_sec' => 0.02,
                'homepage_warmup_enabled' => false,
            ],
        ]);

        self::assertFalse($spec['use_dispatcher']);
    }

    public function testResolvedDispatcherSelectionSelectsDispatcherTopology(): void
    {
        $spec = $this->buildSpec([
            'dispatcher' => ['max_accept_per_loop' => 16],
            'runtime_selection' => $this->selection(EffectiveTopology::Dispatcher),
        ]);

        self::assertTrue($spec['use_dispatcher']);
    }

    public function testSpecCarriesResolvedListenPortForHealthProbe(): void
    {
        // health 脚本必须探「解析后的回源端口」（nginx edge/dispatcher 都是这个 port），
        // 不能再由 planner 写死 9510。
        $spec = $this->buildSpec([
            'port' => 9981,
            'runtime_selection' => $this->selection(EffectiveTopology::Dispatcher),
        ]);
        self::assertSame(9981, $spec['health_port']);

        $direct = $this->buildSpec([
            'port' => 9981,
            'runtime_selection' => $this->selection(EffectiveTopology::Direct),
        ]);
        self::assertSame(9981, $direct['health_port']);

        $missing = $this->buildSpec([
            'runtime_selection' => $this->selection(EffectiveTopology::Dispatcher),
        ]);
        self::assertSame(0, $missing['health_port']);
    }

    public function testResolvedDirectSelectionWinsOverLegacyDispatcherFlag(): void
    {
        $spec = $this->buildSpec([
            'dispatcher' => true,
            'runtime_selection' => $this->selection(EffectiveTopology::Direct),
        ]);

        self::assertFalse($spec['use_dispatcher']);
    }

    public function testExplicitCliDispatcherMarkerSelectsDispatcherTopology(): void
    {
        $spec = $this->buildSpec([
            'dispatcher' => ['max_accept_per_loop' => 16],
            '_cli_dispatcher' => true,
        ]);

        self::assertTrue($spec['use_dispatcher']);
    }

    public function testConfiguredRuntimeTopologyDispatcherSelectsDispatcherTopology(): void
    {
        $spec = $this->buildSpec([
            'dispatcher' => ['max_accept_per_loop' => 16],
            'runtime' => ['topology' => 'dispatcher'],
        ]);

        self::assertTrue($spec['use_dispatcher']);
    }

    /**
     * PHP 二进制锚定（2026-12-14 生产 manycart.shopify 路径复发判例）：
     * pin 文件存在且有效 → 烧进单元的是 pin 锚点，运维修正跨重装持久。
     */
    public function testPinnedPhpBinaryWinsOverCurrentBinary(): void
    {
        $pinPath = $this->tempPinPath();
        \file_put_contents($pinPath, "/bin/sh\n");

        $spec = $this->buildSpec([], $pinPath);
        self::assertSame('/bin/sh', $spec['php_binary']);
    }

    public function testMissingPinFallsBackToPhpBinaryAndSelfHeals(): void
    {
        $pinPath = $this->tempPinPath();
        self::assertFileDoesNotExist($pinPath);

        $spec = $this->buildSpec([], $pinPath);
        // 不 realpath：单元里烧的是本次执行的二进制原样路径，保留软链抽象。
        self::assertSame(PHP_BINARY, $spec['php_binary']);
        // 首锚即稳定：pin 落盘，后续任意二进制重装不再漂移。
        self::assertFileExists($pinPath);
        self::assertSame(PHP_BINARY, \trim((string)\file_get_contents($pinPath)));
    }

    public function testBrokenPinIsIgnoredAndRewritten(): void
    {
        $pinPath = $this->tempPinPath();
        \file_put_contents($pinPath, "/nonexistent/php-binary\n");

        $spec = $this->buildSpec([], $pinPath);
        self::assertSame(PHP_BINARY, $spec['php_binary']);
        self::assertSame(PHP_BINARY, \trim((string)\file_get_contents($pinPath)));
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private function buildSpec(array $config, ?string $pinPath = null): array
    {
        $installer = new LinuxSystemdAutostartInstaller(phpBinaryPinPath: $pinPath ?? $this->tempPinPath());
        $method = new \ReflectionMethod($installer, 'buildSpec');
        $method->setAccessible(true);

        /** @var array<string,mixed> $spec */
        $spec = $method->invoke($installer, $config, 'default');

        return $spec;
    }

    private function tempPinPath(): string
    {
        $dir = \sys_get_temp_dir() . '/wls-pin-test-' . \bin2hex(\random_bytes(6));
        if (!\is_dir($dir)) {
            \mkdir($dir, 0750, true);
        }

        return $dir . '/php-binary.pin';
    }

    private function selection(EffectiveTopology $effective): RuntimeSelection
    {
        return new RuntimeSelection(
            requestedTopology: RequestedTopology::Auto,
            effectiveTopology: $effective,
            source: 'test',
            osFamily: 'Linux',
            eventLoopDriver: 'event',
            sslEngine: 'none',
            listenerMode: $effective->isDirect() ? 'shared_fd' : 'single',
            policyCompatible: true,
            reasonCodes: ['test'],
            reason: 'test',
        );
    }
}
