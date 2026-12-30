<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

/**
 * 协助烘焙设计主题覆盖层。
 *
 * 协助方本机 `app/design` 可能比目标站多出未上线改动。烘焙必须读目标站同源文件，
 * 但不能覆盖本机设计目录。`WELINE_THEME_DESIGN_OVERLAY` 指向
 * `var/fpc-warm/origin-design/<site>`，其下布局与 `app/design` 相同。
 */
final class ThemeDesignOverlay
{
    public const ENV = 'WELINE_THEME_DESIGN_OVERLAY';

    public static function root(): string
    {
        $raw = \trim((string)(\getenv(self::ENV) ?: ''));
        if ($raw === '') {
            return '';
        }
        $root = \rtrim(\str_replace('\\', '/', $raw), '/');

        return \is_dir($root) ? $root : '';
    }

    public static function resolveRelative(string $relativePath): string
    {
        $root = self::root();
        $relative = \trim(\str_replace('\\', '/', $relativePath), '/');
        if ($root === '' || $relative === '' || \str_contains($relative, '..')) {
            return '';
        }
        $candidate = $root . '/' . $relative;

        return \is_dir($candidate) ? $candidate : '';
    }

    /**
     * 覆盖层内绝对路径还原成 `app/design/...`，保证 ThemeSourceDigest 跨机键一致。
     */
    public static function canonicalDesignRelative(string $absolute): string
    {
        $root = self::root();
        if ($root === '') {
            return '';
        }
        $absolute = \rtrim(\str_replace('\\', '/', $absolute), '/');
        if ($absolute === $root) {
            return 'app/design';
        }
        $prefix = $root . '/';
        if (!\str_starts_with($absolute . '/', $prefix) && !\str_starts_with($absolute, $prefix)) {
            return '';
        }
        $rest = \substr($absolute, \strlen($prefix));

        return 'app/design/' . \ltrim((string)$rest, '/');
    }

    /**
     * 覆盖层是否拥有该模块的 `view/theme` 目录（与 syncOriginModuleThemes 的同步目标目录一致）。
     */
    public static function overlayOwnsModuleTheme(string $path): bool
    {
        $root = self::root();
        if ($root === '' || $path === '') {
            return false;
        }
        $norm = \str_replace('\\', '/', $path);
        if (\str_starts_with($norm, $root . '/')) {
            return false;
        }
        if (\preg_match('#/app/code/([A-Za-z0-9_-]+)/([A-Za-z0-9_-]+)/view/theme(?:/|$)#', $norm, $m) !== 1) {
            return false;
        }

        return \is_dir($root . '/app/code/' . $m[1] . '/' . $m[2] . '/view/theme');
    }

    /**
     * 将本地 `app/code/...` 路径映射为覆盖层镜像路径；文件不存在时返回空串（由调用方回退）。
     */
    public static function mapAppCodePath(string $path): string
    {
        return self::mapExistingAppCodeFile($path);
    }

    /**
     * 非独占目录场景下的 `app/code/...` 覆盖文件查找；未命中返回空串。
     */
    public static function overlayAppCodePath(string $path): string
    {
        return self::mapExistingAppCodeFile($path);
    }

    private static function mapExistingAppCodeFile(string $path): string
    {
        $root = self::root();
        if ($root === '' || $path === '') {
            return '';
        }
        $norm = \str_replace('\\', '/', $path);
        if (\str_starts_with($norm, $root . '/')) {
            return '';
        }
        $pos = \strpos($norm, '/app/code/');
        if ($pos === false) {
            $trimmed = \ltrim($norm, '/');
            if (!\str_starts_with($trimmed, 'app/code/')) {
                return '';
            }
            $rel = $trimmed;
        } else {
            $rel = 'app/code/' . \substr($norm, $pos + \strlen('/app/code/'));
        }
        if ($rel === '' || \str_contains($rel, '/../') || \str_ends_with($rel, '/..')) {
            return '';
        }
        $candidate = $root . '/' . $rel;

        return \is_file($candidate) ? $candidate : '';
    }
}
