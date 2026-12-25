<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\FpcWarm\Model\FpcWarmGrant;

/**
 * 「让别人协助预热」：生成/轮换/停用 token（绑定站点 + 选定域名集合）。
 */
final class FpcWarmGrantService
{
    /**
     * @param list<string> $domains 选定域名（默认站默认域名预选，其余弹窗勾选）
     * @return array{ok:bool,grant_id?:int,token?:string,sync_url?:string,reason?:string}
     */
    public function create(string $websiteCode, string $primaryOrigin, array $domains, string $syncUrl, array $modes = ['online']): array
    {
        $websiteCode = \trim($websiteCode);
        $primaryOrigin = \rtrim(\trim($primaryOrigin), '/');
        if ($websiteCode === '' || $primaryOrigin === '') {
            return ['ok' => false, 'reason' => 'website_or_origin_empty'];
        }
        $domains = \array_values(\array_filter(\array_unique(\array_map(
            static fn($d) => \strtolower(\trim((string)$d)),
            $domains
        )), static fn(string $d) => $d !== ''));
        if ($domains === []) {
            return ['ok' => false, 'reason' => 'domains_empty'];
        }

        $token = 'fw_' . \bin2hex(\random_bytes(24));
        $hash = \hash('sha256', $token);

        /** @var FpcWarmGrant $grant */
        $grant = ObjectManager::getInstance(FpcWarmGrant::class);
        $grant->clearData()
            ->setData(FpcWarmGrant::schema_fields_WEBSITE_CODE, $websiteCode)
            ->setData(FpcWarmGrant::schema_fields_PRIMARY_ORIGIN, $primaryOrigin)
            ->setData(FpcWarmGrant::schema_fields_DOMAINS, \json_encode($domains, \JSON_UNESCAPED_SLASHES))
            ->setData(FpcWarmGrant::schema_fields_MODES, \json_encode(\array_values(\array_unique(\array_map('strval', $modes))), \JSON_UNESCAPED_SLASHES))
            ->setData(FpcWarmGrant::schema_fields_TOKEN_HASH, $hash)
            ->setData(FpcWarmGrant::schema_fields_TOKEN_HINT, \substr($token, -4))
            ->setData(FpcWarmGrant::schema_fields_SYNC_URL, \rtrim(\trim($syncUrl), '/'))
            ->setData(FpcWarmGrant::schema_fields_DB_PREFIX, $this->localDbPrefix())
            ->setData(FpcWarmGrant::schema_fields_DB_CONFIG, \json_encode($this->localDbConfig(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE))
            ->setData(FpcWarmGrant::schema_fields_STATUS, FpcWarmGrant::STATUS_ACTIVE)
            ->setData(FpcWarmGrant::schema_fields_CREATED_AT, \date('Y-m-d H:i:s'));
        $grant->save();

        return [
            'ok' => true,
            'grant_id' => (int)$grant->getId(),
            'token' => $token,
            'sync_url' => \rtrim(\trim($syncUrl), '/'),
        ];
    }

    /** token 校验：返回授权行（含绑定的站点与域名），失败 null。 */
    public function verify(string $token): ?array
    {
        $token = \trim($token);
        if ($token === '') {
            return null;
        }
        /** @var FpcWarmGrant $grant */
        $grant = ObjectManager::getInstance(FpcWarmGrant::class);
        $row = $grant->reset()
            ->where(FpcWarmGrant::schema_fields_TOKEN_HASH, \hash('sha256', $token))
            ->where(FpcWarmGrant::schema_fields_STATUS, FpcWarmGrant::STATUS_ACTIVE)
            ->limit(1)
            ->select()
            ->fetchArray();
        if (empty($row[0])) {
            return null;
        }
        $r = $row[0];
        $domains = \json_decode((string)($r[FpcWarmGrant::schema_fields_DOMAINS] ?? '[]'), true);

        return [
            'grant_id' => (int)($r[FpcWarmGrant::schema_fields_ID] ?? 0),
            'website_code' => (string)($r[FpcWarmGrant::schema_fields_WEBSITE_CODE] ?? ''),
            'primary_origin' => (string)($r[FpcWarmGrant::schema_fields_PRIMARY_ORIGIN] ?? ''),
            'domains' => \is_array($domains) ? $domains : [],
            'db_prefix' => (string)($r[FpcWarmGrant::schema_fields_DB_PREFIX] ?? 'w_'),
            'db_config' => $this->decodeDbConfig($r[FpcWarmGrant::schema_fields_DB_CONFIG] ?? ''),
        ];
    }

    public function touch(string $token): void
    {
        $token = \trim($token);
        if ($token === '') {
            return;
        }
        /** @var FpcWarmGrant $grant */
        $grant = ObjectManager::getInstance(FpcWarmGrant::class);
        $grant->reset()
            ->where(FpcWarmGrant::schema_fields_TOKEN_HASH, \hash('sha256', $token))
            ->update([FpcWarmGrant::schema_fields_LAST_USED_AT => \date('Y-m-d H:i:s')]);
    }

    /** 轮换：作废旧 token 并签发新 token（同站点同域名）。 */
    public function rotate(int $grantId): array
    {
        /** @var FpcWarmGrant $grant */
        $grant = ObjectManager::getInstance(FpcWarmGrant::class);
        $grant->reset()->load($grantId);
        if (!$grant->getId()) {
            return ['ok' => false, 'reason' => 'grant_not_found'];
        }
        $token = 'fw_' . \bin2hex(\random_bytes(24));
        $grant->setData(FpcWarmGrant::schema_fields_TOKEN_HASH, \hash('sha256', $token))
            ->setData(FpcWarmGrant::schema_fields_TOKEN_HINT, \substr($token, -4))
            ->setData(FpcWarmGrant::schema_fields_STATUS, FpcWarmGrant::STATUS_ACTIVE)
            ->save();

        return [
            'ok' => true,
            'grant_id' => $grantId,
            'token' => $token,
            'sync_url' => (string)$grant->getData(FpcWarmGrant::schema_fields_SYNC_URL),
        ];
    }

    public function revoke(int $grantId): bool
    {
        /** @var FpcWarmGrant $grant */
        $grant = ObjectManager::getInstance(FpcWarmGrant::class);
        $grant->reset()->load($grantId);
        if (!$grant->getId()) {
            return false;
        }
        $grant->setData(FpcWarmGrant::schema_fields_STATUS, FpcWarmGrant::STATUS_REVOKED)->save();

        return true;
    }

    /** @return list<array<string,mixed>> */
    public function listAll(int $limit = 100): array
    {
        /** @var FpcWarmGrant $grant */
        $grant = ObjectManager::getInstance(FpcWarmGrant::class);
        $rows = $grant->reset()->order(FpcWarmGrant::schema_fields_ID, 'DESC')->limit($limit)->select()->fetchArray();
        $out = [];
        foreach ($rows as $r) {
            $domains = \json_decode((string)($r[FpcWarmGrant::schema_fields_DOMAINS] ?? '[]'), true);
            $out[] = [
                'grant_id' => (int)($r[FpcWarmGrant::schema_fields_ID] ?? 0),
                'website_code' => (string)($r[FpcWarmGrant::schema_fields_WEBSITE_CODE] ?? ''),
                'primary_origin' => (string)($r[FpcWarmGrant::schema_fields_PRIMARY_ORIGIN] ?? ''),
                'domains' => \is_array($domains) ? $domains : [],
                'token_hint' => (string)($r[FpcWarmGrant::schema_fields_TOKEN_HINT] ?? ''),
                'sync_url' => (string)($r[FpcWarmGrant::schema_fields_SYNC_URL] ?? ''),
                'db_prefix' => (string)($r[FpcWarmGrant::schema_fields_DB_PREFIX] ?? 'w_'),
                'db_config' => $this->decodeDbConfig($r[FpcWarmGrant::schema_fields_DB_CONFIG] ?? ''),
                'status' => (string)($r[FpcWarmGrant::schema_fields_STATUS] ?? ''),
                'last_used_at' => (string)($r[FpcWarmGrant::schema_fields_LAST_USED_AT] ?? ''),
                'created_at' => (string)($r[FpcWarmGrant::schema_fields_CREATED_AT] ?? ''),
            ];
        }

        return $out;
    }

    /** 本机库表前缀（供协助方对齐目标库表名）。 */
    private function localDbPrefix(): string
    {
        try {
            $cfg = \Weline\Framework\App\Env::get('db.master', []);

            return \is_array($cfg) ? (string)($cfg['prefix'] ?? 'w_') : 'w_';
        } catch (\Throwable) {
            return 'w_';
        }
    }

    /**
     * 本机主库完整配置（供协助方进程直接实例化；密码仅经 token 鉴权端点下发）。
     *
     * @return array<string,mixed>
     */
    private function localDbConfig(): array
    {
        try {
            $cfg = \Weline\Framework\App\Env::get('db.master', []);
        } catch (\Throwable) {
            $cfg = [];
        }
        $cfg = \is_array($cfg) ? $cfg : [];

        return [
            'type' => (string)($cfg['type'] ?? 'pgsql'),
            'host' => (string)($cfg['hostname'] ?? '127.0.0.1'),
            'port' => (int)($cfg['hostport'] ?? 5432),
            'name' => (string)($cfg['database'] ?? ''),
            'user' => (string)($cfg['username'] ?? ''),
            'password' => (string)($cfg['password'] ?? ''),
            'prefix' => (string)($cfg['prefix'] ?? 'w_'),
            'charset' => (string)($cfg['charset'] ?? 'utf8'),
            'collate' => (string)($cfg['collate'] ?? ''),
        ];
    }

    /** @return array<string,mixed> */
    private function decodeDbConfig(string $raw): array
    {
        $decoded = $raw !== '' ? \json_decode($raw, true) : [];

        return \is_array($decoded) ? $decoded : [];
    }
}
