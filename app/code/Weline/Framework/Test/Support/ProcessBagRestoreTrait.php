<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Support;

/**
 * 测试基类自存自还：快照进程级静态袋，用例结束原样还原。
 *
 * 用法：
 *   use ProcessBagRestoreTrait;
 *   protected function setUp(): void {
 *       $this->snapshotProcessBags([
 *           State::class => ['websiteDefaultCurrencyByScope', 'allowedCurrencyCodeMapsByScope'],
 *           Url::class => ['parserCurrencies', 'parserLanguages'],
 *       ]);
 *   }
 *   protected function tearDown(): void {
 *       $this->restoreProcessBags();
 *   }
 *
 * 只用于测试；生产代码不得引用。
 */
trait ProcessBagRestoreTrait
{
    /** @var array<class-string, array<string, mixed>> */
    private array $processBagSnapshots = [];

    /**
     * @param array<class-string, list<string>> $classProperties 类 => 静态属性名列表
     */
    protected function snapshotProcessBags(array $classProperties): void
    {
        foreach ($classProperties as $class => $properties) {
            foreach ($properties as $property) {
                $reflection = new \ReflectionProperty($class, $property);
                $this->processBagSnapshots[$class][$property] = $reflection->getValue();
            }
        }
    }

    protected function restoreProcessBags(): void
    {
        foreach ($this->processBagSnapshots as $class => $properties) {
            foreach ($properties as $property => $value) {
                (new \ReflectionProperty($class, $property))->setValue(null, $value);
            }
        }
        $this->processBagSnapshots = [];
    }
}
