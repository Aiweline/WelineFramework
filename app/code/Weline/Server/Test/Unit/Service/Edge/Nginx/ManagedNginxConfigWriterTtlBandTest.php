<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Edge\Nginx;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Test\ProjectRoot;
use Weline\Server\Service\Edge\Nginx\FpcHtmlDiskTtlBandCompiler;
use Weline\Server\Service\Edge\Nginx\ManagedNginxConfigWriter;
use Weline\Server\Service\Edge\Nginx\ManagedNginxPaths;

\defined('DS') || \define('DS', \DIRECTORY_SEPARATOR);
ProjectRoot::defineBp(__DIR__);

/**
 * html-disk 边缘 TTL 分组带（D-FW-EDGE-TTL，2026-12-10）：
 * per-band 正则 location 复制 try_files 管线、携带本带 TTL 字面量；
 * 先匹配先生效，排在 location /（fallback 3600）之前；
 * short 带精确同步 policy，stable 带封顶 86400。
 *
 * 编译器读取真实仓 generated/framework/controller_extra.php——
 * 本仓 dev 环境恒有启用声明；缺失时跳过结构断言（与 hanfu 测试同口径）。
 */
final class ManagedNginxConfigWriterTtlBandTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wls-nginx-ttl-band-'
            . \bin2hex(\random_bytes(8));
        self::assertTrue(\mkdir($this->root, 0700, true));
        $canonical = \realpath($this->root);
        self::assertIsString($canonical);
        $this->root = $canonical;
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testCompilerGroupsShortAndStableBands(): void
    {
        $bands = (new FpcHtmlDiskTtlBandCompiler())->compileBands();
        if ($bands === []) {
            self::markTestSkipped('generated/framework/controller_extra.php 无启用 fpc 声明（未编译）');
        }
        $ttls = \array_column($bands, 'ttl');
        self::assertContains(3600, $ttls, 'short 带（搜索/促销 3600）必须存在');
        self::assertContains(86400, $ttls, 'stable 带默认封顶 86400 必须存在');
        foreach ($bands as $band) {
            self::assertStringNotContainsString(
                '.xml',
                $band['regex'],
                '带扩展名 pattern（RSS/robots/sitemap）不得进入 HTML band（防抢占静态 location）'
            );
            self::assertStringNotContainsString('.txt', $band['regex']);
            self::assertStringContainsString(
                '[a-z]{2}_[A-Za-z]{2,3}',
                $band['regex'],
                '每条正则必须携带可选 locale 前缀（/en_US/product/foo 形态）'
            );
        }
        // short 必须先于 stable：/blog/rss 先于 /blog/* 命中（先匹配先生效）。
        $firstStable = null;
        $lastShort = null;
        foreach ($bands as $i => $band) {
            if ($band['ttl'] === 86400 && $firstStable === null) {
                $firstStable = $i;
            }
            if ($band['ttl'] === 3600) {
                $lastShort = $i;
            }
        }
        if ($firstStable !== null && $lastShort !== null) {
            self::assertLessThan($firstStable, $lastShort, 'short 带必须排在 stable 带之前');
        }
    }

    public function testGeneratedConfEmitsBandRegexLocationsBeforeFallback(): void
    {
        $bands = (new FpcHtmlDiskTtlBandCompiler())->compileBands();
        $paths = new ManagedNginxPaths($this->root, [
            'runtime_root' => 'runtime',
            'install_root' => 'install',
            'listen_http' => 18092,
            'listen_https' => 18492,
            'edge_cache' => true,
            'edge_cache_dynamic' => true,
            'gzip' => true,
        ]);
        $paths->ensureRuntimeDirectories();
        $result = (new ManagedNginxConfigWriter($paths))->write(19092, '127.0.0.1', ['_']);
        $config = \file_get_contents($result['conf']);
        self::assertIsString($config);

        if ($bands === []) {
            self::markTestSkipped('无 band 编译产物时本用例无断言对象');
        }

        $genericStart = \strpos($config, '        location / {');
        self::assertIsInt($genericStart);

        self::assertStringContainsString('# html-disk TTL band #', $config);
        $firstBandPos = \strpos($config, '# html-disk TTL band #');
        self::assertIsInt($firstBandPos);
        self::assertLessThan(
            $genericStart,
            $firstBandPos,
            'band 正则 location 必须排在 location / 之前（正则先匹配先生效，fallback 兜底）'
        );

        // band 必须排在静态扩展名正则之后——RSS/css 等带扩展名 URL 仍归静态 location。
        $cssRegexPos = \strpos($config, 'location ~* \.css$');
        self::assertIsInt($cssRegexPos);
        self::assertLessThan(
            $firstBandPos,
            $cssRegexPos,
            '静态扩展名正则 location 必须先于 band（防 band 通配吞掉扩展名 URL 的既有语义）'
        );

        // stable 带：86400 封顶；short 带：3600 精确同步。
        self::assertMatchesRegularExpression(
            '/location ~ "[^"]+" \{\n            error_page 418 = @wls_html_origin;[\s\S]*?CDN-Cache-Control "public, max-age=86400" always;/',
            $config,
            'stable 带正则 location 必须携带 max-age=86400（purge 失败兜底预算）'
        );
        self::assertMatchesRegularExpression(
            '/location ~ "[^"]+" \{\n            error_page 418 = @wls_html_origin;[\s\S]*?CDN-Cache-Control "public, max-age=3600" always;/',
            $config,
            'short 带正则 location 必须携带 max-age=3600（与 policy 精确同步）'
        );

        // 每个 band location 复制完整 try_files 管线：miss 仍走 @wls_html_origin。
        $bandSection = \substr($config, $firstBandPos, $genericStart - $firstBandPos);
        self::assertStringContainsString('try_files $uri/index.html.br =418;', $bandSection);
        self::assertStringContainsString('if ($wls_fpc_html_disk_try = 0)', $bandSection);
        self::assertStringContainsString('Content-Encoding br always;', $bandSection);
        self::assertStringContainsString('X-Weline-FPC-Source html-disk always;', $bandSection);
        self::assertStringContainsString(
            'var/maintenance/edge.on',
            $bandSection,
            '维护态旁路在 band 内同样生效（与 location / 同管线）'
        );

        // fallback：location / 自身携带 3600（不再是写死的 300）。
        $genericBlock = \substr($config, $genericStart);
        self::assertStringContainsString('CDN-Cache-Control "public, max-age=3600" always;', $genericBlock);
    }

    private function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = \scandir($dir);
        if (!\is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (\is_dir($path) && !\is_link($path)) {
                $this->removeTree($path);
                continue;
            }
            @\unlink($path);
        }
        @\rmdir($dir);
    }
}
