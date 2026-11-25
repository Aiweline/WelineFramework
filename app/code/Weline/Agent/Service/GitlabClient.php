<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * GitLab CE API v4 极简客户端
 * 配置来源：AgentIntegration(key=gitlab) → {base_url, token, default_namespace?}
 */
class GitlabClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
    ) {}

    public static function fromConfig(array $config): ?self
    {
        $base = rtrim(trim((string)($config['base_url'] ?? '')), '/');
        $token = trim((string)($config['token'] ?? ''));
        if ($base === '' || $token === '') {
            return null;
        }
        return new self($base, $token);
    }

    /** @return array<string,mixed>|null */
    public function api(string $method, string $path, ?array $body = null): ?array
    {
        $url = $this->baseUrl . '/api/v4' . $path;
        $ch = curl_init($url);
        $headers = [
            'PRIVATE-TOKEN: ' . $this->token,
            'Content-Type: application/json',
        ];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($raw) || $code >= 400) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** 按 path 查项目（已存在返回项目数组） */
    public function findProject(string $pathWithNamespace): ?array
    {
        $encoded = rawurlencode($pathWithNamespace);
        return $this->api('GET', '/projects/' . $encoded);
    }

    /** 确保 group 存在，返回 group id */
    public function ensureGroup(string $path, string $name = ''): ?int
    {
        $existing = $this->api('GET', '/groups/' . rawurlencode($path));
        if (is_array($existing) && isset($existing['id'])) {
            return (int)$existing['id'];
        }
        $created = $this->api('POST', '/groups', [
            'name' => $name !== '' ? $name : $path,
            'path' => $path,
            'visibility' => 'private',
        ]);
        return isset($created['id']) ? (int)$created['id'] : null;
    }

    /** 在 namespace 下创建项目，返回项目数组 */
    public function createProject(int $namespaceId, string $name, string $path): ?array
    {
        return $this->api('POST', '/projects', [
            'name' => $name,
            'path' => $path,
            'namespace_id' => $namespaceId,
            'visibility' => 'private',
            'initialize_with_readme' => true,
        ]);
    }
}
