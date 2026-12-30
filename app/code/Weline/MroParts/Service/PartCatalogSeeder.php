<?php

declare(strict_types=1);

namespace Weline\MroParts\Service;

use Weline\Framework\Database\Model;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Model\Equipment;
use Weline\MroParts\Model\Part;
use Weline\MroParts\Model\PartCross;
use Weline\MroParts\Model\PartUsage;
use Weline\Product\Model\Shard\Offer;
use Weline\Product\Model\Shard\Product;
use Weline\Product\Repository\AttributeValueRepository;
use Weline\Product\Repository\MediaRepository;
use Weline\Product\Repository\OfferRepository;
use Weline\Product\Repository\ProductRepository;
use Weline\Product\Repository\StoreOfferRepository;
use Weline\Product\Repository\StoreProductRepository;
use Weline\Product\Service\CatalogOverlayResolver;
use Weline\Product\Service\NoopProductSearchProjectionMutationCoordinator;
use Weline\Product\Service\ProductIdentityV2Service;
use Weline\Product\Service\ProductShardProvisioner;
use Weline\Websites\Api\Catalog\StoreCatalogInterface;

/**
 * MRO 密封件种子服务（幂等、仅操作指定 website_id 的数据）：
 * 1) 通过官方仓储创建/复用 product_type = mro_part 的已发布商品与 Offer（写 EAV oem_number、quote_only=1）；
 *    store_product.selected / store_offer.selected 均保持 0（不勾选进原生商城目录，因此不进原生 PLP 与旧商品 sitemap）；
 * 2) 将零件领域数据、交叉关系、设备与适配位置写入模块自有表。
 */
class PartCatalogSeeder
{
    public const DEFAULT_DATA_FILE = __DIR__ . '/../Setup/SeedData/seals-20.php';

    public function seedWebsite(int $websiteId, ?string $dataFile = null): array
    {
        if ($websiteId <= 0) {
            throw new \InvalidArgumentException('seedWebsite requires a concrete website_id > 0');
        }
        $file = $dataFile ?? self::DEFAULT_DATA_FILE;
        $data = require $file;
        if (!is_array($data) || !is_array($data['parts'] ?? null)) {
            throw new \InvalidArgumentException('MRO seed data file invalid');
        }

        $provisioner = ObjectManager::getInstance(ProductShardProvisioner::class);
        $shardResult = $provisioner->provisionWebsite($websiteId, ['source' => 'mro-module-seed']);
        if (!$shardResult->isReady()) {
            throw new \RuntimeException('Product shard not ready: ' . (string)$shardResult->status);
        }

        $noop = new NoopProductSearchProjectionMutationCoordinator();
        $products = new ProductRepository($provisioner, null, null, $noop);
        $offers = new OfferRepository($provisioner, null, null, $noop);
        $attributes = new AttributeValueRepository($provisioner, new CatalogOverlayResolver(), null, $noop);
        $storeProducts = new StoreProductRepository($provisioner, null, $noop);
        $storeOffers = new StoreOfferRepository($provisioner, null, $offers, $noop);
        $media = ObjectManager::getInstance(MediaRepository::class);
        $identityV2 = ObjectManager::getInstance(ProductIdentityV2Service::class);

        $storeIds = [0];
        foreach (ObjectManager::getInstance(StoreCatalogInterface::class)->byWebsite($websiteId) as $store) {
            if ($store->id >= 0 && !in_array((int)$store->id, $storeIds, true)) {
                $storeIds[] = (int)$store->id;
            }
        }

        $partItems = $data['parts'];
        // 兜底询价商品（不进公开 verified 目录，仅承载图纸定制/非目录件号 RFQ 的官方报价单）
        $partItems[] = [
            'brand' => 'Custom RFQ',
            'oem_no' => 'CUSTOM-RFQ',
            'name' => 'Custom Seal RFQ (Non-Catalog OEM or Drawing-Based Inquiry)',
            'part_kind' => 'custom_service',
            'system_slug' => 'custom-seal',
            'system_label' => 'Custom Seal RFQ',
            'page_type' => 'custom',
            'lifecycle_status' => 'current',
            'priority' => 'B',
            'material_text' => null,
            'dimensions_text' => null,
            'dimensions_json' => [],
            'spec_note' => 'Placeholder offer for RFQ lines whose OEM number is not yet in the catalog or built from customer drawings.',
            'fitment_note' => 'Customer-specified dimensions, equipment model and OEM number.',
            'sources' => [],
            'cross' => [],
            'usages' => [],
            '_review_status' => 'draft',
        ];

        // 1. 设备容器入库
        $equipIdBySlug = [];
        foreach ((array)($data['equipment'] ?? []) as $eq) {
            $slug = strtolower((string)$eq['slug']);
            $eqId = $this->upsertEquipment($websiteId, $eq, $slug);
            $equipIdBySlug[$slug] = $eqId;
        }

        $stats = ['products' => 0, 'parts' => 0, 'crosses' => 0, 'usages' => 0, 'equipment' => count($equipIdBySlug)];

        // 2. 逐个零件创建/更新商品分片与领域表
        foreach ($partItems as $item) {
            $oemNo = trim((string)$item['oem_no']);
            $sku = 'MRO-' . $oemNo;
            $reviewStatus = (string)($item['_review_status'] ?? 'verified');

            $product = $products->findBySku($websiteId, $sku);
            $uuidProduct = $this->deterministicUuid('mro-part-product', $sku);
            $uuidOffer = $this->deterministicUuid('mro-part-offer', $sku);

            if ($product === null) {
                $product = $products->create($websiteId, [
                    Product::schema_fields_SKU => $sku,
                    Product::schema_fields_GLOBAL_PRODUCT_UUID => $uuidProduct,
                    Product::schema_fields_PRODUCT_TYPE => 'mro_part',
                ]);
            }
            $productId = (int)$product->getId();

            // 确保主表 product_type / provider_code 为 mro_part（不改动 status）
            $productModelForUpdate = $products->findById($websiteId, $productId);
            if ($productModelForUpdate !== null) {
                $productModelForUpdate->getQuery()->where('product_id', $productId)->update([
                    'product_type' => 'mro_part',
                    'provider_code' => 'mro_part',
                ]);
            }

            $existingOffers = $offers->listByProductIds($websiteId, [$productId]);
            $offerRow = null;
            foreach ($existingOffers as $candidate) {
                if (is_array($candidate) && ($candidate['sku'] ?? '') === $sku) {
                    $offerRow = $candidate;
                    break;
                }
            }
            if ($offerRow === null && $existingOffers !== []) {
                $offerRow = reset($existingOffers);
            }
            if (is_array($offerRow) && (int)($offerRow['offer_id'] ?? 0) > 0) {
                $offer = $offers->findById($websiteId, (int)$offerRow['offer_id']);
            } else {
                $offer = $offers->create($websiteId, [
                    Offer::schema_fields_PRODUCT_ID => $productId,
                    Offer::schema_fields_GLOBAL_OFFER_UUID => $uuidOffer,
                    Offer::schema_fields_SKU => $sku,
                ]);
            }
            if ($offer === null || (int)$offer->getId() <= 0) {
                throw new \RuntimeException('Offer create/read failed for ' . $sku);
            }
            $offerId = (int)$offer->getId();

            // identity_v2 幂等登记
            try {
                $identityV2->createProductWithUuid(
                    $uuidProduct,
                    $websiteId,
                    'mro_part',
                    'mro_part',
                    hash('sha256', 'mro-part-product:' . strtolower($sku))
                );
                $identityV2->createOfferWithUuid(
                    $uuidProduct,
                    $uuidOffer,
                    $sku,
                    hash('sha256', 'mro-part-offer:' . strtolower($sku))
                );
            } catch (\Throwable $e) {
                // 幂等重放冲突已由 request_hash 处理；其它异常记录不阻塞（报价链路读分片 product_id/sku）
            }

            // EAV 属性
            $name = (string)$item['name'];
            $specNote = (string)($item['spec_note'] ?? '');
            $attrs = [
                ['name', '', $name],
                ['name', 'en_US', $name],
                ['slug', '', $this->safeSlug($oemNo)],
                ['product_type', '', 'mro_part'],
                ['oem_number', '', $oemNo],
                ['quote_only', '', '1'],
                ['mro_page_type', '', (string)$item['page_type']],
                ['short_description', '', mb_substr($specNote, 0, 240)],
                ['description', '', $specNote . "\n" . (string)($item['fitment_note'] ?? '')],
            ];
            foreach ($attrs as [$code, $locale, $value]) {
                $attributes->writeExplicit($websiteId, 0, 'product', $productId, (string)$code, (string)$locale, (string)$value, false);
            }

            // 自绘工业 SVG 料号示意图（非盗图）
            $imgPath = $this->writePartSvg($oemNo, (string)$item['brand'], (string)$item['part_kind']);
            $attributes->writeExplicit($websiteId, 0, 'product', $productId, 'image', '', $imgPath, false);
            $blobKey = 'mro-part-svg-' . strtolower($oemNo);
            if ($media->findByBlobKey($websiteId, $blobKey) === null) {
                $media->create($websiteId, [
                    'product_id' => $productId,
                    'path' => $imgPath,
                    'blob_key' => $blobKey,
                    'position' => 1,
                    'role' => 'main',
                ]);
            }

            // 门店货架 selected = false（不进入原生商城 PLP 与旧商品 sitemap）
            foreach ($storeIds as $storeId) {
                $storeProducts->select($websiteId, $storeId, $productId, false);
                $storeOffers->select($websiteId, $storeId, $offerId, false);
            }

            // 发布（重读最新 publish_version，CAS 安全）
            $productFresh = $products->findById($websiteId, $productId);
            if ($productFresh !== null && (string)$productFresh->getData(Product::schema_fields_STATUS) !== Product::STATUS_PUBLISHED) {
                $products->publish($websiteId, $productId, (int)$productFresh->getData(Product::schema_fields_PUBLISH_VERSION));
            }
            $offerFresh = $offers->findById($websiteId, $offerId);
            if ($offerFresh !== null && (string)$offerFresh->getData(Offer::schema_fields_STATUS) !== Offer::STATUS_PUBLISHED) {
                $offers->publish($websiteId, $offerId, (int)$offerFresh->getData(Offer::schema_fields_PUBLISH_VERSION));
            }

            // 领域主表 upsert
            $partId = $this->upsertPart($websiteId, $item, $productId, $offerId, $reviewStatus);
            $stats['products']++;
            $stats['parts']++;

            // 交叉参考行（按 part_id 幂等重建）
            $this->deleteChildrenByPart(PartCross::class, $partId);
            foreach ((array)($item['cross'] ?? []) as $c) {
                $this->insertRow(PartCross::class, [
                    'website_id' => $websiteId,
                    'part_id' => $partId,
                    'related_no' => (string)$c['no'],
                    'related_no_norm' => MroUrl::normalizeOem((string)$c['no']),
                    'relation_type' => (string)($c['type'] ?? PartCross::RELATION_OEM_CROSS),
                    'brand_ns' => (string)($c['ns'] ?? ''),
                    'evidence_url' => (string)($c['url'] ?? ''),
                    'note' => (string)($c['note'] ?? ''),
                ]);
                $stats['crosses']++;
            }

            // 适配与位置号行
            $this->deleteChildrenByPart(PartUsage::class, $partId);
            foreach ((array)($item['usages'] ?? []) as $u) {
                $eqSlug = strtolower((string)$u['equipment']);
                if (!isset($equipIdBySlug[$eqSlug])) {
                    continue;
                }
                $this->insertRow(PartUsage::class, [
                    'website_id' => $websiteId,
                    'part_id' => $partId,
                    'equipment_id' => $equipIdBySlug[$eqSlug],
                    'system_slug' => (string)$item['system_slug'],
                    'position_no' => (string)($u['position'] ?? ''),
                    'qty' => (int)($u['qty'] ?? 0),
                    'constraint_text' => (string)($u['constraint'] ?? ''),
                    'fitment_basis' => (string)($u['basis'] ?? 'listed_direct'),
                    'evidence_url' => (string)($u['url'] ?? ''),
                ]);
                $stats['usages']++;
            }
        }

        return $stats;
    }

    private function upsertEquipment(int $websiteId, array $eq, string $slug): int
    {
        $existing = $this->fetchOne(Equipment::class, 'website_id = ? AND slug = ?', [$websiteId, $slug]);
        $fields = [
            'website_id' => $websiteId,
            'brand' => (string)$eq['brand'],
            'brand_slug' => (string)$eq['brand_slug'],
            'model' => (string)$eq['model'],
            'slug' => $slug,
            'summary' => (string)$eq['summary'],
            'sort_order' => (int)$eq['sort_order'],
        ];
        if ($existing !== null) {
            $this->updateRow(Equipment::class, (int)$existing['equipment_id'], $fields);

            return (int)$existing['equipment_id'];
        }

        return $this->insertRow(Equipment::class, $fields);
    }

    private function upsertPart(int $websiteId, array $item, int $productId, int $offerId, string $reviewStatus): int
    {
        $oemNorm = MroUrl::normalizeOem((string)$item['oem_no']);
        $fields = [
            'website_id' => $websiteId,
            'product_id' => $productId,
            'offer_id' => $offerId,
            'brand' => (string)$item['brand'],
            'oem_no' => (string)$item['oem_no'],
            'oem_no_norm' => $oemNorm,
            'name' => (string)$item['name'],
            'part_kind' => (string)$item['part_kind'],
            'system_slug' => (string)$item['system_slug'],
            'system_label' => (string)$item['system_label'],
            'page_type' => (string)$item['page_type'],
            'lifecycle_status' => (string)$item['lifecycle_status'],
            'priority' => (string)$item['priority'],
            'material_text' => $item['material_text'] !== null ? (string)$item['material_text'] : null,
            'dimensions_text' => $item['dimensions_text'] !== null ? (string)$item['dimensions_text'] : null,
            'dimensions_json' => json_encode($item['dimensions_json'] ?? [], JSON_UNESCAPED_UNICODE),
            'spec_note' => (string)($item['spec_note'] ?? ''),
            'fitment_note' => (string)($item['fitment_note'] ?? ''),
            'moq_text' => 'Confirm on RFQ',
            'lead_time_text' => 'Confirm on RFQ',
            'sources_json' => json_encode($item['sources'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'review_status' => $reviewStatus,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $existing = $this->fetchOne(Part::class, 'website_id = ? AND oem_no_norm = ?', [$websiteId, $oemNorm]);
        if ($existing !== null) {
            $partId = (int)$existing['part_id'];
            $this->updateRow(Part::class, $partId, $fields);

            return $partId;
        }
        $fields['created_at'] = date('Y-m-d H:i:s');

        return $this->insertRow(Part::class, $fields);
    }

    private function safeSlug(string $oem): string
    {
        $slug = strtolower((string)preg_replace('/[^a-z0-9]+/', '-', $oem));
        $slug = trim($slug, '-');
        if ($slug === '' || !ctype_alpha($slug[0])) {
            $slug = 'oem-' . $slug;
        }

        return $slug;
    }

    private function deterministicUuid(string $scope, string $sku): string
    {
        $hex = substr(hash('sha256', $scope . ':' . strtolower(trim($sku))), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }

    private function writePartSvg(string $oem, string $brand, string $kind): string
    {
        $dir = rtrim((string)(defined('PUB') ? PUB : BP . '/pub'), '/\\') . '/media/mro-parts';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fileBase = strtolower((string)preg_replace('/[^a-z0-9]+/', '-', $oem));
        $path = $dir . '/' . $fileBase . '.svg';
        $escOem = htmlspecialchars($oem, ENT_QUOTES, 'UTF-8');
        $escBrand = htmlspecialchars(strtoupper($brand), ENT_QUOTES, 'UTF-8');
        $hue = str_starts_with($brand, 'John') ? '#4D7C0F' : '#DC2626';
        $shape = match ($kind) {
            'oil_seal', 'packing' => '<circle cx="200" cy="185" r="95" fill="#1F2937" stroke="#F59E0B" stroke-width="18"/><circle cx="200" cy="185" r="52" fill="#111827" stroke="#9CA3AF" stroke-width="4"/>',
            'backup_ring', 'piston_ring', 'o_ring' => '<circle cx="200" cy="185" r="95" fill="none" stroke="#E5E7EB" stroke-width="16"/><rect x="188" y="72" width="24" height="36" fill="#111827"/>',
            default => '<circle cx="200" cy="185" r="96" fill="#1F2937" stroke="#F59E0B" stroke-width="16" stroke-dasharray="10 4"/><circle cx="200" cy="185" r="58" fill="none" stroke="#E5E7EB" stroke-width="8"/><circle cx="200" cy="185" r="22" fill="none" stroke="#9CA3AF" stroke-width="5"/>',
        };
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400" viewBox="0 0 400 400">'
            . '<rect width="400" height="400" fill="#111827"/>'
            . '<rect x="18" y="18" width="364" height="364" fill="none" stroke="#374151" stroke-width="2"/>'
            . $shape
            . '<rect x="18" y="318" width="364" height="64" fill="' . $hue . '"/>'
            . '<text x="30" y="358" font-family="Menlo,Consolas,monospace" font-size="30" font-weight="bold" fill="#FFFFFF">' . $escOem . '</text>'
            . '<text x="388" y="42" text-anchor="end" font-family="Menlo,Consolas,monospace" font-size="13" fill="#D1D5DB">' . $escBrand . '</text>'
            . '</svg>';
        file_put_contents($path, $svg);

        return '/media/mro-parts/' . $fileBase . '.svg';
    }

    private function fetchOne(string $modelClass, string $whereSql, array $params): ?array
    {
        /** @var Model $model */
        $model = ObjectManager::getInstance($modelClass);
        $stmt = $model->getConnection()->getConnection()->getLink()->prepare(
            'SELECT * FROM ' . $model->getTable() . ' WHERE ' . $whereSql . ' LIMIT 1'
        );
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function insertRow(string $modelClass, array $fields): int
    {
        $model = ObjectManager::getInstance($modelClass)->reset()->clearData();
        foreach ($fields as $k => $v) {
            $model->setData((string)$k, $v);
        }
        $model->save();

        return (int)$model->getId();
    }

    private function updateRow(string $modelClass, int $id, array $fields): void
    {
        /** @var Model $model */
        $model = ObjectManager::getInstance($modelClass);
        $pk = $model->getIdFieldName();
        $sets = [];
        $params = [];
        foreach ($fields as $k => $v) {
            $sets[] = '"' . str_replace('"', '', (string)$k) . '" = ?';
            $params[] = $v;
        }
        $params[] = $id;
        $stmt = $model->getConnection()->getConnection()->getLink()->prepare(
            'UPDATE ' . $model->getTable() . ' SET ' . implode(', ', $sets)
            . ' WHERE "' . str_replace('"', '', $pk) . '" = ?'
        );
        $stmt->execute($params);
    }

    private function deleteChildrenByPart(string $modelClass, int $partId): void
    {
        /** @var Model $model */
        $model = ObjectManager::getInstance($modelClass);
        $stmt = $model->getConnection()->getConnection()->getLink()->prepare(
            'DELETE FROM ' . $model->getTable() . ' WHERE part_id = ?'
        );
        $stmt->execute([$partId]);
    }
}
