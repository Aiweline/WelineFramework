<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 *
 * 统一自动加载入口：app/code 与 generated/code 优先于 vendor，
 * 供 app/bootstrap.php、WLS worker (worker.php / worker_ssl.php) 等复用。
 */

if (!\defined('BP')) {
    \define('BP', \dirname(__DIR__) . \DIRECTORY_SEPARATOR);
}
if (!\defined('DS')) {
    \define('DS', \DIRECTORY_SEPARATOR);
}
if (!\defined('APP_PATH')) {
    \define('APP_PATH', BP . 'app' . DS);
}
if (!\defined('APP_ETC_PATH')) {
    \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);
}
if (!\defined('PUB')) {
    \define('PUB', BP . 'pub' . DS);
}
if (!\defined('VENDOR_PATH')) {
    \define('VENDOR_PATH', BP . 'vendor' . DS);
}
if (!\defined('APP_CODE_PATH')) {
    \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
}

// 注册 app/code 和 generated/code 优先的自动加载器（在 Composer 之前，prepend=true）
// 顺序：classmap → generated/code → app/code（兜底，classmap 未刷新时新类仍可加载）
$welineProjectAutoloader = static function ($class) {
    static $loadedFiles = null;
    static $classMap = null;
    static $classMapLoaded = false;
    static $repairing = [];

    $symbolExists = static function (string $symbol): bool {
        return \class_exists($symbol, false)
            || \interface_exists($symbol, false)
            || \trait_exists($symbol, false)
            || (\function_exists('enum_exists') && \enum_exists($symbol, false));
    };

    if ($symbolExists($class)) {
        return true;
    }

    // 非法类名（双反斜杠、首尾反斜杠等）不做任何文件包含：str_replace('\\', DS)
    // 会把 "Weline\\Product\\X"（字面双反斜杠）折叠成与合法名相同的文件路径，
    // 命中同一文件而类名不匹配，若以裸 require 重复执行即 Cannot redeclare
    // （2026-12-14 specpartssupply 生产定罪）。合法 PHP 类名不含空段。
    if (\preg_match('/\A[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*\z/', $class) !== 1) {
        return false;
    }

    // require_once 返回但符号未注册 = 部分包含毒化（此前 include 中途炸过，
    // 文件已入 included_files 而类未声明，require_once 永久空转）。
    // 自愈：失效 opcache 条目后裸 require 一次强制重新执行。
    // 仅对声明文件无写副作用的类声明文件安全；深度守卫防递归。
    $requireWithRepair = static function (string $path) use (&$requireWithRepair, $symbolExists, &$repairing, &$loadedFiles, $class): bool {
        if (isset($repairing[$class])) {
            return false;
        }
        // 常驻 Worker 冷页需加载上千个类：每次调用 get_included_files() 都会复制数千项数组并做
        // O(N) in_array 线性扫描，累积成 O(类数 × 已包含文件数) 的 CPU 放大（生产采样占 autoload 大头）。
        // 改为进程内 O(1) 关联表：启动仅快照一次，后续每次 require_once 尝试后同步记账（PHP 在执行前即入 included_files）。
        if ($loadedFiles === null) {
            $loadedFiles = \array_fill_keys(\get_included_files(), true);
        }
        // 文件已在 included_files 而符号未注册 = 部分包含毒化（此前 include 中途炸过，
        // require_once 对它会永久空转）。新鲜 Error（本次加载才炸）必须原样抛出，
        // 否则真因被吞成 class-not-found 误诊。
        $poisoned = isset($loadedFiles[$path]);
        $freshError = null;
        try {
            require_once $path;
        } catch (\Error $error) {
            $freshError = $error;
        } finally {
            $loadedFiles[$path] = true;
        }
        if ($symbolExists($class)) {
            return true;
        }
        if ($freshError !== null && !$poisoned) {
            throw $freshError;
        }
        // 文件根本没有声明该符号（垃圾名/错文件）：修复无意义，避免裸 require 触发 redeclare。
        $source = @\file_get_contents($path);
        $shortName = \strrpos($class, '\\') === false ? $class : \substr($class, (int)\strrpos($class, '\\') + 1);
        if (!\is_string($source)
            || \preg_match('/\b(?:class|interface|trait|enum)\s+' . \preg_quote($shortName, '/') . '\b/', $source) !== 1) {
            return false;
        }
        $repairing[$class] = true;
        try {
            if (\function_exists('opcache_invalidate')) {
                @\opcache_invalidate($path, true);
            }
            try {
                require $path;
            } catch (\Error) {
            }
        } finally {
            unset($repairing[$class]);
        }

        return $symbolExists($class);
    };

    if (!$classMapLoaded) {
        $classMapLoaded = true;
        $classMapFile = BP . 'generated' . \DIRECTORY_SEPARATOR . 'classmap.php';
        if (\is_file($classMapFile)) {
            $classMap = @include $classMapFile;
            if (!\is_array($classMap)) {
                $classMap = null;
            }
        }
    }

    if ($classMap !== null && isset($classMap[$class])) {
        $cachedPath = $classMap[$class];
        if (\is_file($cachedPath)) {
            if ($requireWithRepair($cachedPath)) {
                return true;
            }
        }
    }

    $relativePath = \str_replace('\\', \DIRECTORY_SEPARATOR, $class) . '.php';

    $generatedPath = BP . 'generated' . \DIRECTORY_SEPARATOR . 'code' . \DIRECTORY_SEPARATOR . $relativePath;
    if (\is_file($generatedPath)) {
        if ($requireWithRepair($generatedPath)) {
            return true;
        }
    }

    $fullPath = APP_CODE_PATH . $relativePath;
    if (\is_file($fullPath)) {
        if ($requireWithRepair($fullPath)) {
            return true;
        }
    }

    // 到达这里仍返回 true 仅当符号已注册（例如 classmap 指向旧生成文件、
    // 而 require 过程通过依赖链顺带注册了目标类）。
    return $symbolExists($class);
};
\spl_autoload_register($welineProjectAutoloader, true, true);

$autoloader = VENDOR_PATH . 'autoload.php';
if (\is_file($autoloader)) {
    $composerLoader = require $autoloader;
    // Composer registers itself with prepend=true. Restore project priority so stale absolute paths cannot shadow BP.
    \spl_autoload_unregister($welineProjectAutoloader);
    \spl_autoload_register($welineProjectAutoloader, true, true);

    // app/code 与 generated/code 的类只能由上方项目 autoloader 加载（require_once 幂等 +
    // 部分包含毒化自愈）。Composer 的 includeFile() 是裸 include：一旦 DB/输入侧传入
    // 非法类名（如双反斜杠）而路径分隔符被文件系统折叠命中同一文件，就会以
    // "Cannot redeclare" 致命错误击穿整个 worker 请求。这里从 composer 的 PSR-4 映射中
    // 剥除一切指向 app/code 或 generated/code 的目录（vendor/weline/* 本来就是它们的
    // symlink），纯 vendor 包不受影响。
    $stripAppCodeDirs = static function (array $paths): array {
        $appRoot = \rtrim((string)\realpath(APP_CODE_PATH), \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
        $generatedRoot = \rtrim((string)\realpath(BP . 'generated' . \DIRECTORY_SEPARATOR . 'code' . \DIRECTORY_SEPARATOR) ?: BP . 'generated' . \DIRECTORY_SEPARATOR . 'code', \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
        return \array_values(\array_filter($paths, static function ($path) use ($appRoot, $generatedRoot) {
            if (!\is_string($path) || $path === '') {
                return false;
            }
            $real = \realpath($path) ?: $path;
            $norm = \rtrim($real, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
            if ($norm === $appRoot || $norm === $generatedRoot) {
                return false;
            }
            return !\str_starts_with($norm, $appRoot) && !\str_starts_with($norm, $generatedRoot);
        }));
    };

    $psr4CacheFile = BP . 'generated' . \DIRECTORY_SEPARATOR . 'psr4_map.php';
    if (\is_file($psr4CacheFile)) {
        $cachedPsr4 = @include $psr4CacheFile;
        if (\is_array($cachedPsr4) && $cachedPsr4 !== []) {
            foreach ($cachedPsr4 as $prefix => $paths) {
                $composerLoader->setPsr4($prefix, $stripAppCodeDirs((array)$paths));
            }
        }
    }

    // composer 自带的 PSR-4 映射（含 vendor/weline/* symlink）同样剥除 app 目录。
    foreach ($composerLoader->getPrefixesPsr4() as $prefix => $paths) {
        $stripped = $stripAppCodeDirs((array)$paths);
        if ($stripped !== \array_values((array)$paths)) {
            $composerLoader->setPsr4($prefix, $stripped);
        }
    }

    // 空前缀 fallback 目录同理：specpartssupply 2026-12-14 生产定罪——
    // fallback 指向 app/code 时，非法类名（双反斜杠）经 strtr 折叠命中同一文件，
    // composer includeFile() 裸 include 第二遍 → Cannot redeclare 击穿 worker。
    $fallback4 = $composerLoader->getFallbackDirsPsr4();
    $strippedFallback4 = $stripAppCodeDirs($fallback4);
    if ($strippedFallback4 !== \array_values($fallback4)) {
        $composerLoader->setPsr4('', $strippedFallback4);
    }
    $fallback0 = $composerLoader->getFallbackDirs();
    $strippedFallback0 = $stripAppCodeDirs($fallback0);
    if ($strippedFallback0 !== \array_values($fallback0)) {
        $composerLoader->set('', $strippedFallback0);
    }
}
