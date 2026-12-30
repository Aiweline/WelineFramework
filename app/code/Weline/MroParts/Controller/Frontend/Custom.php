<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\PartRepository;

/**
 * 定制密封件落地页（/custom 与受控子路径）。
 *
 * @Extra type=fpc enabled=false public_path_patterns=/custom,/custom/*
 */
class Custom extends FrontendController
{
    use MroPageTrait;

    /** @Extra type=fpc enabled=false public_path_patterns=/custom,/custom/* */
    public function index(): string
    {
        $slug = strtolower($this->mroParam('slug'));
        $allowed = [
            '',
            'hydraulic-seals',
            'gaskets-shims',
        ];
        if (!in_array($slug, $allowed, true)) {
            $this->mroNotFound('Custom page not found');
        }

        $websiteId = $this->mroWebsiteId();
        $repo = ObjectManager::getInstance(PartRepository::class);
        $customParts = $websiteId > 0
            ? $repo->allParts($websiteId, ['verified_only' => true, 'page_type' => 'custom'])
            : [];

        $title = $slug === ''
            ? 'Custom Seal Manufacturing by Sample or Drawing | SpecParts Supply'
            : 'Custom Hydraulic Seals & Gaskets RFQ | SpecParts Supply';

        return $this->renderMroPage(
            'custom',
            $title,
            'Custom PTFE backup rings, piston seal rings, flat packing seals, foam pump gaskets and composite gaskets built to verified dimensions or samples.',
            $slug === '' ? '/custom' : '/custom/' . $slug,
            [
                'slug' => $slug,
                'custom_parts' => $customParts,
            ]
        );
    }
}
