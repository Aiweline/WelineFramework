<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\MroUrl;
use Weline\MroParts\Service\PartRepository;

/**
 * 零件目录与零件详情（/parts、/parts/{OEM}）。
 *
 * 首期关闭 FPC：保证价格/交叉/上下架与参数调整实时生效，避免旧货号缓存残留。
 *
 * @Extra type=fpc enabled=false public_path_patterns=/parts,/parts/*
 */
class Part extends FrontendController
{
    use MroPageTrait;

    /** @Extra type=fpc enabled=false public_path_patterns=/parts,/parts/* */
    public function index(): string
    {
        $websiteId = $this->mroWebsiteId();
        $q = $this->mroParam('q');
        $brand = $this->mroParam('brand');
        $system = $this->mroParam('system');
        $pageType = $this->mroParam('page_type');

        $repo = ObjectManager::getInstance(PartRepository::class);

        // 精确件号或唯一交叉号搜索直达主件 canonical，减少一次点击与中间页收录
        if ($q !== '' && $brand === '' && $system === '') {
            $norm = MroUrl::normalizeOem($q);
            $exact = $repo->findByOem($websiteId, $norm);
            if ($exact !== null && strcasecmp(trim($q), (string)$exact['oem_no']) === 0) {
                $this->mroRedirect301(MroUrl::partPath((string)$exact['oem_no']));
            }
            if ($exact !== null && $norm === (string)$exact['oem_no_norm']) {
                $this->mroRedirect301(MroUrl::partPath((string)$exact['oem_no']));
            }
            $lookup = $repo->crossLookup($websiteId, $norm);
            $uniquePrimaryIds = [];
            foreach ($lookup['matches'] as $match) {
                $uniquePrimaryIds[(int)$match['part_id']] = (string)$match['primary_oem'];
            }
            if (count($uniquePrimaryIds) === 1) {
                $this->mroRedirect301(MroUrl::partPath((string)reset($uniquePrimaryIds)));
            }
        }

        $parts = $repo->allParts($websiteId, [
            'verified_only' => true,
            'q' => $q,
            'brand' => $brand,
            'system' => $system,
            'page_type' => $pageType,
        ]);

        $allParts = $repo->allParts($websiteId, ['verified_only' => true]);
        $brands = [];
        $systems = [];
        foreach ($allParts as $p) {
            $brands[(string)$p['brand']] = true;
            $systems[(string)$p['system_slug']] = (string)$p['system_label'];
        }
        ksort($systems);

        $title = $q !== '' || $brand !== '' || $system !== ''
            ? 'Seal & Part Search Results | SpecParts Supply'
            : 'OEM Part Numbers & Seal Kits Catalog | SpecParts Supply';
        $description = 'Search hydraulic pump, steering cylinder, lift and coupler seals by OEM part number, cross reference or equipment model. Verified source links on every part.';

        return $this->renderMroPage('part-index', $title, $description, '/parts', [
            'parts' => $parts,
            'total_count' => count($allParts),
            'brands' => array_keys($brands),
            'systems' => $systems,
            'filters' => ['q' => $q, 'brand' => $brand, 'system' => $system, 'page_type' => $pageType],
            'stats' => $repo->stats($websiteId),
        ], ($q !== '' || $brand !== '' || $system !== '') ? 'noindex,follow' : 'index,follow');
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/parts,/parts/* */
    public function view(): string
    {
        $websiteId = $this->mroWebsiteId();
        $rawOem = $this->mroParam('oem');
        if ($rawOem === '' || $websiteId <= 0) {
            $this->mroNotFound('Part number required');
        }

        $repo = ObjectManager::getInstance(PartRepository::class);
        $part = $repo->findByOem($websiteId, $rawOem);
        if ($part !== null) {
            $canonicalOem = (string)$part['oem_no'];
            if ($this->mroRawPartSegmentFromUri() !== $canonicalOem) {
                $this->mroRedirect301(MroUrl::partPath($canonicalOem));
            }
        } else {
            $lookup = $repo->crossLookup($websiteId, $rawOem);
            $byPart = [];
            foreach ($lookup['matches'] as $match) {
                $byPart[(int)$match['part_id']] = (string)$match['primary_oem'];
            }
            if (count($byPart) === 1) {
                $this->mroRedirect301(MroUrl::partPath((string)reset($byPart)));
            }
            if (count($byPart) > 1) {
                $this->mroRedirect301(MroUrl::crossPath($rawOem));
            }
            $this->mroNotFound('Part number not found: ' . $rawOem);
        }

        $partId = (int)$part['part_id'];
        $crosses = $repo->crossForPart($partId);
        $usages = $repo->usagesForPart($websiteId, $partId);
        $sources = json_decode((string)($part['sources_json'] ?? ''), true);
        if (!is_array($sources)) {
            $sources = [];
        }
        $dimensions = json_decode((string)($part['dimensions_json'] ?? ''), true);
        if (!is_array($dimensions)) {
            $dimensions = [];
        }

        $related = $repo->allParts($websiteId, [
            'verified_only' => true,
            'system' => (string)$part['system_slug'],
        ]);
        $related = array_values(array_filter(
            $related,
            static fn(array $row): bool => (int)$row['part_id'] !== $partId
        ));
        $related = array_slice($related, 0, 6);

        $title = (string)$part['oem_no'] . ' ' . (string)$part['name'] . ' | ' . (string)$part['brand'];
        $description = mb_substr(
            (string)$part['brand'] . ' ' . (string)$part['oem_no'] . ' — ' . (string)$part['name']
            . '. System: ' . (string)$part['system_label']
            . '. Cross references and equipment fitment with verified sources.',
            0,
            300
        );

        return $this->renderMroPage('part-view', $title, $description, MroUrl::partPath((string)$part['oem_no']), [
            'part' => $part,
            'crosses' => $crosses,
            'usages' => $usages,
            'sources' => $sources,
            'dimensions' => $dimensions,
            'related' => $related,
        ]);
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/parts,/parts/* */
    public function invalid(): string
    {
        $this->mroNotFound('Page not found');
    }
}
