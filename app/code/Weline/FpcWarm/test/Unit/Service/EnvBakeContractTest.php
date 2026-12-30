<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmEnvProfile;
use Weline\Framework\Deploy\StaticBuildId;

/**
 * WELINE_ENV_FILE 整文件替换本机 env.php。烘焙档案必须带上目标站静态发布契约，
 * 否则 HTML 会写入协助方本机 StaticBuildId。
 */
final class EnvBakeContractTest extends TestCase
{
    private string $tmpBp = '';

    protected function setUp(): void
    {
        $this->tmpBp = \sys_get_temp_dir() . '/fpc-warm-bake-contract-' . \bin2hex(\random_bytes(4));
        \mkdir($this->tmpBp . '/var/fpc-warm', 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpBp === '' || !\is_dir($this->tmpBp)) {
            return;
        }
        $files = \glob($this->tmpBp . '/var/fpc-warm/*') ?: [];
        foreach ($files as $file) {
            if (\is_file($file)) {
                \unlink($file);
            }
        }
        @\rmdir($this->tmpBp . '/var/fpc-warm');
        @\rmdir($this->tmpBp . '/var');
        @\rmdir($this->tmpBp);
        StaticBuildId::override(null);
        \putenv('WELINE_STATIC_BUILD_ID');
    }

    public function testWriteAndApplyOriginStaticContract(): void
    {
        $profile = new FpcWarmEnvProfile($this->tmpBp);
        self::assertTrue($profile->write('playinginchina', [
            'host' => 'www.playinginchina.com',
            'origin' => 'https://www.playinginchina.com',
            'database' => [
                'host' => '127.0.0.1',
                'port' => 3306,
                'name' => 'replica',
                'user' => 'u',
                'password' => 'p',
            ],
            'theme_build_id' => '29286669d5db',
            'static_flat_urls' => true,
            'static_rand_version' => false,
            'system_env' => 'prod',
            'system_deploy' => 'prod',
        ]));
        $read = $profile->read('playinginchina');
        self::assertIsArray($read);
        self::assertTrue($read['has_static_contract']);
        self::assertSame('29286669d5db', $read['theme_build_id']);
        self::assertTrue($read['static_flat_urls']);
        self::assertFalse($read['static_rand_version']);
        self::assertSame('prod', $read['system_deploy']);

        $profile->writeWarmClone('playinginchina', 'replica_warmrun');
        self::assertTrue($profile->applyBakeContract('playinginchina', [
            'theme_build_id' => 'aaaaaaaaaaaa',
            'static_flat_urls' => true,
            'static_rand_version' => false,
            'system_env' => 'prod',
            'system_deploy' => 'prod',
        ]));
        $clone = include $profile->warmClonePath('playinginchina');
        self::assertIsArray($clone);
        self::assertSame('aaaaaaaaaaaa', (string)($clone['fpc_warm']['theme_build_id'] ?? ''));
        self::assertTrue((bool)($clone['dev']['static_flat_urls'] ?? false));
        self::assertFalse((bool)($clone['dev']['static_rand_version'] ?? true));
        self::assertSame('prod', (string)($clone['system']['deploy'] ?? ''));
    }

    public function testWriteWithoutContractOmitsDevBlock(): void
    {
        $profile = new FpcWarmEnvProfile($this->tmpBp);
        self::assertTrue($profile->write('demo', [
            'host' => 'example.test',
            'origin' => 'https://example.test',
            'database' => [
                'host' => '127.0.0.1',
                'port' => 3306,
                'name' => 'replica',
                'user' => 'u',
                'password' => 'p',
            ],
            'theme_build_id' => '29286669d5db',
        ]));
        $read = $profile->read('demo');
        self::assertIsArray($read);
        self::assertFalse($read['has_static_contract']);
    }

    public function testStaticBuildIdHonorsBakeEnvOverride(): void
    {
        \putenv('WELINE_STATIC_BUILD_ID=29286669d5db');
        StaticBuildId::override(null);
        self::assertSame('29286669d5db', StaticBuildId::current());
    }
}
