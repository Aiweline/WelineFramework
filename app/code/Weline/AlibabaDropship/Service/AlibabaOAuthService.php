<?php

declare(strict_types=1);

namespace Weline\AlibabaDropship\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Model\SystemConfig;

/**
 * 1688 OAuth 链路：授权 URL 生成 + code→token 兑换 + 惰性 refresh。
 *
 * 里程碑 M2 约束：
 * - 官方端点形态按 1688 开放平台公开文档占位（https://auth.1688.com/oauth/authorize），
 *   redirect_uri 指壳统一 ProviderGateway（action=oauth-callback）；
 * - 具体参数名/响应字段待 M4 API 调研核实，所有不确定点均带 TODO 注释。
 */
class AlibabaOAuthService
{
    public const MODULE = AlibabaApiClient::MODULE;
    public const AREA = AlibabaApiClient::AREA;

    // TODO(M4): 核实 1688 OAuth 端点；开放平台常见为 https://auth.1688.com/oauth/authorize 与 /oauth/token
    public const AUTHORIZE_URL = 'https://auth.1688.com/oauth/authorize';
    public const TOKEN_URL = 'https://auth.1688.com/oauth/token';

    /**
     * 生成授权跳转 URL（后台「去授权」按钮用）。
     *
     * @return array{ok:bool,url?:string,message?:string}
     */
    public function buildAuthorizeUrl(string $redirectUri = '', string $state = ''): array
    {
        $appkey = AlibabaApiClient::cfgStatic(AlibabaApiClient::KEY_APPKEY);
        if ($appkey === '') {
            return ['ok' => false, 'message' => 'credentials_missing:appkey'];
        }
        if ($redirectUri === '') {
            // 壳统一扩展回调入口（frontend 侧，访客可达）。
            $redirectUri = $this->shellCallbackUrl();
        }
        if ($state === '') {
            $state = bin2hex(random_bytes(8));
        }
        $query = [
            'client_id' => $appkey,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => $state,
        ];
        // TODO(M4): 核实是否需要 scope / site / memberId 等附加参数。
        return [
            'ok' => true,
            'url' => self::AUTHORIZE_URL . '?' . http_build_query($query),
            'state' => $state,
        ];
    }

    /**
     * code → access_token / refresh_token 兑换，写回 SystemConfig 缓存键。
     *
     * @return array{ok:bool,message?:string,access_token?:string}
     */
    public function exchangeCode(string $code, string $redirectUri = ''): array
    {
        $code = trim($code);
        $appkey = AlibabaApiClient::cfgStatic(AlibabaApiClient::KEY_APPKEY);
        $secret = AlibabaApiClient::cfgStatic(AlibabaApiClient::KEY_APPSECRET);
        if ($code === '') {
            return ['ok' => false, 'message' => 'code_empty'];
        }
        if ($appkey === '' || $secret === '') {
            return ['ok' => false, 'message' => 'credentials_missing'];
        }
        if ($redirectUri === '') {
            $redirectUri = $this->shellCallbackUrl();
        }
        // TODO(M4): 核实 token 端点参数/签名要求（grant_type=authorization_code 占位）。
        $resp = $this->httpPost(self::TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'client_id' => $appkey,
            'client_secret' => $secret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]);
        if (!($resp['ok'] ?? false)) {
            return ['ok' => false, 'message' => (string)($resp['message'] ?? 'token_exchange_failed')];
        }
        $token = trim((string)($resp['access_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'message' => 'token_empty'];
        }
        $this->persistTokens(
            $token,
            (string)($resp['refresh_token'] ?? ''),
            (int)($resp['expires_in'] ?? 0)
        );

        return ['ok' => true, 'access_token' => $token];
    }

    /**
     * refresh_token 续期（惰性刷新：过期前沿写回）。
     *
     * @return array{ok:bool,message?:string}
     */
    public function refreshToken(): array
    {
        $refresh = AlibabaApiClient::cfgStatic(AlibabaApiClient::KEY_REFRESH_TOKEN);
        $appkey = AlibabaApiClient::cfgStatic(AlibabaApiClient::KEY_APPKEY);
        $secret = AlibabaApiClient::cfgStatic(AlibabaApiClient::KEY_APPSECRET);
        if ($refresh === '') {
            return ['ok' => false, 'message' => 'refresh_token_missing'];
        }
        if ($appkey === '' || $secret === '') {
            return ['ok' => false, 'message' => 'credentials_missing'];
        }
        // TODO(M4): 核实 refresh 端点/参数（grant_type=refresh_token 占位）。
        $resp = $this->httpPost(self::TOKEN_URL, [
            'grant_type' => 'refresh_token',
            'client_id' => $appkey,
            'client_secret' => $secret,
            'refresh_token' => $refresh,
        ]);
        if (!($resp['ok'] ?? false)) {
            return ['ok' => false, 'message' => (string)($resp['message'] ?? 'token_refresh_failed')];
        }
        $token = trim((string)($resp['access_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'message' => 'token_empty'];
        }
        $this->persistTokens(
            $token,
            (string)($resp['refresh_token'] ?? $refresh),
            (int)($resp['expires_in'] ?? 0)
        );

        return ['ok' => true];
    }

    /**
     * token 是否需要刷新：过期或临期（提前 600s）。
     */
    public function needsRefresh(): bool
    {
        $expireAt = (int)AlibabaApiClient::cfgStatic(AlibabaApiClient::KEY_TOKEN_EXPIRE_AT);
        if ($expireAt <= 0) {
            return true;
        }

        return $expireAt - 600 <= time();
    }

    private function persistTokens(string $accessToken, string $refreshToken, int $expiresIn): void
    {
        $expireAt = $expiresIn > 0 ? (string)(time() + $expiresIn) : '';
        self::writeConfig(AlibabaApiClient::KEY_ACCESS_TOKEN, $accessToken);
        if ($refreshToken !== '') {
            self::writeConfig(AlibabaApiClient::KEY_REFRESH_TOKEN, $refreshToken);
        }
        if ($expireAt !== '') {
            self::writeConfig(AlibabaApiClient::KEY_TOKEN_EXPIRE_AT, $expireAt);
        }
    }

    /**
     * 壳统一 ProviderGateway 回调地址（前端侧）。
     * TODO(M4): 与本站 URL 生成器对接（URL helper / store base），当前为相对路径占位，
     * 授权重定向需要绝对 URL 时由调用侧补全 host。
     */
    public function shellCallbackUrl(): string
    {
        return 'dropship/frontend/provider-gateway/dispatch?provider_code=alibaba&action=oauth-callback';
    }

    /**
     * @param array<string, scalar> $payload
     * @return array<string, mixed>
     */
    private function httpPost(string $url, array $payload): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query($payload),
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($errno) {
            return ['ok' => false, 'message' => 'alibaba_oauth_http_error'];
        }
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'message' => 'alibaba_oauth_invalid_json'];
        }
        // TODO(M4): 按官方响应包络核实错误字段（error/error_description 等占位）。
        if (isset($decoded['error']) && $decoded['error'] !== '') {
            return ['ok' => false, 'message' => (string)($decoded['error_description'] ?? $decoded['error'])];
        }

        return [
            'ok' => true,
            'access_token' => (string)($decoded['access_token'] ?? ''),
            'refresh_token' => (string)($decoded['refresh_token'] ?? ''),
            'expires_in' => (int)($decoded['expires_in'] ?? 0),
        ];
    }

    private static function writeConfig(string $key, string $value): void
    {
        try {
            /** @var SystemConfig $config */
            $config = ObjectManager::getInstance(SystemConfig::class);
            if (method_exists($config, 'setConfig')) {
                $config->setConfig($key, $value, self::MODULE, self::AREA);
            }
        } catch (\Throwable) {
        }
    }
}
