<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Database\Connection\Adapter\Mysql;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Weline\Framework\Database\Connection\Adapter\Mysql\Table\Create;
use Weline\Framework\Database\Connection\Api\Sql\AbstractTable;
use Weline\Framework\Database\Connection\Api\Sql\TableInterface;

final class MysqlCreateColumnTypeTest extends TestCase
{
    public function testDeclaredSmallintKeepsSmallintWithoutLength(): void
    {
        $fields = $this->fieldsFor('flag', TableInterface::column_type_SMALLINT, null);

        self::assertStringContainsString('`flag` smallint ', $fields['flag']);
        self::assertStringNotContainsString('int(11)', $fields['flag']);
    }

    public function testDeclaredSmallintKeepsLengthAsDisplayWidth(): void
    {
        $fields = $this->fieldsFor('flag', TableInterface::column_type_SMALLINT, 4);

        self::assertStringContainsString('`flag` smallint(4) ', $fields['flag']);
    }

    public function testLegacyIntegerStillDerivesTypeFromLength(): void
    {
        $fields = $this->fieldsFor('num', TableInterface::column_type_INTEGER, null);

        self::assertStringContainsString('`num` int(11) ', $fields['num']);
    }

    public function testDeclaredIntPassesThrough(): void
    {
        $fields = $this->fieldsFor('num', 'int', null);

        self::assertStringContainsString('`num` int ', $fields['num']);
    }

    /**
     * MySQL integer(N) 的 N 只是显示宽度，绝不能据此切换存储类型：
     * 声明 integer(1) 若被降级成 smallint(1)，物理回读为 smallint，
     * 与声明 int 永不兼容，RSSE 残余校验每次必报 modify_column。
     */
    public function testLegacyIntegerKeepsIntTypeForSmallLength(): void
    {
        $fields = $this->fieldsFor('num', TableInterface::column_type_INTEGER, 1);

        self::assertStringContainsString('`num` int(1) ', $fields['num']);
        self::assertStringNotContainsString('smallint', $fields['num']);
    }

    public function testLegacyIntegerKeepsIntTypeForMidLength(): void
    {
        $fields = $this->fieldsFor('num', TableInterface::column_type_INTEGER, 6);

        self::assertStringContainsString('`num` int(6) ', $fields['num']);
        self::assertStringNotContainsString('smallint', $fields['num']);
    }

    public function testLegacyIntegerKeepsIntTypeForLargeLength(): void
    {
        $fields = $this->fieldsFor('num', TableInterface::column_type_INTEGER, 25);

        self::assertStringContainsString('`num` int(25) ', $fields['num']);
        self::assertStringNotContainsString('bigint', $fields['num']);
    }

    /**
     * @return array<string, string>
     */
    private function fieldsFor(string $name, string $type, int|string|null $length): array
    {
        $create = new Create();
        $create->addColumn($name, $type, $length, 'NOT NULL', '');

        $prop = new ReflectionProperty(AbstractTable::class, 'fields');
        $prop->setAccessible(true);

        return $prop->getValue($create);
    }
}
