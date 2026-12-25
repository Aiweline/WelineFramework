<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Database\Connection\Adapter\Mysql;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Weline\Framework\Database\Connection\Adapter\Mysql\Query as MysqlQuery;
use Weline\Framework\Database\Connection\ConnectionInterface;
use Weline\Framework\Database\Connection\PdoConnection;

final class MysqlPrepareReuseFakeStatement extends PDOStatement
{
    public int $executeCalls = 0;
    public int $closeCursorCalls = 0;
    public string $sqlText = '';
    /** @var list<array<string, mixed>> */
    private array $rows;
    private int $cursor = 0;
    private array $executedBindings = [];

    public function __construct(array $rows, string $sqlText = '')
    {
        $this->rows = array_values($rows);
        $this->sqlText = $sqlText;
    }

    public function execute(?array $params = null): bool
    {
        $this->executeCalls++;
        $this->executedBindings = $params ?? [];
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($this->cursor >= count($this->rows)) {
            return [];
        }
        $slice = array_slice($this->rows, $this->cursor);
        $this->cursor = count($this->rows);
        return $slice;
    }

    public function nextRowset(): bool
    {
        return false;
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }

    public function closeCursor(): bool
    {
        $this->closeCursorCalls++;
        return true;
    }

    public function getExecutedBindings(): array
    {
        return $this->executedBindings;
    }
}

final class MysqlPrepareReuseFakePdo extends PDO
{
    public int $prepareCalls = 0;
    /** @var list<MysqlPrepareReuseFakeStatement> */
    public array $statements = [];
    /** @var list<array<string, mixed>> */
    public array $nextRows = [['id' => 1]];

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->prepareCalls++;
        $stmt = new MysqlPrepareReuseFakeStatement($this->nextRows, $query);
        $this->statements[] = $stmt;
        return $stmt;
    }
}

final class MysqlPrepareReuseTestQuery extends MysqlQuery
{
    private MysqlPrepareReuseFakePdo $fakePdo;
    private PdoConnection $connectionInterface;

    public function __construct(MysqlPrepareReuseFakePdo $fakePdo)
    {
        $this->fakePdo = $fakePdo;
        $this->connectionInterface = new PdoConnection($fakePdo, 'mysql');
        parent::__construct();
    }

    public function getLink(): PDO
    {
        return $this->fakePdo;
    }

    public function getConnectionInterface(): ConnectionInterface
    {
        return $this->connectionInterface;
    }

    public function getColumnDefinition(string $tableName, string $fieldName): ?array
    {
        return null;
    }
}

final class MysqlPrepareReuseContractTest extends TestCase
{
    public function testOrmFindPreparesOnceAndFetchReusesIt(): void
    {
        $pdo = new MysqlPrepareReuseFakePdo();
        $pdo->nextRows = [['id' => 5]];
        $query = new MysqlPrepareReuseTestQuery($pdo);

        $result = $query->table('demo_table')->where('id', 5)->find()->fetch();

        self::assertSame(1, $pdo->prepareCalls, 'find + fetch 不得对同一条 SQL prepare 两次');
        self::assertCount(1, $pdo->statements);
        self::assertSame(1, $pdo->statements[0]->executeCalls);
        self::assertIsArray($result);
        self::assertSame(5, $result['id'] ?? null);
        self::assertNull($query->PDOStatement, 'fetch 完成后应释放语句引用');

        $pdo->nextRows = [['id' => 6]];
        $query->table('demo_table')->where('id', 6)->find()->fetch();
        self::assertSame(2, $pdo->prepareCalls, '第二次新查询应各只 prepare 一次（累计 2 而非 4）');
    }

    public function testRawQueryFetchPreparesOnlyOnce(): void
    {
        $pdo = new MysqlPrepareReuseFakePdo();
        $pdo->nextRows = [['ok' => 1]];
        $query = new MysqlPrepareReuseTestQuery($pdo);

        $rows = $query->query('SELECT 1 AS ok')->fetch();

        self::assertSame(1, $pdo->prepareCalls, 'query() + fetch() 不得重复 prepare');
        self::assertSame(1, $pdo->statements[0]->executeCalls);
        self::assertSame([['ok' => 1]], $rows);
        self::assertNull($query->PDOStatement);
    }

    public function testRebuiltSqlDoesNotReuseStaleStatement(): void
    {
        $pdo = new MysqlPrepareReuseFakePdo();
        $query = new MysqlPrepareReuseTestQuery($pdo);

        $query->table('demo_table')->where('id', 1)->find();
        $firstPreparedSql = $pdo->statements[0]->sqlText;
        // 不执行直接改条件重新 select，SQL 文本发生变化
        $query->clearQuery()->table('demo_table')->where('id', 2)->select();
        $secondPreparedSql = $pdo->statements[1]->sqlText;
        self::assertNotSame($firstPreparedSql, $secondPreparedSql, '前置条件变化应生成不同 SQL');

        $query->fetch();
        self::assertSame(0, $pdo->statements[0]->executeCalls, '旧 SQL 的语句不应被执行');
        self::assertSame(1, $pdo->statements[1]->executeCalls, '应复用最新 SQL 已预编译的语句');
        self::assertSame(2, $pdo->prepareCalls, '最新语句已在 prepareSql 中编译，fetch 不应再 prepare');
    }

    public function testAbandonedIteratorClosesCursorAndClearsStatement(): void
    {
        $pdo = new MysqlPrepareReuseFakePdo();
        $pdo->nextRows = [['id' => 1], ['id' => 2], ['id' => 3]];
        $query = new MysqlPrepareReuseTestQuery($pdo);

        $gen = $query->table('demo_table')->select()->fetchIterator();
        $gen->rewind();
        self::assertSame(['id' => 1], $gen->current());
        self::assertNotNull($query->PDOStatement, '生成器挂起期间语句仍在进行中');

        unset($gen);

        self::assertNull($query->PDOStatement, '生成器提前销毁必须释放 Query 上的语句引用');
        self::assertSame(1, $pdo->statements[0]->closeCursorCalls, '生成器提前销毁必须关闭游标');
    }
}
