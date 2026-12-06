<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Skill;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Skill\ShellSkill;

/**
 * flow49 venv 优先回归契约（run133 n1 实测立法）：
 * 生产脚本按惯例裸调 `python3`，宿主 PATH 首位是 homebrew python（缺
 * psycopg2/numpy/scipy/PIL），团队依赖装在 workspace/.venv。ShellSkill 必须
 * 把 <workspace>/.venv/bin 前置到命令 PATH，裸 python3 才落到全依赖解释器，
 * 避免模型逐轮探测 .venv 路径烧穿迭代预算。
 */
final class ShellSkillPathPrefixTest extends TestCase
{
    private string $ws;

    protected function setUp(): void
    {
        $this->ws = sys_get_temp_dir() . '/shell-path-' . getmypid() . '-' . uniqid();
        mkdir($this->ws . '/.venv/bin', 0775, true);
    }

    protected function tearDown(): void
    {
        @rmdir($this->ws . '/.venv/bin');
        @rmdir($this->ws . '/.venv');
        @rmdir($this->ws);
    }

    public function testVenvBinPrependedWhenPresent(): void
    {
        $out = ShellSkill::prependPathPrefixes('python3 x.py', $this->ws);
        $this->assertStringStartsWith('export PATH=', $out);
        $this->assertStringContainsString(rtrim($this->ws, '/') . '/.venv/bin', $out);
        $this->assertStringEndsWith('python3 x.py', $out);
    }

    public function testVenvPrefixComesBeforeHomebrewOnDarwin(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('darwin-only ordering check');
        }
        $out = ShellSkill::prependPathPrefixes('python3 x.py', $this->ws);
        $venvPos = strpos($out, rtrim($this->ws, '/') . '/.venv/bin');
        $brewPos = strpos($out, '/opt/homebrew/bin');
        $this->assertNotFalse($venvPos, 'venv/bin 必须出现在 PATH 前缀');
        if ($brewPos !== false) {
            $this->assertLessThan($brewPos, $venvPos, 'venv/bin 必须排在 homebrew 之前（裸 python3 优先落到 venv）');
        }
    }

    public function testNoVenvLeavesCommandShapeOrAddsOnlyHomebrew(): void
    {
        $noVenv = sys_get_temp_dir() . '/shell-novenv-' . getmypid() . '-' . uniqid();
        mkdir($noVenv, 0775, true);
        try {
            $out = ShellSkill::prependPathPrefixes('ls -la', $noVenv);
            // 无 venv：命令不含该工作区 venv 前缀；命令体必须保留
            $this->assertStringNotContainsString($noVenv . '/.venv/bin', $out);
            $this->assertStringEndsWith('ls -la', $out);
        } finally {
            @rmdir($noVenv);
        }
    }

    public function testIdempotentWhenVenvAlreadyInPath(): void
    {
        $venvBin = rtrim($this->ws, '/') . '/.venv/bin';
        $original = (string)getenv('PATH');
        putenv('PATH=' . $venvBin . ':' . $original);
        try {
            $out = ShellSkill::prependPathPrefixes('python3 x.py', $this->ws);
            // 已在 PATH：不得重复加 venv 前缀（幂等）
            $this->assertStringNotContainsString("export PATH=" . escapeshellarg($venvBin . ':' . $venvBin), $out);
        } finally {
            putenv('PATH=' . $original);
        }
    }
}
