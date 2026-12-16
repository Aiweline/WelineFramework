<?php

declare(strict_types=1);

namespace Weline\AlibabaDropship\Test\Unit\Provider;

use PHPUnit\Framework\TestCase;
use Weline\AlibabaDropship\Extends\Module\Weline_Dropship\DropshipProvider\AlibabaProvider;
use Weline\AlibabaDropship\Service\AlibabaApiClient;
use Weline\AlibabaDropship\Service\AlibabaOAuthService;
use Weline\AlibabaDropship\Service\AlibabaOrderMapper;
use Weline\Dropship\Interface\DropshipCatalogProviderInterface;
use Weline\Dropship\Interface\DropshipFreightProviderInterface;
use Weline\Dropship\Interface\DropshipFulfillmentProviderInterface;
use Weline\Dropship\Interface\DropshipProviderInterface;
use Weline\Dropship\Service\DropshipProviderControllerRouteScanner;

/**
 * Weline_AlibabaDropship Provider 契约测试（M2 里程碑）。
 * Observe one overall pass/fail via testAllAlibabaProviderContractsPass().
 */
final class AlibabaProviderContractsTest extends TestCase
{
    public function testAllAlibabaProviderContractsPass(): void
    {
        $failures = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $failures[] = $name . ': ' . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'testCodeIsAlibaba' => function () {
                $this->assertTestCodeIsAlibaba();
            },
            'testCapabilityMatrix' => function () {
                $this->assertTestCapabilityMatrix();
            },
            'testImplementsSpiInterfacesNotExcludedOnes' => function () {
                $this->assertTestImplementsSpiInterfacesNotExcludedOnes();
            },
            'testDisplayMetadataAndConfigSchema' => function () {
                $this->assertTestDisplayMetadataAndConfigSchema();
            },
            'testCatalogPlaceholdersShapes' => function () {
                $this->assertTestCatalogPlaceholdersShapes();
            },
            'testFulfillmentPlaceholdersShapes' => function () {
                $this->assertTestFulfillmentPlaceholdersShapes();
            },
            'testFreightPlaceholderShape' => function () {
                $this->assertTestFreightPlaceholderShape();
            },
            'testFreightOnFailureReturnsPolicyConstant' => function () {
                $this->assertTestFreightOnFailureReturnsPolicyConstant();
            },
            'testOrderMapperShapes' => function () {
                $this->assertTestOrderMapperShapes();
            },
            'testApiClientSignDeterministic' => function () {
                $this->assertTestApiClientSignDeterministic();
            },
            'testOauthAuthorizeUrlShape' => function () {
                $this->assertTestOauthAuthorizeUrlShape();
            },
            'testOauthCallbackRouteRegisteredAndShape' => function () {
                $this->assertTestOauthCallbackRouteRegisteredAndShape();
            },
            'testConfigPhtmlDeclaresAllKeys' => function () {
                $this->assertTestConfigPhtmlDeclaresAllKeys();
            },
        ];
    }

    private function assertTestCodeIsAlibaba(): void
    {
        $p = new AlibabaProvider();
        self::assertSame('alibaba', $p->getCode());
        self::assertInstanceOf(DropshipProviderInterface::class, $p);
    }

    private function assertTestCapabilityMatrix(): void
    {
        $caps = (new AlibabaProvider())->getCapabilities();
        self::assertSame(true, $caps['catalog'] ?? null);
        self::assertSame(true, $caps['fulfillment'] ?? null);
        self::assertSame(true, $caps['freight'] ?? null);
        // 显式关闭的能力必须=false（勿缺省），壳据此隐藏分类栏/回调投影/仓选件
        self::assertSame(false, $caps['browse'] ?? true);
        self::assertSame(false, $caps['browse_country_filter'] ?? true);
        self::assertSame(false, $caps['webhook'] ?? true);
        self::assertSame(false, $caps['warehouse'] ?? true);
    }

    private function assertTestImplementsSpiInterfacesNotExcludedOnes(): void
    {
        $p = new AlibabaProvider();
        self::assertInstanceOf(DropshipCatalogProviderInterface::class, $p);
        self::assertInstanceOf(DropshipFulfillmentProviderInterface::class, $p);
        self::assertInstanceOf(DropshipFreightProviderInterface::class, $p);
        // browse/warehouse/webhook=false ⇒ 不得实现对应接口，避免壳误判能力
        self::assertNotInstanceOf(\Weline\Dropship\Interface\DropshipCatalogBrowseProviderInterface::class, $p);
        self::assertNotInstanceOf(\Weline\Dropship\Interface\DropshipWarehouseProviderInterface::class, $p);
        self::assertNotInstanceOf(\Weline\Dropship\Interface\DropshipWebhookProviderInterface::class, $p);
    }

    private function assertTestDisplayMetadataAndConfigSchema(): void
    {
        $p = new AlibabaProvider();
        $meta = $p->getDisplayMetadata();
        self::assertSame('Weline_AlibabaDropship', $meta['module'] ?? null);
        self::assertNotSame('', (string)($meta['title'] ?? ''));
        $schema = $p->getConfigSchema();
        foreach (['appkey', 'appsecret', 'access_token', 'refresh_token', 'token_expire_at', 'order_sandbox', 'freight_on_failure', 'default_logistics_solution_id'] as $field) {
            self::assertContains($field, $schema['fields'] ?? [], 'field:' . $field);
        }
        self::assertSame('dropship_channel_alibaba', $schema['config_center']['group'] ?? null);
        self::assertSame('dropship/channel/alibaba/appkey', $schema['config_center']['guide_key'] ?? null);
    }

    private function assertTestCatalogPlaceholdersShapes(): void
    {
        $p = new AlibabaProvider();
        // searchProducts: SPI 要求 list<DropshipCatalogSnapshot>；未实现期空列表合法
        self::assertSame([], $p->searchProducts(['keyword' => 'demo']));
        self::assertNull($p->getProduct(['external_spu' => 'X-1']));
        self::assertNull($p->syncCatalogSnapshot(['external_spu' => 'X-1']));
    }

    private function assertTestFulfillmentPlaceholdersShapes(): void
    {
        $p = new AlibabaProvider();
        $created = $p->createFulfillment([
            'order_uuid' => 'ord-alibaba-1',
            'lines' => [['external_sku' => 'SKU-1', 'qty' => 2, 'line_key' => 'L1']],
            'shipping' => ['country_code' => 'CN', 'province' => '浙江', 'city' => '杭州', 'street' => '文三路 1 号', 'name' => '测试', 'phone' => '13800000000', 'postcode' => '310000'],
        ]);
        self::assertFalse($created['ok'] ?? true);
        self::assertSame(AlibabaProvider::NOT_IMPLEMENTED_MESSAGE, $created['message'] ?? null);
        self::assertSame('error', $created['status'] ?? null);
        self::assertIsArray($created['raw']['prepared_payload'] ?? null);
        self::assertSame('ord-alibaba-1', $created['raw']['prepared_payload']['order_uuid'] ?? null);

        $cancel = $p->cancelFulfillment(['external_order_id' => 'X']);
        self::assertFalse($cancel['ok'] ?? true);
        self::assertSame(true, $cancel['skipped'] ?? null);

        $queried = $p->queryFulfillment(['external_order_id' => 'X']);
        self::assertFalse($queried['ok'] ?? true);
        self::assertSame(AlibabaProvider::NOT_IMPLEMENTED_MESSAGE, $queried['message'] ?? null);
        self::assertArrayHasKey('tracking', $queried);
    }

    private function assertTestFreightPlaceholderShape(): void
    {
        $p = new AlibabaProvider();
        // SPI 要求 list；未实现空列表合法，壳按 freight_on_failure 兜底，勿造假价格
        self::assertSame([], $p->quoteFreight(['end_country_code' => 'US', 'products' => [['external_sku' => 'SKU-1', 'qty' => 1]]]));
    }

    private function assertTestFreightOnFailureReturnsPolicyConstant(): void
    {
        $value = (new AlibabaProvider())->freightOnFailure();
        self::assertContains($value, ['fallback_local', 'block_checkout']);
    }

    private function assertTestOrderMapperShapes(): void
    {
        $payload = AlibabaOrderMapper::mapCreateOrderPayload([
            'order_uuid' => 'ord-mapper-1',
            'lines' => [['external_sku' => 'SKU-9', 'qty' => 3, 'line_key' => 'L9']],
            'shipping' => ['country_code' => 'cn', 'province' => 'P', 'city' => 'C', 'street' => 'S', 'name' => 'N', 'phone' => 'T', 'postcode' => 'Z'],
            'logistics_solution_id' => 'LS-1',
        ]);
        self::assertSame('ord-mapper-1', $payload['order_uuid']);
        self::assertSame('SKU-9', $payload['products'][0]['external_sku'] ?? null);
        self::assertSame(3, $payload['products'][0]['quantity'] ?? null);
        self::assertSame('CN', $payload['shipping']['country_code'] ?? null);
        self::assertSame('LS-1', $payload['logistics_solution_id'] ?? null);

        $freight = AlibabaOrderMapper::mapFreightRequest(['end_country_code' => 'us', 'products' => [['external_sku' => 'SKU-9', 'qty' => 2], ['qty' => 1]]]);
        self::assertSame('CN', $freight['start_country_code'] ?? null);
        self::assertSame('US', $freight['end_country_code'] ?? null);
        self::assertCount(1, $freight['products']);
        self::assertSame(2, $freight['products'][0]['quantity'] ?? null);
    }

    private function assertTestApiClientSignDeterministic(): void
    {
        $params = ['b' => '2', 'a' => '1', 'c' => null];
        $sign1 = AlibabaApiClient::sign('/openapi/test', $params, 'secret-x');
        $sign2 = AlibabaApiClient::sign('/openapi/test', ['a' => '1', 'b' => '2'], 'secret-x');
        self::assertSame($sign1, $sign2, '排序+去 null 后签名须稳定');
        self::assertMatchesRegularExpression('/^[0-9A-F]{40}$/', $sign1);
        self::assertNotSame(
            AlibabaApiClient::sign('/openapi/test', $params, 'secret-x'),
            AlibabaApiClient::sign('/openapi/test', $params, 'secret-y'),
            'secret 不同签名须不同'
        );
    }

    private function assertTestOauthAuthorizeUrlShape(): void
    {
        $svc = new AlibabaOAuthService();
        // 无 appkey → 凭证缺失占位形状
        $missing = $svc->buildAuthorizeUrl();
        self::assertArrayHasKey('ok', $missing);
        if (!($missing['ok'] ?? false)) {
            self::assertSame('credentials_missing:appkey', $missing['message'] ?? null);
        } else {
            // 已配置 appkey 的环境：URL 形态必须合规
            self::assertStringStartsWith('https://auth.1688.com/oauth/authorize?', (string)$missing['url']);
            self::assertStringContainsString('response_type=code', (string)$missing['url']);
            self::assertStringContainsString('action%3Doauth-callback', (string)$missing['url']);
        }
    }

    private function assertTestOauthCallbackRouteRegisteredAndShape(): void
    {
        $p = new AlibabaProvider();
        self::assertTrue(method_exists($p, 'controllerOauthCallback'));
        // 空 code → SPI 形状错误（不抛异常）
        $bad = $p->controllerOauthCallback(['code' => '']);
        self::assertFalse($bad['ok'] ?? true);
        self::assertSame('code_empty', $bad['message'] ?? null);
        // kebab 约定：controllerOauthCallback → oauth-callback，且不命中壳禁用动作
        self::assertNotContains('oauth-callback', DropshipProviderControllerRouteScanner::FORBIDDEN_CONTROLLER_METHODS);
        self::assertTrue(method_exists($p, 'controllerOauthUrl'));
        self::assertTrue(method_exists($p, 'controllerPing'));
    }

    private function assertTestConfigPhtmlDeclaresAllKeys(): void
    {
        $phtml = (string)file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/AlibabaDropship' . '/extends/module/Weline_SystemConfig/Config/backend/alibaba.phtml');
        self::assertStringContainsString('dropship_channel_alibaba', $phtml);
        foreach (['appkey', 'appsecret', 'access_token', 'refresh_token', 'token_expire_at', 'order_sandbox', 'freight_on_failure', 'default_logistics_solution_id'] as $key) {
            self::assertStringContainsString('dropship/channel/alibaba/' . $key, $phtml, 'key:' . $key);
        }
        self::assertStringContainsString('fallback_local', $phtml);
        self::assertStringContainsString('block_checkout', $phtml);
        // embed 内可编辑：凭证字段不得 type=password（会变 sensitive_readonly）
        self::assertStringNotContainsString('type="password"', $phtml);
    }
}
