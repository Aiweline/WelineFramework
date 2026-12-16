<?php

declare(strict_types=1);

namespace Weline\Currency\Service;


use Weline\Framework\Env\WelineEnv;
use Weline\Currency\Data\CurrencyData;
use Weline\Currency\Helper\CurrencyDisplayName;
use Weline\Currency\Helper\CurrencySymbol;
use Weline\Currency\Model\Currency\LocalDescription;
use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Cache\CachePolicy;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Phrase\DictionaryCacheNamespace;
use Weline\Framework\Phrase\Parser;
use Weline\Framework\Runtime\ProcessSharedInterface;
use Weline\Framework\Runtime\RequestContext;
use Weline\I18n\Helper\SwitcherInstanceId;
use Weline\Websites\Data\WebsiteData;

/**
 * Precomputed currency-switcher options island (HotCache) + request stamp.
 *
 * Shared bag is selection-neutral and has no SwitcherInstanceId. Serve path
 * stamps instance DOM ids and the active currency. Chrome shell builds emit
 * pending placeholders only (see CTX_SHELL_BUILD).
 */
final class CurrencySwitcherIslandBuilder implements ProcessSharedInterface
{
    public const POOL = 'weline_currency_switcher_island';
    public const LOGICAL_KEY_PREFIX = 'currency.switcher.island.v1.';
    public const CTX_SHELL_BUILD = 'theme.chrome.shell_build';
    /** Request memo for selection-neutral options bag only — never stamped HTML (unique DOM ids). */
    public const CTX_OPTIONS_BAG = 'currency.switcher.island.options_bag';
    public const CTX_ASSETS_RENDERED = 'view.i18n.header_choice_assets_rendered';

    private const SELECTOR_PAGE_SIZE = 50;
    private const BAG_VERSION = 1;

    /**
     * Chrome 壳文案键集合：一次批量预取/词典装载的完整清单。
     * 与 stampIslandHtml / renderDialogColumnHtml 的消费点保持同步。
     */
    private const CHROME_SOURCES = [
        '切换货币',
        '货币选项',
        '搜索货币',
        '搜索货币、货币码、符号或翻译',
        '无匹配货币',
        '加载更多',
    ];

    /**
     * Chrome 词典候选模块（按 WidgetI18n::PREFERRED_MODULES 的优先级顺序裁剪：
     * 只保留实际携带这些键的两个模块）。键以 Weline_I18n 为全集出处，
     * Weline_Theme 携带同义覆盖（Theme 在前保持解析优先级）。
     */
    private const CHROME_DICTIONARY_MODULES = [
        'Weline_Theme',
        'Weline_I18n',
    ];

    private const BAG_CHROME_DICTIONARY = 'currency.switcher_island.chrome_words';

    /** @var array<string, array<string, array<string, string>>> locale => module => words */
    private static array $chromeDictionaryCache = [];

    public function __construct(
        private readonly StorefrontScopeHotCache $hotCache,
        private readonly LocalDescription $localDescription,
        private readonly CurrencyRateService $rateService,
    ) {
    }

    public static function cachePolicy(): CachePolicy
    {
        return new CachePolicy(
            resource: 'currency.switcher.island',
            pool: self::POOL,
            scope: 'website',
            vary: ['lang'],
            dependencies: ['config', 'global/i18n'],
            freshTtlSeconds: 3600,
            staleTtlSeconds: 86400,
            singleFlightWaitMs: 800,
        );
    }

    public static function isChromeShellBuild(): bool
    {
        try {
            return (bool)RequestContext::get(self::CTX_SHELL_BUILD);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function beginChromeShellBuild(): void
    {
        try {
            RequestContext::set(self::CTX_SHELL_BUILD, true);
        } catch (\Throwable) {
        }
    }

    public static function endChromeShellBuild(): void
    {
        try {
            RequestContext::remove(self::CTX_SHELL_BUILD);
        } catch (\Throwable) {
        }
    }

    /** Empty island for lang-shell chrome bags (hydrate fills later). */
    public static function pendingIslandHtml(): string
    {
        return '<weline-chrome-island data-weline-chrome-island="currency-switcher" style="display:contents">'
            . '<!--weline-chrome-island-pending:currency-switcher-->'
            . '</weline-chrome-island>';
    }

    public static function invalidate(): void
    {
        try {
            ObjectManager::getInstance(self::class)->invalidateBags();
        } catch (\Throwable) {
        }
    }

    public function invalidateBags(): void
    {
        $this->hotCache->purgeProcessCacheForLogicalKey(self::LOGICAL_KEY_PREFIX);
        try {
            $pool = \w_cache(self::POOL);
            if (\is_object($pool) && \method_exists($pool, 'clear')) {
                $pool->clear();
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Live island HTML for one mount point. Always stamps a fresh SwitcherInstanceId.
     * Expensive options bag is HotCache + request-memoized; stamped markup is not.
     */
    public function renderLiveIslandHtml(): string
    {
        if (self::isChromeShellBuild()) {
            return self::pendingIslandHtml();
        }

        $locale = $this->activeLocale();
        $bag = $this->rememberOptionsBag($locale);

        return $this->stampIslandHtml($bag, WelineEnv::getCurrency(), $locale);
    }

    /**
     * @return array{version:int,items:list<array{code:string,name:string,symbol:string,search:string}>}
     */
    public function rememberOptionsBag(string $locale): array
    {
        $locale = \trim($locale) !== '' ? \trim($locale) : 'zh_Hans_CN';

        try {
            $memo = RequestContext::get(self::CTX_OPTIONS_BAG);
            if (\is_array($memo)
                && ($memo['locale'] ?? null) === $locale
                && isset($memo['bag']['items'])
                && \is_array($memo['bag']['items'])
            ) {
                return $memo['bag'];
            }
        } catch (\Throwable) {
        }

        $logicalKey = $this->logicalKey($locale);
        $bag = $this->hotCache->rememberPolicy(
            self::cachePolicy(),
            $logicalKey,
            function () use ($locale): array {
                return $this->buildOptionsBag($locale);
            },
        );

        if (!\is_array($bag) || !isset($bag['items']) || !\is_array($bag['items'])) {
            $bag = $this->buildOptionsBag($locale);
        }

        try {
            RequestContext::set(self::CTX_OPTIONS_BAG, [
                'locale' => $locale,
                'bag' => $bag,
            ]);
        } catch (\Throwable) {
        }

        return $bag;
    }

    private function logicalKey(string $locale): string
    {
        $fp = $this->catalogFingerprint($locale);

        return self::LOGICAL_KEY_PREFIX
            . \strtolower(\str_replace('-', '_', $locale))
            . '.'
            . $fp;
    }

    private function catalogFingerprint(string $locale): string
    {
        try {
            $rows = CurrencyData::getCurrencies();
        } catch (\Throwable) {
            $rows = [];
        }
        $parts = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $code = \strtoupper(\trim((string)($row['code'] ?? '')));
            if ($code === '') {
                continue;
            }
            $parts[] = $code
                . ':'
                . (string)($row['rate'] ?? '')
                . ':'
                . (string)($row['status'] ?? '')
                . ':'
                . (string)($row['symbol'] ?? '')
                . ':'
                . (int)($row['currency_id'] ?? $row['id'] ?? 0);
        }
        \sort($parts, \SORT_STRING);

        // 网站关联集合是 bag 内容的过滤维度：关联变化必须让指纹失效，
        // 否则 HotCache 会继续吐旧的全站货币列表。
        $websiteKey = '';
        $allowlist = $this->websiteCurrencyAllowlist();
        if ($allowlist !== null) {
            $websiteKey = 'w:' . \implode(',', \array_keys($allowlist));
        }

        return \substr(\sha1($locale . "\n" . \implode("\n", $parts) . "\n" . $websiteKey), 0, 16);
    }

    /**
     * 网站关联的启用货币码集合（大写 => true）。
     *
     * 返回 null 表示「不过滤」：websiteId 解析不到、关联查询为空或异常时，
     * 调用方回退全站启用货币（保持旧行为，不让选择器变空）。
     *
     * @return array<string, true>|null
     */
    private function websiteCurrencyAllowlist(): ?array
    {
        try {
            $websiteId = WebsiteData::getWebsiteId();
            if ($websiteId === null || (int)$websiteId <= 0) {
                return null;
            }
            $codes = WebsiteData::currencyCodesForWebsite((int)$websiteId);
            if (!\is_array($codes) || $codes === []) {
                return null;
            }
            $map = [];
            foreach ($codes as $code) {
                $code = \strtoupper(\trim((string)$code));
                if ($code !== '') {
                    $map[$code] = true;
                }
            }

            return $map === [] ? null : $map;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{version:int,items:list<array{code:string,name:string,symbol:string,search:string}>}
     */
    private function buildOptionsBag(string $locale): array
    {
        $base = $this->storefrontBaseCurrency();
        $rows = [];
        try {
            $currencies = CurrencyData::getCurrencies();
            if (\is_array($currencies)) {
                foreach ($currencies as $currency) {
                    if (!\is_array($currency)) {
                        continue;
                    }
                    $code = \strtoupper(\trim((string)($currency['code'] ?? '')));
                    if ($code === '') {
                        continue;
                    }
                    $rate = (float)($currency['rate'] ?? 0);
                    if (!$this->isConvertible($code, $rate, $base)) {
                        continue;
                    }
                    $rows[] = $currency;
                }
            }
        } catch (\Throwable) {
            $rows = [];
        }

        // 前端选择器只广告「网站关联」的启用货币：website 关联集合非空时
        // 收窄到该集合；解析不到 website 或关联为空时回退全站启用货币（旧行为）。
        $allowlist = $this->websiteCurrencyAllowlist();
        if ($allowlist !== null) {
            $rows = \array_values(\array_filter(
                $rows,
                static function (array $row) use ($allowlist): bool {
                    $code = \strtoupper(\trim((string)($row['code'] ?? '')));

                    return $code !== '' && isset($allowlist[$code]);
                },
            ));
        }

        if ($rows === []) {
            $rows = [
                ['code' => 'CNY', 'name' => '人民币', 'symbol' => '¥', 'currency_id' => 0, 'rate' => 1.0],
                ['code' => 'USD', 'name' => '美元', 'symbol' => '$', 'currency_id' => 0, 'rate' => 1.0],
                ['code' => 'EUR', 'name' => '欧元', 'symbol' => '€', 'currency_id' => 0, 'rate' => 1.0],
                ['code' => 'GBP', 'name' => '英镑', 'symbol' => '£', 'currency_id' => 0, 'rate' => 1.0],
            ];
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = (int)($row['currency_id'] ?? $row['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $localNamesById = $this->batchLocalNames(\array_values($ids));

        $aliasLocales = $this->aliasLocales($locale);
        $items = [];
        $seen = [];
        foreach ($rows as $row) {
            $code = \strtoupper(\trim((string)($row['code'] ?? '')));
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;

            $currencyId = (int)($row['currency_id'] ?? $row['id'] ?? 0);
            $localByLocale = $localNamesById[$currencyId] ?? [];
            $localOverride = \trim((string)($localByLocale[$locale] ?? ''));
            $name = CurrencyDisplayName::forCode($code, $locale, $localOverride);
            if ($name === '') {
                $name = $this->normalizeCurrencyName($code, (string)($row['name'] ?? $code), $locale);
            }

            $symbol = \trim((string)($row['symbol'] ?? $row['icon'] ?? ''));
            if ($symbol === '' || \strcasecmp($symbol, $code) === 0) {
                $symbol = CurrencySymbol::forCode($code);
            }

            $aliases = [$code, $symbol, $name];
            foreach ($aliasLocales as $aliasLocale) {
                $aliases[] = CurrencyDisplayName::forCode($code, $aliasLocale);
            }
            foreach ($localByLocale as $localName) {
                $aliases[] = $localName;
            }

            $items[] = [
                'code' => $code,
                'name' => $name,
                'symbol' => $symbol,
                'search' => $this->normalizeSearchText($aliases),
            ];
        }

        \usort(
            $items,
            static function (array $a, array $b) use ($base): int {
                $ac = (string)$a['code'];
                $bc = (string)$b['code'];
                if ($ac === $base && $bc !== $base) {
                    return -1;
                }
                if ($bc === $base && $ac !== $base) {
                    return 1;
                }

                return $ac <=> $bc;
            },
        );

        return [
            'version' => self::BAG_VERSION,
            'items' => $items,
        ];
    }

    /**
     * @param list<int> $currencyIds
     * @return array<int, array<string, string>>
     */
    private function batchLocalNames(array $currencyIds): array
    {
        if ($currencyIds === []) {
            return [];
        }

        try {
            $rows = $this->localDescription->clear()
                ->where(LocalDescription::schema_fields_ID, $currencyIds, 'in')
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $id = (int)($row[LocalDescription::schema_fields_ID] ?? 0);
            $locale = \trim((string)($row[LocalDescription::schema_fields_local_code] ?? ''));
            if ($id <= 0 || $locale === '') {
                continue;
            }
            $out[$id][$locale] = (string)($row[LocalDescription::schema_fields_name] ?? '');
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function aliasLocales(string $currentLocale): array
    {
        $out = [];
        foreach ([$currentLocale, 'zh_Hans_CN', 'en_US'] as $locale) {
            $locale = \trim($locale);
            if ($locale === '') {
                continue;
            }
            $out[\strtolower($locale)] = $locale;
        }

        return \array_values($out);
    }

    /**
     * @param array{version?:int,items?:list<array{code:string,name:string,symbol:string,search:string}>} $bag
     */
    private function stampIslandHtml(array $bag, string $currentCurrency, string $locale): string
    {
        $items = $bag['items'] ?? [];
        if (!\is_array($items) || $items === []) {
            $items = $this->buildOptionsBag($locale)['items'];
        }

        $current = \strtoupper(\trim($currentCurrency));
        if ($current === '') {
            $current = $this->storefrontBaseCurrency();
        }

        $currentItems = [];
        $otherItems = [];
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $code = \strtoupper((string)($item['code'] ?? ''));
            if ($code === $current) {
                $currentItems[] = $item;
            } else {
                $otherItems[] = $item;
            }
        }
        $ordered = \array_merge($currentItems, $otherItems);

        $triggerSymbol = '';
        foreach ($ordered as $item) {
            if (\strtoupper((string)($item['code'] ?? '')) === $current) {
                $triggerSymbol = (string)($item['symbol'] ?? '');
                break;
            }
        }
        if ($triggerSymbol === '' || \strcasecmp($triggerSymbol, $current) === 0) {
            $triggerSymbol = CurrencySymbol::forCode($current);
        }
        $triggerLabel = $triggerSymbol !== '' ? $triggerSymbol : $current;

        $escape = static fn(mixed $value): string => \htmlspecialchars((string)$value, \ENT_QUOTES, 'UTF-8');
        // Chrome 文案必须跟随显式 $locale（与 options bag 同一语言），不得读运行时环境：
        // 旧实现走 WidgetTranslationInterface::label()（WidgetI18n 环境通道），
        // WLS worker 内该通道的模块 CSV 解析静默落空 → /en_US/ 页面 chrome 全中文（实测）。
        // 镜像 LanguageSwitcher::translateChrome 的显式 locale 词典架构（线上实证可用）。
        $chromeLabels = self::chromeLabels($locale);
        $i18n = static function (string $source) use ($chromeLabels): string {
            return $chromeLabels[$source] ?? $source;
        };

        $menuId = SwitcherInstanceId::create('w-currency-switcher-menu');
        $chevron = $this->iconSvg('chevron-down', 'xs');
        $check = $this->iconSvg('check', 'sm');

        $optionsHtml = '';
        foreach ($ordered as $index => $item) {
            $code = \strtoupper((string)($item['code'] ?? ''));
            $name = (string)($item['name'] ?? $code);
            $symbol = (string)($item['symbol'] ?? '');
            $search = (string)($item['search'] ?? $code);
            $isCurrent = $code === $current;
            $symbolOut = $symbol !== '' ? $symbol : $code;
            $hidden = $index >= self::SELECTOR_PAGE_SIZE ? ' hidden' : '';
            $optionsHtml .= '<button type="button"'
                . ' class="w-menu__item w-currency-switcher__option"'
                . ' data-currency-option="true"'
                . ' data-w-choice-option'
                . ' data-currency="' . $escape($code) . '"'
                . ' data-currency-symbol="' . $escape($symbolOut) . '"'
                . ' data-search="' . $escape($search) . '"'
                . ' role="menuitem"'
                . ' aria-current="' . ($isCurrent ? 'true' : 'false') . '"'
                . $hidden
                . '>'
                . '<span class="w-currency-switcher__symbol" aria-hidden="true">' . $escape($symbolOut) . '</span>'
                . '<span class="w-currency-switcher__copy">'
                . '<strong>' . $escape($name) . '</strong>'
                . '<small>' . $escape($code) . '</small>'
                . '</span>'
                . '<span class="w-currency-switcher__check">' . $check . '</span>'
                . '</button>';
        }

        $moreHidden = \count($ordered) <= self::SELECTOR_PAGE_SIZE ? ' hidden' : '';
        $codeHidden = $triggerLabel === $current ? ' hidden' : '';

        $html = '<weline-chrome-island data-weline-chrome-island="currency-switcher" style="display:contents">'
            . '<div class="w-currency-switcher w-menu-root"'
            . ' data-currency-switcher="true"'
            . ' data-w-component="menu choice-filter"'
            . ' data-w-placement="bottom-end"'
            . ' data-w-choice-page-size="' . self::SELECTOR_PAGE_SIZE . '"'
            . ' data-weline-load="currency">'
            . '<button type="button" class="w-button w-currency-switcher__trigger"'
            . ' data-tone="quiet" data-size="sm" data-w-menu-trigger'
            . ' aria-controls="' . $escape($menuId) . '"'
            . ' aria-expanded="false"'
            . ' aria-label="' . $escape($i18n('切换货币') . ' · ' . $current) . '">'
            . '<span class="w-currency-switcher__current current-currency">' . $escape($triggerLabel) . '</span>'
            . '<span class="w-currency-switcher__code"' . $codeHidden . '>' . $escape($current) . '</span>'
            . $chevron
            . '</button>'
            . '<div class="w-menu w-currency-switcher__panel" id="' . $escape($menuId) . '"'
            . ' data-w-menu-panel data-w-choice-panel role="menu"'
            . ' aria-label="' . $escape($i18n('货币选项')) . '" hidden>'
            . '<label class="w-field w-currency-switcher__search">'
            . '<span class="w-visually-hidden">' . $escape($i18n('搜索货币')) . '</span>'
            . '<input class="w-input" type="search" data-w-choice-search'
            . ' placeholder="' . $escape($i18n('搜索货币、货币码、符号或翻译')) . '" autocomplete="off">'
            . '</label>'
            . '<div class="w-currency-switcher__items" data-w-choice-items>'
            . $optionsHtml
            . '</div>'
            . '<div class="w-currency-switcher__empty" data-w-choice-empty hidden>'
            . $escape($i18n('无匹配货币'))
            . '</div>'
            . '<button type="button" class="w-button w-currency-switcher__more"'
            . ' data-tone="neutral" data-size="sm" data-w-choice-more' . $moreHidden . '>'
            . $escape($i18n('加载更多'))
            . '</button>'
            . '</div>'
            . '</div>'
            . $this->choiceAssetsHtml()
            . '</weline-chrome-island>';

        return $html;
    }

    /**
     * 显式 locale 的 chrome 文案表（source => translation）。
     *
     * 三层解析（镜像 LanguageSwitcher::translateChrome 架构）：
     * 1. 候选模块 CSV 直接读（Weline_Theme → Weline_I18n 优先级）——en/zh 全量键出处，
     *    不依赖运行时环境（WLS worker 内 WidgetI18n 通道静默失灵的根因规避）；
     * 2. 全局词典批量预取（Parser::prefetchWords）——CSV Git 瘦身 locale 或新增键的兜底；
     * 3. 原样返回源串。
     *
     * @return array<string, string>
     */
    private static function chromeLabels(string $locale): array
    {
        $locale = \trim($locale) !== '' ? \trim($locale) : 'zh_Hans_CN';

        // 批量预取先跑：无论 CSV 是否命中都补齐全局词典层（内部命中缓存后近似零成本）。
        try {
            Parser::prefetchWords(self::CHROME_SOURCES, $locale);
        } catch (\Throwable) {
        }

        $labels = [];
        foreach (self::CHROME_SOURCES as $source) {
            $labels[$source] = self::translateChromeSource($source, $locale);
        }

        return $labels;
    }

    private static function translateChromeSource(string $source, string $locale): string
    {
        $source = \trim($source);
        if ($source === '') {
            return '';
        }
        $isZh = self::isChineseLocale($locale);

        foreach (self::CHROME_DICTIONARY_MODULES as $moduleName) {
            $words = self::moduleChromeDictionary($moduleName, $locale);
            if (!isset($words[$source])) {
                continue;
            }
            $value = \trim((string)$words[$source]);
            if ($value === '') {
                continue;
            }
            // 与 TranslationResolver::isUsableModuleTranslation 同语义：
            // 非中文 locale 的「身份行」（de_DE 等瘦身 CSV 里 value==中文源串）
            // 是未翻译占位，不得透出——继续走全局词典/英文转轴。
            if ($value !== $source || $isZh || !self::containsCjk($source)) {
                return $value;
            }
        }

        // 全局词典预取层：同 locale 优先；非中文 locale 再用 en_US 转轴
        //（德语用户看英文远好于看中文）；zh_CN 层对非中文 locale 无意义
        //（身份即源串），对中文 locale 亦同 locale 已覆盖——不进候选。
        $candidates = [$locale];
        if (!$isZh && $locale !== 'en_US') {
            $candidates[] = 'en_US';
        }
        try {
            foreach (\array_unique($candidates) as $candidate) {
                $prefetched = \trim((string)(Parser::getPrefetchedGlobalWord($candidate, $source) ?? ''));
                if ($prefetched !== '' && ($prefetched !== $source || $isZh || !self::containsCjk($source))) {
                    return $prefetched;
                }
            }
        } catch (\Throwable) {
        }

        return $source;
    }

    private static function isChineseLocale(string $localeCode): bool
    {
        return \str_starts_with(\strtolower(\str_replace('-', '_', $localeCode)), 'zh');
    }

    private static function containsCjk(string $text): bool
    {
        return \preg_match('/[\x{4e00}-\x{9fff}]/u', $text) === 1;
    }

    /**
     * 单模块单 locale 的 chrome 词典（只装载 CHROME_SOURCES 涉及的行，不全量读 CSV）。
     * 进程级缓存 + 词典命名空间指纹（global/i18n 失效即重建）。
     *
     * @return array<string, string>
     */
    private static function moduleChromeDictionary(string $moduleName, string $locale): array
    {
        $cacheKey = $moduleName . '|' . $locale;
        $bag = &DictionaryCacheNamespace::processBag(
            self::BAG_CHROME_DICTIONARY,
            self::$chromeDictionaryCache,
            256,
            [$locale],
        );
        if (isset($bag[$cacheKey])) {
            return (array)$bag[$cacheKey];
        }

        $words = [];
        $csvFile = self::moduleI18nCsvPath($moduleName, $locale);
        if ($csvFile !== '') {
            $handle = @\fopen($csvFile, 'rb');
            if ($handle !== false) {
                try {
                    $wanted = \array_fill_keys(self::CHROME_SOURCES, true);
                    while (($row = \fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                        if (!isset($row[0], $row[1])) {
                            continue;
                        }
                        $key = \trim((string)$row[0]);
                        if (!isset($wanted[$key])) {
                            continue;
                        }
                        $value = \trim((string)$row[1]);
                        if ($value !== '') {
                            $words[$key] = $value;
                        }
                    }
                } finally {
                    \fclose($handle);
                }
            }
        }

        return $bag[$cacheKey] = $words;
    }

    /**
     * 模块 i18n CSV 的物理路径：首选 Env 模块注册表，worker 内注册表读不到时
     * 按 app/code 约定路径兜底（两处都失败返回空串，调用方按无词典处理）。
     */
    private static function moduleI18nCsvPath(string $moduleName, string $locale): string
    {
        $basePath = '';
        try {
            $moduleInfo = Env::getInstance()->getModuleInfo($moduleName);
            $basePath = \trim((string)(\is_array($moduleInfo) ? ($moduleInfo['base_path'] ?? '') : ''));
        } catch (\Throwable) {
            $basePath = '';
        }

        $candidates = [];
        if ($basePath !== '') {
            $candidates[] = \rtrim($basePath, '/\\') . '/i18n/' . $locale . '.csv';
        }
        // 约定兜底：Weline_Theme → app/code/Weline/Theme/i18n/<locale>.csv
        $convention = \rtrim((string)BP, '/\\') . '/app/code/'
            . \str_replace('_', '/', $moduleName) . '/i18n/' . $locale . '.csv';
        $candidates[] = $convention;

        foreach ($candidates as $candidate) {
            if (\is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    private function choiceAssetsHtml(): string
    {
        try {
            if (RequestContext::get(self::CTX_ASSETS_RENDERED)) {
                return '';
            }
            RequestContext::set(self::CTX_ASSETS_RENDERED, true);
        } catch (\Throwable) {
            return '';
        }

        try {
            $template = ObjectManager::getInstance(\Weline\Framework\View\Template::class);
            if (\method_exists($template, 'fetch')) {
                return (string)$template->fetchHtml('Weline_I18n::templates/frontend/header-choice-selector-assets.phtml');
            }
        } catch (\Throwable) {
        }

        return '';
    }

    private function iconSvg(string $name, string $size): string
    {
        $paths = [
            'chevron-down' => '<polyline points="6 9 12 15 18 9"></polyline>',
            'check' => '<polyline points="20 6 9 17 4 12"></polyline>',
        ];
        $body = $paths[$name] ?? '';
        if ($body === '') {
            return '';
        }

        return '<svg class="w-icon w-icon--' . \htmlspecialchars($size, \ENT_QUOTES, 'UTF-8')
            . '" data-icon="' . \htmlspecialchars($name, \ENT_QUOTES, 'UTF-8')
            . '" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"'
            . ' fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"'
            . ' stroke-linejoin="round" aria-hidden="true">'
            . $body
            . '</svg>';
    }

    private function activeLocale(): string
    {
        $locale = \trim(WelineEnv::getLang());

        return $locale !== '' ? $locale : 'zh_Hans_CN';
    }

    private function storefrontBaseCurrency(): string
    {
        try {
            $base = \strtoupper(\trim($this->rateService->getBaseCurrency()));

            return $base !== '' ? $base : 'CNY';
        } catch (\Throwable) {
            return 'CNY';
        }
    }

    private function isConvertible(string $currencyCode, float $rate, string $base): bool
    {
        if ($currencyCode === '') {
            return false;
        }
        if ($currencyCode === $base) {
            return true;
        }

        return $rate > 0.0;
    }

    private function normalizeCurrencyName(string $currencyCode, string $currencyName, string $locale): string
    {
        $currencyCode = \strtoupper(\trim($currencyCode));
        $currencyName = \trim($currencyName);
        if ($currencyCode !== '' && ($currencyName === '' || \strtoupper($currencyName) === $currencyCode)) {
            if (CurrencyDisplayName::isChineseFamily($locale)) {
                return match ($currencyCode) {
                    'CNY' => '人民币',
                    'USD' => '美元',
                    'EUR' => '欧元',
                    'GBP' => '英镑',
                    default => $currencyName !== '' ? $currencyName : $currencyCode,
                };
            }

            return $currencyName !== '' ? $currencyName : $currencyCode;
        }

        return $currencyName;
    }

    /**
     * @param list<mixed> $tokens
     */
    private function normalizeSearchText(array $tokens): string
    {
        $normalized = [];
        foreach ($tokens as $token) {
            $token = \trim(\strip_tags((string)$token));
            if ($token === '') {
                continue;
            }
            $key = \function_exists('mb_strtolower') ? \mb_strtolower($token, 'UTF-8') : \strtolower($token);
            $normalized[$key] = $token;
        }

        return \implode(' ', \array_values($normalized));
    }

    /**
     * Searchable currency list for the unsupported-path dialog.
     * Options are the website catalog already resolved on this request.
     * Each choice is a path href; the click does not ask the server for another catalog.
     */
    public function renderDialogColumnHtml(): string
    {
        $notice = ObjectManager::getInstance(UnsupportedPathCurrencyNotice::class);
        if (!$notice->isActive()) {
            return '';
        }
        $locale = $this->activeLocale();
        $bag = $this->rememberOptionsBag($locale);
        $items = \is_array($bag['items'] ?? null) ? $bag['items'] : [];
        $rejected = $notice->rejectedCode();
        $uri = $this->visitorUri();
        $safe = static fn (string $value): string => \htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        // 与 stampIslandHtml 同一显式 locale 词典通道（环境通道在 WLS worker 内会静默失译）。
        $chromeLabels = self::chromeLabels($locale);
        $placeholder = (string)($chromeLabels['搜索货币'] ?? '搜索货币');
        $html = '<div class="w-currency-switcher" data-currency-switcher data-currency-surface="dialog">'
            . '<div class="w-currency-switcher__menu" role="menu" aria-label="' . $safe($placeholder) . '">'
            . '<div class="w-language-switcher__search-wrap">'
            . '<input class="w-input" type="search" placeholder="' . $safe($placeholder) . '"'
            . ' autocomplete="off" data-w-choice-search aria-label="' . $safe($placeholder) . '">'
            . '</div><div class="w-language-switcher__list">';
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $code = \strtoupper(\trim((string)($item['code'] ?? '')));
            if ($code === '' || $code === $rejected) {
                continue;
            }
            $name = \trim((string)($item['name'] ?? $code));
            $symbol = \trim((string)($item['symbol'] ?? ''));
            $search = \trim((string)($item['search'] ?? ($code . ' ' . $name)));
            $href = UnsupportedPathCurrencyNotice::replaceCurrencySegment($uri, $rejected, $code);
            $html .= '<a class="w-menu__item w-language-switcher__option" role="menuitem" href="'
                . $safe($href) . '" data-unsupported-currency="' . $safe($code) . '"'
                . ' data-w-search="' . $safe($search) . '">'
                . '<span class="w-language-switcher__copy"><strong>' . $safe($name) . '</strong>'
                . '<small>' . $safe($symbol !== '' ? $code . ' ' . $symbol : $code) . '</small></span></a>';
        }
        $html .= '</div></div></div>';

        return $html;
    }

    private function visitorUri(): string
    {
        $uri = \trim((string)WelineEnv::server('WELINE_VISITOR_REQUEST_URI', ''));
        if ($uri === '') {
            $uri = \trim((string)WelineEnv::server('REQUEST_URI', '/'));
        }
        if ($uri === '') {
            return '/';
        }
        $path = (string)(\parse_url($uri, \PHP_URL_PATH) ?: $uri);
        $query = (string)(\parse_url($uri, \PHP_URL_QUERY) ?: '');

        return $query !== '' ? $path . '?' . $query : $path;
    }
}
