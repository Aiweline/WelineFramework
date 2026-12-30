<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistWatchService;
use Weline\FpcWarm\Service\FpcWarmReplicationService;

/**
 * 主从状态必须对上真实从库：
 *  - 探针走 PDO，不依赖 cron PATH 里的 mysql 客户端；
 *  - 本机管理命令走绝对路径客户端，禁止裸 `mysql`；
 *  - 巡检每轮都刷新主从状态，传输中也不得把旧 error 留在列表上。
 */
final class ReplicaMysqlClientPathContractTest extends TestCase
{
    public function testReplicaStatusUsesPdoNotBareMysqlCli(): void
    {
        $status = $this->methodSource(FpcWarmReplicationService::class, 'replicaStatus');
        self::assertStringContainsString('$this->replicaRootPdo(', $status);
        self::assertStringContainsString('SHOW SLAVE STATUS', $status);
        self::assertStringNotContainsString("'mysql ", $status);
        self::assertStringNotContainsString('2>/dev/null', $status);
    }

    public function testRootExecUsesResolvedMysqlClientBin(): void
    {
        $exec = $this->methodSource(FpcWarmReplicationService::class, 'rootExec');
        self::assertStringContainsString('$this->mysqlClientBin()', $exec);
        self::assertStringNotContainsString("['mysql',", $exec);
    }

    public function testMysqlClientBinPrefersConfiguredAbsolutePath(): void
    {
        $resolver = $this->methodSource(FpcWarmReplicationService::class, 'mysqlClientBin');
        self::assertStringContainsString("cfg('mysql_bin'", $resolver);
        self::assertStringContainsString('mariadbBin()', $resolver);
        self::assertStringContainsString('/opt/homebrew/opt/mariadb@11.4/bin/mariadb', $resolver);
    }

    public function testLocalMysqlInvocationsGoThroughMysqlCliHelper(): void
    {
        $src = (string)\file_get_contents(
            (new \ReflectionClass(FpcWarmReplicationService::class))->getFileName()
        );
        self::assertDoesNotMatchRegularExpression(
            "/(?<!cli\\(\\) \\. ')mysql --socket=/",
            $src,
            '本机 socket 调用不得再写裸 mysql --socket'
        );
        self::assertStringContainsString('$this->mysqlCli()', $src);
        self::assertStringContainsString("sshExec(\$sshTarget, 'mysql -e '", $src);
    }

    public function testWatchAlwaysProbesReplicaEvenWhenPushNeeded(): void
    {
        $tick = $this->methodSource(FpcWarmAssistWatchService::class, 'tickAssist');
        $probe = \strpos($tick, '$this->replication->probe($row)');
        $pushGate = \strpos($tick, '!$pushNeeded && !$warmBusy');
        self::assertNotFalse($probe);
        self::assertNotFalse($pushGate);
        self::assertLessThan($pushGate, $probe, '主从探针必须在 pushNeeded 分支之前执行，列表状态才能对上实况');
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
