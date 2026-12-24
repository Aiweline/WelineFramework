<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmStaticDependencies;

/**
 * 协助烤包的内容寻址静态依赖契约（2026-12-24 耗材站样式错乱根因）：
 *
 * theme-head / widget-assets 包名键含渲染机自身主题代次，本机渲染引用的包在被协助方
 * 必然不存在（线上实测 404），且出 HTML 改写器对内容寻址 URL 原样保留。
 * 契约：协助方收集进包 → 被协助方只补缺、同名须同字节 → 独立扫描 HTML 门禁。
 */
final class FpcWarmStaticDependenciesTest extends TestCase
{
    private const HEAD = 'Weline/mro/Weline/Theme/theme-head/';
    private const WIDGET = 'Weline/mro/Weline/Theme/widget-assets/';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/fw-static-deps-' . \getmypid() . '-' . \bin2hex(\random_bytes(3));
        \mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->root === '' || !\is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? \rmdir($f->getPathname()) : \unlink($f->getPathname());
        }
        \rmdir($this->root);
    }

    public function testExtractRefsOnlyContentAddressedPacks(): void
    {
        $css = \str_repeat('a', 64);
        $js = \str_repeat('b', 64);
        $widget = \str_repeat('c', 64);
        $html = '<link href="/static/' . self::HEAD . $css . '.css">'
            . '<script src="/static/' . self::HEAD . $js . '.js?v=1"></script>'
            . '<link href="/static/' . self::WIDGET . $widget . '.css">'
            . '<link href="/static/' . self::HEAD . $css . '.css">'
            . '<script src="/static/mro/v1/84424daddbc4/Weline/mro/frontend/assets/js/mro-chrome.js"></script>'
            . '<link href="/Weline/Theme/view/statics/css/storefront-float-layer.css">';

        self::assertSame([
            self::HEAD . $css . '.css',
            self::HEAD . $js . '.js',
            self::WIDGET . $widget . '.css',
        ], FpcWarmStaticDependencies::extractRefs($html));
        self::assertSame([], FpcWarmStaticDependencies::extractRefs('<html>no static</html>'));
    }

    public function testCollectInstallVerifyRoundTrip(): void
    {
        $local = $this->root . '/local-static';
        $target = $this->root . '/target-static';
        $pkg = $this->root . '/pkg';
        $rel = self::HEAD . \str_repeat('d', 64) . '.css';
        $this->write($local . '/' . $rel, 'body{color:#111}');
        $html = '<link href="/static/' . $rel . '">';
        $this->writePackageEntry($pkg, $html, false);

        $deps = new FpcWarmStaticDependencies();
        $collected = $deps->collect($pkg, FpcWarmStaticDependencies::extractRefs($html), $local);
        self::assertTrue($collected['ok'], \json_encode($collected));
        self::assertSame(1, $collected['assets']);
        self::assertSame([FpcWarmStaticDependencies::INDEX_FILE, 'static/' . $rel], $deps->packageFiles($pkg));

        $before = $deps->verify($pkg, $target);
        self::assertFalse($before['ok']);
        self::assertStringStartsWith('static_dependencies_missing:1:', (string)$before['reason']);

        $installed = $deps->install($pkg, $target);
        self::assertTrue($installed['ok'], \json_encode($installed));
        self::assertSame(1, $installed['installed']);
        self::assertSame('body{color:#111}', \file_get_contents($target . '/' . $rel));

        $again = $deps->install($pkg, $target);
        self::assertSame(['ok' => true, 'installed' => 0, 'present' => 1], $again);

        $after = $deps->verify($pkg, $target);
        self::assertSame(['ok' => true, 'checked' => 1], $after);
    }

    public function testCollectFailsWhenLocalRenderReferencesMissingPack(): void
    {
        $rel = self::HEAD . \str_repeat('e', 64) . '.css';
        $res = (new FpcWarmStaticDependencies())->collect($this->root . '/pkg', [$rel], $this->root . '/empty-static');

        self::assertFalse($res['ok']);
        self::assertSame('static_dependency_missing_locally:' . $rel, $res['reason']);
    }

    public function testInstallRejectsConflictAndCorruption(): void
    {
        $local = $this->root . '/local-static';
        $target = $this->root . '/target-static';
        $pkg = $this->root . '/pkg';
        $rel = self::HEAD . \str_repeat('f', 64) . '.css';
        $this->write($local . '/' . $rel, 'a{}');
        $deps = new FpcWarmStaticDependencies();
        self::assertTrue($deps->collect($pkg, [$rel], $local)['ok']);

        $this->write($target . '/' . $rel, 'b{}');
        self::assertSame(
            ['ok' => false, 'reason' => 'static_dependency_conflict:' . $rel],
            $deps->install($pkg, $target)
        );

        \unlink($target . '/' . $rel);
        \file_put_contents($pkg . '/static/' . $rel, 'tampered');
        self::assertSame(
            ['ok' => false, 'reason' => 'static_dependency_corrupt:' . $rel],
            $deps->install($pkg, $target)
        );
    }

    public function testVerifyReadsBrotliPayloads(): void
    {
        if (!\function_exists('brotli_compress')) {
            self::markTestSkipped('ext-brotli not loaded');
        }
        $target = $this->root . '/target-static';
        $pkg = $this->root . '/pkg';
        $rel = self::WIDGET . \str_repeat('1', 64) . '.js';
        $this->writePackageEntry($pkg, '<script src="/static/' . $rel . '"></script>', true);

        $missing = (new FpcWarmStaticDependencies())->verify($pkg, $target);
        self::assertSame('static_dependencies_missing:1:' . $rel, $missing['reason']);

        $this->write($target . '/' . $rel, 'x');
        self::assertSame(['ok' => true, 'checked' => 1], (new FpcWarmStaticDependencies())->verify($pkg, $target));
    }

    public function testPackageWithoutIndexInstallsNothing(): void
    {
        $pkg = $this->root . '/pkg';
        \mkdir($pkg, 0775, true);

        self::assertSame(
            ['ok' => true, 'installed' => 0, 'present' => 0],
            (new FpcWarmStaticDependencies())->install($pkg, $this->root . '/target-static')
        );
    }

    private function write(string $path, string $bytes): void
    {
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            \mkdir($dir, 0775, true);
        }
        \file_put_contents($path, $bytes);
    }

    private function writePackageEntry(string $pkg, string $html, bool $brotli): void
    {
        $body = $brotli ? (string)\brotli_compress($html) : $html;
        $rel = 'payloads/aa/' . \hash('sha256', $body) . ($brotli ? '.br' : '.html');
        $this->write($pkg . '/' . $rel, $body);
        $this->write($pkg . '/entries.jsonl', \json_encode([
            'full_uri' => 'https://www.example.com/',
            'body_relpath' => $rel,
            'encoding' => $brotli ? 'br' : 'identity',
        ]) . "\n");
    }
}
