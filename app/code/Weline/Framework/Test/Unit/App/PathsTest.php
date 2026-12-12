<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Framework\App\Env\Paths;

/**
 * P11 第二批：Paths 只回答目录在哪；Env 门面签名不变。
 */
final class PathsTest extends TestCase
{
    public function testVarDirMatchesBootstrapConstant(): void
    {
        self::assertSame((string)\constant('VAR_DIR'), Paths::varDir());
        self::assertSame(Paths::varDir(), Env::varDir());
    }

    public function testBackupDirIsUnderVarDir(): void
    {
        self::assertSame(
            \rtrim(Paths::varDir(), '/\\') . \DIRECTORY_SEPARATOR . 'backup' . \DIRECTORY_SEPARATOR,
            Paths::backupDir()
        );
        self::assertSame(Paths::backupDir(), Env::backupDir());
    }

    public function testPublicDirectoriesAreUnderPubDir(): void
    {
        $pub = \rtrim(Paths::pubDir(), '/\\') . \DIRECTORY_SEPARATOR;

        self::assertSame($pub . 'upload' . \DIRECTORY_SEPARATOR, Paths::uploadDir());
        self::assertSame($pub . 'media' . \DIRECTORY_SEPARATOR, Paths::mediaDir());
        self::assertSame(Paths::uploadDir(), Env::uploadDir());
        self::assertSame(Paths::mediaDir(), Env::mediaDir());
    }

    public function testMediaDirPrefersBootstrapConstant(): void
    {
        self::assertSame((string)\constant('MEDIA_DIR'), Paths::mediaDir());
    }
}
