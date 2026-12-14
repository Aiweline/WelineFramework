<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Router;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 6), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_CODE_PATH ?? APP_PATH . 'code' . DS);

use PHPUnit\Framework\TestCase;
use Weline\Framework\Router\StorefrontPathClaimRegistry;

/**
 * 店面路径认领登记表（2026-12-14 用户架构裁决补充）：
 *
 * 预先拦截（非法前缀门禁）在拒绝一个形似货币/语言的段之前，必须先问：
 * 「这个段是否被静态路由 / Router.php 声明 / URL 重写认领？认领则放行给路由器裁决。」
 * 否则会误杀 /FAQ、/en_US 这类真实路径。
 *
 * 认领声明源三层，任一命中即认领：
 *  1. 静态路由表首段；
 *  2. Router.php 的 storefrontPathClaims()（segments 字面量 + patterns 正则）；
 *  3. URL 重写表首段集合（按 website）。
 */
final class StorefrontPathClaimRegistryTest extends TestCase
{
    private static function registry(
        array $staticSegments = [],
        array $declaredSegments = [],
        array $declaredPatterns = [],
        array $rewriteSegments = [],
    ): StorefrontPathClaimRegistry {
        return new StorefrontPathClaimRegistry(
            staticSegmentsProvider: static fn(): array => \array_fill_keys($staticSegments, true),
            declaredClaimsProvider: static fn(): array => [
                'segments' => $declaredSegments,
                'patterns' => $declaredPatterns,
            ],
            rewriteSegmentsProvider: static fn(): array => \array_fill_keys($rewriteSegments, true),
        );
    }

    public function testClaimsStaticRouteFirstSegment(): void
    {
        $r = self::registry(staticSegments: ['blog', 'customer']);
        self::assertTrue($r->claims('blog'));
        self::assertFalse($r->claims('ABC'));
    }

    public function testClaimsDeclaredLiteralSegment(): void
    {
        // Router.php 声明：我认领 FAQ 这个首段
        $r = self::registry(declaredSegments: ['FAQ']);
        self::assertTrue($r->claims('FAQ'));
        self::assertFalse($r->claims('faq'), '字面量大小写敏感（路径段原样）');
    }

    public function testClaimsDeclaredPattern(): void
    {
        // Router.php 声明正则：#^[A-Z]{3}-guide$#
        $r = self::registry(declaredPatterns: ['#^[A-Z]{3}-guide$#']);
        self::assertTrue($r->claims('GBP-guide'));
        self::assertFalse($r->claims('GBP-other'));
        self::assertFalse($r->claims('gbp-guide'));
    }

    public function testClaimsRewriteFirstSegment(): void
    {
        $r = self::registry(rewriteSegments: ['FAQ', 'destinations']);
        self::assertTrue($r->claims('FAQ'));
        self::assertTrue($r->claims('destinations'));
        self::assertFalse($r->claims('XYZ'));
    }

    public function testAnySourceClaims(): void
    {
        $r = self::registry(
            staticSegments: ['blog'],
            declaredSegments: ['FAQ'],
            rewriteSegments: ['about'],
        );
        self::assertTrue($r->claims('blog'));
        self::assertTrue($r->claims('FAQ'));
        self::assertTrue($r->claims('about'));
        self::assertFalse($r->claims('NOPE'));
    }

    public function testEmptySegmentNeverClaimed(): void
    {
        $r = self::registry(declaredSegments: ['']);
        self::assertFalse($r->claims(''));
    }

    public function testProviderFailureDoesNotClaim(): void
    {
        $r = new StorefrontPathClaimRegistry(
            staticSegmentsProvider: static function (): array {
                throw new \RuntimeException('registry unavailable');
            },
            declaredClaimsProvider: static fn(): array => ['segments' => [], 'patterns' => []],
            rewriteSegmentsProvider: static fn(): array => [],
        );
        // 单源失败不影响其它源；该源视为未认领
        self::assertFalse($r->claims('ABC'));
    }

    public function testProvidersResolvedOncePerProcess(): void
    {
        $calls = 0;
        $r = new StorefrontPathClaimRegistry(
            staticSegmentsProvider: static function () use (&$calls): array {
                $calls++;
                return ['blog' => true];
            },
            declaredClaimsProvider: static fn(): array => ['segments' => [], 'patterns' => []],
            rewriteSegmentsProvider: static fn(): array => [],
        );
        $r->claims('blog');
        $r->claims('blog');
        $r->claims('other');
        self::assertSame(1, $calls, '静态源每进程只解析一次');
    }

    public function testInvalidPatternIsIgnored(): void
    {
        $r = self::registry(declaredPatterns: ['not-a-valid-regex', '#^[A-Z]{3}$#']);
        self::assertFalse($r->claims('AB'));
        self::assertTrue($r->claims('ABC'));
    }
}
