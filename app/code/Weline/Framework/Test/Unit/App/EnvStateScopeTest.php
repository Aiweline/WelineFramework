<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;

/**
 * env 档案状态命名空间：默认 env.php 落 `var/`；其它档案（如协助预热临时库环境）
 * 落 `var/env-scope/{scope}/`，同名档案路径不同则命名空间不同，互不串数据。
 */
final class EnvStateScopeTest extends TestCase
{
    public function testDefaultEnvFileHasEmptyScopeAndPlainVarPath(): void
    {
        self::assertSame('', Env::stateScopeForFile(Env::path_ENV_FILE));
        self::assertSame(
            \str_replace('/', \DIRECTORY_SEPARATOR, \rtrim((string)BP, '/\\') . '/var/theme-update/current.json'),
            Env::scopedVarPath('theme-update/current.json', '')
        );
    }

    public function testProfileScopeIsReadableAndPathBound(): void
    {
        $a = Env::stateScopeForFile('/srv/a/var/fpc-warm/playinginchina.warm.env.php');
        $b = Env::stateScopeForFile('/srv/b/var/fpc-warm/playinginchina.warm.env.php');

        self::assertMatchesRegularExpression('/^playinginchina-warm-[0-9a-f]{10}$/', $a);
        self::assertNotSame($a, $b, '不同路径的同名档案必须隔离');
        self::assertSame($a, Env::stateScopeForFile('/srv/a/var/fpc-warm/playinginchina.warm.env.php'));
    }

    public function testScopedVarPathNestsUnderEnvScope(): void
    {
        $path = Env::scopedVarPath('/deploy/publish_state.json', 'pic-0123456789');

        self::assertSame(
            \str_replace('/', \DIRECTORY_SEPARATOR, \rtrim((string)BP, '/\\') . '/var/env-scope/pic-0123456789/deploy/publish_state.json'),
            $path
        );
    }
}
