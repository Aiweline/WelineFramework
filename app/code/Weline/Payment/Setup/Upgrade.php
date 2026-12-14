<?php

declare(strict_types=1);

namespace Weline\Payment\Setup;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Setup\Db\ModelSetup;
use Weline\Framework\Setup\Data\Context;
use Weline\Framework\Setup\Data\Setup;
use Weline\Framework\Setup\UpgradeInterface;
use Weline\Payment\Model\PaymentMethodAttributeEntity;

class Upgrade implements UpgradeInterface
{
    /**
     * 表结构由 Model #[Col]/#[Index] + RSSE planner 负责；
     * EAV 值表不在 RSSE 扫描范围，必须显式触发实体 install()（幂等）来 provision。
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
