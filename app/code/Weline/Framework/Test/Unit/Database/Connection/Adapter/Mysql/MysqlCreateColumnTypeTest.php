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
