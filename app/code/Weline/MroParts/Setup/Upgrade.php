<?php

declare(strict_types=1);

namespace Weline\MroParts\Setup;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Setup\Data\Context;
use Weline\Framework\Setup\Data\Setup;
use Weline\Framework\Setup\Db\ModelSetup;
use Weline\Framework\Setup\UpgradeInterface;
use Weline\MroParts\Model\Equipment;
use Weline\MroParts\Model\Part;
use Weline\MroParts\Model\PartCross;
use Weline\MroParts\Model\PartUsage;
use Weline\MroParts\Model\RfqBatch;

class Upgrade implements UpgradeInterface
{
    public function setup(Setup $setup, Context $context): void
    {
        $modelSetup = ObjectManager::make(ModelSetup::class);
        foreach ([Part::class, PartCross::class, Equipment::class, PartUsage::class, RfqBatch::class] as $modelClass) {
            $modelSetup->putModel(ObjectManager::getInstance($modelClass));
        }
    }
}
