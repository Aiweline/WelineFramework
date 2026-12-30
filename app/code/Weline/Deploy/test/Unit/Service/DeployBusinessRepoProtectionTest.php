<?php

declare(strict_types=1);

namespace Weline\Deploy\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Deploy\Service\DeployGitMetadataService;

/**
 * 业务仓反向保护：业务 deploy:release 不得覆盖/清理核心路径 app/code/Weline。
 * 现状项目仓=WelineFramework 仓（跟踪 app/code/Weline）不受影响。
 */
final class DeployBusinessRepoProtectionTest extends TestCase
{
    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $this->removeDirectory($this->root);
        }
        $this->root = '';
    }

    public function testRefTreeCoreDetectionAndIndexTracking(): void
    {
        $this->initRepoWithCoreAndTag();
        $service = new DeployGitMetadataService();

        self::assertTrue($service->hasTrackedFilesUnder('app/code/Weline', $this->root));
        self::assertFalse($service->hasTrackedFilesUnder('app/code/Amayum', $this->root));
        self::assertSame(
            ['app/code/Weline/Demo.php'],
            $service->listTrackedFilesUnderRef('v1.0.0', 'app/code/Weline', $this->root)
        );
        self::assertSame(
            [],
            $service->listTrackedFilesUnderRef('v1.0.0', 'app/code/Amayum', $this->root)
        );
        self::assertNull($service->listTrackedFilesUnderRef('no-such-ref', 'app/code/Weline', $this->root));
    }

    public function testBusinessRepoWithoutCoreIsDetectedAndTargetRefRejected(): void
    {
        $this->root = BP . '/dev/tmp/deploy-business-repo-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root, 0775, true));
        $this->git('init -q -b main');
        $this->git('config user.email test@example.com');
        $this->git('config user.name Weline Test');
        mkdir($this->root . '/app/design', 0775, true);
        file_put_contents($this->root . '/app/design/theme.css', "body{}\n");
        $this->git('add app/design/theme.css');
        $this->git('commit -q -m business');
        $this->git('tag v1.0.0');

        $service = new DeployGitMetadataService();
        self::assertFalse($service->hasTrackedFilesUnder('app/code/Weline', $this->root));
        self::assertSame([], $service->listTrackedFilesUnderRef('v1.0.0', 'app/code/Weline', $this->root));

        // 业务仓后来把核心路径塞进 tag：必须能被检出。
        mkdir($this->root . '/app/code/Weline', 0775, true);
        file_put_contents($this->root . '/app/code/Weline/Demo.php', "<?php\n");
        $this->git('add app/code/Weline/Demo.php');
        $this->git('commit -q -m bad-core');
        $this->git('tag v1.1.0');

        self::assertSame(
            ['app/code/Weline/Demo.php'],
            $service->listTrackedFilesUnderRef('v1.1.0', 'app/code/Weline', $this->root)
        );
        self::assertSame([], $service->listTrackedFilesUnderRef('v1.0.0', 'app/code/Weline', $this->root));
    }

    public function testOrchestratorAndCleanGuardSources(): void
    {
        $base = BP . 'app/code/Weline/Deploy';
        $orch = (string)file_get_contents($base . '/Service/DeployOrchestratorService.php');
        self::assertStringContainsString("CORE_REPO_RELATIVE_PATH = 'app/code/Weline'", $orch);
        self::assertStringContainsString('isRepoWithoutCore', $orch);
        self::assertStringContainsString('assertRefDoesNotTrackCore', $orch);
        self::assertStringContainsString('listTrackedFilesUnderRef', $orch);
        self::assertStringContainsString('业务仓库不得包含核心路径 app/code/Weline', $orch);
        // 现状项目仓=核心仓（跟踪 app/code/Weline）必须跳过反向保护，不破坏 tag 部署核心仓。
        self::assertStringContainsString('return !$this->gitService->hasTrackedFilesUnder(self::CORE_REPO_RELATIVE_PATH, $deployRoot);', $orch);
        self::assertGreaterThanOrEqual(2, substr_count($orch, '$protectCorePaths = $this->isRepoWithoutCore($deployRoot);'));

        $build = (string)file_get_contents($base . '/Console/Deploy/Build.php');
        self::assertStringContainsString('git clean -fd -e /app/code/Weline', $build);
        self::assertStringContainsString('-e /var', $build);
    }

    private function initRepoWithCoreAndTag(): void
    {
        $this->root = BP . '/dev/tmp/deploy-core-repo-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root . '/app/code/Weline', 0775, true));
        $this->git('init -q -b main');
        $this->git('config user.email test@example.com');
        $this->git('config user.name Weline Test');
        file_put_contents($this->root . '/app/code/Weline/Demo.php', "<?php\n// core\n");
        $this->git('add app/code/Weline/Demo.php');
        $this->git('commit -q -m core');
        $this->git('tag v1.0.0');
    }

    private function git(string $command): void
    {
        $output = [];
        $exitCode = 1;
        exec('cd ' . escapeshellarg($this->root) . ' && git ' . $command . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, 'git ' . $command . ' failed: ' . implode("\n", $output));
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
