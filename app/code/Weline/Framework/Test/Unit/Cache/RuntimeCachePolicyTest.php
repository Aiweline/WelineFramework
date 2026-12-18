<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Framework\Cache\RuntimeCachePolicy;

final class RuntimeCachePolicyTest extends TestCase
{
    public function testConfiguredMemoryOptionsExposeOnlyExplicitValues(): void
    {
        $originalEnvFile = Env::envFile();
        $tmpEnvFile = \sys_get_temp_dir() . '/weline-runtime-policy-' . \getmypid() . '-' . \uniqid('', true) . '.php';
        \file_put_contents($tmpEnvFile, '<?php return ' . \var_export([
            'cache' => [
                'runtime_policy' => [
                    'memory' => [
                        'connect_timeout' => 1.0,
                        'timeout' => 3.0,
                        'acquire_timeout' => 1.5,
                    ],
                ],
            ],
        ], true) . ';');

        try {
            Env::useEnvFile($tmpEnvFile);
            Env::getInstance()->reload();
            \Weline\Framework\App\Env\CacheStatus::reset();

            $policy = new RuntimeCachePolicy();
            self::assertSame(
                [
                    'connect_timeout' => 1.0,
                    'timeout' => 3.0,
                    'acquire_timeout' => 1.5,
                ],
                $policy->configuredMemoryOptions()
            );
            $withDefaults = $policy->memoryOptions([]);
            self::assertSame(1.0, $withDefaults['connect_timeout']);
            self::assertSame(3.0, $withDefaults['timeout']);
            self::assertSame(1.5, $withDefaults['acquire_timeout']);
        } finally {
            Env::useEnvFile($originalEnvFile);
            Env::getInstance()->reload();
            \Weline\Framework\App\Env\CacheStatus::reset();
            @\unlink($tmpEnvFile);
        }
    }

    public function testConfiguredMemoryOptionsReturnEmptyArrayWhenUnset(): void
    {
        $originalEnvFile = Env::envFile();
        $tmpEnvFile = \sys_get_temp_dir() . '/weline-runtime-policy-empty-' . \getmypid() . '-' . \uniqid('', true) . '.php';
        \file_put_contents($tmpEnvFile, '<?php return [];');

        try {
            Env::useEnvFile($tmpEnvFile);
            Env::getInstance()->reload();
            \Weline\Framework\App\Env\CacheStatus::reset();

            $policy = new RuntimeCachePolicy();
            self::assertSame([], $policy->configuredMemoryOptions());
            $withDefaults = $policy->memoryOptions([]);
            self::assertSame(0.08, $withDefaults['connect_timeout']);
            self::assertSame(0.12, $withDefaults['timeout']);
            self::assertSame(0.08, $withDefaults['acquire_timeout']);
        } finally {
            Env::useEnvFile($originalEnvFile);
            Env::getInstance()->reload();
            \Weline\Framework\App\Env\CacheStatus::reset();
            @\unlink($tmpEnvFile);
        }
    }
}
