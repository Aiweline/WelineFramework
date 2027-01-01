<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmReplicationService;

/**
 * 自协助数据源豁免：协助目标就是本机站点时，渲染读的就是本站正在服务的同一个库，
 * 不要求 MariaDB 主从从库（PostgreSQL 站点也建不出从库）。
 * 一旦有 SSH 远端或 sync_url 不是回环，就回到严格主从门禁。
 */
final class SelfAssistLocalDbGateTest extends TestCase
{
    public function testLoopbackSyncWithoutSshTargetIsSelfAssist(): void
    {
        self::assertTrue(FpcWarmReplicationService::selfAssistRowAllowsLocalDb([
            'ssh_target' => '',
            'sync_url' => 'https://127.0.0.1/fpcwarm/sync',
        ]));
        self::assertTrue(FpcWarmReplicationService::selfAssistRowAllowsLocalDb([
            'sync_url' => 'http://localhost:8080/fpcwarm/sync',
        ]));
        self::assertTrue(FpcWarmReplicationService::selfAssistRowAllowsLocalDb([
            'ssh_target' => '',
            'sync_url' => 'https://[::1]/fpcwarm/sync',
        ]));
    }

    public function testSshTargetDisablesSelfAssistExemption(): void
    {
        self::assertFalse(FpcWarmReplicationService::selfAssistRowAllowsLocalDb([
            'ssh_target' => 'changanhanfu',
            'sync_url' => 'https://127.0.0.1/fpcwarm/sync',
        ]));
    }

    public function testRemoteSyncUrlDisablesSelfAssistExemption(): void
    {
        self::assertFalse(FpcWarmReplicationService::selfAssistRowAllowsLocalDb([
            'ssh_target' => '',
            'sync_url' => 'https://www.changanhanfu.com/fpcwarm/sync',
        ]));
    }

    public function testMissingFieldsAreNotSelfAssist(): void
    {
        self::assertFalse(FpcWarmReplicationService::selfAssistRowAllowsLocalDb([]));
        self::assertFalse(FpcWarmReplicationService::selfAssistRowAllowsLocalDb(['sync_url' => '']));
    }
}
