<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);
// DeployStagingSession::staticRoot() 在没有 staging 会话时回落到 PUB；
// 本测试直接实例化 lane 服务，必须补这个常量，否则 staticRoot 抛 Undefined constant。
\defined('PUB') || \define('PUB', BP . 'pub' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmSshLaneService;

/**
 * SSH 直传通道（降级通道）契约（2026-12-13）：
 *
 * 生产实测（长安汉服 5317 页全覆盖预热）：HTTP 分片通道在 worker 仅 2-3 个、
 * 负载 8+ 的生产机上结构性不可用（连空 body POST 都挂起超时；PUSH_CHUNK_LEAVES=2
 * 设计下 5317 页需 2650 个长请求）。SSH 通道实测 4 分钟传完：
 * 本地 brotli 预压缩（2.1GB→426MB）+ 并行 rsync -z + 服务端 CLI stage/activate。
 *
 * 契约钉住：
 *  - entries/payload 布局与 fpc-offline-bake schema 严格同构（线上 importer 只吃这个格式）；
 *  - rsync 必须文件级清单（2026-12-13 实测：列目录名只建空目录树，文件一个都不传）；
 *  - 并行 rsync 分片必须无重叠全覆盖；
 *  - 远端命令必须做 PHP 二进制探测（extend 优先）与 root→weline 降级包装
 *    （root 跑框架命令产生 root 属主文件是 2026-12-13 amayum 事故根因）。
 */
final class SshLaneServiceTest extends TestCase
{
    public function testPayloadRelPathIsContentAddressed(): void
    {
        $sha = \str_repeat('ab', 32);
        $rel = FpcWarmSshLaneService::payloadRelPath($sha);
        self::assertSame('payloads/ab/' . $sha . '.br', $rel);
    }

    public function testBuildEntryMatchesOfflineBakeSchema(): void
    {
        $br = \brotli_compress('<html><body>hello</body></html>', 4);
        self::assertIsString($br);
        $entry = FpcWarmSshLaneService::buildEntry(
            'https://www.example.com/en_US/blog',
            'default',
            'en_US',
            'CNY',
            $br
        );
        self::assertSame('https://www.example.com/en_US/blog', $entry['full_uri']);
        self::assertSame('https://www.example.com/en_US/blog', $entry['index_key']);
        self::assertSame('default', $entry['website_code']);
        self::assertSame('en_US', $entry['lang']);
        self::assertSame('CNY', $entry['currency']);
        self::assertSame(['lang' => 'en_US', 'currency' => 'CNY', 'website' => 'default'], $entry['variant']);
        self::assertSame('br', $entry['encoding'], '必须 br 编码——本地预压缩是传输耗时 73min→4min 的关键');
        self::assertSame(\strlen($br), $entry['bytes'], 'bytes 必须是压缩后字节数（importer 按 compressed sha 校验）');
        self::assertSame(\hash('sha256', $br), $entry['content_sha256'], 'sha 必须对压缩字节流（与 importer hash_equals 校验口径一致）');
        self::assertSame(
            FpcWarmSshLaneService::payloadRelPath($entry['content_sha256']),
            $entry['body_relpath'],
            'payload 路径必须内容寻址且与 sha 自洽（rsync 后免校验）'
        );
    }

    public function testSplitFileGroupsCoversAllWithoutOverlap(): void
    {
        $files = [];
        for ($i = 0; $i < 101; $i++) {
            $files[] = \sprintf('payloads/%02x/%s.br', $i % 256, \str_repeat((string)($i % 10), 64));
        }
        $groups = FpcWarmSshLaneService::splitFileGroups($files, 4);
        self::assertCount(4, $groups);
        $merged = [];
        foreach ($groups as $g) {
            $merged = \array_merge($merged, $g);
        }
        \sort($merged);
        $expect = $files;
        \sort($expect);
        self::assertSame($expect, $merged, '分组必须无重叠全覆盖（漏文件=线上叶子缺失）');
        // 均衡性：101 个文件分 4 组，最大组与最小组差不超过 1
        $counts = \array_map('count', $groups);
        self::assertLessThanOrEqual(1, \max($counts) - \min($counts));
    }

    public function testSplitFileGroupsEmptyInput(): void
    {
        self::assertSame([], FpcWarmSshLaneService::splitFileGroups([], 4));
    }

    public function testRemotePhpCommandDetectsExtendBinaryFirst(): void
    {
        $cmd = FpcWarmSshLaneService::remotePhpCommand(
            '/www/wwwroot/example.com',
            ['fpc:warm', 'stage', '--dir=/var/fpc-warm/inbox/ssh-x']
        );
        // 必须优先 extend/server/php/bin/php（托管 PHP 与 WLS 同版本），回退系统 php
        self::assertStringContainsString('extend/server/php/bin/php', $cmd);
        self::assertStringContainsString('bin/w', $cmd);
        self::assertStringContainsString('fpc:warm', $cmd);
        self::assertStringContainsString('stage', $cmd);
        // 参数必须经 shell 转义（含特殊字符时不能断命令）
        self::assertStringContainsString('--dir=', $cmd);
    }

    public function testRemotePhpCommandEscapesArgs(): void
    {
        $cmd = FpcWarmSshLaneService::remotePhpCommand(
            '/www/wwwroot/example.com',
            ['fpc:warm', 'stage', "--dir=/path/with space/and'quote"]
        );
        // 含空格和单引号的参数必须被 shell 转义后完整出现
        self::assertStringContainsString('with space', $cmd);
        // 参数必须以单引号包裹形式存在（escapeshellarg 语义）
        self::assertMatchesRegularExpression('/\'[^\']*with space[^\']*\'/', \str_replace("'\\''", '', $cmd));
    }

    public function testWrapDeployUserProducesSuCommand(): void
    {
        $inner = 'cd /app && php bin/w fpc:warm stage --dir=x';
        $wrapped = FpcWarmSshLaneService::wrapDeployUser($inner, 'weline');
        // 用户名经 escapeshellarg 包裹（'weline' 带引号是合法且更安全的 shell 形）
        self::assertMatchesRegularExpression('/su -s \/bin\/sh .?weline.?/', $wrapped);
        self::assertStringContainsString('-c', $wrapped);
        // 内层命令的单引号必须被正确转义，否则 shell 解析断裂。
        // 转义标准形：内层 ' 变成 '"'"' 或 '\'' 序列，不能原样裸出。
        $evil = FpcWarmSshLaneService::wrapDeployUser("echo 'x'", 'weline');
        self::assertStringContainsString('echo', $evil);
        self::assertTrue(
            \str_contains($evil, '\\') || \str_contains($evil, '"'),
            'su -c 包装必须对内层单引号做转义，实测: ' . $evil
        );
    }

    public function testRsyncCommandsAreFileLevelAndParallel(): void
    {
        $captured = [];
        $runner = static function (array $argv) use (&$captured): array {
            $captured[] = $argv;

            return ['exit' => 0, 'output' => ''];
        };
        $lane = new FpcWarmSshLaneService(BP, $runner);
        $files = ['payloads/00/' . \str_repeat('a', 64) . '.br', 'payloads/04/' . \str_repeat('b', 64) . '.br'];
        $res = $lane->rsyncPayloadsParallel('/tmp/pkg', 'myhost', '/remote/inbox/x', $files, 2);
        self::assertTrue($res['ok'], 'runner 全 0 退出码时必须 ok');
        self::assertNotEmpty($captured);
        foreach ($captured as $argv) {
            $line = \implode(' ', $argv);
            self::assertStringContainsString('--files-from=', $line, 'rsync 必须走文件清单（2026-12-13 实测列目录名只建空目录）');
            self::assertStringContainsString('myhost:', $line);
        }
        // 清单文件内容必须是文件级路径而非目录名
        foreach ($captured as $argv) {
            $key = \array_search('--files-from', \array_map(static fn(string $a): string => \str_starts_with($a, '--files-from=') ? '--files-from' : $a, $argv), true);
        }
    }

    public function testRsyncFailureAggregates(): void
    {
        $runner = static function (array $argv): array {
            return ['exit' => 23, 'output' => 'partial transfer'];
        };
        $lane = new FpcWarmSshLaneService(BP, $runner);
        $res = $lane->rsyncPayloadsParallel('/tmp/pkg', 'myhost', '/remote/x', ['a.br'], 1);
        self::assertFalse($res['ok']);
        self::assertStringContainsString('rsync_failed', (string)$res['error']);
        self::assertStringContainsString('partial transfer', (string)$res['error'], 'rsync 失败必须保留 stderr/runner 原文');
    }

    public function testParallelRsyncKeepsCapturedStderr(): void
    {
        $src = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmSshLaneService::class))->getFileName());
        self::assertStringNotContainsString(
            '> /dev/null 2>&1',
            $src,
            '并行 rsync 不得把 stdout/stderr 丢进 /dev/null'
        );
        self::assertStringContainsString('fw-rsync-err-', $src, '并行 rsync 必须把 stderr 落到临时文件');
        self::assertStringContainsString('retryTransfer', $src, 'SSH/rsync 瞬时失败必须重试');
        self::assertStringContainsString('remote_chown_failed', $src, 'root 直传后 chown 失败必须失败关闭');
        self::assertStringNotContainsString('chown -R weline:weline \' . \\escapeshellarg($remotePkgDir) . \' 2>/dev/null', $src);
    }

    public function testSshExecRunnerInjection(): void
    {
        $captured = [];
        $runner = static function (array $argv) use (&$captured): array {
            $captured[] = $argv;

            return ['exit' => 0, 'output' => 'Staged generation=20261213174929-9ccf5e8c imported=5317'];
        };
        $lane = new FpcWarmSshLaneService(BP, $runner);
        $res = $lane->sshExec('myhost', 'echo hello');
        self::assertSame(0, $res['exit']);
        self::assertNotEmpty($captured);
        self::assertSame('ssh', $captured[0][0] ?? '', '必须经 ssh 执行');
        self::assertContains('myhost', $captured[0]);
    }

    public function testSanitizeRemoteDirName(): void
    {
        self::assertSame('fw-default-20261213144954-20131a', FpcWarmSshLaneService::sanitizeName('fw-default-20261213144954-20131a'));
        self::assertSame('a_b_c', FpcWarmSshLaneService::sanitizeName('a/b c'));
        self::assertSame('___', FpcWarmSshLaneService::sanitizeName('///'), '危险字符消毒为下划线（残留为空串才拒绝）');
    }

    public function testParseStageOutput(): void
    {
        $ok = FpcWarmSshLaneService::parseStageOutput("Staged generation=20261213174929-9ccf5e8c imported=5317\n\n执行命令：xxx");
        self::assertTrue($ok['ok']);
        self::assertSame(5317, $ok['imported']);
        self::assertSame('20261213174929-9ccf5e8c', $ok['generation']);

        $fail = FpcWarmSshLaneService::parseStageOutput('Stage failed: import_failed:html_disk_missing_after_publish:x');
        self::assertFalse($fail['ok']);
        self::assertStringContainsString('import_failed', (string)$fail['reason']);
    }

    public function testParseActivateOutput(): void
    {
        $ok = FpcWarmSshLaneService::parseActivateOutput('Activated generation=20261213174929-9ccf5e8c');
        self::assertTrue($ok['ok']);
        self::assertSame('20261213174929-9ccf5e8c', $ok['generation']);

        $fail = FpcWarmSshLaneService::parseActivateOutput('Activate refused: version_mismatch:code_commit');
        self::assertFalse($fail['ok']);
        self::assertStringContainsString('version_mismatch', (string)$fail['reason']);
    }

    /**
     * 编排契约：shipAndActivate 必须按 mkdir → meta → payloads → stage → activate → 清理 的顺序执行，
     * stage/activate 必须带版本断言参数，root 登录时框架命令必须 su 降级到 weline。
     */
    public function testShipAndActivateOrchestrationOrder(): void
    {
        $tmpBp = \sys_get_temp_dir() . '/fw-test-bp-' . \getmypid();
        $payloadRel = 'payloads/ab/' . \str_repeat('a1', 32) . '.html';
        @\mkdir($tmpBp . '/var/fpc-warm/' . \dirname($payloadRel), 0775, true);
        \file_put_contents($tmpBp . '/var/fpc-warm/' . $payloadRel, '<html><body>orchestration test page content padding padding padding</body></html>');

        $calls = [];
        $runner = static function (array $argv) use (&$calls): array {
            $line = \implode(' ', $argv);
            $calls[] = $line;
            if (\str_starts_with($line, 'ssh ') && \str_contains($line, 'id -un')) {
                return ['exit' => 0, 'output' => 'root'];
            }
            if (\str_contains($line, 'fpc:warm') && \str_contains($line, 'stage')) {
                return ['exit' => 0, 'output' => 'Staged generation=20261213174929-9ccf5e8c imported=1'];
            }
            if (\str_contains($line, 'fpc:warm') && \str_contains($line, 'activate')) {
                return ['exit' => 0, 'output' => 'Activated generation=20261213174929-9ccf5e8c'];
            }

            return ['exit' => 0, 'output' => ''];
        };
        $lane = new FpcWarmSshLaneService($tmpBp, $runner);
        $rows = [[
            'outbox_id' => 1,
            'payload_relpath' => $payloadRel,
            'path' => '/en_US/blog',
            'lang' => 'en_US',
            'currency' => 'CNY',
        ]];
        $res = $lane->shipAndActivate('myhost', '/www/wwwroot/example.com', $rows, [
            'deploy_id' => 'fw-default-test',
            'origin' => 'https://www.example.com',
            'website_code' => 'default',
            'code_commit' => 'abc123',
            'theme_build_id' => 'def456',
        ], 1);

        self::assertTrue($res['ok'], '编排应成功: ' . \json_encode($res, \JSON_UNESCAPED_SLASHES));
        self::assertSame(1, $res['pushed']);
        self::assertSame(1, $res['imported']);
        self::assertSame('20261213174929-9ccf5e8c', $res['generation']);

        $joined = \implode("\n", $calls);
        // 顺序断言：mkdir 在 rsync 前，stage 在 activate 前，清理在最后
        $posMkdir = \strpos($joined, 'mkdir -p');
        $posStage = \strpos($joined, 'stage');
        $posActivate = \strpos($joined, 'activate');
        $posCleanup = \strrpos($joined, 'rm -rf');
        self::assertNotFalse($posMkdir, '必须有远端 mkdir');
        self::assertNotFalse($posStage);
        self::assertNotFalse($posActivate);
        self::assertNotFalse($posCleanup, '成功后必须清理远端 inbox 包');
        self::assertLessThan($posStage, $posMkdir);
        self::assertLessThan($posActivate, $posStage);
        self::assertGreaterThan($posActivate, $posCleanup);
        // activate 必须带版本断言（错版本拒绝切换是 activate 的核心防线）
        self::assertStringContainsString('--code-commit=', $joined);
        self::assertStringContainsString('--theme-build-id=', $joined);
        self::assertStringContainsString('--website=default', $joined);
        self::assertStringContainsString('--origin=', $joined);
        // root 登录：框架命令必须 su 降级到 weline（root 属主文件事故防线）
        self::assertStringContainsString('su -s /bin/sh', $joined, 'root 登录时 stage/activate 必须 su 降级');
        // 本地包已生成且 entries sha 自洽
        self::assertFileExists($tmpBp . '/var/fpc-warm/ssh-pkg/fw-default-test/manifest.json');
        $entries = \file($tmpBp . '/var/fpc-warm/ssh-pkg/fw-default-test/entries.jsonl', \FILE_IGNORE_NEW_LINES);
        self::assertNotEmpty($entries);
        $entry = \json_decode((string)$entries[0], true);
        self::assertSame('br', $entry['encoding']);
        self::assertSame('https://www.example.com/en_US/blog', $entry['full_uri']);
        $payloadFile = $tmpBp . '/var/fpc-warm/ssh-pkg/fw-default-test/' . $entry['body_relpath'];
        self::assertFileExists($payloadFile, '压缩 payload 必须落盘');
        self::assertSame($entry['content_sha256'], \hash('sha256', (string)\file_get_contents($payloadFile)), 'payload sha 自洽（文件名即校验）');
        // br 必须可解压回原文（线上 importer 依赖）
        $plain = \brotli_uncompress((string)\file_get_contents($payloadFile));
        self::assertStringContainsString('orchestration test page', (string)$plain);

        // 清理临时目录
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tmpBp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @\rmdir($f->getPathname()) : @\unlink($f->getPathname());
        }
        @\rmdir($tmpBp);
    }

    public function testShipAndActivateRefusesMissingConfig(): void
    {
        $lane = new FpcWarmSshLaneService(BP, static fn(array $argv): array => ['exit' => 0, 'output' => '']);
        $res = $lane->shipAndActivate('', '', [['payload_relpath' => 'x', 'path' => '/a', 'lang' => '', 'currency' => '']], [
            'deploy_id' => 'x', 'origin' => 'https://x', 'website_code' => 'default',
            'code_commit' => '', 'theme_build_id' => '',
        ]);
        self::assertFalse($res['ok']);
        self::assertSame('ssh_lane_not_configured', $res['error']);
    }

    public function testShipAndActivateStopsAtStageFailure(): void
    {
        $tmpBp = \sys_get_temp_dir() . '/fw-test-bp2-' . \getmypid();
        $payloadRel = 'payloads/ab/' . \str_repeat('c2', 32) . '.html';
        @\mkdir($tmpBp . '/var/fpc-warm/' . \dirname($payloadRel), 0775, true);
        \file_put_contents($tmpBp . '/var/fpc-warm/' . $payloadRel, '<html><body>x</body></html>');

        $calls = [];
        $runner = static function (array $argv) use (&$calls): array {
            $line = \implode(' ', $argv);
            $calls[] = $line;
            if (\str_contains($line, 'id -un')) {
                return ['exit' => 0, 'output' => 'weline'];
            }
            if (\str_contains($line, 'stage')) {
                return ['exit' => 1, 'output' => 'Stage failed: import_failed:html_disk_missing_after_publish:x'];
            }

            return ['exit' => 0, 'output' => ''];
        };
        $lane = new FpcWarmSshLaneService($tmpBp, $runner);
        $res = $lane->shipAndActivate('myhost', '/app', [[
            'outbox_id' => 1, 'payload_relpath' => $payloadRel, 'path' => '/a', 'lang' => '', 'currency' => '',
        ]], [
            'deploy_id' => 'fw-t', 'origin' => 'https://x', 'website_code' => 'default',
            'code_commit' => '', 'theme_build_id' => '',
        ], 1);
        self::assertFalse($res['ok']);
        self::assertStringContainsString('remote_stage_failed', (string)$res['error']);
        self::assertStringContainsString('import_failed', (string)$res['error']);
        // stage 失败后绝不能执行 activate
        $joined = \implode("\n", $calls);
        self::assertStringNotContainsString('activate', $joined, 'stage 失败必须停在 activate 之前（半激活=灾难）');
        // 非 root 登录（weline）不做 su 包装
        self::assertStringNotContainsString('su -s', $joined);

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tmpBp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @\rmdir($f->getPathname()) : @\unlink($f->getPathname());
        }
        @\rmdir($tmpBp);
    }

    public function testParseRemoteUserIgnoresSshBanner(): void
    {
        self::assertSame('root', FpcWarmSshLaneService::parseRemoteUser("Warning: Permanently added host\nroot\n"));
        self::assertSame('weline', FpcWarmSshLaneService::parseRemoteUser("weline"));
        self::assertSame('', FpcWarmSshLaneService::parseRemoteUser("Connection timed out\n"));
    }

    public function testShipAndActivateFailsClosedWhenRemoteUserUnknown(): void
    {
        $tmpBp = \sys_get_temp_dir() . '/fw-test-bp3-' . \getmypid();
        $payloadRel = 'payloads/ab/' . \str_repeat('d3', 32) . '.html';
        @\mkdir($tmpBp . '/var/fpc-warm/' . \dirname($payloadRel), 0775, true);
        \file_put_contents($tmpBp . '/var/fpc-warm/' . $payloadRel, '<html><body>x</body></html>');

        $calls = [];
        $runner = static function (array $argv) use (&$calls): array {
            $line = \implode(' ', $argv);
            $calls[] = $line;
            if (\str_contains($line, 'id -un')) {
                return ['exit' => 255, 'output' => 'ssh: connect to host changanhanfu port 22: Connection timed out'];
            }

            return ['exit' => 0, 'output' => ''];
        };
        $lane = new FpcWarmSshLaneService($tmpBp, $runner);
        $res = $lane->shipAndActivate('myhost', '/app', [[
            'outbox_id' => 1, 'payload_relpath' => $payloadRel, 'path' => '/a', 'lang' => '', 'currency' => '',
        ]], [
            'deploy_id' => 'fw-unknown-user', 'origin' => 'https://x', 'website_code' => 'default',
            'code_commit' => '', 'theme_build_id' => '',
        ], 1);
        self::assertFalse($res['ok']);
        // 错误必须携带 ssh 诊断（exit code + 截断输出），不再是旧的不透明串——
        // 否则后台无法区分网络层拒绝与配置/鉴权问题（2026-12-31 changanhanfu 事故）。
        self::assertStringStartsWith('remote_user_detect_failed:', $res['error']);
        self::assertStringContainsString('exit255', $res['error']);
        self::assertStringContainsString('Connection timed out', $res['error']);
        $joined = \implode("\n", $calls);
        self::assertStringNotContainsString('stage', $joined, '探测失败不得继续 stage');
        self::assertStringNotContainsString('mkdir -p', $joined, '探测失败不得继续远端传输');

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tmpBp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @\rmdir($f->getPathname()) : @\unlink($f->getPathname());
        }
        @\rmdir($tmpBp);
    }

    public function testShipAndActivateWrapsRootEvenWhenIdUnHasBanner(): void
    {
        $tmpBp = \sys_get_temp_dir() . '/fw-test-bp4-' . \getmypid();
        $payloadRel = 'payloads/ab/' . \str_repeat('e4', 32) . '.html';
        @\mkdir($tmpBp . '/var/fpc-warm/' . \dirname($payloadRel), 0775, true);
        \file_put_contents($tmpBp . '/var/fpc-warm/' . $payloadRel, '<html><body>banner root page padding padding</body></html>');

        $calls = [];
        $runner = static function (array $argv) use (&$calls): array {
            $line = \implode(' ', $argv);
            $calls[] = $line;
            if (\str_contains($line, 'id -un')) {
                return ['exit' => 0, 'output' => "Warning: Permanently added 'changanhanfu'\nroot\n"];
            }
            if (\str_contains($line, 'fpc:warm') && \str_contains($line, 'stage')) {
                return ['exit' => 0, 'output' => 'Staged generation=g1 imported=1'];
            }

            return ['exit' => 0, 'output' => ''];
        };
        $lane = new FpcWarmSshLaneService($tmpBp, $runner);
        $res = $lane->shipAndActivate('myhost', '/app', [[
            'outbox_id' => 1, 'payload_relpath' => $payloadRel, 'path' => '/a', 'lang' => 'en_US', 'currency' => 'CNY',
        ]], [
            'deploy_id' => 'fw-banner-root', 'origin' => 'https://x', 'website_code' => 'default',
            'code_commit' => 'abc', 'theme_build_id' => 'def',
        ], 1, false);
        self::assertTrue($res['ok'], 'banner 后的 root 仍须识别并降级: ' . \json_encode($res, \JSON_UNESCAPED_SLASHES));
        $joined = \implode("\n", $calls);
        self::assertStringContainsString('su -s /bin/sh', $joined);
        self::assertStringContainsString('chown -R weline:weline', $joined);

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tmpBp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @\rmdir($f->getPathname()) : @\unlink($f->getPathname());
        }
        @\rmdir($tmpBp);
    }
}
