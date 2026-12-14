<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http;

use PHPUnit\Framework\TestCase;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Http\ErrorPageRenderer;
use Weline\Framework\Http\Fpc\StorefrontNotFoundFpcStore;
use Weline\Framework\Http\NoRouterException;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\StorefrontLocale;
use Weline\Framework\Manager\ObjectManager;

final class ErrorPageRendererTest extends TestCase
{
    private static bool $processRequestSnapshotTaken = false;
    private static ?Request $processRequest = null;
    private static array $processRequestData = [];
    private static mixed $processRequestBag = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Rendering a 404 writes layout routing keys into the process Request bag
        // (data + query). Snapshot the pre-class state once; each test restores it
        // so nothing leaks into later test files of the same process.
        if (self::$processRequestSnapshotTaken) {
            return;
        }
        self::$processRequest = ObjectManager::_getInstance(Request::class);
        if (self::$processRequest !== null) {
            $data = new \ReflectionProperty(DataObject::class, '_data');
            self::$processRequestData = (array)$data->getValue(self::$processRequest);
            // ParameterBag is shared and mutated in place: restore a copy.
            $bag = new \ReflectionProperty(Request::class, 'parameterBag');
            $bagValue = $bag->getValue(self::$processRequest);
            self::$processRequestBag = $bagValue instanceof \Weline\Framework\Http\Request\ParameterBag
                ? clone $bagValue
                : $bagValue;
        }
        self::$processRequestSnapshotTaken = true;
    }

    protected function tearDown(): void
    {
        if (self::$processRequest !== null) {
            (new \ReflectionProperty(DataObject::class, '_data'))
                ->setValue(self::$processRequest, self::$processRequestData);
            (new \ReflectionProperty(Request::class, 'parameterBag'))
                ->setValue(self::$processRequest, self::$processRequestBag);
        }
        parent::tearDown();
    }
    public function testRenderHtmlIncludesStatusAndTitle(): void
    {
        // skip_static = generic fallback shell (no theme/special-FPC lookup).
        $html = ErrorPageRenderer::render(404, '未知的路由！', [
            'prefer_json' => false,
            'is_dev' => false,
            'home_href' => '/',
            'skip_static' => true,
        ]);

        self::assertStringContainsString('<!DOCTYPE html>', $html);
        self::assertStringContainsString('404', $html);
        self::assertStringContainsString('w-error', $html);
        self::assertGreaterThan(80, \strlen(\trim(\strip_tags($html))));
    }

    public function testRenderHtmlPrefersStorefrontFpcWhenAvailable(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }

        $marker = '<main data-testid="storefront-not-found-page">';
        $path = $this->writeFpcLeaf('<!DOCTYPE html><html><body>' . $marker . '</body></html>');
        try {
            $html = ErrorPageRenderer::render(404, '未知的路由！', [
                'prefer_json' => false,
                'is_dev' => false,
                'home_href' => '/',
            ]);

            self::assertStringContainsString($marker, $html);
            self::assertStringNotContainsString('w-error', $html);
        } finally {
            @\unlink($path);
            @\unlink($path . '.ok');
        }
    }

    public function testSkipStaticBypassesStorefrontFpc(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }

        $marker = '<main data-testid="must-not-reuse-fpc-404">';
        $path = $this->writeFpcLeaf('<!DOCTYPE html><html><body>' . $marker . '</body></html>');
        try {
            $html = ErrorPageRenderer::render(404, '未知的路由！', [
                'prefer_json' => false,
                'is_dev' => false,
                'home_href' => '/',
                'skip_static' => true,
            ]);

            self::assertStringNotContainsString($marker, $html);
            self::assertStringContainsString('404', $html);
        } finally {
            @\unlink($path);
            @\unlink($path . '.ok');
        }
    }

    public function testRenderHtmlDoesNotUseStorefrontFpcForBackendArea(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }

        $marker = '<main data-testid="backend-not-found-page">';
        $path = $this->writeFpcLeaf('<!DOCTYPE html><html><body>' . $marker . '</body></html>');
        try {
            $html = ErrorPageRenderer::render(404, '未知的路由！', [
                'prefer_json' => false,
                'is_dev' => false,
                'home_href' => '/',
                'area' => 'backend',
            ]);

            self::assertStringNotContainsString($marker, $html);
            self::assertStringContainsString('404', $html);
            self::assertStringContainsString('w-error', $html);
        } finally {
            @\unlink($path);
            @\unlink($path . '.ok');
        }
    }

    private function writeFpcLeaf(string $html): string
    {
        $path = StorefrontNotFoundFpcStore::filePath('default', StorefrontLocale::DEFAULT_LANG);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        // A leftover marker from a previous run would make read() self-heal-delete
        // this freshly written leaf; the fixture owns its marker state.
        @\unlink($path . '.ok');
        @\file_put_contents($path, $html);

        return $path;
    }

    public function testRenderJsonWhenPreferJson(): void
    {
        $json = ErrorPageRenderer::render(429, 'scope_rate_limited', [
            'prefer_json' => true,
            'request_id' => 'req-test-1',
        ]);
        $payload = \json_decode($json, true);

        self::assertIsArray($payload);
        self::assertFalse($payload['ok']);
        self::assertSame(429, $payload['status']);
        self::assertSame('Too Many Requests', $payload['error']);
        self::assertSame('scope_rate_limited', $payload['message']);
        self::assertSame('req-test-1', $payload['request_id']);
    }

    public function testNoRouterExceptionBodyIsRichHtml(): void
    {
        $ex = new NoRouterException(403, 'Forbidden by ACL');
        $body = $ex->getBody();

        self::assertSame(403, $ex->getStatusCode());
        self::assertStringContainsString('无权访问', $body);
        self::assertStringContainsString('Forbidden by ACL', $body);
        self::assertNotSame('403', \trim(\strip_tags($body)));
    }

    public function testDefaultMessageCatalog(): void
    {
        self::assertSame('Not Found', ErrorPageRenderer::defaultMessage(404));
        self::assertSame('Service Unavailable', ErrorPageRenderer::defaultMessage(503));
        self::assertSame('Too Many Requests', ErrorPageRenderer::defaultMessage(429));
    }

    public function testUnknownCodeFallsBackToDefaultTemplate(): void
    {
        $html = ErrorPageRenderer::render(418, 'I am a teapot', ['prefer_json' => false]);
        self::assertStringContainsString('418', $html);
        self::assertStringContainsString('I am a teapot', $html);
    }

    public function testIncludeTemplateUsesFiberOutputBufferNotNativeOb(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Http/ErrorPageRenderer.php'
        );
        $pos = \strpos($source, 'function includeTemplate');
        self::assertNotFalse($pos);
        $chunk = \substr($source, (int)$pos, 2200);
        self::assertStringContainsString('FiberOutputBuffer::beginCapture()', $chunk);
        self::assertStringContainsString('FiberOutputBuffer::endCapture()', $chunk);
        self::assertStringContainsString('FiberOutputBuffer::discardCapture()', $chunk);
        self::assertStringNotContainsString('ob_start()', $chunk);
        self::assertStringNotContainsString('ob_get_clean()', $chunk);
        self::assertStringNotContainsString('ob_end_clean()', $chunk);
    }

    /**
     * D-FW-15b（2026-11-28 生产实证）：兜底壳是面向访客的最后防线，曾把
     * `<html lang="zh-CN">` 与「返回首页/返回上一页」按钮硬编码中文——en_US
     * 404 叶同页混语。契约覆盖两条壳路径（builtinHtml heredoc 与
     * pub/errors/_shell.php 模板）：lang 走 resolveShellHtmlLang（override
     * 感知、BCP-47），按钮走 translateCatalogCopy 并经 vars 下发给模板。
     */
    public function testBuiltinShellNeverHardcodesZhLocaleContract(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Http/ErrorPageRenderer.php'
        );

        // lang 必须经 resolveShellHtmlLang 解析，heredoc 里不得硬编码 zh-CN。
        self::assertStringContainsString('function resolveShellHtmlLang(', $source);
        self::assertStringContainsString('WelineEnv::getLang()', $source);
        self::assertStringContainsString('<html lang="{$htmlLang}">', $source);

        // 按钮文案必须走翻译通道，heredoc 里不得硬编码中文按钮。
        self::assertStringContainsString("translateCatalogCopy('返回首页')", $source);
        self::assertStringContainsString("translateCatalogCopy('返回上一页')", $source);
        self::assertStringNotContainsString('>返回首页</a>', $source);
        self::assertStringNotContainsString('>返回上一页</button>', $source);
        // vars 必须把壳级本地化三件套下发给模板（_shell.php 消费的通道）。
        self::assertStringContainsString("'htmlLang' => self::resolveShellHtmlLang()", $source);
        self::assertStringContainsString("'backHomeLabel' => self::translateCatalogCopy('返回首页')", $source);
        self::assertStringContainsString("'backPrevLabel' => self::translateCatalogCopy('返回上一页')", $source);
        // includeTemplate 必须向 include 作用域暴露三件套变量。
        self::assertStringContainsString('$htmlLang = (string)($vars[\'htmlLang\'] ?? \'zh-CN\');', $source);
    }

    /**
     * D-FW-15b：pub/errors/_shell.php 是生产实际命中的壳（覆盖 builtinHtml）。
     * 它曾硬编码 <html lang="zh-CN"> + 中文按钮——这正是生产 en_US 404 混语的
     * 直接来源。契约：模板必须消费下发变量，不得出现硬编码形态。
     */
    public function testPubErrorsShellTemplateNeverHardcodesZhLocaleContract(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $shell = (string)\file_get_contents((string)\BP . 'pub/errors/_shell.php');
        self::assertNotSame('', $shell);

        self::assertStringNotContainsString('<html lang="zh-CN">', $shell);
        self::assertStringContainsString('<html lang="<?= $h($htmlLang) ?>">', $shell);
        self::assertStringNotContainsString('>返回首页</a>', $shell);
        self::assertStringNotContainsString('>返回上一页</button>', $shell);
        self::assertStringContainsString('<?= $h($backHomeLabel) ?>', $shell);
        self::assertStringContainsString('<?= $h($backPrevLabel) ?>', $shell);
    }

    /**
     * 行为验证：request language override 必须穿透到兜底壳的 html lang。
     */
    public function testBuiltinShellHtmlLangFollowsLanguageOverride(): void
    {
        if (!\class_exists(\Weline\Framework\App\State::class)
            || !\method_exists(\Weline\Framework\App\State::class, 'setRequestLanguageOverride')) {
            self::markTestSkipped('State override channel unavailable');
        }
        \Weline\Framework\App\State::setRequestLanguageOverride('en_US');
        try {
            $html = ErrorPageRenderer::render(404, 'missing', [
                'prefer_json' => false,
                'is_dev' => false,
                'home_href' => '/',
                'skip_static' => true,
            ]);
        } finally {
            \Weline\Framework\App\State::setRequestLanguageOverride('');
        }

        self::assertMatchesRegularExpression('/<html lang="en-US">/', $html);
        self::assertStringNotContainsString('<html lang="zh-CN">', $html);
    }
}
