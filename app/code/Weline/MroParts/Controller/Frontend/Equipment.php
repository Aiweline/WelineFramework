<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\MroUrl;
use Weline\MroParts\Service\PartRepository;

/**
 * 设备库：品牌、型号与系统定位页（/equipment...）。
 *
 * @Extra type=fpc enabled=false public_path_patterns=/equipment,/equipment/*
 */
class Equipment extends FrontendController
{
    use MroPageTrait;

    /** @Extra type=fpc enabled=false public_path_patterns=/equipment,/equipment/* */
    public function index(): string
    {
        $websiteId = $this->mroWebsiteId();
        $repo = ObjectManager::getInstance(PartRepository::class);
        $equipment = $websiteId > 0 ? $repo->equipmentList($websiteId) : [];

        return $this->renderMroPage(
            'equipment-index',
            'Equipment Seal & Parts Lookup by Model | SpecParts Supply',
            'Find hydraulic pump, steering cylinder and lift seals by tractor brand and model — John Deere and Case IH legacy platforms with cross references and BOM position numbers.',
            '/equipment',
            ['equipment_list' => $equipment]
        );
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/equipment,/equipment/* */
    public function resolve(): string
    {
        $websiteId = $this->mroWebsiteId();
        $slug = strtolower($this->mroParam('slug'));
        $repo = ObjectManager::getInstance(PartRepository::class);
        if ($websiteId <= 0 || $slug === '') {
            $this->mroNotFound('Equipment not found');
        }

        $equipment = $repo->equipmentBySlug($websiteId, $slug);
        if ($equipment !== null) {
            return $this->renderModel($websiteId, $equipment);
        }

        $brandRows = $repo->equipmentByBrandSlug($websiteId, $slug);
        if ($brandRows !== []) {
            $brandName = (string)$brandRows[0]['brand'];
            $title = $brandName . ' Parts & Seal Kits by Model | SpecParts Supply';
            $description = 'Browse ' . $brandName . ' tractor models supported for OEM part number lookup, cross reference and hydraulic seal kits.';

            return $this->renderMroPage(
                'equipment-brand',
                $title,
                $description,
                MroUrl::equipmentBrandPath($slug),
                ['brand_name' => $brandName, 'brand_slug' => $slug, 'equipment_list' => $brandRows]
            );
        }

        $this->mroNotFound('Equipment brand or model not found: ' . $slug);
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/equipment,/equipment/* */
    public function model(): string
    {
        $websiteId = $this->mroWebsiteId();
        $slug = strtolower($this->mroParam('slug'));
        $repo = ObjectManager::getInstance(PartRepository::class);
        $equipment = $websiteId > 0 ? $repo->equipmentBySlug($websiteId, $slug) : null;
        if ($equipment === null) {
            $this->mroNotFound('Equipment model not found');
        }

        return $this->renderModel($websiteId, $equipment);
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/equipment,/equipment/* */
    public function system(): string
    {
        $websiteId = $this->mroWebsiteId();
        $slug = strtolower($this->mroParam('slug'));
        $systemSlug = strtolower($this->mroParam('system'));
        $repo = ObjectManager::getInstance(PartRepository::class);
        if ($websiteId <= 0 || $slug === '' || $systemSlug === '') {
            $this->mroNotFound('System page parameters missing');
        }

        $equipment = $repo->equipmentBySlug($websiteId, $slug);
        if ($equipment === null) {
            $this->mroNotFound('Equipment model not found');
        }
        $rows = $repo->usagesForEquipmentSystem($websiteId, (int)$equipment['equipment_id'], $systemSlug);
        if ($rows === []) {
            $this->mroNotFound('No listed parts for this equipment system');
        }

        $labelMap = [
            'hydraulic-pump' => 'Hydraulic Pump',
            'hydraulic-steering' => 'Hydraulic & Steering Pump',
            'steering-cylinder' => 'Power Steering Cylinder',
            'remote-coupler' => 'Remote Hydraulic Couplers',
            'scv-valve' => 'SCV Control Valve',
            'lift-hitch' => 'Lift & Load Control',
        ];
        $systemLabel = $labelMap[$systemSlug] ?? ucwords(str_replace('-', ' ', $systemSlug));
        $equipLabel = (string)$equipment['brand'] . ' ' . (string)$equipment['model'];
        $title = $equipLabel . ' ' . $systemLabel . ' Seals & BOM | SpecParts Supply';
        $description = $equipLabel . ' ' . $systemLabel . ' seal parts with OEM part numbers, verified cross references and fitment constraints.';

        // Blender 3D 压缩爆炸模型（.glb + Draco）与海报图静态路径
        $eqSlug = (string)$equipment['slug'];
        $modelKey = $eqSlug . '/' . $systemSlug;
        $fileKey = preg_replace('/[^a-z0-9_-]/i', '', str_replace('/', '__', $modelKey));
        $modelsDir = rtrim((string)constant('BP'), '/\\') . '/app/code/Weline/MroParts/view/statics/models';
        $glbFile = $modelsDir . '/' . $fileKey . '.glb';
        $webpFile = $modelsDir . '/' . $fileKey . '.webp';
        $hasModel = is_file($glbFile);

        $modelMeta = [];
        $manifestFile = $modelsDir . '/manifest.json';
        if ($hasModel && is_file($manifestFile)) {
            $decoded = json_decode((string)file_get_contents($manifestFile), true);
            if (is_array($decoded) && isset($decoded['models'][$modelKey]) && is_array($decoded['models'][$modelKey])) {
                $modelMeta = $decoded['models'][$modelKey];
            }
        }

        return $this->renderMroPage(
            'equipment-system',
            $title,
            $description,
            MroUrl::equipmentSystemPath((string)$equipment['slug'], $systemSlug),
            [
                'equipment' => $equipment,
                'systems' => $repo->systemsForEquipment($websiteId, (int)$equipment['equipment_id']),
                'system_slug' => $systemSlug,
                'system_label' => $systemLabel,
                'usages' => $rows,
                'has_3d_model' => $hasModel,
                'model_url' => $hasModel
                    ? \Weline\Framework\View\PublicStaticUrl::fromModuleSource('Weline_MroParts::models/' . $fileKey . '.glb')
                        . '?v=' . substr((string)hash_file('sha1', $glbFile), 0, 12)
                    : '',
                'poster_url' => is_file($webpFile)
                    ? \Weline\Framework\View\PublicStaticUrl::fromModuleSource('Weline_MroParts::models/' . $fileKey . '.webp')
                    : '',
                'model_meta' => $modelMeta,
            ]
        );
    }

    /** @param array<string, mixed> $equipment */
    private function renderModel(int $websiteId, array $equipment): string
    {
        $repo = ObjectManager::getInstance(PartRepository::class);
        $equipmentId = (int)$equipment['equipment_id'];
        $systems = $repo->systemsForEquipment($websiteId, $equipmentId);
        $parts = $repo->allParts($websiteId, ['verified_only' => true, 'equipment_id' => $equipmentId]);

        $equipLabel = (string)$equipment['brand'] . ' ' . (string)$equipment['model'];
        $title = $equipLabel . ' Hydraulic & Seal Parts | SpecParts Supply';
        $description = (string)$equipment['summary'];

        return $this->renderMroPage(
            'equipment-model',
            $title,
            $description,
            MroUrl::equipmentModelPath((string)$equipment['slug']),
            [
                'equipment' => $equipment,
                'systems' => $systems,
                'parts' => $parts,
            ]
        );
    }
}
