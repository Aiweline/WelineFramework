<?php

declare(strict_types=1);

namespace Weline\MroParts\Service;

use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\MroParts\Model\Part;
use Weline\Websites\Api\Catalog\WebsiteCatalogInterface;

/**
 * MRO 公网路径 ↔ 模块内部路由映射（保留 OEM 原始大小写，实体参数显式回填）。
 */
final class MroRouteMap
{
    /**
     * @return array{0:string,1:array<string,string>}|null [internalRoute, params]
     */
    public static function resolve(string $rawPublicPath): ?array
    {
        $clean = MroUrl::stripLocaleAndCurrencyPrefix($rawPublicPath);
        $trimmed = trim($clean, '/');
        if ($trimmed === '') {
            return null;
        }
        $segments = explode('/', $trimmed);
        $root = strtolower($segments[0]);

        // 内部路由 key 必须与 generated/routers/frontend_pc.php 中生成的键逐字一致：
        // index 方法对应控制器根路径（不带 /index），其它方法为 控制器路径/方法名。
        switch ($root) {
            case 'parts':
                if (count($segments) === 1 && $segments[0] === 'parts') {
                    return ['weline_mroparts/frontend/part', []];
                }
                if (count($segments) === 2 && $segments[1] !== '') {
                    return ['weline_mroparts/frontend/part/view', ['oem' => rawurldecode($segments[1])]];
                }
                return null;

            case 'cross-reference':
                if (count($segments) === 1) {
                    return ['weline_mroparts/frontend/cross', []];
                }
                if (count($segments) === 2 && $segments[1] !== '') {
                    return ['weline_mroparts/frontend/cross/view', ['no' => rawurldecode($segments[1])]];
                }
                return null;

            case 'equipment':
                if (count($segments) === 1) {
                    return ['weline_mroparts/frontend/equipment', []];
                }
                if (count($segments) === 2 && $segments[1] !== '') {
                    return ['weline_mroparts/frontend/equipment/resolve', ['slug' => rawurldecode(strtolower($segments[1]))]];
                }
                if (count($segments) === 3 && $segments[2] !== '') {
                    return [
                        'weline_mroparts/frontend/equipment/system',
                        [
                            'slug' => rawurldecode(strtolower($segments[1])),
                            'system' => rawurldecode(strtolower($segments[2])),
                        ],
                    ];
                }
                return null;

            case 'custom':
                if (count($segments) === 1) {
                    return ['weline_mroparts/frontend/custom', ['slug' => '']];
                }
                if (count($segments) === 2 && $segments[1] !== '') {
                    return ['weline_mroparts/frontend/custom', ['slug' => rawurldecode(strtolower($segments[1]))]];
                }
                return null;

            case 'applications':
                if (count($segments) === 1) {
                    return ['weline_mroparts/frontend/application', []];
                }
                if (count($segments) === 2 && $segments[1] !== '') {
                    return ['weline_mroparts/frontend/application/view', ['slug' => rawurldecode(strtolower($segments[1]))]];
                }
                return null;

            case 'capabilities':
                return count($segments) === 1 ? ['weline_mroparts/frontend/capability', []] : null;

            case 'rfq':
                if (count($segments) === 1) {
                    return ['weline_mroparts/frontend/rfq', []];
                }
                if (count($segments) === 2 && strtolower($segments[1]) === 'submit') {
                    return ['weline_mroparts/frontend/rfq/submit', []];
                }
                return null;
        }

        return null;
    }

    /**
     * 从请求原始 URI 取保留大小写的公网路径（剥离货币/语言前缀）。
     */
    public static function rawPublicPathFromServer(): string
    {
        $candidates = [
            (string)WelineEnv::serverOrGlobal('WELINE_ORIGIN_REQUEST_URI', ''),
            (string)(\w_env('origin_request_uri', '') ?? ''),
            (string)WelineEnv::serverOrGlobal('REQUEST_URI', ''),
            (string)WelineEnv::serverOrGlobal('PATH_INFO', ''),
        ];
        foreach ($candidates as $candidate) {
            if ($candidate === '' || $candidate === '/') {
                continue;
            }
            $clean = MroUrl::stripLocaleAndCurrencyPrefix($candidate);
            if (MroUrl::isMroPublicPath($clean)
                || preg_match('#^/product/[^/]+/?$#i', $clean) === 1
            ) {
                return $clean;
            }
        }

        return '';
    }

    public static function resolveWebsiteId(): int
    {
        try {
            $id = (int)RequestContext::getWelineWebsiteId();
            if ($id > 0) {
                return $id;
            }
        } catch (\Throwable) {
        }
        try {
            $envId = (int)(\w_env('website_id', 0) ?? 0);
            if ($envId > 0) {
                return $envId;
            }
        } catch (\Throwable) {
        }
        try {
            $host = strtolower((string)(WelineEnv::serverOrGlobal('HTTP_HOST', '') ?: ''));
            $host = (string)preg_replace('/:\d+$/', '', $host);
            if ($host !== '') {
                /** @var WebsiteCatalogInterface $catalog */
                $catalog = ObjectManager::getInstance(WebsiteCatalogInterface::class);
                foreach ($catalog->all() as $w) {
                    $wHost = strtolower((string)(parse_url((string)$w->url, PHP_URL_HOST) ?: ''));
                    if ($wHost !== '' && $wHost === $host) {
                        return (int)$w->id;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return 0;
    }

    /**
     * 解析旧商城 /product/{id或slug} 是否对应某个 MRO 零件（用于 301 收口）。
     */
    public static function resolveLegacyProductRedirect(string $key): ?string
    {
        $websiteId = self::resolveWebsiteId();
        if ($websiteId <= 0) {
            return null;
        }
        try {
            $repo = ObjectManager::getInstance(PartRepository::class);
            $part = null;
            if (ctype_digit($key)) {
                $part = $repo->findByProductId($websiteId, (int)$key);
            }
            if ($part === null) {
                $part = $repo->findByOem($websiteId, $key);
            }

            return $part !== null ? MroUrl::partPath((string)$part['oem_no']) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
