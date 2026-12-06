<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Service\ProjectWorkspaceService;

final class ProjectWorkspaceServiceTest extends TestCase
{
    private string $root;
    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/ws_test_' . bin2hex(random_bytes(4));
        $this->outside = sys_get_temp_dir() . '/ws_out_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/sub/deep', 0755, true);
        mkdir($this->outside, 0755, true);
        file_put_contents($this->root . '/a.txt', 'hello');
        file_put_contents($this->outside . '/secret.txt', 'secret');
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->root);
        $this->rrmdir($this->outside);
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    /* ---------- resolvePath 路径围栏 ---------- */

    public function testResolvePathAllowsInsideRoot(): void
    {
        $p = ProjectWorkspaceService::resolvePath($this->root, 'a.txt', true);
        $this->assertNotNull($p);
        $this->assertStringEndsWith('/a.txt', $p);
        $this->assertStringStartsWith(realpath($this->root), $p);
    }

    public function testResolvePathResolvesRelativeAgainstRoot(): void
    {
        $p = ProjectWorkspaceService::resolvePath($this->root, 'sub/deep/../a.txt', true);
        $this->assertNotNull($p);
        $this->assertStringEndsWith('/a.txt', $p);
    }

    public function testResolvePathRejectsDotDotEscape(): void
    {
        $p = ProjectWorkspaceService::resolvePath($this->root, '../../etc/passwd', true);
        $this->assertNull($p);
    }

    public function testResolvePathRejectsAbsoluteOutside(): void
    {
        $p = ProjectWorkspaceService::resolvePath($this->root, $this->outside . '/secret.txt', true);
        $this->assertNull($p);
    }

    public function testResolvePathAllowsOutsideWhenSandboxOff(): void
    {
        $p = ProjectWorkspaceService::resolvePath($this->root, $this->outside . '/secret.txt', false);
        $this->assertNotNull($p);
        $this->assertStringEndsWith('secret.txt', $p);
    }

    public function testResolvePathAllowsNonexistentInsidePath(): void
    {
        $p = ProjectWorkspaceService::resolvePath($this->root, 'sub/newdir/file.txt', true);
        $this->assertNotNull($p);
        $this->assertStringEndsWith('/sub/newdir/file.txt', $p);
    }

    public function testResolvePathRejectsSymlinkEscape(): void
    {
        $link = $this->root . '/escape';
        symlink($this->outside, $link);
        $p = ProjectWorkspaceService::resolvePath($this->root, 'escape/secret.txt', true);
        $this->assertNull($p);
        unlink($link);
    }

    public function testResolvePathEmptyAndNull(): void
    {
        $this->assertNull(ProjectWorkspaceService::resolvePath($this->root, '', true));
        $this->assertNull(ProjectWorkspaceService::resolvePath($this->root, '   ', true));
    }

    /* ---------- resolveCwd ---------- */

    public function testResolveCwdDefaultsToRoot(): void
    {
        $r = ProjectWorkspaceService::resolveCwd($this->root, null, true);
        $this->assertNull($r['error']);
        $this->assertSame(realpath($this->root), $r['cwd']);
    }

    public function testResolveCwdInsideSubdir(): void
    {
        $r = ProjectWorkspaceService::resolveCwd($this->root, 'sub', true);
        $this->assertNull($r['error']);
        $this->assertStringEndsWith('/sub', (string)$r['cwd']);
    }

    public function testResolveCwdRejectsOutside(): void
    {
        $r = ProjectWorkspaceService::resolveCwd($this->root, $this->outside, true);
        $this->assertNotNull($r['error']);
        $this->assertNull($r['cwd']);
    }

    public function testResolveCwdRejectsNonDirectory(): void
    {
        $r = ProjectWorkspaceService::resolveCwd($this->root, 'a.txt', true);
        $this->assertNotNull($r['error']);
    }

    /* ---------- resolveCwd 白名单（BUG-153） ---------- */

    public function testResolveCwdAllowsWhitelistedOutsideDir(): void
    {
        // 站柜语义：cwd 在工作区根外但命中白名单 → 放行（与 FilesystemSkill 同口径）
        $r = ProjectWorkspaceService::resolveCwd($this->root, $this->outside, true, [$this->outside]);
        $this->assertNull($r['error']);
        $this->assertSame(realpath($this->outside), $r['cwd']);
    }

    public function testResolveCwdAllowsWhitelistedSubdir(): void
    {
        mkdir($this->outside . '/dispatch/daily', 0755, true);
        $r = ProjectWorkspaceService::resolveCwd(
            $this->root,
            $this->outside . '/dispatch/daily',
            true,
            [$this->outside]
        );
        $this->assertNull($r['error']);
        $this->assertStringEndsWith('/dispatch/daily', (string)$r['cwd']);
    }

    public function testResolveCwdStillRejectsUnlistedOutside(): void
    {
        // 白名单只含另一个目录时，目标外路径仍拒（白名单不放大）
        $r = ProjectWorkspaceService::resolveCwd($this->root, $this->outside, true, [$this->root . '/sub']);
        $this->assertNotNull($r['error']);
        $this->assertNull($r['cwd']);
    }

    public function testResolveCwdRejectsPrefixCollisionOutsideWhitelist(): void
    {
        // 段边界：白名单 /tmp/ws_out_x 不得命中 /tmp/ws_out_xyz（前缀碰撞）
        $collision = $this->outside . '_evil';
        mkdir($collision, 0755, true);
        try {
            $r = ProjectWorkspaceService::resolveCwd($this->root, $collision, true, [$this->outside]);
            $this->assertNotNull($r['error']);
            $this->assertNull($r['cwd']);
        } finally {
            rmdir($collision);
        }
    }

    public function testResolveCwdWhitelistRejectsSymlinkEscape(): void
    {
        // 白名单内符号链接指向更外层：canonicalize 拆穿后不命中白名单 → 仍拒
        $deep = sys_get_temp_dir() . '/ws_deep_' . bin2hex(random_bytes(4));
        mkdir($deep, 0755, true);
        $link = $this->outside . '/esc';
        symlink($deep, $link);
        try {
            // 白名单只授权 outside 本身；outside/esc 解析到 deep（outside 之外）→ 拒
            $r = ProjectWorkspaceService::resolveCwd($this->root, $link, true, [$this->outside]);
            $this->assertNotNull($r['error']);
        } finally {
            unlink($link);
            rmdir($deep);
        }
    }

    public function testResolveCwdRejectionMessageGuidesModel(): void
    {
        // 拒绝文案须带纠偏指引（bare 拒绝实证诱发同 session 连环重试）
        $r = ProjectWorkspaceService::resolveCwd($this->root, $this->outside, true);
        $this->assertStringContainsString('绝对路径', (string)$r['error']);
    }

    /* ---------- normalizeWorkdir ---------- */

    public function testNormalizeWorkdirValid(): void
    {
        $this->assertSame(realpath($this->root), ProjectWorkspaceService::normalizeWorkdir($this->root));
    }

    public function testNormalizeWorkdirEmptyClears(): void
    {
        $this->assertSame('', ProjectWorkspaceService::normalizeWorkdir('  '));
    }

    public function testNormalizeWorkdirRejectsRelativeAndMissing(): void
    {
        $this->assertNull(ProjectWorkspaceService::normalizeWorkdir('relative/path'));
        $this->assertNull(ProjectWorkspaceService::normalizeWorkdir($this->root . '/nope'));
    }

    /* ---------- Seatbelt ---------- */

    public function testSeatbeltProfileContainsGuards(): void
    {
        $profile = ProjectWorkspaceService::seatbeltProfile($this->root);
        $this->assertStringContainsString('(version 1)', $profile);
        $this->assertStringContainsString('(deny file-write*', $profile);
        $this->assertStringContainsString(realpath($this->root), $profile);
        $this->assertStringContainsString('.ssh', $profile);
        $this->assertStringContainsString('Keychains', $profile);
    }

    public function testWrapCommandPlatformAware(): void
    {
        $wrapped = ProjectWorkspaceService::wrapCommand('ls -la', $this->root);
        if (PHP_OS_FAMILY === 'Darwin') {
            $this->assertNotNull($wrapped);
            $this->assertStringContainsString('sandbox-exec', $wrapped);
            $this->assertStringContainsString('ls -la', $wrapped);
        } else {
            $this->assertNull($wrapped);
        }
    }

    /* ---------- Seatbelt 写白名单扩展（BUG-153） ---------- */

    public function testSeatbeltProfileIncludesExtraWritePaths(): void
    {
        // 站柜写授权必须进 seatbelt 写白名单，否则 cwd 放行后重定向落盘仍被 OS 哑拒
        $profile = ProjectWorkspaceService::seatbeltProfile($this->root, [$this->outside]);
        $this->assertStringContainsString(realpath($this->outside), $profile);
    }

    public function testSeatbeltProfileExtraWritePathsKeepsSensitiveDeny(): void
    {
        // 敏感目录 deny 墙与写白名单正交：白名单扩站柜不影响 .ssh/Keychains 防线
        $profile = ProjectWorkspaceService::seatbeltProfile($this->root, [$this->outside]);
        $this->assertStringContainsString('.ssh', $profile);
        $this->assertStringContainsString('deny file-read* file-write*', $profile);
    }

    public function testSeatbeltProfileIgnoresBlankAndDupExtras(): void
    {
        $base = ProjectWorkspaceService::seatbeltProfile($this->root, [$this->outside]);
        $withNoise = ProjectWorkspaceService::seatbeltProfile($this->root, [$this->outside, '', '  ', $this->outside]);
        $this->assertSame($base, $withNoise);
    }

    public function testSeatbeltProfileRejectsRootSlashExtra(): void
    {
        // '/' 作为额外写路径等于关掉写墙——拒绝收纳（防御性纵深）
        $profile = ProjectWorkspaceService::seatbeltProfile($this->root, ['/']);
        // 写白名单 require-not 段不得出现孤立 "/"（root 自身不是 '/' 时）
        $this->assertStringNotContainsString('(require-not (subpath "/"))', $profile);
    }

    /* ---------- resolve() 解析优先级 ---------- */

    public function testResolvePersonalSessionDefaultSandboxOn(): void
    {
        $session = $this->createMock(AgentChatSession::class);
        $session->method('getData')->willReturn(null);
        $session->method('getMetadata')->willReturn([]);

        $ws = (new ProjectWorkspaceService())->resolve(null, $session);
        $this->assertTrue($ws['sandbox']);
        $this->assertSame('session', $ws['source']);
        $this->assertNotEmpty($ws['root']);
    }

    public function testResolvePersonalSessionSandboxOffFromMeta(): void
    {
        $session = $this->createMock(AgentChatSession::class);
        $session->method('getData')->willReturn(null);
        $session->method('getMetadata')->willReturn(['sandbox' => false]);

        $ws = (new ProjectWorkspaceService())->resolve(null, $session);
        $this->assertFalse($ws['sandbox']);
    }

    public function testResolveProjectWorkdirAndSandbox(): void
    {
        $project = $this->createMock(AgentProject::class);
        $project->method('getId')->willReturn(7);
        $project->method('getData')->willReturnCallback(function (string $key) {
            return match ($key) {
                AgentProject::schema_fields_WORKDIR => $this->root,
                AgentProject::schema_fields_SANDBOX => 0,
                default => null,
            };
        });

        $ws = (new ProjectWorkspaceService())->resolve($project, null);
        $this->assertSame(realpath($this->root), $ws['root']);
        $this->assertFalse($ws['sandbox']); // 项目显式关闭沙盒
        $this->assertSame('project', $ws['source']);
        $this->assertSame(7, $ws['project_id']);
    }

    public function testResolveProjectEmptyWorkdirFallsBackToBp(): void
    {
        $project = $this->createMock(AgentProject::class);
        $project->method('getId')->willReturn(8);
        $project->method('getData')->willReturnCallback(function (string $key) {
            return match ($key) {
                AgentProject::schema_fields_WORKDIR => '',
                AgentProject::schema_fields_SANDBOX => 1,
                default => null,
            };
        });

        $ws = (new ProjectWorkspaceService())->resolve($project, null);
        $this->assertTrue($ws['sandbox']);
        $this->assertNotSame('', $ws['root']);
    }
}
