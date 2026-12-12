<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

use Weline\Framework\Cache\Contract\CacheStatusProviderInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RuntimeProviderResolver;

/**
 * 缓存开关状态合并（DB 覆盖 env）。
 *
 * 单一职责：只负责 env 缓存开关与 DB 开关的合并，带 reset()。
 * Env::getConfig('cache') / getData('cache/status/*') 保留为门面调用。
 */
final class CacheStatus
{
    /** 合并 DB 后的 cache 配置缓存，进程/请求内只合并一次；setConfig('cache')/reload 时 reset。 */
    private static ?array $merged = null;

    private static bool $merging = false;

    public static function reset(): void
    {
        self::$merged = null;
    }

    /** 当前已合并的 cache 配置（未合并时为 null）。 */
    public static function mergedStatus(): ?array
    {
        return self::$merged;
    }

    /** @param array<string,mixed> $cacheConfig */
    public static function merged(array $cacheConfig): array
    {
        if (self::$merged !== null) {
            return self::$merged;
        }

        return self::$merged = self::mergeFromDb($cacheConfig);
    }

    /**
     * 从数据库合并缓存开关状态（后台 admin/system/cache 配置为准）。
     * 仅当 CacheManager 模块存在且表可读时合并，避免强依赖。
     *
     * @param array<string,mixed> $cacheConfig 当前 cache 配置（来自 env.php）
     * @return array<string,mixed> 合并后的 cache 配置，status 以 DB 为准
     */
    private static function mergeFromDb(array $cacheConfig): array
    {
        if (self::$merging) {
            return $cacheConfig;
        }
        self::$merging = true;
        try {
            $provider = self::provider();
            $databaseStatus = $provider?->all() ?? [];
            if ($databaseStatus === []) {
                return $cacheConfig;
            }
            $cacheConfig['status'] = \array_replace($cacheConfig['status'] ?? [], $databaseStatus);
        } catch (\Throwable $e) {
            // 表不存在或未安装时忽略，继续使用 env 配置
        } finally {
            self::$merging = false;
        }

        return $cacheConfig;
    }

    /**
     * 从数据库读取单个 identity 的缓存开关状态。
     *
     * @return int|null 1 启用 0 禁用，不存在或未安装时返回 null
     */
    public static function statusByIdentity(string $identity): ?int
    {
        try {
            return self::provider()?->get($identity);
        } catch (\Throwable $e) {
            // 表不存在或未安装时忽略
        }

        return null;
    }

    private static function provider(): ?CacheStatusProviderInterface
    {
        $provider = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(CacheStatusProviderInterface::class);

        return $provider instanceof CacheStatusProviderInterface ? $provider : null;
    }
}
