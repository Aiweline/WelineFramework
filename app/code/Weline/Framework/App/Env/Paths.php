<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

use Weline\Framework\App\DirectoryList;

/**
 * 路径与目录（无状态）。
 *
 * 单一职责：只回答「目录在哪」，不读配置。
 * Env::varDir() 等方法保留为门面委托，调用方签名不变。
 */
final class Paths
{
    /**
     * Relocatable var root (env.php directories.var). Prefer global VAR_DIR after bootstrap.
     */
    public static function varDir(): string
    {
        if (\defined('VAR_DIR')) {
            return (string)\constant('VAR_DIR');
        }
        // Worker/sidecar early boot may call this before bootstrap defines VAR_DIR.
        // Never use bare VAR_DIR here: inside this namespace it resolves to
        // Weline\Framework\App\Env\VAR_DIR and fatals.
        if (\defined('BP')) {
            return DirectoryList::bootstrapFromEnvFile((string)\constant('BP'))->getVar();
        }

        throw new \RuntimeException('VAR_DIR is not defined and BP is unavailable.');
    }

    /**
     * Backup tree under relocatable var.
     */
    public static function backupDir(): string
    {
        return \rtrim(self::varDir(), '/\\') . DS . 'backup' . DS;
    }

    /**
     * Public upload directory under relocatable PUB.
     */
    public static function uploadDir(): string
    {
        $pub = self::pubDir();
        return \rtrim($pub, '/\\') . DS . 'upload' . DS;
    }

    /**
     * Relocatable media root (env.php directories.media). Prefer global MEDIA_DIR.
     */
    public static function mediaDir(): string
    {
        if (\defined('MEDIA_DIR')) {
            return (string)\constant('MEDIA_DIR');
        }
        $pub = self::pubDir();
        return \rtrim($pub, '/\\') . DS . 'media' . DS;
    }

    /**
     * Relocatable public root. Prefer global PUB after bootstrap.
     */
    public static function pubDir(): string
    {
        if (\defined('PUB')) {
            return (string)\constant('PUB');
        }
        if (\defined('BP')) {
            return \rtrim((string)\constant('BP'), '/\\') . \DIRECTORY_SEPARATOR . 'pub' . \DIRECTORY_SEPARATOR;
        }

        throw new \RuntimeException('PUB is not defined and BP is unavailable.');
    }
}
