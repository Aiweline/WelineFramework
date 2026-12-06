<?php

declare(strict_types=1);

namespace Weline\Product\Service;


use Weline\Framework\Env\WelineEnv;
use Weline\Framework\App\State;
use Weline\Product\Model\Category\LocalDescription;
use Weline\Product\Model\CategoryAttributeEntity;
use Weline\Product\Model\Shard\AttributeValue;
use Weline\Product\Repository\AttributeValueRepository;

/**
 * Single write path for category EAV values on the Product shard (S1).
 */
final class ProductCategoryAttributeService
{
    public const ENTITY_TYPE = CategoryAttributeEntity::entity_code;

    public function __construct(
        private readonly AttributeValueRepository $attributes,
    ) {
    }

    public function writeName(
        int $websiteId,
        int $categoryId,
        string $name,
        string $locale = '',
    ): void {
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'name',
            $locale,
            $name,
            true,
        );
        // Keep <local> LocalModel in sync with EAV (skip when Local drawer is already writing).
        if (!LocalDescription::isSyncing()) {
            LocalDescription::upsertQuiet($categoryId, $locale, $name);
        }
    }

    public function writeCode(
        int $websiteId,
        int $categoryId,
        string $code,
        string $locale = '',
    ): void {
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'code',
            $locale,
            $code,
            true,
        );
    }

    public function writeGoogleTaxonomyId(
        int $websiteId,
        int $categoryId,
        string $googleTaxonomyId,
        string $locale = '',
    ): void {
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'google_taxonomy_id',
            $locale,
            trim($googleTaxonomyId),
            false,
        );
    }

    public function writeImage(
        int $websiteId,
        int $categoryId,
        string $image,
        string $locale = '',
    ): void {
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'image',
            $locale,
            \Weline\Catalog\Service\CategoryMediaConstraints::assertImageUrl($image),
            false,
        );
    }

    public function writeBanner(
        int $websiteId,
        int $categoryId,
        string $banner,
        string $locale = '',
    ): void {
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'banner',
            $locale,
            \Weline\Catalog\Service\CategoryMediaConstraints::assertBannerUrl($banner),
            false,
        );
    }

    public function writeSummary(
        int $websiteId,
        int $categoryId,
        string $summary,
        string $locale = '',
    ): void {
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'summary',
            $locale,
            \Weline\Catalog\Service\CategoryMediaConstraints::assertSummary($summary),
            false,
        );
    }

    public function writeSourcePlatform(
        int $websiteId,
        int $categoryId,
        string $sourcePlatform,
        string $locale = '',
    ): void {
        $sourcePlatform = strtolower(trim($sourcePlatform));
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'source_platform',
            $locale,
            $sourcePlatform,
            false,
        );
    }

    public function writeDescription(
        int $websiteId,
        int $categoryId,
        string $description,
        string $locale = '',
    ): void {
        $description = \Weline\Catalog\Service\CategoryMediaConstraints::assertDescription($description);
        $this->attributes->writeExplicit(
            $websiteId,
            AttributeValue::WEBSITE_STORE_ID,
            self::ENTITY_TYPE,
            $categoryId,
            'description',
            $locale,
            $description,
            false,
        );
        // Keep <local> LocalModel in sync with EAV (skip when Local drawer is already writing).
        if (!LocalDescription::isSyncing()) {
            try {
                LocalDescription::upsertQuiet($categoryId, $locale, [
                    LocalDescription::schema_fields_DESCRIPTION => $description,
                ]);
            } catch (\Throwable) {
                // Local table may lag setup:upgrade (new description column); EAV remains source of truth.
            }
        }
    }

    /**
     * Compose a locale-aware default description for attribute storage (not Theme CSV).
     */
    public function composeDefaultDescription(string $name, string $locale = ''): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        $locale = self::normalizeLocaleKey($locale !== '' ? $locale : (string)WelineEnv::getLangLocal());
        if ($locale === '') {
            $locale = 'zh_Hans_CN';
        }
        if (str_starts_with($locale, 'zh')) {
            return '浏览' . $name . '相关商品与配件';
        }

        // Keep templates short and storefront-safe; name is already locale-localized by caller.
        return match (true) {
            str_starts_with($locale, 'ar') => 'تصفح منتجات وإكسسوارات ' . $name,
            str_starts_with($locale, 'bn') => $name . ' পণ্য ও আনুষাঙ্গিক ব্রাউজ করুন',
            str_starts_with($locale, 'es') => 'Explora productos y accesorios de ' . $name,
            str_starts_with($locale, 'fr') => 'Parcourir les produits et accessoires ' . $name,
            str_starts_with($locale, 'hi') => $name . ' उत्पाद और सहायक वस्तुएँ देखें',
            str_starts_with($locale, 'id') => 'Jelajahi produk dan aksesoris ' . $name,
            str_starts_with($locale, 'pt') => 'Navegue por produtos e acessórios de ' . $name,
            str_starts_with($locale, 'ur') => $name . ' کی مصنوعات اور لوازمات دیکھیں',
            default => 'Browse ' . $name . ' products and accessories',
        };
    }

    /**
     * Read description for locale; when empty, persist a default into EAV + Local and return it.
     */
    public function ensureDescription(
        int $websiteId,
        int $categoryId,
        string $name,
        string $locale = '',
    ): string {
        $categoryId = max(0, $categoryId);
        $name = trim($name);
        if ($categoryId <= 0 || $name === '') {
            return '';
        }
        $locale = self::normalizeLocaleKey($locale !== '' ? $locale : (string)WelineEnv::getLangLocal());
        if ($locale === '') {
            $locale = 'zh_Hans_CN';
        }
        $existing = trim((string)($this->readDescriptionMap($websiteId, [$categoryId], $locale)[$categoryId] ?? ''));
        if ($existing !== '') {
            return $existing;
        }
        $composed = $this->composeDefaultDescription($name, $locale);
        if ($composed === '') {
            return '';
        }
        $this->writeDescription($websiteId, $categoryId, $composed, $locale);

        return $composed;
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readGoogleTaxonomyIdMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'google_taxonomy_id', $locale);
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readImageMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'image', $locale);
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readBannerMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'banner', $locale);
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readSummaryMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'summary', $locale);
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readDescriptionMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'description', $locale);
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readNameMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'name', $locale);
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readCodeMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'code', $locale);
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    public function readSourcePlatformMap(int $websiteId, array $categoryIds, string $locale = ''): array
    {
        return $this->readAttributeMap($websiteId, $categoryIds, 'source_platform', $locale);
    }

    /**
     * Read the category presentation in one repository batch. Locale fallback
     * remains identical to the individual attribute readers.
     *
     * @param list<int> $categoryIds
     * @param list<string> $additionalAttributeCodes Extra maps collected by the same attribute read.
     * @return array<string, array<int, string>> The five presentation maps plus any requested extra fields.
     */
    public function readPresentationMaps(
        int $websiteId,
        array $categoryIds,
        string $locale = '',
        array $additionalAttributeCodes = [],
    ): array
    {
        return $this->readAttributeMaps(
            $websiteId,
            $categoryIds,
            array_values(array_unique(array_merge(
                ['name', 'image', 'banner', 'summary', 'description'],
                $additionalAttributeCodes,
            ))),
            $locale,
        );
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    private function readAttributeMap(
        int $websiteId,
        array $categoryIds,
        string $attributeCode,
        string $locale = '',
    ): array {
        return $this->readAttributeMaps($websiteId, $categoryIds, [$attributeCode], $locale)[$attributeCode];
    }

    /**
     * @param list<int> $categoryIds
     * @param list<string> $attributeCodes
     * @return array<string, array<int, string>>
     */
    private function readAttributeMaps(
        int $websiteId,
        array $categoryIds,
        array $attributeCodes,
        string $locale,
    ): array {
        $maps = array_fill_keys($attributeCodes, []);
        $categoryIds = array_values(array_unique(array_filter(
            array_map('intval', $categoryIds),
            static fn(int $id): bool => $id > 0,
        )));
        if ($categoryIds === []) {
            return $maps;
        }

        $locale = self::normalizeLocaleKey($locale !== '' ? $locale : (string)WelineEnv::getLangLocal());
        $locales = AttributeValueRepository::storefrontReadLocales($locale);
        foreach (self::localeAliases($locale) as $alias) {
            if (!\in_array($alias, $locales, true)) {
                $locales[] = $alias;
            }
        }
        $byAttribute = [];
        foreach ($this->attributes->listExplicitRows(
            $websiteId,
            self::ENTITY_TYPE,
            $categoryIds,
            [AttributeValue::WEBSITE_STORE_ID],
            $locales,
            $attributeCodes,
        ) as $attribute) {
            $attributeCode = (string)($attribute['attribute_code'] ?? '');
            if (!isset($maps[$attributeCode]) || !empty($attribute['cleared'])) {
                continue;
            }
            $entityId = (int)($attribute['entity_id'] ?? 0);
            if ($entityId <= 0) {
                continue;
            }
            $attributeLocale = self::normalizeLocaleKey((string)($attribute['locale'] ?? ''));
            $value = trim((string)($attribute['value'] ?? ''));
            if ($value === '') {
                continue;
            }
            $byAttribute[$attributeCode][$entityId][$attributeLocale] = $value;
        }

        foreach ($attributeCodes as $attributeCode) {
            foreach ($categoryIds as $entityId) {
                if (!isset($byAttribute[$attributeCode][$entityId])) {
                    continue;
                }
                $picked = self::pickLocalizedAttributeValue($byAttribute[$attributeCode][$entityId], $locale);
                if ($picked !== '') {
                    $maps[$attributeCode][$entityId] = $picked;
                }
            }
        }

        return $maps;
    }

    /**
     * Pick a presentable value along the storefront locale fallback chain.
     *
     * Order: exact locale → locale aliases (scriptless/regionless variants)
     * → en_US baseline → language-neutral ''. The en_US step mirrors
     * {@see \Weline\Product\Repository\AttributeValueRepository::storefrontReadLocales()}:
     * the read query already whitelists en_US rows for the storefront, and
     * presenting the English pivot is strictly better than degrading to path
     * slugs when a category lacks an overlay row for the request locale.
     *
     * @param array<string, string> $localeValues normalized locale => value
     */
    public static function pickLocalizedAttributeValue(array $localeValues, string $locale): string
    {
        if ($localeValues === []) {
            return '';
        }
        $locale = self::normalizeLocaleKey($locale);
        if ($locale !== '' && isset($localeValues[$locale]) && $localeValues[$locale] !== '') {
            return $localeValues[$locale];
        }
        foreach (self::localeAliases($locale) as $alias) {
            if ($alias === $locale) {
                continue;
            }
            if (isset($localeValues[$alias]) && $localeValues[$alias] !== '') {
                return $localeValues[$alias];
            }
        }
        $isChineseFamily = strtolower(substr($locale, 0, 2)) === 'zh';
        if (!$isChineseFamily
            && $locale !== 'en_US'
            && isset($localeValues['en_US'])
            && $localeValues['en_US'] !== ''
        ) {
            return $localeValues['en_US'];
        }
        if (isset($localeValues['']) && $localeValues[''] !== '') {
            return $localeValues[''];
        }

        return '';
    }

    public static function normalizeLocaleKey(string $locale): string
    {
        return trim(str_replace('-', '_', $locale));
    }

    /** @return list<string> */
    private static function localeAliases(string $locale): array
    {
        $locale = self::normalizeLocaleKey($locale);
        if ($locale === '') {
            return [];
        }
        $aliases = [$locale];
        if (preg_match('/^([a-z]{2,3})_([A-Za-z]+)_([A-Z]{2})$/', $locale, $matches) === 1) {
            $aliases[] = $matches[1] . '_' . $matches[3];
            $aliases[] = $matches[1] . '_' . $matches[2];
            $aliases[] = $matches[1];
        } elseif (preg_match('/^([a-z]{2,3})_([A-Z]{2})$/', $locale, $matches) === 1) {
            $aliases[] = $matches[1];
        }

        return array_values(array_unique($aliases));
    }

    /**
     * @param list<int> $categoryIds
     * @param list<int> $storeIds
     * @return list<array<string, mixed>>
     */
    public function listExplicitRows(int $websiteId, array $categoryIds, array $storeIds = []): array
    {
        if ($storeIds === []) {
            $storeIds = [AttributeValue::WEBSITE_STORE_ID];
        }

        return $this->attributes->listExplicitRows(
            $websiteId,
            self::ENTITY_TYPE,
            $categoryIds,
            $storeIds,
        );
    }

    public function purge(int $websiteId, int $categoryId): void
    {
        if ($categoryId <= 0) {
            return;
        }
        $this->attributes->purgeEntity($websiteId, self::ENTITY_TYPE, $categoryId);
    }

    /**
     * @param array<int, int> $entityMap source category_id => target category_id
     * @param list<int> $sourceStoreIds
     * @param callable(int): list<int> $targetStoreIdsForSourceRow
     */
    public function copyExplicitAttributes(
        int $sourceWebsiteId,
        int $targetWebsiteId,
        array $entityMap,
        array $sourceStoreIds,
        callable $targetStoreIdsForSourceRow,
    ): void {
        if ($entityMap === []) {
            return;
        }
        $rows = $this->attributes->listExplicitRows(
            $sourceWebsiteId,
            self::ENTITY_TYPE,
            array_keys($entityMap),
            $sourceStoreIds,
        );
        foreach ($rows as $row) {
            $targetEntityId = $entityMap[(int)$row['entity_id']] ?? null;
            if ($targetEntityId === null) {
                continue;
            }
            foreach ($targetStoreIdsForSourceRow((int)$row['store_id']) as $targetStoreId) {
                if ($row['cleared']) {
                    $this->attributes->writeCleared(
                        $targetWebsiteId,
                        $targetStoreId,
                        self::ENTITY_TYPE,
                        $targetEntityId,
                        (string)$row['attribute_code'],
                        (string)$row['locale'],
                        (bool)$row['is_required'],
                    );
                } else {
                    $this->attributes->writeExplicit(
                        $targetWebsiteId,
                        $targetStoreId,
                        self::ENTITY_TYPE,
                        $targetEntityId,
                        (string)$row['attribute_code'],
                        (string)$row['locale'],
                        $row['value'],
                        (bool)$row['is_required'],
                    );
                }
            }
        }
    }
}
