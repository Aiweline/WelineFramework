<?php

declare(strict_types=1);

namespace Weline\Cron\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\Cron\Service\CronChildConcurrencyPolicy;

/**
 * 受管子进程并发闸：限的是「同时在跑」而不是「本轮可派发」，
 * 超限任务保持 due 顺延，不得出现整分钟任务被永久饿死。
 */
final class CronChildConcurrencyPolicyTest extends TestCase
{
    public function testDefaultCapFollowsCoresWithFloorOfTwo(): void
    {
        // 子进程是整框架冷启动，默认按「每 4 核 1 个」给，避免把 Web 的 CPU 吃干。
        self::assertSame(2, CronChildConcurrencyPolicy::defaultCap(1));
        self::assertSame(2, CronChildConcurrencyPolicy::defaultCap(2));
        self::assertSame(2, CronChildConcurrencyPolicy::defaultCap(8));
        self::assertSame(4, CronChildConcurrencyPolicy::defaultCap(16));
    }

    public function testAllowsWhileBelowCap(): void
    {
        $policy = new CronChildConcurrencyPolicy(null, 2);

        self::assertSame(2, $policy->cap());
        self::assertTrue($policy->allows(0));
        self::assertTrue($policy->allows(1));
        self::assertFalse($policy->allows(2));
        self::assertFalse($policy->allows(9));
    }

    public function testZeroCapIsUnlimitedForRollback(): void
    {
        $policy = new CronChildConcurrencyPolicy(null, CronChildConcurrencyPolicy::UNLIMITED);

        self::assertTrue($policy->allows(0));
        self::assertTrue($policy->allows(100));
    }

    public function testBiggerCapAllowsMoreChildren(): void
    {
        $policy = new CronChildConcurrencyPolicy(null, 4, 8);

        self::assertSame(4, $policy->cap());
        self::assertTrue($policy->allows(3));
        self::assertFalse($policy->allows(4));
    }
}
