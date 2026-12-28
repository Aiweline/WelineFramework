<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Database\Connection;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Weline\Framework\Database\Connection\Adapter\Mysql\Connector as MysqlConnector;
use Weline\Framework\Database\Connection\Adapter\Mysql\Query as MysqlQuery;
use Weline\Framework\Database\Connection\Pool\ConnectionPool;

final class MysqlPrepareRecoveryFakeStatement extends PDOStatement
{
    public int $executeCalls = 0;
    private int $cursor = 0;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(private readonly array $rows = [])
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->executeCalls++;
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!\array_key_exists($this->cursor, $this->rows)) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function nextRowset(): bool
    {
        return false;
    }
}

final class MysqlPrepareRecoveryFakePdo extends PDO
{
    public int $prepareCalls = 0;
    public ?PDOException $prepareException = null;
    private bool $inTx;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(
        ?PDOException $prepareException = null,
        private readonly array $rows = [],
        bool $inTx = false,
    ) {
        $this->prepareException = $prepareException;
        $this->inTx = $inTx;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->prepareCalls++;
        if ($this->prepareException !== null) {
            throw $this->prepareException;
        }
        return new MysqlPrepareRecoveryFakeStatement($this->rows);
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }
}

final class MysqlPrepareRecoveryQuery extends MysqlQuery
{
    /** @var list<PDO> */
    public array $pdos = [];
    public int $currentIndex = 0;
    public int $reconnectCalls = 0;
    public bool $reconnectResult = true;

    public function getLink(): PDO
    {
        return $this->pdos[$this->currentIndex];
    }

    public function getConfigProvider(): \Weline\Framework\Database\DbManager\ConfigProviderInterface
    {
        return new \Weline\Framework\Database\DbManager\ConfigProvider([
            'type' => 'mysql',
            'database' => 'unit_prepare_recovery',
        ]);
    }

    protected function reconnectAfterDisconnect(\PDOException $exception): bool
    {
        $this->reconnectCalls++;
        if (!$this->reconnectResult) {
            return false;
        }
        $this->currentIndex = min($this->currentIndex + 1, count($this->pdos) - 1);
        return true;
    }
}

/**
 * 覆盖 MySQL 会话被 wait_timeout 回收后，prepare() 阶段直接抛 2006 的恢复路径：
 * 旧实现进不到 fetch() 的重试，也不丢弃死 PDO，导致同一 Connector 后续所有查询持续 2006。
 */
final class MysqlPrepareDisconnectRecoveryTest extends TestCase
{
    private const GONE_AWAY = 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away';

    protected function tearDown(): void
    {
        \Weline\Framework\Database\TransactionContext::reset();
    }

    private static function goneAway(): PDOException
    {
        return new PDOException(self::GONE_AWAY, 2006);
    }

    public function testPrepareSqlSelectReconnectsOnceOnIdleTimeoutAndSucceeds(): void
    {
        $deadPdo = new MysqlPrepareRecoveryFakePdo(self::goneAway());
        $query = new MysqlPrepareRecoveryQuery();
        $query->pdos = [$deadPdo, new MysqlPrepareRecoveryFakePdo(null, [['ok' => '1']])];

        $rows = $query->table('demo_table')->select('id')->limit(1)->fetch();

        self::assertSame([['ok' => '1']], $rows);
        self::assertSame(1, $query->reconnectCalls);
        self::assertSame(1, $deadPdo->prepareCalls);
        self::assertTrue(
            ConnectionPool::isConnectionMarkedUnhealthy($deadPdo),
            '断连的旧物理 PDO 必须被标记为不健康，避免池再次分发',
        );
    }

    public function testRawQueryPrepareDisconnectAlsoRecovers(): void
    {
        $query = new MysqlPrepareRecoveryQuery();
        $query->pdos = [
            new MysqlPrepareRecoveryFakePdo(self::goneAway()),
            new MysqlPrepareRecoveryFakePdo(null, [['id' => 5]]),
        ];

        $rows = $query->query('SELECT id FROM demo_table WHERE id = 5 LIMIT 1')->fetch();

        self::assertSame([['id' => 5]], $rows);
        self::assertSame(1, $query->reconnectCalls);
    }

    public function testGetColumnDefinitionPrepareDisconnectAlsoRecovers(): void
    {
        $query = new MysqlPrepareRecoveryQuery();
        $column = ['Field' => 'id', 'Type' => 'int(11)'];
        $query->pdos = [
            new MysqlPrepareRecoveryFakePdo(self::goneAway()),
            new MysqlPrepareRecoveryFakePdo(null, [$column]),
        ];

        $result = $query->getColumnDefinition('demo_table', 'id');

        self::assertSame($column, $result);
        self::assertSame(1, $query->reconnectCalls);
    }

    public function testInPdoTransactionNeverReconnectsOnPrepareDisconnect(): void
    {
        $txPdo = new MysqlPrepareRecoveryFakePdo(self::goneAway(), [], true);
        $query = new MysqlPrepareRecoveryQuery();
        $query->pdos = [$txPdo, new MysqlPrepareRecoveryFakePdo(null, [['ok' => '1']])];

        try {
            $query->table('demo_table')->select('id')->fetch();
            self::fail('事务内 prepare 断连必须抛出异常，不能重连掩盖服务端已回滚');
        } catch (PDOException $e) {
            self::assertStringContainsString('2006', $e->getMessage());
        }

        self::assertSame(0, $query->reconnectCalls, '事务态 prepare 断连禁止重连');
        self::assertSame(1, $txPdo->prepareCalls);
        self::assertTrue(ConnectionPool::isConnectionMarkedUnhealthy($txPdo));
    }

    public function testNonDisconnectSqlErrorNeverTriggersReconnect(): void
    {
        $syntaxPdo = new MysqlPrepareRecoveryFakePdo(
            new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'demo' doesn't exist", 1146),
        );
        $query = new MysqlPrepareRecoveryQuery();
        $query->pdos = [$syntaxPdo];

        try {
            $query->table('demo_table')->select('id')->fetch();
            self::fail('非断连 SQL 错误必须原样抛出');
        } catch (PDOException $e) {
            self::assertStringContainsString('1146', $e->getMessage());
        }

        self::assertSame(0, $query->reconnectCalls);
        self::assertFalse(ConnectionPool::isConnectionMarkedUnhealthy($syntaxPdo));
    }

    public function testPersistentDisconnectRetriesAtMostOnce(): void
    {
        $query = new MysqlPrepareRecoveryQuery();
        $first = new MysqlPrepareRecoveryFakePdo(self::goneAway());
        $second = new MysqlPrepareRecoveryFakePdo(self::goneAway());
        $query->pdos = [$first, $second];

        try {
            $query->table('demo_table')->select('id')->fetch();
            self::fail('持续 2006 在重试一次失败后必须抛出');
        } catch (PDOException $e) {
            self::assertStringContainsString('2006', $e->getMessage());
        }

        self::assertSame(1, $query->reconnectCalls, '同一次 prepare 最多只允许重连一次');
        self::assertSame(1, $first->prepareCalls);
        self::assertSame(1, $second->prepareCalls);
    }

    public function testReconnectHookFailureThrowsOriginalException(): void
    {
        $query = new MysqlPrepareRecoveryQuery();
        $query->reconnectResult = false;
        $query->pdos = [$pdo = new MysqlPrepareRecoveryFakePdo(self::goneAway())];

        try {
            $query->table('demo_table')->select('id')->fetch();
            self::fail('重连失败时必须抛出原始断连异常');
        } catch (PDOException $e) {
            self::assertStringContainsString('MySQL server has gone away', $e->getMessage());
        }

        self::assertSame(1, $query->reconnectCalls);
        self::assertSame(1, $pdo->prepareCalls);
    }

    public function testMysqlConnectorImplementsDiscardBasedReconnectAndQueryUsesRecoveryHelper(): void
    {
        $root = \dirname(__DIR__, 8);
        $connectorSource = (string)\file_get_contents(
            $root . '/app/code/Weline/Framework/Database/Connection/Adapter/Mysql/Connector.php',
        );
        $querySource = (string)\file_get_contents(
            $root . '/app/code/Weline/Framework/Database/Connection/Adapter/Mysql/Query.php',
        );

        $method = new \ReflectionMethod(MysqlConnector::class, 'reconnectAfterDisconnect');
        self::assertSame(MysqlConnector::class, $method->getDeclaringClass()->getName());
        self::assertStringContainsString('protected function reconnectAfterDisconnect(', $connectorSource);

        $start = strpos($connectorSource, 'protected function reconnectAfterDisconnect(');
        self::assertIsInt($start);
        $end = strpos($connectorSource, "\n    private function detachCurrentConnection(", $start);
        self::assertIsInt($end);
        $body = substr($connectorSource, $start, $end - $start);
        self::assertStringContainsString('discardCurrentConnection()', $body);
        self::assertStringContainsString('physicalTableAdvisoryLockDepth = []', $body);
        self::assertStringContainsString('$this->create()', $body);

        self::assertStringContainsString(
            '$this->PDOStatement = $this->prepareStatementWithDisconnectRecovery($this->sql);',
            $querySource,
        );
        self::assertStringContainsString(
            '$stmt = $this->prepareStatementWithDisconnectRecovery($sql);',
            $querySource,
        );
    }
}
