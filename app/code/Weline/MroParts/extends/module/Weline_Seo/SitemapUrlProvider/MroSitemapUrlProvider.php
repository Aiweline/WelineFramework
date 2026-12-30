<?php

declare(strict_types=1);

namespace Weline\MroParts\Extends\Module\Weline_Seo\SitemapUrlProvider;

use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\MroUrl;
use Weline\MroParts\Service\PartRepository;
use Weline\Seo\Interface\SitemapUrlProviderInterface;
use Weline\Websites\Api\Catalog\WebsiteCatalogInterface;

/**
 * MRO 零件、设备树、定制与应用页的 Sitemap Provider。
 *
 * 只输出模块 MroUrl 定义的唯一 canonical 地址；supportsSiteLanguagePathExpansion=false，
 * 由模块自行控制语言桶 URL，避免与页面 canonical 规则不一致。
 */
class MroSitemapUrlProvider implements SitemapUrlProviderInterface
{
    public function getScope(): string
    {
        return 'mro_catalog';
    }

    public function getModule(): string
    {
        return 'Weline_MroParts';
    }

    public function getWebsiteIds(): array
    {
        try {
            return $this->parts()->websitesWithParts();
        } catch (\Throwable) {
            return [];
        }
    }

    public function getUrlsForWebsite(int $websiteId): array
    {
        if ($websiteId <= 0) {
            return [];
        }
        try {
            $base = $this->resolveBaseUrl($websiteId);
            if ($base === '') {
                return [];
            }
            $parts = $this->parts();
            $urls = [];
            $seenLoc = [];

            $push = static function (string $path, string $key, string $priority, string $changefreq) use (&$urls, &$seenLoc, $base): void {
                $loc = $base . $path;
                if (isset($seenLoc[$loc])) {
                    return;
                }
                $seenLoc[$loc] = true;
                $urls[] = [
                    'url_key' => $key,
                    'loc' => $loc,
                    'changefreq' => $changefreq,
                    'priority' => $priority,
                    'metadata' => [
                        'source' => 'Weline_MroParts',
                        'path' => $path,
                    ],
                ];
            };

            $push('/parts', 'mro:parts-index', '0.9', 'daily');

            foreach ($parts->allParts($websiteId, ['verified_only' => true]) as $part) {
                $push(MroUrl::partPath((string)$part['oem_no']), 'mro:part:' . (int)$part['part_id'], '0.8', 'weekly');
            }

            $push('/equipment', 'mro:equipment-index', '0.8', 'weekly');
            foreach ($parts->equipmentList($websiteId) as $equipment) {
                $brandSlug = (string)$equipment['brand_slug'];
                $equipSlug = (string)$equipment['slug'];
                $push(MroUrl::equipmentBrandPath($brandSlug), 'mro:eq-brand:' . $brandSlug, '0.7', 'weekly');
                $push(MroUrl::equipmentModelPath($equipSlug), 'mro:eq-model:' . $equipSlug, '0.8', 'weekly');
                foreach ($parts->systemsForEquipment($websiteId, (int)$equipment['equipment_id']) as $system) {
                    $systemSlug = (string)$system['system_slug'];
                    $push(
                        MroUrl::equipmentSystemPath($equipSlug, $systemSlug),
                        'mro:eq-system:' . $equipSlug . ':' . $systemSlug,
                        '0.7',
                        'monthly'
                    );
                }
            }

            $push('/custom', 'mro:custom-index', '0.8', 'monthly');
            $push('/applications', 'mro:applications-index', '0.8', 'monthly');
            foreach (MroUrl::applicationSlugs() as $appSlug) {
                $push('/applications/' . $appSlug, 'mro:application:' . $appSlug, '0.7', 'monthly');
            }
            $push('/capabilities', 'mro:capabilities', '0.6', 'monthly');

            return $urls;
        } catch (\Throwable $e) {
            if (function_exists('w_log_error')) {
                w_log_error('MRO sitemap provider failed: ' . $e->getMessage(), [], 'mro_sitemap');
            }

            return [];
        }
    }

    public function getDescription(): string
    {
        return 'MRO parts, equipment trees, custom and application pages (canonical URLs only)';
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function supportsSiteLanguagePathExpansion(): bool
    {
        return false;
    }

    private function parts(): PartRepository
    {
        return ObjectManager::getInstance(PartRepository::class);
    }

    private function resolveBaseUrl(int $websiteId): string
    {
        /** @var WebsiteCatalogInterface $websites */
        $websites = ObjectManager::getInstance(WebsiteCatalogInterface::class);
        foreach ($websites->all() as $website) {
            if ((int)$website->id === $websiteId) {
                return rtrim(trim((string)$website->url), '/');
            }
        }

        return '';
    }
}
