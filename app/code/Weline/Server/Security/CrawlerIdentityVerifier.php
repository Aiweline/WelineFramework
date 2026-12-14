<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Server\Security;

/**
 * 爬虫身份合法性检测（2026-12-14 用户架构裁决）。
 *
 * UA 自称爬虫只是「申请豁免」，豁免必须通过 rDNS 双向验证：
 *
 *  1. PTR 反解 IP → 主机名；
 *  2. 主机名必须落在严格域名白名单内（标签边界匹配，evilgooglebot.com ≠ googlebot.com）；
 *  3. 正解主机名 → A/AAAA，必须包含原 IP。
 *
 * 白名单刻意排除 googleusercontent.com 等云厂商默认 PTR：GCP/AWS 客户机的
 * 反向域名任何人花几美元就能开出（2026-12-14 实测 34.22.237.205 →
 * bc.googleusercontent.com 双向匹配但绝非 Googlebot）。
 *
 * DNS 解析通过构造器注入，测试与调用方可替换为缓存实现；默认使用阻塞解析器
 * （gethostbyaddr / dns_get_record）。调用方必须自行缓存结果（建议按 IP 24h），
 * 本类不做缓存。
 */
final class CrawlerIdentityVerifier
{
    /** UA 中出现即视为「自称爬虫」，进入合法性验证。 */
    private const UA_CLAIM_PATTERN = '/bot|crawler|spider|slurp|baiduspider|yandex|sogou|duckduckbot/i';

    /** 严格白名单：真实搜索引擎爬虫的可反解域名（含前导点，按标签边界匹配）。 */
    public const DEFAULT_WHITELIST_DOMAINS = [
        '.googlebot.com',
        '.google.com',
        '.search.msn.com',
        '.bing.com',
        '.search.yahoo.com',
        '.yandex.com',
        '.yandex.ru',
        '.baidu.com',
        '.sogou.com',
        '.duckduckgo.com',
        '.applebot.apple.com',
    ];

    /** @var callable(string): string */
    private $reverseResolver;
    /** @var callable(string): list<string> */
    private $forwardResolver;
    /** @var list<string> */
    private array $whitelistDomains;

    /**
     * @param callable(string): string|null       $reverseResolver PTR 反解；无记录返回 ''
     * @param callable(string): list<string>|null $forwardResolver 主机名正解；失败返回 []
     * @param list<string>|null                  $whitelistDomains 覆盖默认白名单（小写、含前导点）
     */
    public function __construct(
        ?callable $reverseResolver = null,
        ?callable $forwardResolver = null,
        ?array $whitelistDomains = null,
    ) {
        $this->reverseResolver = $reverseResolver ?? static function (string $ip): string {
            $host = @\gethostbyaddr($ip);
            return \is_string($host) && $host !== $ip ? $host : '';
        };
        $this->forwardResolver = $forwardResolver ?? static function (string $host): array {
            $records = @\dns_get_record($host, DNS_A | DNS_AAAA);
            $ips = [];
            foreach (\is_array($records) ? $records : [] as $record) {
                $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
            return $ips;
        };
        $this->whitelistDomains = $whitelistDomains !== null
            ? $whitelistDomains
            : self::DEFAULT_WHITELIST_DOMAINS;
    }

    /**
     * UA 是否自称爬虫（便宜的预筛，不做 DNS）。
     */
    public static function claimsCrawler(string $userAgent): bool
    {
        return $userAgent !== '' && \preg_match(self::UA_CLAIM_PATTERN, $userAgent) === 1;
    }

    /**
     * 是否通过 rDNS 双向验证的正规爬虫（真实豁免判定）。
     */
    public function isVerifiedCrawler(string $ip, string $userAgent): bool
    {
        $ip = \trim($ip);
        if ($ip === '' || !self::claimsCrawler($userAgent)) {
            return false;
        }
        $ptr = \strtolower(\rtrim(\trim((string)($this->reverseResolver)($ip)), '.'));
        if ($ptr === '' || !$this->matchesWhitelist($ptr)) {
            return false;
        }
        $forward = (array)($this->forwardResolver)($ptr);
        foreach ($forward as $resolved) {
            if (\trim((string)$resolved) === $ip) {
                return true;
            }
        }
        return false;
    }

    private function matchesWhitelist(string $host): bool
    {
        foreach ($this->whitelistDomains as $suffix) {
            $suffix = \strtolower(\rtrim(\trim((string)$suffix), '.'));
            if ($suffix === '') {
                continue;
            }
            if (!\str_starts_with($suffix, '.')) {
                $suffix = '.' . $suffix;
            }
            // 标签边界：host 以 .suffix 结尾（.googlebot.com 只匹配 a.googlebot.com，不匹配 evilgooglebot.com）
            if ($host === \ltrim($suffix, '.') || \str_ends_with($host, $suffix)) {
                return true;
            }
        }
        return false;
    }
}
