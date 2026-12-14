<?php

declare(strict_types=1);

namespace Weline\Visitor\Test\Unit\View;

use PHPUnit\Framework\TestCase;

/**
 * 分析/营销脚本必须同意门控：未取得同意前不得加载 GA4 与 GTM 容器。
 */
final class VisitorGtmConsentGateTest extends TestCase
{
    public function testGtmLoaderIsConsentGated(): void
    {
        $source = (string)\file_get_contents(BP . 'app/code/Weline/Visitor/view/statics/js/pixel.js');

        self::assertStringContainsString(
            'consentAllowed: __visitorMarketingConsentAllowsStorage()',
            $source,
            'GTM 配置必须携带营销同意标记',
        );
        self::assertStringContainsString(
            'runtime.consentAllowed !== true',
            $source,
            'GTM 加载器必须在未同意时提前返回',
        );
    }

    public function testConsentDefaultsToDenyWhenModuleDisabled(): void
    {
        foreach ([
            'app/code/Weline/Visitor/view/statics/js/pixel.js',
            'app/code/Weline/Visitor/view/taglib/js/pixel.phtml',
        ] as $relative) {
            $source = (string)\file_get_contents(BP . $relative);
            self::assertStringContainsString('var defaultDeny = __visitorConfigBool(defaultDenyFlag, true);', $source, $relative);
            self::assertStringContainsString('__visitorConsentDenyRegions', $source, $relative);
            self::assertStringContainsString('return effectiveDefaultDeny ? grantedNow : true;', $source, $relative);
            self::assertStringContainsString('return consent[key] === true;', $source, $relative);
        }
    }

    /**
     * 回归钉（2026-12-15 断链）：水合不得以 consent.enabled 为门——它是唯一每请求通道，
     * 还承担访客地区回带。同意模块未启用时地区未知 fail-closed 会让全部访客被默认拒绝，
     * GA4/GTM 永久不加载（specpartssupply.com 全新安装实测）。
     */
    public function testHydrationIsNotGatedByConsentEnabled(): void
    {
        foreach ([
            'app/code/Weline/Visitor/view/statics/js/pixel.js',
            'app/code/Weline/Visitor/view/taglib/js/pixel.phtml',
        ] as $relative) {
            $source = (string)\file_get_contents(BP . $relative);
            self::assertMatchesRegularExpression(
                '/function __hydrateVisitorConsentState\(\) \{\s*\/\//',
                $source,
                $relative . '：水合函数体首行必须是注释（不得以 consent.enabled 提前 return）',
            );
            self::assertDoesNotMatchRegularExpression(
                '/function __hydrateVisitorConsentState\(\) \{[\s\S]{0,400}?consentConfig\.enabled/',
                $source,
                $relative . '：水合不得读取 consent.enabled 作为运行门槛',
            );
        }
    }

    public function testGa4LoaderIsConsentGated(): void
    {
        $source = (string)\file_get_contents(BP . 'app/code/Weline/Visitor/view/statics/js/pixel.js');
        self::assertStringContainsString("__visitorConsentAllows('analytics')", $source);
        self::assertStringContainsString('runtime.eventsAllowed === true', $source);
    }

    public function testConsentStorageChangeReevaluatesLoaders(): void
    {
        foreach ([
            'app/code/Weline/Visitor/view/statics/js/pixel.js',
            'app/code/Weline/Visitor/view/taglib/js/pixel.phtml',
        ] as $relative) {
            $source = (string)\file_get_contents(BP . $relative);
            // 跨标签页 ping → 回源水合（同页 storage 事件不 fire，不能直接重估）。
            self::assertMatchesRegularExpression(
                "/weline:consent-changed:ping'\\)[\\s\\S]{0,200}__hydrateVisitorConsentState\\(\\)/",
                $source,
                $relative . '：跨标签页同意 ping 必须触发服务端状态水合',
            );
            // 同页同意变化走 weline:consent-changed 事件重估门闩。
            self::assertMatchesRegularExpression(
                "/addEventListener\\('weline:consent-changed'[\\s\\S]{0,300}__loadVisitorGa4\\(\\);[\\s\\S]{0,120}__loadVisitorGtm\\(\\);/",
                $source,
                $relative . '：weline:consent-changed 必须重估 GA4/GTM 加载',
            );
        }
    }

    public function testConsentStateHasUniqueWriterAndHydrator(): void
    {
        foreach ([
            'app/code/Weline/Visitor/view/statics/js/pixel.js',
            'app/code/Weline/Visitor/view/taglib/js/pixel.phtml',
        ] as $relative) {
            $source = (string)\file_get_contents(BP . $relative);
            // 服务端→页面的唯一写链：水合器 + 写入器 + 横幅可复用的导出。
            self::assertStringContainsString('function __writeWelineConsentState(', $source, $relative);
            self::assertStringContainsString('window.__welineWriteConsentState = __writeWelineConsentState;', $source, $relative);
            self::assertStringContainsString('function __hydrateVisitorConsentState(', $source, $relative);
            // marketing 类别必须映射到营销存储键（GA4/GTM/sticky 门闩读取点）。
            self::assertStringContainsString('state[__visitorMarketingStorageKey()] = state.marketing;', $source, $relative);
            // 写入必须广播 weline:consent-changed（同页门闩重估触发器）。
            self::assertStringContainsString("CustomEvent('weline:consent-changed'", $source, $relative);
            // 时间戳守卫：旧响应不得覆盖新操作。
            self::assertMatchesRegularExpression('/existing\\.__ts[^>]*> ts/', $source, $relative . '：写入器必须有时间戳守卫');
        }
    }

    public function testGtmLoaderIsConsentGatedInBothCopies(): void
    {
        foreach ([
            'app/code/Weline/Visitor/view/statics/js/pixel.js',
            'app/code/Weline/Visitor/view/taglib/js/pixel.phtml',
        ] as $relative) {
            $source = (string)\file_get_contents(BP . $relative);
            self::assertStringContainsString('consentAllowed: __visitorMarketingConsentAllowsStorage()', $source, $relative);
            self::assertMatchesRegularExpression(
                '/!runtime\\.enabled \\|\\| !runtime\\.containerId \\|\\| runtime\\.consentAllowed !== true/',
                $source,
                $relative . '：GTM 加载器必须在未同意时提前返回（双副本同步防漂移）',
            );
        }
    }

    public function testConsentBannerWritesBackServerState(): void
    {
        $source = (string)\file_get_contents(BP . 'app/code/Weline/Consent/view/statics/js/consent-banner.js');
        // 横幅是同意状态的第一触发点：accept 后必须回写 window 状态并 ping 跨标签页。
        self::assertStringContainsString('window.__welineWriteConsentState(', $source);
        self::assertStringContainsString('weline:consent-changed:ping', $source);
        self::assertMatchesRegularExpression(
            '/result\\.success === true\\)[\\s\\S]{0,120}writeback\\(result\\)/',
            $source,
            'accept 成功分支必须先回写再隐藏横幅',
        );
    }
}
