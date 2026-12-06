<?php
declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Websites\Observer;

use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Websites\Service\DefaultWebsiteService;
use Weline\Websites\Service\Localization\WebsiteLanguageSortSeedService;
use Weline\Websites\Service\SiteContactSeedService;
use Weline\Websites\Service\StoreChannelSeedService;
use Weline\Websites\Service\WebsiteBrandIdentitySeedService;

/**
 * 系统升级完成后幂等补种 Websites 基础数据。
 *
 * ModuleSetupStage 的 Install 数据写入与 modules.php 的 setup_version 推进不在同一事务域：
 * 阶段回滚时 setup_version 可能已推进而种子数据丢失（桌面包首启/异常中断均会命中），
 * 导致 DetectWebsite 无 Website 可解析、前台全站 404。本观察者在每次 upgrade_after
 * 重放 Upgrade::setup() 中的幂等 ensure 种子，保证自愈；各步独立 try/catch 互不影响。
 */
class SetupUpgradeAfter implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        $steps = [
            'language_sort' => static function (): void {
                ObjectManager::getInstance(WebsiteLanguageSortSeedService::class)->seedMissingSortOrders();
            },
            'default_website' => static function (): void {
                ObjectManager::getInstance(DefaultWebsiteService::class)->ensureDefaultWebsite();
            },
            'brand_identity' => static function (): void {
                ObjectManager::getInstance(WebsiteBrandIdentitySeedService::class)->ensureDefaultWebsiteBrandIdentity();
            },
            'site_contact' => static function (): void {
                ObjectManager::getInstance(SiteContactSeedService::class)->ensureGlobalDefaults();
            },
            'store_channel' => static function (): void {
                ObjectManager::getInstance(StoreChannelSeedService::class)->ensureDefaults();
            },
        ];
        foreach ($steps as $name => $step) {
            // sqlite 单写者：后台优化任务等并发连接可能短暂持锁，locked 类错误重试一次。
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $step();
                    break;
                } catch (\Throwable $e) {
                    $locked = stripos($e->getMessage(), 'database is locked') !== false
                        || stripos($e->getMessage(), 'database table is locked') !== false;
                    if (!$locked || $attempt === 1) {
                        if (\function_exists('w_log_warning')) {
                            \w_log_warning(
                                '[Websites SetupUpgradeAfter] ' . $name . ' skipped: ' . $e->getMessage(),
                                [],
                                'websites_upgrade'
                            );
                        }
                        break;
                    }
                    usleep(300000);
                }
            }
        }
    }
}
