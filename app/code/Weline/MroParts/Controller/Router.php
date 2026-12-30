<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller;

use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Router\RouterInterface;
use Weline\Framework\View\ModulePublicRouteInterface;
use Weline\MroParts\Service\MroRouteMap;
use Weline\MroParts\Service\MroUrl;

/**
 * MRO 店面公开路由认领器。
 *
 * 通过 etc/module.php provides['theme.public_route.mro'] 注册，
 * 把 /parts/{OEM}、/cross-reference/{no}、/equipment/... 等映射到本模块 Frontend 控制器。
 */
final class Router implements RouterInterface, ModulePublicRouteInterface
{
    public static function handles(string $normalizedPath): bool
    {
        return MroUrl::isMroPublicPath($normalizedPath);
    }

    public static function process(string &$path, array &$rule): void
    {
        if (!empty($rule['module']) && ($rule['module'] ?? '') !== 'Weline_MroParts') {
            return;
        }

        $clean = self::resolveCleanPath($path);
        if ($clean === '' || !MroUrl::isMroPublicPath($clean)) {
            return;
        }

        $resolved = MroRouteMap::resolve($clean);
        if ($resolved === null) {
            // 段数不合法的 MRO 路径也交由模块 404 收口，避免落入 CMS 软 200
            $resolved = ['mro/frontend/part/invalid', ['path' => $clean]];
        }

        $path = $resolved[0];
        $rule['module'] = 'Weline_MroParts';
        self::publishParams($resolved[1]);
    }

    public static function publishEntityFromPublicPath(string $rawPublicPath): void
    {
        $clean = MroUrl::stripLocaleAndCurrencyPrefix($rawPublicPath);
        $resolved = MroRouteMap::resolve($clean);
        if ($resolved !== null) {
            self::publishParams($resolved[1]);
        }
    }

    public static function resolveCleanPath(string $fallbackPath): string
    {
        $fromServer = MroRouteMap::rawPublicPathFromServer();
        if ($fromServer !== '') {
            return $fromServer;
        }

        return MroUrl::stripLocaleAndCurrencyPrefix($fallbackPath);
    }

    /** @param array<string, string> $params */
    private static function publishParams(array $params): void
    {
        foreach ($params as $key => $value) {
            $key = trim((string)$key);
            if ($key === '') {
                continue;
            }
            $value = (string)$value;
            try {
                $ctx = Context::current();
                $ctx->set('input.query.' . $key, $value);
            } catch (\Throwable) {
            }
            WelineEnv::mirrorGetToGlobal($key, $value);
            try {
                $request = ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
                if (is_object($request) && method_exists($request, 'setGet')) {
                    $request->setGet($key, $value);
                }
            } catch (\Throwable) {
            }
        }
    }
}
