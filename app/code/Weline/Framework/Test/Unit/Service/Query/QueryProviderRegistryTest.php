<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Service\Query;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Service\Query\Provider\QueryProviderInterface;
use Weline\Framework\Service\Query\QueryProviderRegistry;

final class QueryProviderRegistryTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'weline-query-registry-' . bin2hex(random_bytes(6));
        if (!mkdir($concurrentDirectory = $this->tempDir, 0777, true) && !is_dir($concurrentDirectory)) {
            self::fail('Failed to create temp directory for QueryProviderRegistry tests.');
        }
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function testResolveProviderNameFromSourceFileReadsLiteralProviderName(): void
    {
        [, $providerFile] = $this->createProviderFixture('literal_provider');

        $registry = new QueryProviderRegistry();
        $method = new \ReflectionMethod(QueryProviderRegistry::class, 'resolveProviderNameFromSourceFile');
        $method->setAccessible(true);

        self::assertSame('literal_provider', $method->invoke($registry, $providerFile));
    }

    public function testGetProviderInstantiatesOnlyRequestedDefinition(): void
    {
        $markerFile = $this->tempDir . DIRECTORY_SEPARATOR . 'provider-loads.log';
        [$heavyClass, $heavyFile] = $this->createProviderFixture('heavy', $markerFile, 'heavy');
        [$analyticsClass, $analyticsFile] = $this->createProviderFixture('analytics', $markerFile, 'analytics');

        $registry = new QueryProviderRegistry();
        $this->setPrivateProperty($registry, 'definitionsLoaded', true);
        $this->setPrivateProperty($registry, 'providerDefinitions', [
            'heavy' => [
                'class_name' => $heavyClass,
                'source_file' => $heavyFile,
            ],
            'analytics' => [
                'class_name' => $analyticsClass,
                'source_file' => $analyticsFile,
            ],
        ]);
        $this->setPrivateProperty($registry, 'providers', []);
        $this->setPrivateProperty($registry, 'deferredDefinitions', []);

        $provider = $registry->getProvider('analytics');

        self::assertInstanceOf(QueryProviderInterface::class, $provider);
        self::assertSame('analytics', $provider?->getProviderName());
        self::assertSame("analytics\n", file_get_contents($markerFile));

        $providers = $this->getPrivateProperty($registry, 'providers');
        self::assertArrayHasKey('analytics', $providers);
        self::assertArrayNotHasKey('heavy', $providers);

        $definitions = $this->getPrivateProperty($registry, 'providerDefinitions');
        self::assertArrayHasKey('heavy', $definitions);
    }

    public function testGetProviderResolvesDeferredDynamicProviderWithoutInstantiatingNamedDefinitions(): void
    {
        $markerFile = $this->tempDir . DIRECTORY_SEPARATOR . 'provider-loads-dynamic.log';
        [$heavyClass, $heavyFile] = $this->createProviderFixture('heavy_literal', $markerFile, 'heavy_literal');
        [$dynamicClass, $dynamicFile] = $this->createProviderFixture(
            'dynamic_provider',
            $markerFile,
            'dynamic_provider',
            true
        );

        $registry = new QueryProviderRegistry();
        $this->setPrivateProperty($registry, 'definitionsLoaded', true);
        $this->setPrivateProperty($registry, 'providerDefinitions', [
            'heavy_literal' => [
                'class_name' => $heavyClass,
                'source_file' => $heavyFile,
            ],
        ]);
        $this->setPrivateProperty($registry, 'providers', []);
        $this->setPrivateProperty($registry, 'deferredDefinitions', [[
            'class_name' => $dynamicClass,
            'source_file' => $dynamicFile,
        ]]);

        $provider = $registry->getProvider('dynamic_provider');

        self::assertInstanceOf(QueryProviderInterface::class, $provider);
        self::assertSame('dynamic_provider', $provider?->getProviderName());
        self::assertSame("dynamic_provider\n", file_get_contents($markerFile));

        $providers = $this->getPrivateProperty($registry, 'providers');
        self::assertArrayHasKey('dynamic_provider', $providers);
        self::assertArrayNotHasKey('heavy_literal', $providers);

        $definitions = $this->getPrivateProperty($registry, 'providerDefinitions');
        self::assertArrayHasKey('heavy_literal', $definitions);

        $deferredDefinitions = $this->getPrivateProperty($registry, 'deferredDefinitions');
        self::assertSame([], $deferredDefinitions);
    }

    public function testCompiledRegistryKeepsBootMapWhenFileMtimeChanges(): void
    {
        if (!is_file(QueryProviderRegistry::COMPILED_REGISTRY_FILE)) {
            self::markTestSkipped('Compiled query_providers.php is required for this contract.');
        }

        $registry = new QueryProviderRegistry();
        $descriptor = $registry->getOperationDescriptor('cart', 'issueGuestToken');
        self::assertIsArray($descriptor);
        self::assertArrayHasKey('guest_token', $descriptor['params'] ?? []);

        // Simulate stale mtime after framework:compile. Workers must NOT re-include the
        // multi-MB query_providers.php in-process (c1000 OOM). Keep boot-time map.
        $operations = $this->getPrivateProperty($registry, 'compiledOperations');
        self::assertIsArray($operations);
        $operations['cart']['issueGuestToken']['params'] = [];
        $this->setPrivateProperty($registry, 'compiledOperations', $operations);
        $this->setPrivateProperty($registry, 'compiledFileMtime', 1);

        $kept = $registry->getOperationDescriptor('cart', 'issueGuestToken');
        self::assertIsArray($kept);
        self::assertSame(
            [],
            $kept['params'] ?? null,
            'WLS must keep boot-time compiled registry; no in-process hot reload.',
        );
        self::assertSame(1, (int)$this->getPrivateProperty($registry, 'compiledFileMtime'));
    }

    public function testSecondRegistryInstanceReusesProcessCompiledPayload(): void
    {
        if (!is_file(QueryProviderRegistry::COMPILED_REGISTRY_FILE)) {
            self::markTestSkipped('Compiled query_providers.php is required for this contract.');
        }

        $first = new QueryProviderRegistry();
        self::assertIsArray($first->getOperationDescriptor('cart', 'issueGuestToken'));
        $before = memory_get_usage(true);
        $second = new QueryProviderRegistry();
        self::assertIsArray($second->getOperationDescriptor('cart', 'issueGuestToken'));
        $delta = memory_get_usage(true) - $before;
        // A fresh include of query_providers.php is ~14MB; reuse must stay far below that.
        self::assertLessThan(
            2 * 1024 * 1024,
            $delta,
            'Second QueryProviderRegistry must reuse process-level compiled payload.',
        );
    }

    public function testDeferredFailureIsRetainedAndRetriedAfterDependencyRecovers(): void
    {
        [$flakyClass, $flakyFile] = $this->createProviderFixture('flaky_dep', null, null, true, true);
        [$targetClass, $targetFile] = $this->createProviderFixture('target_dep', null, null, true);

        $registry = new QueryProviderRegistry();
        $this->setPrivateProperty($registry, 'definitionsLoaded', true);
        $this->setPrivateProperty($registry, 'providerDefinitions', []);
        $this->setPrivateProperty($registry, 'deferredDefinitions', [
            ['class_name' => $flakyClass, 'source_file' => $flakyFile],
            ['class_name' => $targetClass, 'source_file' => $targetFile],
        ]);

        $target = $registry->getProvider('target_dep');
        self::assertInstanceOf(QueryProviderInterface::class, $target, '目标 deferred provider 应能解析');
        self::assertCount(
            1,
            $this->getPrivateProperty($registry, 'deferredDefinitions'),
            '暂时实例化失败的其它 deferred 定义必须保留，不能被一次性清空',
        );

        $flakyClass::$failConstruction = false;
        $flaky = $registry->getProvider('flaky_dep');
        self::assertInstanceOf(QueryProviderInterface::class, $flaky, '依赖恢复后必须能再次实例化此前失败的 deferred provider');
        self::assertSame('flaky_dep', $flaky?->getProviderName());
        self::assertSame([], $this->getPrivateProperty($registry, 'deferredDefinitions'));
    }

    public function testResolvedDeferredDefinitionIsPromotedAndSharedAcrossFibers(): void
    {
        [$dynamicClass, $dynamicFile] = $this->createProviderFixture('cross_fiber_dep', null, null, true);

        $registry = new QueryProviderRegistry();
        $this->setPrivateProperty($registry, 'definitionsLoaded', true);
        $this->setPrivateProperty($registry, 'providerDefinitions', []);
        $this->setPrivateProperty($registry, 'deferredDefinitions', [
            ['class_name' => $dynamicClass, 'source_file' => $dynamicFile],
        ]);

        $fromFiberA = null;
        $fromFiberB = null;
        $allInFiberB = [];
        $fiberA = new \Fiber(static function () use ($registry, &$fromFiberA): void {
            $fromFiberA = $registry->getProvider('cross_fiber_dep');
        });
        $fiberA->start();
        $fiberB = new \Fiber(static function () use ($registry, &$fromFiberB, &$allInFiberB): void {
            $fromFiberB = $registry->getProvider('cross_fiber_dep');
            $allInFiberB = \array_keys($registry->getAllProviders());
        });
        $fiberB->start();

        self::assertInstanceOf(QueryProviderInterface::class, $fromFiberA, 'Fiber A 必须拿到 deferred provider');
        self::assertInstanceOf(QueryProviderInterface::class, $fromFiberB, '定义晋升后 Fiber B 也必须拿到同一 provider 定义');
        self::assertContains('cross_fiber_dep', $allInFiberB, 'Fiber 内 getAllProviders() 必须返回当前 Fiber 的 provider 而非空属性');

        $definitions = $this->getPrivateProperty($registry, 'providerDefinitions');
        self::assertArrayHasKey('cross_fiber_dep', $definitions, '解析成功的 deferred 定义应晋升为进程共享的具名定义');
        self::assertSame([], $this->getPrivateProperty($registry, 'deferredDefinitions'));
    }

    /**
     * @return array{0:string,1:string}
     */
    private function createProviderFixture(
        string $providerName,
        ?string $markerFile = null,
        ?string $markerValue = null,
        bool $dynamicProviderName = false,
        bool $failableConstructor = false
    ): array
    {
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $namespace = 'Weline\\Framework\\Test\\Unit\\Service\\Query\\Temp' . $suffix;
        $class = 'TempProvider' . $suffix;
        $fqcn = $namespace . '\\' . $class;
        $file = $this->tempDir . DIRECTORY_SEPARATOR . $class . '.php';

        $constructorBody = '';
        if ($failableConstructor) {
            $constructorBody = "    public static bool \$failConstruction = true;\n\n"
                . "    public function __construct()\n    {\n"
                . "        if (self::\$failConstruction) {\n"
                . "            throw new \\RuntimeException('temporary_dependency_unavailable');\n"
                . "        }\n    }\n\n";
        } elseif ($markerFile !== null && $markerValue !== null) {
            $constructorBody = "    public function __construct()\n    {\n        file_put_contents(" . var_export($markerFile, true) . ', ' . var_export($markerValue . "\n", true) . ", FILE_APPEND);\n    }\n\n";
        }

        $providerNameMethod = $dynamicProviderName
            ? "    public function getProviderName(): string\n    {\n        \$providerName = '{$providerName}';\n        return \$providerName;\n    }\n"
            : "    public function getProviderName(): string\n    {\n        return '{$providerName}';\n    }\n";

        $source = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Weline\Framework\Service\Query\Provider\QueryProviderInterface;

final class {$class} implements QueryProviderInterface
{
{$constructorBody}{$providerNameMethod}

    public function execute(string \$operation, array \$params = []): mixed
    {
        return ['operation' => \$operation, 'params' => \$params];
    }

    public function getDescriptor(): array
    {
        return [
            'provider' => '{$providerName}',
            'name' => '{$providerName}',
            'description' => 'temp provider',
            'module' => 'Test_Module',
            'operations' => [],
        ];
    }
}
PHP;

        file_put_contents($file, $source);

        return [$fqcn, $file];
    }

    private function setPrivateProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new \ReflectionProperty($object, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($object, $value);
    }

    private function getPrivateProperty(object $object, string $property): mixed
    {
        $reflection = new \ReflectionProperty($object, $property);
        $reflection->setAccessible(true);
        return $reflection->getValue($object);
    }

    private function deleteDirectory(string $directory): void
    {
        if ($directory === '' || !is_dir($directory)) {
            return;
        }

        $items = scandir($directory);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
                continue;
            }

            @unlink($path);
        }

        @rmdir($directory);
    }
}
