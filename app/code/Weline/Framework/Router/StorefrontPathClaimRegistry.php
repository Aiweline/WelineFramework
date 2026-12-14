<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Router;

use Weline\Framework\App\Env;
use Weline\Framework\Compilation\CompiledPhpRegistry;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Router\Contract\StorefrontPathClaimInterface;

/**
 * 店面路径认领登记表（2026-12-14 用户架构裁决补充）。
 *
 * 预先拦截（{@see \Weline\Framework\App} 的非法前缀门禁）在拒绝一个形似
 * 货币/语言的段之前必须先问「这个段是否被真实路径体系认领」：认领则放行给
 * 路由器裁决，否则 /FAQ（重写页）、/en_US（自定义路由）这类真实路径会被误杀。
 *
 * 认领源三层，任一命中即认领：
 *  1. 静态路由表首段（generated/routers/frontend*.php，编译注册表）；
 *  2. Router.php 声明（{@see StorefrontPathClaimInterface}，
 *     从 process_uri_before 观察者注册表收集）；
 *  3. URL 重写表首段集合（按 website，缓存于既有 url_rewrite 池）。
 *
 * 每源每进程只解析一次（memo）；单源失败只视为该源未认领，不影响其它源。
 */
final class StorefrontPathClaimRegistry
{
    private const REWRITE_CACHE_TTL = 600;

    /** @var \Closure(): array<string,true> */
    private \Closure $staticSegmentsProvider;
    /** @var \Closure(): array{segments: list<string>, patterns: list<string>} */
    private \Closure $declaredClaimsProvider;
    /** @var \Closure(): array<string,true> */
    private \Closure $rewriteSegmentsProvider;

    /** @var array<string,true>|null */
    private ?array $staticSegments = null;
    /** @var array{segments: list<string>, patterns: list<string>}|null */
    private ?array $declaredClaims = null;
    /** @var array<string,true>|null */
    private ?array $rewriteSegments = null;
    private ?int $rewriteSegmentsAt = null;

    /**
     * @param (\Closure(): array<string,true>)|null $staticSegmentsProvider
     * @param (\Closure(): array{segments: list<string>, patterns: list<string>})|null $declaredClaimsProvider
     * @param (\Closure(): array<string,true>)|null $rewriteSegmentsProvider
     */
    public function __construct(
        ?\Closure $staticSegmentsProvider = null,
        ?\Closure $declaredClaimsProvider = null,
        ?\Closure $rewriteSegmentsProvider = null,
    ) {
        $this->staticSegmentsProvider = $staticSegmentsProvider ?? self::defaultStaticSegments(...);
        $this->declaredClaimsProvider = $declaredClaimsProvider ?? self::defaultDeclaredClaims(...);
        $this->rewriteSegmentsProvider = $rewriteSegmentsProvider ?? self::defaultRewriteSegments(...);
    }

    /**
     * 该路径段是否被认领（认领 = 预先拦截放行，交路由器裁决）。
     */
    public function claims(string $segment): bool
    {
        $segment = \trim($segment);
        if ($segment === '') {
            return false;
        }
        if (isset($this->staticSegments()[$segment])) {
            return true;
        }
        $declared = $this->declaredClaims();
        if (\in_array($segment, $declared['segments'], true)) {
            return true;
        }
        foreach ($declared['patterns'] as $pattern) {
            if (!\is_string($pattern) || $pattern === '') {
                continue;
            }
            if (@\preg_match($pattern, $segment) === 1) {
                return true;
            }
        }

        return isset($this->rewriteSegments()[$segment]);
    }

    /** @return array<string,true> */
    private function staticSegments(): array
    {
        if ($this->staticSegments === null) {
            try {
                $this->staticSegments = ($this->staticSegmentsProvider)();
            } catch (\Throwable) {
                $this->staticSegments = [];
            }
        }

        return $this->staticSegments;
    }

    /** @return array{segments: list<string>, patterns: list<string>} */
    private function declaredClaims(): array
    {
        if ($this->declaredClaims === null) {
            try {
                $claims = ($this->declaredClaimsProvider)();
            } catch (\Throwable) {
                $claims = [];
            }
            $this->declaredClaims = [
                'segments' => \array_values(\array_map('strval', (array)($claims['segments'] ?? []))),
                'patterns' => \array_values(\array_map('strval', (array)($claims['patterns'] ?? []))),
            ];
        }

        return $this->declaredClaims;
    }

    /** @return array<string,true> */
    private function rewriteSegments(): array
    {
        // 重写表是运行时可变的：memo 只保留 REWRITE_CACHE_TTL 秒，
        // 之后重新走 url_rewrite 池（池内有变更失效）。
        $now = \time();
        if ($this->rewriteSegments !== null
            && $this->rewriteSegmentsAt !== null
            && $now - $this->rewriteSegmentsAt < self::REWRITE_CACHE_TTL
        ) {
            return $this->rewriteSegments;
        }
        try {
            $this->rewriteSegments = ($this->rewriteSegmentsProvider)();
        } catch (\Throwable) {
            $this->rewriteSegments = [];
        }
        $this->rewriteSegmentsAt = $now;

        return $this->rewriteSegments;
    }

    /**
     * 静态路由表首段：前台注册表全部路由键的第一段。
     *
     * @return array<string,true>
     */
    public static function defaultStaticSegments(): array
    {
        $segments = [];
        $files = Env::router_files_PATH ?? [];
        foreach (\is_array($files) ? $files : [] as $file) {
            $file = (string)$file;
            if ($file === '' || !\str_contains(\basename($file), 'frontend') || !\is_file($file)) {
                continue;
            }
            try {
                $routes = CompiledPhpRegistry::load($file);
            } catch (\Throwable) {
                continue;
            }
            foreach (\array_keys(\is_array($routes) ? $routes : []) as $key) {
                $first = (string)(\explode('/', \trim((string)$key, '/'))[0] ?? '');
                if ($first !== '') {
                    $segments[$first] = true;
                }
            }
        }

        return $segments;
    }

    /**
     * Router.php 声明：process_uri_before 观察者中实现了认领接口的类。
     *
     * @return array{segments: list<string>, patterns: list<string>}
     */
    public static function defaultDeclaredClaims(): array
    {
        $segments = [];
        $patterns = [];
        try {
            $observers = ObjectManager::getInstance(\Weline\Framework\Event\EventsManager::class)
                ->getEventObservers('Weline_Framework_Router::process_uri_before');
        } catch (\Throwable) {
            return ['segments' => [], 'patterns' => []];
        }
        $seen = [];
        foreach ((array)$observers as $observer) {
            $instance = \is_array($observer)
                ? (string)($observer['instance'] ?? '')
                : (string)(\is_object($observer) ? ($observer->instance ?? '') : '');
            if ($instance === '' || isset($seen[$instance])) {
                continue;
            }
            $seen[$instance] = true;
            if (!\class_exists($instance) || !\is_subclass_of($instance, StorefrontPathClaimInterface::class)) {
                continue;
            }
            try {
                $claims = $instance::storefrontPathClaims();
            } catch (\Throwable) {
                continue;
            }
            foreach ((array)($claims['segments'] ?? []) as $segment) {
                $segment = (string)$segment;
                if ($segment !== '') {
                    $segments[$segment] = true;
                }
            }
            foreach ((array)($claims['patterns'] ?? []) as $pattern) {
                $pattern = (string)$pattern;
                if ($pattern !== '') {
                    $patterns[$pattern] = true;
                }
            }
        }

        return ['segments' => \array_keys($segments), 'patterns' => \array_keys($patterns)];
    }

    /**
     * 重写表首段集合：全部重写路径的第一段，缓存于 url_rewrite 池。
     *
     * 刻意不按 website 过滤：同一库承载多站，且门禁运行在请求极早期，
     * 当前站点 id 未必已就位。认领是放行性语义——多认领只是少一次
     * 提前 404（路由 404 信号仍会兜住），漏认领才会误杀真实页面。
     *
     * @return array<string,true>
     */
    public static function defaultRewriteSegments(): array
    {
        $rewriteClass = 'Weline\UrlManager\Model\UrlRewrite';
        if (!\class_exists($rewriteClass)) {
            return [];
        }
        $cacheKey = 'path_claim_first_segments_all';
        try {
            $cache = \w_cache('url_rewrite');
            $cached = $cache->get($cacheKey);
            if (\is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable) {
            $cache = null;
        }

        $segments = [];
        try {
            /** @var \Weline\Framework\Database\AbstractModel $model */
            $model = ObjectManager::getInstance($rewriteClass);
            // 重写表可达数万行，远超无界 SELECT 阈值：走官方流式迭代。
            $query = (clone $model)->reset()->clearQuery()
                ->fields($rewriteClass::schema_fields_REWRITE)
                ->select();
            foreach ($query->fetchIterator() as $row) {
                $rewrite = \trim((string)($row[$rewriteClass::schema_fields_REWRITE] ?? ''), '/');
                if ($rewrite === '') {
                    continue;
                }
                $first = (string)(\explode('/', $rewrite)[0] ?? '');
                if ($first !== '') {
                    $segments[$first] = true;
                }
            }
        } catch (\Throwable) {
            return [];
        }
        if ($cache !== null) {
            try {
                $cache->set($cacheKey, $segments, self::REWRITE_CACHE_TTL);
            } catch (\Throwable) {
            }
        }

        return $segments;
    }
}
