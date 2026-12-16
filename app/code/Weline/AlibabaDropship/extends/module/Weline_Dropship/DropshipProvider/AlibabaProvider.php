<?php

declare(strict_types=1);

namespace Weline\AlibabaDropship\Extends\Module\Weline_Dropship\DropshipProvider;

use Weline\AlibabaDropship\Service\AlibabaApiClient;
use Weline\AlibabaDropship\Service\AlibabaOAuthService;
use Weline\AlibabaDropship\Service\AlibabaOrderMapper;
use Weline\Dropship\Api\Data\DropshipCatalogSnapshot;
use Weline\Dropship\Interface\DropshipCatalogProviderInterface;
use Weline\Dropship\Interface\DropshipFreightProviderInterface;
use Weline\Dropship\Interface\DropshipFulfillmentProviderInterface;

/**
 * 1688 分销货源 Provider（M2 里程碑：骨架 + 凭证配置 + OAuth 链路 + 契约测试）。
 *
 * 能力声明：catalog/fulfillment/freight = true（SPI 形状已就位，API 调用 M4 填实）；
 * browse / webhook / warehouse = false（本期不做，壳据此隐藏分类栏、不投影回调、不出仓选件）。
 *
 * 业务方法本里程碑一律返回 SPI 形状的「未实现」占位：
 * - createFulfillment/queryFulfillment → ['ok' => false, 'message' => 'not implemented pending M4 API research', ...]
 * - searchProducts → []（空列表合法）；getProduct/syncCatalogSnapshot → null（合法）
 * - quoteFreight → []（试算失败走 freight_on_failure 策略，勿造假价格）
 */
class AlibabaProvider implements
    DropshipCatalogProviderInterface,
    DropshipFulfillmentProviderInterface,
    DropshipFreightProviderInterface
{
    public const NOT_IMPLEMENTED_MESSAGE = 'not implemented pending M4 API research';

    public function getCode(): string
    {
        return 'alibaba';
    }

    public function getCapabilities(): array
    {
        return [
            'catalog' => true,
            'browse' => false,
            'browse_country_filter' => false,
            'fulfillment' => true,
            'freight' => true,
            'webhook' => false,
            'warehouse' => false,
        ];
    }

    public function getDisplayMetadata(): array
    {
        return [
            'title' => '1688 分销 Dropshipping',
            'module' => 'Weline_AlibabaDropship',
            'sort_order' => 20,
            'description' => '1688（阿里巴巴）分销货源供应商（建设中 M2）',
        ];
    }

    public function getConfigSchema(): array
    {
        return [
            'fields' => [
                'appkey',
                'appsecret',
                'access_token',
                'refresh_token',
                'token_expire_at',
                'order_sandbox',
                'freight_on_failure',
                'default_logistics_solution_id',
            ],
            'config_center' => [
                'module' => 'Weline_AlibabaDropship',
                'area' => 'backend',
                'group' => 'dropship_channel_alibaba',
                'guide_key' => 'dropship/channel/alibaba/appkey',
                'guide_title' => '1688 凭证',
                'guide_summary' => '填写 AppKey/AppSecret 后走 OAuth 授权；可开订单沙盒；可配置运费试算失败策略。',
            ],
        ];
    }

    public function freightOnFailure(): string
    {
        return $this->client()->freightOnFailure();
    }

    public function probeConnection(array $context = []): array
    {
        unset($context);

        return $this->client()->probe();
    }

    /**
     * M2 占位：选品搜索（壳 BrowseQuery 形状），返回空列表合法。
     *
     * @param array<string, mixed> $query
     * @return list<DropshipCatalogSnapshot>
     */
    public function searchProducts(array $query): array
    {
        unset($query);
        // TODO(M4): 接 1688 商品搜索接口（分销货盘）；按 locale 选择展示名。
        return [];
    }

    /**
     * M2 占位：单品详情。未实现期返回 null（壳按「远端快照不可得」处理）。
     *
     * @param array<string, mixed> $identity
     */
    public function getProduct(array $identity): ?DropshipCatalogSnapshot
    {
        unset($identity);
        // TODO(M4): 接 1688 商品详情接口 → DropshipCatalogSnapshot。
        return null;
    }

    /**
     * M2 占位：刊品同步快照。
     *
     * @param array<string, mixed> $listingRow
     */
    public function syncCatalogSnapshot(array $listingRow): ?DropshipCatalogSnapshot
    {
        return $this->getProduct([
            'external_spu' => $listingRow['external_spu'] ?? '',
        ]);
    }

    /**
     * M2 占位：推单。返回 SPI 形状结构化「未实现」错误，勿抛异常吞掉状态。
     *
     * @param array<string, mixed> $command
     * @return array{ok:bool,external_order_id?:string,message?:string,status?:string,raw?:array<string,mixed>}
     */
    public function createFulfillment(array $command): array
    {
        $payload = AlibabaOrderMapper::mapCreateOrderPayload($command);

        return [
            'ok' => false,
            'external_order_id' => '',
            'message' => self::NOT_IMPLEMENTED_MESSAGE,
            'status' => 'error',
            'raw' => ['prepared_payload' => $payload],
        ];
    }

    /**
     * @param array<string, mixed> $command
     */
    public function cancelFulfillment(array $command): array
    {
        unset($command);

        return ['ok' => false, 'skipped' => true, 'message' => 'skipped:unsupported'];
    }

    /**
     * M2 占位：履约查询。
     *
     * @param array<string, mixed> $query
     * @return array{ok:bool,status?:string,tracking?:array<string,mixed>,message?:string,raw?:array<string,mixed>}
     */
    public function queryFulfillment(array $query): array
    {
        unset($query);

        return [
            'ok' => false,
            'message' => self::NOT_IMPLEMENTED_MESSAGE,
            'status' => 'unknown',
            'tracking' => ['number' => '', 'carrier' => ''],
            'raw' => [],
        ];
    }

    /**
     * M2 占位：运费试算。未实现返回空列表（壳按 freight_on_failure 策略兜底），勿造假价格。
     *
     * @param array<string, mixed> $request
     * @return list<array{code:string,title:string,amount_minor:int,currency:string,meta?:array<string,mixed>}>
     */
    public function quoteFreight(array $request): array
    {
        unset($request);

        return [];
    }

    /**
     * 壳 ProviderGateway 扩展入口：OAuth 回调。
     * URL: dropship/frontend/provider-gateway/dispatch?provider_code=alibaba&action=oauth-callback&code=xxx&state=xxx
     *
     * @param array<string, mixed> $params
     * @return array{ok:bool,message?:string}
     */
    public function controllerOauthCallback(array $params = []): array
    {
        $code = trim((string)($params['code'] ?? ''));
        if ($code === '') {
            $error = trim((string)($params['error'] ?? ''));

            return ['ok' => false, 'message' => $error !== '' ? $error : 'code_empty'];
        }
        $result = $this->oauth()->exchangeCode($code);

        return ['ok' => (bool)($result['ok'] ?? false), 'message' => (string)($result['message'] ?? '')];
    }

    /**
     * 壳 ProviderGateway 扩展入口：生成授权跳转 URL（后台联调用）。
     * URL: dropship/backend/provider-gateway/dispatch?provider_code=alibaba&action=oauth-url
     *
     * @param array<string, mixed> $params
     * @return array{ok:bool,url?:string,message?:string}
     */
    public function controllerOauthUrl(array $params = []): array
    {
        return $this->oauth()->buildAuthorizeUrl('', (string)($params['state'] ?? ''));
    }

    /**
     * 壳 ProviderGateway 扩展入口：探活回显。
     *
     * @param array<string, mixed> $params
     * @return array{ok:bool,message?:string}
     */
    public function controllerPing(array $params = []): array
    {
        unset($params);

        return ['ok' => true, 'provider' => $this->getCode()];
    }

    private function client(): AlibabaApiClient
    {
        return new AlibabaApiClient();
    }

    private function oauth(): AlibabaOAuthService
    {
        return new AlibabaOAuthService();
    }
}
