<?php

declare(strict_types=1);

namespace Weline\StoreMusic\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\StoreMusic\Service\StoreMusicSettings;

/**
 * Aggregated contract suite (merged from 2 *ContractTest files).
 * Observe one overall pass/fail via testAllStoreMusicServiceContractsPass().
 */
final class StoreMusicServiceContractsTest extends TestCase
{
    public function testAllStoreMusicServiceContractsPass(): void
    {
        $failures = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $failures[] = $name . ": " . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'StoreMusicPayloadOnce::testWidgetUsesSingleFrontendPayloadViaIsPayloadActive' => function () {
            $this->assert_StoreMusicPayloadOnce_testWidgetUsesSingleFrontendPayloadViaIsPayloadActive();
        },
            'StoreMusicSettings::testModuleUsesSystemConfigHookAndDecoupledMediaPicker' => function () {
            $this->assert_StoreMusicSettings_testModuleUsesSystemConfigHookAndDecoupledMediaPicker();
        },
            'StoreMusicSettings::testIntroLocaleMapNormalizeAndResolve' => function () {
            $this->assert_StoreMusicSettings_testIntroLocaleMapNormalizeAndResolve();
        },
            'StoreMusicSettings::testTracksFromWidgetConfigNormalizesUrlsAndIntros' => function () {
            $this->assert_StoreMusicSettings_testTracksFromWidgetConfigNormalizesUrlsAndIntros();
        },
            'StoreMusicSettings::testCatalogFallbackIsGatedToDefaultWebsite' => function () {
            $this->assert_StoreMusicSettings_testCatalogFallbackIsGatedToDefaultWebsite();
        },
            'StoreMusicSettings::testHookOwnedWidgetConfigStripsAnnotationDefaultPollution' => function () {
            $this->assert_StoreMusicSettings_testHookOwnedWidgetConfigStripsAnnotationDefaultPollution();
        },
            'StoreMusicSettings::testDoesNotPatchSystemConfigCoreTemplate' => function () {
            $this->assert_StoreMusicSettings_testDoesNotPatchSystemConfigCoreTemplate();
        },
        ];
    }

private function assert_StoreMusicPayloadOnce_testWidgetUsesSingleFrontendPayloadViaIsPayloadActive(): void
{
    $root = '/Users/weline/Project/Official/框架/app/code/Weline/StoreMusic';
    $settings = (string) file_get_contents($root . '/Service/StoreMusicSettings.php');
    self::assertStringContainsString('function isPayloadActive', $settings);
    $widget = (string) file_get_contents($root . '/view/templates/frontend/widgets/store-music.phtml');
    self::assertStringContainsString('isPayloadActive($payload)', $widget);
    self::assertStringContainsString('Single frontendPayload call', $widget);
    // Must not call isWidgetActive (which would re-run frontendPayload).
    self::assertStringNotContainsString('isWidgetActive($widgetConfig)', $widget);
}

private function assert_StoreMusicSettings_testModuleUsesSystemConfigHookAndDecoupledMediaPicker(): void
{
    $moduleRoot = '/Users/weline/Project/Official/框架/app/code/Weline/StoreMusic';
    $settings = (string) file_get_contents($moduleRoot . '/Service/StoreMusicSettings.php');
    $template = (string) file_get_contents($moduleRoot . '/extends/module/Weline_SystemConfig/Config/frontend/store-music.phtml');
    $configController = (string) file_get_contents($moduleRoot . '/Controller/Backend/Config.php');
    $configTemplate = (string) file_get_contents($moduleRoot . '/view/templates/backend/Config/index.phtml');
    $menuXml = (string) file_get_contents($moduleRoot . '/etc/backend/menu.xml');
    $widget = (string) file_get_contents($moduleRoot . '/view/templates/frontend/widgets/store-music.phtml');
    $widgetRegistry = (string) file_get_contents($moduleRoot . '/extends/module/Weline_Widget/Weline_StoreMusic/widget.php');
    $js = (string) file_get_contents($moduleRoot . '/view/statics/js/store-music.js');
    $modulesJs = (string) file_get_contents($moduleRoot . '/view/statics/frontend/weline.modules.js');
    self::assertStringContainsString('store_music/general/enabled', $template);
    self::assertMatchesRegularExpression('/key="store_music\/general\/enabled"[\s\S]*?default="1"/', $template);
    self::assertStringContainsString('store_music/music/playlist', $template);
    self::assertStringContainsString('store_music/music/track', $template);
    self::assertStringContainsString('store_music/music/delay_seconds', $template);
    self::assertStringContainsString('store_music/music/try_autoplay', $template);
    self::assertMatchesRegularExpression('/key="store_music\/music\/try_autoplay"[\s\S]*?default="0"/', $template);
    self::assertStringContainsString('store_music/music/loop', $template);
    self::assertStringContainsString('store_music/music/default_volume', $template);
    self::assertStringContainsString('store_music/visual/waveform_default', $template);
    self::assertStringContainsString('store_music/visual/avatar_spin', $template);
    self::assertStringContainsString('scope="global,website,store"', $template);
    self::assertStringContainsString('ext="mp3,wav,ogg,oga,m4a,aac,flac,opus,wma,weba"', $template);
    self::assertStringContainsString('ConfigReader', $settings);
    self::assertStringContainsString('resolveTypedConfig', $settings);
    self::assertStringContainsString('ScopeIdentity', $settings);
    self::assertStringContainsString('RequestContext::scopeIdentity', $settings);
    self::assertStringContainsString('isWidgetActive', $settings);
    self::assertStringContainsString('frontendPayload', $settings);
    self::assertStringContainsString('widgetConfigFromTemplate', $settings);
    self::assertStringContainsString('hookOwnedWidgetConfig', $settings);
    self::assertStringContainsString('tracksFromWidgetConfig', $settings);
    self::assertStringContainsString('KEY_PLAYLIST', $settings);
    self::assertStringContainsString('KEY_AVATAR_SPIN', $settings);
    self::assertStringContainsString('boolean(self::KEY_ENABLED, true)', $settings);
    self::assertStringContainsString('boolean(self::KEY_TRY_AUTOPLAY, false)', $settings);
    self::assertStringContainsString('"enabled":true', $widget);
    self::assertStringContainsString('@param enabled {default=true', $widget);
    self::assertStringContainsString('tracksMatchDefaultCatalog', $settings);
    self::assertStringContainsString('avatarSpin', $settings);
    self::assertStringContainsString("'avatar_spin'", $settings);
    self::assertStringContainsString('parsePlaylistJson', $settings);
    self::assertStringContainsString('normalizeIntroMap', $settings);
    self::assertStringContainsString('resolveIntroForLocale', $settings);
    self::assertStringContainsString('tracksForFrontend', $settings);
    self::assertStringContainsString('SystemConfigTargetScopeService', $configController);
    self::assertStringContainsString('intro_edit_locale', $configController);
    self::assertStringContainsString('<w:config:embed', $configTemplate);
    self::assertStringContainsString('module="Weline_StoreMusic"', $configTemplate);
    self::assertStringContainsString('WelineMedia', $configTemplate);
    self::assertStringContainsString('Weline_FileManager::js/w-scope.js', $configTemplate);
    self::assertStringContainsString('ConfigMediaReferenceTemplates::config', $configTemplate);
    self::assertStringContainsString("'identity' => \$storeMusicIdentityPath", $configTemplate);
    self::assertStringContainsString("'picker_title'", $configTemplate);
    self::assertStringContainsString("'identity_root' => 'config'", $configTemplate);
    self::assertStringContainsString("'identity_scope' => \$storeMusicIdentityScope", $configTemplate);
    self::assertStringContainsString("'strong_ref' => '1'", $configTemplate);
    self::assertStringContainsString('ext\' => \'mp3,wav,ogg,oga,m4a,aac,flac,opus,wma,weba\'', $configTemplate);
    self::assertStringContainsString("'multi' => '1'", $configTemplate);
    self::assertStringContainsString('20971520', $configTemplate);
    self::assertStringContainsString('system_config', $configTemplate);
    self::assertStringContainsString('setScopedConfig', $configTemplate);
    self::assertStringContainsString('expected_grant_version', $configTemplate);
    self::assertStringContainsString('<w:scope', $configTemplate);
    self::assertStringContainsString('data-store-music-playlist-editor', $configTemplate);
    self::assertStringContainsString('data-w-component="reorder-list"', $configTemplate);
    self::assertStringContainsString('data-w-reorder-handle', $configTemplate);
    self::assertStringContainsString('w:i18n:language:select', $configTemplate);
    self::assertStringContainsString('data-intro-i18n', $configTemplate);
    self::assertStringContainsString('action="*/backend/config"', $menuXml);
    self::assertStringContainsString('isWidgetActive', $widget);
    self::assertStringContainsString('widgetConfigFromTemplate', $widget);
    self::assertStringContainsString('hookOwnedWidgetConfig', $widget);
    self::assertStringContainsString('frontendPayload($widgetConfig)', $widget);
    self::assertStringContainsString('data-weline-load="storeMusic"', $widget);
    self::assertStringContainsString('data-testid="store-music-widget"', $widget);
    // 引子化：intro 面板标记事实源在 store-music.js；config 经 data-store-music-config 下发。
    self::assertStringContainsString('data-store-music-config', $widget);
    self::assertStringContainsString('_i18n', $widget);
    self::assertStringContainsString('data-store-music-intro', $js);
    // 引子化：close 控制标记事实源在 store-music.js 面板 DOM。
    self::assertStringContainsString('data-store-music-close', $js);
    self::assertStringContainsString('use Weline\Theme\Helper\WidgetI18n;', $widget);
    self::assertStringContainsString("\$t = static fn (string \$word): string => \$esc(WidgetI18n::label(\$word))", $widget);
    self::assertStringNotContainsString("\$esc((string)__(\$word))", $widget);
    self::assertStringNotContainsString('CustomerService', $widget);
    self::assertStringContainsString('storefront-float-start', $widget);
    self::assertStringContainsString('"slot":"storefront-float-start"', $widget);
    self::assertStringContainsString('Weline_StoreMusic::templates/frontend/widgets/store-music.phtml', $widgetRegistry);
    self::assertFileDoesNotExist($moduleRoot . '/view/hooks/Weline_Theme/frontend/layouts/base/float-slot-start.phtml');
    self::assertStringContainsString('storeMusic', $modulesJs);
    self::assertStringContainsString('20261014-pause-closes-autoplay', $modulesJs);
    self::assertStringNotContainsString('20261008-72waterdense', $modulesJs);
    self::assertStringNotContainsString('20260924-no-unload1', $modulesJs);
    self::assertStringNotContainsString('20260917-storemusic-speccenter2', $modulesJs);
    self::assertStringContainsString('load: "defer"', $modulesJs);
    self::assertStringContainsString('marketingAllowed', $js);
    self::assertStringContainsString('resource(\'consent\')', $js);
    self::assertStringContainsString('delay_seconds', $js);
    self::assertStringContainsString('createMediaElementSource', $js);
    self::assertStringContainsString('prefers-reduced-motion', $js);
    self::assertStringContainsString('visibilitychange', $js);
    self::assertStringContainsString('normalizeTracks', $js);
    self::assertStringContainsString('skipTrack', $js);
    self::assertStringContainsString('normalizeTrackUrl', $js);
    self::assertStringContainsString('hasResumeSnap', $js);
    self::assertStringContainsString('persistSelection', $js);
    self::assertStringContainsString('want_play', $js);
    self::assertStringContainsString('indexedDB', $js);
    self::assertStringContainsString('resolveMediaSrc', $js);
    self::assertStringContainsString('stopPlayback', $js);
    // 引子化：close 标记事实源在 store-music.js 面板 DOM；widget 不再输出 dismiss。
    self::assertStringContainsString('data-store-music-close', $js);
    self::assertStringNotContainsString('data-store-music-dismiss', $widget);
    // Streaming playback intentionally uses preload=auto (HTTP Range progressive).
    self::assertStringContainsString("audio.preload = 'auto'", $js);
    $parsed = StoreMusicSettings::parsePlaylistJson('[{"url":"/media/a.m4a","title":"甲","intro":"简介甲"},{"url":"store-music/b.mp3","title":"","intro":""}]');
    self::assertCount(2, $parsed);
    self::assertSame('/media/a.m4a', $parsed[0]['url']);
    self::assertSame('甲', $parsed[0]['title']);
    self::assertSame(['default' => '简介甲'], $parsed[0]['intro']);
    self::assertSame('/media/store-music/b.mp3', $parsed[1]['url']);
    self::assertSame('b', $parsed[1]['title']);
    self::assertSame([], $parsed[1]['intro']);
    self::assertSame('/media/missing.m4a', StoreMusicSettings::preferExistingMediaUrl('/media/missing.m4a'));
    self::assertStringContainsString('preferExistingMediaUrl', (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/StoreMusic' . '/Service/StoreMusicSettings.php'));
}

private function assert_StoreMusicSettings_testIntroLocaleMapNormalizeAndResolve(): void
{
    $fromString = StoreMusicSettings::normalizeIntroMap('进店氛围');
    self::assertSame(['default' => '进店氛围'], $fromString);
    $map = StoreMusicSettings::normalizeIntroMap(['zh_Hans_CN' => '中文简介', 'en_US' => 'English intro', '' => 'skip', 'fr_FR' => '  ']);
    self::assertSame(['zh_Hans_CN' => '中文简介', 'en_US' => 'English intro'], $map);
    self::assertSame('English intro', StoreMusicSettings::resolveIntroForLocale($map, 'en_US'));
    self::assertSame('English intro', StoreMusicSettings::resolveIntroForLocale($map, 'en_GB'));
    self::assertSame('中文简介', StoreMusicSettings::resolveIntroForLocale($map, 'zh_Hans_CN'));
    self::assertSame('中文简介', StoreMusicSettings::resolveIntroForLocale($map, 'missing'));
    $encoded = StoreMusicSettings::encodePlaylist([['url' => '/media/a.m4a', 'title' => '甲', 'intro' => $map]]);
    $again = StoreMusicSettings::parsePlaylistJson($encoded);
    self::assertSame($map, $again[0]['intro']);
}

private function assert_StoreMusicSettings_testTracksFromWidgetConfigNormalizesUrlsAndIntros(): void
{
    $tracks = StoreMusicSettings::tracksFromWidgetConfig([['url' => 'store-music/a.mp3', 'title' => '甲', 'intro' => '简介甲'], ['url' => ['type' => 'file-image', 'path' => '/media/store-music/b.mp3'], 'title' => '', 'intro' => ''], ['url' => '', 'title' => 'skip']]);
    self::assertCount(2, $tracks);
    self::assertSame('/media/store-music/a.mp3', $tracks[0]['url']);
    self::assertSame('甲', $tracks[0]['title']);
    self::assertSame('简介甲', $tracks[0]['intro']);
    self::assertSame('/media/store-music/b.mp3', $tracks[1]['url']);
    self::assertSame('b', $tracks[1]['title']);
}

private function assert_StoreMusicSettings_testHookOwnedWidgetConfigStripsAnnotationDefaultPollution(): void
{
    self::assertNull(StoreMusicSettings::hookOwnedWidgetConfig(null));
    self::assertNull(StoreMusicSettings::hookOwnedWidgetConfig(['enabled' => false, 'tracks' => []]));
    self::assertSame(['delay_seconds' => 5], StoreMusicSettings::hookOwnedWidgetConfig(['enabled' => false, 'tracks' => [], 'delay_seconds' => 5]));
    $customOff = ['enabled' => false, 'tracks' => [['url' => '/media/a.mp3', 'title' => '甲']]];
    self::assertSame($customOff, StoreMusicSettings::hookOwnedWidgetConfig($customOff));
    $enabledOn = ['enabled' => true, 'tracks' => []];
    self::assertSame($enabledOn, StoreMusicSettings::hookOwnedWidgetConfig($enabledOn));
    $catalog = require '/Users/weline/Project/Official/框架/app/code/Weline/StoreMusic' . '/etc/default-tracks.php';
    self::assertIsArray($catalog);
    self::assertNotEmpty($catalog);
    $polluted = ['enabled' => false, 'tracks' => $catalog, 'delay_seconds' => 3];
    $stripped = StoreMusicSettings::hookOwnedWidgetConfig($polluted);
    self::assertIsArray($stripped);
    self::assertArrayNotHasKey('enabled', $stripped);
    self::assertArrayNotHasKey('tracks', $stripped);
    self::assertSame(3, $stripped['delay_seconds'] ?? null);
    self::assertTrue(StoreMusicSettings::tracksMatchDefaultCatalog(StoreMusicSettings::tracksFromWidgetConfig($catalog)));
    $catalogRows = StoreMusicSettings::defaultCatalogTracks();
    self::assertNotEmpty($catalogRows);
    self::assertSame(StoreMusicSettings::normalizeMediaUrl((string) ($catalog[0]['url'] ?? '')), (string) ($catalogRows[0]['url'] ?? ''));
}

/**
 * 跨站曲库泄漏防线：etc/default-tracks.php 属系统默认站（文件头自述 Not Global），
 * 只有默认站（website_id=0/code=default）或身份未建立的请求才允许目录回退；
 * 已解析的非默认站无配置时必须静默。2026-12-14 motor 站实测全页嵌入长安汉服曲单的根因。
 */
private function assert_StoreMusicSettings_testCatalogFallbackIsGatedToDefaultWebsite(): void
{
    // 源码级契约：以反射定位本仓实际加载的类文件，不硬编码任何外部路径。
    $reflection = new \ReflectionClass(StoreMusicSettings::class);
    $source = (string) file_get_contents((string) $reflection->getFileName());
    self::assertStringContainsString('function isDefaultWebsiteRequest', $source);
    self::assertStringContainsString('isDefaultWebsiteRequest()', $source);
    self::assertStringContainsString('Not Global', $source);
    self::assertStringContainsString('websiteId === 0', $source);
    self::assertStringContainsString("websiteCode === 'default'", $source);
    self::assertStringContainsString('KIND_GLOBAL', $source);

    // 行为级：借 Context 直写（绕过 installScopeIdentity 的请求内冻结）逐分支压测，
    // 收尾恢复原身份，避免污染同进程其它用例。
    $constant = new \ReflectionClassConstant(\Weline\Framework\Runtime\RequestContext::class, 'SCOPE_IDENTITY_PATH');
    $path = (string) $constant->getValue();
    $context = \Weline\Framework\Context::current();
    $original = $context->get($path);
    try {
        // 身份未建立 → 按默认站处理（CLI/早期引导/单站安装不退化）。
        $context->remove($path);
        self::assertNull(RequestContext::scopeIdentity());
        self::assertTrue(StoreMusicSettings::isDefaultWebsiteRequest());

        // Global 身份 → 默认站语义。
        $context->set($path, ScopeIdentity::global());
        self::assertTrue(StoreMusicSettings::isDefaultWebsiteRequest());

        // 系统默认站（id=0/code=default）→ 允许目录回退。
        $context->set($path, ScopeIdentity::website(0, 'default'));
        self::assertTrue(StoreMusicSettings::isDefaultWebsiteRequest());

        // 已解析的非默认站 → 拦截：曲库不得泄漏。
        $context->set($path, ScopeIdentity::website(1, 'www_example_com'));
        self::assertFalse(StoreMusicSettings::isDefaultWebsiteRequest());
        // tracksForFrontend 端到端：非默认站且无本站配置时不得回退到默认站曲库。
        $settings = new StoreMusicSettings(new \Weline\SystemConfig\Api\ConfigReader());
        self::assertSame([], $settings->tracksForFrontend());
    } finally {
        $context->remove($path);
        if ($original !== null) {
            $context->set($path, $original);
        }
    }
}

private function assert_StoreMusicSettings_testDoesNotPatchSystemConfigCoreTemplate(): void
{
    $moduleRoot = '/Users/weline/Project/Official/框架/app/code/Weline/StoreMusic';
    // StoreMusic → Weline → code → app → repo
    $repoRoot = dirname($moduleRoot, 4);
    $indexPath = $repoRoot . '/app/code/Weline/SystemConfig/view/templates/backend/config/index.phtml';
    self::assertFileExists($indexPath);
    $index = (string) file_get_contents($indexPath);
    // StoreMusic must not require core picker size hardcode changes; assert StoreMusic owns picker.
    $storeMusicAdmin = (string) file_get_contents($moduleRoot . '/view/templates/backend/Config/index.phtml');
    self::assertStringContainsString('WelineMedia', $storeMusicAdmin);
    self::assertStringContainsString("'size' => 2097152", $index);
}
}
