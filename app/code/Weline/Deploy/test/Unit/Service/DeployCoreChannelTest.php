<?php

declare(strict_types=1);

namespace Weline\Deploy\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Deploy\Cron\DeployCoreAutoUpdateCron;
use Weline\Deploy\Service\DeployConfigService;
use Weline\Deploy\Service\DeployCoreAutoUpdateService;
use Weline\Deploy\Service\DeployCoreUpdateService;
use Weline\Deploy\Service\DeployGitMetadataService;
use Weline\Deploy\Service\DeployReleaseControlService;
use Weline\Deploy\Service\DeployReleaseFlightGate;
use Weline\Deploy\Service\DeployReleaseRuntimeService;
use Weline\Deploy\Service\DeploySiteBackupService;

/**
 * 双通道（核心 deploy / 业务 deploy）契约与行为测试：
 * - 核心自动更新默认关闭，开启后仅对未应用的新 Tag 执行 core:update -t；
 * - 同 Tag 失败冷却 15 分钟、最多尝试 3 次；release_busy 不消耗失败次数；
 * - 核心更新与业务发布共用 release.lock 互斥锁；
 * - Tag 校验拒绝参数注入；保护路径覆盖全部业务模块。
 */
final class DeployCoreChannelTest extends TestCase
{
    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $this->removeDirectory($this->root);
        }
        $this->root = '';
    }

    public function testCoreAutoUpdateDisabledSkipsWithoutTouchingGit(): void
    {
        $root = $this->tempRoot();
        $config = $this->configStub(false, $root);
        $git = $this->gitStub(['v1.0.0']);
        $coreUpdate = $this->coreUpdateStub(['success' => true, 'message' => 'ok', 'output' => '', 'backup_id' => 'b1']);

        $service = new DeployCoreAutoUpdateService($config, $git, $coreUpdate);
        $result = $service->tick(1000);

        self::assertTrue($result['skipped']);
        self::assertSame('core_auto_update_disabled', $result['reason']);
        self::assertSame(0, $git->calls);
        self::assertSame([], $coreUpdate->calls);
        self::assertFileDoesNotExist($root . '/var/deploy/core-auto-update.json');
    }

    public function testCoreAutoUpdateAppliesNewestTagAndSkipsAfterApplied(): void
    {
        $root = $this->tempRoot();
        $config = $this->configStub(true, $root);
        $git = $this->gitStub(['release-1.0.0', 'release-1.2.0']);
        $coreUpdate = $this->coreUpdateStub([
            'success' => true,
            'message' => '核心更新完成',
            'output' => '',
            'backup_id' => 'backup-1',
        ]);

        $service = new DeployCoreAutoUpdateService($config, $git, $coreUpdate);
        $result = $service->tick(1000);

        self::assertFalse($result['skipped']);
        self::assertTrue($result['success']);
        self::assertSame('release-1.2.0', $result['tag']);
        self::assertSame('backup-1', $result['backup_id']);
        self::assertCount(1, $coreUpdate->calls);
        self::assertSame('release-1.2.0', $coreUpdate->calls[0][1]);
        self::assertSame($result['branch'], $coreUpdate->calls[0][0]);

        $state = json_decode((string)file_get_contents($root . '/var/deploy/core-auto-update.json'), true);
        self::assertSame('release-1.2.0', $state['last_applied_tag'] ?? null);
        self::assertSame(0, $state['attempts'] ?? null);
        self::assertTrue($state['last_attempt_success'] ?? null);

        $second = $service->tick(1060);
        self::assertTrue($second['skipped']);
        self::assertSame('already_updated', $second['reason']);
        self::assertCount(1, $coreUpdate->calls);
    }

    public function testCoreAutoUpdatePicksHighestVersionTag(): void
    {
        $root = $this->tempRoot();
        $config = $this->configStub(true, $root);
        $git = $this->gitStub(['v1.9.0', 'v1.10.0']);
        $coreUpdate = $this->coreUpdateStub(['success' => true, 'message' => 'ok', 'output' => '', 'backup_id' => '']);

        $service = new DeployCoreAutoUpdateService($config, $git, $coreUpdate);
        $result = $service->tick(1000);

        self::assertSame('v1.10.0', $result['tag']);
        self::assertSame('v1.10.0', $coreUpdate->calls[0][1]);
    }

    public function testCoreAutoUpdateFailureCooldownAndMaxAttempts(): void
    {
        $root = $this->tempRoot();
        $config = $this->configStub(true, $root);
        $git = $this->gitStub(['v2.0.0']);
        $coreUpdate = $this->coreUpdateStub([
            'success' => false,
            'message' => '核心更新失败（update 步骤）。',
            'output' => '',
            'backup_id' => 'b-fail',
        ]);

        $service = new DeployCoreAutoUpdateService($config, $git, $coreUpdate);
        $first = $service->tick(1000);
        self::assertFalse($first['success']);
        self::assertCount(1, $coreUpdate->calls);

        $state = json_decode((string)file_get_contents($root . '/var/deploy/core-auto-update.json'), true);
        self::assertSame(1, $state['attempts'] ?? null);
        self::assertFalse($state['last_attempt_success'] ?? null);

        $cooling = $service->tick(1100);
        self::assertTrue($cooling['skipped']);
        self::assertSame('retry_cooldown', $cooling['reason']);
        self::assertCount(1, $coreUpdate->calls);

        $service->tick(1000 + DeployCoreAutoUpdateService::RETRY_INTERVAL_SECONDS + 1);
        self::assertCount(2, $coreUpdate->calls);
        $service->tick(1000 + 2 * (DeployCoreAutoUpdateService::RETRY_INTERVAL_SECONDS + 1));
        self::assertCount(3, $coreUpdate->calls);

        $blocked = $service->tick(1000 + 3 * (DeployCoreAutoUpdateService::RETRY_INTERVAL_SECONDS + 1));
        self::assertTrue($blocked['skipped']);
        self::assertSame('failed_max_attempts', $blocked['reason']);
        self::assertCount(3, $coreUpdate->calls);

        $state = json_decode((string)file_get_contents($root . '/var/deploy/core-auto-update.json'), true);
        self::assertSame(3, $state['attempts'] ?? null);
    }

    public function testCoreAutoUpdateBusyDoesNotConsumeAttempts(): void
    {
        $root = $this->tempRoot();
        $config = $this->configStub(true, $root);
        $git = $this->gitStub(['v3.0.0']);
        $coreUpdate = $this->coreUpdateStub([
            'success' => false,
            'busy' => true,
            'message' => DeployReleaseFlightGate::BUSY_MESSAGE,
            'output' => '',
            'backup_id' => '',
        ]);

        $service = new DeployCoreAutoUpdateService($config, $git, $coreUpdate);
        $first = $service->tick(1000);
        self::assertTrue($first['skipped']);
        self::assertSame('release_busy', $first['reason']);
        self::assertFileDoesNotExist($root . '/var/deploy/core-auto-update.json');

        // 不进入冷却：下一分钟仍会尝试。
        $second = $service->tick(1060);
        self::assertSame('release_busy', $second['reason']);
        self::assertCount(2, $coreUpdate->calls);
    }

    public function testCoreUpdateRejectsInvalidTagNames(): void
    {
        self::assertTrue(DeployCoreUpdateService::isValidTagName('v1.0.0'));
        self::assertTrue(DeployCoreUpdateService::isValidTagName('release-2026.12.30'));
        self::assertTrue(DeployCoreUpdateService::isValidTagName('core/v1.2.3'));

        foreach (['', '   ', '-v1.0.0', 'a..b', 'a b', 'a;b', 'a/b/', 'tag.lock', 'tag.', '$(id)', "a\nb"] as $bad) {
            self::assertFalse(DeployCoreUpdateService::isValidTagName($bad), 'should reject tag: ' . $bad);
        }
    }

    public function testCoreUpdateCommandChainSupportsOptionalTag(): void
    {
        $method = new \ReflectionMethod(DeployCoreUpdateService::class, 'buildCommandChain');
        $method->setAccessible(true);

        $plain = $method->invoke(null, '/tmp/weline-site', 'dev');
        self::assertStringContainsString("update:core -b 'dev'", $plain['update']);
        self::assertStringNotContainsString(' -t ', $plain['update']);

        $tagged = $method->invoke(null, '/tmp/weline-site', 'dev', 'v1.2.3');
        self::assertStringContainsString("update:core -b 'dev' -t 'v1.2.3'", $tagged['update']);
        self::assertStringContainsString('setup:upgrade -f --from-core-update', $tagged['setup']);
        self::assertStringContainsString('server:reload -r', $tagged['reload']);
    }

    public function testCoreUpdateSharesFlightGateAndBusyDoesNotRun(): void
    {
        $root = $this->tempRoot();
        $config = $this->configStub(false, $root);
        $config->coreConfig = [];
        $service = new DeployCoreUpdateService(
            $config,
            $this->createMock(DeploySiteBackupService::class),
            $this->createMock(DeployReleaseControlService::class),
            $this->createMock(DeployReleaseRuntimeService::class),
            new DeployReleaseFlightGate()
        );

        $invalid = $service->run('dev', '-bad');
        self::assertFalse($invalid['success']);
        self::assertSame('标签名称无效。', $invalid['message']);

        $externalGate = new DeployReleaseFlightGate();
        self::assertTrue($externalGate->tryAcquire($root));
        try {
            $busy = $service->run('dev', 'v1.0.0');
            self::assertFalse($busy['success']);
            self::assertTrue($busy['busy'] ?? false);
            self::assertSame(DeployReleaseFlightGate::BUSY_MESSAGE, $busy['message']);
            self::assertSame('', $busy['backup_id']);
        } finally {
            $externalGate->release();
        }
        self::assertFalse($externalGate->isLocked($root));
    }

    public function testCoreChannelSourceContracts(): void
    {
        $base = BP . 'app/code/Weline/Deploy';

        $configService = (string)file_get_contents($base . '/Service/DeployConfigService.php');
        self::assertStringContainsString("'core_auto_update_enabled' => '0'", $configService);
        self::assertStringContainsString('function isCoreAutoUpdateEnabled', $configService);
        self::assertStringContainsString("\$stored['core_auto_update_enabled'] = '0'", $configService);

        $coreUpdate = (string)file_get_contents($base . '/Service/DeployCoreUpdateService.php');
        self::assertStringContainsString('DeployReleaseFlightGate $flightGate', $coreUpdate);
        self::assertStringContainsString('flightGate->tryAcquire($deployRoot)', $coreUpdate);
        self::assertStringContainsString('flightGate->release()', $coreUpdate);
        self::assertStringContainsString("'busy' => true", $coreUpdate);
        self::assertStringContainsString('DeployReleaseFlightGate::BUSY_MESSAGE', $coreUpdate);
        self::assertStringContainsString('isValidTagName', $coreUpdate);
        self::assertStringContainsString("'ref' => \$tag !== '' ? 'core:' . \$tag : 'core:' . \$branch", $coreUpdate);
        foreach (['app/code/Aiweline', 'app/code/Amayum', 'app/code/GuoLaiRen', 'app/code/WeShop', 'app/design'] as $path) {
            self::assertStringContainsString("'" . $path . "'", $coreUpdate);
        }

        $core = (string)file_get_contents($base . '/Console/Update/Core.php');
        self::assertStringContainsString("'app/code/Amayum'", $core);
        self::assertStringContainsString('GuoLaiRen、WeShop；这些由业务仓自行管理', $core);
        self::assertStringContainsString('DeployCoreUpdateService::isValidTagName($tag)', $core);

        $cronPath = $base . '/Cron/DeployCoreAutoUpdateCron.php';
        self::assertFileExists($cronPath);
        $cron = (string)file_get_contents($cronPath);
        self::assertStringContainsString('implements CronTaskInterface', $cron);
        self::assertStringContainsString("return 'DeployCoreAutoUpdate';", $cron);
        self::assertStringContainsString("return 'deploy_core_auto_update';", $cron);
        self::assertStringContainsString("return '* * * * *';", $cron);
        $cronObject = new DeployCoreAutoUpdateCron();
        self::assertSame('DeployCoreAutoUpdate', $cronObject->name());
        self::assertSame('deploy_core_auto_update', $cronObject->execute_name());
        self::assertSame('* * * * *', $cronObject->cron_time());
        self::assertSame(30, $cronObject->unlock_timeout());

        $auto = (string)file_get_contents($base . '/Service/DeployCoreAutoUpdateService.php');
        self::assertStringContainsString("'core-auto-update.json'", $auto);
        self::assertStringContainsString('RETRY_INTERVAL_SECONDS = 900', $auto);
        self::assertStringContainsString('MAX_ATTEMPTS_PER_TAG = 3', $auto);
        self::assertStringContainsString('isCoreAutoUpdateEnabled()', $auto);
        self::assertStringContainsString('core_auto_update_disabled', $auto);
        self::assertStringContainsString('release_busy', $auto);

        $controller = (string)file_get_contents($base . '/Controller/Backend/Config.php');
        self::assertStringContainsString("isCoreAutoUpdateEnabled() ? '1' : '0'", $controller);

        $view = (string)file_get_contents($base . '/view/templates/backend/Config/index.phtml');
        self::assertStringContainsString('name="core_auto_update_enabled" value="0"', $view);
        self::assertStringContainsString('name="core_auto_update_enabled" value="1"', $view);
        self::assertStringContainsString('启用核心自动更新', $view);

        $git = (string)file_get_contents($base . '/Service/DeployGitMetadataService.php');
        self::assertStringContainsString('function listRemoteTagNamesWithTimeout', $git);
        self::assertStringContainsString('function hasTrackedFilesUnder', $git);
        self::assertStringContainsString('function listTrackedFilesUnderRef', $git);
    }

    private function tempRoot(): string
    {
        $this->root = BP . '/dev/tmp/deploy-core-auto-update-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root, 0775, true));

        return $this->root;
    }

    private function configStub(bool $enabled, string $root): DeployConfigService
    {
        return new class ($enabled, $root) extends DeployConfigService {
            /** @var array<string, mixed> */
            public array $coreConfig = [];

            public function __construct(private readonly bool $enabled, private readonly string $root)
            {
            }

            public function isCoreAutoUpdateEnabled(): bool
            {
                return $this->enabled;
            }

            public function getStoredSettings(): array
            {
                return ['core_auto_update_enabled' => $this->enabled ? '1' : '0'];
            }

            public function getSettings(): array
            {
                return ['deploy_root' => $this->root];
            }

            public function getCoreUpdateConfig(): array
            {
                return $this->coreConfig;
            }
        };
    }

    /**
     * @param list<string> $tags
     */
    private function gitStub(array $tags): DeployGitMetadataService
    {
        return new class ($tags) extends DeployGitMetadataService {
            public int $calls = 0;

            /** @param list<string> $tags */
            public function __construct(private readonly array $tags)
            {
            }

            public function listRemoteTagNamesWithTimeout(string $remote, ?string $root = null, int $timeoutSeconds = 20): ?array
            {
                $this->calls++;

                return $this->tags;
            }
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function coreUpdateStub(array $result): DeployCoreUpdateService
    {
        return new class ($result) extends DeployCoreUpdateService {
            /** @var list<array{0:string,1:?string}> */
            public array $calls = [];

            /** @param array<string, mixed> $result */
            public function __construct(private readonly array $result)
            {
            }

            public function run(string $branch, ?string $tag = null): array
            {
                $this->calls[] = [$branch, $tag];

                return $this->result;
            }
        };
    }

    private function removeDirectory(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $target = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($target) && !is_link($target)) {
                $this->removeDirectory($target);
                continue;
            }
            @unlink($target);
        }
        @rmdir($path);
    }
}
