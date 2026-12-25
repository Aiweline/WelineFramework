<?php

declare(strict_types=1);

namespace Weline\Product\Service;

use Weline\Currency\Helper\CurrencySymbol;
use Weline\Framework\Context;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Runtime\StorefrontPageContext;
use Weline\Product\Helper\StorefrontOfferResolver;
use Weline\Product\Repository\ProductRepository;
use Weline\Review\Api\ReviewSeoFactsInterface;
use Weline\Theme\Helper\StorefrontImagePlaceholder;

/**
 * Maps durable storefront offers into Theme product widget card shape.
 */
final class StorefrontProductWidgetCatalog
{
    private const HANFU_SKU_PREFIX = 'HF-';

    private const HOMEPAGE_SHELF_PLAN_KEY = 'product.homepage.shelf_plan.request';

    /** True once plan bags have been review-hydrated for this request. */
    private const HOMEPAGE_SHELF_PLAN_REVIEWS_KEY = 'product.homepage.shelf_plan.reviews.v1';

    /** Same-request base cards (no reviews) so shelf newArrival(32) feeds widget newArrival(8). */
    private const NEW_ARRIVAL_CARDS_REQUEST_KEY = 'product.new_arrival.cards.request';

    public function __construct(
        private readonly StorefrontCatalogViewService $catalog,
        private readonly ProductRepository $products,
        private readonly ?ProductShardProvisioner $provisioner = null,
    ) {
    }

    /**
     * Homepage Featured shelf (scene/curated). Staggered vs Deals / Hot (WO-HP-P1-02).
     *
     * @return list<array<string, mixed>>
     */
    public function homepageFeaturedCards(int $limit = 8, bool $withReviews = true): array
    {
        $limit = max(1, min(24, $limit));
        $plan = $withReviews ? $this->homepageShelfPlanWithReviews() : $this->homepageShelfPlan();

        return array_slice($plan['featured'], 0, $limit);
    }

    /**
     * Homepage Deals of the Day (≥15% real discount or limited-deal flag). Never borrows from other shelves.
     *
     * @return list<array<string, mixed>>
     */
    public function homepageDealsCards(int $limit = 4, bool $withReviews = true): array
    {
        $limit = max(1, min(24, $limit));
        $plan = $withReviews ? $this->homepageShelfPlanWithReviews() : $this->homepageShelfPlan();

        return array_slice($plan['deals'], 0, $limit);
    }

    /**
     * Homepage Hot / bestsellers shelf. Staggered vs Featured / Deals (WO-HP-P1-02).
     *
     * @return list<array<string, mixed>>
     */
    public function homepageHotCards(int $limit = 8, bool $withReviews = true): array
    {
        $limit = max(1, min(24, $limit));
        $plan = $withReviews ? $this->homepageShelfPlanWithReviews() : $this->homepageShelfPlan();

        return array_slice($plan['hot'], 0, $limit);
    }

    /**
     * Flatten featured/deals/hot shelves once for page-level card HTML priming.
     * Includes review aggregates so fragment keys match shelf widgets (v9 A-axis).
     *
     * @return list<array<string, mixed>>
     */
    public function homepageShelfCardsForFragmentPrime(
        int $featuredLimit = 8,
        int $dealsLimit = 4,
        int $hotLimit = 8,
    ): array {
        $plan = $this->homepageShelfPlanWithReviews();
        $out = [];
        foreach ([
            \array_slice($plan['featured'], 0, max(1, min(24, $featuredLimit))),
            \array_slice($plan['deals'], 0, max(1, min(24, $dealsLimit))),
            \array_slice($plan['hot'], 0, max(1, min(24, $hotLimit))),
        ] as $slice) {
            foreach ($slice as $card) {
                if (\is_array($card)) {
                    $out[] = $card;
                }
            }
        }

        return $out;
    }

    /**
     * Page-prefetch bags: shelf (reviews) + new-arrivals (no reviews, widget-aligned).
     * Kept separate so Contribution can projectHtml with two flag vectors / fragment keys.
     *
     * @return array{
     *     shelf: list<array<string, mixed>>,
     *     new_arrivals: list<array<string, mixed>>
     * }
     */
    public function homepageFragmentPrimeCardBags(
        int $featuredLimit = 8,
        int $dealsLimit = 4,
        int $hotLimit = 8,
        int $newArrivalsLimit = 8,
        int $newArrivalsDays = 30,
    ): array {
        return [
            'shelf' => $this->homepageShelfCardsForFragmentPrime(
                $featuredLimit,
                $dealsLimit,
                $hotLimit,
            ),
            // Skip reviews — matches new-arrivals widget cold path (show_rating=false).
            'new_arrivals' => $this->newArrivalCards(
                max(1, min(24, $newArrivalsLimit)),
                max(1, min(365, $newArrivalsDays)),
                false,
            ),
        ];
    }

    /**
     * Request-memoized shelf plan with a single Review aggregate round-trip.
     *
     * @return array{
     *     featured: list<array<string, mixed>>,
     *     deals: list<array<string, mixed>>,
     *     hot: list<array<string, mixed>>
     * }
     */
    private function homepageShelfPlanWithReviews(): array
    {
        if (RequestContext::get(self::HOMEPAGE_SHELF_PLAN_REVIEWS_KEY) === true) {
            $cached = RequestContext::get(self::HOMEPAGE_SHELF_PLAN_KEY);
            if (is_array($cached)
                && isset($cached['featured'], $cached['deals'], $cached['hot'])
                && is_array($cached['featured'])
                && is_array($cached['deals'])
                && is_array($cached['hot'])
            ) {
                return $cached;
            }
        }

        $plan = $this->homepageShelfPlan();
        $merged = [];
        foreach (['featured', 'deals', 'hot'] as $shelf) {
            foreach ($plan[$shelf] as $card) {
                if (is_array($card)) {
                    $merged[] = $card;
                }
            }
        }
        $hydrated = $this->withReviewAggregates($merged);
        $byId = [];
        foreach ($hydrated as $card) {
            if (!is_array($card)) {
                continue;
            }
            $productId = max(0, (int)($card['product_id'] ?? $card['id'] ?? 0));
            if ($productId > 0) {
                $byId[$productId] = $card;
            }
        }
        foreach (['featured', 'deals', 'hot'] as $shelf) {
            $rewritten = [];
            foreach ($plan[$shelf] as $card) {
                if (!is_array($card)) {
                    continue;
                }
                $productId = max(0, (int)($card['product_id'] ?? $card['id'] ?? 0));
                $rewritten[] = $byId[$productId] ?? $card;
            }
            $plan[$shelf] = $rewritten;
        }
        RequestContext::set(self::HOMEPAGE_SHELF_PLAN_KEY, $plan);
        RequestContext::set(self::HOMEPAGE_SHELF_PLAN_REVIEWS_KEY, true);

        return $plan;
    }

    /**
     * @return array{
     *     featured: list<array<string, mixed>>,
     *     deals: list<array<string, mixed>>,
     *     hot: list<array<string, mixed>>
     * }
     */
    private function homepageShelfPlan(): array
    {
        $cached = RequestContext::get(self::HOMEPAGE_SHELF_PLAN_KEY);
        if (is_array($cached)
            && isset($cached['featured'], $cached['deals'], $cached['hot'])
            && is_array($cached['featured'])
            && is_array($cached['deals'])
            && is_array($cached['hot'])
        ) {
            return $cached;
        }

        $websiteId = max(0, (int)$this->currentScope()->websiteId);
        $hotCache = ObjectManager::getInstance(StorefrontScopeHotCache::class);
        /** @var array{featured?:list<int>,deals?:list<int>,hot?:list<int>}|mixed $idPlan */
        $idPlan = $hotCache->rememberPolicy(
            StorefrontCatalogCacheCoordinator::homepageShelfPlanPolicy(),
            StorefrontCatalogCacheCoordinator::homepageShelfPlanLogicalKey($websiteId),
            function (): array {
                // Cold path once per website: pick staggered product_ids.
                // Prefetch canonical summary so pools share one channel bag while selecting.
                $this->catalog->publishedOfferSummaries(48);
                $featuredPool = $this->buildFeaturedCandidateCards(16);
                $dealsPool = $this->buildDealCandidateCards(12);
                $hotPool = $this->bestSellerCards(16, false);
                $selected = HomepageShelfStagger::select(
                    $featuredPool,
                    $dealsPool,
                    $hotPool,
                    8,
                    4,
                    8,
                );

                return [
                    'featured' => $this->shelfProductIds($selected['featured'] ?? []),
                    'deals' => $this->shelfProductIds($selected['deals'] ?? []),
                    'hot' => $this->shelfProductIds($selected['hot'] ?? []),
                ];
            },
        );
        if (!is_array($idPlan)) {
            $idPlan = [];
        }
        // Per currency×lang: hydrate display cards from channel summaries (skeleton shared).
        $plan = [
            'featured' => $this->hydrateShelfCardsFromSummaries(
                is_array($idPlan['featured'] ?? null) ? $idPlan['featured'] : [],
            ),
            'deals' => $this->hydrateShelfDealCardsFromSummaries(
                is_array($idPlan['deals'] ?? null) ? $idPlan['deals'] : [],
            ),
            'hot' => $this->hydrateShelfHotCardsFromSummaries(
                is_array($idPlan['hot'] ?? null) ? $idPlan['hot'] : [],
            ),
        ];
        RequestContext::set(self::HOMEPAGE_SHELF_PLAN_KEY, $plan);

        return $plan;
    }

    /**
     * @param list<array<string, mixed>> $cards
     * @return list<int>
     */
    private function shelfProductIds(array $cards): array
    {
        $ids = [];
        $seen = [];
        foreach ($cards as $card) {
            $productId = max(0, (int)($card['product_id'] ?? $card['id'] ?? 0));
            if ($productId <= 0 || isset($seen[$productId])) {
                continue;
            }
            $seen[$productId] = true;
            $ids[] = $productId;
        }

        return $ids;
    }

    /**
     * @param list<int> $productIds
     * @return array<int, array<string, mixed>>
     */
    private function summaryOffersByProductId(): array
    {
        $byId = [];
        foreach ($this->catalog->publishedOfferSummaries(48) as $offer) {
            if (!is_array($offer)) {
                continue;
            }
            $productId = max(0, (int)($offer['product_id'] ?? 0));
            if ($productId <= 0 || isset($byId[$productId])) {
                continue;
            }
            $byId[$productId] = $offer;
        }

        return $byId;
    }

    /**
     * @param list<int> $productIds
     * @return list<array<string, mixed>>
     */
    private function hydrateShelfCardsFromSummaries(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $byId = $this->summaryOffersByProductId();
        $missing = [];
        foreach ($productIds as $productId) {
            $productId = max(0, (int)$productId);
            if ($productId > 0 && !isset($byId[$productId])) {
                $missing[] = $productId;
            }
        }
        if ($missing !== []) {
            foreach ($this->cardsByIds($missing, count($missing), false) as $card) {
                $productId = max(0, (int)($card['product_id'] ?? $card['id'] ?? 0));
                if ($productId > 0 && !isset($byId[$productId])) {
                    $byId[$productId] = [
                        'product_id' => $productId,
                        '_card' => $card,
                    ];
                }
            }
        }
        $cards = [];
        foreach ($productIds as $productId) {
            $productId = max(0, (int)$productId);
            if ($productId <= 0 || !isset($byId[$productId])) {
                continue;
            }
            $row = $byId[$productId];
            if (isset($row['_card']) && is_array($row['_card'])) {
                $card = $row['_card'];
            } else {
                if (!$this->isDisplayableShelfOffer($row)) {
                    continue;
                }
                $card = $this->mapOffer($row, count($cards));
            }
            if (!$this->isDisplayableShelfCard($card)) {
                continue;
            }
            $cards[] = $card;
        }

        return $cards;
    }

    /**
     * @param list<int> $productIds
     * @return list<array<string, mixed>>
     */
    private function hydrateShelfDealCardsFromSummaries(array $productIds): array
    {
        $cards = [];
        foreach ($this->hydrateShelfCardsFromSummaries($productIds) as $card) {
            $percent = HomepageShelfStagger::discountPercent($card);
            $card['discount_percent'] = (int)max(
                (int)round($percent),
                !empty($card['is_limited_deal']) ? (int)HomepageShelfStagger::MIN_DEAL_DISCOUNT_PERCENT : 0,
            );
            $card['is_sale'] = 1;
            $cards[] = $card;
        }

        return $cards;
    }

    /**
     * @param list<int> $productIds
     * @return list<array<string, mixed>>
     */
    private function hydrateShelfHotCardsFromSummaries(array $productIds): array
    {
        $ranked = [];
        foreach ($this->hydrateShelfCardsFromSummaries($productIds) as $index => $card) {
            $rank = $index + 1;
            $card['rank'] = $rank;
            $card['sales_count'] = max(
                20,
                (int)($card['review_count'] ?? 0) * 8 + ($rank * 37),
            );
            $ranked[] = $card;
        }

        return $ranked;
    }

    /**
     * Featured candidates: newer arrivals first, then general catalog fill (not pure sales rank).
     *
     * @return list<array<string, mixed>>
     */
    private function buildFeaturedCandidateCards(int $limit): array
    {
        $limit = max(8, min(48, $limit));
        // Fill margin only — catalog methods already skip non-displayable offers.
        $poolLimit = max($limit * 2, $limit);
        $selected = [];
        $seen = [];
        foreach ($this->newArrivalCards($poolLimit, 30, false) as $card) {
            if (!$this->isDisplayableShelfCard($card)) {
                continue;
            }
            $productId = max(0, (int)($card['product_id'] ?? $card['id'] ?? 0));
            if ($productId <= 0 || isset($seen[$productId])) {
                continue;
            }
            $seen[$productId] = true;
            $selected[] = $card;
            if (count($selected) >= $limit) {
                return $selected;
            }
        }
        foreach ($this->cards($poolLimit, false) as $card) {
            if (!$this->isDisplayableShelfCard($card)) {
                continue;
            }
            $productId = max(0, (int)($card['product_id'] ?? $card['id'] ?? 0));
            if ($productId <= 0 || isset($seen[$productId])) {
                continue;
            }
            $seen[$productId] = true;
            $selected[] = $card;
            if (count($selected) >= $limit) {
                break;
            }
        }

        return $selected;
    }

    /**
     * Deal candidates from published offers with real compare-at / campaign discount.
     *
     * @return list<array<string, mixed>>
     */
    private function buildDealCandidateCards(int $limit): array
    {
        $limit = max(4, min(96, $limit));
        $offers = $this->catalog->publishedOfferSummaries(max($limit * 2, $limit));
        usort(
            $offers,
            static fn(array $left, array $right): int => (int)($right['product_id'] ?? 0)
                <=> (int)($left['product_id'] ?? 0),
        );

        $cards = [];
        $seen = [];
        foreach ($offers as $offer) {
            if (!$this->isDisplayableShelfOffer($offer)) {
                continue;
            }
            $productId = max(0, (int)($offer['product_id'] ?? 0));
            if ($productId <= 0 || isset($seen[$productId])) {
                continue;
            }
            $card = $this->mapOffer($offer, count($cards));
            $percent = HomepageShelfStagger::discountPercent($card);
            $limited = trim((string)($card['campaign_label'] ?? '')) !== ''
                || !empty($offer['is_limited_deal'])
                || !empty($offer['limited_deal']);
            if ($percent < HomepageShelfStagger::MIN_DEAL_DISCOUNT_PERCENT && !$limited) {
                continue;
            }
            if ($limited && $percent < HomepageShelfStagger::MIN_DEAL_DISCOUNT_PERCENT) {
                $card['is_limited_deal'] = true;
            }
            $card['discount_percent'] = (int)max(
                (int)round($percent),
                $limited ? HomepageShelfStagger::MIN_DEAL_DISCOUNT_PERCENT : 0,
            );
            $card['is_sale'] = 1;
            $seen[$productId] = true;
            $cards[] = $card;
            if (count($cards) >= $limit) {
                break;
            }
        }

        // Reviews attach on the final shelf slice (homepage*Cards), not the candidate pool.
        return $cards;
    }

    /**
     * @return list<array{
     *     id:int,
     *     product_id:int,
     *     name:string,
     *     url:string,
     *     image:string,
     *     price:float,
     *     original_price:float,
     *     rating:float,
     *     review_count:int,
     *     global_offer_uuid:string,
     *     sellable:bool
     * }>
     */
    public function cards(int $limit = 8, bool $withReviews = true): array
    {
        $limit = max(1, min(24, $limit));
        // Cold path: candidate window tracks widget-configured limit (2× fill margin).
        // Do not floor at 24 on homepage — that forced every 4-card shelf to hydrate a full page.
        $fetchLimit = max($limit * 2, $limit);
        // Controllers publish unfiltered candidates before pagination. Reuse
        // those facts and defer media until the recommendation selection is final.
        $listingOffers = StorefrontPageContext::listingOffers();
        if ($listingOffers !== null) {
            // Listing reuse keeps a stable first-page window for filter-page recommendations.
            $fetchLimit = max($fetchLimit, 24);
            $offers = array_slice($listingOffers, 0, $fetchLimit);
        } elseif ($this->shouldUseListingProjection()) {
            $offers = $this->catalog->publishedOffers($fetchLimit, true);
        } else {
            $offers = $this->catalog->publishedOfferSummaries($fetchLimit);
        }
        usort(
            $offers,
            static fn(array $left, array $right): int => (int)($right['product_id'] ?? 0)
                <=> (int)($left['product_id'] ?? 0),
        );

        $selectedOffers = [];
        $seenProductIds = [];
        foreach ($offers as $offer) {
            if (!$this->isHanfuOffer($offer) || !$this->isDisplayableShelfOffer($offer)) {
                continue;
            }
            $productId = max(0, (int)($offer['product_id'] ?? 0));
            if ($productId <= 0 || isset($seenProductIds[$productId])) {
                continue;
            }
            $seenProductIds[$productId] = true;
            $selectedOffers[] = $offer;
            if (count($selectedOffers) >= $limit) {
                break;
            }
        }

        // Imported catalogs do not always use the optional HF-* SKU convention.
        // Preserve Hanfu-first ordering, then fill remaining slots from all
        // published offers so customer-facing collections never collapse empty.
        foreach ($offers as $offer) {
            if (count($selectedOffers) >= $limit) {
                break;
            }
            if (!$this->isDisplayableShelfOffer($offer)) {
                continue;
            }
            $fallbackProductId = max(0, (int)($offer['product_id'] ?? 0));
            if ($fallbackProductId <= 0 || isset($seenProductIds[$fallbackProductId])) {
                continue;
            }
            $seenProductIds[$fallbackProductId] = true;
            $selectedOffers[] = $offer;
        }

        if ($listingOffers !== null && $selectedOffers !== []) {
            $selectedOffers = $this->catalog->hydrateListingMedia($selectedOffers);
        }
        $cards = [];
        foreach ($selectedOffers as $offer) {
            $cards[] = $this->mapOffer($offer, count($cards));
        }

        return $withReviews ? $this->withReviewAggregates($cards) : $cards;
    }

    /**
     * Cards for an explicit product_id list (e.g. video-carousel related products).
     *
     * Preserves caller ID order, skips invalid/unpublished IDs, and does not apply
     * the HF-* preference used by recommendation pools — curated picks must not drop.
     *
     * @param list<int|string> $productIds
     * @return list<array{
     *     id:int,
     *     product_id:int,
     *     name:string,
     *     url:string,
     *     image:string,
     *     price:float,
     *     original_price:float,
     *     rating:float,
     *     review_count:int,
     *     global_offer_uuid:string,
     *     sellable:bool
     * }>
     */
    public function cardsByIds(array $productIds, int $limit = 12, bool $withReviews = true): array
    {
        if (!$this->isShardReadyForStorefront()) {
            return [];
        }
        $limit = max(1, min(24, $limit));
        $orderedIds = [];
        $seen = [];
        foreach ($productIds as $rawId) {
            $productId = max(0, (int)$rawId);
            if ($productId <= 0 || isset($seen[$productId])) {
                continue;
            }
            $seen[$productId] = true;
            $orderedIds[] = $productId;
            if (count($orderedIds) >= $limit) {
                break;
            }
        }
        if ($orderedIds === []) {
            return [];
        }

        $offers = $this->catalog->publishedOffersForProductIds(
            $orderedIds,
            max(count($orderedIds), $limit),
            false,
        );
        $offerByProductId = [];
        foreach ($offers as $offer) {
            $productId = max(0, (int)($offer['product_id'] ?? 0));
            if ($productId <= 0 || isset($offerByProductId[$productId])) {
                continue;
            }
            $offerByProductId[$productId] = $offer;
        }

        $cards = [];
        foreach ($orderedIds as $productId) {
            if (!isset($offerByProductId[$productId])) {
                continue;
            }
            // WO-BUILD-HOME-ZERO：点选 ID 列表同样禁零价/询价占位当可买卡（禁 $0.00）
            if (!$this->isDisplayableShelfOffer($offerByProductId[$productId])) {
                continue;
            }
            $cards[] = $this->mapOffer($offerByProductId[$productId], count($cards));
            if (count($cards) >= $limit) {
                break;
            }
        }

        return $withReviews ? $this->withReviewAggregates($cards) : $cards;
    }

    /**
     * Best-seller ranking cards for the storefront /best-sellers page.
     *
     * Uses published offer heat (rating × reviews) as a storefront ranking signal
     * until durable sales analytics are wired; ranks and sales_count are derived.
     *
     * @return list<array<string, mixed>>
     */
    public function bestSellerCards(int $limit = 24, bool $withReviews = true): array
    {
        $limit = max(1, min(48, $limit));
        // Prefer Hanfu-scoped widget cards; fall back to all published offers so the
        // dedicated /best-sellers page is not empty when HF-* SKUs are absent.
        $pool = $this->cards(max($limit * 2, $limit), false);
        if ($pool === []) {
            $offers = $this->catalog->publishedOfferSummaries(max($limit * 2, $limit));
            usort(
                $offers,
                static fn(array $left, array $right): int => (int)($right['product_id'] ?? 0)
                    <=> (int)($left['product_id'] ?? 0),
            );
            $seenProductIds = [];
            foreach ($offers as $offer) {
                $productId = max(0, (int)($offer['product_id'] ?? 0));
                if ($productId <= 0 || isset($seenProductIds[$productId])) {
                    continue;
                }
                // WO-BUILD-HOME-ZERO：热销回退池同样禁零价 Offer
                if (!$this->isDisplayableShelfOffer($offer)) {
                    continue;
                }
                $seenProductIds[$productId] = true;
                $pool[] = $this->mapOffer($offer, count($pool));
                if (count($pool) >= max($limit * 2, $limit)) {
                    break;
                }
            }
        }

        if ($withReviews) {
            $pool = $this->withReviewAggregates($pool);
        }
        $pool = array_values(array_filter(
            $pool,
            fn(array $card): bool => $this->isDisplayableShelfCard($card),
        ));

        usort(
            $pool,
            static function (array $left, array $right): int {
                $leftScore = ((float)($left['rating'] ?? 0.0) * 100.0)
                    + (float)($left['review_count'] ?? 0)
                    + ((int)($left['product_id'] ?? 0) % 17);
                $rightScore = ((float)($right['rating'] ?? 0.0) * 100.0)
                    + (float)($right['review_count'] ?? 0)
                    + ((int)($right['product_id'] ?? 0) % 17);

                return $rightScore <=> $leftScore;
            },
        );

        $ranked = [];
        foreach (array_slice($pool, 0, $limit) as $index => $card) {
            $rank = $index + 1;
            $card['rank'] = $rank;
            $card['sales_count'] = max(
                20,
                (int)($card['review_count'] ?? 0) * 8 + ($rank * 37),
            );
            $ranked[] = $card;
        }

        return $ranked;
    }

    /**
     * New-arrival cards ordered by product created_at within the given day window.
     *
     * @return list<array<string, mixed>>
     */
    public function newArrivalCards(int $limit = 8, int $days = 30, bool $withReviews = true): array
    {
        // Storefront read tolerance: 分片未就绪返回空列表，由控制器走空目录渲染，绝不抛 500。
        if (!$this->isShardReadyForStorefront()) {
            return [];
        }
        $limit = max(1, min(24, $limit));
        $days = max(1, min(365, $days));
        $cutoff = (new \DateTimeImmutable('today'))
            ->modify('-' . $days . ' days')
            ->format('Y-m-d H:i:s');
        $websiteId = max(0, (int)$this->currentScope()->websiteId);
        // Same request: shelf featured already built a larger base bag → slice + optional reviews.
        $requestFp = serialize([$websiteId, $days, $cutoff]);
        if (RequestContext::has(self::NEW_ARRIVAL_CARDS_REQUEST_KEY)) {
            $bag = RequestContext::get(self::NEW_ARRIVAL_CARDS_REQUEST_KEY);
            if (is_array($bag)
                && ($bag['fp'] ?? null) === $requestFp
                && is_array($bag['cards'] ?? null)
                && count($bag['cards']) >= $limit
            ) {
                /** @var list<array<string, mixed>> $bagCards */
                $bagCards = $bag['cards'];
                $sliced = array_slice($bagCards, 0, $limit);

                return $withReviews ? $this->withReviewAggregates($sliced) : $sliced;
            }
        }
        // Cold path: fetch canonical candidate page (64) so featured pool and widget share HotCache.
        $candidateLimit = max($limit * 2, $limit);
        $canonicalPage = StorefrontCatalogCacheCoordinator::CANONICAL_NEW_ARRIVAL_PAGE;
        if ($candidateLimit <= $canonicalPage) {
            $candidateLimit = $canonicalPage;
        }

        $hotCache = ObjectManager::getInstance(StorefrontScopeHotCache::class);
        $cards = [];
        $offset = 0;
        do {
            /** @var array<int, string> $createdAtByProductId */
            $createdAtByProductId = $hotCache->rememberPolicy(
                    StorefrontCatalogCacheCoordinator::newArrivalCandidatesPolicy(),
                    StorefrontCatalogCacheCoordinator::newArrivalCandidatesLogicalKey($websiteId, $cutoff, $candidateLimit, $offset),
                    fn(): array => $this->products->listRecentPublishedCreatedAt(
                        $websiteId,
                        $cutoff,
                        $candidateLimit,
                        $offset,
                    ),
                );

            if ($createdAtByProductId !== []) {
                $offers = $this->catalog->publishedOffersForProductIds(
                    \array_keys($createdAtByProductId),
                    \count($createdAtByProductId),
                    false,
                );
                $offerByProductId = [];
                foreach ($offers as $offer) {
                    if (!$this->isHanfuOffer($offer) || !$this->isDisplayableShelfOffer($offer)) {
                        continue;
                    }
                    $productId = (int)($offer['product_id'] ?? 0);
                    if ($productId > 0 && !isset($offerByProductId[$productId])) {
                        $offerByProductId[$productId] = $offer;
                    }
                }
                // New-arrivals: prefer HF-* then fill non-HF published offers (import SKUs).
                foreach ($offers as $offer) {
                    if (!$this->isDisplayableShelfOffer($offer)) {
                        continue;
                    }
                    $fallbackProductId = (int)($offer['product_id'] ?? 0);
                    if ($fallbackProductId > 0 && !isset($offerByProductId[$fallbackProductId])) {
                        $offerByProductId[$fallbackProductId] = $offer;
                    }
                }

                $index = count($cards);
                foreach (\array_keys($createdAtByProductId) as $productId) {
                    if (!isset($offerByProductId[$productId])) {
                        continue;
                    }
                    $card = $this->mapOffer($offerByProductId[$productId], $index);
                    $card['created_at'] = $createdAtByProductId[$productId];
                    $card['is_new'] = 1;
                    $cards[] = $card;
                    $index++;
                    if (\count($cards) >= $limit) {
                        break;
                    }
                }

                if (count($cards) >= $limit) {
                    return $this->finishNewArrivalCards($cards, $limit, $withReviews, $requestFp);
                }
            }
            $offset += count($createdAtByProductId);
        } while (count($createdAtByProductId) === $candidateLimit);

        if ($cards !== []) {
            return $this->finishNewArrivalCards($cards, $limit, $withReviews, $requestFp);
        }

        // Day-window empty or no sellable offers: stable catalog fallback for widgets/page.
        $fallback = [];
        foreach ($this->cards($limit, false) as $card) {
            $card['is_new'] = 1;
            $fallback[] = $card;
        }

        return $this->finishNewArrivalCards($fallback, $limit, $withReviews, $requestFp);
    }

    /**
     * @param list<array<string, mixed>> $cards
     * @return list<array<string, mixed>>
     */
    private function finishNewArrivalCards(array $cards, int $limit, bool $withReviews, string $requestFp): array
    {
        if ($cards !== []) {
            $existing = RequestContext::has(self::NEW_ARRIVAL_CARDS_REQUEST_KEY)
                ? RequestContext::get(self::NEW_ARRIVAL_CARDS_REQUEST_KEY)
                : null;
            $existingCount = (is_array($existing) && ($existing['fp'] ?? null) === $requestFp
                && is_array($existing['cards'] ?? null))
                ? count($existing['cards'])
                : 0;
            if ($existingCount < count($cards)) {
                RequestContext::set(self::NEW_ARRIVAL_CARDS_REQUEST_KEY, [
                    'fp' => $requestFp,
                    'cards' => $cards,
                ]);
            }
        }
        $sliced = array_slice($cards, 0, $limit);

        return $withReviews ? $this->withReviewAggregates($sliced) : $sliced;
    }

    /**
     * Related-product cards for PDP, excluding the current product.
     *
     * @return list<array{
     *     id:int,
     *     product_id:int,
     *     name:string,
     *     url:string,
     *     image:string,
     *     price:float,
     *     original_price:float,
     *     rating:float,
     *     review_count:int,
     *     global_offer_uuid:string,
     *     sellable:bool
     * }>
     */
    public function relatedCards(int $excludeProductId = 0, int $limit = 4): array
    {
        $limit = max(1, min(24, $limit));
        $excludeProductId = max(0, $excludeProductId);
        $offers = $this->catalog->publishedOfferSummaries(max($limit * 4, 16));
        usort(
            $offers,
            static fn(array $left, array $right): int => (int)($right['product_id'] ?? 0)
                <=> (int)($left['product_id'] ?? 0),
        );

        return $this->withReviewAggregates(
            $this->selectShelfCardsFromOffers($offers, $excludeProductId, $limit),
        );
    }

    /**
     * "You may like" PDP recommendations: prefer same-category companions, then related fill.
     *
     * @return list<array{
     *     id:int,
     *     product_id:int,
     *     name:string,
     *     url:string,
     *     image:string,
     *     price:float,
     *     original_price:float,
     *     rating:float,
     *     review_count:int,
     *     global_offer_uuid:string,
     *     sellable:bool
     * }>
     */
    public function youMayLikeCards(int $excludeProductId = 0, int $limit = 8): array
    {
        $limit = max(1, min(8, $limit));
        $excludeProductId = max(0, $excludeProductId);
        // Same-category companions only (one targeted batch). Do not call
        // publishedOfferSummaries() as a fill — that cold-builds the summary
        // catalog and reintroduces the PDP query storm.
        $companions = $this->sameCategoryCompanionOffers($excludeProductId, max($limit * 3, 12));
        $cards = $this->selectShelfCardsFromOffers($companions, $excludeProductId, $limit);

        return $this->withReviewAggregates($cards);
    }

    /**
     * Map published offers into shelf cards.
     * Related / you-may-like fill: preserve Hanfu-first ordering, then fill from
     * all published offers so PDP personalization never collapses empty when
     * the optional HF-* SKU convention is absent.
     *
     * @param list<array<string, mixed>> $offers
     * @param array<int, true> $seenProductIds
     * @return list<array<string, mixed>>
     */
    private function selectShelfCardsFromOffers(
        array $offers,
        int $excludeProductId,
        int $limit,
        array $seenProductIds = [],
    ): array {
        $limit = max(1, $limit);
        $cards = [];
        $seen = $seenProductIds;

        foreach ($offers as $offer) {
            if (!$this->isHanfuOffer($offer) || !$this->isDisplayableShelfOffer($offer)) {
                continue;
            }
            $productId = max(0, (int)($offer['product_id'] ?? 0));
            if ($productId <= 0 || isset($seen[$productId])) {
                continue;
            }
            if ($excludeProductId > 0 && $productId === $excludeProductId) {
                continue;
            }
            $seen[$productId] = true;
            $cards[] = $this->mapOffer($offer, count($cards));
            if (count($cards) >= $limit) {
                return $cards;
            }
        }

        foreach ($offers as $offer) {
            if (!$this->isDisplayableShelfOffer($offer)) {
                continue;
            }
            $productId = max(0, (int)($offer['product_id'] ?? 0));
            if ($productId <= 0 || isset($seen[$productId])) {
                continue;
            }
            if ($excludeProductId > 0 && $productId === $excludeProductId) {
                continue;
            }
            $seen[$productId] = true;
            $cards[] = $this->mapOffer($offer, count($cards));
            if (count($cards) >= $limit) {
                break;
            }
        }

        return $cards;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sameCategoryCompanionOffers(int $seedProductId, int $limit): array
    {
        $seedProductId = max(0, $seedProductId);
        $limit = max(1, min(48, $limit));
        if ($seedProductId <= 0) {
            return [];
        }

        try {
            // Website::ID_DEFAULT is 0 — a real storefront scope. Do not treat 0 as "missing".
            $websiteId = max(0, (int)RequestContext::getWelineWebsiteId());
            $scope = RequestContext::scopeIdentity();
            if ($websiteId === 0 && $scope instanceof ScopeIdentity && $scope->websiteId !== null) {
                $websiteId = max(0, (int)$scope->websiteId);
            }

            /** @var \Weline\Product\Repository\CategoryLinkRepository $links */
            $links = ObjectManager::getInstance(\Weline\Product\Repository\CategoryLinkRepository::class);
            $categoryIds = [];
            foreach ($links->listByProductIdsAnyStore($websiteId, [$seedProductId]) as $row) {
                $categoryId = max(0, (int)($row['category_id'] ?? 0));
                if ($categoryId > 0) {
                    $categoryIds[$categoryId] = $categoryId;
                }
            }
            if ($categoryIds === []) {
                return [];
            }

            $companionIds = [];
            foreach ($links->listByCategoryIdsAnyStore($websiteId, array_values($categoryIds)) as $row) {
                $productId = max(0, (int)($row['product_id'] ?? 0));
                if ($productId <= 0 || $productId === $seedProductId) {
                    continue;
                }
                $companionIds[$productId] = $productId;
                if (count($companionIds) >= $limit) {
                    break;
                }
            }
            if ($companionIds === []) {
                return [];
            }

            $offers = [];
            $seen = [];
            foreach ($this->catalog->publishedOffersForProductIds(array_values($companionIds), max($limit * 2, 16), false) as $offer) {
                $productId = max(0, (int)($offer['product_id'] ?? 0));
                if ($productId <= 0 || isset($seen[$productId]) || $productId === $seedProductId) {
                    continue;
                }
                $seen[$productId] = true;
                $offers[] = $offer;
                if (count($offers) >= $limit) {
                    break;
                }
            }

            return $offers;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Frequently-bought-together bundle: seed product first, then companions.
     *
     * @return list<array<string, mixed>>
     */
    public function bundleCards(int $seedProductId = 0, int $companionLimit = 3): array
    {
        $seedProductId = max(0, $seedProductId);
        // Cross-sell shelf freeze: total cards ≤4 (seed + companions).
        $companionLimit = max(1, min(3, $companionLimit));
        $companionOffers = $seedProductId > 0
            ? $this->sameCategoryCompanionOffers($seedProductId, max($companionLimit * 3, 12))
            : [];
        $companions = $this->selectShelfCardsFromOffers($companionOffers, $seedProductId, $companionLimit);

        $seed = null;
        if ($seedProductId > 0) {
            // Prefer PDP seed from RequestContext / Context (WS4) — avoid re-query publishedOffers.
            $contextOffer = StorefrontOfferResolver::currentOffer();
            if ((int)($contextOffer['product_id'] ?? 0) === $seedProductId) {
                $seed = $this->mapOffer($contextOffer, 0);
            } else {
                foreach ($this->catalog->publishedOffersForProductIds([$seedProductId], 4, false) as $offer) {
                    if ((int)($offer['product_id'] ?? 0) !== $seedProductId) {
                        continue;
                    }
                    $seed = $this->mapOffer($offer, 0);
                    break;
                }
            }
        }

        $bundle = [];
        if (is_array($seed)) {
            $seed['is_seed'] = true;
            $seed['selected'] = true;
            $bundle[] = $seed;
        }
        foreach ($companions as $companion) {
            $companion['is_seed'] = false;
            $companion['selected'] = true;
            $bundle[] = $companion;
            if (count($bundle) >= 4) {
                break;
            }
        }

        return $this->withReviewAggregates($bundle);
    }



    /**
     * @param array<string, mixed> $offer
     * @return array{
     *     id:int,
     *     product_id:int,
     *     name:string,
     *     url:string,
     *     image:string,
     *     price:float,
     *     original_price:float,
     *     rating:float,
     *     review_count:int,
     *     global_offer_uuid:string,
     *     sellable:bool
     * }
     */
    private function mapOffer(array $offer, int $index): array
    {
        $productId = max(0, (int)($offer['product_id'] ?? 0));
        $slug = strtolower(trim((string)($offer['slug'] ?? '')));
        $name = trim((string)($offer['name'] ?? ''));
        $priceMinor = max(0, (int)($offer['unit_price_minor'] ?? 0));
        $price = round($priceMinor / 100, 2);
        $catalogMinor = max(0, (int)($offer['catalog_price_minor'] ?? 0));
        $compareAtMinor = max(0, (int)($offer['compare_at_minor'] ?? 0));
        $originalMinor = max($catalogMinor, $compareAtMinor);
        if ($originalMinor <= $priceMinor) {
            $originalMinor = 0;
        }
        $originalPrice = $originalMinor > 0 ? round($originalMinor / 100, 2) : 0.0;
        $hasDeal = !empty($offer['has_deal']) || ($originalMinor > $priceMinor && $priceMinor > 0);
        $currency = trim((string)($offer['currency'] ?? 'CNY'));
        if ($currency === '') {
            $currency = 'CNY';
        }
        $campaignLabel = trim((string)($offer['campaign_label'] ?? ''));
        $campaignUrl = trim((string)($offer['campaign_url'] ?? ''));
        $image = trim((string)($offer['image'] ?? ''));
        if ($image === '' && isset($offer['images']) && is_array($offer['images'])) {
            foreach ($offer['images'] as $candidate) {
                $candidate = trim((string)$candidate);
                if ($candidate !== '') {
                    $image = $candidate;
                    break;
                }
            }
        }
        $resolved = StorefrontImagePlaceholder::resolve($image, $index);
        $image = $resolved['src'];
        $fallback = $resolved['fallback'];

        // Website mount + locale/currency via Url helper — never splice getPrefix alone
        // (that omits /daocharms-style mounts and yields /product/{slug} on multi-site hosts).
        $productPath = $slug !== '' ? 'product/' . $slug : 'product/' . $productId;
        $route = ProductCardRenderer::buildStorefrontCardHref($productPath);

        $quoteOnly = !empty($offer['quote_only']) || $priceMinor <= 0;
        $sellable = !empty($offer['sellable'])
            && empty($offer['currency_unavailable'])
            && !$quoteOnly
            && $priceMinor > 0;

        // 客户端水合卡（you-may-like/recently-viewed）唯一价格权威：与 SSR
        // product-card.phtml / ProductCardRenderer::normalizeProduct 同走
        // CurrencySymbol::formatAmount，禁前端自建符号表；无价/询价给空串
        $formattedPrice = '';
        if (!$quoteOnly && empty($offer['currency_unavailable']) && $price > 0) {
            $formattedPrice = CurrencySymbol::formatAmount($price, $currency);
        }

        return [
            'id' => $productId,
            'product_id' => $productId,
            'card_index' => max(0, $index),
            'name' => $name !== '' ? $name : (string)($offer['sku'] ?? ''),
            'slug' => $slug,
            'url' => $route,
            'image' => $image,
            'image_fallback' => $fallback,
            'price' => $price,
            'original_price' => $originalPrice,
            'currency' => $currency,
            'formatted_price' => $formattedPrice,
            'sku' => trim((string)($offer['sku'] ?? '')),
            'has_deal' => $hasDeal,
            'campaign_label' => $campaignLabel,
            'campaign_url' => $campaignUrl,
            'rating' => 0.0,
            'review_count' => 0,
            'global_offer_uuid' => trim((string)($offer['global_offer_uuid'] ?? '')),
            'sellable' => $sellable,
            'currency_unavailable' => !empty($offer['currency_unavailable']),
            'quote_only' => $quoteOnly,
        ];
    }

    /**
     * Fill card rating/review_count from approved Review aggregates (no fake placeholders).
     *
     * @param list<array<string, mixed>> $cards
     * @return list<array<string, mixed>>
     */
    private function withReviewAggregates(array $cards): array
    {
        if ($cards === [] || !interface_exists(ReviewSeoFactsInterface::class)) {
            return $cards;
        }

        $uuids = [];
        foreach ($cards as $card) {
            $uuid = trim((string)($card['global_offer_uuid'] ?? ''));
            if ($uuid !== '') {
                $uuids[$uuid] = true;
            }
        }
        if ($uuids === []) {
            return $cards;
        }

        try {
            $reviews = ObjectManager::getInstance(ReviewSeoFactsInterface::class);
            if (!method_exists($reviews, 'aggregatesForExternalUuids')) {
                return $cards;
            }
            /** @var array<string, array{review_count?:int, average_rating?:float}> $aggregates */
            $aggregates = $reviews->aggregatesForExternalUuids('product', array_keys($uuids));
        } catch (\Throwable) {
            return $cards;
        }

        foreach ($cards as &$card) {
            $uuid = trim((string)($card['global_offer_uuid'] ?? ''));
            if ($uuid === '' || !isset($aggregates[$uuid]) || !is_array($aggregates[$uuid])) {
                $card['rating'] = 0.0;
                $card['review_count'] = 0;
                continue;
            }
            $count = max(0, (int)($aggregates[$uuid]['review_count'] ?? 0));
            $rating = $count > 0 ? max(0.0, (float)($aggregates[$uuid]['average_rating'] ?? 0)) : 0.0;
            $card['rating'] = $rating;
            $card['review_count'] = $count;
        }
        unset($card);

        return $cards;
    }

    /** @param array<string, mixed> $offer */
    private function isHanfuOffer(array $offer): bool
    {
        return str_starts_with(
            strtoupper(trim((string)($offer['sku'] ?? ''))),
            self::HANFU_SKU_PREFIX,
        );
    }

    /**
     * WO-BUILD-OPS-02-HOME / WO-BUILD-HOME-ZERO：店面货架只收真实可展示非零价 Offer（禁 $0.00 / 询价占位当精选）。
     *
     * @param array<string, mixed> $offer
     */
    private function isDisplayableShelfOffer(array $offer): bool
    {
        if (!empty($offer['currency_unavailable']) || !empty($offer['quote_only'])) {
            return false;
        }

        return max(0, (int)($offer['unit_price_minor'] ?? 0)) > 0;
    }

    /**
     * @param array<string, mixed> $card
     */
    private function isDisplayableShelfCard(array $card): bool
    {
        if (!empty($card['currency_unavailable']) || !empty($card['quote_only'])) {
            return false;
        }

        return (float)($card['price'] ?? 0) > 0.0;
    }

    /**
     * 前台只读分片就绪判定：测试桩未注入 provisioner 时保持原行为；生产由容器注入后按真实分片状态短路。
     */
    private function isShardReadyForStorefront(): bool
    {
        if (!isset($this->provisioner) || $this->provisioner === null) {
            return true;
        }
        $websiteId = max(0, (int)$this->currentScope()->websiteId);
        return $this->provisioner->isReady($websiteId);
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

    private function shouldUseListingProjection(): bool
    {
        if (!Context::hasCurrent()) {
            return false;
        }

        $query = Context::getCurrent()?->get('input.query', []);
        if (!is_array($query)) {
            return false;
        }

        foreach ($query as $key => $value) {
            $key = strtolower(trim((string)$key));
            if (!str_starts_with($key, 'af_')) {
                continue;
            }
            if (is_array($value)) {
                $value = reset($value);
            }
            if (trim((string)$value) !== '') {
                return true;
            }
        }

        return false;
    }

}
