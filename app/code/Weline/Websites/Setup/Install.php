<?php

declare(strict_types=1);

namespace Weline\Websites\Setup;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Setup\Data\Context;
use Weline\Framework\Setup\Data\Setup;
use Weline\Framework\Setup\Db\ModelSetup;
use Weline\Framework\Setup\InstallInterface;
use Weline\Websites\Model\WebsiteAttributeEntity;
use Weline\Websites\Service\DefaultWebsiteService;
use Weline\Websites\Service\WebsiteBrandIdentitySeedService;

class Install implements InstallInterface
{
    /**
     * 安装时若无默认网站则插入一条（业务初始化，计划 3.10）
     */
    public function setup(Setup $setup, Context $context): void
    {
        $modelSetup = ObjectManager::make(ModelSetup::class);

        /** @var WebsiteAttributeEntity $entity */
        $entity = ObjectManager::getInstance(WebsiteAttributeEntity::class);
        $modelSetup->putModel($entity);
        // putModel only binds the model; value tables are created in install().
        $entity->install($modelSetup, $context);

        /** @var DefaultWebsiteService $defaultWebsiteService */
        $defaultWebsiteService = ObjectManager::getInstance(DefaultWebsiteService::class);
        $defaultWebsiteService->ensureDefaultWebsite();
        /** @var WebsiteBrandIdentitySeedService $brandIdentitySeed */
        $brandIdentitySeed = ObjectManager::getInstance(WebsiteBrandIdentitySeedService::class);
        $brandIdentitySeed->ensureDefaultWebsiteBrandIdentity();
    }
}
