<?php

declare(strict_types=1);

namespace Weline\Maintenance\Test\Unit\View;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;
use Weline\Maintenance\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider\MaintenanceAdvancedTabProvider;
use Weline\Maintenance\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider\MaintenancePreviewTabProvider;
use Weline\Maintenance\Extends\Module\Weline_Framework\Query\MaintenancePanelQueryProvider;
use Weline\Maintenance\Service\MaintenanceDevPreview;
use Weline\Theme\Helper\SiteBrand;

/**
 * Aggregated contract suite (merged from 3 *ContractTest files).
 * Observe one overall pass/fail via testAllMaintenanceViewContractsPass().
 */
final class MaintenanceViewContractsTest extends TestCase
{
    public function testAllMaintenanceViewContractsPass(): void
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
            'MaintenancePanelTabProvider::testManifestsDeclareParentAndSubTabContracts' => function () {
            $this->assert_MaintenancePanelTabProvider_testManifestsDeclareParentAndSubTabContracts();
        },
            'MaintenancePanelTabProvider::testBundleAndQueryProviderContractsAndLegacyHooksRemoved' => function () {
            $this->assert_MaintenancePanelTabProvider_testBundleAndQueryProviderContractsAndLegacyHooksRemoved();
        },
            'MaintenanceFavicon::testStandaloneTemplateDeclaresFaviconLinks' => function () {
            $this->assert_MaintenanceFavicon_testStandaloneTemplateDeclaresFaviconLinks();
        },
            'MaintenanceFavicon::testGeneratorResolvesSiteIconBeforeDefault' => function () {
            $this->assert_MaintenanceFavicon_testGeneratorResolvesSiteIconBeforeDefault();
        },
            'MaintenanceFavicon::testStandaloneTemplateStylesLanguageFlagImages' => function () {
            $this->assert_MaintenanceFavicon_testStandaloneTemplateStylesLanguageFlagImages();
        },
            'MaintenanceFavicon::testStandaloneTemplateUsesResolvedLogoUrl' => function () {
            $this->assert_MaintenanceFavicon_testStandaloneTemplateUsesResolvedLogoUrl();
        },
            'MaintenanceFavicon::testThemeDefaultIconPublicPathsAreStable' => function () {
            $this->assert_MaintenanceFavicon_testThemeDefaultIconPublicPathsAreStable();
        },
            'MaintenanceRecoveryAutoRefresh::testStandaloneTemplateRecoveryScriptReloadsOnNon503AndHardRefresh' => function () {
            $this->assert_MaintenanceRecoveryAutoRefresh_testStandaloneTemplateRecoveryScriptReloadsOnNon503AndHardRefresh();
        },
            'MaintenanceRecoveryAutoRefresh::testCanonicalMaintenanceJsMatchesRecoveryContract' => function () {
            $this->assert_MaintenanceRecoveryAutoRefresh_testCanonicalMaintenanceJsMatchesRecoveryContract();
        },
            'MaintenanceRecoveryAutoRefresh::testThemeUiMirrorMatchesCanonicalRecoveryHelpers' => function () {
            $this->assert_MaintenanceRecoveryAutoRefresh_testThemeUiMirrorMatchesCanonicalRecoveryHelpers();
        },
        ];
    }

private function assert_MaintenancePanelTabProvider_testManifestsDeclareParentAndSubTabContracts(): void
{
    $moduleRoot = \dirname(__DIR__, 3);
    $parent = new MaintenanceAdvancedTabProvider();
    $preview = new MaintenancePreviewTabProvider();
    self::assertInstanceOf(PanelTabProviderInterface::class, $parent);
    self::assertInstanceOf(PanelTabProviderInterface::class, $preview);

    $context = ['area' => 'frontend', 'locale' => 'zh_CN', 'is_backend' => false];
    self::assertSame(MaintenanceDevPreview::isAvailable(), $parent->isAvailable($context));
    self::assertSame(MaintenanceDevPreview::isAvailable(), $preview->isAvailable($context));

    $parentManifest = $parent->getManifest();
    self::assertSame('maintenance-advanced', $parentManifest['id']);
    self::assertNull($parentManifest['parent']);
    self::assertSame(9990, $parentManifest['order']);
    self::assertSame('maintenance_panel', $parentManifest['query_provider']);
    self::assertSame([], $parentManifest['allowed_operations']);

    $previewManifest = $preview->getManifest();
    self::assertSame('maintenance-preview', $previewManifest['id']);
    self::assertSame('maintenance-advanced', $previewManifest['parent']);
    self::assertSame(10, $previewManifest['order']);
    self::assertSame('maintenance_panel', $previewManifest['query_provider']);
    self::assertSame(['previewInfo'], $previewManifest['allowed_operations']);

    foreach ([$parentManifest, $previewManifest] as $manifest) {
        self::assertStringContainsString('panel-tabs/maintenance-advanced.js', $manifest['entry']['js']);
        self::assertStringContainsString('panel-tabs/maintenance.css', $manifest['entry']['css']);
    }
    self::assertFileExists($moduleRoot . '/view/statics/panel-tabs/maintenance-advanced.js');
    self::assertFileExists($moduleRoot . '/view/statics/panel-tabs/maintenance.css');
}

private function assert_MaintenancePanelTabProvider_testBundleAndQueryProviderContractsAndLegacyHooksRemoved(): void
{
    $moduleRoot = \dirname(__DIR__, 3);
    $provider = new MaintenancePanelQueryProvider();
    self::assertInstanceOf(AbstractPanelQueryProvider::class, $provider);
    self::assertSame('maintenance_panel', $provider->getProviderName());

    $descriptor = $provider->getDescriptor();
    self::assertSame('Weline_Maintenance', $descriptor['module']);
    $operations = array_column($descriptor['operations'], null, 'name');
    self::assertArrayHasKey('previewInfo', $operations);
    self::assertSame('read', $operations['previewInfo']['mode']);
    self::assertTrue($operations['previewInfo']['frontend']);
    self::assertFalse($operations['previewInfo']['external']);
    self::assertContains('w_fpc_pierce', array_column($operations['previewInfo']['params'], 'name'));

    $info = $provider->execute('previewInfo', []);
    self::assertIsArray($info);
    if (MaintenanceDevPreview::isAvailable()) {
        self::assertTrue($info['success']);
        self::assertSame(MaintenanceDevPreview::URI_MARKER, $info['preview_url']);
        self::assertSame(MaintenanceDevPreview::apiUrl(), $info['preview_api_url']);
    } else {
        self::assertFalse($info['success']);
    }

    $js = (string)\file_get_contents($moduleRoot . '/view/statics/panel-tabs/maintenance-advanced.js');
    self::assertStringContainsString("WelinePanelRegistry.define(PARENT_TAB_ID", $js);
    self::assertStringContainsString("WelinePanelRegistry.define(PREVIEW_TAB_ID", $js);
    self::assertStringContainsString("'maintenance-advanced'", $js);
    self::assertStringContainsString("'maintenance-preview'", $js);
    self::assertStringContainsString("ctx.query('previewInfo'", $js);
    self::assertStringContainsString('maintenance-advanced-links__btn', $js);
    self::assertStringContainsString('noopener noreferrer', $js);
    self::assertStringNotContainsString('WelinePanel.registerTab', $js);
    self::assertStringNotContainsString('WelineAdvancedMaintenance', $js);
    self::assertStringNotContainsString('registerChild', $js);
    self::assertStringNotContainsString('__WELINE_ADVANCED_MAINTENANCE_CHILDREN__', $js);
    self::assertStringNotContainsString('dev-tool-content', $js);
    self::assertStringNotContainsString('fetch(', $js);
    self::assertStringNotContainsString('<iframe', $js);

    $css = (string)\file_get_contents($moduleRoot . '/view/statics/panel-tabs/maintenance.css');
    self::assertStringContainsString('#dev-tool-panel', $css);

    $hookDir = $moduleRoot . '/view/hooks/Weline_DeveloperWorkspace/backend/partials/dev-tool-panel';
    self::assertFileDoesNotExist($hookDir . '/tabs-after.phtml');
    self::assertFileDoesNotExist($hookDir . '/search-areas-after.phtml');
}

private function assert_MaintenanceFavicon_testStandaloneTemplateDeclaresFaviconLinks(): void
{
    $template = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Maintenance' . '/view/templates/maintenance.phtml');
    self::assertStringContainsString('maintenance_favicon_url', $template);
    self::assertStringContainsString('rel="icon"', $template);
    self::assertStringContainsString('rel="shortcut icon"', $template);
    self::assertStringContainsString('rel="apple-touch-icon"', $template);
    self::assertStringContainsString('SiteBrand::DEFAULT_ICON_PUBLIC_PATH', $template);
}

private function assert_MaintenanceFavicon_testGeneratorResolvesSiteIconBeforeDefault(): void
{
    $source = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Maintenance' . '/Service/MaintenanceStaticGenerator.php');
    self::assertStringContainsString('resolveMaintenanceBrandUrls', $source);
    self::assertStringContainsString('ThemeBrandResolver', $source);
    self::assertStringContainsString("'site_icon'", $source);
    self::assertStringContainsString('DEFAULT_ICON_PUBLIC_PATH', $source);
    self::assertStringContainsString('DEFAULT_APPLE_TOUCH_ICON_PUBLIC_PATH', $source);
    self::assertStringContainsString('toPublicMediaOrStaticUrl', $source);
    self::assertStringContainsString('resolveFrontendLogoUrl', $source);
    self::assertStringContainsString('/Weline/Theme/view/theme/frontend/assets/images/theme/logo.png', $source);
    self::assertStringContainsString('resolveWebsiteScopedPublishedBrand', $source);
    self::assertStringContainsString('materializeMaintenanceFlagMarkup', $source);
    self::assertStringContainsString('CountryFlagMarkup', $source);
    self::assertStringContainsString('/pub/errors/maintenance/flags/', $source);
}

private function assert_MaintenanceFavicon_testStandaloneTemplateStylesLanguageFlagImages(): void
{
    $template = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Maintenance' . '/view/templates/maintenance.phtml');
    self::assertStringContainsString('.language-flag-img', $template);
    self::assertStringContainsString('language-flag', $template);
}

private function assert_MaintenanceFavicon_testStandaloneTemplateUsesResolvedLogoUrl(): void
{
    $template = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Maintenance' . '/view/templates/maintenance.phtml');
    self::assertStringContainsString('maintenance_logo_url', $template);
    self::assertStringContainsString('maintenance-brand__logo-bar', $template);
    self::assertStringContainsString('class="maintenance-logo"', $template);
}

private function assert_MaintenanceFavicon_testThemeDefaultIconPublicPathsAreStable(): void
{
    self::assertSame('/Weline/Theme/view/theme/frontend/assets/images/theme/icon.png', SiteBrand::DEFAULT_ICON_PUBLIC_PATH);
    self::assertSame('/Weline/Theme/view/theme/frontend/assets/images/theme/apple-touch-icon.png', SiteBrand::DEFAULT_APPLE_TOUCH_ICON_PUBLIC_PATH);
    $iconFs = '/Users/weline/Project/Official/框架/app/code/Weline' . '/Theme/view/theme/frontend/assets/images/theme/icon.png';
    $appleFs = '/Users/weline/Project/Official/框架/app/code/Weline' . '/Theme/view/theme/frontend/assets/images/theme/apple-touch-icon.png';
    self::assertFileExists($iconFs);
    self::assertFileExists($appleFs);
}

private function assert_MaintenanceRecoveryAutoRefresh_testStandaloneTemplateRecoveryScriptReloadsOnNon503AndHardRefresh(): void
{
    $template = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Maintenance' . '/view/templates/maintenance.phtml');
    self::assertStringContainsString('function isRecovered(response)', $template);
    self::assertStringContainsString("redirect: 'manual'", $template);
    self::assertStringContainsString('scheduleHardReload()', $template);
    self::assertStringContainsString('hardReloadDelay = 30000', $template);
    self::assertStringContainsString('/maintenance/frontend/recovery-check', $template);
    self::assertStringContainsString('_maintenance_recovery_probe', $template);
    self::assertStringContainsString('X-Maintenance-Recovery-Check', $template);
    self::assertStringNotContainsString('response.status === 200', $template);
    self::assertStringNotContainsString("redirect: 'follow'", $template);
}

private function assert_MaintenanceRecoveryAutoRefresh_testCanonicalMaintenanceJsMatchesRecoveryContract(): void
{
    $js = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Maintenance' . '/view/statics/js/maintenance.js');
    self::assertStringContainsString('function isRecovered(response)', $js);
    self::assertStringContainsString("redirect: 'manual'", $js);
    self::assertStringContainsString('scheduleHardReload()', $js);
    self::assertStringContainsString('RECOVERY_CHECK_PATH', $js);
    self::assertStringContainsString('/maintenance/frontend/recovery-check', $js);
    self::assertStringContainsString('_maintenance_recovery_probe', $js);
    self::assertStringContainsString('X-Maintenance-Recovery-Check', $js);
    self::assertStringNotContainsString('response.status === 200', $js);
}

private function assert_MaintenanceRecoveryAutoRefresh_testThemeUiMirrorMatchesCanonicalRecoveryHelpers(): void
{
    $canonical = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Maintenance' . '/view/statics/js/maintenance.js');
    $themeMirror = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline' . '/Theme/view/statics/ui/pages/weline-maintenance.js');
    $normalize = static function (string $source): string {
        $source = \preg_replace('/^(?:\/\*[\s\S]*?\*\/\s*)+/', '', $source) ?? $source;
        return \preg_replace('/\s+/', ' ', \trim($source)) ?? $source;
    };
    self::assertSame($normalize($canonical), $normalize($themeMirror));
}
}
