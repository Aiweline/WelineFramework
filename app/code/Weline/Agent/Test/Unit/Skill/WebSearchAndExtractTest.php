<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Skill;

// schema 断言会触发 __() → i18n → AbstractModel::getModelFields 读 PROD/DEV 常量
// （生产由 App.php define，CLI 裸跑未定义即假错误）——与框架既有测试同口径补定义
defined('PROD') or define('PROD', false);
defined('DEV') or define('DEV', true);

use PHPUnit\Framework\TestCase;
use Weline\Agent\Skill\HttpSkill;
use Weline\Agent\Skill\WebSearchSkill;

/**
 * BUG-339：web.search 解析器 + http.request format=text 提取契约。
 *
 * 病灶实证（sess2700 汉服尺码调研）：技能面无搜索通道，模型用 http.request
 * 裸抓 html.duckduckgo.com 三连 cURL 28 超时；博客精读回灌原始 HTML 噪音
 * 烧上下文。本测试钉住两件的解析/提取核心契约：
 * ①DDG html 端点结果页 → 结构化清单（title/url/snippet）；
 * ②uddg 跳转壳解码出真实 URL；③HTML→纯文本剥离 script/style/标签；
 * ④块级边界还原换行、空白压缩；⑤空/畸形输入不炸。
 */
final class WebSearchAndExtractTest extends TestCase
{
    /** @return list<array{title:string,url:string,snippet:string}> */
    private function invokeParse(string $html, int $max = 8): array
    {
        $skill = (new \ReflectionClass(WebSearchSkill::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(WebSearchSkill::class, 'parseResults');
        $m->setAccessible(true);
        return $m->invoke($skill, $html, $max);
    }

    private function invokeUnwrap(string $href): string
    {
        $skill = (new \ReflectionClass(WebSearchSkill::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(WebSearchSkill::class, 'unwrapDuckDuckGoRedirect');
        $m->setAccessible(true);
        return $m->invoke($skill, $href);
    }

    private function invokeExtract(string $html): string
    {
        $skill = (new \ReflectionClass(HttpSkill::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(HttpSkill::class, 'extractReadableText');
        $m->setAccessible(true);
        return $m->invoke($skill, $html);
    }

    private function fixtureDdgHtml(): string
    {
        return '<html><body>'
            . '<div class="result">'
            . '<a class="result__a" href="//duckduckgo.com/l/?uddg=https%3A%2F%2Fexample.com%2Fsize-guide&amp;rut=abc123">Hanfu Size Chart Guide</a>'
            . '<a class="result__snippet" href="//duckduckgo.com/l/?uddg=https%3A%2F%2Fexample.com%2Fsize-guide">Learn how to measure bust waist for hanfu sizing.</a>'
            . '</div>'
            . '<div class="result">'
            . '<a class="result__a" href="//duckduckgo.com/l/?uddg=https%3A%2F%2Fshop.example.org%2Fcharts&amp;rut=def456">Size Charts - Shop</a>'
            . '<a class="result__snippet">Second snippet text here.</a>'
            . '</div>'
            . '</body></html>';
    }

    public function testParseResultsExtractsTitleUrlSnippet(): void
    {
        $out = $this->invokeParse($this->fixtureDdgHtml());
        $this->assertCount(2, $out);
        $this->assertSame('Hanfu Size Chart Guide', $out[0]['title']);
        $this->assertSame('https://example.com/size-guide', $out[0]['url'], 'uddg 跳转壳必须解码出真实 URL');
        $this->assertStringContainsString('measure bust waist', $out[0]['snippet']);
        $this->assertSame('https://shop.example.org/charts', $out[1]['url']);
    }

    public function testParseRespectsMaxResults(): void
    {
        $out = $this->invokeParse($this->fixtureDdgHtml(), 1);
        $this->assertCount(1, $out);
    }

    public function testParseEmptyAndGarbageSafe(): void
    {
        $this->assertSame([], $this->invokeParse(''));
        $this->assertSame([], $this->invokeParse('<html><body><p>no results here</p></body></html>'));
    }

    public function testUnwrapDecodesUddgShell(): void
    {
        $this->assertSame(
            'https://example.com/path?a=1&b=2',
            $this->invokeUnwrap('//duckduckgo.com/l/?uddg=https%3A%2F%2Fexample.com%2Fpath%3Fa%3D1%26b%3D2&rut=xyz')
        );
    }

    public function testUnwrapPassesThroughNonShellUrl(): void
    {
        $this->assertSame('https://direct.example.com/x', $this->invokeUnwrap('https://direct.example.com/x'));
        $this->assertSame('', $this->invokeUnwrap(''));
    }

    public function testExtractStripsScriptStyleTags(): void
    {
        $html = '<html><head><style>body{color:red}</style><script>var x=1;</script></head>'
            . '<body><h1>标题</h1><p>第一段正文。</p><p>第二段正文。</p>'
            . '<script>alert("noise")</script></body></html>';
        $text = $this->invokeExtract($html);
        $this->assertStringContainsString('标题', $text);
        $this->assertStringContainsString('第一段正文。', $text);
        $this->assertStringNotContainsString('alert', $text, 'script 必须剥离');
        $this->assertStringNotContainsString('color:red', $text, 'style 必须剥离');
        $this->assertStringNotContainsString('<p>', $text, '标签必须剥尽');
    }

    public function testExtractPreservesBlockBoundaries(): void
    {
        $html = '<div><p>甲段</p><p>乙段</p><ul><li>条目一</li><li>条目二</li></ul></div>';
        $text = $this->invokeExtract($html);
        $this->assertStringContainsString("甲段\n乙段", $text, '段落边界必须还原换行而非粘连');
        $this->assertStringContainsString('- 条目一', $text, '列表项带 - 前缀');
    }

    public function testExtractCompressesWhitespaceNoise(): void
    {
        $html = "<div><p>行内   多空格</p>\n\n\n\n\n<p>隔段</p></div>";
        $text = $this->invokeExtract($html);
        $this->assertStringContainsString('行内 多空格', $text, '行内连续空白归一');
        $this->assertStringNotContainsString("\n\n\n", $text, '连续换行压缩');
    }

    public function testExtractEntityDecode(): void
    {
        $html = '<p>Tom &amp; Jerry &lt;3 &quot;quote&quot;</p>';
        $text = $this->invokeExtract($html);
        $this->assertStringContainsString('Tom & Jerry <3 "quote"', $text);
    }

    public function testWebSearchSchemaAndPermission(): void
    {
        $skill = (new \ReflectionClass(WebSearchSkill::class))->newInstanceWithoutConstructor();
        $this->assertSame('web.search', $skill->getCode());
        $params = $skill->getParameters();
        $this->assertContains('query', $params['required']);
        // 权限与 http.request 同口径：能直连网页的角色天然可搜
        $this->assertSame(['http.request'], $skill->getPermissionRequired());
        $this->assertFalse($skill->isDangerous(), '搜索零副作用不得审批闸');
        $this->assertFalse($skill->requiresConfirmation());
    }

    public function testHttpSkillSchemaExposesFormatParam(): void
    {
        $skill = (new \ReflectionClass(HttpSkill::class))->newInstanceWithoutConstructor();
        $params = $skill->getParameters();
        $this->assertArrayHasKey('format', $params['properties'], 'format=text 必须在 schema 暴露——模型靠 schema 发现能力');
        $this->assertContains('text', $params['properties']['format']['enum']);
    }
}
