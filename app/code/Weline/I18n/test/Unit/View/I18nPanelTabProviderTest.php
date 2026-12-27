<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\View;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\I18n\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider\I18nTabProvider;

final class I18nPanelTabProviderTest extends TestCase
{
    public function testManifestMatchesProviderContract(): void
    {
        $provider = new I18nTabProvider();
        self::assertInstanceOf(PanelTabProviderInterface::class, $provider);
        self::assertTrue($provider->isAvailable(['area' => 'frontend', 'locale' => 'zh_CN', 'is_backend' => false]));
        self::assertTrue($provider->isAvailable(['area' => 'backend', 'locale' => 'zh_CN', 'is_backend' => true]));

        $manifest = $provider->getManifest();
        self::assertSame('i18n', $manifest['id']);
        self::assertNull($manifest['parent']);
        self::assertSame('Weline_I18n', $manifest['module']);
        self::assertSame(50, $manifest['order']);
        self::assertSame('i18n_panel', $manifest['query_provider']);
        self::assertSame(['start', 'stop'], $manifest['allowed_operations']);
        self::assertIsArray($manifest['labels']);
        self::assertNotSame([], $manifest['labels']);

        $moduleRoot = \dirname(__DIR__, 3);
        self::assertFileExists($moduleRoot . '/view/statics/panel-tabs/i18n.js');
        self::assertFileExists($moduleRoot . '/view/statics/panel-tabs/i18n.css');
        self::assertStringContainsString('panel-tabs/i18n.js', $manifest['entry']['js']);
        self::assertStringContainsString('panel-tabs/i18n.css', $manifest['entry']['css']);
    }

    public function testBundleUsesRegistryAndLegacyHooksAreRemoved(): void
    {
        $moduleRoot = \dirname(__DIR__, 3);
        $js = (string)\file_get_contents($moduleRoot . '/view/statics/panel-tabs/i18n.js');
        self::assertStringContainsString('WelinePanelRegistry.define', $js);
        self::assertStringContainsString("ctx.query('start'", $js);
        self::assertStringContainsString("ctx.query('stop'", $js);
        self::assertStringNotContainsString('dev-tool-content', $js);
        self::assertStringNotContainsString('weline-panel-i18n-template', $js);
        self::assertStringNotContainsString('fetch(', $js);

        self::assertFileDoesNotExist($moduleRoot . '/view/statics/js/weline-panel-i18n.js');
        self::assertFileDoesNotExist($moduleRoot . '/view/hooks/Weline_DeveloperWorkspace/backend/partials/dev-tool-panel/tabs-after.phtml');
        self::assertFileDoesNotExist($moduleRoot . '/view/hooks/Weline_DeveloperWorkspace/backend/partials/dev-tool-panel/search-areas-after.phtml');
    }
}
