<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-17（2026-11-29 生产实证，W20 排障链）：theme asset URL 无指纹三层凝滞。
 *
 * 生产事故链：hanfu-pdp-cta.js 部署新码后——
 * ①浏览器 immutable 一年缓存不重取（URL 无指纹，reload/ignoreCache 均不触发重验证）；
 * ②Cloudflare 边缘缓存旧字节（cdn-purge 后才缓解，但浏览器层仍死）；
 * ③源站 pub/static 镜像 mtime 门控永无刷新机会——nginx 直serve磁盘旧文件，
 *   PHP publishForRequestPath 的按需发布通道被旁路。
 * 结果：主题 JS 修复上线后所有回访用户永吃旧逻辑。
 *
 * 契约：
 * 1. buildThemeAssetUrl 对 js/css 必须注入文件名级指纹（name.v-<hash16>.ext）；
 * 2. 指纹解析自愈——publishForRequestPath 必须把指纹名剥离后解析源文件，
 *    且发布目标保留指纹名（新指纹文件盘上不存在 → nginx 418 → PHP 按需发布新字节）；
 * 3. 指纹memo键必须含 mtime（常驻 worker 部署后不吐换代前指纹）。
 */
final class ThemeAssetFingerprintContractTest extends TestCase
{
    public function testFingerprintInjectionAndStripContract(): void
    {
        $src = $this->gatewaySource();

        // 指纹注入只限 js/css 主题资产。
        self::assertStringContainsString("preg_match('/\\.(js|css)$/i', \$relativePath)", $src);
        self::assertStringContainsString("'.v-' . \$fp . '", $src);
        // 已带指纹不重复注入（幂等）。
        self::assertStringContainsString('stripContentFingerprint($relativePath) !== $relativePath', $src);

        // 发布侧：源解析用剥离指纹的路径，发布目标保留原始（指纹）路径。
        self::assertStringContainsString('$sourceRelativePath = self::stripContentFingerprint($relativePath);', $src);
        $publishPos = strpos($src, '$sourceRelativePath = self::stripContentFingerprint');
        $targetPos = strpos($src, 'str_replace(DIRECTORY_SEPARATOR, \'/\', $relativePath);', (int)$publishPos);
        self::assertNotFalse($targetPos, 'publish target must keep the fingerprinted relative path');
        self::assertGreaterThan($publishPos, $targetPos);

        // memo 键含解析后文件 mtime——换代后键变重算。
        self::assertMatchesRegularExpression(
            '/\$memoKey = \$resolvedFile \. \'\|\' \. \(filemtime\(\$resolvedFile\)/',
            $src,
        );
        // 指纹剥离器形态契约：仅 js/css、仅 .v-<hex8-64> 段。
        self::assertStringContainsString('\\.v-[a-f0-9]{8,64}(\\.(?:js|css))$', $src);
    }

    public function testStripContentFingerprintBehavior(): void
    {
        // 行内执行同款正则验证剥离语义（与生产实现同一表达式）。
        $strip = static fn(string $p): string => preg_replace('/\.v-[a-f0-9]{8,64}(\.(?:js|css))$/i', '$1', $p) ?? $p;
        self::assertSame('assets/js/hanfu-pdp-cta.js', $strip('assets/js/hanfu-pdp-cta.v-0123456789abcdef.js'));
        self::assertSame('x/y/style.css', $strip('x/y/style.v-aabbccdd.css'));
        // 非指纹形态原样保留：无扩展、非 hex、其它扩展名。
        self::assertSame('assets/js/hanfu-pdp-cta.js', $strip('assets/js/hanfu-pdp-cta.js'));
        self::assertSame('assets/img/logo.v-aabbccdd.png', $strip('assets/img/logo.v-aabbccdd.png'));
        self::assertSame('a.v-zzzz.js', $strip('a.v-zzzz.js'));
    }

    private function gatewaySource(): string
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $path = (string)\BP . '/app/code/Weline/Theme/Service/ThemeResourceGateway.php';
        self::assertFileExists($path);

        return (string)\file_get_contents($path);
    }
}
