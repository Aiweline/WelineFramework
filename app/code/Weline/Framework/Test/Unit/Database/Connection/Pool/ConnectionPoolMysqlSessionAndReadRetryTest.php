<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Database\Connection\Pool;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Weline\Framework\Database\Connection\Adapter\Mysql\Connector as MysqlConnector;
use Weline\Framework\Database\Connection\Adapter\Mysql\Query as MysqlQuery;
use Weline\Framework\Database\Connection\ConnectionInterface;
use Weline\Framework\Database\Connection\PdoConnection;
use Weline\Framework\Database\Connection\Pool\ConnectionPool;
use Weline\Framework\Database\DbManager\ConfigProvider;

final class MysqlSessionTestFakePdo extends PDO
{
    /** @var list<string> */
    public array $executed = [];

    public function __construct()
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return 'mysql';
        }
        if ($attribute === PDO::ATTR_SERVER_VERSION) {
            return '10.11.18-MariaDB';
        }
        return parent::getAttribute($attribute);
    }

    public function exec(string $statement): int|false
    {
        $this->executed[] = $statement;
        return 0;
    }

    public function inTransaction(): bool
    {
        return false;
    }
}

final class ReadRetryFakeStatement extends PDOStatement
{
    public int $executeCalls = 0;
    private int $cursor = 0;

    public function __construct(
        private readonly bool $failOnExecute,
        private readonly array $rows,
    ) {
    }

    public function execute(?array $params = null): bool
    {
        $this->executeCalls++;
        return !$this->failOnExecute;
    }

    public function errorInfo(): array
    {
        return ['HY000', 2006, 'MySQL server has gone away'];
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

final class ReadRetryFakePdo extends PDO
{
    public function __construct(
        public readonly bool $failOnExecute,
        private readonly array $rows,
        private readonly bool $inTx = false,
    ) {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ReadRetryFakeStatement($this->failOnExecute, $this->rows);
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return 'mysql';
        }
        return '10.11.18-MariaDB';
    }
}

final class ReadRetryTestState
{
    public int $currentIndex = 0;
    public int $closeCalls = 0;

    /** @param list<PDO> $pdos */
    public function __construct(public array $pdos)
    {
    }
}

final class ReadRetryTestQuery extends MysqlQuery
{
    public function __construct(
        private \Weline\Framework\Database\Connection\Api\ConnectorInterface $fakeConnector,
        private ReadRetryTestState $state,
    ) {
        parent::__construct();
        $this->setConnection($fakeConnector);
    }

    public function getLink(): PDO
    {
        return $this->state->pdos[$this->state->currentIndex];
    }

    public function getConnectionInterface(): ConnectionInterface
    {
        return new PdoConnection($this->state->pdos[$this->state->currentIndex], 'mysql');
    }

    public function getColumnDefinition(string $tableName, string $fieldName): ?array
    {
        return null;
    }
}

final class ConnectionPoolMysqlSessionAndReadRetryTest extends TestCase
{
    protected function setUp(): void
    {
        ConnectionPool::closePool();
        $prop = new \ReflectionProperty(ConnectionPool::class, 'supportsResetConnection');
        $prop->setValue(null, null);
    }

    protected function tearDown(): void
    {
        ConnectionPool::closePool();
        $prop = new \ReflectionProperty(ConnectionPool::class, 'supportsResetConnection');
        $prop->setValue(null, null);
    }

    public function testMysqlSessionResetIsSingleStatementAndKeepsSessionWaitTimeout(): void
    {
        $pdo = new MysqlSessionTestFakePdo();
        $config = $this->config();
        ConnectionPool::getConnection($config, static fn(): PDO => $pdo);
        $beforeRelease = \count($pdo->executed);
        ConnectionPool::releaseConnection($pdo, $config);

        $afterCreate = \array_slice($pdo->executed, $beforeRelease);
        self::assertSame(['SET SESSION sql_mode = DEFAULT, time_zone = DEFAULT'], $afterCreate);
        foreach ($pdo->executed as $sql) {
            self::assertStringNotContainsString('wait_timeout = DEFAULT', $sql);
        }
        self::assertContains('SET SESSION wait_timeout = 600', $pdo->executed, '新建连接应设置有界会话 wait_timeout');
    }

    public function testDisconnectDetectionSupportsCodesAndPreviousChain(): void
    {
        $inner = new \PDOException('SQLSTATE[HY000]: General error: 2013 Lost connection during query');
        $wrapped = new \RuntimeException('prepare failed', 0, $inner);
        self::assertTrue(ConnectionPool::isDisconnectException($wrapped));
        self::assertTrue(ConnectionPool::isDisconnectException(new \PDOException('custom message', 2006)));
        self::assertFalse(ConnectionPool::isDisconnectException(new \RuntimeException('duplicate entry 1062')));
    }

    public function testReadSelectReconnectsOnceOnDisconnectAndSucceeds(): void
    {
        $state = new ReadRetryTestState([new ReadRetryFakePdo(true, []), new ReadRetryFakePdo(false, [['ok' => '1']])]);
        [$connector, $state] = $this->buildConnector($state);
        $query = new ReadRetryTestQuery($connector, $state);

        $rows = $query->query('SELECT 1 AS ok')->fetch();

        self::assertSame([['ok' => '1']], $rows);
        self::assertSame(1, $state->closeCalls, '断连只读查询应关闭旧连接并换新连接重试一次');
    }

    public function testWriteQueryAndTransactionQueryNeverRetryOnDisconnect(): void
    {
        [$connector, $state] = $this->buildConnector(new ReadRetryTestState([
            new ReadRetryFakePdo(true, []),
            new ReadRetryFakePdo(false, [['ok' => '1']]),
        ]));
        $writeQuery = new ReadRetryTestQuery($connector, $state);

        try {
            $writeQuery->query('UPDATE demo_table SET v = 1 WHERE id = 1')->fetch();
            self::fail('写查询失败必须抛异常');
        } catch (\Throwable) {
            self::assertSame(0, $state->closeCalls, '写查询断连禁止自动重试以防重复写入');
        }

        [$txConnector, $txState] = $this->buildConnector(new ReadRetryTestState([
            new ReadRetryFakePdo(true, [], true),
            new ReadRetryFakePdo(false, [['ok' => '1']]),
        ]));
        $txQuery = new ReadRetryTestQuery($txConnector, $txState);
        try {
            $txQuery->query('SELECT * FROM demo_table')->fetch();
            self::fail('事务内断连失败必须抛异常');
        } catch (\Throwable) {
            self::assertSame(0, $txState->closeCalls, '事务内查询断连禁止重试');
        }
    }

    /** @return array{0:\Weline\Framework\Database\Connection\Api\ConnectorInterface,1:ReadRetryTestState} */
    private function buildConnector(ReadRetryTestState $state): array
    {
        $provider = new ConfigProvider([
            'type' => 'mysql',
            'hostname' => '127.0.0.1',
            'hostport' => 3306,
            'database' => 'weline_unit_read_retry',
            'username' => 'unit',
            'password' => 'unit',
            'charset' => 'utf8mb4',
        ]);
        $connector = $this->createMock(\Weline\Framework\Database\Connection\Api\ConnectorInterface::class);
        $connector->method('getWrappedConnection')->willReturnCallback(
            static fn(): ConnectionInterface => new PdoConnection($state->pdos[$state->currentIndex], 'mysql')
        );
        $connector->method('getConfigProvider')->willReturn($provider);
        $connector->method('close')->willReturnCallback(static function () use ($state): void {
            $state->closeCalls++;
            $state->currentIndex = \min($state->currentIndex + 1, \count($state->pdos) - 1);
        });

        return [$connector, $state];
    }

    private function config(): ConfigProvider
    {
        return new ConfigProvider([
            'type' => 'mysql',
            'hostname' => '127.0.0.1',
            'hostport' => 3306,
            'database' => 'weline_unit_session_reset',
            'username' => 'unit',
            'password' => 'unit',
            'charset' => 'utf8mb4',
            'pool_size' => 4,
        ]);
    }
}
