<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\FpcWarm\Model\FpcWarmAssist;
use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;

/**
 * 本机 origin 数据直读（自协助专用）。
 *
 * 自协助 = 协助目标就是本机这个站点（无 ssh 远端、sync_url 走回环）：协助方与 origin
 * 是同一个实例，warmed 清单与发布身份都能从本站磁盘/数据库直接读，不必绕回环 HTTP。
 *
 * 为什么必须直读：回环 HTTP 在机器繁忙时会被 WLS 准入 shed 成 503，
 * 巡检于是每轮都停在 inventory_fail:warmed_list_unavailable / status_http:503，
 * TTL 到期与版本漂移都触发不了协助——「一直跑」变成了「一直空转」。
 *
 * 数据口径与 {@see \Weline\FpcWarm\Controller\SyncActions} 的 warmed / status 动作一致，
 * 由本类提供唯一实现，避免「本地直读」与「HTTP 端点」两套口径漂移。
 */
final class FpcWarmLocalOriginSource
{
    private readonly string $bp;

    public function __construct(?string $bp = null)
    {
        $this->bp = \rtrim($bp ?? (string)\BP, '\\/');
    }

    /**
     * 协助行是否属于「本机自协助」。
     *
     * @param array<string,mixed> $row
     */
    public static function rowAllowsLocalRead(array $row): bool
    {
        if (!(bool)Env::get('fpc_warm.allow_self_assist_local_db', true)) {
            return false;
        }

        return FpcWarmReplicationService::selfAssistRowAllowsLocalDb($row);
    }

    public static function modelAllowsLocalRead(FpcWarmAssist $assist): bool
    {
        return self::rowAllowsLocalRead((array)$assist->getData());
    }

    /**
     * 本机已预热 URL 并集 + warmed_at 时间（跨 assist 的 warmed-*.jsonl 并集）。
     *
     * @return array{urls:list<string>,times:array<string,string>}
     */
    public function warmed(string $websiteCode = ''): array
    {
        $urls = [];
        foreach ((array)\glob($this->bp . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm' . \DIRECTORY_SEPARATOR . 'warmed-*.jsonl') as $file) {
            $fh = @\fopen((string)$file, 'rb');
            if ($fh === false) {
                continue;
            }
            while (($line = \fgets($fh)) !== false) {
                $line = \trim($line);
                if ($line !== '') {
                    $urls[$line] = true;
                }
            }
            \fclose($fh);
        }

        $times = [];
        try {
            $websiteId = $this->websiteIdByCode($websiteCode);
            if ($websiteId >= 0) {
                foreach ($this->sitemapRows($websiteId) as $r) {
                    $url = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_URL] ?? '');
                    if ($url === '') {
                        continue;
                    }
                    $meta = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_METADATA] ?? '');
                    $decoded = $meta !== '' ? \json_decode($meta, true) : [];
                    $warmedAt = \is_array($decoded) ? (string)($decoded['fpc_warm']['warmed_at'] ?? '') : '';
                    if ($warmedAt !== '') {
                        $times[$url] = $warmedAt;
                    }
                }
            }
        } catch (\Throwable) {
            $times = [];
        }

        return ['urls' => \array_keys($urls), 'times' => $times];
    }

    /**
     * 本机发布身份（与 SyncActions::doStatus 同源）。
     *
     * @return array{code_commit:string,theme_build_id:string,theme_epochs:array<string,mixed>}
     */
    public function identity(): array
    {
        $commit = '';
        try {
            $commit = (string)ObjectManager::getInstance(\Weline\Deploy\Service\DeployGitMetadataService::class)->getShortCommit();
        } catch (\Throwable) {
            $commit = '';
        }
        $themeBuild = '';
        try {
            $themeBuild = (string)\Weline\Framework\Deploy\StaticBuildId::current();
        } catch (\Throwable) {
            $themeBuild = '';
        }
        $epochs = [];
        try {
            $epochs = (array)FpcWarmThemeEpochSnapshot::current();
        } catch (\Throwable) {
            $epochs = [];
        }

        return ['code_commit' => $commit, 'theme_build_id' => $themeBuild, 'theme_epochs' => $epochs];
    }

    /**
     * 本机 origin 的完整状态契约（与 SyncActions::doStatus 同源）：
     * 发布身份 + 静态构建契约 + 系统环境标记。烘焙侧据此对齐 origin 的静态代次。
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        $flat = false;
        $rand = false;
        $systemEnv = 'prod';
        $systemDeploy = 'prod';
        try {
            $flat = (bool)Env::dev('static_flat_urls', false);
            $rand = (bool)Env::dev('static_rand_version', false);
            $systemEnv = \trim((string)Env::system('env', 'prod')) ?: 'prod';
            $systemDeploy = \trim((string)Env::system('deploy', 'prod')) ?: 'prod';
        } catch (\Throwable) {
            // 保持默认值：契约缺失时由上层判 false，不在这里伪造。
        }

        return $this->identity() + [
            'static_flat_urls' => $flat,
            'static_rand_version' => $rand,
            'system_env' => $systemEnv,
            'system_deploy' => $systemDeploy,
        ];
    }

    /**
     * 站点在线 sitemap 的 loc 清单（与 SyncActions::doLocs 同源）。
     *
     * 自协助时巡检必须拿到 ttls：过期/即将过期的判定靠「warmed_at + 路由 TTL」，
     * 回环 HTTP 拿不到 locs 时只回退裸清单会把 TTL 全丢 → expired/expiring_soon 恒 0，
     * 于是「TTL 到期自动协助」永远不触发。
     *
     * @return array{ok:bool,reason?:string,locs:list<string>,default_lang:string,ttls:array<string,int>,categories:array<string,string>}
     */
    public function locs(string $websiteCode, bool $withTtl = false, bool $withCategories = false): array
    {
        $empty = ['locs' => [], 'default_lang' => '', 'ttls' => [], 'categories' => []];
        $websiteId = $this->websiteIdByCode($websiteCode);
        if ($websiteId < 0) {
            return ['ok' => false, 'reason' => 'website_not_found:' . $websiteCode] + $empty;
        }
        try {
            /** @var \Weline\Seo\Api\Sitemap\SitemapBakeSource $source */
            $source = ObjectManager::getInstance(\Weline\Seo\Api\Sitemap\SitemapBakeSource::class);
            $locs = \array_values(\array_map('strval', (array)$source->listActiveLocs($websiteId)));
        } catch (\Throwable) {
            return ['ok' => false, 'reason' => 'sitemap_query_failed'] + $empty;
        }

        $defaultLang = '';
        try {
            $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class);
            $row = $website->reset()
                ->where(\Weline\Websites\Model\Website::schema_fields_CODE, $websiteCode)
                ->limit(1)
                ->select()
                ->fetchArray();
            $defaultLang = (string)($row[0][\Weline\Websites\Model\Website::schema_fields_DEFAULT_LANGUAGE] ?? '');
        } catch (\Throwable) {
            $defaultLang = '';
        }

        return [
            'ok' => true,
            'website_id' => $websiteId,
            'locs' => $locs,
            'default_lang' => $defaultLang,
            'ttls' => $withTtl ? $this->resolveTtls($locs, $websiteId) : [],
            'categories' => $withCategories ? $this->categoryMapByUrl($websiteId) : [],
        ];
    }

    /**
     * 每条 URL 的 FPC TTL（0/缺省 = 路由未声明 TTL，走世代逻辑）。
     *
     * @param list<string> $locs
     * @return array<string,int> path => ttl
     */
    private function resolveTtls(array $locs, int $websiteId): array
    {
        $ttls = [];
        try {
            $scope = \Weline\Framework\Runtime\ScopeIdentity::websiteById($websiteId);
            /** @var \Weline\Framework\Controller\Extra\ExtraPolicyResolver $resolver */
            $resolver = ObjectManager::getInstance(\Weline\Framework\Controller\Extra\ExtraPolicyResolver::class);
            // 按路径前缀（前 3 段）记忆化：几千条 URL 通常只对应几十~几百个路由形态。
            // 另设 5 秒预算：超时未解析的 URL 不带 TTL，落到世代逻辑（保守、正确）。
            $memo = [];
            $deadline = \microtime(true) + 5.0;
            foreach ($locs as $u) {
                if (\microtime(true) > $deadline) {
                    break;
                }
                $path = (string)(\parse_url($u, \PHP_URL_PATH) ?: '/');
                $segments = \array_values(\array_filter(\explode('/', \trim($path, '/')), static fn (string $s): bool => $s !== ''));
                $memoKey = \implode('/', \array_slice($segments, 0, 3));
                if (!\array_key_exists($memoKey, $memo)) {
                    $policy = $resolver->resolveFpcForPath($path, $scope);
                    $memo[$memoKey] = \is_array($policy)
                        ? (int)($policy['ttl'] ?? ($policy['attributes']['ttl'] ?? 0))
                        : 0;
                }
                $ttl = (int)$memo[$memoKey];
                if ($ttl > 0) {
                    $ttls[$path] = $ttl;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $ttls;
    }

    /** @return array<string,string> URL => 分类键（entity_type 优先，否则 module） */
    private function categoryMapByUrl(int $websiteId): array
    {
        $map = [];
        foreach ($this->sitemapRows($websiteId) as $r) {
            $url = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_URL] ?? '');
            if ($url === '') {
                continue;
            }
            $entity = \strtolower(\trim((string)($r['entity_type'] ?? '')));
            $module = \strtolower(\trim((string)($r['module'] ?? '')));
            $key = $entity !== '' ? $entity : $module;
            if ($key !== '') {
                $map[$url] = $key;
            }
        }

        return $map;
    }

    private function websiteIdByCode(string $code): int
    {
        $code = \trim($code);
        if ($code === '') {
            return -1;
        }
        try {
            $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class);
            $row = $website->reset()
                ->where(\Weline\Websites\Model\Website::schema_fields_CODE, $code)
                ->limit(1)
                ->select()
                ->fetchArray();

            return (int)($row[0][\Weline\Websites\Model\Website::schema_fields_ID] ?? -1);
        } catch (\Throwable) {
            return -1;
        }
    }

    /** @return list<array<string,mixed>> */
    private function sitemapRows(int $websiteId): array
    {
        try {
            /** @var \Weline\Seo\Model\SitemapUrl $model */
            $model = ObjectManager::getInstance(\Weline\Seo\Model\SitemapUrl::class);

            return (array)$model->reset()
                ->where(\Weline\Seo\Model\SitemapUrl::schema_fields_WEBSITE_ID, $websiteId)
                ->where(\Weline\Seo\Model\SitemapUrl::schema_fields_STATUS, 1)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return [];
        }
    }
}
