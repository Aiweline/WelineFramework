<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Cron;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Console\Console\I18n\Collect;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Phrase\DictionaryCompiler;
use Weline\Framework\Runtime\RuntimeControlBroadcasterInterface;
use Weline\I18n\Cron\DictionaryCollect;
use Weline\I18n\Service\I18nCollectFingerprint;

/**
 * 词典收集增量契约：无变化 → 前置检查 false / execute 返回 skip；有变化 → 只收集并记录变化模块。
 */
final class I18nDictionaryCollectIncrementalTest extends TestCase
{
    private string $root = '';
    private string $stateFile = '';

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/weline-i18n-collect-fp-' . \bin2hex(\random_bytes(6));
        $this->stateFile = $this->root . '/state/i18n_collect.json';
        \mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
        $this->root = '';
        $this->stateFile = '';
    }

    public function testNoChangeSkipsPreflightAndExecute(): void
    {
        $moduleDir = $this->makeModule('Acme_Demo');
        $fingerprint = new I18nCollectFingerprint($this->stateFile, ['Acme_Demo' => $moduleDir]);
        $fingerprint->remember(['Acme_Demo']);
        self::assertSame([], $fingerprint->changedModules());

        $compiler = $this->createMock(DictionaryCompiler::class);
        $compiler->expects(self::never())->method('compile');
        $cron = new DictionaryCollect(
            new Collect($compiler, $this->createMock(Printing::class), null),
            $fingerprint,
        );

        self::assertFalse($cron->hasPendingWork());
        self::assertSame('skip:no_changed_modules', $cron->execute());
    }

    public function testChangedModulesOnlyReportsTouchedModuleAndRememberClearsIt(): void
    {
        $alpha = $this->makeModule('Acme_Alpha');
        $beta = $this->makeModule('Acme_Beta');
        $fingerprint = new I18nCollectFingerprint(
            $this->stateFile,
            ['Acme_Alpha' => $alpha, 'Acme_Beta' => $beta],
        );
        self::assertSame(['Acme_Alpha', 'Acme_Beta'], $fingerprint->changedModules());
        $fingerprint->remember(['Acme_Alpha', 'Acme_Beta']);
        self::assertSame([], $fingerprint->changedModules());

        // 只动 Beta 的 i18n 源 CSV（被收集读取的源语言包）
        $csv = $beta . '/i18n/zh_Hans_CN.csv';
        \file_put_contents($csv, "原词,译文,Acme_Beta\n新词,新译,Acme_Beta\n");
        \touch($csv, \time() + 10);

        self::assertSame(['Acme_Beta'], $fingerprint->changedModules());
        $fingerprint->remember(['Acme_Beta']);
        self::assertSame([], $fingerprint->changedModules());
    }

    public function testExecuteCollectsOnlyChangedModuleAndRemembersIt(): void
    {
        $alpha = $this->makeModule('Acme_Alpha');
        $beta = $this->makeModule('Acme_Beta');
        $fingerprint = new I18nCollectFingerprint(
            $this->stateFile,
            ['Acme_Alpha' => $alpha, 'Acme_Beta' => $beta],
        );
        $fingerprint->remember(['Acme_Alpha']);
        self::assertSame(['Acme_Beta'], $fingerprint->changedModules());

        $compiler = $this->createMock(DictionaryCompiler::class);
        $compiler->expects(self::once())
            ->method('compile')
            ->with('Acme_Beta', false, false, self::anything());
        $broadcaster = $this->createMock(RuntimeControlBroadcasterInterface::class);
        $broadcaster->method('cacheClearAndWait')->willReturn(['success' => true, 'completed' => true]);

        $cron = new DictionaryCollect(
            new Collect($compiler, $this->createMock(Printing::class), $broadcaster),
            $fingerprint,
        );

        $result = $cron->execute();

        self::assertStringContainsString('待收集 1 个模块，成功 1 个', $result);
        self::assertSame([], $fingerprint->changedModules());
    }

    public function testMtimeOnlyChangeWithoutContentChangeIsNotReported(): void
    {
        $moduleDir = $this->makeModule('Acme_Stable');
        $fingerprint = new I18nCollectFingerprint($this->stateFile, ['Acme_Stable' => $moduleDir]);
        $fingerprint->remember(['Acme_Stable']);
        self::assertSame([], $fingerprint->changedModules());

        // 仅 touch（如 git checkout / 部署落盘）改 mtime，内容哈希不变 ⇒ 不应重收。
        $php = $moduleDir . '/Controller/Index.php';
        \touch($php, \time() + 120);
        self::assertSame([], $fingerprint->changedModules());
    }

    public function testContentChangeWithSameMtimeAndSizeIsReported(): void
    {
        $moduleDir = $this->makeModule('Acme_Sneaky');
        $php = $moduleDir . '/Controller/Index.php';
        \file_put_contents($php, "<?php\n// a\n");
        $mtime = \time() - 60;
        \touch($php, $mtime);
        $fingerprint = new I18nCollectFingerprint($this->stateFile, ['Acme_Sneaky' => $moduleDir]);
        $fingerprint->remember(['Acme_Sneaky']);
        self::assertSame([], $fingerprint->changedModules());

        // 内容变了，但字节数与 mtime 都保持不变：内容哈希必须能发现。
        \file_put_contents($php, "<?php\n// b\n");
        \touch($php, $mtime);
        self::assertSame(['Acme_Sneaky'], $fingerprint->changedModules());
    }

    public function testLegacyV1StateMigratesWithoutFullRecollect(): void
    {
        $stable = $this->makeModule('Acme_LegacyStable');
        $changed = $this->makeModule('Acme_LegacyChanged');
        // 旧版 v1 指纹公式：sha256("1|max_mtime|file_count|total_bytes")
        $legacyFingerprint = static function (string $dir): string {
            $maxMtime = 0;
            $count = 0;
            $bytes = 0;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    static fn (\SplFileInfo $f): bool => true,
                ),
            );
            foreach ($iterator as $file) {
                $stat = @\stat($file->getPathname());
                if (!\is_array($stat)) {
                    continue;
                }
                $maxMtime = \max($maxMtime, (int)$stat['mtime']);
                $count++;
                $bytes += (int)$stat['size'];
            }

            return \hash('sha256', '1|' . $maxMtime . '|' . $count . '|' . $bytes);
        };
        \mkdir(\dirname($this->stateFile), 0777, true);
        \file_put_contents($this->stateFile, \json_encode([
            'version' => 1,
            'updated_at' => '2027-01-01T00:00:00+08:00',
            'modules' => [
                'Acme_LegacyStable' => [
                    'fingerprint' => $legacyFingerprint($stable),
                    'max_mtime' => 0,
                    'file_count' => 0,
                    'total_bytes' => 0,
                    'collected_at' => '2027-01-01T00:00:00+08:00',
                ],
                'Acme_LegacyChanged' => [
                    'fingerprint' => 'deadbeef-not-matching',
                    'max_mtime' => 0,
                    'file_count' => 0,
                    'total_bytes' => 0,
                    'collected_at' => '2027-01-01T00:00:00+08:00',
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $fingerprint = new I18nCollectFingerprint(
            $this->stateFile,
            ['Acme_LegacyStable' => $stable, 'Acme_LegacyChanged' => $changed],
        );
        self::assertSame(['Acme_LegacyChanged'], $fingerprint->changedModules());
        // 迁移后状态升级为 v2，未变化模块已写入内容哈希指纹（变化模块仍待收集）。
        $state = \json_decode((string)\file_get_contents($this->stateFile), true);
        self::assertSame(2, (int)($state['version'] ?? 0));
        self::assertIsArray($state['modules']['Acme_LegacyStable']['files'] ?? null);
        self::assertSame(['Acme_LegacyChanged'], $fingerprint->changedModules());
    }

    private function makeModule(string $name): string
    {
        $dir = $this->root . '/' . $name;
        \mkdir($dir . '/Controller', 0777, true);
        \mkdir($dir . '/view/templates', 0777, true);
        \mkdir($dir . '/i18n', 0777, true);
        \file_put_contents($dir . '/Controller/Index.php', "<?php\n");
        \file_put_contents($dir . '/view/templates/index.phtml', '<lang>视图</lang>');
        \file_put_contents($dir . '/i18n/zh_Hans_CN.csv', "原词,译文,{$name}\n");

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if ($dir === '' || !\is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @\rmdir($file->getPathname());
                continue;
            }
            @\unlink($file->getPathname());
        }
        @\rmdir($dir);
    }
}
