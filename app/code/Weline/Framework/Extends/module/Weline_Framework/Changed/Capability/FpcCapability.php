<?php

declare(strict_types=1);

namespace Weline\Framework\Extends\Module\Weline_Framework\Changed\Capability;

use Weline\Framework\Event\Changed\ChangedCapabilityInterface;
use Weline\Framework\Event\Changed\InvalidationEffect;
use Weline\Framework\Event\ResourceChange\ResourceChange;
use Weline\Framework\Http\Fpc\FpcStoreAdapterRegistry;
use Weline\Framework\Manager\ObjectManager;

/**
 * FPC 失效：仅经活跃 FpcStoreAdapter，不直捅 CacheManager。
 */
final class FpcCapability implements ChangedCapabilityInterface
{
    public function code(): string
    {
        return 'fpc';
    }

    public function description(): string
    {
        return 'Full Page Cache 失效（urls / all）';
    }

    public function supportedEffects(): array
    {
        return [
            InvalidationEffect::CODE_PURGE_FPC_URLS,
            InvalidationEffect::CODE_PURGE_FPC_ALL,
        ];
    }

    public function execute(InvalidationEffect $effect, ResourceChange $change): void
    {
        /** @var FpcStoreAdapterRegistry $registry */
        $registry = ObjectManager::getInstance(FpcStoreAdapterRegistry::class);
        $adapter = $registry->active();
        if ($adapter === null) {
            return;
        }
        if ($effect->code === InvalidationEffect::CODE_PURGE_FPC_ALL) {
            $adapter->purgeAll((string)($effect->payload['reason'] ?? $change->resourceType()));

            return;
        }
        if ($effect->code !== InvalidationEffect::CODE_PURGE_FPC_URLS) {
            return;
        }
        $slugs = \is_array($effect->payload['slugs'] ?? null) ? $effect->payload['slugs'] : [];
        if ($slugs === []) {
            $impact = $change->toArray()['impact'] ?? [];
            $slugs = \is_array($impact['slugs'] ?? null) ? $impact['slugs'] : [];
        }
        $slugs = \array_values(\array_filter(\array_map(
            static fn(mixed $s): string => \ltrim(\trim((string)$s), '/'),
            $slugs,
        ), static fn(string $s): bool => $s !== ''));
        $urls = \is_array($effect->payload['urls'] ?? null) ? $effect->payload['urls'] : [];
        $urls = \array_map('strval', $urls);
        $websiteHosts = $change->hasWebsiteContext()
            ? self::hostsForWebsite((int)$change->websiteId())
            : [];
        if ($slugs !== []) {
            // URL 主机可能只是本机/预览入口；站点自身的全部域名必须一起清。
            $hosts = self::hostsFromUrls($urls);
            if ($websiteHosts !== []) {
                $hosts = \array_values(\array_unique(\array_merge($hosts, $websiteHosts)));
            }
            if ($hosts !== []) {
                $adapter->purgeSlugs($hosts, $slugs);
            }
        }
        if ($urls === []) {
            return;
        }
        // D20：FPC 键按 host 分区（generated/html/<gen>/<host>/…），而绝对 URL 的
        // loc 只携带 canonical 身份域。站点绑定域（w_weline_websites_website_domain）
        // 是同一店面的合法入口，各自独立成键——只清 canonical 等于绑定域入口的冷盘
        // durable 条目永不到期（实测 2026-12-14 fcdc：后台改价后 www 域分钟级生效，
        // 绑定域 wl.fcdcmotor.com 持续产出改前价格）。与 slugs 分支同口径：
        // 凡 host 属于本站绑定域集的绝对 URL，按全集展开主机变体一起清。
        if ($websiteHosts !== []) {
            $urls = self::expandBoundHostVariants($urls, $websiteHosts);
        }
        $adapter->purgeUrls($urls);
    }

    /**
     * 绝对 URL 的 host 属于站点绑定域集时，展开为全绑定主机变体（保留 scheme/path/query）。
     * host 不在集合内的 URL（跨站 loc、外链误投）原样保留——跨站覆盖由 matrix_ready
     * 预展开承担，Capability 不做反向归属猜测。
     *
     * @param list<string> $urls
     * @param list<string> $websiteHosts
     * @return list<string>
     */
    private static function expandBoundHostVariants(array $urls, array $websiteHosts): array
    {
        $websiteHosts = \array_values(\array_unique(\array_filter(\array_map(
            static fn(mixed $h): string => \strtolower(\trim((string)$h)),
            $websiteHosts,
        ), static fn(string $h): bool => $h !== '')));
        if ($websiteHosts === []) {
            return $urls;
        }
        $out = [];
        foreach ($urls as $url) {
            $url = \trim((string)$url);
            $out[$url] = $url;
            if (\preg_match('#^https?://#i', $url) !== 1) {
                continue;
            }
            $parts = \parse_url($url);
            if (!\is_array($parts)) {
                continue;
            }
            $host = \strtolower((string)($parts['host'] ?? ''));
            if ($host === '') {
                continue;
            }
            $port = isset($parts['port']) ? (int)$parts['port'] : 0;
            $scheme = \strtolower((string)($parts['scheme'] ?? ''));
            if ($port > 0) {
                $defaultPort = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0);
                if ($defaultPort === 0 || $port !== $defaultPort) {
                    $host .= ':' . $port;
                }
            }
            if (!\in_array($host, $websiteHosts, true)) {
                continue;
            }
            $path = (string)($parts['path'] ?? '/');
            $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
            $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';
            foreach ($websiteHosts as $alt) {
                if ($alt === $host) {
                    continue;
                }
                $variant = $scheme . '://' . $alt . $path . $query . $fragment;
                $out[$variant] = $variant;
            }
        }

        return \array_values($out);
    }

    /**
     * @param list<string> $urls
     * @return list<string>
     */
    private static function hostsFromUrls(array $urls): array
    {
        $hosts = [];
        foreach ($urls as $url) {
            $url = \trim((string)$url);
            if ($url === '' || \preg_match('#^https?://#i', $url) !== 1) {
                continue;
            }
            $parts = \parse_url($url);
            if (!\is_array($parts)) {
                continue;
            }
            $host = \strtolower((string)($parts['host'] ?? ''));
            if ($host === '') {
                continue;
            }
            $port = isset($parts['port']) ? (int)$parts['port'] : 0;
            $scheme = \strtolower((string)($parts['scheme'] ?? ''));
            if ($port > 0) {
                $defaultPort = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0);
                if ($defaultPort === 0 || $port !== $defaultPort) {
                    $host .= ':' . $port;
                }
            }
            $hosts[$host] = $host;
        }

        return \array_values($hosts);
    }

    /**
     * 该站点的全部店面主机：站点绑定域名 + 站点 URL 主机（只取本站，不混入其它站点）。
     *
     * @return list<string>
     */
    private static function hostsForWebsite(int $websiteId): array
    {
        if ($websiteId < 0 || !\function_exists('w_query')) {
            return [];
        }
        $candidates = [];
        $domains = \w_query('websites', 'getWebsiteDomains', ['website_id' => $websiteId]);
        foreach (\is_array($domains) ? $domains : [] as $row) {
            if (\is_array($row) && (int)($row['website_id'] ?? -1) === $websiteId) {
                $candidates[] = (string)($row['domain'] ?? '');
            }
        }
        $website = \w_query('websites', 'getWebsiteById', ['website_id' => $websiteId, 'force_reload' => false]);
        if (\is_array($website)) {
            $candidates[] = self::hostsFromUrls([(string)($website['url'] ?? '')])[0] ?? '';
        }
        $hosts = [];
        foreach ($candidates as $host) {
            $host = \strtolower(\trim($host));
            if ($host !== '' && \preg_match('/^[a-z0-9._:-]+$/Di', $host) === 1) {
                $hosts[$host] = $host;
            }
        }

        return \array_values($hosts);
    }
}
