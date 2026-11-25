<?php
declare(strict_types=1);

/**
 * TEST-P2A-06 fixture：Website 父价 + Store cleared 覆盖
 *
 * stdin JSON:
 *   { "action": "prepare"|"restore"|"cleanup", "product_id"?: int, "offer_id"?: int, "website_id"?: int, "store_id"?: int, "currency"?: string }
 * stdout JSON: ok + ids
 */

use Weline\Cart\Service\CartHarnessCatalog;
use Weline\Framework\Manager\ObjectManager;
use Weline\Inventory\Service\InventoryService;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Product\Model\Shard\Offer;
use Weline\Product\Model\Shard\Product;
use Weline\Product\Repository\AttributeValueRepository;
use Weline\Product\Repository\OfferRepository;
use Weline\Product\Repository\PriceRepository;
use Weline\Product\Repository\ProductRepository;

require dirname(__DIR__, 7) . '/app/bootstrap.php';

const P2A06_PRODUCT_BASE = 910600;
const P2A06_CURRENCY = 'CNY';
const P2A06_PARENT_MINOR = 2599;
// 本环境 storefront scope 解析到 store_id=0（website 0 唯一 default 店），
// store 覆盖与 website 价同层；CNY 父价占住 (store0,CNY) 行，cleared 只能落在其它展示币种。
// 展示币种由 RequestContext::route.currency 决定（本环境实测 USD）。
const P2A06_OVERLAY_CURRENCIES = ['USD'];
const P2A06_OVERLAY_STORE_ID = 0;

/**
 * @return array<string, mixed>
 */
function p2a06_read_input(): array
{
    $raw = stream_get_contents(STDIN);
    $decoded = json_decode($raw !== false && $raw !== '' ? $raw : '{}', true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param array<string, mixed> $payload
 */
function p2a06_output(array $payload): never
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

function p2a06_fail(string $message): never
{
    p2a06_output(['ok' => false, 'error' => $message]);
}

/**
 * @return array{website_id:int,store_id:int,currency:string,product_id:int}
 */
function p2a06_scope(array $input): array
{
    $websiteId = isset($input['website_id']) ? (int)$input['website_id'] : 0;
    $storeId = isset($input['store_id']) ? (int)$input['store_id'] : 1;
    $currency = strtoupper(trim((string)($input['currency'] ?? P2A06_CURRENCY))) ?: P2A06_CURRENCY;
    $productId = isset($input['product_id']) ? (int)$input['product_id'] : (P2A06_PRODUCT_BASE + random_int(1, 899));

    return [
        'website_id' => $websiteId,
        'store_id' => $storeId,
        'currency' => $currency,
        'product_id' => $productId,
    ];
}

function p2a06_delete_prices(PriceRepository $prices, int $websiteId, int $offerId, string $currency): void
{
    foreach (P2A06_OVERLAY_CURRENCIES as $overlayCurrency) {
        foreach ([0, 1, 2, 3, 4, 5] as $storeId) {
            try {
                $prices->deleteOverlay($websiteId, $storeId, $offerId, $overlayCurrency);
            } catch (Throwable) {
                // best-effort
            }
        }
    }
}

function p2a06_find_offer_by_product(int $websiteId, int $productId): ?Offer
{
    /** @var Offer $offer */
    $offer = ObjectManager::create(Offer::class, [], false);
    $row = $offer->forWebsite($websiteId)
        ->reset()
        ->where(Offer::schema_fields_PRODUCT_ID, $productId)
        ->find()
        ->fetch();
    if ($row instanceof Offer && (int)$row->getId() > 0) {
        return $row;
    }

    return null;
}

/**
 * @return array<string, mixed>
 */
function p2a06_prepare(array $input): array
{
    $om = ObjectManager::getInstance();
    $scope = p2a06_scope($input);
    $websiteId = $scope['website_id'];
    $storeId = $scope['store_id'];
    $currency = $scope['currency'];

    /** @var OfferRepository $offers */
    $offers = $om->get(OfferRepository::class);
    /** @var PriceRepository $prices */
    $prices = $om->get(PriceRepository::class);
    /** @var ProductRepository $products */
    $products = $om->get(ProductRepository::class);
    /** @var AttributeValueRepository $attributes */
    $attributes = $om->get(AttributeValueRepository::class);

    // cart.add 快照解析要求真实已发布 Product + Offer（draft offer 会报「Offer 未发布」）。
    $productUuid = 'e2e-p2a06-p-' . bin2hex(random_bytes(6));
    $offerUuid = 'e2e-p2a06-' . bin2hex(random_bytes(6));
    $sku = 'E2E-P2A06-' . substr($offerUuid, -10);

    $product = $products->create($websiteId, [
        Product::schema_fields_SKU => $sku,
        Product::schema_fields_GLOBAL_PRODUCT_UUID => $productUuid,
    ]);
    $productId = (int)$product->getId();
    if ($productId <= 0) {
        p2a06_fail('product create failed');
    }
    $attributes->writeExplicit($websiteId, 0, 'product', $productId, 'name', '', 'E2E P2A06 Price Cleared', true);
    $attributes->writeExplicit($websiteId, 0, 'product', $productId, 'product_type', '', 'simple', true);
    $products->publish($websiteId, $productId, 0);

    $existing = p2a06_find_offer_by_product($websiteId, $productId);
    if ($existing !== null) {
        p2a06_delete_prices($prices, $websiteId, (int)$existing->getId(), $currency);
        $existing->delete();
    }

    $offer = $offers->create($websiteId, [
        Offer::schema_fields_PRODUCT_ID => $productId,
        Offer::schema_fields_GLOBAL_OFFER_UUID => $offerUuid,
    ]);
    $offerId = (int)$offer->getId();
    if ($offerId <= 0) {
        p2a06_fail('offer create failed');
    }
    $offers->publish($websiteId, $offerId, 0);

    // 匿名快照兼容路径：harness Offer（无 catalog Product/Offer 也可加购）。
    $fakeOfferUuid = 'e2e-p2a06-fake-' . bin2hex(random_bytes(6));
    CartHarnessCatalog::put($fakeOfferUuid, [
        'name' => 'E2E Fake Snapshot Compat',
        'sku' => 'E2E-FAKE-P2A06',
        'currency' => $currency,
        'unit_price_minor' => 123,
        'stock' => 99,
        'sellable' => true,
        'found' => true,
        'product_type' => 'simple',
    ]);

    $prices->writeExplicit($websiteId, 0, $offerId, $currency, P2A06_PARENT_MINOR);
    foreach (P2A06_OVERLAY_CURRENCIES as $overlayCurrency) {
        $prices->writeCleared($websiteId, P2A06_OVERLAY_STORE_ID, $offerId, $overlayCurrency);
    }

    // 真实 Offer 走目录快照 → 库存闸门也要有货（对齐 commerce-r43 fixture）。
    /** @var InventoryService $inventory */
    $inventory = $om->get(InventoryService::class);
    foreach ([0, $storeId] as $stockStoreId) {
        $stockKey = 'e2e-p2a06-stock-' . $offerId . '-' . $stockStoreId;
        $inventory->setOnHand($websiteId, $stockStoreId, $offerId, 50, $stockKey, hash('sha256', $stockKey));
    }

    try {
        $prices->assertSellable($websiteId, $storeId, $offerId, P2A06_OVERLAY_CURRENCIES[0]);
        p2a06_fail('expected assertSellable to throw after writeCleared');
    } catch (\Weline\Product\Service\CatalogConflictException $e) {
        if ($e->errorCode() !== 'price_cleared_at_scope') {
            p2a06_fail('unexpected error_code: ' . $e->errorCode());
        }
    }

    return [
        'ok' => true,
        'action' => 'prepare',
        'website_id' => $websiteId,
        'store_id' => $storeId,
        'currency' => $currency,
        'product_id' => $productId,
        'offer_id' => $offerId,
        'offer_uuid' => $offerUuid,
        'fake_offer_uuid' => $fakeOfferUuid,
        'provider_code' => 'product',
        'website_code' => 'default',
        'store_code' => 'default',
        'channel_code' => 'default',
        'store_mode' => ScopeIdentity::MODE_NORMAL,
        'parent_amount_minor' => P2A06_PARENT_MINOR,
        'name' => 'E2E P2A06 Price Cleared',
        'sku' => $sku,
        'price' => round(P2A06_PARENT_MINOR / 100, 2),
    ];
}

/**
 * @return array<string, mixed>
 */
function p2a06_restore(array $input): array
{
    $websiteId = (int)($input['website_id'] ?? 0);
    $storeId = (int)($input['store_id'] ?? 1);
    $offerId = (int)($input['offer_id'] ?? 0);
    $currency = strtoupper(trim((string)($input['currency'] ?? P2A06_CURRENCY))) ?: P2A06_CURRENCY;
    if ($offerId <= 0) {
        p2a06_fail('offer_id required for restore');
    }

    /** @var PriceRepository $prices */
    $prices = ObjectManager::getInstance()->get(PriceRepository::class);
    foreach (P2A06_OVERLAY_CURRENCIES as $overlayCurrency) {
        $prices->deleteOverlay($websiteId, P2A06_OVERLAY_STORE_ID, $offerId, $overlayCurrency);
    }
    $amount = $prices->assertSellable($websiteId, $storeId, $offerId, $currency);

    return [
        'ok' => true,
        'action' => 'restore',
        'website_id' => $websiteId,
        'store_id' => $storeId,
        'offer_id' => $offerId,
        'currency' => $currency,
        'amount_minor' => $amount,
    ];
}

/**
 * @return array<string, mixed>
 */
function p2a06_clear_store(array $input): array
{
    $websiteId = (int)($input['website_id'] ?? 0);
    $storeId = (int)($input['store_id'] ?? 1);
    $offerId = (int)($input['offer_id'] ?? 0);
    $currency = strtoupper(trim((string)($input['currency'] ?? P2A06_CURRENCY))) ?: P2A06_CURRENCY;
    if ($offerId <= 0) {
        p2a06_fail('offer_id required for clear_store');
    }

    /** @var PriceRepository $prices */
    $prices = ObjectManager::getInstance()->get(PriceRepository::class);
    foreach (P2A06_OVERLAY_CURRENCIES as $overlayCurrency) {
        $prices->writeCleared($websiteId, P2A06_OVERLAY_STORE_ID, $offerId, $overlayCurrency);
    }

    try {
        $prices->assertSellable($websiteId, $storeId, $offerId, P2A06_OVERLAY_CURRENCIES[0]);
        p2a06_fail('expected assertSellable to throw after clear_store');
    } catch (\Weline\Product\Service\CatalogConflictException $e) {
        if ($e->errorCode() !== 'price_cleared_at_scope') {
            p2a06_fail('unexpected error_code: ' . $e->errorCode());
        }
    }

    return [
        'ok' => true,
        'action' => 'clear_store',
        'website_id' => $websiteId,
        'store_id' => $storeId,
        'offer_id' => $offerId,
        'currency' => $currency,
    ];
}

/**
 * @return array<string, mixed>
 */
function p2a06_cleanup(array $input): array
{
    $websiteId = (int)($input['website_id'] ?? 0);
    $offerId = (int)($input['offer_id'] ?? 0);
    $productId = (int)($input['product_id'] ?? 0);
    $currency = strtoupper(trim((string)($input['currency'] ?? P2A06_CURRENCY))) ?: P2A06_CURRENCY;

    /** @var PriceRepository $prices */
    $prices = ObjectManager::getInstance()->get(PriceRepository::class);

    if ($offerId > 0) {
        p2a06_delete_prices($prices, $websiteId, $offerId, $currency);
        $offer = ObjectManager::create(Offer::class, [], false)
            ->forWebsite($websiteId)
            ->load($offerId);
        if ($offer instanceof Offer && (int)$offer->getId() === $offerId) {
            $offer->delete();
        }
    } elseif ($productId > 0) {
        $existing = p2a06_find_offer_by_product($websiteId, $productId);
        if ($existing !== null) {
            $oid = (int)$existing->getId();
            p2a06_delete_prices($prices, $websiteId, $oid, $currency);
            $existing->delete();
            $offerId = $oid;
        }
    }

    if ($productId > 0) {
        try {
            $product = ObjectManager::create(Product::class, [], false)
                ->forWebsite($websiteId)
                ->load($productId);
            if ($product instanceof Product && (int)$product->getId() === $productId) {
                $product->delete();
            }
        } catch (Throwable) {
            // best-effort
        }
    }

    // best-effort: remove orphan smoke rows for known leftover offer ids
    foreach ([900001] as $orphanOfferId) {
        p2a06_delete_prices($prices, 0, $orphanOfferId, $currency);
    }

    return [
        'ok' => true,
        'action' => 'cleanup',
        'website_id' => $websiteId,
        'offer_id' => $offerId,
        'product_id' => $productId,
    ];
}

$input = p2a06_read_input();
$action = strtolower(trim((string)($input['action'] ?? 'prepare')));

try {
    $result = match ($action) {
        'prepare' => p2a06_prepare($input),
        'restore' => p2a06_restore($input),
        'clear_store' => p2a06_clear_store($input),
        'cleanup' => p2a06_cleanup($input),
        default => ['ok' => false, 'error' => 'unknown action: ' . $action],
    };
    p2a06_output($result);
} catch (Throwable $e) {
    p2a06_fail($e->getMessage());
}
