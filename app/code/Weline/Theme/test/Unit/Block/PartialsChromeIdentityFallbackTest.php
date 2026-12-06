<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Block;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ThemeApplicationContext;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Block\Partials;

/**
 * D-FW-09（2026-11-28）use_original 时 chrome 身份 scope 回退契约。
 *
 * 生产缺陷实证：快照身份缺失（use_original=true 无布局快照）时旧实现硬编码回退
 * default.default.default 全域 scope，跨 scope 解析到 v3 而非 website scope 的 v81，
 * 「theme:update 通过但 chrome 永不上线」。修复后回落链必须先消费请求钉死的
 * ThemeApplicationContext（versionOwnerScope/themeVersionId 即服役权威）。
 *
 * chromeIdentityForTheme 是私有方法，反射调用只测身份解析语义——
 * 这正是跨 scope 错配的攻击面。
 */
final class PartialsChromeIdentityFallbackTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['frontend', 'backend'] as $area) {
            foreach (['runtime', 'editor', 'preview', 'asset'] as $purpose) {
                RequestContext::remove(ThemeApplicationContext::REQUEST_KEY_PREFIX . $area . '.' . $purpose);
            }
        }
    }

    private function invokeChromeIdentity(
        ?ThemeVersionIdentity $snapshotIdentity,
        int $themeId,
        string $area = 'frontend'
    ): ?ThemeVersionIdentity {
        $partials = (new \ReflectionClass(Partials::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(Partials::class, 'chromeIdentityForTheme');
        $method->setAccessible(true);

        return $method->invoke($partials, $snapshotIdentity, $themeId, $area);
    }

    private function installApplicationContext(
        int $themeId = 3,
        string $ownerScope = 'default.main.web',
        int $versionId = 81,
        int $revision = 7,
        string $area = 'frontend'
    ): ThemeApplicationContext {
        $context = new ThemeApplicationContext(
            provider: 'websites',
            scopeKey: 'default.main.web',
            storeMode: 'normal',
            area: $area,
            themeId: $themeId,
            versionOwnerScope: $ownerScope,
            versionOwnerStoreMode: 'normal',
            themeVersionId: $versionId,
            contentRevision: $revision,
            defaultLocale: 'en_US',
            contentScopes: [[
                'provider' => 'websites',
                'scope_key' => 'default.main.web',
                'store_mode' => 'normal',
            ]],
            purpose: 'runtime',
        );
        $context->install();

        return $context;
    }

    public function testMissingSnapshotUsesApplicationContextOwnerScopeNotGlobalDefault(): void
    {
        // 缺陷形态：use_original=true → 无快照。应用上下文钉着 website scope 的 v81。
        $this->installApplicationContext(themeId: 3, ownerScope: 'default.main.web', versionId: 81, revision: 7);

        $identity = $this->invokeChromeIdentity(null, 3);

        self::assertInstanceOf(ThemeVersionIdentity::class, $identity);
        // 修复前：canonicalScope 必为 default.default.default（错版 v3 的 owner）。
        self::assertSame('default.main.web', $identity->canonicalScope);
        self::assertSame(81, $identity->themeVersionId);
        self::assertSame(7, $identity->contentRevision);
        self::assertSame('normal', $identity->storeMode);
        self::assertSame(ThemeVersionIdentity::MODE_FORMAL, $identity->mode);
    }

    public function testApplicationContextOfOtherThemeIsNotConsumed(): void
    {
        // 应用上下文属于 theme 3，但解析目标是 theme 5 —— 不得错用。
        $this->installApplicationContext(themeId: 3, ownerScope: 'default.main.web', versionId: 81);

        // 无快照、无匹配应用上下文 → 走快照/scope 回落链。CLI 测试环境无 DB 版
        // 本行，getPublished 解析为空或抛错，最终 null（退化回 live source——安全向）。
        $identity = $this->invokeChromeIdentity(null, 5);

        if ($identity instanceof ThemeVersionIdentity) {
            // 即便某种环境解析出了版本，owner 也绝不能是 theme 3 的应用上下文版本号。
            self::assertNotSame(81, $identity->themeVersionId);
        } else {
            self::assertNull($identity);
        }
    }

    public function testSameThemeSnapshotIdentityFastPathUnchanged(): void
    {
        // 快照身份属于本主题 → 原样返回（布局继承时 chrome 同族，权威不变）。
        $snapshot = ThemeVersionIdentity::fromArray([
            'theme_id' => 3,
            'canonical_scope' => 'default.snap.web',
            'store_mode' => 'normal',
            'area' => 'frontend',
            'theme_version_id' => 42,
            'mode' => ThemeVersionIdentity::MODE_FORMAL,
            'content_revision' => 3,
        ]);

        $identity = $this->invokeChromeIdentity($snapshot, 3);

        self::assertSame($snapshot, $identity);
    }

    public function testApplicationContextBeatsForeignThemeSnapshotScope(): void
    {
        // 快照属于父主题（theme 9）：chrome 归活动主题——应用上下文才是服役权威，
        // 不得沿用父主题快照的 scope 去解析本主题版本。
        $this->installApplicationContext(themeId: 3, ownerScope: 'default.main.web', versionId: 81, revision: 7);
        $foreignSnapshot = ThemeVersionIdentity::fromArray([
            'theme_id' => 9,
            'canonical_scope' => 'default.default.default',
            'store_mode' => 'normal',
            'area' => 'frontend',
            'theme_version_id' => 3,
            'mode' => ThemeVersionIdentity::MODE_FORMAL,
            'content_revision' => 1,
        ]);

        $identity = $this->invokeChromeIdentity($foreignSnapshot, 3);

        self::assertInstanceOf(ThemeVersionIdentity::class, $identity);
        self::assertSame('default.main.web', $identity->canonicalScope);
        self::assertSame(81, $identity->themeVersionId);
    }
}
