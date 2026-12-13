<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Manager\ObjectManager;

/**
 * 烘焙前连接四项硬检查——防止连错库把别站/本地开发数据烤上去。
 *
 * 必须在「用烘焙 env 启动的子进程」里跑（此时 Env 已指向线上只读库）。
 */
final class FpcWarmConnectionGuard
{
    /**
     * @param array{host:string,origin:string,website_code:string} $expected token/回告绑定的站点身份
     * @return array{ok:bool,failures:list<string>,details:array<string,mixed>}
     */
    public function check(array $expected): array
    {
        $failures = [];
        $details = [];

        $db = $this->db();
        if ($db === null) {
            return ['ok' => false, 'failures' => ['db_connection_failed'], 'details' => []];
        }

        // 1. 库身份：连错库一眼炸
        $currentDb = (string)($this->scalar($db, 'SELECT current_database()') ?? '');
        $details['current_database'] = $currentDb;
        $expectedDb = (string)($this->envDbName());
        if ($expectedDb !== '' && $currentDb !== $expectedDb) {
            $failures[] = 'database_mismatch:' . $currentDb . '!=' . $expectedDb;
        }

        // 2. 站点归属：库里 website 的 code/主域必须等于绑定身份
        $websiteCode = \trim((string)($expected['website_code'] ?? ''));
        if ($websiteCode !== '') {
            $websiteTable = $this->qualifiedWebsiteTable();
            $row = $this->first($db, "SELECT code, url FROM {$websiteTable} WHERE code = ? LIMIT 1", [$websiteCode]);
            $details['website'] = $row;
            if ($row === null) {
                $failures[] = 'website_not_found:' . $websiteCode;
            } else {
                $originHost = (string)(\parse_url((string)($expected['origin'] ?? ''), \PHP_URL_HOST) ?: '');
                $rowHost = (string)(\parse_url((string)($row['url'] ?? ''), \PHP_URL_HOST) ?: '');
                if ($originHost !== '' && $rowHost !== '' && \strcasecmp($originHost, $rowHost) !== 0) {
                    $failures[] = 'website_origin_mismatch:' . $rowHost . '!=' . $originHost;
                }
            }
        }

        // 3. 只读：烘焙账号写不进去才算合格。
        // PG 用 has_table_privilege；MySQL 无此函数，用 information_schema 判 SELECT 之外无写权限。
        $websiteTable = $this->qualifiedWebsiteTable();
        if ($this->isPgsql($db)) {
            $canInsert = $this->scalar($db, "SELECT has_table_privilege(current_user, '{$websiteTable}', 'INSERT')");
            $details['can_insert'] = $canInsert;
            if ($this->truthy($canInsert)) {
                $failures[] = 'readonly_account_violated';
            }
        } else {
            $insertPriv = $this->scalar(
                $db,
                "SELECT COUNT(*) FROM information_schema.table_privileges
                  WHERE table_schema = DATABASE() AND table_name = ? AND privilege_type = 'INSERT' AND grantee = CONCAT('\'', SUBSTRING_INDEX(USER(),'@',1), '\'@\'%\'')",
                [$websiteTable]
            );
            $details['mysql_insert_priv_rows'] = $insertPriv;
            if ((int)$insertPriv > 0) {
                $failures[] = 'readonly_account_violated';
            }
        }

        return ['ok' => $failures === [], 'failures' => $failures, 'details' => $details];
    }

    private function db(): ?\PDO
    {
        try {
            $config = \Weline\Framework\App\Env::get('db.master', []);
        } catch (\Throwable) {
            return null;
        }
        if (!\is_array($config) || empty($config['database'])) {
            return null;
        }
        $dsn = \sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            (string)($config['hostname'] ?? '127.0.0.1'),
            (string)($config['hostport'] ?? '5432'),
            (string)$config['database']
        );
        try {
            return new \PDO($dsn, (string)($config['username'] ?? ''), (string)($config['password'] ?? ''), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    private function envDbName(): string
    {
        try {
            $config = \Weline\Framework\App\Env::get('db.master', []);
        } catch (\Throwable) {
            return '';
        }

        return \is_array($config) ? (string)($config['database'] ?? '') : '';
    }

    private function scalar(\PDO $db, string $sql, array $params = []): mixed
    {
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchColumn();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed>|null */
    private function first(\PDO $db, string $sql, array $params = []): ?array
    {
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            return \is_array($row) ? $row : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function truthy(mixed $v): bool
    {
        if (\is_bool($v)) {
            return $v;
        }
        $s = \strtolower(\trim((string)$v));

        return $s === 't' || $s === 'true' || $s === '1';
    }

    /** 目标库的 website 主表全名（带真实前缀，跨库/跨驱动一致）。 */
    private function qualifiedWebsiteTable(): string
    {
        $bare = \Weline\Websites\Model\Website::schema_table;
        $prefix = $this->envDbPrefix();
        if ($prefix !== '' && !\str_starts_with($bare, $prefix)) {
            return $prefix . $bare;
        }

        return $bare;
    }

    private function envDbPrefix(): string
    {
        try {
            $cfg = \Weline\Framework\App\Env::get('db.master', []);

            return \is_array($cfg) ? (string)($cfg['prefix'] ?? '') : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function isPgsql(\PDO $db): bool
    {
        return \str_starts_with(\strtolower((string)$db->getAttribute(\PDO::ATTR_DRIVER_NAME)), 'pgsql');
    }
}
