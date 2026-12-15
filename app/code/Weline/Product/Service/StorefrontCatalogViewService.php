<?php

declare(strict_types=1);

namespace Weline\Product\Service;

use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Context;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Product\Api\Data\StorefrontOfferPriceView;
use Weline\Product\Api\Data\StorefrontPriceAdjustment;
use Weline\Product\Api\Data\StorefrontPriceContext;
use Weline\Product\Api\StorefrontOfferPriceAssemblerInterface;
use Weline\Product\Extends\Module\Weline_Cart\CartItemSnapshotProvider\ProductCatalogCartItemSnapshotResolver;
use Weline\Product\Model\Shard\AttributeValue;
use Weline\Product\Model\Shard\Media;
use Weline\Product\Model\Shard\Offer;
use Weline\Product\Model\Shard\Product;
use Weline\Product\Model\Shard\ProductSupplier;
use Weline\Product\Model\Shard\Supplier;
use Weline\Product\Repository\AttributeValueRepository;
use Weline\Product\Repository\MediaRepository;
use Weline\Product\Repository\OfferRepository;
use Weline\Product\Repository\ProductRepository;
use Weline\Product\Repository\ProductSupplierRepository;
use Weline\Product\Repository\SupplierRepository;
use Weline\Websites\Data\WebsiteData;

/**
 * Read projection for the first-party storefront catalog.
 *
 * It deliberately delegates price, overlay and sellability resolution to the
 * same durable Product provider used by Cart, so the card and add-to-cart
 * command cannot disagree about the selected Offer.
 */
final class StorefrontCatalogViewService
{
    private const CACHE_POOL = 'product';
    private const MAX_CATALOG_PRODUCTS = 2000;
    /** Warmup + homepage shelves share one HotCache summary window; callers slice. */
    public const CANONICAL_SUMMARY_LIMIT = 48;
    /** Same-request largest summary bag so smaller limit callers slice instead of re-cold-building. */
    private const REQUEST_ATTRIBUTE_ROWS_PREFIX = 'product.catalog.attribute_rows.request';

    private ?StorefrontOfferPriceAssemblerInterface $priceAssembler = null;
    private bool $priceAssemblerResolved = false;

    public static function cachePool(): string
    {
        return self::CACHE_POOL;
    }

    public function __construct(
        private readonly ProductRepository $products,
        private readonly OfferRepository $offers,
        private readonly ProductCatalogCartItemSnapshotResolver $snapshots,
        private readonly AttributeValueRepository $attributeValues,
        private readonly MediaRepository $media,
        private readonly StorefrontProductDetailProjector $detailProjector,
        private readonly StorefrontScopeHotCache $hotCache,
        private readonly StorefrontCatalogCacheCoordinator $catalogCache,
        private readonly ProductSupplierRepository $productSuppliers,
        private readonly SupplierRepository $suppliers,
        private readonly StorefrontProductMediaUrlResolver $mediaUrls,
        private readonly ProductShardProvisioner $provisioner,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function publishedOffers(int $limit = 1000, bool $includeListingDetails = true): array
    {
        return $this->publishedOffersForProductIds([], $limit, $includeListingDetails);
    }

    /**
     * Whole-listing facts for price/attribute filters, sorting and counts.
     * Media is filled only after pagination; complete card APIs keep their contract.
     *
     * @return list<array<string, mixed>>
     */
    public function publishedListingCandidates(int $limit = 1000, bool $includeListingDetails = false): array
    {
        $limit = max(1, min(self::MAX_CATALOG_PRODUCTS, $limit));
        // Bound SQL cold path: never listAll() the whole website catalog into memory.
        $rows = $this->applyPostCacheOfferFilters(
            $this->rememberPublishedOffers($includeListingDetails, false, $limit),
        );

        return array_slice($rows, 0, $limit);
    }

    /**
     * Add only the current page's card images, preserving its order and price facts.
     *
     * @param list<array<string, mixed>> $offers
     * @return list<array<string, mixed>>
     */
    public function hydrateListingMedia(array $offers): array
    {
        $productIds = array_values(array_unique(array_filter(array_map(
            static fn(array $offer): int => (int)($offer['product_id'] ?? 0),
            $offers,
        ), static fn(int $id): bool => $id > 0)));
        if ($productIds === []) {
            return $offers;
        }

        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $locale = trim((string)RequestContext::getWelineUserLang());

        // 同一页里列表卡片、推荐位、货架会拿同一批 product_id 反复来水合媒体
        // （画像里 listing_media 一次页面 4 次调用 / 24ms）。同请求同入参复用上次结果。
        $requestMemoKey = '';
        try {
            $requestMemoKey = 'product.catalog.listing_media.' . \sha1((string)\json_encode([
                $websiteId,
                $scope->canonicalKey(),
                $locale,
                $productIds,
            ]));
            $memo = RequestContext::get($requestMemoKey);
            if (\is_array($memo)) {
                return $memo;
            }
        } catch (\Throwable) {
            $requestMemoKey = '';
        }

        // 同一页里列表网格、推荐位、货架、best-sellers 会拿**不同**的 id 集合反复来要图片；
        // 之前每次按「整集合」缓存键各建一次（画像里 snapshot.media_url 6 次 / 194ms）。
        // 这里维护「本请求已解析过的 product_id → 图片」增量表，只解析缺的部分。
        $imageMapKey = 'product.catalog.image_by_id.' . \sha1($websiteId . '|' . $scope->canonicalKey());
        $imageMap = [];
        try {
            $cachedMap = RequestContext::get($imageMapKey);
            $imageMap = \is_array($cachedMap) ? $cachedMap : [];
        } catch (\Throwable) {
            $imageMapKey = '';
        }
        $missingIds = \array_values(\array_filter(
            $productIds,
            static fn(int $id): bool => !\array_key_exists($id, $imageMap)
        ));

        if ($missingIds !== []) {
            $logicalKey = $this->catalogCache->catalogTargetedOffersLogicalKey($websiteId, $missingIds, false)
                . '.media.v1';
            $resolved = TraceGate::measurePhase(
                'product.catalog.listing_media',
                fn(): array => $this->hotCache->rememberPolicy(
                    StorefrontCatalogCacheCoordinator::catalogTargetedOffersPolicy(),
                    $logicalKey,
                    fn(): array => $this->snapshots->resolveCatalogImages($missingIds, $scope),
                ),
                ['products' => count($missingIds)],
            );
            foreach ($missingIds as $id) {
                $imageMap[$id] = (string)($resolved[$id] ?? '');
            }
            if ($imageMapKey !== '') {
                try {
                    RequestContext::set($imageMapKey, $imageMap);
                } catch (\Throwable) {
                    // 记忆失败退化为重复解析，不影响正确性。
                }
            }
        }

        foreach ($offers as &$offer) {
            $image = (string)($imageMap[(int)($offer['product_id'] ?? 0)] ?? '');
            $offer['image'] = $image;
            $offer['images'] = $image !== '' ? [$image] : [];
        }
        unset($offer);

        // 关键：必须走批量版本。resolveListingOffer() 内部对「单个 offer」做一次
        // primeReferenceCache → resolveReferences 批处理（DB/资源索引），逐条调用等于
        // 每张卡发一次批量解析请求（全冷页实测 snapshot.media_url 6 次 / 194ms）。
        // resolveListingOffers() 会先按整页引用集合 prime 一次，再逐条映射。
        $offers = $this->mediaUrls->resolveListingOffers($offers, $scope, $locale);

        if ($requestMemoKey !== '') {
            try {
                RequestContext::set($requestMemoKey, $offers);
            } catch (\Throwable) {
                // 记忆失败退化为重复水合，不影响正确性。
            }
        }

        return $offers;
    }

    /**
     * Page-only card presentation after filter/paginate: real listing media +
     * storefront display names (same summary source as SSR cards).
     *
     * Soft facet-listing bags keep identity codes and empty images for the full
     * catalog; only the current page (~page_size) is upgraded here so QueryBin
     * never media-hydrates hundreds of rows.
     *
     * @param list<array<string, mixed>> $offers
     * @return list<array<string, mixed>>
     */
    public function hydrateListingCardPresentation(array $offers): array
    {
        if ($offers === []) {
            return $offers;
        }

        $offers = $this->hydrateListingMedia($offers);

        $productIds = array_values(array_unique(array_filter(array_map(
            static fn(array $offer): int => (int)($offer['product_id'] ?? 0),
            $offers,
        ), static fn(int $id): bool => $id > 0)));
        if ($productIds === []) {
            return $offers;
        }

        $summaries = TraceGate::measurePhase(
            'product.catalog.listing_card_names',
            fn(): array => $this->publishedOffersForProductIds(
                $productIds,
                max(count($productIds), 1),
                false,
            ),
            ['products' => count($productIds)],
        );
        $byProductId = [];
        foreach ($summaries as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int)($row['product_id'] ?? 0);
            if ($productId > 0) {
                $byProductId[$productId] = $row;
            }
        }

        foreach ($offers as &$offer) {
            $productId = (int)($offer['product_id'] ?? 0);
            $summary = $byProductId[$productId] ?? null;
            if (!is_array($summary)) {
                continue;
            }
            $name = trim((string)($summary['name'] ?? ''));
            if ($name !== '') {
                $offer['name'] = $name;
            }
            // Belt-and-suspenders: summary media when listing_media left empty.
            $image = trim((string)($offer['image'] ?? ''));
            if ($image === '') {
                $image = trim((string)($summary['image'] ?? ''));
                if ($image !== '') {
                    $offer['image'] = $image;
                    $offer['images'] = [$image];
                }
            }
            $slug = trim((string)($summary['slug'] ?? ''));
            if ($slug !== '' && trim((string)($offer['slug'] ?? '')) === '') {
                $offer['slug'] = $slug;
            }
            $url = trim((string)($summary['url'] ?? ''));
            if ($url !== '' && trim((string)($offer['url'] ?? '')) === '') {
                $offer['url'] = $url;
            }
        }
        unset($offer);

        return $offers;
    }

    /**
     * Return a bounded channel/locale summary projection for card surfaces.
     *
     * Read candidates in bounded SQL pages and continue past unavailable rows
     * until the requested result is filled; callers filtering the complete catalog should use
     * publishedOffers(), which owns the full listing projection cache.
     *
     * @return list<array<string, mixed>>
     */
    public function publishedOfferSummaries(int $limit = 48): array
    {
        $limit = max(1, min(self::MAX_CATALOG_PRODUCTS, $limit));
        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        // Build/store the shared canonical window (48) for common shelf sizes so
        // warmup summaries(48) and homepage summaries(24|32) hit the same HotCache key.
        $buildLimit = $limit <= self::CANONICAL_SUMMARY_LIMIT
            ? self::CANONICAL_SUMMARY_LIMIT
            : $limit;
        $logicalKey = $this->catalogCache->catalogSummaryOffersLogicalKey($websiteId, $buildLimit);

        /** @var list<array<string, mixed>> $rows */
        $rows = TraceGate::measurePhase(
            'product.catalog.resolve_summary',
            fn(): array => $this->hotCache->rememberPolicy(
                StorefrontCatalogCacheCoordinator::catalogSummaryOffersPolicy(),
                $logicalKey,
                fn(): array => TraceGate::measurePhase(
                    'product.catalog.build_summary',
                    fn(): array => $this->buildPublishedOfferSummariesFromSkeleton(
                        $websiteId,
                        $scope,
                        $buildLimit,
                    ),
                    ['website_id' => $websiteId, 'limit' => $buildLimit],
                ),
            ),
            ['website_id' => $websiteId, 'limit' => $buildLimit],
        );

        return $this->materializeCampaignUrls(array_slice(
            $this->applyPostCacheOfferFilters($rows),
            0,
            $limit,
        ));
    }

    /**
     * Channel summary: website skeleton → website×lang surface (names/media) → request currency price.
     * Same-lang cross-currency chaos HITs the lang surface and only reprices.
     *
     * @return list<array<string, mixed>>
     */
    private function buildPublishedOfferSummariesFromSkeleton(
        int $websiteId,
        ScopeIdentity $scope,
        int $buildLimit,
    ): array {
        $lang = trim((string)RequestContext::getWelineUserLang());
        $langKey = StorefrontCatalogCacheCoordinator::catalogSummaryLangSurfaceLogicalKey(
            $websiteId,
            $lang,
            $buildLimit,
        );
        // Lang surface is the FX-free canonical layer: minors resolve in the website
        // BASE currency so a single lang bag can reprice into every display currency.
        $baseCurrency = $this->storefrontBaseCurrencyCode();
        /** @var list<array<string, mixed>> $surface */
        $surface = $this->hotCache->rememberPolicy(
            StorefrontCatalogCacheCoordinator::catalogSummaryLangSurfacePolicy(),
            $langKey,
            fn(): array => TraceGate::measurePhase(
                'product.catalog.build_summary_lang_surface',
                function () use ($websiteId, $scope, $buildLimit, $baseCurrency): array {
                    $prepared = $this->rememberSummarySkeletonOffers($websiteId, $buildLimit);
                    if ($prepared === []) {
                        return [];
                    }
                    $productIds = [];
                    foreach ($prepared as $offer) {
                        $productId = (int)($offer[Offer::schema_fields_PRODUCT_ID] ?? 0);
                        if ($productId > 0) {
                            $productIds[$productId] = true;
                        }
                    }

                    $prevCurrency = trim((string)RequestContext::getWelineUserCurrency());
                    try {
                        if ($baseCurrency !== '') {
                            RequestContext::setWelineUserCurrency($baseCurrency);
                        }

                        return $this->buildPublishedOffers(
                            $websiteId,
                            $scope,
                            array_keys($productIds),
                            true,
                            false,
                            $buildLimit,
                            $prepared,
                            true,
                            false,
                        );
                    } finally {
                        RequestContext::setWelineUserCurrency($prevCurrency);
                    }
                },
                ['website_id' => $websiteId, 'limit' => $buildLimit, 'lang' => $lang],
            ),
        );
        if (!is_array($surface) || $surface === []) {
            return [];
        }

        $displayCurrency = \strtoupper(\trim((string)RequestContext::getWelineUserCurrency())) ?: 'CNY';
        $surface = $this->repriceSurfaceRowsToDisplayCurrency($websiteId, $surface, $displayCurrency);

        $priced = [];
        foreach ($surface as $row) {
            if (!is_array($row)) {
                continue;
            }
            $priced[] = $this->toCardSurfaceRow($this->applyUnifiedStorefrontPricing($row));
        }

        return $priced;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rememberSummarySkeletonOffers(int $websiteId, int $buildLimit): array
    {
        $logicalKey = StorefrontCatalogCacheCoordinator::catalogSummarySkeletonLogicalKey(
            $websiteId,
            $buildLimit,
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->hotCache->rememberPolicy(
            StorefrontCatalogCacheCoordinator::catalogSummarySkeletonPolicy(),
            $logicalKey,
            fn(): array => TraceGate::measurePhase(
                'product.catalog.build_summary_skeleton',
                fn(): array => $this->pagePublishedRepresentativeOffers($websiteId, $buildLimit),
                ['website_id' => $websiteId, 'limit' => $buildLimit],
            ),
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Website base currency for the FX-free lang surface. Mirrors the snapshot
     * resolver's CurrencyRateService lookup (soft cross-module dep).
     */
    private function storefrontBaseCurrencyCode(): string
    {
        try {
            if (!class_exists(\Weline\Currency\Service\CurrencyRateService::class)) {
                return 'CNY';
            }
            /** @var \Weline\Currency\Service\CurrencyRateService $rates */
            $rates = ObjectManager::getInstance(\Weline\Currency\Service\CurrencyRateService::class);
            $base = \strtoupper(\trim((string)$rates->getBaseCurrency()));

            return $base !== '' ? $base : 'CNY';
        } catch (\Throwable) {
            return 'CNY';
        }
    }

    /**
     * Reprice lang-surface rows (base-currency catalog minors) into the request
     * display currency. Mirrors the snapshot resolver contract: explicit
     * display-currency row wins; otherwise convert base→display via
     * CurrencyRateService; no rate → currency_unavailable (never a silent
     * symbol-stamp on a foreign minor).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function repriceSurfaceRowsToDisplayCurrency(
        int $websiteId,
        array $rows,
        string $displayCurrency,
    ): array {
        $displayCurrency = \strtoupper(\trim($displayCurrency)) ?: 'CNY';
        $offerIds = [];
        $baseCurrency = '';
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $offerId = (int)($row['offer_id'] ?? 0);
            if ($offerId > 0) {
                $offerIds[$offerId] = $offerId;
            }
            if ($baseCurrency === '') {
                $baseCurrency = \strtoupper(\trim((string)($row['currency'] ?? '')));
            }
        }
        if ($offerIds === []) {
            return $rows;
        }
        if ($baseCurrency === '') {
            $baseCurrency = $this->storefrontBaseCurrencyCode();
        }
        if ($displayCurrency === $baseCurrency) {
            return $rows;
        }

        $storeId = \max(0, (int)RequestContext::getWelineStoreId());
        $storeIds = \array_values(\array_unique([0, $storeId]));
        try {
            /** @var \Weline\Product\Repository\PriceRepository $prices */
            $prices = ObjectManager::getInstance(\Weline\Product\Repository\PriceRepository::class);
            /** @var list<array<string, mixed>> $priceRows */
            $priceRows = $prices->listExplicitRows($websiteId, \array_values($offerIds), $storeIds);
        } catch (\Throwable) {
            return $rows;
        }

        $displayRowsByOffer = [];
        $baseRowsByOffer = [];
        foreach ($priceRows as $priceRow) {
            if (!\is_array($priceRow)) {
                continue;
            }
            $rowCurrency = \strtoupper(\trim((string)($priceRow['currency'] ?? '')));
            $offerId = (int)($priceRow['offer_id'] ?? 0);
            if ($offerId <= 0) {
                continue;
            }
            $normalized = [
                'store_id' => (int)($priceRow['store_id'] ?? 0),
                'cleared' => !empty($priceRow['cleared']),
                'value' => $priceRow['amount_minor'] ?? null,
            ];
            if ($rowCurrency === $displayCurrency) {
                $displayRowsByOffer[$offerId][] = $normalized;
            }
            if ($rowCurrency === $baseCurrency) {
                $baseRowsByOffer[$offerId][] = $normalized;
            }
        }

        $overlay = new CatalogOverlayResolver();
        foreach ($rows as $index => $row) {
            if (!\is_array($row)) {
                continue;
            }
            $offerId = (int)($row['offer_id'] ?? 0);
            if ($offerId <= 0) {
                continue;
            }
            $displayPrice = $overlay->resolvePrice($displayRowsByOffer[$offerId] ?? [], $storeId);
            if ($displayPrice->isCleared()) {
                $rows[$index]['currency'] = $displayCurrency;
                $rows[$index]['unit_price_minor'] = 0;
                $rows[$index]['catalog_price_minor'] = 0;
                $rows[$index]['currency_unavailable'] = true;
                $rows[$index]['sellable'] = false;
                continue;
            }
            if (!$displayPrice->isUnresolved()) {
                $minor = \max(0, (int)$displayPrice->value);
            } else {
                $basePrice = $overlay->resolvePrice($baseRowsByOffer[$offerId] ?? [], $storeId);
                if ($basePrice->isCleared() || $basePrice->isUnresolved()) {
                    $rows[$index]['currency'] = $displayCurrency;
                    $rows[$index]['unit_price_minor'] = 0;
                    $rows[$index]['catalog_price_minor'] = 0;
                    $rows[$index]['currency_unavailable'] = true;
                    $rows[$index]['sellable'] = false;
                    continue;
                }
                $convertedMajor = null;
                try {
                    if (\class_exists(\Weline\Currency\Service\CurrencyRateService::class)) {
                        /** @var \Weline\Currency\Service\CurrencyRateService $rates */
                        $rates = ObjectManager::getInstance(\Weline\Currency\Service\CurrencyRateService::class);
                        $convertedMajor = $rates->tryConvert(
                            \max(0, (int)$basePrice->value) / 100,
                            $baseCurrency,
                            $displayCurrency,
                        );
                    }
                } catch (\Throwable) {
                    $convertedMajor = null;
                }
                if ($convertedMajor === null) {
                    $rows[$index]['currency'] = $displayCurrency;
                    $rows[$index]['unit_price_minor'] = 0;
                    $rows[$index]['catalog_price_minor'] = 0;
                    $rows[$index]['currency_unavailable'] = true;
                    $rows[$index]['sellable'] = false;
                    continue;
                }
                $minor = \max(0, (int)\round($convertedMajor * 100));
            }
            $rows[$index]['currency'] = $displayCurrency;
            $rows[$index]['unit_price_minor'] = $minor;
            $rows[$index]['catalog_price_minor'] = $minor;
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pagePublishedRepresentativeOffers(int $websiteId, int $maxRows): array
    {
        // Storefront read tolerance: an unprovisioned / empty product shard must
        // render a summary skeleton of [], never a 500 (same tolerance as
        // buildPublishedOffers). assertReady still guards admin/ops paths.
        // isset() keeps reflection-built test doubles (no provisioner injected)
        // on the previous behaviour instead of touching an uninitialized property.
        if (isset($this->provisioner) && !$this->provisioner->isReady($websiteId)) {
            return [];
        }

        $maxRows = max(1, min(self::MAX_CATALOG_PRODUCTS, $maxRows));
        $rows = [];
        $afterOfferId = 0;
        do {
            $pageSize = max(1, min(128, $maxRows - count($rows)));
            $page = $this->offers->listPublishedRepresentativePage($websiteId, $pageSize, $afterOfferId);
            if ($page === []) {
                break;
            }
            $afterOfferId = (int)$page[array_key_last($page)][Offer::schema_fields_ID];
            foreach ($page as $offer) {
                if (!is_array($offer)) {
                    continue;
                }
                $rows[] = $offer;
                if (count($rows) >= $maxRows) {
                    break 2;
                }
            }
        } while (count($page) === $pageSize);

        return $rows;
    }

    /**
     * Soft PLP / QueryBin category bag: shopper-facet EAV + prices, no card media.
     *
     * Must not reuse the shared `full` catalog projection (media + fat attrs) —
     * that path pins worker RSS near the 1GB QueryBin ceiling and turns filter
     * clicks into OverflowException / worker_timeout with a stuck「加载中…」.
     * Page rows are upgraded later via {@see hydrateListingCardPresentation()}.
     *
     * @param list<int> $productIds
     * @return list<array<string, mixed>>
     */
    public function publishedFacetListingForProductIds(array $productIds, int $limit = 120): array
    {
        $limit = max(1, min(self::MAX_CATALOG_PRODUCTS, $limit));
        $filterIds = \array_values(\array_unique(\array_filter(
            \array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0,
        )));
        if ($filterIds === []) {
            return [];
        }

        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $requestIds = $filterIds;
        sort($requestIds);
        $requestKey = serialize([
            $websiteId,
            $scope->canonicalKey(),
            max(0, RequestContext::getWelineStoreId()),
            strtoupper(trim(RequestContext::getWelineUserCurrency())),
            trim((string)RequestContext::getWelineUserLang()),
            $requestIds,
            'facet-listing-v5',
            $this->locationSellDestinationCacheSegment(),
        ]);
        $logicalKey = $this->catalogCache->catalogTargetedOffersLogicalKey(
            $websiteId,
            $requestIds,
            true,
        ) . '.facet-listing-v5';

        /** @var list<array<string, mixed>> $rows */
        $rows = TraceGate::measurePhase(
                'product.catalog.resolve_facet_listing',
                fn(): array => $this->hotCache->rememberPolicy(
                    StorefrontCatalogCacheCoordinator::catalogTargetedOffersPolicy(),
                    $logicalKey,
                    fn(): array => TraceGate::measurePhase(
                        'product.catalog.build_facet_listing',
                        fn(): array => $this->buildPublishedOffers(
                            $websiteId,
                            $scope,
                            $filterIds,
                            true,
                            true,
                            null,
                            null,
                            false,
                        ),
                        ['website_id' => $websiteId, 'product_ids' => count($filterIds)],
                    ),
                ),
                ['website_id' => $websiteId, 'product_ids' => count($filterIds)],
            );

        $rows = $this->applyPostCacheOfferFilters($rows);

        return $this->materializeCampaignUrls(\array_slice($rows, 0, $limit));
    }

    /**
     * @param list<int> $productIds Empty list returns all published offers.
     * @return list<array<string, mixed>>
     */
    public function publishedOffersForProductIds(
        array $productIds,
        int $limit = 100,
        bool $includeListingDetails = true,
    ): array
    {
        $limit = max(1, min(self::MAX_CATALOG_PRODUCTS, $limit));
        $filterIds = \array_values(\array_unique(\array_filter(
            \array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0,
        )));
        // Category PLPs may resolve full subtree link sets (10k+). This path only
        // returns up to $limit cards — hydrate that window only (bounded Repository
        // reads + avoid Unbounded SELECT / huge cache keys). Full link sets stay on
        // StorefrontCategoryViewService::collectCategoryProductIds for Filters.
        if (\count($filterIds) > $limit) {
            $filterIds = \array_slice($filterIds, 0, $limit);
        }

        // Targeted hydration must not rebuild the full catalog projection.
        // Search hit cards and related-product widgets pass explicit IDs.
        if ($filterIds !== []) {
            $scope = $this->currentScope();
            $websiteId = max(0, (int)$scope->websiteId);
            $requestIds = $filterIds;
            sort($requestIds);
            $requestKey = serialize([
                $websiteId,
                $scope->canonicalKey(),
                max(0, RequestContext::getWelineStoreId()),
                strtoupper(trim(RequestContext::getWelineUserCurrency())),
                trim((string)RequestContext::getWelineUserLang()),
                $requestIds,
                $includeListingDetails,
                $this->locationSellDestinationCacheSegment(),
            ]);
            $logicalKey = $this->catalogCache->catalogTargetedOffersLogicalKey(
                $websiteId,
                $requestIds,
                $includeListingDetails,
            );
            $rows = TraceGate::measurePhase(
                    'product.catalog.resolve_filtered',
                    fn(): array => $this->hotCache->rememberPolicy(
                        StorefrontCatalogCacheCoordinator::catalogTargetedOffersPolicy(),
                        $logicalKey,
                        fn(): array => TraceGate::measurePhase(
                            'product.catalog.build_filtered',
                            fn(): array => $this->buildTargetedPublishedOffers(
                                $websiteId,
                                $scope,
                                $filterIds,
                                $includeListingDetails,
                            ),
                            ['website_id' => $websiteId, 'product_ids' => count($filterIds)],
                        ),
                    ),
                    ['website_id' => $websiteId, 'product_ids' => count($filterIds)],
                );

            $rows = $this->applyPostCacheOfferFilters($rows);

            return $this->materializeCampaignUrls(\array_slice($rows, 0, $limit));
        }

        $rows = $this->applyPostCacheOfferFilters($this->rememberPublishedOffers($includeListingDetails));

        return \array_slice($rows, 0, $limit);
    }

    /**
     * Resolve customer-facing attribute facet counts from the Product shard.
     *
     * Product catalog attributes are stored on the Website shard, while the
     * legacy EAV filter service reads the global EAV value tables. Keeping this
     * read model beside the catalog projection avoids a second full listing
     * projection just to render the filter rail and preserves Store → Website
     * and locale fallback semantics.
     *
     * @param list<int> $productIds
     * @param array<string, string> $codeNames
     * @param list<array<string, mixed>> $offers Representative offer rows may
     * provide combination values for variant axes.
     * @return array<string, array<string, int>>
     */
    public function facetCountsForProductIds(
        array $productIds,
        array $codeNames,
        array $offers = [],
    ): array {
        $productIds = array_values(array_unique(array_filter(
            array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0,
        )));
        if ($productIds === [] || $codeNames === []) {
            return [];
        }

        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $storeId = max(0, RequestContext::getWelineStoreId());
        $codes = [];
        foreach (array_keys($codeNames) as $code) {
            $code = strtolower(trim((string)$code));
            if ($code !== '' && !str_starts_with($code, 'source_')) {
                $codes[$code] = true;
            }
        }
        if ($codes === []) {
            return [];
        }
        $productIdsKey = $productIds;
        sort($productIdsKey);
        $combinationKey = [];
        foreach ($offers as $offer) {
            if (!is_array($offer)) {
                continue;
            }
            $productId = (int)($offer['product_id'] ?? 0);
            if ($productId <= 0 || isset($combinationKey[$productId])) {
                continue;
            }
            $combination = is_array($offer['combination'] ?? null) ? $offer['combination'] : [];
            $normalizedCombination = [];
            foreach ($combination as $code => $value) {
                $code = strtolower(trim((string)$code));
                if ($code === '' || !isset($codes[$code])) {
                    continue;
                }
                $tokens = $this->facetValueTokens($value);
                if ($tokens !== []) {
                    $normalizedCombination[$code] = $tokens;
                }
            }
            if ($normalizedCombination !== []) {
                ksort($normalizedCombination);
                $combinationKey[$productId] = $normalizedCombination;
            }
        }
        ksort($combinationKey);
        $logicalKey = 'product.catalog_facet_counts.v1.' . hash('sha256', serialize([
            $websiteId,
            $scope->canonicalKey(),
            $storeId,
            trim((string)RequestContext::getWelineUserLang()),
            $productIdsKey,
            array_keys($codes),
            $combinationKey,
        ]));

        $build = function () use ($websiteId, $storeId, $productIds, $codes, $combinationKey): array {
            $storeIds = array_values(array_unique([0, $storeId]));
            $rows = $this->requestAttributeRows($websiteId, $productIds, $storeIds, array_keys($codes));
            $rowsByProductCode = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $productId = (int)($row['entity_id'] ?? 0);
                $code = strtolower(trim((string)($row['attribute_code'] ?? '')));
                if ($productId <= 0 || $code === '' || !isset($codes[$code])) {
                    continue;
                }
                $rowsByProductCode[$productId][$code][] = $row;
            }

            $locale = trim((string)RequestContext::getWelineUserLang());
            $localeFallbacks = $this->localeFallbacks($locale);
            $overlay = new CatalogOverlayResolver();
            $counts = [];
            foreach ($productIds as $productId) {
                foreach (array_keys($codes) as $code) {
                    $tokens = $combinationKey[$productId][$code] ?? null;
                    if (!is_array($tokens) || $tokens === []) {
                        $resolved = $overlay->resolveAttribute(
                            $rowsByProductCode[$productId][$code] ?? [],
                            $storeId,
                            $locale,
                            $localeFallbacks,
                        );
                        if (!$resolved->isExplicit()) {
                            continue;
                        }
                        $tokens = $this->facetValueTokens($resolved->value);
                    }
                    foreach ($tokens as $value) {
                        $counts[$code][$value] = ($counts[$code][$value] ?? 0) + 1;
                    }
                }
            }

            return $counts;
        };

        $result = $this->hotCache->rememberPolicy(
            StorefrontCatalogCacheCoordinator::catalogFacetCountsPolicy(),
            $logicalKey,
            fn(): array => TraceGate::measurePhase(
                    'product.catalog.facet_counts',
                    $build,
                    ['website_id' => $websiteId, 'products' => count($productIds), 'codes' => count($codes)],
                ),
        );

        return is_array($result) ? $result : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rememberPublishedOffers(
        bool $includeListingDetails = true,
        bool $includeMedia = true,
        ?int $maxRows = null,
    ): array {

        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $boundMax = $maxRows === null
            ? null
            : max(1, min(self::MAX_CATALOG_PRODUCTS, $maxRows));
        // summary-card3: slug-from-SKU fallback + card-only payload (no description/meta/EAV facet fat).
        // candidates-facet-listing-v5: typed EAV value + shared option-label resolve
        // (skip per-SKU projectListing label graphs that pin worker RSS near 1GB).
        $logicalKey = $this->catalogCache->catalogOffersLogicalKey(
            $websiteId,
            ($includeMedia ? '' : 'candidates-')
                . ($includeListingDetails
                    ? ($includeMedia ? 'full' : 'facet-listing-v5')
                    : 'summary-card3')
                . ($boundMax === null ? '' : '-max' . $boundMax),
        );
        $requestKey = serialize([
            $websiteId,
            $scope->canonicalKey(),
            max(0, RequestContext::getWelineStoreId()),
            strtoupper(trim(RequestContext::getWelineUserCurrency())),
            trim((string)RequestContext::getWelineUserLang()),
            $includeListingDetails,
            $includeMedia,
            $boundMax,
            'offers-v3-product-uuid',
        ]);

        /** @var list<array<string, mixed>> $rows */
        $rows = TraceGate::measurePhase(
                $includeMedia ? 'product.catalog.resolve' : 'product.catalog.resolve_candidates',
                fn(): array => $this->hotCache->rememberPolicy(
                    StorefrontCatalogCacheCoordinator::catalogOffersPolicy(),
                    $logicalKey,
                    fn(): array => TraceGate::measurePhase(
                        $includeMedia ? 'product.catalog.build' : 'product.catalog.build_candidates',
                        fn(): array => $this->buildPublishedOffers(
                            $websiteId,
                            $scope,
                            [],
                            true,
                            $includeListingDetails,
                            $boundMax,
                            includeMedia: $includeMedia,
                        ),
                        ['website_id' => $websiteId, 'max_rows' => $boundMax],
                    ),
                ),
                ['website_id' => $websiteId, 'max_rows' => $boundMax],
            );

        return $this->materializeCampaignUrls($rows);
    }

    /**
     * Targeted MISS builder: prefer warm catalog Policy / request rows, else project IDs.
     *
     * @param list<int> $filterIds
     * @return list<array<string, mixed>>
     */
    private function buildTargetedPublishedOffers(
        int $websiteId,
        ScopeIdentity $scope,
        array $filterIds,
        bool $includeListingDetails,
    ): array {
        $reused = $this->sliceTargetedOffersFromWarmCatalog($websiteId, $filterIds, $includeListingDetails);
        if ($reused !== null) {
            TraceGate::recordPhase(
                'product.catalog.targeted_reuse',
                0.0,
                [
                    'website_id' => $websiteId,
                    'product_ids' => count($filterIds),
                    'rows' => count($reused),
                    'listing_details' => $includeListingDetails,
                ],
            );

            return $reused;
        }

        return $this->buildPublishedOffers(
            $websiteId,
            $scope,
            $filterIds,
            true,
            $includeListingDetails,
        );
    }

    /**
     * Slice a complete targeted set from warm shared/request catalog rows only.
     * Incomplete coverage returns null so the real builder still runs (no fake HIT).
     *
     * @param list<int> $filterIds
     * @return list<array<string, mixed>>|null
     */
    private function sliceTargetedOffersFromWarmCatalog(
        int $websiteId,
        array $filterIds,
        bool $includeListingDetails,
    ): ?array {
        if ($filterIds === []) {
            return null;
        }

        $peekKeys = [];
        if ($includeListingDetails) {
            $peekKeys[] = [
                StorefrontCatalogCacheCoordinator::catalogOffersPolicy(),
                $this->catalogCache->catalogOffersLogicalKey($websiteId, 'full'),
            ];
        } else {
            $peekKeys[] = [
                StorefrontCatalogCacheCoordinator::catalogSummaryOffersPolicy(),
                $this->catalogCache->catalogSummaryOffersLogicalKey($websiteId, 48),
            ];
            $peekKeys[] = [
                StorefrontCatalogCacheCoordinator::catalogOffersPolicy(),
                $this->catalogCache->catalogOffersLogicalKey($websiteId, 'summary-card3'),
            ];
            $peekKeys[] = [
                StorefrontCatalogCacheCoordinator::catalogOffersPolicy(),
                $this->catalogCache->catalogOffersLogicalKey($websiteId, 'summary-slug2'),
            ];
            $peekKeys[] = [
                StorefrontCatalogCacheCoordinator::catalogOffersPolicy(),
                $this->catalogCache->catalogOffersLogicalKey($websiteId, 'full'),
            ];
        }

        foreach ($peekKeys as [$policy, $logicalKey]) {
            $payload = $this->hotCache->peekPolicy($policy, $logicalKey);
            if (!is_array($payload)) {
                continue;
            }
            $sliced = $this->sliceOffersByProductIds($payload, $filterIds);
            if ($sliced !== null) {
                return $sliced;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<int> $filterIds
     * @return list<array<string, mixed>>|null
     */
    private function sliceOffersByProductIds(array $rows, array $filterIds): ?array
    {
        $byProductId = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int)($row['product_id'] ?? 0);
            if ($productId <= 0 || isset($byProductId[$productId])) {
                continue;
            }
            $byProductId[$productId] = $row;
        }

        $sliced = [];
        foreach ($filterIds as $productId) {
            if (!isset($byProductId[$productId])) {
                return null;
            }
            $sliced[] = $byProductId[$productId];
        }

        return $sliced;
    }

    /**
     * 批量读取实时商品数据；只在当前请求复用，不使用共享目录快照。
     * @param list<int> $productIds
     * @return list<array<string, mixed>>
     */
    public function livePublishedOffersForProductIds(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $requestKey = serialize([
            $ids, $scope->canonicalKey(), max(0, RequestContext::getWelineStoreId()),
            strtoupper(trim(RequestContext::getWelineUserCurrency())),
            trim((string)RequestContext::getWelineUserLang()),
        ]);
        $rows = $this->hotCache->rememberForRequest(
            'product.live_offers_batch', $requestKey,
            fn(): array => $this->buildPublishedOffers($websiteId, $scope, $ids),
        );
        return $this->materializeCampaignUrls($this->applyPostCacheOfferFilters($rows));
    }

    /**
     * Published offers with fresh stock/sellability from Cart snapshot resolver.
     *
     * Bypasses {@see rememberPublishedOffers()} hot cache so CDN-cached pages can
     * reconcile live availability without rebuilding the full catalog projection.
     *
     * @return list<array<string, mixed>>
     */
    public function livePublishedOffersForProduct(int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }


        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $locale = trim((string)RequestContext::getWelineUserLang());
        $requestKey = serialize([
            $productId,
            $scope->canonicalKey(),
            max(0, RequestContext::getWelineStoreId()),
            strtoupper(trim(RequestContext::getWelineUserCurrency())),
            $locale,
        ]);
        $rows = TraceGate::measurePhase(
            'product.catalog.live_request',
            fn(): array => $this->hotCache->rememberForRequest(
                'product.live_offers',
                $requestKey,
                fn(): array => \array_values(\array_filter(
                    $this->buildPublishedOffers($websiteId, $scope, [$productId]),
                    static fn(array $row): bool => (int)($row['product_id'] ?? 0) === $productId,
                )),
            ),
            ['product_id' => $productId],
        );

        $hydrated = [];
        // buildPublishedOffers() already performs the batched snapshot,
        // detail projection, media URL resolution and unified price assembly.
        // Re-reading EAV/media and projecting every variant again here only
        // duplicated the PDP work; this pass now adds the one PDP-only fact.
        $supplierFacts = null;
        foreach ($rows as $row) {
            $projected = $row;
            if ($supplierFacts === null) {
                $projected = $this->attachPrimarySupplier($projected, $websiteId, $productId, $locale);
                $supplierFacts = [
                    'supplier_id' => max(0, (int)($projected['supplier_id'] ?? 0)),
                    'supplier_name' => trim((string)($projected['supplier_name'] ?? '')),
                    'supplier_code' => trim((string)($projected['supplier_code'] ?? '')),
                ];
            } else {
                $projected = array_replace($projected, $supplierFacts);
            }
            $hydrated[] = $projected;
        }

        return $this->materializeCampaignUrls($this->applyPostCacheOfferFilters($hydrated));
    }

    /**
     * Resolve only the live fields required by the CDN product shell.
     *
     * The variant availability endpoint is read after the PDP HTML has been
     * delivered. It must reconcile stock and price, but does not need detail
     * specifications, gallery assets, swatches, or Cart display options. Keep
     * this request-local projection on the same durable snapshot resolver while
     * explicitly skipping those presentation phases.
     *
     * @return list<array<string, mixed>>
     */
    public function liveVariantAvailabilityForProduct(int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }

        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $storeId = max(0, RequestContext::getWelineStoreId());
        $locale = trim((string)RequestContext::getWelineUserLang());
        $currency = strtoupper(trim(RequestContext::getWelineUserCurrency()));
        $requestKey = serialize([
            $productId,
            $scope->canonicalKey(),
            $storeId,
            $currency,
            $locale,
        ]);

        /** @var list<array<string, mixed>> $rows */
        $rows = TraceGate::measurePhase(
            'product.catalog.live_availability',
            fn(): array => $this->hotCache->rememberForRequest(
                'product.live_variant_availability',
                $requestKey,
                function () use ($productId, $scope, $websiteId, $storeId, $locale): array {
                    $products = TraceGate::measurePhase(
                        'product.catalog.live_availability.products',
                        fn(): array => $this->products->listByIds($websiteId, [$productId]),
                        ['product_id' => $productId],
                    );
                    $product = $products[0] ?? null;
                    if (!is_array($product)
                        || strtolower(trim((string)($product[Product::schema_fields_STATUS] ?? '')))
                            !== Product::STATUS_PUBLISHED
                    ) {
                        return [];
                    }

                    $offerRows = TraceGate::measurePhase(
                        'product.catalog.live_availability.offers',
                        fn(): array => array_values(array_filter(
                            $this->offers->listPublishedByProductIds($websiteId, [$productId]),
                            static fn(mixed $row): bool => is_array($row)
                                && (int)($row[Offer::schema_fields_PRODUCT_ID] ?? 0) === $productId,
                        )),
                        ['product_id' => $productId],
                    );
                    if ($offerRows === []) {
                        return [];
                    }

                    $storeIds = array_values(array_unique([0, $storeId]));
                    $attributeRows = $this->requestAttributeRows(
                        $websiteId,
                        [$productId],
                        $storeIds,
                    );
                    $snapshots = TraceGate::measurePhase(
                        'product.catalog.live_availability.snapshot',
                        fn(): array => $this->snapshots->resolveCatalogOffers(
                            $offerRows,
                            $scope,
                            $products,
                            $attributeRows,
                            [],
                            false,
                            false,
                        ),
                        ['product_id' => $productId, 'offers' => count($offerRows)],
                    );

                    $attributeRowsByCode = [
                        'quote_only' => [],
                        'source_slug' => [],
                        'slug' => [],
                    ];
                    foreach ($attributeRows as $attributeRow) {
                        if (!is_array($attributeRow)
                            || (int)($attributeRow[AttributeValue::schema_fields_ENTITY_ID] ?? 0) !== $productId
                        ) {
                            continue;
                        }
                        $code = strtolower(trim((string)($attributeRow[AttributeValue::schema_fields_ATTRIBUTE_CODE] ?? '')));
                        if (isset($attributeRowsByCode[$code])) {
                            $attributeRowsByCode[$code][] = $attributeRow;
                        }
                    }
                    $overlay = new CatalogOverlayResolver();
                    $localeFallbacks = $this->localeFallbacks($locale);
                    $resolvedQuoteOnly = $overlay->resolveAttribute(
                        $attributeRowsByCode['quote_only'],
                        $storeId,
                        $locale,
                        $localeFallbacks,
                    );
                    $quoteOnly = false;
                    if ($resolvedQuoteOnly->isExplicit()) {
                        $rawQuoteOnly = $resolvedQuoteOnly->value;
                        $quoteOnly = is_bool($rawQuoteOnly)
                            ? $rawQuoteOnly
                            : in_array(
                                strtolower(trim((string)$rawQuoteOnly)),
                                ['1', 'true', 'yes'],
                                true,
                            );
                    }
                    $slugRows = $attributeRowsByCode['source_slug'] !== []
                        ? $attributeRowsByCode['source_slug']
                        : $attributeRowsByCode['slug'];
                    $resolvedSlug = $overlay->resolveAttribute(
                        $slugRows,
                        $storeId,
                        $locale,
                        $localeFallbacks,
                    );
                    $slug = $resolvedSlug->isExplicit()
                        ? strtolower(trim((string)$resolvedSlug->value))
                        : '';
                    if (preg_match('#^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$#D', $slug) !== 1) {
                        $slug = '';
                    }
                    if ($slug === '') {
                        $sku = '';
                        foreach ($snapshots as $snapshot) {
                            if ($snapshot !== null && $snapshot->found) {
                                $sku = trim((string)($snapshot->sku ?? ''));
                                if ($sku !== '') {
                                    break;
                                }
                            }
                        }
                        $slug = $this->publicSlugFromSku($sku);
                    }

                    $selection = new StorefrontVariantSelectionService();
                    $availabilityRows = [];
                    foreach ($offerRows as $index => $offerRow) {
                        $snapshot = $snapshots[$index] ?? null;
                        if ($snapshot === null || !$snapshot->found) {
                            continue;
                        }
                        $combinationKey = trim((string)($offerRow[Offer::schema_fields_COMBINATION_KEY] ?? ''));
                        $availabilityRows[] = [
                            'product_id' => $snapshot->productId ?? $productId,
                            'slug' => $slug,
                            'global_offer_uuid' => $snapshot->offer->globalOfferUuid,
                            'combination_key' => $combinationKey,
                            'combination' => $selection->parseCombinationKey($combinationKey),
                            'stock' => $snapshot->stock,
                            'sellable' => $snapshot->sellable,
                            'currency_unavailable' => ($snapshot->fulfillmentMetadata['currency_unavailable'] ?? '') === '1',
                            'quote_only' => $quoteOnly,
                            'unit_price_minor' => $snapshot->unitPriceMinor,
                            'currency' => $snapshot->currency,
                            'message' => $snapshot->message,
                        ];
                    }

                    return $availabilityRows;
                },
            ),
            ['product_id' => $productId],
        );

        return $rows;
    }

    /**
     * @param list<int> $productIdsFilter Empty list includes all published products.
     * @param list<array<string, mixed>>|null $preparedOffers Rows already read by the candidate pager.
     * @return list<array<string, mixed>>
     */
    private function buildPublishedOffers(
        int $websiteId,
        ScopeIdentity $scope,
        array $productIdsFilter,
        bool $representativeOnly = false,
        bool $includeListingDetails = true,
        ?int $maxRows = null,
        ?array $preparedOffers = null,
        bool $includeMedia = true,
        bool $applyStorefrontPricing = true,
    ): array
    {
        // Storefront read tolerance: an unprovisioned / empty product shard must
        // render an empty catalog, never a 500. Admin and ops paths still throw
        // through AbstractWebsiteShardRepository::assertWebsite().
        // isset() keeps reflection-built test doubles (no provisioner injected)
        // on the previous behaviour instead of touching an uninitialized property.
        if (isset($this->provisioner) && !$this->provisioner->isReady($websiteId)) {
            return [];
        }

        $maxRows = $maxRows === null
            ? null
            : max(1, min(self::MAX_CATALOG_PRODUCTS, $maxRows));
        $filterIds = \array_values(\array_unique(\array_filter(
            \array_map('intval', $productIdsFilter),
            static fn(int $id): bool => $id > 0,
        )));
        $allowedProductIds = $filterIds !== [] ? \array_fill_keys($filterIds, true) : [];

        if ($maxRows !== null && $filterIds === []) {
            // Cold path：一条 SQL 直接取（listPublishedRepresentativePage 单次
            // 上限 500 行，站内目录 ≤500 时一次到位）。只有超过 500 才需要
            // keyset 续读——此时也只攒 offer 行，snapshot/定价/surface 全流程
            // 在攒齐后统一跑一轮（此前每页 128 行各自完整跑一遍 build，
            // 两页把定价+surface 重复做两轮，占全冷 2.0s 的 98%）。
            $prepared = [];
            $afterOfferId = 0;
            $page = [];
            do {
                $pageSize = min(500, max(1, $maxRows - count($prepared)));
                $page = $this->offers->listPublishedRepresentativePage($websiteId, $pageSize, $afterOfferId);
                if ($page === []) {
                    break;
                }
                $afterOfferId = (int)$page[array_key_last($page)][Offer::schema_fields_ID];
                foreach ($page as $row) {
                    $prepared[] = $row;
                }
            } while (count($prepared) < $maxRows && count($page) === $pageSize);

            if ($prepared === []) {
                return [];
            }

            $ids = array_values(array_unique(array_map(
                static fn(array $row): int => (int)$row[Offer::schema_fields_PRODUCT_ID],
                $prepared,
            )));

            return array_slice($this->buildPublishedOffers(
                $websiteId, $scope, $ids, true, $includeListingDetails, null, $prepared, $includeMedia,
            ), 0, $maxRows);
        }

        $phaseStartedAt = hrtime(true);
        $products = $filterIds === []
            ? $this->products->listAll($websiteId)
            : $this->products->listByIds($websiteId, $filterIds);
        TraceGate::recordPhase('product.catalog.products', (hrtime(true) - $phaseStartedAt) / 1e6, ['products' => count($products)]);
        $publishedProductIds = [];
        $productUuidById = [];

        foreach ($products as $product) {
            if (\strtolower(\trim((string)($product[Product::schema_fields_STATUS] ?? '')))
                !== Product::STATUS_PUBLISHED
            ) {
                continue;
            }
            $productId = (int)($product[Product::schema_fields_ID] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            if ($allowedProductIds !== [] && !isset($allowedProductIds[$productId])) {
                continue;
            }
            $publishedProductIds[$productId] = true;
            $productUuid = \trim((string)($product[Product::schema_fields_GLOBAL_PRODUCT_UUID] ?? ''));
            if ($productUuid !== '') {
                $productUuidById[$productId] = $productUuid;
            }
        }
        if ($publishedProductIds === []) {
            return [];
        }

        $candidateOffers = [];
        $representedProductIds = [];
        $phaseStartedAt = hrtime(true);
        $loadedOffers = $preparedOffers ?? ($representativeOnly
            ? $this->offers->listPublishedRepresentativeByProductIds(
                $websiteId,
                \array_keys($publishedProductIds),
            )
            : $this->offers->listPublishedByProductIds(
                $websiteId,
                \array_keys($publishedProductIds),
            ));
        foreach ($loadedOffers as $offer) {
            if ($maxRows !== null && count($candidateOffers) >= $maxRows) {
                break;
            }
            if ($representativeOnly && \count($candidateOffers) >= self::MAX_CATALOG_PRODUCTS) {
                break;
            }
            $offerUuid = \trim((string)($offer[Offer::schema_fields_GLOBAL_OFFER_UUID] ?? ''));
            $productId = (int)($offer[Offer::schema_fields_PRODUCT_ID] ?? 0);
            if ($offerUuid === '' || $productId <= 0 || !isset($publishedProductIds[$productId])) {
                continue;
            }
            if ($representativeOnly && isset($representedProductIds[$productId])) {
                continue;
            }
            $candidateOffers[] = $offer;
            if ($representativeOnly) {
                $representedProductIds[$productId] = true;
            }
        }

        TraceGate::recordPhase('product.catalog.offers', (hrtime(true) - $phaseStartedAt) / 1e6, ['loaded' => count($loadedOffers), 'selected' => count($candidateOffers)]);
        unset($loadedOffers);

        // The snapshot resolver needs product attributes and the first media
        // reference, while the detail/listing projector needs the same rows
        // again. Load them once and pass the immutable request-local result
        // through both phases. Inventory remains inside the snapshot phase so
        // stock/sellability is still read live on every PDP request.
        $storeId = max(0, RequestContext::getWelineStoreId());
        $storeIds = \array_values(\array_unique([0, $storeId]));
        // Summary listings must pass null (not []) so resolveCatalogOffers still
        // loads the minimal name/product_type/quote_only rows. An empty array is
        // a "provided" value for ??= and previously skipped that load, causing
        // card titles to fall back to factory product.sku codes.
        $attributeRows = null;
        if ($includeListingDetails) {
            $attributeStartedAt = hrtime(true);
            // Soft-listing candidates (!includeMedia): bound EAV to shopper facet codes
            // so QueryBin includeDetails does not dump every sourcing/QC attribute (OOM).
            $attributeCodes = (!$includeMedia) ? $this->resolveShopperFacetAttributeCodes() : null;
            $attributeRows = $this->requestAttributeRows(
                $websiteId,
                \array_keys($publishedProductIds),
                $storeIds,
                $attributeCodes,
            );
            TraceGate::recordPhase(
                'product.catalog.attributes',
                (hrtime(true) - $attributeStartedAt) / 1e6,
                [
                    'products' => count($publishedProductIds),
                    'rows' => count($attributeRows),
                    'listing_details' => $includeListingDetails,
                    'facet_codes' => $attributeCodes === null ? 0 : count($attributeCodes),
                ],
            );
        }
        $mediaRows = null;
        if ($includeMedia && $includeListingDetails) {
            $mediaStartedAt = hrtime(true);
            $mediaRows = $this->media->listByProductIds(
                $websiteId,
                \array_keys($publishedProductIds),
            );
            TraceGate::recordPhase(
                'product.catalog.media_rows',
                (hrtime(true) - $mediaStartedAt) / 1e6,
                ['products' => count($publishedProductIds), 'rows' => count($mediaRows)],
            );
        }

        $rows = [];
        $phaseStartedAt = hrtime(true);
        $snapshots = $this->snapshots->resolveCatalogOffers(
            $candidateOffers,
            $scope,
            $products,
            $attributeRows,
            $mediaRows,
            includeMedia: $includeMedia,
        );
        TraceGate::recordPhase('product.catalog.snapshots', (hrtime(true) - $phaseStartedAt) / 1e6, ['offers' => count($candidateOffers)]);
        foreach ($candidateOffers as $index => $offer) {
            $snapshot = $snapshots[$index] ?? null;
            if ($snapshot === null) {
                continue;
            }
            if (!$snapshot->found) {
                continue;
            }
            $productId = (int)($offer[Offer::schema_fields_PRODUCT_ID] ?? 0);
            $rows[] = [
                'product_id' => $snapshot->productId ?? $productId,
                'offer_id' => $snapshot->offerId ?? (int)($offer[Offer::schema_fields_ID] ?? 0),
                // 分片按 website 物理分表，行内无 website_id 列；投影消费方
                // （PDP 面包屑/SEO/库存核对）需要站点上下文做后续分片读取，
                // 在装配点一次性盖章，全部投影路径（project/projectListing/
                // projectMany/array_merge 透传）随之携带。
                'website_id' => $websiteId,
                'provider_code' => $snapshot->offer->providerCode,
                'global_offer_uuid' => $snapshot->offer->globalOfferUuid,
                'global_product_uuid' => $productUuidById[$productId] ?? '',
                'name' => $snapshot->name,
                'sku' => $snapshot->sku,
                'slug' => $this->resolvePublicCatalogSlug(
                    trim((string)($snapshot->slug ?? '')),
                    trim((string)($snapshot->sku ?? '')),
                ),
                'combination_key' => \trim((string)($offer[Offer::schema_fields_COMBINATION_KEY] ?? '')),
                'is_default' => (bool)($offer[Offer::schema_fields_IS_DEFAULT] ?? false),
                'requires_shipping' => (bool)($offer[Offer::schema_fields_REQUIRES_SHIPPING] ?? true),
                'shipping_profile_code' => trim((string)($offer[Offer::schema_fields_SHIPPING_PROFILE_CODE] ?? '')),
                'is_free_shipping' => !empty($offer[Offer::schema_fields_IS_FREE_SHIPPING]),
                'free_shipping_min_amount' => max(0.0, (float)($offer[Offer::schema_fields_FREE_SHIPPING_MIN_AMOUNT] ?? 0)),
                'image' => $snapshot->image,
                'currency' => $snapshot->currency,
                'unit_price_minor' => $snapshot->unitPriceMinor,
                'stock' => $snapshot->stock,
                'sellable' => $snapshot->sellable,
                'currency_unavailable' => ($snapshot->fulfillmentMetadata['currency_unavailable'] ?? '') === '1',
                'message' => $snapshot->message,
            ];
        }

        if ($rows === []) {
            return [];
        }

        $attributeRowsByProduct = [];
        if ($includeListingDetails) {
            foreach ($attributeRows ?? [] as $attributeRow) {
                $attributeRowsByProduct[(int)($attributeRow[AttributeValue::schema_fields_ENTITY_ID] ?? 0)][] = $attributeRow;
            }
        }

        $locale = \trim((string)RequestContext::getWelineUserLang());
        $localeFallbacks = $this->localeFallbacks($locale);
        $projectionProductIds = array_values(array_unique(array_map(
            static fn(array $row): int => (int)($row['product_id'] ?? 0),
            $rows,
        )));
        $mediaRowsByProduct = [];
        if (!$representativeOnly && $includeListingDetails) {
            foreach ($mediaRows ?? [] as $mediaRow) {
                if (!is_array($mediaRow)) {
                    continue;
                }
                $mediaProductId = (int)($mediaRow[Media::schema_fields_PRODUCT_ID] ?? 0);
                if ($mediaProductId > 0) {
                    $mediaRowsByProduct[$mediaProductId][] = $mediaRow;
                }
            }
        }
        $phaseStartedAt = hrtime(true);
        // Metadata prefetch amortizes private option/free-set reads across a
        // multi-product listing. A PDP projects one product (even when it has
        // many offers), so the prefetch scan costs more than the lazy,
        // request-memoized catalogForProduct() path and adds no batching gain.
        // Soft-listing facet bags (!includeMedia) skip metadata prefetch — it doubles
        // peak RSS on ~300 SKU catalogs and QueryBin workers are memory-bounded.
        if ($includeListingDetails && $includeMedia && count($projectionProductIds) > 1) {
            $this->detailProjector->prefetchForProducts($projectionProductIds);
        }
        $fieldProjectionMs = 0.0;
        $mediaProjectionMs = 0.0;
        $bulkProjectedRows = null;
        if (!$representativeOnly
            && $includeListingDetails
            && count($projectionProductIds) === 1
            && count($rows) > 1
        ) {
            $bulkStartedAt = hrtime(true);
            $bulkProjectedRows = $this->detailProjector->projectMany(
                $rows,
                $attributeRowsByProduct[$projectionProductIds[0]] ?? [],
                $mediaRowsByProduct[$projectionProductIds[0]] ?? [],
                $storeId,
                $locale,
                $localeFallbacks,
            );
            $fieldProjectionMs = (hrtime(true) - $bulkStartedAt) / 1e6;
            TraceGate::recordPhase('product.catalog.projection.bulk', $fieldProjectionMs, [
                'products' => 1,
                'offers' => count($rows),
            ]);
        }
        $projectedRows = [];
        foreach ($rows as $index => $row) {
            $productId = (int)($row['product_id'] ?? 0);
            $itemStartedAt = hrtime(true);
            if (is_array($bulkProjectedRows)) {
                $projected = $bulkProjectedRows[$index] ?? $row;
            } elseif (!$includeMedia && $includeListingDetails) {
                // Soft QueryBin facet bags: keep snapshot card facts + raw shopper
                // specs. Skipping projectListing avoids per-SKU label graphs that
                // push worker RSS to the 1GB ceiling after a cold build.
                $projected = $this->attachRawFacetSpecifications(
                    is_array($row) ? $row : [],
                    $attributeRowsByProduct[$productId] ?? [],
                );
            } elseif ($representativeOnly) {
                $projected = $includeListingDetails
                    ? $this->detailProjector->projectListing(
                        $row, $attributeRowsByProduct[$productId] ?? [], $storeId, $locale, $localeFallbacks,
                    )
                    : $this->detailProjector->projectListingSummary(
                        $row, [], $storeId, $locale, $localeFallbacks,
                    );
            } else {
                $projected = $this->detailProjector->project(
                    $row,
                    $attributeRowsByProduct[$productId] ?? [],
                    $mediaRowsByProduct[$productId] ?? [],
                    $storeId,
                    $locale,
                    $localeFallbacks,
                );
            }
            $fieldProjectionMs += (hrtime(true) - $itemStartedAt) / 1e6;
            $projectedRows[$index] = is_array($projected) ? $projected : $row;
        }

        $itemStartedAt = hrtime(true);
        if ($includeMedia) {
            $mediaOffers = array_values(array_filter(
                $projectedRows,
                static fn(mixed $row): bool => is_array($row),
            ));
            /** @var list<array<string, mixed>> $mediaOffers */
            $resolvedMedia = $representativeOnly
                ? $this->mediaUrls->resolveListingOffers($mediaOffers, $scope, $locale)
                : $this->mediaUrls->resolveOffers($mediaOffers, $scope, $locale);
            $resolvedIndex = 0;
            foreach ($projectedRows as $index => $projected) {
                if (!is_array($projected)) {
                    $rows[$index] = $projected;
                    continue;
                }
                $rows[$index] = $resolvedMedia[$resolvedIndex] ?? $projected;
                $resolvedIndex++;
            }
        } else {
            $rows = $projectedRows;
        }
        $mediaProjectionMs += (hrtime(true) - $itemStartedAt) / 1e6;
        TraceGate::recordPhase('product.catalog.projection', (hrtime(true) - $phaseStartedAt) / 1e6, [
            'products' => count($rows), 'listing' => $representativeOnly,
            'fields_ms' => round($fieldProjectionMs, 2), 'media_ms' => round($mediaProjectionMs, 2),
        ]);

        if ($applyStorefrontPricing) {
            $dealStartedAt = hrtime(true);
            foreach ($rows as $index => $row) {
                $rows[$index] = $this->applyUnifiedStorefrontPricing(is_array($row) ? $row : []);
            }
            TraceGate::recordPhase(
                'product.catalog.deal_pricing',
                (hrtime(true) - $dealStartedAt) / 1e6,
                ['products' => count($rows)],
            );
        }

        if (!$includeListingDetails) {
            foreach ($rows as $index => $row) {
                $rows[$index] = $this->toCardSurfaceRow(is_array($row) ? $row : []);
            }
        } elseif (!$includeMedia) {
            // Soft-listing / candidates with details: keep facet specs, drop PDP fat.
            foreach ($rows as $index => $row) {
                $rows[$index] = $this->toFacetListingSurfaceRow(is_array($row) ? $row : []);
            }
            // Drop EAV/projection intermediates before returning slim bags (QueryBin 1GB).
            unset(
                $attributeRows,
                $attributeRowsByProduct,
                $projectedRows,
                $bulkProjectedRows,
                $mediaRows,
                $mediaRowsByProduct,
                $products,
                $snapshots,
                $candidateOffers,
            );
            if (\function_exists('gc_collect_cycles')) {
                \gc_collect_cycles();
            }
        }

        return $rows;
    }

    /**
     * Bound summary/card bags to fields shelf widgets actually read (cold bandwidth).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function toCardSurfaceRow(array $row): array
    {
        return [
            'product_id' => max(0, (int)($row['product_id'] ?? 0)),
            'offer_id' => max(0, (int)($row['offer_id'] ?? 0)),
            'global_offer_uuid' => trim((string)($row['global_offer_uuid'] ?? '')),
            'name' => trim((string)($row['name'] ?? '')),
            'sku' => trim((string)($row['sku'] ?? '')),
            'slug' => trim((string)($row['slug'] ?? '')),
            'image' => trim((string)($row['image'] ?? '')),
            'currency' => trim((string)($row['currency'] ?? 'CNY')) ?: 'CNY',
            'unit_price_minor' => max(0, (int)($row['unit_price_minor'] ?? 0)),
            'catalog_price_minor' => max(0, (int)($row['catalog_price_minor'] ?? $row['unit_price_minor'] ?? 0)),
            'compare_at_minor' => max(0, (int)($row['compare_at_minor'] ?? 0)),
            'has_deal' => !empty($row['has_deal']),
            'campaign_label' => trim((string)($row['campaign_label'] ?? '')),
            'campaign_url' => trim((string)($row['campaign_url'] ?? '')),
            '_campaign_frontend_route' => trim((string)($row['_campaign_frontend_route'] ?? '')),
            'sellable' => !empty($row['sellable']),
            'currency_unavailable' => !empty($row['currency_unavailable']),
            'quote_only' => !empty($row['quote_only']),
            'stock' => max(0, (int)($row['stock'] ?? 0)),
            'is_free_shipping' => !empty($row['is_free_shipping']),
            'is_limited_deal' => !empty($row['is_limited_deal']) || !empty($row['limited_deal']),
        ];
    }

    /**
     * @return list<string>|null Null keeps legacy unfiltered attribute dump (PDP/full media).
     */
    private function resolveShopperFacetAttributeCodes(): ?array
    {
        if (!\class_exists(\Weline\Filters\Service\StorefrontFacetPresentationPolicy::class)) {
            return null;
        }
        try {
            /** @var \Weline\Filters\Service\StorefrontFacetPresentationPolicy $policy */
            $policy = ObjectManager::getInstance(\Weline\Filters\Service\StorefrontFacetPresentationPolicy::class);
            $codes = $policy->allCandidateCodes();

            return $codes === [] ? null : $codes;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Soft-listing facet bag: keep price + brand/specifications for refinement counts,
     * drop description/meta/gallery fat that OOMs QueryBin on ~300 SKU catalogs.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function toFacetListingSurfaceRow(array $row): array
    {
        $card = $this->toCardSurfaceRow($row);
        $card['brand'] = trim((string)($row['brand'] ?? ''));
        $card['brand_code'] = trim((string)($row['brand_code'] ?? ''));
        $card['attribute_set'] = trim((string)($row['attribute_set'] ?? ''));
        $card['combination'] = is_array($row['combination'] ?? null) ? $row['combination'] : [];
        $card['combination_key'] = trim((string)($row['combination_key'] ?? ''));
        $specs = [];
        foreach (is_array($row['specifications'] ?? null) ? $row['specifications'] : [] as $spec) {
            if (!is_array($spec)) {
                continue;
            }
            $code = strtolower(trim((string)($spec['code'] ?? $spec['attribute_code'] ?? '')));
            $value = trim((string)($spec['value'] ?? ''));
            if ($code === '' || $value === '') {
                continue;
            }
            $specs[] = [
                'code' => $code,
                'label' => trim((string)($spec['label'] ?? '')),
                'value' => $value,
            ];
        }
        $card['specifications'] = $specs;

        return $card;
    }

    /**
     * Attach shopper-facet specs from EAV rows using one shared option-label map.
     * Avoids per-SKU projectListing / labelsForProduct graphs (QueryBin RSS).
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $attributeRows
     * @return array<string, mixed>
     */
    private function attachRawFacetSpecifications(array $row, array $attributeRows): array
    {
        $byCode = [];
        foreach ($attributeRows as $attributeRow) {
            if (!is_array($attributeRow)) {
                continue;
            }
            $code = strtolower(trim((string)($attributeRow[AttributeValue::schema_fields_ATTRIBUTE_CODE]
                ?? $attributeRow['attribute_code']
                ?? '')));
            if ($code === '') {
                continue;
            }
            // listExplicitRows materializes typed `value` (string|number|array|null).
            $rawValue = $attributeRow['value']
                ?? $attributeRow[AttributeValue::schema_fields_VALUE_TEXT]
                ?? $attributeRow['value_text']
                ?? null;
            $value = '';
            if (is_string($rawValue) || is_numeric($rawValue)) {
                $value = trim((string)$rawValue);
            } elseif (is_array($rawValue)) {
                $parts = [];
                foreach ($rawValue as $item) {
                    if (is_string($item) || is_numeric($item)) {
                        $parts[] = trim((string)$item);
                    }
                }
                $value = implode(',', array_filter($parts, static fn(string $part): bool => $part !== ''));
            } elseif (is_bool($rawValue)) {
                $value = $rawValue ? '1' : '0';
            }
            if ($value === '') {
                continue;
            }
            $locale = trim((string)($attributeRow[AttributeValue::schema_fields_LOCALE]
                ?? $attributeRow['locale']
                ?? ''));
            $storeId = (int)($attributeRow[AttributeValue::schema_fields_STORE_ID]
                ?? $attributeRow['store_id']
                ?? 0);
            // Prefer website/source identity rows (store 0 + empty locale).
            $score = ($storeId === 0 ? 2 : 0) + ($locale === '' ? 1 : 0);
            $existing = $byCode[$code] ?? null;
            if (!is_array($existing) || $score >= (int)($existing['score'] ?? -1)) {
                $byCode[$code] = ['value' => $value, 'score' => $score];
            }
        }

        /** @var StorefrontEavLabelResolver $labels */
        $labels = ObjectManager::getInstance(StorefrontEavLabelResolver::class);
        $specs = [];
        foreach ($byCode as $code => $payload) {
            $value = trim((string)($payload['value'] ?? ''));
            if ($value === '') {
                continue;
            }
            try {
                $display = trim($labels->resolve($code, $value));
            } catch (\Throwable) {
                $display = $value;
            }
            $specs[] = [
                'code' => $code,
                'label' => '',
                'value' => $display !== '' ? $display : $value,
            ];
        }
        usort(
            $specs,
            static fn(array $left, array $right): int => strcmp((string)$left['code'], (string)$right['code']),
        );

        $row['specifications'] = $specs;

        return $this->toFacetListingSurfaceRow($row);
    }

    /**
     * Apply Product-unified Assembler once for card/listing display.
     * Keeps catalog_price_minor as raw input so PDP/shelf can re-assemble without stacking.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function applyUnifiedStorefrontPricing(array $row): array
    {
        $productId = max(0, (int)($row['product_id'] ?? 0));
        $catalogMinor = max(0, (int)($row['catalog_price_minor'] ?? $row['unit_price_minor'] ?? 0));
        // Always the active request currency — lang-surface bags must reprice across currencies.
        $currency = \strtoupper(\trim((string)RequestContext::getWelineUserCurrency())) ?: 'CNY';
        if ($currency === '') {
            $currency = \strtoupper(\trim((string)($row['currency'] ?? 'CNY'))) ?: 'CNY';
        }
        $row['currency'] = $currency;
        $row['catalog_price_minor'] = $catalogMinor;
        $row['unit_price_minor'] = $catalogMinor;
        $row['compare_at_minor'] = $catalogMinor;
        $row['has_deal'] = false;
        $row['campaign_label'] = '';
        $row['campaign_url'] = '';
        unset($row['_campaign_frontend_route']);
        $row['eligible_campaigns'] = [];
        $row['deal_discount_type'] = '';
        $row['deal_discount_value'] = 0.0;
        if ($productId <= 0 || $catalogMinor <= 0) {
            return $row;
        }

        try {
            $assembler = $this->resolvePriceAssembler();
            if (!$assembler instanceof StorefrontOfferPriceAssemblerInterface) {
                return $row;
            }
            $view = $this->hotCache->rememberForRequest(
                'product.storefront_price_view',
                serialize([$productId, $catalogMinor, $currency]),
                fn(): StorefrontOfferPriceView => $assembler->assemble(
                    StorefrontPriceContext::fromCatalogMinor($productId, $catalogMinor, $currency),
                ),
            );
            if (!$view instanceof StorefrontOfferPriceView) {
                return $row;
            }
            $row['unit_price_minor'] = max(0, $view->finalPriceMinor);
            $row['compare_at_minor'] = max(0, $view->compareAtMinor);
            $row['has_deal'] = $view->hasDeal;
            $row['campaign_label'] = $view->campaignLabel();
            $route = $view->campaignRoute();
            $row['campaign_url'] = $route === '' ? $view->campaignUrl() : '';
            if ($route !== '') {
                $row['_campaign_frontend_route'] = $route;
            }
            $row['eligible_campaigns'] = $view->eligibleCampaigns;
            foreach ($row['eligible_campaigns'] as &$campaign) {
                if (trim((string)($campaign['frontend_route'] ?? '')) !== '') {
                    $campaign['url'] = '';
                }
            }
            unset($campaign);
            $primary = $view->appliedAdjustments[0] ?? null;
            if ($primary instanceof StorefrontPriceAdjustment) {
                $row['deal_discount_type'] = $primary->type;
                $row['deal_discount_value'] = $primary->value;
            }
        } catch (\Throwable) {
            // Keep raw catalog minor when Assembler providers are unavailable.
        }

        return $row;
    }

    /**
     * Shared catalog rows carry internal routes, never the producer's origin.
     * Only this request's returned copy gets absolute links; custom URLs remain intact.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function materializeCampaignUrls(array $rows): array
    {
        $routes = [];
        foreach ($rows as $row) {
            $route = trim((string)($row['_campaign_frontend_route'] ?? ''));
            if ($route !== '') {
                $routes[$route] = $route;
            }
            foreach ($row['eligible_campaigns'] ?? [] as $campaign) {
                $route = trim((string)($campaign['frontend_route'] ?? ''));
                if ($route !== '') {
                    $routes[$route] = $route;
                }
            }
        }
        $environment = null;
        $batchUrls = null;
        $resolve = function (string $route) use (&$environment, &$batchUrls, $routes): string {
            $environment ??= \Weline\Framework\Cache\KeyBuilder::environmentHash();
            return $this->hotCache->rememberForRequest(
                'product.campaign.frontend_url',
                serialize([$environment, $route]),
                static function () use ($route, $routes, &$batchUrls): string {
                    $batchUrls ??= ObjectManager::getInstance(\Weline\Framework\Http\Url::class)->getFrontendUrls($routes);
                    return $batchUrls[$route];
                },
            );
        };
        foreach ($rows as $index => $row) {
            $route = trim((string)($row['_campaign_frontend_route'] ?? ''));
            if ($route !== '') {
                $rows[$index]['campaign_url'] = $resolve($route);
            }
            unset($rows[$index]['_campaign_frontend_route']);
            foreach ($row['eligible_campaigns'] ?? [] as $choiceIndex => $campaign) {
                $route = trim((string)($campaign['frontend_route'] ?? ''));
                if ($route !== '') {
                    $rows[$index]['eligible_campaigns'][$choiceIndex]['url'] = $resolve($route);
                }
                unset($rows[$index]['eligible_campaigns'][$choiceIndex]['frontend_route']);
            }
        }

        return $rows;
    }

    private function resolvePriceAssembler(): ?StorefrontOfferPriceAssemblerInterface
    {
        if ($this->priceAssemblerResolved) {
            return $this->priceAssembler;
        }
        $this->priceAssemblerResolved = true;

        if (\interface_exists(StorefrontOfferPriceAssemblerInterface::class)) {
            try {
                $resolved = ObjectManager::getInstance(StorefrontOfferPriceAssemblerInterface::class);
                if ($resolved instanceof StorefrontOfferPriceAssemblerInterface) {
                    return $this->priceAssembler = $resolved;
                }
            } catch (\Throwable) {
                // Fall through to the concrete class while setup metadata catches up.
            }
        }
        if (\class_exists(\Weline\Product\Service\Storefront\StorefrontOfferPriceAssembler::class)) {
            try {
                $resolved = ObjectManager::getInstance(
                    \Weline\Product\Service\Storefront\StorefrontOfferPriceAssembler::class,
                );
                if ($resolved instanceof StorefrontOfferPriceAssemblerInterface) {
                    return $this->priceAssembler = $resolved;
                }
            } catch (\Throwable) {
                // Keep the raw catalog price when the optional provider is unavailable.
            }
        }

        return null;
    }

    /**
     * @param list<int> $productIds
     * @param list<int> $storeIds
     * @param list<string>|null $attributeCodes null = all codes (chunked to stay under HARD_LIMIT)
     * @return list<array<string, mixed>>
     */
    private function requestAttributeRows(
        int $websiteId,
        array $productIds,
        array $storeIds,
        ?array $attributeCodes = null,
    ): array {
        $locales = $this->explicitRowLocales(\trim((string)RequestContext::getWelineUserLang()));
        $productIds = array_values(array_unique(array_filter(
            array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0,
        )));
        $key = $this->attributeRowsRequestKey($websiteId, $productIds, $storeIds, $locales, $attributeCodes);
        if (Context::hasCurrent() && RequestContext::has($key)) {
            $rows = RequestContext::get($key);
            return is_array($rows) ? $rows : [];
        }

        if ($productIds === []) {
            return [];
        }

        // 超集复用：同一页里列表快照（全 codes）与 facet 计数（子集 codes）会各自查
        // attribute_value（画像里 facet_counts build 内一次 ~100ms）。若本请求已缓存
        // 「更大 ids × 更大 codes」的行集合，直接 PHP 过滤，不再打库。
        $supersetKey = 'product.attr_rows_superset.' . \sha1((string)\json_encode([
            $websiteId, \array_values($storeIds), \array_values($locales),
        ]));
        $superset = null;
        try {
            if (Context::hasCurrent()) {
                $superset = RequestContext::get($supersetKey);
                $superset = \is_array($superset) ? $superset : null;
            }
        } catch (\Throwable) {
            $superset = null;
        }
        if ($superset !== null) {
            $idsLoaded = \array_fill_keys((array)($superset['ids'] ?? []), true);
            $codesLoaded = $superset['codes'] ?? null; // null = 未按 codes 过滤（全量）
            $storesLoaded = \array_fill_keys((array)($superset['storeIds'] ?? []), true);
            $storesCovered = \count(\array_filter(
                (array)$storeIds,
                static fn(int $sid): bool => isset($storesLoaded[$sid]),
            )) === \count((array)$storeIds);
            $idsCovered = $storesCovered && \count(\array_filter($productIds, static fn(int $id): bool => isset($idsLoaded[$id])))
                === \count($productIds);
            $codesCovered = $codesLoaded === null
                || (\is_array($codesLoaded)
                    && ($attributeCodes === null
                        || \count(\array_filter(
                            (array)$attributeCodes,
                            static fn(string $code): bool => !isset($codesLoaded[\strtolower(\trim($code))]),
                        ))) === 0);
            if ($idsCovered && $codesCovered) {
                $filtered = [];
                $wantIds = \array_fill_keys($productIds, true);
                $wantCodes = $attributeCodes === null
                    ? null
                    : \array_fill_keys(\array_map(
                        static fn(string $code): string => \strtolower(\trim($code)),
                        (array)$attributeCodes,
                    ), true);
                foreach ((array)($superset['rows'] ?? []) as $row) {
                    if (!\is_array($row)) {
                        continue;
                    }
                    if (!isset($wantIds[(int)($row['entity_id'] ?? 0)])) {
                        continue;
                    }
                    if ($wantCodes !== null
                        && !isset($wantCodes[\strtolower(\trim((string)($row['attribute_code'] ?? '')))])
                    ) {
                        continue;
                    }
                    $filtered[] = $row;
                }
                if (Context::hasCurrent()) {
                    RequestContext::set($key, $filtered);
                }

                return $filtered;
            }
        }

        // Unfiltered attribute dumps × listing catalogs still exceed HARD_LIMIT even with
        // storefront locales; chunk entities (facets should pass $attributeCodes instead).
        $chunkSize = $attributeCodes === null ? 24 : 120;
        $rows = [];
        foreach (array_chunk($productIds, $chunkSize) as $chunk) {
            foreach ($this->attributeValues->listExplicitRows(
                $websiteId,
                'product',
                $chunk,
                $storeIds,
                $locales,
                $attributeCodes,
            ) as $row) {
                $rows[] = $row;
            }
        }
        if (Context::hasCurrent()) {
            RequestContext::set($key, $rows);
            // 只维护最近一份超集（全冷下行集合可能很大），供后续子集调用复用。
            try {
                $codesLoaded = $attributeCodes === null
                    ? null
                    : \array_fill_keys(\array_map(
                        static fn(string $code): string => \strtolower(\trim($code)),
                        (array)$attributeCodes,
                    ), true);
                RequestContext::set($supersetKey, [
                    'rows' => $rows,
                    'ids' => $productIds,
                    'codes' => $codesLoaded,
                    'storeIds' => \array_values(\array_unique(\array_map('intval', (array)$storeIds))),
                ]);
            } catch (\Throwable) {
                // 复用失败退化为按集合各查一次，不影响正确性。
            }
        }

        return $rows;
    }

    /**
     * @param list<int> $productIds
     * @param list<int> $storeIds
     * @param list<string> $locales
     * @param list<string>|null $attributeCodes
     */
    private function attributeRowsRequestKey(
        int $websiteId,
        array $productIds,
        array $storeIds,
        array $locales,
        ?array $attributeCodes = null,
    ): string {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        $storeIds = array_values(array_unique(array_map('intval', $storeIds)));
        $locales = array_values(array_unique(array_map(
            static fn(mixed $locale): string => \is_string($locale) || \is_int($locale) || \is_float($locale)
                ? \trim((string)$locale)
                : '',
            $locales,
        )));
        $codes = null;
        if ($attributeCodes !== null) {
            $codes = array_values(array_unique(array_filter(array_map(
                static fn(mixed $code): string => \is_string($code) || \is_int($code) || \is_float($code)
                    ? \trim((string)$code)
                    : '',
                $attributeCodes,
            ), static fn(string $code): bool => $code !== '')));
            sort($codes);
        }
        sort($productIds);
        sort($storeIds);
        sort($locales);

        return self::REQUEST_ATTRIBUTE_ROWS_PREFIX . '.' . hash('sha256', serialize([
            max(0, $websiteId),
            $productIds,
            $storeIds,
            $locales,
            $codes,
        ]));
    }

    /**
     * Locales for listExplicitRows: request lang + storefront fallbacks (always includes '').
     *
     * @return list<string>
     */
    private function explicitRowLocales(string $locale): array
    {
        $locale = \trim($locale);
        $locales = [];
        if ($locale !== '') {
            $locales[] = $locale;
        }
        foreach ($this->localeFallbacks($locale) as $fallback) {
            if (!\in_array($fallback, $locales, true)) {
                $locales[] = $fallback;
            }
        }
        if (!\in_array('', $locales, true)) {
            $locales[] = '';
        }

        return $locales;
    }

    /** @return list<string> */
    private function facetValueTokens(mixed $value): array
    {
        if (is_array($value)) {
            $tokens = [];
            foreach ($value as $item) {
                foreach ($this->facetValueTokens($item) as $token) {
                    $tokens[$token] = true;
                }
            }
            return array_keys($tokens);
        }
        if (is_bool($value)) {
            return [$value ? '1' : '0'];
        }
        if (!is_scalar($value)) {
            return [];
        }
        $raw = trim((string)$value);
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/\s*(?:,|;|\||、)\s*/u', $raw) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            $part = trim((string)$part);
            if ($part !== '') {
                $tokens[$part] = true;
            }
        }

        return array_keys($tokens);
    }

    /** @return array<string, mixed>|null */
    public function publishedOffer(int $productId): ?array
    {
        return $this->publishedOffersForProduct($productId)[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function publishedOffersForProduct(int $productId): array
    {
        return $this->livePublishedOffersForProduct($productId);
    }

    /** @return array<string, mixed>|null */
    public function publishedOfferBySlug(string $slug): ?array
    {
        return $this->publishedOffersBySlug($slug)[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function publishedOffersBySlug(string $slug): array
    {
        $slug = \strtolower(\trim($slug));
        if ($slug === '' || \preg_match('#^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$#D', $slug) !== 1) {
            return [];
        }

        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $storeId = max(0, RequestContext::getWelineStoreId());
        $memoKey = serialize([
            $slug,
            $scope->canonicalKey(),
            $storeId,
            strtoupper(trim(RequestContext::getWelineUserCurrency())),
            trim((string)RequestContext::getWelineUserLang()),
        ]);

        return $this->hotCache->rememberForRequest(
            'product.published_offers_by_slug',
            $memoKey,
            function () use ($slug, $scope, $websiteId, $storeId): array {
                // One reverse-lookup: attribute_code IN (source_slug, slug) × store_id IN — no per-attr N+1.
                $candidateProductIds = [];
                foreach ($this->attributeValues->findEntityIdsByAttributeValues(
                    $websiteId,
                    'product',
                    ['source_slug', 'slug'],
                    $slug,
                    \array_values(\array_unique([$storeId, 0])),
                ) as $productId) {
                    $candidateProductIds[$productId] = $productId;
                }
                // Lightweight published-id pick (status + optional slug EAV) — never full catalog projection.
                // Then a single live projection builds the PDP bag once.
                $candidateIds = \array_values($candidateProductIds);
                $matchedProductId = $this->matchPublishedProductIdBySlug($candidateIds, $slug);

                // ASCII SKU fallback: products without EAV slug still publish as /product/{sku-slug}.
                if ($matchedProductId <= 0) {
                    $matchedProductId = $this->findPublishedProductIdByPublicSkuSlug($websiteId, $slug);
                }

                // Compatibility fallback for legacy projections that predate product slug EAV rows.
                // Heavy: scans up to 200 published offers — keep last-resort only.
                // 只需要 slug/product_id，跳过列表详情水合（实测冷态 19–43s → 约 0.6s）。
                if ($matchedProductId <= 0) {
                    foreach ($this->publishedOffers(200, false) as $offer) {
                        if (\strtolower(\trim((string)($offer['slug'] ?? ''))) !== $slug) {
                            continue;
                        }
                        $matchedProductId = max(0, (int)($offer['product_id'] ?? 0));
                        break;
                    }
                }

                if ($matchedProductId <= 0) {
                    return [];
                }

                return $this->livePublishedOffersForProduct($matchedProductId);
            }
        );
    }

    /**
     * 该 slug 是否指向一个**已发布**商品（不构建 offer）。
     *
     * 用途：`publishedOffersBySlug()` 返回空时区分「商品不存在/未发布」（404）与
     * 「投影瞬时读空 / 作用域漂移」（可重试的 503）。判定链路与 publishedOffersBySlug
     * 完全一致，但不做 offer 投影，因此不会在同一处投影上再次得到空结果。
     */
    public function resolvePublishedProductIdBySlug(string $slug): int
    {
        $slug = \strtolower(\trim($slug));
        if ($slug === '' || \preg_match('#^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$#D', $slug) !== 1) {
            return 0;
        }

        $scope = $this->currentScope();
        $websiteId = \max(0, (int)$scope->websiteId);
        $storeId = \max(0, RequestContext::getWelineStoreId());

        $candidateIds = [];
        foreach ($this->attributeValues->findEntityIdsByAttributeValues(
            $websiteId,
            'product',
            ['source_slug', 'slug'],
            $slug,
            \array_values(\array_unique([$storeId, 0])),
        ) as $productId) {
            $candidateIds[$productId] = $productId;
        }

        $matchedProductId = $this->matchPublishedProductIdBySlug(\array_values($candidateIds), $slug);
        if ($matchedProductId <= 0) {
            $matchedProductId = $this->findPublishedProductIdByPublicSkuSlug($websiteId, $slug);
        }

        return \max(0, $matchedProductId);
    }

    /**
     * Pick a published product id for an exact storefront slug without building catalog offers.
     *
     * Reverse lookup already matched value_text; we only gate on STATUS_PUBLISHED.
     * Collisions (rare) disambiguate with a bounded slug/source_slug EAV read — never
     * {@see publishedOffersForProductIds()} / build_filtered.
     *
     * @param list<int> $candidateIds
     */
    private function matchPublishedProductIdBySlug(array $candidateIds, string $slug): int
    {
        $candidateIds = \array_values(\array_unique(\array_filter(
            \array_map('intval', $candidateIds),
            static fn(int $id): bool => $id > 0,
        )));
        if ($candidateIds === []) {
            return 0;
        }

        $scope = $this->currentScope();
        $websiteId = max(0, (int)$scope->websiteId);
        $slug = \strtolower(\trim($slug));

        $publishedIds = [];
        foreach ($this->products->listByIds($websiteId, $candidateIds) as $product) {
            if (!\is_array($product)) {
                continue;
            }
            $productId = (int)($product[Product::schema_fields_ID] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            if (\strtolower(\trim((string)($product[Product::schema_fields_STATUS] ?? '')))
                !== Product::STATUS_PUBLISHED
            ) {
                continue;
            }
            $publishedIds[$productId] = $productId;
        }
        $publishedIds = \array_values($publishedIds);
        if ($publishedIds === []) {
            return 0;
        }
        if (\count($publishedIds) === 1) {
            return $publishedIds[0];
        }

        return $this->disambiguatePublishedProductIdBySlugEav(
            $websiteId,
            max(0, RequestContext::getWelineStoreId()),
            $publishedIds,
            $slug,
        );
    }

    /**
     * @param list<int> $publishedIds
     */
    private function disambiguatePublishedProductIdBySlugEav(
        int $websiteId,
        int $storeId,
        array $publishedIds,
        string $slug,
    ): int {
        $locale = \trim((string)RequestContext::getWelineUserLang());
        $rows = $this->attributeValues->listExplicitRows(
            $websiteId,
            'product',
            $publishedIds,
            \array_values(\array_unique([0, $storeId])),
            $this->explicitRowLocales($locale),
            ['slug', 'source_slug'],
        );
        $byProductCode = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $productId = (int)($row['entity_id'] ?? 0);
            $code = \strtolower(\trim((string)($row['attribute_code'] ?? '')));
            if ($productId <= 0 || ($code !== 'slug' && $code !== 'source_slug')) {
                continue;
            }
            $byProductCode[$productId][$code][] = $row;
        }

        $overlay = new CatalogOverlayResolver();
        $fallbacks = $this->localeFallbacks($locale);
        foreach ($publishedIds as $productId) {
            $slugResolved = $overlay->resolveAttribute(
                $byProductCode[$productId]['slug'] ?? [],
                $storeId,
                $locale,
                $fallbacks,
            );
            $resolvedSlug = \strtolower(\trim((string)($slugResolved->value ?? '')));
            if ($resolvedSlug === '') {
                $sourceResolved = $overlay->resolveAttribute(
                    $byProductCode[$productId]['source_slug'] ?? [],
                    $storeId,
                    $locale,
                    $fallbacks,
                );
                $resolvedSlug = \strtolower(\trim((string)($sourceResolved->value ?? '')));
            }
            if ($resolvedSlug === $slug) {
                return $productId;
            }
        }

        return 0;
    }

    private function findPublishedProductIdByPublicSkuSlug(int $websiteId, string $slug): int
    {
        $skuGuess = strtoupper($slug);
        if ($skuGuess === '') {
            return 0;
        }

        try {
            $product = $this->products->findBySku($websiteId, $skuGuess);
        } catch (\Throwable) {
            return 0;
        }
        if ($product === null || !(int) ($product->getId() ?? 0)) {
            return 0;
        }
        if ((string) ($product->getData(Product::schema_fields_STATUS) ?? '') !== Product::STATUS_PUBLISHED) {
            return 0;
        }
        $sku = (string) ($product->getData(Product::schema_fields_SKU) ?? '');
        if ($this->publicSlugFromSku($sku) !== $slug) {
            return 0;
        }

        return (int) $product->getId();
    }

    private function resolvePublicCatalogSlug(string $slug, string $sku): string
    {
        $slug = strtolower(trim($slug));
        if ($slug !== '' && preg_match('#^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$#D', $slug) === 1) {
            return $slug;
        }

        return $this->publicSlugFromSku($sku);
    }

    private function publicSlugFromSku(string $sku): string
    {
        $slug = strtolower(trim($sku));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ($slug === '' || preg_match('#^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$#D', $slug) !== 1) {
            return '';
        }

        return $slug;
    }

    /**
     * @param array<string, mixed> $offer
     * @return array<string, mixed>
     */
    private function hydrateDetailOffer(array $offer): array
    {
        $productId = (int)($offer['product_id'] ?? 0);
        $scope = $this->currentScope();
        $websiteId = (int)$scope->websiteId;
        $storeId = max(0, RequestContext::getWelineStoreId());
        $storeIds = \array_values(\array_unique([0, $storeId]));
        $locale = \trim((string)RequestContext::getWelineUserLang());

        $projected = $this->detailProjector->project(
            $offer,
            $this->attributeValues->listExplicitRows(
                $websiteId,
                'product',
                [$productId],
                $storeIds,
                $this->explicitRowLocales($locale),
            ),
            $this->media->listByProductIds($websiteId, [$productId]),
            $storeId,
            $locale,
            $this->localeFallbacks($locale),
        );

        $projected = $this->mediaUrls->resolveOffer(
            $projected,
            $scope,
            $locale,
        );

        return $this->attachPrimarySupplier($projected, $websiteId, $productId, $locale);
    }

    /**
     * @param array<string, mixed> $offer
     * @return array<string, mixed>
     */
    private function attachPrimarySupplier(array $offer, int $websiteId, int $productId, string $locale = ''): array
    {
        $offer['supplier_id'] = max(0, (int)($offer['supplier_id'] ?? 0));
        $offer['supplier_name'] = trim((string)($offer['supplier_name'] ?? ''));
        $offer['supplier_code'] = trim((string)($offer['supplier_code'] ?? ''));
        // website_id=0 is the canonical default website shard (same as Brand/AttributeValue).
        if ($websiteId < 0 || $productId <= 0) {
            return $offer;
        }

        try {
            $link = $this->productSuppliers->findPrimaryByProduct($websiteId, $productId);
            if ($link === null) {
                $links = $this->productSuppliers->listByProduct($websiteId, $productId);
                $first = $links[0] ?? null;
                $supplierId = is_array($first)
                    ? (int)($first[ProductSupplier::schema_fields_SUPPLIER_ID] ?? 0)
                    : 0;
            } else {
                $supplierId = (int)$link->getData(ProductSupplier::schema_fields_SUPPLIER_ID);
            }
            if ($supplierId <= 0) {
                return $offer;
            }
            $supplier = $this->suppliers->findById($websiteId, $supplierId);
            if ($supplier === null) {
                return $offer;
            }
            $status = trim((string)$supplier->getData(Supplier::schema_fields_STATUS));
            if ($status !== '' && $status !== Supplier::STATUS_ACTIVE) {
                return $offer;
            }
            $name = trim((string)$supplier->getData(Supplier::schema_fields_NAME));
            $code = trim((string)$supplier->getData(Supplier::schema_fields_CODE));
            if ($name === '') {
                return $offer;
            }
            // Prefer product EAV source_company_name for the request locale when present
            // (supplier shard name has no local table).
            $locale = trim($locale !== '' ? $locale : (string)RequestContext::getWelineUserLang());
            if ($locale !== '') {
                try {
                    $resolvedCompany = $this->attributeValues->read(
                        $websiteId,
                        AttributeValue::WEBSITE_STORE_ID,
                        'product',
                        $productId,
                        'source_company_name',
                        $locale,
                        $this->localeFallbacks($locale),
                    );
                    if ($resolvedCompany->isExplicit()) {
                        $company = trim((string)$resolvedCompany->value);
                        if ($company !== '') {
                            $name = $company;
                        }
                    }
                } catch (\Throwable) {
                    // Keep supplier shard name when localized company lookup fails.
                }
            }
            $offer['supplier_id'] = $supplierId;
            $offer['supplier_name'] = $name;
            $offer['supplier_code'] = $code;
        } catch (\Throwable) {
            // Storefront PDP remains usable when supplier shards are unavailable.
        }

        return $offer;
    }

    /**
     * @return list<string>
     */
    private function localeFallbacks(string $locale): array
    {
        $locale = \trim($locale);
        $normalizedLocale = \strtolower(\str_replace('-', '_', $locale));
        $candidates = [];
        if ($normalizedLocale !== ''
            && !\str_starts_with($normalizedLocale, 'zh')
            && !\str_starts_with($normalizedLocale, 'en')
        ) {
            $candidates[] = 'en_US';
        }

        try {
            $websiteDefault = \trim((string)WebsiteData::getDefaultLanguage());
        } catch (\Throwable) {
            $websiteDefault = '';
        }
        $candidates[] = $websiteDefault !== '' ? $websiteDefault : 'zh_Hans_CN';
        $candidates[] = '';

        $fallbacks = [];
        $seen = [];
        foreach ($candidates as $candidate) {
            $candidate = \trim($candidate);
            if (\strcasecmp($candidate, $locale) === 0) {
                continue;
            }
            $key = \strtolower(\str_replace('-', '_', $candidate));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $fallbacks[] = $candidate;
        }

        return $fallbacks;
    }

    /**
     * Unified post-cache offer filters (location sell + catalog visibility SPI).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function applyPostCacheOfferFilters(array $rows): array
    {
        return $this->applyCatalogVisibilityOfferFilter(
            $this->applyLocationSellOfferFilter($rows),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function applyCatalogVisibilityOfferFilter(array $rows): array
    {
        if ($rows === []
            || !interface_exists(\Weline\Product\Api\StorefrontCatalogVisibilityFilterInterface::class)
        ) {
            return $rows;
        }
        try {
            /** @var \Weline\Product\Api\StorefrontCatalogVisibilityFilterInterface $filter */
            $filter = ObjectManager::getInstance(
                \Weline\Product\Api\StorefrontCatalogVisibilityFilterInterface::class
            );
            if (!$filter instanceof \Weline\Product\Api\StorefrontCatalogVisibilityFilterInterface) {
                return $rows;
            }
            $websiteId = max(0, RequestContext::getWelineWebsiteId());
            $storeId = max(0, RequestContext::getWelineStoreId());
            $channelId = max(0, RequestContext::getWelineChannelId());
            $offerIds = [];
            foreach ($rows as $row) {
                $oid = (int)($row['offer_id'] ?? 0);
                if ($oid > 0) {
                    $offerIds[] = $oid;
                }
            }
            $allowed = array_fill_keys(
                $filter->filterSellableOfferIds($offerIds, $websiteId, $storeId, $channelId),
                true,
            );
            $out = [];
            foreach ($rows as $row) {
                $oid = (int)($row['offer_id'] ?? 0);
                if ($oid > 0 && isset($allowed[$oid])) {
                    $out[] = $row;
                }
            }

            return $out;
        } catch (\Throwable) {
            return $rows;
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function applyLocationSellOfferFilter(array $rows): array
    {
        if ($rows === [] || !class_exists(\Weline\Shipping\Service\LocationSellConfig::class)) {
            return $rows;
        }
        try {
            /** @var \Weline\Shipping\Service\LocationSellConfig $config */
            $config = ObjectManager::getInstance(\Weline\Shipping\Service\LocationSellConfig::class);
            if (!$config->isLocationSellFilterEnabled()) {
                return $rows;
            }
            if (!interface_exists(\Weline\Shipping\Api\StorefrontDestinationOfferFilterInterface::class)
                || !class_exists(\Weline\Shipping\Service\DestinationCountryReader::class)
            ) {
                return $rows;
            }
            /** @var \Weline\Shipping\Service\DestinationCountryReader $reader */
            $reader = ObjectManager::getInstance(\Weline\Shipping\Service\DestinationCountryReader::class);
            $cc = strtoupper(trim($reader->currentCountryCode()));
            if ($cc === '') {
                return [];
            }
            /** @var \Weline\Shipping\Api\StorefrontDestinationOfferFilterInterface $filter */
            try {
                $filter = ObjectManager::getInstance(
                    \Weline\Shipping\Api\StorefrontDestinationOfferFilterInterface::class
                );
            } catch (\Throwable) {
                $filter = ObjectManager::getInstance(
                    \Weline\Shipping\Service\StorefrontDestinationOfferFilter::class
                );
            }
            if (!$filter instanceof \Weline\Shipping\Api\StorefrontDestinationOfferFilterInterface) {
                return $rows;
            }
            $offerIds = [];
            foreach ($rows as $row) {
                $oid = (int)($row['offer_id'] ?? 0);
                if ($oid > 0) {
                    $offerIds[] = $oid;
                }
            }
            $allowed = array_fill_keys($filter->filterSellableOfferIds($offerIds, $cc), true);
            $out = [];
            foreach ($rows as $row) {
                $oid = (int)($row['offer_id'] ?? 0);
                if ($oid > 0 && isset($allowed[$oid])) {
                    $out[] = $row;
                }
            }

            return $out;
        } catch (\Throwable) {
            return $rows;
        }
    }

    /**
     * 地点售卖过滤开启时，把配送国编入 filtered_offers requestKey，避免错国缓存命中。
     */
    private function locationSellDestinationCacheSegment(): string
    {
        if (!class_exists(\Weline\Shipping\Service\LocationSellConfig::class)) {
            return '';
        }
        try {
            /** @var \Weline\Shipping\Service\LocationSellConfig $config */
            $config = ObjectManager::getInstance(\Weline\Shipping\Service\LocationSellConfig::class);
            if (!$config->isLocationSellFilterEnabled()) {
                return '';
            }
            if (!class_exists(\Weline\Shipping\Service\DestinationCountryReader::class)) {
                return 'loc:on';
            }
            /** @var \Weline\Shipping\Service\DestinationCountryReader $reader */
            $reader = ObjectManager::getInstance(\Weline\Shipping\Service\DestinationCountryReader::class);
            $cc = strtoupper(trim($reader->currentCountryCode()));

            return $cc !== '' ? ('loc:' . $cc) : 'loc:on';
        } catch (\Throwable) {
            return '';
        }
    }

    private function currentScope(): ScopeIdentity
    {
        $scope = RequestContext::scopeIdentity();
        if ($scope instanceof ScopeIdentity && !$scope->isGlobal() && $scope->websiteId !== null) {
            return $scope;
        }

        $websiteId = max(0, RequestContext::getWelineWebsiteId());
        $websiteCode = \trim(RequestContext::getWelineWebsiteCode());

        return ScopeIdentity::website($websiteId, $websiteCode !== '' ? $websiteCode : 'default');
    }
}
