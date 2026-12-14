<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Manager\UnitTest;

use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Manager\ObjectManager;
use PHPUnit\Framework\TestCase;

class ObjectManagerTest extends TestCase
{
    public function testGetInstanceResolvesConcreteClassAsSharedSingleton(): void
    {
        $first = ObjectManager::getInstance(DataObject::class);
        $second = ObjectManager::getInstance(DataObject::class);

        self::assertInstanceOf(DataObject::class, $first);
        self::assertSame($first, $second);
    }

    public function testGetInstanceCreatesFreshInstanceWhenNotShared(): void
    {
        $first = ObjectManager::getInstance(DataObject::class, [], false);
        $second = ObjectManager::getInstance(DataObject::class, [], false);

        self::assertInstanceOf(DataObject::class, $first);
        self::assertNotSame($first, $second);
    }
}
