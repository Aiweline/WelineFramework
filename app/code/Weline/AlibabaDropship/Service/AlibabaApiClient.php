<?php

declare(strict_types=1);

namespace Weline\AlibabaDropship\Service;

use Weline\Dropship\Service\DropshipFreightPolicy;
use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Model\SystemConfig;

/**
 * 1688 开放平台 API 客户端骨架（签名 + token 缓存 + 惰性刷新 + 限流重试）。
 *
 * 里程碑 M2：API 细节尚未调研完毕，签名算法按「appkey+secret+HMAC-SHA1」形态占位，
 * 所有待确认细节一律 TODO(M4) 标注。业务端点（拉品/下单/运费）M4 填实。
 */
class AlibabaApiClient
{
    public const MODULE = 'Weline_AlibabaDropship';
    public const AREA = 'backend';

    public const KEY_APPKEY = 'dropship/channel/alibaba/appkey';
    public const KEY_APPSECRET = 'dropship/channel/alibaba/appsecret';
    public const KEY_ACCESS_TOKEN = 'dropship/channel/alibaba/access_token';
    public const KEY_REFRESH_TOKEN = 'dropship/channel/alibaba/refresh_token';
    public const KEY_TOKEN_EXPIRE_AT = 'dropship/channel/alibaba/token_expire_at';
    public const KEY_ORDER_SANDBOX = 'dropship/channel/alibaba/order_sandbox';
    public const KEY_FREIGHT_ON_FAILURE = 'dropship/channel/alibaba/freight_on_failure';
    public const KEY_DEFAULT_LOGISTICS_SOLUTION_ID = 'dropship/channel/alibaba/default_logistics_solution_id';

    // TODO(M4): 核实官方 API 网关（常见为 https://gw.open.1688.com/openapi/...）。
    public const GATEWAY = 'https://gw.open.1688.com/openapi/';

    /**
     * 订单沙盒开关（沙盒链路具体形态待 M4 调研确认）。
     */
    public function isOrderSandboxEnabled(): bool
    {
        $raw = strtolower($this->cfg(self::KEY_ORDER_SANDBOX));

        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * 运费试算失败策略（Provider 自有配置）。
     */
    public function freightOnFailure(): string
    {
        return DropshipFreightPolicy::normalize($this->cfg(self::KEY_FREIGHT_ON_FAILURE));
    }

    /**
     * 默认物流方案 ID（推单兜底）。
     */
    public function defaultLogisticsSolutionId(): string
    {
        return $this->cfg(self::KEY_DEFAULT_LOGISTICS_SOLUTION_ID);
    }

    /**
     * 探活：凭证齐备 + token 可用（过期前惰性刷新）即 ok。
     * M2 占位：不打真实 API（端点未核实），只验证凭证链路与 token 生命周期闭环。
     *
     * @return array{ok:bool,message?:string}
     */
    public function probe(): array
    {
        $appkey = $this->cfg(self::KEY_APPKEY);
        $secret = $this->cfg(self::KEY_APPSECRET);
        if ($appkey === '' || $secret === '') {
            return ['ok' => false, 'message' => 'credentials_missing'];
        }
        $token = $this->cfg(self::KEY_ACCESS_TOKEN);
        if ($token === '') {
            return ['ok' => false, 'message' => 'token_missing:awaiting_oauth'];
        }
        if ($this->oauth()->needsRefresh()) {
            $refresh = $this->oauth()->refreshToken();
            if (!($refresh['ok'] ?? false)) {
                return ['ok' => false, 'message' => (string)($refresh['message'] ?? 'token_refresh_failed')];
            }
        }

        return ['ok' => true, 'message' => 'probe_ok(token_present; api_endpoint_pending_m4)'];
    }

    /**
     * 签名计算占位。
     *
     * TODO(M4): 核实 1688 官方签名算法——公开资料常见为 HMAC-SHA1：
     * sign = hex_upper(HMAC-SHA1(secret, path + 排序后参数串))；部分网关用 MD5。
     * 本实现按 HMAC-SHA1 形态写骨架，M4 对照官方文档修正。
     *
     * @param array<string, scalar|null> $params
     */
    public static function sign(string $path, array $params, string $secret): string
    {
        ksort($params);
        $pieces = [];
        foreach ($params as $k => $v) {
            if ($v === null) {
                continue;
            }
            $pieces[] = $k . (string)$v;
        }

        return strtoupper(hash_hmac('sha1', $path . implode('', $pieces), $secret));
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query, null);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    public function post(string $path, ?array $body = null): array
    {
        return $this->request('POST', $path, [], $body);
    }

    /**
     * 统一请求入口：注入 token/签名，限流（QPS）退避重试一次。
     *
     * TODO(M4): 端点路径协议（namespace/version/apiName 三段式）核实后落此。
     *
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query, ?array $body): array
    {
        $token = $this->ensureToken();
        $params = array_merge($query, [
            'access_token' => $token,
        ]);
        $params['sign'] = self::sign($path, $params, $this->cfg(self::KEY_APPSECRET));

        $url = self::GATEWAY . ltrim($path, '/');
        if ($params !== []) {
            $url .= '?' . http_build_query($params);
        }
        $attempts = 0;
        do {
            $attempts++;
            $resp = $this->httpRaw($method, $url, $body);
            if (!self::isRateLimited($resp) || $attempts >= 2) {
                return $resp;
            }
            // 限流退避 1.2s 重试一次（骨架；M4 按官方 QPS 约束调整）。
            usleep(1_200_000);
        } while (true);
    }

    /**
     * @param array<string, mixed> $resp
     */
    public static function isRateLimited(array $resp): bool
    {
        $code = strtoupper((string)($resp['error_code'] ?? $resp['code'] ?? ''));
        if (str_contains($code, 'QPS') || str_contains($code, 'FLOW') || str_contains($code, 'THROTTLE')) {
            return true;
        }
        $message = (string)($resp['error_message'] ?? $resp['message'] ?? '');

        return stripos($message, 'Too Many Requests') !== false
            || stripos($message, 'QPS') !== false;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function httpRaw(string $method, string $url, ?array $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 60,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($errno) {
            return ['error_code' => 'HTTP_ERROR', 'error_message' => 'alibaba_http_error'];
        }
        $decoded = json_decode((string)$raw, true);

        return is_array($decoded) ? $decoded : ['error_code' => 'INVALID_JSON', 'error_message' => 'alibaba_invalid_json'];
    }

    /**
     * 惰性刷新：过期/临期时先 refresh，再取 token；未授权则返回空串。
     */
    private function ensureToken(): string
    {
        if ($this->oauth()->needsRefresh() && $this->cfg(self::KEY_REFRESH_TOKEN) !== '') {
            $this->oauth()->refreshToken();
        }

        return $this->cfg(self::KEY_ACCESS_TOKEN);
    }

    private function oauth(): AlibabaOAuthService
    {
        /** @var AlibabaOAuthService $service */
        $service = ObjectManager::getInstance(AlibabaOAuthService::class);

        return $service;
    }

    private function cfg(string $key): string
    {
        return self::cfgStatic($key);
    }

    public static function cfgStatic(string $key): string
    {
        try {
            /** @var SystemConfig $config */
            $config = ObjectManager::getInstance(SystemConfig::class);

            return trim((string)$config->getConfig($key, self::MODULE, self::AREA, '', 'default.default.default'));
        } catch (\Throwable) {
        }

        return '';
    }
}
