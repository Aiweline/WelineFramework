<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

/**
 * 区域路由解析。
 *
 * 单一职责：给定 area_routes 配置数组，回答「区域的前缀是什么」「前缀属于哪个区域」
 * 「某个 URL 段是不是区域路由前缀」。纯数组依赖，不读取 Env，也不访问任何全局状态。
 */
final class AreaRoutes
{
    /**
     * 归一化区域路由前缀索引（小写前缀 => true），懒构建。
     *
     * @var array<string, true>|null
     */
    private ?array $prefixIndex = null;

    /** 前缀索引累计构建次数（跨实例，仅用于驻留统计）。 */
    private static int $indexBuilds = 0;

    /**
     * @param array<string, array{prefix?: string}> $routes 区域路由配置（area => ['prefix' => ...]）
     */
    public function __construct(private readonly array $routes)
    {
    }

    /**
     * 指定区域的路由前缀。
     *
     * @param string $area 区域名称：backend, rest_frontend, rest_backend
     */
    public function prefix(string $area): ?string
    {
        return $this->routes[$area]['prefix'] ?? null;
    }

    /**
     * 根据 URL 前缀判断对应的区域类型（精确匹配，区分大小写）。
     *
     * @param string $prefix URL 路径的第一段
     * @return string|null 匹配的区域名称，无匹配返回 null
     */
    public function areaByPrefix(string $prefix): ?string
    {
        foreach ($this->routes as $area => $config) {
            if (($config['prefix'] ?? '') === $prefix) {
                return $area;
            }
        }

        return null;
    }

    /**
     * 给定前缀是否为有效的区域路由前缀（精确匹配）。
     */
    public function isPrefix(string $prefix): bool
    {
        return $this->areaByPrefix($prefix) !== null;
    }

    /**
     * 判断 URL 路径段是否为区域路由前缀（大小写不敏感）。
     *
     * 用于避免将 /api/CNY/... 中的 api 识别为 ISO 4217 货币码 API，导致价格显示为「109.00 API」。
     */
    public function isPathSegment(string $segment): bool
    {
        $normalized = \strtolower(\trim($segment));
        if ($normalized === '') {
            return false;
        }

        if (isset($this->prefixIndex()[$normalized])) {
            return true;
        }

        // 前台 REST 常用语义前缀 api；即 area_routes 配置为 api123，裸 /api/ 也不应被当作货币码。
        if ($normalized === 'api' && $this->prefix('rest_frontend') !== null) {
            return true;
        }

        return false;
    }

    /**
     * 前台 Worker query-bin 路径（随 area_routes.rest_frontend.prefix 变化，如 /api123/framework/query-bin）。
     */
    public function frontendQueryBinPath(): string
    {
        $prefix = \trim((string)($this->prefix('rest_frontend') ?: 'api'), '/');
        $prefix = \strtolower($prefix !== '' ? $prefix : 'api');

        return '/' . $prefix . '/framework/query-bin';
    }

    /**
     * 区域路由前缀索引的驻留统计（优化对照用）。
     *
     * @return array{builds:int, size:int}
     */
    public function memoStats(): array
    {
        return [
            'builds' => self::$indexBuilds,
            'size' => $this->prefixIndex === null ? 0 : \count($this->prefixIndex),
        ];
    }

    /** 进程内前缀索引累计构建次数。 */
    public static function indexBuilds(): int
    {
        return self::$indexBuilds;
    }

    /**
     * @return array<string, true>
     */
    private function prefixIndex(): array
    {
        if ($this->prefixIndex !== null) {
            return $this->prefixIndex;
        }

        $index = [];
        foreach ($this->routes as $areaConfig) {
            $prefix = \strtolower(\trim((string)($areaConfig['prefix'] ?? '')));
            if ($prefix !== '') {
                $index[$prefix] = true;
            }
        }

        ++self::$indexBuilds;

        return $this->prefixIndex = $index;
    }
}
