<?php

declare(strict_types=1);

namespace Weline\Theme\Service\LayoutEntity;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Model\ThemeScopeVersion;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\ThemePlaceableRegistry;
use Weline\Theme\Service\ThemeResourceCatalog;

/** Builds ordinary derived PHTML. The save coordinator publishes complete candidate groups. */
final class ThemeLayoutEntityMaterializer
{
    public function __construct(
        private readonly ThemeLayoutEntityPaths $paths,
        private readonly ThemeLayoutSlotTreeBuilder $slotTree,
        private readonly ThemeLayoutEntityConfigStore $configStore,
    ) {}

    /** Discover source-owned containers before version-specific theme/locale configuration is frozen. */
    public function discoverPageNativeOwners(ThemeVersionIdentity $identity, string $layoutType, string $layoutOption, array $nodes): array
    {
        foreach ($nodes as $node) {
            if (is_array($node) && ($node['widget_code'] ?? '') === '__no_widget_placements__') { return $nodes; }
        }
        $origin = (new ThemeLayoutEntityDocumentShellBaker())->resolveLayoutAbsolutePath($layoutType, $identity->area, $layoutOption, $identity->themeId);
        return (new LayoutRelationCompiler(null, $this->loadTheme($identity)))->discoverNativeOwners($this->readSource($origin), $nodes);
    }

    /** @return array<string,string> Absolute PHTML path => complete source bytes, with no writes. */
    public function candidatePage(
        ThemeVersionIdentity $identity,
        string $layoutIdentityHash,
        string $structureKey,
        array $contentNodes,
        array $pageConfigByUid,
        string $pageType = '',
        string $layoutOption = 'default',
        string $targetType = 'global',
        ?int $targetId = null,
        array $localeOverrides = [],
        array $templateParams = [],
    ): array {
        $layoutType = $this->paths->layoutRoutePath(trim($pageType) !== '' ? $pageType : $layoutIdentityHash);
        $path = $this->paths->pageLayoutPhtml($identity, $layoutType, $layoutOption, $targetType, $targetId);
        $origin = (new ThemeLayoutEntityDocumentShellBaker())->resolveLayoutAbsolutePath($layoutType, $identity->area, $layoutOption, $identity->themeId);
        $theme = $this->loadTheme($identity);
        $this->assertThemeSourcePrecedence($this->assertionTheme($identity, $theme), $identity->area, 'layouts',
            [[$layoutType, $layoutOption]], $origin, 'page:' . $layoutType . '/' . $layoutOption);
        $source = $this->readSource($origin);
        $dependencyResolver = new ThemeLayoutTemplateDependencies();
        $dependencies = $dependencyResolver->moduleSources($source, $theme, $identity->area);
        $nodes = $this->selectNodes($contentNodes, false);
        $nodes = $this->resolvedNodes($nodes, $pageConfigByUid, $identity, $layoutOption, $targetType, $targetId, $layoutType);
        $source = (new LayoutRelationCompiler(null, $theme))->compile($source, $nodes, [], $localeOverrides, $identity);
        $localeMeta = [];
        foreach ($localeOverrides as $locale => $configs) {
            if (is_array($configs['layout'] ?? null)) { $localeMeta[$locale] = $configs['layout']; }
        }
        $source = $this->withTemplateParams($source, $templateParams, $localeMeta);
        // Global regions are appended additively: the layout keeps every byte it authored,
        // only the three render calls are inserted. A layout that lost <head>/<body> throws
        // here on purpose, so the bake fails instead of shipping a page without global content.
        $source = \Weline\Framework\Manager\ObjectManager::getInstance(
            \Weline\Theme\Region\GlobalRegionSourceRewriter::class
        )->rewrite($source);
        $candidates = [$path => $this->metadata($source, [
            'origin' => $origin, 'identity' => $identity->toArray(),
            'layout_type' => $layoutType, 'layout_option' => $layoutOption,
            'target_type' => $targetType, 'target_id' => $targetId,
            // Must stay exactly ThemeLayoutEntityPageInputDigest::forOrigin($origin):
            // ThemeLayoutEntityRequestSolidifyGate::derivedPageOriginStale() compares this
            // against forOrigin() alone, so appending anything here marks every page
            // permanently stale and pins the storefront to the source-template fallback.
            'input_digest' => ThemeLayoutEntityPageInputDigest::forOrigin($origin),
        ])];
        $visited = [];
        while ($dependencies !== []) {
            $logical = array_key_first($dependencies);
            $dependency = $dependencies[$logical];
            unset($dependencies[$logical]);
            if (isset($visited[$logical])) { continue; }
            $visited[$logical] = true;
            $original = $this->readSource($dependency['origin']);
            $dependencies += $dependencyResolver->moduleSources($original, $theme, $identity->area);
            $body = (new LayoutRelationCompiler(null, $theme))->compile($original, $nodes, [], $localeOverrides, $identity); // nodes already stamped with layout_type/option
            $dependencyPath = $this->paths->pageSourcePhtml($identity, $layoutType, $layoutOption, $logical, $targetType, $targetId);
            $candidates[$dependencyPath] = $this->metadata($body, [
                'origin' => $dependency['origin'], 'identity' => $identity->toArray(),
                'resource_type' => 'page_dependency', 'logical_path' => $logical,
                'layout_type' => $layoutType, 'layout_option' => $layoutOption,
                'target_type' => $targetType, 'target_id' => $targetId,
            ]);
        }
        return $candidates;
    }

    public function materializePage(
        ThemeVersionIdentity $identity,
        string $layoutIdentityHash,
        string $structureKey,
        array $contentNodes,
        array $pageConfigByUid,
        string $pageType = '',
        string $layoutOption = 'default',
        string $targetType = 'global',
        ?int $targetId = null,
        array $localeOverrides = [],
        array $templateParams = [],
    ): string {
        $candidates = $this->candidatePage($identity, $layoutIdentityHash, $structureKey, $contentNodes, $pageConfigByUid,
            $pageType, $layoutOption, $targetType, $targetId, $localeOverrides, $templateParams);
        (new ThemeLayoutEntityBatchPublisher())->publish($identity, $candidates);
        return (string)array_key_first($candidates);
    }

    /** @param array<string,string> $partialOptions @param array<string,array> $partialParams @return array<string,string> */
    public function candidateChrome(ThemeScopeVersion $version, array $localeOverrides = [], array $partialOptions = [], array $partialParams = []): array
    {
        $identity = $version->toVersionIdentity();
        $theme = $this->loadTheme($identity);
        $resources = ObjectManager::getInstance(ThemeResourceCatalog::class)->getResources('partials', $identity->area, $theme);
        $partialOptions = $partialOptions !== [] ? $partialOptions : ['header' => 'default', 'footer' => 'default'];
        $nodes = $this->resolvedNodes($this->selectNodes($version->getChromePayload(), true), [], $identity);
        $candidates = [];
        $dependencies = [];
        foreach ($partialOptions as $type => $option) {
            $type = (string)$type;
            $option = trim((string)$option) !== '' ? (string)$option : 'default';
            $resource = $resources['partials/' . $type . '/' . $option]
                ?? $resources['partials/' . $type . '/default'] ?? null;
            $origin = is_array($resource) ? (string)($resource['file_path'] ?? '') : '';
            if ($origin === '' || !is_file($origin)) {
                // 回退：主题目录解析不到时，落到 Theme 模块基础层的同名 partial
                // （Default 默认主题等「模块默认主题」没有独立设计目录时会发生）。
                $roots = [];
                try {
                    $root = (string)(Env::getInstance()->getModuleInfo('Weline_Theme')['base_path'] ?? '');
                    if ($root !== '') {
                        $roots[] = rtrim($root, '/\\');
                    }
                } catch (\Throwable) {
                    // ignore: fall through to path-based candidates
                }
                if (defined('BP')) {
                    $roots[] = rtrim(BP, '/\\') . DS . 'app' . DS . 'code' . DS . 'Weline' . DS . 'Theme';
                }
                foreach (array_unique($roots) as $rootBase) {
                    foreach ([$identity->area, 'frontend'] as $area) {
                        foreach ([$option, 'default'] as $candidateOption) {
                            $candidate = $rootBase . DS . 'view' . DS . 'theme' . DS . $area
                                . DS . 'partials' . DS . $type . DS . $candidateOption . '.phtml';
                            if (is_file($candidate)) {
                                $origin = $candidate;
                                break 3;
                            }
                        }
                    }
                }
            }
            if ($origin === '' || !is_file($origin)) {
                if ($identity->area === 'backend') {
                    // 后台主题没有 storefront 的 header partial（如 header/default）；
                    // 缺失时跳过该 partial，不能让整条发布/固化流水线失败。
                    if (\function_exists('w_log_warning')) {
                        \w_log_warning('Theme partial source missing (backend, skipped): ' . $type . '/' . $option);
                    }
                    continue;
                }
                throw new \RuntimeException('theme_partial_source_missing: ' . $type . '/' . $option);
            }
            $this->assertThemeSourcePrecedence($this->assertionTheme($identity, $theme), $identity->area, 'partials',
                [[$type, $option]], $origin, 'partial:' . $type . '/' . $option);
            $original = $this->readSource($origin);
            $dependencies += (new ThemeLayoutTemplateDependencies())->partialSources($original, $origin, $resources, $identity->area);
            $source = (new LayoutRelationCompiler(null, $theme))->compile($original, $nodes, [], $localeOverrides, $identity);
            $localeParams = [];
            foreach ($localeOverrides as $locale => $configs) {
                if (is_array($configs['partials.' . $type] ?? null)) { $localeParams[$locale] = $configs['partials.' . $type]; }
            }
            $source = $this->withTemplateParams($source, is_array($partialParams[$type] ?? null) ? $partialParams[$type] : [], $localeParams);
            $candidates[$this->paths->partialPhtml($identity, $type, $option)] = $this->metadata($source, [
                'origin' => $origin, 'identity' => $identity->toArray(), 'resource_type' => 'partial',
                'partial_type' => $type, 'partial_option' => $option,
                'input_digest' => ThemeLayoutEntityPageInputDigest::forOrigin($origin),
            ]);
        }
        // Keep the original fetch and its PHP/Hook conditions in place. Only the
        // dependency's source is replaced by another ordinary derived PHTML.
        $visited = [];
        while ($dependencies !== []) {
            $key = array_key_first($dependencies);
            $resource = $dependencies[$key];
            unset($dependencies[$key]);
            if (isset($visited[$key])) { continue; }
            $visited[$key] = true;
            $relative = substr($key, strlen('partials/'));
            $split = strrpos($relative, '/');
            $type = substr($relative, 0, $split);
            $option = substr($relative, $split + 1);
            $path = $this->paths->partialPhtml($identity, $type, $option);
            if (isset($candidates[$path])) { continue; }
            $origin = (string)$resource['file_path'];
            $this->assertThemeSourcePrecedence($this->assertionTheme($identity, $theme), $identity->area, 'partials',
                [[$type, $option]], $origin, 'partial_dep:' . $type . '/' . $option);
            $original = $this->readSource($origin);
            $dependencies += (new ThemeLayoutTemplateDependencies())->partialSources($original, $origin, $resources, $identity->area);
            $source = (new LayoutRelationCompiler(null, $theme))->compile($original, $nodes, [], $localeOverrides, $identity);
            $candidates[$path] = $this->metadata($source, [
                'origin' => $origin, 'identity' => $identity->toArray(), 'resource_type' => 'partial_dependency',
                'partial_type' => $type, 'partial_option' => $option,
                'input_digest' => ThemeLayoutEntityPageInputDigest::forOrigin($origin),
            ]);
        }
        return $candidates;
    }

    public function materializeChrome(ThemeScopeVersion $version, array $localeOverrides = [], array $partialOptions = [], array $partialParams = []): string
    {
        $candidates = $this->candidateChrome($version, $localeOverrides, $partialOptions, $partialParams);
        (new ThemeLayoutEntityBatchPublisher())->publish($version->toVersionIdentity(), $candidates);
        return (string)array_key_first($candidates);
    }

    /** Compatibility entry: configuration changes now regenerate the actual PHTML. */
    public function bustChromeRenderedSnapshots(ThemeScopeVersion $version): void
    {
        $this->materializeChrome($version);
    }

    /** Keep descendants with their owning parent even when the child's slot name is not a chrome alias. */
    private function selectNodes(array $nodes, bool $chrome): array
    {
        $chromeNodes = $this->slotTree->filterChromeNodes($nodes);
        $indexed = [];
        foreach ($nodes as $key => $node) {
            if (is_array($node)) { $indexed[(string)($node['node_uid'] ?? $key)] = $node; }
        }
        $selected = [];
        foreach ($indexed as $uid => $node) {
            if (($node['widget_code'] ?? '') === '__no_widget_placements__') { $selected[$uid] = $node; continue; }
            $owner = $uid;
            $seen = [];
            while (!empty($indexed[$owner]['parent_uid']) && isset($indexed[(string)$indexed[$owner]['parent_uid']])) {
                if (isset($seen[$owner])) { throw new \RuntimeException('theme_layout_node_parent_cycle'); }
                $seen[$owner] = true;
                $owner = (string)$indexed[$owner]['parent_uid'];
            }
            if (isset($chromeNodes[$owner]) === $chrome) { $selected[$uid] = $node; }
        }
        return $selected;
    }

    /** Definitions supply code defaults once; all saved owner/locale parameters are supplied by the snapshot caller. */
    public function resolveNodeConfigurations(array $nodes, ThemeVersionIdentity $identity, string $option = 'default', string $targetType = 'global', ?int $targetId = null): array
    {
        $configs = [];
        foreach ($this->resolvedNodes($nodes, [], $identity, $option, $targetType, $targetId) as $node) {
            $configs[(string)$node['node_uid']] = $node['config'];
        }
        return $configs;
    }

    private function resolvedNodes(array $nodes, array $configs, ThemeVersionIdentity $identity, string $option = 'default', string $targetType = 'global', ?int $targetId = null, string $layoutType = ''): array
    {
        $registry = ObjectManager::getInstance(ThemePlaceableRegistry::class);
        $theme = $this->loadTheme($identity);
        $layoutType = \trim($layoutType);
        $option = \trim($option) !== '' ? \trim($option) : 'default';
        $layoutName = $layoutType !== '' ? ($layoutType . '.' . $option) : $option;
        foreach ($nodes as $uid => &$node) {
            $node['node_uid'] = (string)($node['node_uid'] ?? $uid);
            $stored = $configs[$node['node_uid']] ?? $node;
            $config = is_array($stored['config'] ?? null) ? $stored['config'] : (isset($configs[$node['node_uid']]) ? $stored : []);
            $definition = $registry->find((string)($node['widget_module'] ?? ''), (string)($node['widget_type'] ?? ''), (string)($node['widget_code'] ?? ''), $theme, $identity->area);
            $defaults = [];
            foreach ($definition?->params ?? [] as $key => $param) {
                $name = is_string($key) ? $key : (string)($param['param_name'] ?? $param['key'] ?? $param['name'] ?? '');
                if ($name !== '' && is_array($param) && array_key_exists('default', $param)) { $defaults[$name] = $param['default']; }
            }
            $node['_explicit_config'] = is_array($config) ? $config : [];
            $node['config'] = array_replace($defaults, $definition?->defaultConfig ?? [], $node['_explicit_config']);
            foreach ($definition?->params ?? [] as $key => $param) {
                $name = is_string($key) ? $key : (string)($param['param_name'] ?? $param['key'] ?? $param['name'] ?? '');
                $value = $node['config'][$name] ?? null;
                if (!is_array($param) || !is_string($value) || trim($value) === ''
                    || (strtolower((string)($param['type'] ?? '')) !== 'array' && !is_array($param['default'] ?? null))) { continue; }
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) { $node['config'][$name] = $decoded; }
            }
            $node['layout_option'] = $option;
            if ($layoutType !== '') {
                $node['layout_type'] = $layoutType;
            }
            $node['layout_name'] = $layoutName;
            $node['scope'] = $identity->canonicalScope;
            $node['target_type'] = $targetType;
            $node['target_id'] = $targetId;
        }
        unset($node);
        return $nodes;
    }

    /**
     * A theme's own design-layer file for a logical resource must win over parent
     * themes and module defaults. Resolution reads shared chain caches; a stale or
     * foreign-theme resolution once rebuilt hanfu scope entities against the
     * Default theme's module tree while provenance still claimed theme_id=hanfu.
     * Assert the invariant here so a bad source fails the build instead of
     * publishing silently.
     *
     * Only the exact requested (type, option) pair is asserted: resolver fallback
     * pairs are different logical keys where a module/parent source may
     * legitimately win, so they must not participate.
     *
     * @param list<array{0:string,1:string}> $candidates [type, option] pairs to check
     */
    private function assertThemeSourcePrecedence(
        ?WelineTheme $theme,
        string $area,
        string $kind,
        array $candidates,
        string $origin,
        string $label,
    ): void {
        if (!$theme instanceof WelineTheme || $origin === '') {
            return;
        }
        $basePath = rtrim(str_replace('\\', '/', (string)$theme->getPath()), '/');
        if ($basePath === '') {
            return;
        }
        $area = strtolower(trim($area)) !== '' ? strtolower(trim($area)) : 'frontend';
        $expected = null;
        foreach ($candidates as [$type, $option]) {
            $type = trim(str_replace('\\', '/', (string)$type), '/');
            $option = trim((string)$option) !== '' ? trim((string)$option) : 'default';
            if ($type === '') {
                continue;
            }
            $rel = $kind . '/' . $type . '/' . $option . '.phtml';
            foreach (['', '/theme', '/view/theme'] as $structure) {
                $candidate = $basePath . $structure . '/' . $area . '/' . $rel;
                if (is_file($candidate)) {
                    $expected = $candidate;
                    break 2;
                }
            }
        }
        if ($expected === null) {
            return;
        }
        $originReal = realpath($origin);
        $expectedReal = realpath($expected);
        if ($originReal === false || $expectedReal === false) {
            return;
        }
        // Only project source trees participate: synthetic fixture origins
        // (temp dirs, in-memory stubs) are not resolver output and cannot
        // violate source precedence.
        $projectRoot = realpath(defined('BP') ? BP : '');
        if (!is_string($projectRoot) || $projectRoot === '' || !str_starts_with($originReal, $projectRoot . DIRECTORY_SEPARATOR)) {
            return;
        }
        if ($originReal !== $expectedReal) {
            // D-FW-02/03 取证捕获（常驻）：violation 本身就是 writer 活动的终局证据。
            // probeLog 由 /tmp/dfw02-probe-armed 文件门控，未布控时零成本早退。
            // D-FW-06b 警钟规则：经 method_exists 守卫的 probeEmit——快照缺探针
            // 方法时裸调用是 Error 级 fatal，violation 本身必须仍按 RuntimeException 抛出。
            self::probeEmit('VIOLATION', [
                'label' => $label,
                'theme_id' => (int)$theme->getId(),
                'theme_path' => (string)$theme->getPath(),
                'expected' => $expected,
                'resolved' => $origin,
            ]);
            throw new \RuntimeException(
                'theme_layout_source_override_violation: ' . $label
                . ' theme_id=' . (int)$theme->getId()
                . ' expected=' . $expected
                . ' resolved=' . $origin
            );
        }
    }

    private function loadTheme(ThemeVersionIdentity $identity): ?WelineTheme
    {
        $theme = clone ObjectManager::getInstance(WelineTheme::class);
        $theme->clearData()->clearQuery()->load($identity->themeId);
        return (int)$theme->getId() === $identity->themeId ? $theme : null;
    }

    /**
     * Theme row for source-precedence assertions: prefers the catalog row so the
     * check still works when the loaded model is unavailable, and stays a no-op
     * for unknown/theme-less identities (module-default entities).
     */
    private function assertionTheme(ThemeVersionIdentity $identity, ?WelineTheme $theme): ?WelineTheme
    {
        if ($theme instanceof WelineTheme && (int)$theme->getId() === $identity->themeId) {
            return $theme;
        }
        try {
            $row = WelineTheme::catalogRow($identity->themeId);
            if ($row === []) {
                return null;
            }
            $catalogTheme = ObjectManager::make(WelineTheme::class)->setData($row);
            return (int)$catalogTheme->getId() === $identity->themeId ? $catalogTheme : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function readSource(string $path): string
    {
        $source = file_get_contents($path);
        if (!is_string($source)) { throw new \RuntimeException('theme_layout_source_unreadable: ' . $path); }
        // Design themes that rewrite footer and drop float destinations still need
        // storefront-float-* shells for required default_injections at bake time.
        $norm = str_replace('\\', '/', $path);
        if (str_contains($norm, '/partials/footer/') || str_contains($norm, '/partials/footer\\')) {
            $source = StorefrontFloatLayerHost::ensureInSourceTemplate($source);
        }

        return $source;
    }

    private function withTemplateParams(string $source, array $params, array $localeParams = []): string
    {
        if ($params === [] && $localeParams === []) { return $source; }
        $expression = var_export($params, true);
        if ($localeParams !== []) {
            $cases = [];
            foreach ($localeParams as $locale => $values) {
                $cases[] = var_export(strtolower(str_replace('-', '_', (string)$locale)), true) . ' => ' . var_export($values, true);
            }
            $expression = 'match (strtolower(str_replace(\'-\', \'_\', \\Weline\\Theme\\Helper\\WidgetI18n::storefrontLocale()))) { '
                . implode(', ', $cases) . ', default => ' . $expression . ' }';
        }
        $php = '$this->setData(\'meta\', array_replace((array)$this->getData(\'meta\'), ' . $expression . '));';
        if (preg_match('/\A<\?php\b/', $source) === 1) {
            $rest = substr($source, 5);
            // Comments may precede declare; keep strict_types PHP's first statement.
            if (preg_match('~\A(?:\s+|/\*.*?\*/|//[^\n]*\n|\#[^\n]*\n)*(declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;)~s', $rest, $match) === 1) {
                $offset = 5 + strlen($match[0]);
                return substr($source, 0, $offset) . "\n" . $php . substr($source, $offset);
            }
            return '<?php ' . $php . $rest;
        }
        return '<?php ' . $php . ' ?>' . $source;
    }

    private function metadata(string $source, array $metadata): string
    {
        $comment = '/* weline-source:' . base64_encode(json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . ' */';
        if (preg_match('/\A<\?php\b/', $source) === 1) {
            return '<?php ' . $comment . substr($source, 5);
        }
        return '<?php ' . $comment . ' ?>' . $source;
    }

    /**
     * 部署快照漂移守卫（2026-11-28 生产实证 e554 全站 500，D-FW-06b 警钟规则）：
     * probeLog 是 ThemeDirectoryResolver 的后加取证方法，部署快照上的 resolver
     * 可能没有它——裸调用是 Error 级 fatal。方法缺失/判定异常即静默跳过，
     * 发射本体整体 try/catch：探针是纯取证设施，绝不允许弄坏烘焙/请求。
     */
    private static function probeEmit(string $event, array $data): void
    {
        try {
            static $available = null;
            if ($available === null) {
                try {
                    $available = \method_exists(\Weline\Theme\Service\ThemeDirectoryResolver::class, 'probeArmed')
                        && \method_exists(\Weline\Theme\Service\ThemeDirectoryResolver::class, 'probeLog');
                } catch (\Throwable) {
                    $available = false;
                }
            }
            if (!$available) {
                return;
            }
            \Weline\Theme\Service\ThemeDirectoryResolver::probeLog($event, $data);
        } catch (\Throwable) {
        }
    }
}
