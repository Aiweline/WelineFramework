<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\MroUrl;
use Weline\MroParts\Service\PartRepository;

/**
 * 交叉参考入口与交叉号对照页（/cross-reference、/cross-reference/{no}）。
 *
 * 规则：主 OEM 号访问 /cross-reference/{主OEM} → 301 到 /parts/{OEM}（一 Part 一 canonical）；
 * 旧号/售后号/交叉号访问 → 200 独立对照页（自引用 canonical）；未知编号 → 真 404。
 *
 * @Extra type=fpc enabled=false public_path_patterns=/cross-reference,/cross-reference/*
 */
class Cross extends FrontendController
{
    use MroPageTrait;

    /** @Extra type=fpc enabled=false public_path_patterns=/cross-reference,/cross-reference/* */
    public function index(): string
    {
        $websiteId = $this->mroWebsiteId();
        $q = $this->mroParam('q');
        if ($q !== '') {
            $norm = MroUrl::normalizeOem($q);
            $this->mroRedirect301(MroUrl::crossPath($q));
        }
        $repo = ObjectManager::getInstance(PartRepository::class);
        $rows = $websiteId > 0 ? $repo->crossRowsForWebsite($websiteId, 600) : [];

        return $this->renderMroPage(
            'cross-index',
            'OEM Cross Reference Directory | SpecParts Supply',
            'Cross reference lookup for John Deere and Case IH seal kits, O-rings, shaft seals and gaskets — superseded numbers, OEM crosses and aftermarket equivalents.',
            '/cross-reference',
            ['cross_rows' => $rows]
        );
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/cross-reference,/cross-reference/* */
    public function view(): string
    {
        $websiteId = $this->mroWebsiteId();
        $no = $this->mroParam('no');
        if ($websiteId <= 0 || trim($no) === '') {
            $this->mroNotFound('Cross reference number required');
        }

        $repo = ObjectManager::getInstance(PartRepository::class);
        $lookup = $repo->crossLookup($websiteId, $no);

        if (is_array($lookup['primary_part'])) {
            $this->mroRedirect301(MroUrl::partPath((string)$lookup['primary_part']['oem_no']));
        }
        $matches = $lookup['matches'];
        if ($matches === []) {
            $this->mroNotFound('Cross reference not found: ' . $no);
        }

        $displayNo = (string)($matches[0]['related_no'] ?: $no);
        $title = $displayNo . ' Cross Reference & Replacement | SpecParts Supply';
        $description = 'Cross reference and supersession details for part number ' . $displayNo . ', including replacement OEM numbers and compatible equipment references.';

        return $this->renderMroPage(
            'cross-view',
            $title,
            $description,
            MroUrl::crossPath($displayNo),
            ['display_no' => $displayNo, 'matches' => $matches]
        );
    }
}
