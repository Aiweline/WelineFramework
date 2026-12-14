<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Phrase;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Weline\Framework\App\Env;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Phrase\Parser;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeInterface;

final class ParserModuleDictionaryBatchTest extends TestCase
{
    private string $directory;
    private array $originalModules;
    private array $shared = [];
    private array $batches = [];
    private int $singleReads = 0;
    private int $writes = 0;
    private bool $failBatch = false;
    private CachePoolInterface $pool;

    protected function setUp(): void
    {
        RequestContext::init();
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        Parser::clearWorkerCaches();
        RequestContext::set('phrase.event_dictionary.state', [
            'locale' => 'fr_FR', 'active' => false, 'mode' => 'overlay',
            'scope_key' => '', 'words' => [], 'keyed_words' => [],
        ]);
        $this->directory = sys_get_temp_dir() . '/weline-phrase-module-' . bin2hex(random_bytes(6));
        $env = Env::getInstance();
        $env->getModuleList();
        $registry = (new ReflectionProperty(Env::class, 'moduleRegistry'))->getValue($env);
        $property = new ReflectionProperty(\Weline\Framework\App\Env\ModuleRegistry::class, 'moduleList');
        $this->originalModules = $property->getValue($registry);
        $modules = $this->originalModules;
        foreach (['A', 'B', 'C'] as $name) {
            $base = $this->directory . '/' . $name;
            mkdir($base . '/i18n', 0777, true);
            file_put_contents($base . '/i18n/en_US.csv', "Source,{$name} English\nFallback,{$name} fallback\n");
            file_put_contents($base . '/i18n/fr_FR.csv', "Source,{$name} French\n");
            $modules['Weline_PhraseBatch' . $name] = ['name' => 'Weline_PhraseBatch' . $name, 'base_path' => $base];
        }
        $property->setValue($registry, $modules);
        $this->pool = $this->createMock(CachePoolInterface::class);
        $this->pool->method('get')->willReturnCallback(function (string $key): mixed {
            ++$this->singleReads;
            return $this->shared[$key] ?? null;
        });
        $this->pool->method('getMultiple')->willReturnCallback(function (array $keys): array {
            $this->batches[] = $keys;
            if ($this->failBatch) {
                throw new \RuntimeException('Shared transport unavailable');
            }
            return array_intersect_key($this->shared, array_fill_keys($keys, true));
        });
        $this->pool->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
            ++$this->writes;
            $this->shared[$key] = $value;
            return true;
        });
        $this->installPool();
    }

    protected function tearDown(): void
    {
        $registry = (new \ReflectionProperty(Env::class, 'moduleRegistry'))->getValue(Env::getInstance());
        (new \ReflectionProperty(\Weline\Framework\App\Env\ModuleRegistry::class, 'moduleList'))->setValue($registry, $this->originalModules);
        Parser::clearWorkerCaches();
        RequestContext::cleanup();
        Runtime::resetModeCache();
        foreach (['A', 'B', 'C'] as $name) {
            foreach (['en_US', 'fr_FR'] as $locale) {
                unlink($this->directory . '/' . $name . '/i18n/' . $locale . '.csv');
            }
            rmdir($this->directory . '/' . $name . '/i18n');
            rmdir($this->directory . '/' . $name);
        }
        rmdir($this->directory);
    }

    public function testCsvModulePrecedenceIgnoresPoisonedSharedSnapshots(): void
    {
        // 6ff27d8b36 起模块词典 Shared Memory 整袋层整体退役：权威=模块 i18n/{locale}.csv。
        // 即使池里种下毒快照也绝不命中——模块排序后逆序迭代，排位最后的模块胜出。
        foreach (['A', 'B', 'C'] as $name) {
            $this->seed($name, 'en_US', ['Source' => $name . ' shared English', 'Fallback' => $name . ' fallback']);
            $this->seed($name, 'fr_FR', $name === 'B' ? [] : ['Source' => $name . ' shared French']);
        }
        $layers = $this->layers(['A', 'B']);
        // B 排位在 A 之后：同词 B 的 fr_FR.csv 译文胜出，毒快照 'A shared French' 不得出现。
        self::assertSame('B French', $this->translate('Source', $layers));
        // Fallback 仅在 en_US.csv；读路径不回源 DB / 不合并回退语模块 CSV，原样返回。
        self::assertSame('Fallback', $this->translate('Fallback', $layers));
        self::assertSame([], $this->batches);
        self::assertSame(0, $this->singleReads);
        self::assertSame(0, $this->writes);

        $expanded = $this->layers(['A', 'B', 'C']);
        // 加入 C 后 C 排位最后，C 的 fr_FR.csv 译文胜出，毒快照 'C shared French' 不得出现。
        self::assertSame('C French', $this->translate('Source', $expanded));
        self::assertSame([], $this->batches);

        Parser::clearWorkerCaches();
        $this->installPool();
        $this->layers(['A', 'B']);
        self::assertSame([], $this->batches);
        self::assertSame(0, $this->singleReads);
        self::assertSame(0, $this->writes);
    }

    public function testCsvAuthoritativeReadProducesZeroSharedPoolTraffic(): void
    {
        $layers = $this->layers(['A', 'B']);
        self::assertSame('B French', $this->translate('Source', $layers));
        self::assertSame('Fallback', $this->translate('Fallback', $layers));
        self::assertSame([], $this->batches);
        self::assertSame(0, $this->singleReads);
        self::assertSame(0, $this->writes);
        $this->layers(['A', 'B']);
        self::assertSame([], $this->batches);
        self::assertSame(0, $this->writes);
    }

    public function testSharedPoolTransportStateIsIrrelevantToModuleCsvPath(): void
    {
        // 传输失败前提随整袋层退役而消亡：池状态（可用/抛错）对模块 CSV 读路径零影响。
        $this->failBatch = true;
        $layers = $this->layers(['A', 'B']);
        self::assertSame('B French', $this->translate('Source', $layers));
        // failBatch 只在 getMultiple 触发时抛错——零调用即证明读路径不触碰共享池。
        self::assertSame([], $this->batches);
        self::assertSame(0, $this->singleReads);
        self::assertSame(0, $this->writes);
    }

    private function seed(string $name, string $locale, array $words): void
    {
        $file = $this->directory . '/' . $name . '/i18n/' . $locale . '.csv';
        $key = $locale . '|Weline_PhraseBatch' . $name . '|' . filemtime($file) . ':' . filesize($file);
        $this->shared['module_dictionary|v1|' . sha1($key)] = $words;
    }

    private function layers(array $names): array
    {
        return (new ReflectionMethod(Parser::class, 'getLayeredWords'))->invoke(
            null, 'fr_FR', array_map(static fn(string $name): string => 'Weline_PhraseBatch' . $name, $names),
        );
    }

    private function translate(string $word, array $layers): string
    {
        return (new ReflectionMethod(Parser::class, 'translateWordFromLayers'))->invoke(null, $word, $layers);
    }

    private function installPool(): void
    {
        \Weline\Framework\Phrase\GlobalDictionaryModuleBagCache::setPoolOverrideForTests($this->pool);
    }
}
