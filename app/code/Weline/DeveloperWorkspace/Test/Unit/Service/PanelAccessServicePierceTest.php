<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Service\PanelAccessService;
use Weline\Framework\Http\Fpc\FpcPierceStamp;

/**
 * 生产面板授权：有效穿章（安装级运维密钥）等价于一次授权，
 * token 仍作为后备；穿章无效/缺失时保持原 token 门禁。
 */
final class PanelAccessServicePierceTest extends TestCase
{
    public function testValidPierceMaterialAuthorizesPanel(): void
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            self::markTestSkipped('install pierce secret unavailable');
        }
        $service = new PanelAccessService();

        self::assertTrue($service->hasValidPierceMaterial('w_fpc_pierce=' . $secret, ''));
        self::assertTrue($service->hasValidPierceMaterial('a=1&w_fpc_pierce=' . $secret, 'foo=bar'));
        self::assertTrue($service->hasValidPierceMaterial('', 'w_weline_fpc_pierce=' . $secret));
        self::assertFalse($service->hasValidPierceMaterial('', ''));
        self::assertFalse($service->hasValidPierceMaterial('w_fpc_pierce=deadbeef', ''));
        self::assertFalse($service->hasValidPierceMaterial('w_pg=abcdefabcdefabcd', ''));
    }

    public function testSessionExchangeAcceptsTokenOrPierce(): void
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            self::markTestSkipped('install pierce secret unavailable');
        }
        $service = new PanelAccessService();

        self::assertTrue($service->authorizeSessionRequest('', 'w_fpc_pierce=' . $secret, ''));
        self::assertFalse($service->authorizeSessionRequest('', '', ''));
        self::assertFalse($service->authorizeSessionRequest('wrong-token', 'w_fpc_pierce=deadbeef', ''));
    }

    public function testPanelGatesConsultPierceBeforeRequiringToken(): void
    {
        $source = (string)\file_get_contents(
            \BP . 'app/code/Weline/DeveloperWorkspace/Service/PanelAccessService.php'
        );
        self::assertStringContainsString('hasValidPierceMaterial', $source);
        self::assertMatchesRegularExpression(
            '/canAccessPanel\([^)]*\)[^{]*\{(?:(?!\n    \}).)*requestHasPierce/s',
            $source,
            'canAccessPanel 必须在 token 之外接受有效穿章',
        );
        self::assertMatchesRegularExpression(
            '/requiresTokenForUi\([^)]*\)[^{]*\{(?:(?!\n    \}).)*requestHasPierce/s',
            $source,
            'requiresTokenForUi 在穿章有效时不得再弹 token 框',
        );

        // 面板 REST API 的 fetch 必须携带同一个穿章，否则 loader 能开、API 仍 403。
        $loader = (string)\file_get_contents(
            \BP . 'app/code/Weline/DeveloperWorkspace/view/statics/js/dev-tool-panel-loader.js'
        );
        self::assertStringContainsString('function pagePierce()', $loader);
        self::assertStringContainsString(
            'var pierce = pagePierce();',
            $loader,
            'apiUrl 必须把页面穿章并进每个面板 API 请求'
        );
        self::assertStringContainsString('w_fpc_pierce: pierce', $loader);
        // 穿章必须先换会话 Cookie：QueryBin/后台 ACL 授权点读不到内层 URL 的 query。
        self::assertStringContainsString('function ensurePierceSession()', $loader);
        self::assertMatchesRegularExpression('/apiFetch[\s\S]{0,400}ensurePierceSession\(\)/', $loader);
        $provider = (string)\file_get_contents(
            \BP . 'app/code/Weline/DeveloperWorkspace/extends/module/Weline_Framework/Query/DeveloperWorkspaceAdminQueryProvider.php'
        );
        self::assertStringContainsString('authorizeSessionRequest', $provider);
    }
}
