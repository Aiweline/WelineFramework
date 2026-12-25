<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Database;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Database\AbstractModel;

/**
 * 模型字段缓存必须走无维度键：默认键带店面维度，拼键会解析页代，
 * 页代经主题应用仓储加载模型 → __init → getModelFields，PROD 下无界递归至内存耗尽。
 */
final class ModelFieldsCacheKeyContractTest extends TestCase
{
    public function testModelFieldsCacheUsesDimensionlessKeys(): void
    {
        $ref = new \ReflectionMethod(AbstractModel::class, 'getModelFields');
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);
        $body = \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));

        self::assertStringContainsString('$this->_cache->getCustom($module__fields_cache_key)', $body);
        self::assertStringContainsString('$this->_cache->setCustom($module__fields_cache_key, $_fields)', $body);
        self::assertStringNotContainsString('$this->_cache->get($module__fields_cache_key)', $body);
        self::assertStringNotContainsString('$this->_cache->set($module__fields_cache_key', $body);
    }
}
