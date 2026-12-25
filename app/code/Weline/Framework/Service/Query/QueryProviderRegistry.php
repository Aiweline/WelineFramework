<?php
declare(strict_types=1);

namespace Weline\Framework\Service\Query;

use Weline\Framework\Compilation\CompiledPhpRegistry;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Extends\ExtendsData;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Service\Query\Provider\DefaultCrudProvider;
use Weline\Framework\Service\Query\Provider\QueryProviderInterface;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\ProcessSharedInterface;


class QueryProviderRegistry implements ProcessSharedInterface
{
    public const COMPILED_REGISTRY_FILE = BP . 'generated' . DS . 'framework' . DS . 'query_providers.php';

    /** @var array<string, QueryProviderInterface> */
    private array $providers = [];

    private ?\WeakMap $fiberProviders = null;

    /** @var array<string, array{class_name:string, source_file:string}> */
    private array $providerDefinitions = [];

    /** @var array<int, array{class_name:string, source_file:string}> */
    private array $deferredDefinitions = [];

    private bool $definitionsLoaded = false;

    /** @var array<string, list<array<string, mixed>>> */
    private static array $descriptorCache = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $operationDescriptorCache = [];

    /** @var array<string, array{providers:array, operations:array, summaries:array}> */
    private static array $externalAreaCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $compiledDescriptors = [];

    /** @var list<array<string, mixed>> */
    private array $compiledDescriptorList = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $compiledOperations = [];

    /** @var array<string, array{providers:array, operations:array, summaries:array}> */
    private array $compiledExternalAreas = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $compiledExternalDescriptorLists = [];

    private bool $compiledDescriptorIndexLoaded = false;

    /** mtime of COMPILED_REGISTRY_FILE when compiled index was last loaded (WLS hot-reload). */
    private ?int $compiledFileMtime = null;

    /**
     * Process-wide compiled registry payload. ObjectManager may construct multiple
     * QueryProviderRegistry instances; each must NOT re-include the multi-MB
     * query_providers.php (c1000 Workers OOM at ~1G on second include).
     *
     * @var array{
     *     providers:array<string, array{class_name:string, source_file:string}>,
     *     deferred:list<array{class_name:string, source_file:string}>,
     *     descriptors:array<string, array<string, mixed>>,
     *     operations:array<string, array<string, array<string, mixed>>>,
     *     external_areas:array<string, array{providers:array, operations:array, summaries:array}>
     * }|null
     */
    private static ?array $processCompiledRegistry = null;

    private static bool $processCompiledLoaded = false;

    private ?BinQueryDescriptorAttributeResolver $binQueryAttributeResolver = null;

    private function loadDefinitions(): void
    {
        if ($this->definitionsLoaded) {
            // Stale compiled registry (framework:compile while Worker is live):
            // do NOT reset+re-include the multi-MB query_providers.php in-process.
            // Under c1000 that path OOMs Workers (SessionProtocol / query_providers
            // include) and collapses the fleet. Keep the boot-time map; a recycle
            // or server:reload starts a new Worker that loads the new file once.
            return;
        }

        $compiled = $this->loadCompiledDefinitions();
        if ($compiled !== null) {
            $this->providerDefinitions = $compiled['providers'];
            $this->deferredDefinitions = $compiled['deferred'];
            $this->compiledDescriptors = $compiled['descriptors'];
            $this->compiledDescriptorList = \array_values($compiled['descriptors']);
            $this->compiledOperations = $compiled['operations'];
            $this->compiledExternalAreas = $compiled['external_areas'];
            foreach ($compiled['external_areas'] as $area => $areaIndex) {
                $this->compiledExternalDescriptorLists[$area] = \array_values($areaIndex['providers']);
            }
            $this->compiledDescriptorIndexLoaded = true;
            $this->compiledFileMtime = $this->compiledRegistryFileMtime();
            $this->definitionsLoaded = true;
            return;
        }
        if ($this->compiledRegistryRequired()) {
            throw new \RuntimeException(
                'Compiled QueryProvider registry is required. Run: php bin/w framework:compile',
            );
        }

        // Development/migration bridge only. Compiled registries include this
        // definition, so PROD/WLS descriptor reads never instantiate it.
        $this->providerDefinitions['crud'] = [
            'class_name' => DefaultCrudProvider::class,
            'source_file' => __DIR__ . DS . 'Provider' . DS . 'DefaultCrudProvider.php',
        ];

        $queryPathPrefix = 'extends/module/weline_framework/query/';
        $extendedBy = ExtendsData::getExtendedBy('Weline_Framework');
        foreach ($extendedBy as $extensions) {
            foreach ($extensions as $extension) {
                $relativePath = str_replace('\\', '/', (string)($extension['relative_path'] ?? ''));
                if (!str_starts_with(strtolower($relativePath), $queryPathPrefix)) {
                    continue;
                }

                $sourceFile = (string)($extension['source_file'] ?? '');
                $className = $this->resolveClassName($extension);
                if ($className === null) {
                    continue;
                }

                $providerName = $this->resolveProviderNameFromSourceFile($sourceFile);
                $definition = [
                    'class_name' => $className,
                    'source_file' => $sourceFile,
                ];

                if ($providerName === null || $providerName === '') {
                    $this->deferredDefinitions[] = $definition;
                    continue;
                }

                $this->providerDefinitions[$providerName] = $definition;
            }
        }

        $this->definitionsLoaded = true;
    }

    private function compiledRegistryFileMtime(): int
    {
        \clearstatcache(true, self::COMPILED_REGISTRY_FILE);
        if (!\is_file(self::COMPILED_REGISTRY_FILE)) {
            return 0;
        }

        return (int)(@\filemtime(self::COMPILED_REGISTRY_FILE) ?: 0);
    }

    private function loadCompiledDefinitions(): ?array
    {
        if (self::$processCompiledLoaded) {
            return self::$processCompiledRegistry;
        }

        // Once per process via CompiledPhpRegistry — ObjectManager may spin multiple
        // registry instances; never re-include the multi-MB query_providers.php.
        $registry = CompiledPhpRegistry::load(self::COMPILED_REGISTRY_FILE);
        $valid = is_array($registry)
            && ($registry['format'] ?? null) === QueryProviderCompiler::FORMAT_VERSION
            && is_array($registry['providers'] ?? null)
            && is_array($registry['deferred'] ?? null)
            && is_array($registry['descriptors'] ?? null)
            && is_array($registry['operations'] ?? null)
            && is_array($registry['external_areas'] ?? null);
        if (!$valid) {
            self::$processCompiledLoaded = true;
            self::$processCompiledRegistry = null;
            if (!$this->compiledRegistryRequired()) {
                return null;
            }
            throw new \RuntimeException(
                'Compiled QueryProvider registry is invalid. Re-run: php bin/w framework:compile',
            );
        }

        foreach (['frontend', 'backend'] as $area) {
            $areaIndex = $registry['external_areas'][$area] ?? null;
            if (!is_array($areaIndex)
                || !is_array($areaIndex['providers'] ?? null)
                || !is_array($areaIndex['operations'] ?? null)
                || !is_array($areaIndex['summaries'] ?? null)
            ) {
                self::$processCompiledLoaded = true;
                self::$processCompiledRegistry = null;
                if (!$this->compiledRegistryRequired()) {
                    return null;
                }
                throw new \RuntimeException(
                    'Compiled QueryProvider area index is invalid. Re-run: php bin/w framework:compile',
                );
            }
        }

        $shaped = [
            'providers' => $registry['providers'],
            'deferred' => array_values($registry['deferred']),
            'descriptors' => $registry['descriptors'],
            'operations' => $registry['operations'],
            'external_areas' => $registry['external_areas'],
        ];
        self::$processCompiledLoaded = true;
        self::$processCompiledRegistry = $shaped;

        return $shaped;
    }

    private function compiledRegistryRequired(): bool
    {
        if (defined('WLS_MODE') && WLS_MODE) {
            return true;
        }
        if (defined('PROD') && PROD) {
            return true;
        }
        return defined('DEV') && !DEV;
    }

    private function resolveClassName(array $extension): ?string
    {
        $fromScan = trim((string)($extension['class_name'] ?? ''));
        if ($fromScan !== '') {
            return $fromScan;
        }

        $sourceFile = (string)($extension['source_file'] ?? '');
        if ($sourceFile === '' || !file_exists($sourceFile)) {
            return null;
        }

        $content = file_get_contents($sourceFile);
        if ($content === false) {
            return null;
        }

        $namespace = null;
        if (preg_match('/namespace\s+([^;]+);/', $content, $matches)) {
            $namespace = trim($matches[1]);
        }

        $class = null;
        if (preg_match('/class\s+(\w+)/', $content, $matches)) {
            $class = $matches[1];
        }

        if ($namespace !== null && $class !== null) {
            return $namespace . '\\' . $class;
        }

        return null;
    }

    private function resolveProviderNameFromSourceFile(string $sourceFile): ?string
    {
        if ($sourceFile === '' || !file_exists($sourceFile)) {
            return null;
        }

        $content = file_get_contents($sourceFile);
        if ($content === false) {
            return null;
        }

        if (preg_match('/function\s+getProviderName\s*\(\)\s*:\s*string\s*\{.*?return\s+[\'\"]([^\'\"]+)[\'\"]\s*;/si', $content, $matches)) {
            $providerName = trim((string)($matches[1] ?? ''));
            return $providerName !== '' ? $providerName : null;
        }

        return null;
    }

    private function instantiateProviderDefinition(array $definition): ?QueryProviderInterface
    {
        $className = $definition['class_name'];
        $sourceFile = $definition['source_file'];

        if (!class_exists($className, false) && $sourceFile !== '' && file_exists($sourceFile)) {
            require_once $sourceFile;
        }

        if (!class_exists($className)) {
            return null;
        }

        $this->registerRequestModuleFromSourceFile($sourceFile);

        try {
            $instance = ObjectManager::getInstance($className);
            return $instance instanceof QueryProviderInterface ? $instance : null;
        } catch (\Throwable $e) {
            $this->logLoadFailure($className, $sourceFile, $e);
            return null;
        }
    }

    private function registerRequestModuleFromSourceFile(string $sourceFile): void
    {
        $moduleName = $this->resolveModuleNameFromSourceFile($sourceFile);
        if ($moduleName === '') {
            return;
        }

        try {
            ObjectManager::getInstance(Request::class)->addModule($moduleName);
        } catch (\Throwable) {
        }
    }

    private function resolveModuleNameFromSourceFile(string $sourceFile): string
    {
        $path = \str_replace('\\', '/', $sourceFile);
        if (!\preg_match('~/app/code/([^/]+)/([^/]+)/~i', $path, $matches)) {
            return '';
        }

        $vendor = \trim((string)($matches[1] ?? ''));
        $module = \trim((string)($matches[2] ?? ''));
        if ($vendor === '' || $module === '') {
            return '';
        }

        return $vendor . '_' . $module;
    }

    private function logLoadFailure(string $className, string $sourceFile, \Throwable $e): void
    {
        if (!function_exists('w_log_error')) {
            return;
        }

        // error poziom celowo: warning z kanałem query_provider nie trafia do żadnego
        // pliku (2026-11-29: ArgumentCountError w compiled_factories po zmianie
        // konstruktora był niewidoczny, objaw = „未注册的查询器” dla całego providera).
        w_log_error(
            (string)__('QueryProvider load failed and was skipped: %{1} - %{2}', [$className, $e->getMessage()]),
            ['class' => $className, 'file' => $sourceFile, 'exception' => get_class($e)],
            'query_provider'
        );
    }

    private function currentProviders(): array
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return $this->providers;
        }
        return $this->fiberProviders[$fiber] ?? [];
    }

    private function storeProviders(array $providers): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            $this->providers = $providers;
            return;
        }
        $this->fiberProviders ??= FiberTeardown::registerStore(new \WeakMap());
        $this->fiberProviders[$fiber] = $providers;
    }

    private function instantiateNamedProvider(string $providerName): ?QueryProviderInterface
    {
        $providers = $this->currentProviders();
        if (isset($providers[$providerName])) {
            return $providers[$providerName];
        }

        $definition = $this->providerDefinitions[$providerName] ?? null;
        if ($definition === null) {
            return $this->resolveDeferredProvider($providerName);
        }

        $instance = $this->instantiateProviderDefinition($definition);
        if ($instance === null) {
            return $this->resolveDeferredProvider($providerName);
        }

        $resolvedName = trim($instance->getProviderName());
        if ($resolvedName !== '') {
            $providers[$resolvedName] = $instance;
        }
        $this->storeProviders($providers);

        return $this->currentProviders()[$providerName] ?? null;
    }

    private function resolveDeferredProvider(string $providerName): ?QueryProviderInterface
    {
        if (empty($this->deferredDefinitions)) {
            return null;
        }

        $definitions = $this->deferredDefinitions;
        $resolvedKeys = [];
        foreach ($definitions as $definition) {
            $definitionKey = self::definitionIdentityKey($definition);
            $instance = $this->instantiateProviderDefinition($definition);
            if ($instance === null) {
                continue;
            }

            $resolvedName = trim($instance->getProviderName());
            if ($resolvedName === '') {
                continue;
            }

            // 晋升具名定义供其它 Fiber 各自实例化，当前实例只缓存到当前 Fiber。
            $this->providerDefinitions[$resolvedName] = $definition;
            $providers = $this->currentProviders();
            $providers[$resolvedName] = $instance;
            $this->storeProviders($providers);
            $resolvedKeys[$definitionKey] = true;
            if ($resolvedName === $providerName) {
                break;
            }
        }

        // 只移除已成功晋升的定义：保留本轮失败项、未扫描尾部与重入调用新增项。
        $this->deferredDefinitions = \array_values(\array_filter(
            $this->deferredDefinitions,
            static fn (array $definition): bool => !isset($resolvedKeys[self::definitionIdentityKey($definition)])
        ));
        return $this->currentProviders()[$providerName] ?? null;
    }

    private function instantiateRemainingProviders(): void
    {
        foreach (array_keys($this->providerDefinitions) as $providerName) {
            $this->instantiateNamedProvider($providerName);
        }

        if (empty($this->deferredDefinitions)) {
            return;
        }

        $definitions = $this->deferredDefinitions;
        $resolvedKeys = [];
        foreach ($definitions as $definition) {
            $instance = $this->instantiateProviderDefinition($definition);
            if ($instance === null) {
                continue;
            }

            $providerName = trim($instance->getProviderName());
            if ($providerName !== '') {
                $this->providerDefinitions[$providerName] = $definition;
                $providers = $this->currentProviders();
                $providers[$providerName] = $instance;
                $this->storeProviders($providers);
                $resolvedKeys[self::definitionIdentityKey($definition)] = true;
            }
        }

        $this->deferredDefinitions = \array_values(\array_filter(
            $this->deferredDefinitions,
            static fn (array $definition): bool => !isset($resolvedKeys[self::definitionIdentityKey($definition)])
        ));
    }

    /** @param array{class_name:string, source_file:string} $definition */
    private static function definitionIdentityKey(array $definition): string
    {
        return (string)($definition['class_name'] ?? '') . '|' . (string)($definition['source_file'] ?? '');
    }

    public function getProvider(string $providerName): ?QueryProviderInterface
    {
        $this->loadDefinitions();
        return $this->instantiateNamedProvider($providerName);
    }

    /**
     * @return array<string, QueryProviderInterface>
     */
    public function getAllProviders(): array
    {
        $this->loadDefinitions();
        $this->instantiateRemainingProviders();
        return $this->currentProviders();
    }

    public function getAllDescriptors(): array
    {
        $this->loadDefinitions();
        if ($this->compiledDescriptorIndexLoaded) {
            return $this->compiledDescriptorList;
        }

        $scope = $this->descriptorCacheScope();
        if (isset(self::$descriptorCache[$scope])) {
            return self::$descriptorCache[$scope];
        }

        $descriptors = [];
        $operationIndex = [];
        foreach ($this->getAllProviders() as $provider) {
            $descriptor = $this->mergeBinQueryAttributes($provider, $provider->getDescriptor());
            if (!\is_array($descriptor)) {
                continue;
            }

            $descriptors[] = $descriptor;
            $providerName = (string)($descriptor['provider'] ?? $provider->getProviderName());
            if ($providerName === '') {
                continue;
            }

            foreach (($descriptor['operations'] ?? []) as $operationDescriptor) {
                if (!\is_array($operationDescriptor)) {
                    continue;
                }
                $operationName = (string)($operationDescriptor['name'] ?? '');
                if ($operationName === '') {
                    continue;
                }
                $operationIndex[$providerName][$operationName] = $operationDescriptor;
            }
        }

        self::$descriptorCache[$scope] = $descriptors;
        self::$operationDescriptorCache[$scope] = $operationIndex;

        return $descriptors;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOperationDescriptor(string $providerName, string $operationName): ?array
    {
        if ($providerName === '' || $operationName === '') {
            return null;
        }

        $this->loadDefinitions();
        if ($this->compiledDescriptorIndexLoaded) {
            $descriptor = $this->compiledOperations[$providerName][$operationName] ?? null;
            return \is_array($descriptor) ? $descriptor : null;
        }

        $scope = $this->descriptorCacheScope();
        $cached = self::$operationDescriptorCache[$scope][$providerName][$operationName] ?? null;
        if (\is_array($cached)) {
            return $cached;
        }

        $provider = $this->getProvider($providerName);
        if (!$provider instanceof QueryProviderInterface) {
            return null;
        }

        $descriptor = $this->mergeBinQueryAttributes($provider, $provider->getDescriptor());
        if (!\is_array($descriptor)) {
            self::$operationDescriptorCache[$scope][$providerName] = [];
            return null;
        }

        $resolvedProviderName = (string)($descriptor['provider'] ?? $provider->getProviderName());
        if ($resolvedProviderName === '') {
            $resolvedProviderName = $providerName;
        }

        $operationIndex = [];
        foreach (($descriptor['operations'] ?? []) as $operationDescriptor) {
            if (!\is_array($operationDescriptor)) {
                continue;
            }
            $name = (string)($operationDescriptor['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $operationIndex[$name] = $operationDescriptor;
        }

        self::$operationDescriptorCache[$scope][$resolvedProviderName] = $operationIndex;
        if ($resolvedProviderName !== $providerName) {
            self::$operationDescriptorCache[$scope][$providerName] = $operationIndex;
        }

        $descriptor = self::$operationDescriptorCache[$scope][$providerName][$operationName] ?? null;
        return \is_array($descriptor) ? $descriptor : null;
    }

    /**
     * Descriptor lookup used by help/introspection paths. In PROD/WLS this is
     * an immutable hash lookup; the linear fallback exists only for DEV
     * migration before framework:compile has been run.
     *
     * @return array<string, mixed>|null
     */
    public function getProviderDescriptor(string $providerName): ?array
    {
        if ($providerName === '') {
            return null;
        }

        $this->loadDefinitions();
        if ($this->compiledDescriptorIndexLoaded) {
            $descriptor = $this->compiledDescriptors[$providerName] ?? null;
            return \is_array($descriptor) ? $descriptor : null;
        }

        foreach ($this->getAllDescriptors() as $descriptor) {
            if (\is_array($descriptor) && (string)($descriptor['provider'] ?? '') === $providerName) {
                return $descriptor;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getExternalDescriptorsForArea(string $area): array
    {
        $area = \strtolower(\trim($area));
        $this->loadDefinitions();
        if ($this->compiledDescriptorIndexLoaded) {
            return $this->compiledExternalDescriptorLists[$area] ?? [];
        }
        $index = $this->externalAreaIndex($area);
        return \array_values($index['providers']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getExternalProviderSummariesForArea(string $area): array
    {
        return $this->externalAreaIndex($area)['summaries'];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getExternalProviderDescriptorForArea(string $area, string $providerName): ?array
    {
        if ($providerName === '') {
            return null;
        }
        $descriptor = $this->externalAreaIndex($area)['providers'][$providerName] ?? null;
        return \is_array($descriptor) ? $descriptor : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getExternalOperationDescriptorForArea(
        string $area,
        string $providerName,
        string $operationName,
    ): ?array {
        if ($providerName === '' || $operationName === '') {
            return null;
        }
        $descriptor = $this->externalAreaIndex($area)['operations'][$providerName][$operationName] ?? null;
        return \is_array($descriptor) ? $descriptor : null;
    }

    /**
     * @return array{providers:array, operations:array, summaries:array}
     */
    private function externalAreaIndex(string $area): array
    {
        $area = \strtolower(\trim($area));
        if (!\in_array($area, ['frontend', 'backend'], true)) {
            return ['providers' => [], 'operations' => [], 'summaries' => []];
        }

        $this->loadDefinitions();
        if ($this->compiledDescriptorIndexLoaded) {
            return $this->compiledExternalAreas[$area]
                ?? ['providers' => [], 'operations' => [], 'summaries' => []];
        }

        $scope = $this->descriptorCacheScope() . "\0" . $area;
        if (isset(self::$externalAreaCache[$scope])) {
            return self::$externalAreaCache[$scope];
        }

        $providers = [];
        $operations = [];
        $summaries = [];
        foreach ($this->getAllDescriptors() as $descriptor) {
            if (!\is_array($descriptor)) {
                continue;
            }
            $providerName = (string)($descriptor['provider'] ?? '');
            if ($providerName === '') {
                continue;
            }

            $areaOperations = [];
            foreach (($descriptor['operations'] ?? []) as $operationDescriptor) {
                if (!\is_array($operationDescriptor)
                    || ($operationDescriptor['external'] ?? false) !== true
                    || ($operationDescriptor[$area] ?? false) !== true
                ) {
                    continue;
                }
                $operationName = (string)($operationDescriptor['name'] ?? '');
                if ($operationName !== '') {
                    $areaOperations[$operationName] = $operationDescriptor;
                }
            }
            if ($areaOperations === []) {
                continue;
            }

            $areaDescriptor = $descriptor;
            $areaDescriptor['operations'] = \array_values($areaOperations);
            $areaDescriptor['operation_count'] = \count($areaOperations);
            $providers[$providerName] = $areaDescriptor;
            $operations[$providerName] = $areaOperations;
            $summaries[] = [
                'provider' => $providerName,
                'name' => (string)($areaDescriptor['name'] ?? ''),
                'description' => (string)($areaDescriptor['description'] ?? ''),
                'module' => (string)($areaDescriptor['module'] ?? ''),
                'operation_count' => \count($areaOperations),
            ];
        }

        return self::$externalAreaCache[$scope] = [
            'providers' => $providers,
            'operations' => $operations,
            'summaries' => $summaries,
        ];
    }

    public static function resetDescriptorCaches(): void
    {
        self::$descriptorCache = [];
        self::$operationDescriptorCache = [];
        self::$externalAreaCache = [];
    }

    private function descriptorCacheScope(): string
    {
        $language = \trim((string)WelineEnv::getLang());

        return $language !== '' ? $language : 'default';
    }

    /**
     * @param mixed $descriptor
     * @return mixed
     */
    private function mergeBinQueryAttributes(QueryProviderInterface $provider, mixed $descriptor): mixed
    {
        if (!\is_array($descriptor)) {
            return $descriptor;
        }

        if ($this->binQueryAttributeResolver === null) {
            $this->binQueryAttributeResolver = new BinQueryDescriptorAttributeResolver();
        }

        return $this->binQueryAttributeResolver->merge($provider, $descriptor);
    }
}
