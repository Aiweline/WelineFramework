<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Service\PanelAccessService;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Http\Request;

/**
 * 面板门禁：开发模式免穿章；生产只认穿章（显式参数 / URL query / HttpOnly Cookie），token 不再生效。
 */
final class PanelAccessServicePierceTest extends TestCase
{
    public function testValidPierceMaterialAuthorizes(): void
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            self::markTestSkipped('install pierce secret unavailable');
        }
        $service = new PanelAccessService();

        self::assertTrue($service->hasValidPierceMaterial('w_fpc_pierce=' . $secret, ''));
        self::assertTrue($service->hasValidPierceMaterial('a=1&w_fpc_pierce=' . $secret, 'foo=bar'));
        self::assertTrue($service->hasValidPierceMaterial('', 'w_weline_fpc_pierce=' . $secret));
        self::assertTrue($service->hasValidPierceMaterial('', 'w_weline_fpc_pierce_w0=' . $secret));
        self::assertFalse($service->hasValidPierceMaterial('', ''));
        self::assertFalse($service->hasValidPierceMaterial('w_fpc_pierce=deadbeef', ''));
        self::assertFalse($service->hasValidPierceMaterial('w_pg=abcdefabcdefabcd', ''));
    }

    public function testStrictVerifyPierceIgnoresDevMode(): void
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            self::markTestSkipped('install pierce secret unavailable');
        }
        $service = new PanelAccessService();

        // bootstrap_phpunit 定义了 DEV=true，但 verifyPierceSecret 必须按真实密钥判定。
        self::assertTrue($service->verifyPierceSecret($secret));
        self::assertTrue($service->verifyPierceSecret(strtoupper($secret)));
        self::assertFalse($service->verifyPierceSecret('wrong-token'));
        self::assertFalse($service->verifyPierceSecret(''));
        self::assertFalse($service->verifyPierceSecret(null));
    }

    public function testDevModeBypassesAndTokenNeverAuthorizesInProduction(): void
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            self::markTestSkipped('install pierce secret unavailable');
        }

        $devService = new class extends PanelAccessService {
            public function isDeveloperMode(): bool
            {
                return true;
            }
        };
        self::assertTrue($devService->shouldInjectBootstrap());
        self::assertTrue($devService->canAccessApi());

        $prodService = new class extends PanelAccessService {
            public function isDeveloperMode(): bool
            {
                return false;
            }
        };
        self::assertTrue($prodService->shouldInjectBootstrap(), '生产有穿章密钥即应注入引子');

        $bareRequest = $this->createMock(Request::class);
        $bareRequest->method('getQuery')->willReturn([]);
        $bareRequest->method('getServer')->with('HTTP_COOKIE')->willReturn('w_weline_panel=forged-session-cookie');
        self::assertFalse($prodService->canAccessApi($bareRequest), '伪造 w_weline_panel 会话 Cookie 不得通过');
        self::assertFalse($prodService->canAccessApi($bareRequest, 'legacy-token'), 'token 不得作为显式凭证通过');

        $urlPierceRequest = $this->createMock(Request::class);
        $urlPierceRequest->method('getQuery')->willReturn(['w_fpc_pierce' => $secret]);
        $urlPierceRequest->method('getServer')->with('HTTP_COOKIE')->willReturn('');
        self::assertTrue($prodService->canAccessApi($urlPierceRequest), 'URL query 穿章必须放行');
    }

    public function testSourceContainsNoLegacyTokenOrSessionCookieMechanism(): void
    {
        $source = (string)\file_get_contents(
            \BP . 'app/code/Weline/DeveloperWorkspace/Service/PanelAccessService.php'
        );
        self::assertStringNotContainsString('token_hash', $source);
        self::assertStringNotContainsString('w_weline_panel', $source);
        self::assertStringNotContainsString('enable_in_prod', $source);
        self::assertStringNotContainsString('issueSession', $source);
    }
}
