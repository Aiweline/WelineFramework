<?php
declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Runtime\ThemeApplicationContext;
use Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface;
use Weline\Theme\Model\ThemeScopeVersion;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\Concern\ThemeApplicationRequestMemo;
use Weline\Framework\Runtime\ProcessSharedInterface;

/**
 * Resolve the published ThemeScopeVersion (theme version V) for storefront runtime tags.
 *
 * Authority is ThemeScopeVersion selection / is_published — not ThemeLayoutVersion page axis.
 * Storefront generation / Worker identity is {@see ThemeScopeGenerationCode} for the
 * Scope-published row — not system deploy_version, not a cache-clear side effect.
 */
class ThemePublishedVersionRuntimeResolver implements ProcessSharedInterface
{
    /**
     * @return array{themePublishedVersionId: string, themePublishedVersion: string}
     */
    public function resolve(?int $themeId = null, string $pageType = 'homepage'): array
    {
        $full = $this->resolveGenerationIdentity($themeId, $pageType);

        return [
            'themePublishedVersionId' => $full['themePublishedVersionId'],
            'themePublishedVersion' => $full['themePublishedVersion'],
        ];
    }

    /**
     * Applied storefront theme before the process default.
     *
     * Header/API/ScopeBootstrap may run before Env theme is switched to the
     * website theme; Env::getTheme() is the module package default (theme id 1)
     * and would stamp every page/API with another theme's generation.
     */
    private function resolveAppliedThemeId(): int
    {
        foreach (['frontend', 'backend'] as $area) {
            foreach (['runtime', 'editor', 'preview'] as $purpose) {
                $ctx = ThemeApplicationContext::current($area, $purpose);
                if ($ctx instanceof ThemeApplicationContext && (int)$ctx->themeId > 0) {
                    return (int)$ctx->themeId;
                }
            }
        }

        // Website application is the authoritative storefront theme even when the
        // request has not installed ThemeApplicationContext (ScopeBootstrap fast
        // path / early header). Query the exact Website scope before Env default.
        if (\class_exists(\Weline\Websites\Service\ThemeApplicationService::class)) {
            try {
                $meta = RequestContext::scopeMetadata();
                $websiteId = (int)($meta['website_id'] ?? 0);
                $websiteCode = \trim((string)($meta['website_code'] ?? 'default')) ?: 'default';
                /** @var \Weline\Websites\Service\ThemeApplicationService $applications */
                $applications = ObjectManager::getInstance(
                    \Weline\Websites\Service\ThemeApplicationService::class
                );
                $record = ThemeApplicationRequestMemo::own(
                    $applications,
                    'website|' . $websiteId . '|' . $websiteCode . '||||v1',
                    ScopeIdentity::MODE_NORMAL,
                    'frontend',
                );
                $themeId = (int)($record['reference']?->themeId ?? 0);
                if ($themeId > 0) {
                    return $themeId;
                }
            } catch (\Throwable) {
            }
        }

        if (\class_exists(\Weline\Theme\Service\ThemeUpdate\ThemeUpdateRuntime::class)) {
            try {
                $active = \Weline\Theme\Service\ThemeUpdate\ThemeUpdateRuntime::active();
                $themeId = \is_array($active) ? (int)($active['theme_id'] ?? 0) : 0;
                if ($themeId > 0) {
                    return $themeId;
                }
            } catch (\Throwable) {
            }
        }

        // QueryBin / ScopeBootstrap may run outside App's ThemeApplicationContext,
        // but the trusted ScopeIdentity is still present. Resolve the Website
        // application chain instead of stamping the module default theme.
        $identity = RequestContext::scopeIdentity();
        if ($identity instanceof ScopeIdentity) {
            try {
                $hierarchy = ObjectManager::getInstance(ScopeHierarchyInterface::class);
                /** @var \Weline\Websites\Api\Theme\ThemeApplicationInterface $applications */
                $applications = ObjectManager::getInstance(
                    \Weline\Websites\Api\Theme\ThemeApplicationInterface::class
                );
                $resolution = $applications->resolve(
                    $hierarchy->chainFromIdentity($identity),
                    $identity->storeMode ?? ScopeIdentity::MODE_NORMAL,
                    'frontend',
                );
                $themeId = (int)($resolution->reference?->themeId ?? 0);
                if ($themeId > 0) {
                    return $themeId;
                }
            } catch (\Throwable) {
            }
        }

        return 0;
    }

    /**
     * Numeric ThemeScopeVersion PK for internal Theme services (injections / bake).
     * Not the storefront wire generation code — use {@see resolve()} / generation identity for FE.
     */
    public function resolvePublishedNumericVersionId(?int $themeId = null, string $pageType = 'homepage'): int
    {
        unset($pageType);
        try {
            if ($themeId === null || $themeId <= 0) {
                $themeId = $this->resolveAppliedThemeId();
            }
            if ($themeId <= 0) {
                $theme = Env::getInstance()->getTheme();
                $themeId = (int)($theme['id'] ?? $theme['theme_id'] ?? 0);
            }
            if ($themeId <= 0) {
                return 0;
            }
            /** @var ThemeScopeVersionService $versions */
            $versions = ObjectManager::getInstance(ThemeScopeVersionService::class);
            foreach ($this->themeIdChain($themeId) as $candidateThemeId) {
                foreach ($this->scopeCandidates($candidateThemeId) as $scope) {
                    $published = $versions->getPublished($candidateThemeId, $scope);
                    if ($published instanceof ThemeScopeVersion && $published->getVersionId() > 0) {
                        return $published->getVersionId();
                    }
                }
            }
        } catch (\Throwable) {
            return 0;
        }

        return 0;
    }

    /**
     * Scope-level storefront generation identity for FE↔BE handshake pairing.
     * Empty id means skip generation enforcement (same spirit as empty deploy stamp).
     *
     * @return array{
     *   themePublishedVersionId: string,
     *   themePublishedVersion: string,
     *   themeId: int,
     *   canonicalScope: string
     * }
     */
    public function resolveGenerationIdentity(?int $themeId = null, string $pageType = 'homepage'): array
    {
        unset($pageType);
        $empty = [
            'themePublishedVersionId' => '',
            'themePublishedVersion' => '',
            'themeId' => 0,
            'canonicalScope' => '',
            'themeCode' => '',
            'versionNumber' => 0,
        ];

        try {
            if ($themeId === null || $themeId <= 0) {
                $themeId = $this->resolveAppliedThemeId();
            }
            if ($themeId <= 0) {
                $theme = Env::getInstance()->getTheme();
                $themeId = (int)($theme['id'] ?? $theme['theme_id'] ?? 0);
            }
            if ($themeId <= 0) {
                return $empty;
            }

            /** @var ThemeScopeVersionService $versions */
            $versions = ObjectManager::getInstance(ThemeScopeVersionService::class);
            foreach ($this->themeIdChain($themeId) as $candidateThemeId) {
                foreach ($this->scopeCandidates($candidateThemeId) as $scope) {
                    $published = $versions->getPublished($candidateThemeId, $scope);
                    if (!$published instanceof ThemeScopeVersion || $published->getVersionId() <= 0) {
                        continue;
                    }

                    $name = \trim((string)($published->getVersionName() ?? ''));
                    if ($name === '') {
                        $name = 'v' . $published->getVersionNumber();
                    }
                    $code = ThemeScopeGenerationCode::fromVersion($published);
                    if ($code === '') {
                        continue;
                    }
                    // TU epoch participates in the wire generation so a batch
                    // promote/rollback changes the FE scope identity even when the
                    // Scope-published version number and deploy build stay the same.
                    $tuEpoch = $this->storefrontTuEpoch($candidateThemeId);
                    if ($tuEpoch > 0) {
                        $code .= '.e' . $tuEpoch;
                    }

                    return [
                        'themePublishedVersionId' => $code,
                        'themePublishedVersion' => $name,
                        'themeId' => $candidateThemeId,
                        'canonicalScope' => (string)$scope,
                        'themeCode' => self::themeCodeFor($candidateThemeId),
                        'versionNumber' => \max(1, $published->getVersionNumber()),
                    ];
                }
            }
        } catch (\Throwable) {
            return $empty;
        }

        return $empty;
    }

    /**
     * 主题 code：WelineTheme.path 的最后一段（如 app/design/{Vendor}/{theme} → {theme}）。
     * 不是 name，也不是 id。
     */
    public function themeCodeFor(int $themeId): string
    {
        if ($themeId < 1) {
            return '';
        }
        try {
            $row = WelineTheme::catalogRow($themeId);
            $path = \str_replace('\\', '/', \trim((string)($row[WelineTheme::schema_fields_PATH] ?? '')));

            return $path === '' ? '' : \basename($path);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Current Theme Update batch epoch for the active storefront pointer.
     * Empty/zero means no TU pointer; the wire generation stays version-only.
     */
    private function storefrontTuEpoch(int $themeId): int
    {
        if (!\class_exists(\Weline\Theme\Service\ThemeUpdate\ThemeUpdateRuntime::class)) {
            return 0;
        }
        try {
            return \Weline\Theme\Service\ThemeUpdate\ThemeUpdateRuntime::epochForTheme($themeId);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return list<int>
     */
    private function themeIdChain(int $themeId): array
    {
        $chain = [];
        $seen = [];
        $candidateId = $themeId;
        while ($candidateId > 0 && !isset($seen[$candidateId])) {
            $seen[$candidateId] = true;
            $chain[] = $candidateId;
            $row = WelineTheme::catalogRow($candidateId);
            $parentId = (int)($row[WelineTheme::schema_fields_PARENT_ID] ?? 0);
            if ($parentId < 1) {
                break;
            }
            $candidateId = $parentId;
        }

        return $chain;
    }

    /**
     * Acceptable storefront generation ids after FPC promote (multi-host / multi-Scope).
     *
     * CLI without Channel RequestContext used to resolve only Global defaults while
     * html-disk Host pages bake Channel-published stamps — that false-failed promote
     * and caused FE「有新版本」reload loops (cookie/API Global ≠ page Channel).
     * Accept any sealed published generation code reachable from Env theme + frontend-bound
     * themes across storefront scope probes (Channel fallback chain included).
     * Also accepts legacy numeric version_id strings baked by pre-code FPC/html-disk.
     *
     * @return array<string, true> map of themePublishedVersionId => true
     */
    public function collectAcceptableStorefrontGenerationIds(): array
    {
        $ids = [];
        $current = \trim((string)($this->resolveGenerationIdentity()['themePublishedVersionId'] ?? ''));
        if ($current !== '') {
            $ids[$current] = true;
        }

        $themeIds = [];
        try {
            $envTheme = Env::getInstance()->getTheme();
            $envId = (int)($envTheme['id'] ?? $envTheme['theme_id'] ?? 0);
            if ($envId > 0) {
                $themeIds[$envId] = true;
            }
        } catch (\Throwable) {
        }
        try {
            if (\class_exists(ThemeApplicationUsageService::class)) {
                /** @var ThemeApplicationUsageService $usage */
                $usage = ObjectManager::getInstance(ThemeApplicationUsageService::class);
                foreach ($usage->frontendBoundThemeIds() as $boundId) {
                    if ($boundId > 0) {
                        $themeIds[$boundId] = true;
                    }
                }
            }
        } catch (\Throwable) {
        }

        /** @var ThemeScopeVersionService $versions */
        $versions = ObjectManager::getInstance(ThemeScopeVersionService::class);
        foreach (\array_keys($themeIds) as $themeId) {
            foreach ($this->themeIdChain((int)$themeId) as $candidateThemeId) {
                foreach ($this->storefrontScopeProbeList((int)$candidateThemeId) as $scope) {
                    try {
                        $published = $versions->getPublished($candidateThemeId, $scope);
                    } catch (\Throwable) {
                        continue;
                    }
                    if (!$published instanceof ThemeScopeVersion || $published->getVersionId() <= 0) {
                        continue;
                    }
                    if ($published->getLifecycle() !== ThemeScopeVersion::LIFECYCLE_SEALED) {
                        continue;
                    }
                    $code = ThemeScopeGenerationCode::fromVersion($published);
                    if ($code !== '') {
                        $ids[$code] = true;
                        $epoch = $this->storefrontTuEpoch($candidateThemeId);
                        if ($epoch > 0) {
                            $ids[$code . '.e' . $epoch] = true;
                        }
                    }
                    $legacy = ThemeScopeGenerationCode::legacyNumericId($published);
                    if ($legacy !== '') {
                        $ids[$legacy] = true;
                    }
                    // Warmup-transition tolerance: also include the most recent N-1
                    // older sealed generations of the same owner quad.
                    try {
                        $recent = $versions->listRecentSealedVersions(
                            $candidateThemeId,
                            $scope,
                            'normal',
                            'frontend',
                            self::ACCEPTABLE_GENERATION_DEPTH,
                        );
                    } catch (\Throwable) {
                        continue;
                    }
                    $epoch = $this->storefrontTuEpoch($candidateThemeId);
                    foreach ($recent as $recentVersion) {
                        if (!$recentVersion instanceof ThemeScopeVersion || $recentVersion->getVersionId() <= 0) {
                            continue;
                        }
                        $recentCode = ThemeScopeGenerationCode::fromVersion($recentVersion);
                        if ($recentCode !== '') {
                            $ids[$recentCode] = true;
                            if ($epoch > 0) {
                                $ids[$recentCode . '.e' . $epoch] = true;
                            }
                        }
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Strict current-generation check for a client-supplied wire id.
     *
     * The request may resolve a different fallback scope than the page that baked the
     * stamp (Channel page vs bare/Global API). Accept only a generation that is the
     * CURRENT published row of some storefront scope for that theme — never an older
     * sealed version, and never a different theme's generation.
     */
    public function isCurrentStorefrontGenerationId(string $clientVersionId): bool
    {
        $clientVersionId = \trim($clientVersionId);
        if ($clientVersionId === ''
            || \preg_match(ThemeScopeGenerationCode::PATTERN, $clientVersionId) !== 1
            || \preg_match('/^t(\d+)\./', $clientVersionId, $matched) !== 1) {
            return false;
        }
        $current = \trim((string)($this->resolveGenerationIdentity()['themePublishedVersionId'] ?? ''));
        if ($current !== '' && \strcasecmp($current, $clientVersionId) === 0) {
            return true;
        }

        $themeId = (int)$matched[1];
        if ($themeId < 1) {
            return false;
        }
        /** @var ThemeScopeVersionService $versions */
        $versions = ObjectManager::getInstance(ThemeScopeVersionService::class);
        foreach ($this->themeIdChain($themeId) as $candidateThemeId) {
            foreach ($this->storefrontScopeProbeList($candidateThemeId) as $scope) {
                try {
                    $published = $versions->getPublished($candidateThemeId, $scope);
                } catch (\Throwable) {
                    continue;
                }
                if (!$published instanceof ThemeScopeVersion || $published->getVersionId() <= 0) {
                    continue;
                }
                $code = ThemeScopeGenerationCode::fromVersion($published);
                if ($code === '') {
                    continue;
                }
                $epoch = $this->storefrontTuEpoch($candidateThemeId);
                if ($epoch > 0) {
                    $code .= '.e' . $epoch;
                }
                if (\strcasecmp($code, $clientVersionId) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Warmup-transition tolerance check for a client-supplied wire id.
     *
     * html-disk multi-generation coexistence: during the post-publish warmup window a
     * visitor may still carry a stamp from a PREVIOUS sealed generation (page not yet
     * re-warmed). Accept the current generation plus the most recent (ACCEPTABLE_GENERATION_DEPTH)
     * sealed versions of the SAME theme ancestor-chain × owner scope quad — never a
     * different theme's generation, never a scope outside the chain, never beyond depth.
     * Promote assertions keep using isCurrentStorefrontGenerationId().
     */
    public const ACCEPTABLE_GENERATION_DEPTH = 3;

    public function isAcceptableStorefrontGenerationId(string $clientVersionId): bool
    {
        $clientVersionId = \trim($clientVersionId);
        if ($clientVersionId === ''
            || \preg_match(ThemeScopeGenerationCode::PATTERN, $clientVersionId) !== 1
            || \preg_match('/^t(\d+)\./', $clientVersionId, $matched) !== 1) {
            return false;
        }
        if ($this->isCurrentStorefrontGenerationId($clientVersionId)) {
            return true;
        }

        $themeId = (int)$matched[1];
        if ($themeId < 1) {
            return false;
        }
        $clientBaseCode = self::versionBaseCode($clientVersionId);
        /** @var ThemeScopeVersionService $versions */
        $versions = ObjectManager::getInstance(ThemeScopeVersionService::class);
        foreach ($this->themeIdChain($themeId) as $candidateThemeId) {
            foreach ($this->storefrontScopeProbeList($candidateThemeId) as $scope) {
                try {
                    $recent = $versions->listRecentSealedVersions(
                        $candidateThemeId,
                        $scope,
                        'normal',
                        'frontend',
                        self::ACCEPTABLE_GENERATION_DEPTH,
                    );
                } catch (\Throwable) {
                    continue;
                }
                foreach ($recent as $version) {
                    if (!$version instanceof ThemeScopeVersion || $version->getVersionId() <= 0) {
                        continue;
                    }
                    $code = ThemeScopeGenerationCode::fromVersion($version);
                    if ($code === '') {
                        continue;
                    }
                    // Compare base version codes (no .e{epoch}): each sealed row was stamped
                    // under the epoch active when it was rendered, not the current epoch.
                    // Appending the current epoch here made previous-epoch pages (and
                    // assist-warm pages rendered under another host's epoch) 409 forever.
                    if (\strcasecmp($code, $clientBaseCode) === 0) {
                        return true;
                    }
                }
            }
        }

        // Path-mounted Channel Scopes (`{website}.{store}.{channel}`, e.g.
        // default.e2e_b2b_commerce.web) are real storefront owners but never appear in
        // storefrontScopeProbeList() (built from frontend Website bindings + Global
        // defaults), so their page stamps used to 409 forever. The wire id itself encodes
        // theme / area / storeMode / sha256(scope) prefix / version number: verify it
        // against the stored published row instead of enumerating Scope strings.
        if ($this->isPublishedStorefrontGenerationCode($clientVersionId)) {
            return true;
        }

        // TU 批次 epoch 容忍：页面烘焙的是「当前已发布的同一 Scope 版本行」（base code 完全一致），
        // 仅尾部 `.e{epoch}` 编译批次后缀与线上当前指针不同（例如 CF 边缘/旧 FPC 叶在 epoch 换代后
        // 仍发 `.e86` HTML，而线上已回到/切到 `.e33`）。该页面的静态包为 hash/平铺路径且会话握手后
        // 绑定客户端自带戳，强行 409 只会让浏览器按当前 page_token 刷新后仍拿到同一旧缓存而陷入死循环。
        // 注意：不同版本号（如 v0 vs v1）、不同主题/Scope 依然拒绝（绝不查 recent 旧密封版本）。
        if ($this->isSameCurrentPublishedBaseCode($clientVersionId)) {
            return true;
        }

        return false;
    }

    /**
     * 去掉尾部 `.e{epoch}` 后的 base 世代编码是否等于该主题某 Scope「当前已发布」行的编码。
     * 无 `.e` 后缀的 id 不属于本容忍分支（交由原有严格/版本窗口逻辑处理）。
     */
    private function isSameCurrentPublishedBaseCode(string $clientVersionId): bool
    {
        $clientBase = (string)\preg_replace('/\.e\d+$/', '', $clientVersionId);
        if ($clientBase === '' || $clientBase === $clientVersionId) {
            return false;
        }
        if (\preg_match('/^t(\d+)\./', $clientVersionId, $matched) !== 1) {
            return false;
        }
        $themeId = (int)$matched[1];
        if ($themeId < 1) {
            return false;
        }

        $currentId = (string)($this->resolveGenerationIdentity()['themePublishedVersionId'] ?? '');
        if ($currentId !== '' && \strcasecmp((string)\preg_replace('/\.e\d+$/', '', $currentId), $clientBase) === 0) {
            return true;
        }

        /** @var ThemeScopeVersionService $versions */
        $versions = ObjectManager::getInstance(ThemeScopeVersionService::class);
        foreach ($this->themeIdChain($themeId) as $candidateThemeId) {
            foreach ($this->storefrontScopeProbeList($candidateThemeId) as $scope) {
                try {
                    $published = $versions->getPublished($candidateThemeId, $scope);
                } catch (\Throwable) {
                    continue;
                }
                if (!$published instanceof ThemeScopeVersion || $published->getVersionId() <= 0) {
                    continue;
                }
                $baseCode = ThemeScopeGenerationCode::fromVersion($published);
                if ($baseCode !== '' && \strcasecmp($baseCode, $clientBase) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Owner-verified fallback for {@see isAcceptableStorefrontGenerationId()}.
     *
     * Finds the sealed CURRENT published row whose generation code equals the client wire
     * id, across every storefront Scope column of the theme ancestor chain. Matching by
     * code (theme + area + storeMode + scope fingerprint + version number) keeps the owner
     * quad check while dropping the assumption that the Scope string is enumerable.
     */
    public static function versionBaseCode(string $code): string
    {
        return (string)\preg_replace('/\.e\d+$/D', '', \trim($code));
    }

    private function isPublishedStorefrontGenerationCode(string $clientVersionId): bool
    {
        $clientBaseCode = self::versionBaseCode($clientVersionId);
        if (\preg_match(
            '/^t(\d+)\.frontend\.([A-Za-z0-9._:+-]{1,32})\.([a-f0-9]{12})\.v(\d+)$/D',
            $clientBaseCode,
            $matched,
        ) !== 1) {
            return false;
        }
        $themeId = (int)$matched[1];
        $storeMode = $matched[2];
        $versionNumber = (int)$matched[4];
        if ($themeId < 1 || $versionNumber < 1) {
            return false;
        }
        /** @var ThemeScopeVersionService $versions */
        $versions = ObjectManager::getInstance(ThemeScopeVersionService::class);
        $model = clone ObjectManager::getInstance(ThemeScopeVersion::class);
        foreach ($this->themeIdChain($themeId) as $candidateThemeId) {
            try {
                $rows = $model->reset()
                    ->where(ThemeScopeVersion::schema_fields_THEME_ID, $candidateThemeId)
                    ->where(ThemeScopeVersion::schema_fields_AREA, 'frontend')
                    ->where(ThemeScopeVersion::schema_fields_STORE_MODE, $storeMode)
                    ->where(ThemeScopeVersion::schema_fields_VERSION_NUMBER, $versionNumber)
                    ->where(ThemeScopeVersion::schema_fields_LIFECYCLE, ThemeScopeVersion::LIFECYCLE_SEALED)
                    ->limit(20)
                    ->select()
                    ->fetchArray();
            } catch (\Throwable) {
                continue;
            }
            foreach (\is_array($rows) ? $rows : [] as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $candidate = clone $model;
                $candidate->setData($row);
                $scope = \trim((string)$candidate->getScope());
                if ($scope === '') {
                    continue;
                }
                try {
                    // Same authority the server stamp uses: selection/flag resolved publish.
                    $published = $versions->getPublished($candidateThemeId, $scope, $storeMode, 'frontend');
                } catch (\Throwable) {
                    continue;
                }
                if (!$published instanceof ThemeScopeVersion
                    || $published->getVersionId() !== $candidate->getVersionId()
                ) {
                    continue;
                }
                $code = ThemeScopeGenerationCode::fromVersion($published);
                if ($code === '') {
                    continue;
                }
                if (\strcasecmp($code, $clientBaseCode) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Storage scopes nearest-first for storefront generation resolve.
     *
     * When RequestContext already has Website/Store/Channel, use that fallback chain.
     * Otherwise (CLI, /api hole-punch without Channel pin, Global-only API) still probe
     * Channel→Store→Website chains from frontend theme bindings so Host html-disk stamps
     * and outbound Cookie/JSON agree — never prefer orphan Global publish over Channel.
     *
     * @return list<string>
     */
    private function scopeCandidates(int $themeId): array
    {
        $list = [];
        $seen = [];
        $push = static function (string $scope) use (&$list, &$seen): void {
            $scope = \trim($scope);
            if ($scope === '' || isset($seen[$scope])) {
                return;
            }
            $seen[$scope] = true;
            $list[] = $scope;
        };

        try {
            $scopeIdentity = RequestContext::scopeIdentity();
            if ($scopeIdentity instanceof ScopeIdentity && !$scopeIdentity->isGlobal()) {
                /** @var ScopeHierarchyInterface $scopes */
                $scopes = ObjectManager::getInstance(ScopeHierarchyInterface::class);
                $context = $scopes->contextFromIdentity($scopeIdentity);
                foreach ($context->fallbackStorageScopes as $storageScope) {
                    $push((string)$storageScope);
                }
            }
        } catch (\Throwable) {
            // CLI / early bootstrap.
        }

        // RequestContext Global / missing: still prefer bound Channel publish over Global.
        $this->pushFrontendBoundChannelFallbackScopes($themeId, $push);

        foreach ($this->defaultStorefrontScopes() as $scope) {
            $push($scope);
        }

        return $list;
    }

    /**
     * RequestContext-independent scopes to probe for promote stamp acceptance.
     * Channel fallback chain must be included — html-disk Host pages bake Channel V.
     *
     * @return list<string>
     */
    private function storefrontScopeProbeList(int $themeId): array
    {
        $list = [];
        $seen = [];
        $push = static function (string $scope) use (&$list, &$seen): void {
            $scope = \trim($scope);
            if ($scope === '' || isset($seen[$scope])) {
                return;
            }
            $seen[$scope] = true;
            $list[] = $scope;
        };

        $this->pushFrontendBoundChannelFallbackScopes($themeId, $push);

        foreach ($this->defaultStorefrontScopes() as $scope) {
            $push($scope);
        }

        return $list;
    }

    /**
     * Push ScopeHierarchy fallback chains for frontend-bound websites as Channel.
     * Uses ScopeIdentity::channel + hierarchy — never hardcode storage scope literals.
     *
     * @param callable(string):void $push
     */
    private function pushFrontendBoundChannelFallbackScopes(int $themeId, callable $push): void
    {
        try {
            if (!\class_exists(ThemeApplicationUsageService::class)) {
                return;
            }
            /** @var ThemeApplicationUsageService $usage */
            $usage = ObjectManager::getInstance(ThemeApplicationUsageService::class);
            $bindings = $usage->frontendWebsiteBindingsByThemeId()[$themeId] ?? [];
            if ($bindings === []) {
                // Unbound theme: still probe default-website Channel (storefront Host bake).
                $bindings = [[
                    'website_id' => 0,
                    'website_code' => 'default',
                ]];
            }
            /** @var ScopeHierarchyInterface $scopes */
            $scopes = ObjectManager::getInstance(ScopeHierarchyInterface::class);
            foreach ($bindings as $binding) {
                $websiteId = (int)($binding['website_id'] ?? -1);
                $websiteCode = \strtolower(\trim((string)($binding['website_code'] ?? '')));
                if ($websiteId < 0 || $websiteCode === '') {
                    continue;
                }
                try {
                    $channel = ScopeIdentity::channel(
                        $websiteId,
                        $websiteCode,
                        'default',
                        'default',
                        ScopeIdentity::MODE_NORMAL,
                    );
                    foreach ($scopes->contextFromIdentity($channel)->fallbackStorageScopes as $storageScope) {
                        $push((string)$storageScope);
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        } catch (\Throwable) {
        }
    }

    /**
     * @return list<string>
     */
    private function defaultStorefrontScopes(): array
    {
        return [
            'default.__store__.default',
            'default.__website__.default',
            'default.default.default',
        ];
    }
}
