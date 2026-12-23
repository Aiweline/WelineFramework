<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Server\Observer;

use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Server\Security\CrawlerIdentityVerifier;
use Weline\Server\Security\GlobalRateLimiter;
use Weline\Server\Security\RouteAuthorityGuard;
use Weline\Server\Security\WorkerPolicyKernel;
use Weline\Server\Service\Contract\MemoryStateFacadeInterface;
use Weline\Server\Service\MemoryStateFacade;

/**
 * 店面非法路由 → ban 阶梯观察者（2026-12-14 用户架构裁决）。
 *
 * 监听两个框架事件：
 *  - `Weline_Framework::storefront_route_invalid`：货币/语言前缀段被白名单拒绝（确定性攻击）；
 *  - `Weline_Framework::storefront_route_not_found`：路由器权威 404 结论（扫描面）。
 *
 * 计数/封禁/永久锁的决策见 {@see RouteAuthorityGuard} 与 {@see \Weline\Server\Security\RouteAuthorityLadder}。
 * 本观察者只负责：共享内存门面接线（同 WorkerPolicyKernel::boot 的既有模式）、
 * 客户端 UA 读取、规则缓存。
 */
final class StorefrontRouteInvalidObserver implements ObserverInterface
{
    /** 规则文件缓存秒数：攻击洪峰下避免每事件都拿文件锁。 */
    private const RULES_CACHE_SECONDS = 60;

    private static ?MemoryStateFacadeInterface $state = null;
    private static ?GlobalRateLimiter $limiter = null;
    private static ?CrawlerIdentityVerifier $crawlerVerifier = null;
    private static ?RouteAuthorityGuard $guard = null;
    private static int $guardLoadedAt = 0;

    public function execute(Event &$event): void
    {
        // 数组载荷按引用绑定：getData('') 取整个载荷袋（无嵌套 data 键）。
        $payload = $event->getData('');
        if (!\is_array($payload)) {
            return;
        }
        try {
            $this->guard()->handle($payload, (string)\Weline\Framework\Env\WelineEnv::server('HTTP_USER_AGENT', ''));
        } catch (\Throwable) {
            // 防护动作绝不影响请求处置本身。
        }
    }

    /**
     * Worker 生命周期钩子（如需在请求间重置静态缓存时使用）。
     */
    public static function resetRequestState(): void
    {
        self::$guard = null;
        self::$guardLoadedAt = 0;
    }

    private function guard(): RouteAuthorityGuard
    {
        $now = \time();
        if (self::$guard !== null && $now - self::$guardLoadedAt < self::RULES_CACHE_SECONDS) {
            return self::$guard;
        }
        if (self::$limiter === null) {
            $instance = (string)(\getenv('WLS_INSTANCE') ?: \getenv('WLS_INSTANCE_NAME') ?: 'default');
            // 复用 WorkerPolicyKernel 在 Worker 内已建立的共享内存门面：
            // 请求路径上不重复构造第二个门面（实测独立构造的实例在 Worker 内
            // 无法完成计数写入，而 kernel 的实例是权威可用的）。
            $state = null;
            try {
                $state = WorkerPolicyKernel::instance()->sharedState();
            } catch (\Throwable) {
                $state = null;
            }
            if ($state === null) {
                try {
                    $state = new MemoryStateFacade([
                        'consumer_code' => $instance . ':route_authority:' . (string)(\getmypid() ?: 0),
                        'pool_profile' => 'worker_policy',
                        'prefer_direct_connect' => true,
                        'fail_fast_on_unhealthy' => true,
                        'connect_timeout' => 0.02,
                        'timeout' => 0.02,
                        'acquire_timeout' => 0.005,
                        'pool_size' => 1,
                    ]);
                } catch (\Throwable) {
                    $state = null;
                }
            }
            self::$state = $state;
            self::$limiter = new GlobalRateLimiter($state, 1, $instance);
            // rDNS 结果按 IP/主机名缓存 24h（共享内存）：伪装爬虫洪峰下
            // 每请求一次 DNS 会变成 DNS 风暴；每 IP 每天最多两次查询。
            $reverse = static function (string $ip) use ($state): string {
                $key = 'ptr:' . $ip;
                try {
                    $cached = $state?->get('crawler_rdns', $key);
                } catch (\Throwable) {
                    $cached = null;
                }
                if ($cached !== null) {
                    return (string)$cached;
                }
                $ptr = @\gethostbyaddr($ip);
                $ptr = \is_string($ptr) && $ptr !== $ip ? $ptr : '';
                try {
                    $state?->set('crawler_rdns', $key, $ptr, 86400);
                } catch (\Throwable) {
                }
                return $ptr;
            };
            $forward = static function (string $host) use ($state): array {
                $key = 'a:' . $host;
                try {
                    $cached = $state?->get('crawler_rdns', $key);
                } catch (\Throwable) {
                    $cached = null;
                }
                if (\is_array($cached)) {
                    return $cached;
                }
                $ips = [];
                foreach (@\dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                    $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
                    if ($ip !== '') {
                        $ips[] = $ip;
                    }
                }
                try {
                    $state?->set('crawler_rdns', $key, $ips, 86400);
                } catch (\Throwable) {
                }
                return $ips;
            };
            self::$crawlerVerifier = new CrawlerIdentityVerifier($reverse, $forward);
        }
        self::$guard = RouteAuthorityGuard::fromRulesStore(
            self::$limiter,
            self::$state,
            self::$crawlerVerifier,
        );
        self::$guardLoadedAt = $now;

        return self::$guard;
    }
}
