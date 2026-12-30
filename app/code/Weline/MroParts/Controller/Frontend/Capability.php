<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\PartRepository;

/**
 * 能力与工艺说明页（/capabilities）。
 *
 * @Extra type=fpc enabled=false public_path_patterns=/capabilities,/capabilities/*
 */
class Capability extends FrontendController
{
    use MroPageTrait;

    /** @Extra type=fpc enabled=false public_path_patterns=/capabilities,/capabilities/* */
    public function index(): string
    {
        $websiteId = $this->mroWebsiteId();
        $repo = ObjectManager::getInstance(PartRepository::class);
        $stats = $websiteId > 0 ? $repo->stats($websiteId) : ['parts' => 0, 'crosses' => 0, 'equipment' => 0, 'systems' => 0];

        return $this->renderMroPage(
            'capabilities',
            'Seal Materials, Cross Reference & Custom Capabilities | SpecParts Supply',
            'Material scope (NBR, HNBR, PTFE polymer seals, foam and composite gaskets), cross-reference verification workflow and sample/drawing based custom RFQ.',
            '/capabilities',
            ['stats' => $stats]
        );
    }
}
