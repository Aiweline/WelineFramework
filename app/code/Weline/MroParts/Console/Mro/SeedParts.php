<?php

declare(strict_types=1);

namespace Weline\MroParts\Console\Mro;

use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;
use Weline\MroParts\Service\PartCatalogSeeder;
use Weline\SystemConfig\Api\ConfigStore;
use Weline\Websites\Api\Catalog\WebsiteCatalogInterface;

/**
 * 官方 CLI：mro:seed-parts --website=<id或code>
 *
 * 幂等写入 mro_part 类型商品（官方分片仓储）与 MRO 领域表，并为该网站开启
 * 通用配置 unknown_category_mode = not_found（防止未知分类软 404 门面页）。
 */
final class SeedParts extends CommandAbstract
{
    public function execute(array $args = [], array $data = []): int
    {
        $printing = ObjectManager::getInstance(Printing::class);
        $websiteArg = '';
        foreach ($args as $i => $arg) {
            $raw = trim((string)$arg);
            if (str_starts_with($raw, '--website=')) {
                $websiteArg = substr($raw, 10);
            } elseif ($raw === '--website' && isset($args[$i + 1])) {
                $websiteArg = (string)$args[$i + 1];
            }
        }

        /** @var WebsiteCatalogInterface $websites */
        $websites = ObjectManager::getInstance(WebsiteCatalogInterface::class);
        $target = null;
        foreach ($websites->all() as $w) {
            if ($websiteArg === '') {
                continue;
            }
            if (ctype_digit($websiteArg) && (int)$w->id === (int)$websiteArg) {
                $target = $w;
                break;
            }
            if (!ctype_digit($websiteArg) && (string)$w->code === $websiteArg) {
                if ($target !== null) {
                    $printing->error('Ambiguous website code, pass numeric --website=<id>. Candidates include website_id=' . $w->id);

                    return 2;
                }
                $target = $w;
            }
        }

        if ($target === null) {
            $msg = 'Specify an existing --website=<website_id> (e.g. local mro-demo website_id=1116).';
            $printing->error($msg);

            return 1;
        }

        $websiteId = (int)$target->id;
        $printing->note('Seeding MRO seal catalog for website_id=' . $websiteId . ' code=' . $target->code . ' url=' . $target->url);

        /** @var PartCatalogSeeder $seeder */
        $seeder = ObjectManager::getInstance(PartCatalogSeeder::class);
        $stats = $seeder->seedWebsite($websiteId);

        // 开启本站「未知分类返回真 404」通用配置（scope = website_code.default.default）
        try {
            /** @var ConfigStore $configStore */
            $configStore = ObjectManager::getInstance(ConfigStore::class);
            $scope = strtolower((string)$target->code) . '.default.default';
            $configStore->setScopedConfig(
                'unknown_category_mode',
                'not_found',
                'Weline_Product',
                'frontend',
                $scope,
                'default'
            );
        } catch (\Throwable $e) {
            $printing->warning('unknown_category_mode config write skipped: ' . $e->getMessage());
        }

        $printing->success('MRO seed done: ' . json_encode($stats, JSON_UNESCAPED_UNICODE));
        $printing->note('Next: run php bin/w sitemap:refresh --website=' . $websiteId . ' and php bin/w fpc:clear -w ' . $websiteId . ' --all -f');

        return 0;
    }
}
