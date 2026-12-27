<?php

declare(strict_types=1);

namespace Weline\Visitor\Test\Unit\Panel;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\Service\Query\Provider\QueryProviderInterface;
use Weline\Visitor\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider\VisitorTabProvider;
use Weline\Visitor\Extends\Module\Weline_Framework\Query\VisitorPanelQueryProvider;
use Weline\Visitor\Service\VisitorPanelBootstrapHtmlService;

final class VisitorPanelMigrationContractTest extends TestCase
{
    private const ROOT = '/Users/weline/Project/Official/框架/app/code/Weline/Visitor';

    private const EXPECTED_OPERATIONS = [
        'analyticsReport',
        'analyticsDashboard',
        'analyticsBusinessValue',
        'analyticsChangePercentage',
        'analyticsDailyComparison',
        'analyticsAbTest',
        'analyticsAbTestList',
        'analyticsExport',
        'pixelBufferStats',
        'pixelBufferFlush',
        'auditPixelMarkers',
        'getPixelAuditReport',
        'getPixelChannelStatus',
        'getEventDictionary',
        'analyticsAbTestCreate',
    ];

    public function testPanelTabProviderManifestContract(): void
    {
        $provider = new VisitorTabProvider();
        self::assertInstanceOf(PanelTabProviderInterface::class, $provider);
        self::assertTrue($provider->isAvailable(['area' => 'frontend', 'locale' => 'zh_Hans_CN', 'is_backend' => false]));
        self::assertTrue($provider->isAvailable(['area' => 'backend', 'locale' => 'zh_Hans_CN', 'is_backend' => true]));

        $manifest = $provider->getManifest();
        self::assertSame('visitor', $manifest['id']);
        self::assertNull($manifest['parent']);
        self::assertSame('Weline_Visitor', $manifest['module']);
        self::assertSame('访问事件', $manifest['title']);
        self::assertSame(190, $manifest['order']);
        self::assertSame(['frontend', 'backend'], $manifest['areas']);
        self::assertSame('visitor_panel', $manifest['query_provider']);
        self::assertSame('weline-panel-visitor/v1', $manifest['contract_version']);
        self::assertSame('weline-panel:visitor', $manifest['command']);
        self::assertSame(self::EXPECTED_OPERATIONS, $manifest['allowed_operations']);
        self::assertCount(15, $manifest['allowed_operations']);
        self::assertStringContainsString('panel-tabs/visitor.js', $manifest['entry']['js']);
        self::assertStringContainsString('panel-tabs/visitor.css', $manifest['entry']['css']);
        self::assertStringContainsString('event-sandbox-monitor.js', (string)$manifest['labels']['sandbox_monitor_js']);

        // Manifest 必须可 JSON 序列化
        self::assertIsString(\json_encode($manifest, \JSON_UNESCAPED_UNICODE));
    }

    public function testQueryProviderDescriptorMatchesAllowedOperationsAndGatewayTypes(): void
    {
        $provider = new VisitorPanelQueryProvider();
        self::assertInstanceOf(QueryProviderInterface::class, $provider);
        self::assertSame('visitor_panel', $provider->getProviderName());

        $descriptor = $provider->getDescriptor();
        self::assertSame('visitor_panel', $descriptor['provider']);
        self::assertSame('Weline_Visitor', $descriptor['module']);

        $names = \array_column($descriptor['operations'], 'name');
        \sort($names);
        $expected = self::EXPECTED_OPERATIONS;
        \sort($expected);
        self::assertSame($expected, $names);

        $allowedTypes = ['string', 'int', 'bool', 'array'];
        foreach ($descriptor['operations'] as $operation) {
            self::assertTrue($operation['frontend']);
            self::assertFalse($operation['external']);
            self::assertSame('any', $operation['auth']);
            self::assertContains($operation['mode'], ['read', 'write']);

            $paramNames = \array_column($operation['params'], 'name');
            self::assertContains('w_fpc_pierce', $paramNames);
            self::assertCount(1, \array_keys($paramNames, 'w_fpc_pierce', true), '业务参数不得重复声明 w_fpc_pierce');

            foreach ($operation['params'] as $param) {
                self::assertArrayHasKey('name', $param);
                self::assertContains($param['type'], $allowedTypes, $operation['name'] . ':' . $param['name']);
                if ($param['name'] === 'w_fpc_pierce') {
                    self::assertFalse((bool)$param['required']);
                }
            }
        }

        $modes = [];
        foreach ($descriptor['operations'] as $operation) {
            $modes[$operation['name']] = $operation['mode'];
        }
        self::assertSame('write', $modes['pixelBufferFlush']);
        self::assertSame('write', $modes['auditPixelMarkers']);
        self::assertSame('write', $modes['analyticsAbTestCreate']);
        self::assertSame('read', $modes['analyticsReport']);
    }

    public function testStaticBundlesExistAndUseRegistryWithoutInlineBootstrap(): void
    {
        $jsPath = self::ROOT . '/view/statics/panel-tabs/visitor.js';
        $cssPath = self::ROOT . '/view/statics/panel-tabs/visitor.css';
        self::assertFileExists($jsPath);
        self::assertFileExists($cssPath);

        $js = (string)\file_get_contents($jsPath);
        self::assertStringContainsString("window.WelinePanelRegistry.define(TAB_ID, {", $js);
        self::assertStringContainsString("var TAB_ID = 'visitor';", $js);
        self::assertStringContainsString('ctx.query(operation', $js);
        self::assertStringContainsString('window.removeEventListener(\'site:ga4-trigger\'', $js);
        self::assertStringContainsString('window.removeEventListener(\'weline:visitor-runtime-event\'', $js);
        self::assertStringContainsString('weline-panel-visitor/v1', $js);
        self::assertStringContainsString('weline-panel:visitor', $js);

        foreach (['fetch(', 'XMLHttpRequest', 'alert(', 'confirm(', 'prompt(', 'registerTab', '__WELINE_PANEL_TAB_QUEUE__', 'dev-tool-content', 'getElementById(\'dev-tool-content\')'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $js, $forbidden);
        }

        $css = (string)\file_get_contents($cssPath);
        self::assertStringContainsString('#dev-tool-panel .weline-visitor-panel', $css);
        self::assertDoesNotMatchRegularExpression('/^[ \t]*\.wvp-/m', $css, 'All visitor.css rules must be scoped to #dev-tool-panel');

        // 旧 bundle 若尚未物理删除，也只能是无副作用占位文件
        $legacyJs = self::ROOT . '/view/statics/js/weline-panel-visitor.js';
        if (\is_file($legacyJs)) {
            $legacy = (string)\file_get_contents($legacyJs);
            self::assertStringNotContainsString('registerTab', $legacy);
            self::assertStringNotContainsString('fetch(', $legacy);
            self::assertStringNotContainsString('__WELINE_PANEL_TAB_QUEUE__', $legacy);
        }
    }

    public function testBootstrapServiceAndObserverNeverEmitPanelRegistration(): void
    {
        $service = new class extends VisitorPanelBootstrapHtmlService {
            public function shouldInject(): bool
            {
                return true;
            }
        };
        $html = $service->render();
        self::assertStringContainsString('data-wesm-bootstrap="1"', $html);
        self::assertStringNotContainsString('__WELINE_PANEL_TAB_QUEUE__', $html);
        self::assertStringNotContainsString('weline-panel-visitor', $html);

        $source = (string)\file_get_contents(self::ROOT . '/Service/VisitorPanelBootstrapHtmlService.php');
        self::assertStringContainsString('PublicThemeNamespace::resolve', $source);
    }
}
