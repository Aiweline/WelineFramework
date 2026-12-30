<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\MroUrl;
use Weline\MroParts\Service\PartRepository;

/**
 * 应用页（/applications 与 /applications/{slug}）——按真实系统聚合库内零件。
 *
 * @Extra type=fpc enabled=false public_path_patterns=/applications,/applications/*
 */
class Application extends FrontendController
{
    use MroPageTrait;

    /** 每个应用 slug 对应的系统 slug 集合 */
    private static function systemMap(): array
    {
        return [
            'hydraulic-pump-seals' => ['hydraulic-pump'],
            'hydraulic-steering-seals' => ['hydraulic-steering', 'steering-cylinder'],
            'lift-hitch-seals' => ['lift-hitch'],
            'remote-coupler-seals' => ['remote-coupler', 'scv-valve'],
        ];
    }

    private static function labels(): array
    {
        return [
            'hydraulic-pump-seals' => [
                'Hydraulic Pump Seals & Shaft Lip Seals',
                'Hydraulic pump overhaul seal kits, shaft lip seals and flat packing seals for legacy John Deere and Case IH pumps. Pump tag and serial plate checks prevent cross-displacement mismatch.',
            ],
            'hydraulic-steering-seals' => [
                'Power Steering Cylinder & Steering Hydraulic Seals',
                'Steering cylinder seal kits, backup rings, piston seal rings and HNBR O-rings for Carraro and standard steering cylinders, with S/N and front-wheel-assist checks.',
            ],
            'lift-hitch-seals' => [
                'Three-Point Hitch Lift & Load Control Seals',
                'Lift cover gasket kits with O-rings and load control shaft seals — replace multi-generation superseded numbers with verified cross references.',
            ],
            'remote-coupler-seals' => [
                'Remote Coupler, Breakaway & SCV Valve Seal Kits',
                'Breakaway coupler barrel O-ring kits, ISO remote coupler seal kits and SCV control valve overhaul seal kits for legacy tractor hydraulic remotes.',
            ],
        ];
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/applications,/applications/* */
    public function index(): string
    {
        $websiteId = $this->mroWebsiteId();
        $repo = ObjectManager::getInstance(PartRepository::class);
        $all = $websiteId > 0 ? $repo->allParts($websiteId, ['verified_only' => true]) : [];
        $labels = self::labels();
        $cards = [];
        foreach (self::systemMap() as $slug => $systemSlugs) {
            $matched = array_values(array_filter(
                $all,
                static fn(array $p): bool => in_array((string)$p['system_slug'], $systemSlugs, true)
            ));
            $cards[] = [
                'slug' => $slug,
                'title' => $labels[$slug][0],
                'summary' => $labels[$slug][1],
                'count' => count($matched),
                'sample' => array_slice($matched, 0, 3),
            ];
        }

        return $this->renderMroPage(
            'application-index',
            'Hydraulic Seal Applications by Tractor System | SpecParts Supply',
            'Seal and gasket applications grouped by tractor hydraulic system: pump, power steering cylinder, lift/load control and remote couplers.',
            '/applications',
            ['application_cards' => $cards]
        );
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/applications,/applications/* */
    public function view(): string
    {
        $slug = strtolower($this->mroParam('slug'));
        $map = self::systemMap();
        if (!isset($map[$slug])) {
            $this->mroNotFound('Application page not found');
        }
        $websiteId = $this->mroWebsiteId();
        $repo = ObjectManager::getInstance(PartRepository::class);
        $all = $websiteId > 0 ? $repo->allParts($websiteId, ['verified_only' => true]) : [];
        $systemSlugs = $map[$slug];
        $matched = array_values(array_filter(
            $all,
            static fn(array $p): bool => in_array((string)$p['system_slug'], $systemSlugs, true)
        ));
        $labels = self::labels();
        [$label, $summary] = $labels[$slug];

        return $this->renderMroPage(
            'application-view',
            $label . ' | SpecParts Supply',
            $summary,
            '/applications/' . $slug,
            [
                'app_slug' => $slug,
                'app_title' => $label,
                'app_summary' => $summary,
                'parts' => $matched,
            ]
        );
    }
}
