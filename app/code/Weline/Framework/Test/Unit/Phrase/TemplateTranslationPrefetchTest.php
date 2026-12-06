<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Phrase;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Weline\Framework\App\State;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Phrase\BatchGlobalDictionaryProviderInterface;
use Weline\Framework\Phrase\GlobalDictionaryProviderInterface;
use Weline\Framework\Phrase\Parser;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeInterface;
use Weline\Framework\View\Taglib;
use Weline\Framework\View\Template;
use Weline\Framework\View\Taglib\Cache\FileCache;
use Weline\Framework\View\Taglib\Cache\MultiLevelCache;

final class TemplateTranslationPrefetchTest extends TestCase
{
    private array $instances;
    private mixed $manager;
    private TemplatePrefetchDictionary $provider;
    private TemplatePrefetchGeneration $generation;
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->instances = ObjectManager::getInstances();
        $property = new ReflectionProperty(ObjectManager::class, 'instance');
        $this->manager = $property->getValue();
        $property->setValue(null, (new ReflectionClass(ObjectManager::class))->newInstanceWithoutConstructor());
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        Parser::clearWorkerCaches();
        $this->provider = new TemplatePrefetchDictionary();
        $this->generation = new TemplatePrefetchGeneration();
        ObjectManager::setInstance(NamespaceGenerationInterface::class, $this->generation);
        ObjectManager::setInstance(Request::class, new class {
            public function getModules(): array { return []; }
            public function getModuleName(): string { return ''; }
        });
        (new ReflectionProperty(Parser::class, 'globalDictionaryProviderInstance'))->setValue(null, $this->provider);
        $pool = $this->createMock(TemplatePrefetchPool::class);
        $pool->method('remember')->willReturnCallback(static fn($key, $ttl, $builder) => $builder());
        \Weline\Framework\Phrase\GlobalDictionaryModuleBagCache::setPoolOverrideForTests($pool);
        $this->cacheDir = sys_get_temp_dir() . '/weline-translation-prefetch-' . bin2hex(random_bytes(8));
        $this->nextRequest();
    }

    protected function tearDown(): void
    {
        Parser::clearWorkerCaches();
        RequestContext::cleanup();
        (new ReflectionProperty(ObjectManager::class, 'instances'))->setValue(null, $this->instances);
        (new ReflectionProperty(ObjectManager::class, 'instance'))->setValue(null, $this->manager);
        State::resetRequestPathLocalizationCache();
        Runtime::resetModeCache();
        if (is_dir($this->cacheDir)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cacheDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
            rmdir($this->cacheDir);
        }
    }

    public function testStaticInlineAndPairedLangUseOneBatchBeforeTranslation(): void
    {
        // a102cc6546 区域热路径后：__() 渲染输出不再消费 exactWords 批量缓存（原文直通），
        // 但编译期字面量提取 + 单批次 prefetch 写路径仍是真实生产行为（冷路径词典消费者）。
        $result = $this->compile('@lang{"Inline word"}|<lang>Paired word</lang>');
        self::assertSame('Inline word|Paired word', $this->render($result));
        self::assertSame([], $this->provider->wordCalls);
        self::assertSame([['Inline word', 'Paired word']], $this->provider->batchCalls['en_US'] ?? []);
    }

    public function testRuntimeLiteralsReuseManifestAfterNewRequestAndGeneration(): void
    {
        // 清空在 compile 之前：运行时字面量的 prefetchTemplateWords 在编译期即发批
        // （en_US 命中进 L1 后渲染期不再重发；回退语负缓存不入 L1 逐请求重补）。
        $this->provider->batchCalls = [];
        $compiled = $this->compile("<?= __('Runtime word') ?>|<?= __('Other word') ?>");
        $this->nextRequest();
        // 热路径输出直通原文；运行时清单 prefetch 批次仍按代次指纹键落写路径。
        self::assertSame('Runtime word|Other word', $this->render($compiled));
        self::assertSame([], $this->provider->wordCalls);
        self::assertSame([['Other word', 'Runtime word']], $this->provider->batchCalls['en_US'] ?? []);
        $this->generation->version++;
        $this->provider->suffix = ' changed';
        $this->nextRequest();
        self::assertSame('Runtime word|Other word', $this->render($compiled));
        // 代次 bump 后指纹键全换：共享池 miss 重发批次（写路径随代际自愈）。
        self::assertSame([['Other word', 'Runtime word'], ['Other word', 'Runtime word']], $this->provider->batchCalls['en_US'] ?? []);
    }

    public function testLoadedModuleWordsNeverEnterExactBatch(): void
    {
        // 结构契约替代夹具注入：a102cc6546 后 parse() 不再物化 layeredWords 请求态，
        // 模块词已被覆盖的检测（translationFromLoadedLayers 短路）是 prefetchTemplateWords
        // 体内唯一的模块词豁免通道——源码级钉住这条豁免链。
        $parserSrc = (string) file_get_contents((string) (new ReflectionClass(Parser::class))->getFileName());
        $start = strpos($parserSrc, 'public static function prefetchTemplateWords(');
        $end = strpos($parserSrc, 'private static function translateFromEventDictionary(', (int) $start);
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $body = substr($parserSrc, (int) $start, (int) $end - (int) $start);
        self::assertStringContainsString('translationFromLoadedLayers($word, $layers)', $body);
        self::assertStringContainsString('getCurrentLayeredWords()', $body);
        self::assertStringContainsString('prefetchWords($unresolved, $locale)', $body);
    }

    public function testDynamicWordsAreNotEvaluatedOrPrefetched(): void
    {
        $compiled = $this->compile("<?= __(\$dynamic) ?>|@lang(\$dynamic)|<?= __('prefix ' . \$dynamic) ?>");
        self::assertSame([], $this->provider->wordCalls);
        self::assertSame([], $this->provider->batchCalls);
        // 动态词不会进编译期 prefetch；运行时 __() 缺词原样返回，不打全局词典 DB。
        self::assertSame('Dynamic word|Dynamic word|prefix Dynamic word', $this->render($compiled, 'Dynamic word'));
        self::assertSame([], $this->provider->wordCalls);
        self::assertSame([], $this->provider->batchCalls);
    }

    public function testRuntimeManifestUsesCurrentLocaleAndRequestOverlay(): void
    {
        // 渲染输出全部原文直通（热路径无 overlay/批次消费）；钉住的是 prefetch 写路径纪律：
        // 目标语种批次按 locale 分桶、overlay 命中词豁免批次、exclusive 请求整体短路。
        $compiled = $this->compile("<?= __('Runtime word') ?>");
        $this->nextRequest('fr_FR');
        self::assertSame('Runtime word', $this->render($compiled));
        self::assertSame([['Runtime word']], $this->provider->batchCalls['fr_FR'] ?? []);
        $this->nextRequest('en_US', ['Runtime word' => 'Scoped translation']);
        ObjectManager::setInstance(Request::class, new class {
            public function getModules(): array { return ['Weline_PrefetchOverlayFixture']; }
            public function getModuleName(): string { return 'Weline_PrefetchOverlayFixture'; }
        });
        $this->provider->moduleCalls = [];
        $this->provider->batchCalls = [];
        self::assertSame('Runtime word', $this->render($compiled));
        // overlay 覆盖的词不进公共词典批次（overlay-only 模板无公共层需求）。
        self::assertSame([], $this->provider->batchCalls);
        self::assertSame([], $this->provider->moduleCalls);
        $this->nextRequest('en_US', ['Runtime word' => 'Exclusive translation'], 'exclusive');
        $this->provider->batchCalls = [];
        self::assertSame('Runtime word', $this->render($compiled));
        // exclusive 请求不加载任何公共词典：prefetch 整体短路。
        self::assertSame([], $this->provider->batchCalls);
    }

    public function testLiteralSourceIdentityAndNonTranslationCallsRemainIntact(): void
    {
        $source = <<<'PHP'
<?php
// __('Comment word')
$object = new class { public function __(string $word): string { return $word; } };
echo $object->__('Member word'), '|', __('It\'s ready'), '|', __("Line\nword");
?>
PHP;
        $compiled = $this->compile($source);
        // 成员调用 __() 与注释内 __() 不参与提取/翻译，原样输出；字面量提取仍精确成批。
        self::assertSame("Member word|It's ready|Line\nword", trim($this->render($compiled)));
        self::assertSame([], $this->provider->wordCalls);
        self::assertSame([["It's ready", "Line\nword"]], $this->provider->batchCalls['en_US'] ?? []);
    }

    public function testLangLookalikesInsidePhpDataAreNotPrefetched(): void
    {
        $compiled = $this->compile('<?php $unused = "<lang>Ghost word</lang>"; echo "Unchanged"; ?>');
        self::assertSame('Unchanged', $this->render($compiled));
        self::assertSame([], $this->provider->wordCalls);
        self::assertSame([], $this->provider->batchCalls);
    }

    public function testCompileRemainsCompatibleWithParserWithoutPrefetch(): void
    {
        $this->assertLegacyParserCanRender(true);
    }

    public function testRuntimeManifestRemainsCompatibleWithParserWithoutPrefetch(): void
    {
        $this->assertLegacyParserCanRender(false);
    }

    private function assertLegacyParserCanRender(bool $compile): void
    {
        // 独立进程只移除新 API 的名称，其他 Parser 与翻译函数均运行真实源码。
        $script = <<<'PHP'
require %s;
$source = file_get_contents(%s);
$source = str_replace('public static function prefetchTemplateWords(', 'public static function unavailablePrefetchTemplateWords(', $source, $count);
if ($count !== 1) { throw new LogicException('Expected exactly one prefetch API declaration'); }
eval(substr($source, 5));
require %s;
$test = new \Weline\Framework\Test\Unit\Phrase\TemplateTranslationPrefetchTest('testRuntimeManifestRemainsCompatibleWithParserWithoutPrefetch');
$invoke = static function (string $method, ...$arguments) use ($test) {
    return (new ReflectionMethod($test, $method))->invoke($test, ...$arguments);
};
$invoke('setUp');
try {
    if (method_exists(\Weline\Framework\Phrase\Parser::class, 'prefetchTemplateWords')) {
        throw new LogicException('Legacy Parser must lack the new API');
    }
    $invoke('nextRequest', 'en_US', ['Runtime word' => 'Legacy translation'], 'exclusive');
    $compiled = %s
        ? $invoke('compile', '@lang{"Runtime word"}')
        : \Weline\Framework\View\Taglib\TemplateTranslationWords::withRuntimePrefetch("<?= __('Runtime word') ?>");
    echo $invoke('render', $compiled);
} finally {
    $invoke('tearDown');
}
PHP;
        $script = sprintf($script, var_export(BP . 'app/bootstrap_phpunit.php', true),
            var_export(BP . 'app/code/Weline/Framework/Phrase/Parser.php', true),
            var_export(__FILE__, true), $compile ? 'true' : 'false');
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BP);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        // 无 prefetch API 的 legacy Parser：编译/渲染均不致命；热路径原文直通输出。
        self::assertSame('Runtime word', $output);
    }

    private function nextRequest(string $locale = 'en_US', array $overlay = [], string $mode = 'overlay'): void
    {
        RequestContext::init();
        State::setRequestLanguageOverride($locale);
        RequestContext::set('phrase.event_dictionary.state', [
            'locale' => $locale, 'active' => $overlay !== [], 'mode' => $mode,
            'scope_key' => 'fixture', 'words' => $overlay, 'keyed_words' => [],
        ]);
    }

    private function compile(string $source): string
    {
        $taglib = new Taglib();
        (new ReflectionProperty(Taglib::class, 'cache'))->setValue($taglib, new MultiLevelCache(l3: new FileCache($this->cacheDir)));
        $template = new Template();
        return $taglib->compile($template, $source, $this->cacheDir . '/source.phtml');
    }

    private function render(string $compiled, string $dynamic = ''): string
    {
        ob_start();
        try { eval('?>' . $compiled); return (string)ob_get_contents(); }
        finally { ob_end_clean(); }
    }
}

interface TemplatePrefetchPool extends CachePoolInterface
{
    public function remember(string $key, int $ttl, callable $builder, mixed $options = null): mixed;
}

final class TemplatePrefetchGeneration implements NamespaceGenerationInterface
{
    public int $version = 1;
    public function fingerprint(array $namespaces): string { return 'template-generation-' . $this->version; }
    public function bumpMany(array $namespaces): array { throw new \LogicException('Read only'); }
    public function bump(string $namespace): array { throw new \LogicException('Read only'); }
}

final class TemplatePrefetchDictionary implements GlobalDictionaryProviderInterface, BatchGlobalDictionaryProviderInterface
{
    public array $wordCalls = [];
    public array $batchCalls = [];
    public array $moduleCalls = [];
    public string $suffix = '';
    public function word(string $locale, string $word): ?string
    {
        $this->wordCalls[] = [$locale, $word];
        return $this->translation($locale, $word);
    }
    public function words(string $locale, array $modules = []): array { $this->moduleCalls[] = [$locale, $modules]; return []; }
    public function exactWords(string $locale, array $words): array
    {
        $this->batchCalls[$locale][] = $words;
        $result = [];
        foreach ($words as $word) { if (($translation = $this->translation($locale, $word)) !== null) { $result[$word] = $translation; } }
        return $result;
    }
    private function translation(string $locale, string $word): ?string
    {
        if ($locale === 'fr_FR' && $word === 'Runtime word') { return 'Mot traduit'; }
        if ($locale !== 'en_US') { return null; }
        $translation = [
            'Inline word' => 'Inline translated', 'Paired word' => 'Paired translated',
            'Runtime word' => 'Runtime translated', 'Other word' => 'Other translated',
            'Dynamic word' => 'Dynamic translated',
            "It's ready" => 'Ready translated', "Line\nword" => 'Line translated',
        ][$word] ?? null;
        return $translation === null ? null : $translation . $this->suffix;
    }
}
