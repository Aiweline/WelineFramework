<?php
declare(strict_types=1);

namespace Weline\Agent\Service\Detached;

use Weline\Framework\Service\Query\WorkerTypeRegistry;

/**
 * 脱壳签发权威（2026-12-10）
 *
 * 两类签发，全部由服务端密钥签名、带有效期：
 *  1) 短期租约（session/model/tool）：HMAC-SHA256，在线续签，过期即失效；
 *  2) worker 清单签名：Ed25519，客户端持公钥验签，验签失败/过期即拒启。
 *
 * 密钥落 var/detached/（0600），绝不进入代码仓与客户端。
 */
final class DetachedAuthorityService
{
    public const KIND_SESSION = 'session';
    public const KIND_MODEL = 'model';
    public const KIND_TOOL = 'tool';

    public function __construct(
        private readonly ?string $hmacSecretOverride = null,
        private readonly ?string $keyDirOverride = null,
    ) {
    }

    private function keyDir(): string
    {
        $dir = $this->keyDirOverride ?? (VAR_DIR . 'detached' . DS);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    private function hmacSecret(): string
    {
        if ($this->hmacSecretOverride !== null && $this->hmacSecretOverride !== '') {
            return $this->hmacSecretOverride;
        }
        $file = $this->keyDir() . 'lease.secret';
        if (!is_file($file)) {
            file_put_contents($file, bin2hex(random_bytes(32)));
            @chmod($file, 0600);
        }
        return trim((string)file_get_contents($file));
    }

    /** @return array{public_key:string,secret_key:string} Ed25519 密钥对（首次生成并持久化） */
    private function signingKeyPair(): array
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            throw new \RuntimeException(__('当前 PHP 缺少 sodium 扩展（Ed25519 签名不可用）'));
        }
        $file = $this->keyDir() . 'manifest.keys.json';
        if (is_file($file)) {
            $data = json_decode((string)file_get_contents($file), true);
            if (is_array($data) && ($data['public_key'] ?? '') !== '' && ($data['secret_key'] ?? '') !== '') {
                return ['public_key' => (string)$data['public_key'], 'secret_key' => (string)$data['secret_key']];
            }
        }
        $pair = sodium_crypto_sign_keypair();
        $data = [
            'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        ];
        file_put_contents($file, json_encode($data));
        @chmod($file, 0600);
        return $data;
    }

    public function manifestPublicKey(): string
    {
        return $this->signingKeyPair()['public_key'];
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function unb64(string $value): string
    {
        return (string)base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4));
    }

    /**
     * 签发短期租约（HMAC）。
     *
     * @param array<string,mixed> $scope
     * @return array{lease_id:string,kind:string,token:string,expires_at:int,scope:array}
     */
    public function issueLease(string $kind, array $scope, int $ttl, int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        $ttl = max(1, min(WorkerTypeRegistry::MAX_TTL, $ttl));
        $payload = [
            'lid' => bin2hex(random_bytes(8)),
            'k' => $kind,
            'sc' => $scope,
            'iat' => $now,
            'exp' => $now + $ttl,
        ];
        $body = $this->b64((string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $sig = $this->b64(hash_hmac('sha256', $body, $this->hmacSecret(), true));
        return [
            'lease_id' => $payload['lid'],
            'kind' => $kind,
            'token' => $body . '.' . $sig,
            'expires_at' => $payload['exp'],
            'scope' => $scope,
        ];
    }

    /**
     * 校验租约：签名、类型、有效期（服务端时间）。
     *
     * @return array<string,mixed> payload
     * @throws \InvalidArgumentException
     */
    public function verifyLease(string $token, string $kind, int $now = 0): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            throw new \InvalidArgumentException(__('租约格式无效'));
        }
        [$body, $sig] = $parts;
        $expected = $this->b64(hash_hmac('sha256', $body, $this->hmacSecret(), true));
        if (!hash_equals($expected, $sig)) {
            throw new \InvalidArgumentException(__('租约签名无效'));
        }
        $payload = json_decode($this->unb64($body), true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException(__('租约载荷无效'));
        }
        if ((string)($payload['k'] ?? '') !== $kind) {
            throw new \InvalidArgumentException(__('租约类型不匹配（需要 %{1}）', [$kind]));
        }
        $now = $now > 0 ? $now : time();
        if ((int)($payload['exp'] ?? 0) <= $now) {
            throw new \InvalidArgumentException(__('租约已过期，请在线续签'));
        }
        return $payload;
    }

    /**
     * 签发 worker 清单（Ed25519）。
     *
     * @param array<string,mixed> $claims {worker_id, version, expires_at, capabilities?, code_sha256?}
     * @return array{manifest:string,signature:string,public_key:string}
     */
    public function signManifest(array $claims): array
    {
        $pair = $this->signingKeyPair();
        $manifest = (string)json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = sodium_crypto_sign_detached($manifest, base64_decode($pair['secret_key']));
        return [
            'manifest' => $manifest,
            'signature' => base64_encode($signature),
            'public_key' => $pair['public_key'],
        ];
    }

    /** 服务端自检：验签 + 有效期（客户端同理，验签失败/过期即拒启）。 */
    public function verifyManifest(string $manifest, string $signatureB64, string $publicKeyB64, int $now = 0): bool
    {
        $claims = json_decode($manifest, true);
        if (!is_array($claims)) {
            return false;
        }
        $now = $now > 0 ? $now : time();
        if ((int)($claims['expires_at'] ?? 0) <= $now) {
            return false;
        }
        return sodium_crypto_sign_verify_detached(
            base64_decode($signatureB64),
            $manifest,
            base64_decode($publicKeyB64)
        );
    }
}
