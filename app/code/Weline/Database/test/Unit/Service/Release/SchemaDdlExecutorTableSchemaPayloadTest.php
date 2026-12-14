<?php

declare(strict_types=1);

namespace Weline\Database\Test\Unit\Service\Release;

use PHPUnit\Framework\TestCase;
use Weline\Database\Service\Release\SchemaDdlExecutor;
use Weline\Framework\Database\Connection\Api\Sql\TableInterface;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\Schema\ColumnDefinition;
use Weline\Framework\Database\Schema\IndexDefinition;
use Weline\Framework\Database\Schema\TableSchema;

/**
 * fresh-install 收敛不变量：CREATE TABLE 没有独立的 add_index 变更节点，
 * 非主键列的列级 unique=true 必须保留下发——否则 fresh install 将无任何
 * 唯一性产物，diff 残余校验永远补不出收敛状态。
 * 被显式单列 UNIQUE 索引覆盖的列剥掉列级 unique（避免双份唯一性产物），
 * 主键列剥掉（主键本身已强制唯一）。
 */
final class SchemaDdlExecutorTableSchemaPayloadTest extends TestCase
{
    private function executor(): SchemaDdlExecutor
    {
        return new SchemaDdlExecutor($this->createMock(ConnectionFactory::class));
    }

    private function columnPayload(array $payload, string $name): array
    {
        foreach ($payload['columns'] as $column) {
            if ($column['name'] === $name) {
                return $column;
            }
        }
        self::fail('column not found in payload: ' . $name);
    }

    public function testNonPrimaryUniqueColumnWithoutExplicitIndexKeepsUnique(): void
    {
        $schema = new TableSchema(
            'demo',
            '',
            [
                new ColumnDefinition('id', 'int', 11, false, true, true),
                new ColumnDefinition('sku', 'varchar', 64, false, false, false, null, '', true),
            ],
            [],
        );

        $payload = $this->executor()->tableSchemaPayload($schema);

        self::assertTrue($this->columnPayload($payload, 'sku')['unique']);
    }

    public function testUniqueColumnCoveredByExplicitSingleUniqueIndexIsStripped(): void
    {
        $schema = new TableSchema(
            'demo',
            '',
            [
                new ColumnDefinition('id', 'int', 11, false, true, true),
                new ColumnDefinition('sku', 'varchar', 64, false, false, false, null, '', true),
            ],
            [
                new IndexDefinition('uk_demo_sku', ['sku'], TableInterface::index_type_UNIQUE),
            ],
        );

        $payload = $this->executor()->tableSchemaPayload($schema);

        self::assertFalse($this->columnPayload($payload, 'sku')['unique']);
    }

    public function testPrimaryKeyColumnUniqueIsStripped(): void
    {
        $schema = new TableSchema(
            'demo',
            '',
            [
                new ColumnDefinition('id', 'int', 11, false, true, true, null, '', true),
            ],
            [],
        );

        $payload = $this->executor()->tableSchemaPayload($schema);

        self::assertFalse($this->columnPayload($payload, 'id')['unique']);
    }

    public function testPlainColumnStaysNonUnique(): void
    {
        $schema = new TableSchema(
            'demo',
            '',
            [
                new ColumnDefinition('id', 'int', 11, false, true, true),
                new ColumnDefinition('title', 'varchar', 128),
            ],
            [],
        );

        $payload = $this->executor()->tableSchemaPayload($schema);

        self::assertFalse($this->columnPayload($payload, 'title')['unique']);
    }

    public function testMultiColumnUniqueIndexDoesNotStripColumnUnique(): void
    {
        $schema = new TableSchema(
            'demo',
            '',
            [
                new ColumnDefinition('id', 'int', 11, false, true, true),
                new ColumnDefinition('sku', 'varchar', 64, false, false, false, null, '', true),
                new ColumnDefinition('store_id', 'int', 11),
            ],
            [
                new IndexDefinition('uk_demo_sku_store', ['sku', 'store_id'], TableInterface::index_type_UNIQUE),
            ],
        );

        $payload = $this->executor()->tableSchemaPayload($schema);

        self::assertTrue($this->columnPayload($payload, 'sku')['unique']);
    }
}
