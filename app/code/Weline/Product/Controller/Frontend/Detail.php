<?php

declare(strict_types=1);

namespace Weline\Product\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Context;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Product\Helper\StorefrontCampaignEntry;
use Weline\Product\Helper\StorefrontOfferResolver;
use Weline\Product\Helper\StorefrontPageAssignBag;
use Weline\Product\Helper\StorefrontPdpBuyBoxBag;
use Weline\Product\Repository\CategoryLinkRepository;
use Weline\Product\Service\ProductStorefrontBreadcrumbBuilder;
use Weline\Product\Service\StorefrontCatalogViewService;
use Weline\Product\Service\StorefrontPdpShelfDeferral;
use Weline\Product\Service\StorefrontPdpVariantShell;
use Weline\Theme\Model\ThemeVirtualLayout;
use Weline\Theme\Service\ProductLayoutCacheBustService;
use Weline\Theme\Service\ProductLayoutResolveService;

/**
 * 商品详情（店面）。
 *
 * Path-only public entry: `/product/{slug}` only. Query never selects the SSR buy-box.
 *
 * @Extra type=fpc enabled=true ttl=31536000 namespaces=website/default/catalog public_path_patterns=/product/*,/catalog/product/*
 */
final class Detail extends FrontendController
{
    public function __construct(
        private readonly StorefrontCatalogViewService $catalog,
        private readonly StorefrontPdpVariantShell $variantShell,
        private readonly EventsManager $events,
        private readonly ProductStorefrontBreadcrumbBuilder $breadcrumbs,
    ) {
    }

    public function index(): string
    {
        $slug = \Weline\Product\Http\ProductRouteIdentity::slug($this->request);
        $productId = \Weline\Product\Http\ProductRouteIdentity::productId($this->request);

        $offers = $this->resolvePublishedOffers($slug, $productId);

        if ($offers === []) {
            // 瞬时读空 / 作用域漂移不得判死成 404：已发布商品返可重试的 503。
            return $this->renderUnavailableProduct(
                $slug,
                $productId,
                $this->isTransientEmptyForPublishedProduct($slug),
            );
        }

        $canonicalSlug = strtolower(trim((string)($offers[0]['slug'] ?? '')));
        $productIdForLabels = max(
            0,
            (int)($offers[0]['product_id'] ?? $productId),
        );
        // id/slug 解析一次后写回请求上下文；后续只读 Context / Request，不再拆地址。
        $this->carryResolvedIdentity($productIdForLabels, $canonicalSlug !== '' ? $canonicalSlug : $slug);
        if ($slug === '' && $canonicalSlug !== '') {
            // Legacy id URL → permanent bare slug; strip offer/axis/campaign query.
            $this->request->getResponse()->redirect(
                $this->getUrl('product/' . $canonicalSlug),
                301,
            );
            return '';
        }
        // Non-SEO offer UUID entry on an otherwise valid slug → bare path.
        if ($canonicalSlug !== ''
            && trim((string)$this->request->getParam('offer', '')) !== ''
        ) {
            $this->request->getResponse()->redirect(
                $this->getUrl('product/' . $canonicalSlug),
                301,
            );
            return '';
        }

        $shell = $this->variantShell->buildNeutral($offers);
        $displayOffer = $this->applyCampaignEntryPricing($shell['display_offer']);
        $selectedOffer = $shell['selected_offer'];
        $selectedOfferUuid = $shell['selected_offer_uuid'];
        $variantCatalog = $shell['variant_catalog'];

        $name = trim((string)($displayOffer['name'] ?? ''));

        $this->layoutType = 'product';
        $this->request->setGet('page_type', 'product');
        $productIdForLayout = max(0, (int)($displayOffer['product_id'] ?? 0));
        $layoutResolution = $this->resolveProductLayoutOption($productIdForLayout, $displayOffer);
        $layoutOption = (string)($layoutResolution['layout_option'] ?? 'default');
        if ($layoutOption === '') {
            $layoutOption = 'default';
        }
        $this->layoutType = 'product.' . $layoutOption;
        $this->request->setGet('layout_type', 'product');
        $this->request->setGet('layout_option', $layoutOption);
        $this->request->setGet('theme_layout_option', $layoutOption);
        if ((int)($layoutResolution['schedule_id'] ?? 0) > 0) {
            $this->request->setGet('theme_layout_schedule_id', (string)(int)$layoutResolution['schedule_id']);
        }
        $resolvedTargetType = (string)($layoutResolution['target_type'] ?? '');
        $resolvedTargetId = (int)($layoutResolution['target_id'] ?? 0);
        if ($resolvedTargetType !== '' && $resolvedTargetType !== ThemeVirtualLayout::TARGET_GLOBAL && $resolvedTargetId > 0) {
            $this->request->setGet('theme_layout_target_type', $resolvedTargetType);
            $this->request->setGet('theme_layout_target_id', (string)$resolvedTargetId);
            $this->request->setGet('theme_layout_source_target_type', $resolvedTargetType);
            $this->request->setGet('theme_layout_source_target_id', (string)$resolvedTargetId);
        }
        $this->assign('product_layout_resolution', $layoutResolution);
        $this->request->setGet('theme_page_title', $name !== '' ? $name : (string)__('商品详情'));
        $seoTitle = trim((string)($displayOffer['meta_name'] ?? '')) ?: ($name !== '' ? $name : (string)__('商品详情'));
        $seoDescription = trim((string)($displayOffer['meta_description'] ?? ''));
        if ($seoDescription === '') {
            $seoDescription = trim((string)($displayOffer['short_description'] ?? $displayOffer['description'] ?? ''));
        }
        $seoDescription = $this->ensureSeoDescriptionLength(
            $seoDescription,
            $seoTitle,
            trim((string)($displayOffer['brand'] ?? $displayOffer['brand_name'] ?? '')),
        );
        $seoKeywords = trim((string)($displayOffer['meta_keywords'] ?? ''));
        $seoImage = trim((string)($displayOffer['image'] ?? ''));

        $this->assign('page_title', $name !== '' ? $name : __('商品详情'));
        // Head rendering uses a separate template instance. Keep the body-local product
        // assignment, and publish the same EAV projection through the shared SEO profile.
        $seoProduct = $displayOffer;
        $seoProduct['storefront_offers'] = $offers;

        $productIdForCrumbs = max(0, (int)($displayOffer['product_id'] ?? $productIdForLabels));
        $websiteIdForCrumbs = max(0, (int)($displayOffer['website_id'] ?? $this->request->getParam('website_id', 0)));
        // Prefer the live request URL (currency/locale already applied by the router) so SEO
        // canonical/hreflang match the path the shopper is on — including non-default currencies
        // that getUrl() may omit when framework fallback currency equals the active code.
        $canonicalUrl = '';
        try {
            $canonicalUrl = $this->pathOnlyUrl(
                (string)$this->request->getUrlBuilder()->getCurrentUrl([], true),
            );
        } catch (\Throwable) {
            $canonicalUrl = '';
        }
        if ($canonicalUrl === '') {
            try {
                $canonicalUrl = $this->getUrl(
                    'product/' . ($canonicalSlug !== '' ? $canonicalSlug : (string)$productIdForCrumbs)
                );
            } catch (\Throwable) {
                $canonicalUrl = '';
            }
        }
        $preferredCategoryId = max(0, (int)$this->request->getParam('category_id', 0));
        $crumbBundle = $this->breadcrumbs->build(
            $websiteIdForCrumbs,
            $productIdForCrumbs,
            $seoProduct,
            $name !== '' ? $name : $seoTitle,
            $canonicalUrl,
            $preferredCategoryId,
            (string)\Weline\Framework\Env\WelineEnv::serverOrGlobal('HTTP_REFERER', ''),
        );
        $visibleCrumbs = $this->breadcrumbs->toVisibleItems($crumbBundle['primary']);
        ProductStorefrontBreadcrumbBuilder::remember($crumbBundle);

        $this->assign('product', $seoProduct);
        $this->assign('storefront_product_breadcrumbs', $crumbBundle['primary']);
        $this->assign('storefront_product_breadcrumb_trails', $crumbBundle['primary'] !== [] ? [$crumbBundle['primary']] : []);
        $this->assign('items', $visibleCrumbs);
        $seoProfile = [
            'page_type' => 'product',
            'title' => $seoTitle,
            'description' => $seoDescription,
            'keywords' => $seoKeywords,
            'image' => $seoImage,
            'product' => $seoProduct,
            'breadcrumbs' => $crumbBundle['primary'],
            'breadcrumb_trails' => $crumbBundle['primary'] !== [] ? [$crumbBundle['primary']] : [],
        ];
        if ($canonicalUrl !== '') {
            $seoProfile['canonical_url'] = $canonicalUrl;
            $seoProfile['canonical'] = $canonicalUrl;
        }
        $this->assign('seo', $seoProfile);
        if (class_exists(\Weline\Seo\Service\Head\SeoPageProfileBag::class)) {
            \Weline\Seo\Service\Head\SeoPageProfileBag::publish($seoProfile);
        }
        $this->assign('meta_title', $seoTitle);
        $this->assign('meta_description', $seoDescription);
        $this->assign('meta_keywords', $seoKeywords);
        $this->assign('storefront_offer', $displayOffer);
        $this->assign('storefront_offers', $offers);
        StorefrontOfferResolver::rememberResolvedOffer($displayOffer);
        // WS4 cold path: defer companion/recently-viewed SSR card assembly; hydrate via BinQuery.
        StorefrontPdpShelfDeferral::enableForRequest();
        $this->carryResolvedIdentity(
            max(0, (int)($displayOffer['product_id'] ?? $productIdForLabels)),
            $canonicalSlug !== '' ? $canonicalSlug : $slug,
        );
        unset($selectedOffer);
        $this->assign('selected_offer_uuid', $selectedOfferUuid);
        $this->assign('variant_catalog', $variantCatalog);
        // Page facts survive widget Template::unsetData(); offer seed stays on OfferResolver.
        StorefrontPageAssignBag::replace([
            'storefront_offers' => $offers,
            'selected_offer_uuid' => $selectedOfferUuid,
            'variant_catalog' => $variantCatalog,
            'page_title' => $seoTitle,
        ]);
        // Buy-box nested slots + product-info parent: one request bag, slots read-only.
        StorefrontPdpBuyBoxBag::fillFromDisplayOffer($displayOffer);

        $productIdForView = max(0, (int)($displayOffer['product_id'] ?? 0));
        if ($productIdForView > 0) {
            $viewedEvent = ['product_id' => $productIdForView];
            $this->events->dispatch('Weline_Product::product_viewed', $viewedEvent);
        }

        // product.default layout embeds product-info; Theme skips controller content include.
        // product.custom / festival may echo meta.content — then detail.phtml (product-info shim) runs.
        $html = (string)$this->fetch('Weline_Product::templates/frontend/catalog/detail.phtml');
        return $html;
    }

    private function ensureSeoDescriptionLength(string $description, string $title, string $brand): string
    {
        $description = trim(preg_replace('/\s+/u', ' ', strip_tags($description)) ?? $description);
        $length = mb_strlen($description);
        if ($length >= 80 && $length <= 170) {
            return $description;
        }
        if ($description === '') {
            $label = $title !== '' ? $title : (string)__('在售商品');
            $prefix = $brand !== '' ? ($brand . (string)__('正品：')) : '';
            $description = $prefix . $label . (string)__('。查看颜色与尺码、实拍图片、库存与发货说明，便于日常与礼仪场景选购。');
        }
        if (mb_strlen($description) < 80) {
            $suffixOptions = [
                (string)__('适合日常穿着、节日出行与礼仪场合选购参考。'),
                (string)__('支持颜色与尺码选择，提供实拍图、库存与发货信息，适合日常穿着与礼仪场合。'),
            ];
            foreach ($suffixOptions as $suffix) {
                if (mb_strlen($description) >= 80) {
                    break;
                }
                if (str_contains($description, $suffix)) {
                    continue;
                }
                $description = rtrim($description, "。.;； ") . '。' . $suffix;
            }
            if (mb_strlen($description) < 80) {
                $description .= (string)__('欢迎对比款式与面料后再下单。');
            }
        }
        if (mb_strlen($description) > 170) {
            $description = rtrim(mb_substr($description, 0, 167)) . '…';
        }

        return $description;
    }

    /**
     * Prefer the campaign carried from an activity shelf when the SKU is eligible.
     *
     * @param array<string, mixed> $offer
     * @return array<string, mixed>
     */
    private function applyCampaignEntryPricing(array $offer): array
    {
        $themeId = StorefrontCampaignEntry::preferredThemeIdFromParams($this->request->getParams());
        if ($themeId <= 0) {
            return $offer;
        }

        $productId = max(0, (int)($offer['product_id'] ?? 0));
        $catalogMinor = max(0, (int)($offer['catalog_price_minor'] ?? $offer['unit_price_minor'] ?? 0));
        $currency = strtoupper(trim((string)($offer['currency'] ?? 'CNY'))) ?: 'CNY';
        if ($productId <= 0 || $catalogMinor <= 0) {
            return $offer;
        }

        try {
            $assembler = ObjectManager::getInstance(
                \Weline\Product\Api\StorefrontOfferPriceAssemblerInterface::class,
            );
            if (!$assembler instanceof \Weline\Product\Api\StorefrontOfferPriceAssemblerInterface) {
                $assembler = ObjectManager::getInstance(
                    \Weline\Product\Service\Storefront\StorefrontOfferPriceAssembler::class,
                );
            }
            if (!$assembler instanceof \Weline\Product\Api\StorefrontOfferPriceAssemblerInterface) {
                return $offer;
            }
            $view = $assembler->assemble(new \Weline\Product\Api\Data\StorefrontPriceContext(
                productId: $productId,
                catalogPriceMinor: $catalogMinor,
                currency: $currency,
                selection: ['promotion_theme_id' => $themeId],
            ));
            $offer['unit_price_minor'] = max(0, $view->finalPriceMinor);
            $offer['compare_at_minor'] = max(0, $view->compareAtMinor);
            $offer['has_deal'] = $view->hasDeal;
            $offer['campaign_label'] = $view->campaignLabel();
            $offer['campaign_url'] = $view->campaignUrl();
            $offer['eligible_campaigns'] = $view->eligibleCampaigns;
            $primary = $view->appliedAdjustments[0] ?? null;
            if ($primary instanceof \Weline\Product\Api\Data\StorefrontPriceAdjustment) {
                $offer['deal_discount_type'] = $primary->type;
                $offer['deal_discount_value'] = $primary->value;
            }
            $appliedThemeId = 0;
            foreach ($view->eligibleCampaigns as $choice) {
                if (!is_array($choice)) {
                    continue;
                }
                if ((int)($choice['theme_id'] ?? 0) === $themeId) {
                    $appliedThemeId = $themeId;
                    break;
                }
            }
            if ($appliedThemeId <= 0 && $primary instanceof \Weline\Product\Api\Data\StorefrontPriceAdjustment) {
                $appliedThemeId = max(0, (int)$primary->sourceId);
            }
            if ($appliedThemeId > 0) {
                $offer['promotion_theme_id'] = $appliedThemeId;
            }
        } catch (\Throwable) {
            // Keep catalog default pricing when Assembler is unavailable.
        }

        return $offer;
    }

    /**
     * 取已发布 offer；空结果做一次有界重试，吸收投影/作用域在切换瞬间的空读。
     *
     * @return list<array<string, mixed>>
     */
    private function resolvePublishedOffers(string $slug, int $productId): array
    {
        $load = function () use ($slug, $productId): array {
            if ($slug !== '') {
                return $this->catalog->publishedOffersBySlug($slug);
            }
            if ($productId > 0) {
                return $this->catalog->publishedOffersForProduct($productId);
            }

            return [];
        };

        $offers = $load();
        if ($offers !== []) {
            return $offers;
        }
        \Weline\Framework\Runtime\SchedulerSystem::usleep(80000);

        return $load();
    }

    /** 空结果是否属于「商品已发布、只是这次读空了」。 */
    private function isTransientEmptyForPublishedProduct(string $slug): bool
    {
        if ($slug === '') {
            return false;
        }
        try {
            return $this->catalog->resolvePublishedProductIdBySlug($slug) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Missing / unpublished product: stay on /product/{slug} with an inline notice.
     * Do not 301 back to /products/ (shopper sees a “refresh”); never long-TTL FPC this body.
     *
     * $transient=true（商品已发布但本次投影读空）→ 503 + Retry-After，绝不落成 404。
     */
    private function renderUnavailableProduct(string $slug, int $productId, bool $transient = false): string
    {
        $statusCode = $transient ? 503 : 404;
        $response = $this->request->getResponse();
        if (method_exists($response, 'setCode')) {
            $response->setCode($statusCode);
        } else {
            $response->setHttpResponseCode($statusCode);
        }
        if ($transient) {
            $response->setHeader('Retry-After', '2');
            $response->setHeader('X-Robots-Tag', 'noindex, follow');
        }
        $response->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate');

        $productsUrl = '';
        try {
            $productsUrl = (string)$this->getUrl('products');
        } catch (\Throwable) {
            $productsUrl = '/products';
        }
        if ($productsUrl === '') {
            $productsUrl = '/products';
        }

        $title = $transient
            ? (string)__('商品信息正在刷新，请稍后重试。')
            : (string)__('商品不存在或当前不可用。');
        $this->layoutType = 'not_found';
        $this->request->setGet('page_type', 'not_found');
        $this->request->setGet('theme_page_title', $title);
        $this->carryResolvedIdentity($productId, $slug);

        $this->assign('meta', [
            'statusCode' => $statusCode,
            'title' => $title,
            'pageTitle' => $title,
            'pageLead' => $transient
                ? (string)__('该商品的展示数据正在更新，稍后自动可用。')
                : (string)__('您访问的商品链接可能已失效，或该商品当前不可购买。'),
            'pageHint' => $transient
                ? (string)__('请稍后刷新本页；若持续出现，请返回全部商品继续选购。')
                : (string)__('请返回全部商品继续选购，或检查链接是否正确。'),
            'homeHref' => $productsUrl,
            'productsHref' => $productsUrl,
            'requestedSlug' => $slug,
        ]);
        $this->assign('page_title', $title);
        $this->assign('seo', [
            'page_type' => 'not_found',
            'title' => ($transient ? '503 · ' : '404 · ') . $title,
            'robots' => 'noindex,nofollow',
        ]);

        return (string)$this->fetch('Weline_Product::templates/frontend/catalog/unavailable.phtml');
    }

    private function carryResolvedIdentity(int $productId, string $slug): void
    {
        $productId = max(0, $productId);
        $slug = strtolower(trim($slug));
        if ($productId > 0) {
            $this->request->setGet('id', $productId);
            Context::current()->set('input.query.id', $productId);
        }
        if ($slug !== '') {
            $this->request->setGet('slug', $slug);
            Context::current()->set('input.query.slug', $slug);
        }
    }

    private function pathOnlyUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return strtok($url, '?') ?: $url;
        }
        $rebuilt = '';
        if (isset($parts['scheme'], $parts['host'])) {
            $rebuilt .= $parts['scheme'] . '://' . $parts['host'];
            if (isset($parts['port'])) {
                $rebuilt .= ':' . $parts['port'];
            }
        }
        $rebuilt .= (string)($parts['path'] ?? '');
        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            $rebuilt .= '#' . $parts['fragment'];
        }

        return $rebuilt;
    }

    /**
     * @param array<string,mixed> $displayOffer
     * @return array<string,mixed>
     */
    private function resolveProductLayoutOption(int $productId, array $displayOffer): array
    {
        if ($productId <= 0 || !class_exists(ProductLayoutResolveService::class)) {
            return [
                'layout_option' => 'default',
                'source' => 'file',
                'schedule_id' => 0,
                'target_type' => ThemeVirtualLayout::TARGET_GLOBAL,
                'target_id' => 0,
                'fallback_chain' => ['file:default'],
            ];
        }
        $categoryIds = $this->categoryIdsForProduct($productId, $displayOffer);
        /** @var ProductLayoutResolveService $resolver */
        $resolver = ObjectManager::getInstance(ProductLayoutResolveService::class);
        $resolved = $resolver->resolveForProduct(
            $productId,
            $categoryIds,
            null,
            null,
            null,
            max(0, (int)($displayOffer['website_id'] ?? $this->request->getParam('website_id', 0))),
        );
        if (class_exists(ProductLayoutCacheBustService::class)) {
            ObjectManager::getInstance(ProductLayoutCacheBustService::class)
                ->bustIfScheduleMembershipChanged($productId, (int)($resolved['schedule_id'] ?? 0));
        }

        return $resolved;
    }

    /**
     * @param array<string,mixed> $displayOffer
     * @return list<int>
     */
    private function categoryIdsForProduct(int $productId, array $displayOffer): array
    {
        $ids = [];
        foreach (['category_id', 'primary_category_id', 'main_category_id'] as $key) {
            $id = (int)($displayOffer[$key] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $pathCategory = max(0, (int)$this->request->getParam('category_id', 0));
        if ($pathCategory > 0) {
            $ids = [$pathCategory => $pathCategory] + $ids;
        }
        if (!class_exists(CategoryLinkRepository::class)) {
            return array_values($ids);
        }
        try {
            $websiteId = max(0, (int)($displayOffer['website_id'] ?? $this->request->getParam('website_id', 0)));
            /** @var CategoryLinkRepository $links */
            $links = ObjectManager::getInstance(CategoryLinkRepository::class);
            foreach ($links->listByProductIds($websiteId, [$productId], [0]) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $categoryId = (int)($row['category_id'] ?? 0);
                $selected = (int)($row['selected'] ?? 1);
                if ($categoryId > 0 && $selected === 1) {
                    $ids[$categoryId] = $categoryId;
                }
            }
        } catch (\Throwable) {
        }

        return array_values($ids);
    }
}
