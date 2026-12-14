<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Payment\Setup;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Setup\Db\ModelSetup;
use Weline\Framework\Setup\InstallInterface;
use Weline\Framework\Setup\Data\Setup;
use Weline\Framework\Setup\Data\Context;
use Weline\Payment\Model\PaymentMethodAttributeEntity;

class Install implements InstallInterface
{
    /**
     * 安装模块：表结构由 Model #[Col]/#[Index] + RSSE planner 负责；
     * EAV 值表不在 RSSE 扫描范围（Phase 7 起模型 install 不再自动调用），
     * 必须显式触发实体 install() 来 provision。
     */
    public function setup(Setup $setup, Context $context): void
    {
        $modelSetup = ObjectManager::make(ModelSetup::class);

        /** @var PaymentMethodAttributeEntity $entity */
        $entity = ObjectManager::getInstance(PaymentMethodAttributeEntity::class);
        $modelSetup->putModel($entity);
        // putModel only binds the model; value tables are created in install().
        $entity->install($modelSetup, $context);
    }
}

