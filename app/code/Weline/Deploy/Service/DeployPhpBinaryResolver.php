<?php

declare(strict_types=1);

namespace Weline\Deploy\Service;

/**
 * Resolve the PHP CLI binary for shell commands spawned by deploy flows.
 *
 * WLS workers and cron wrappers inherit a minimal PATH that does not include
 * the site-local bundled PHP, so a literal `php bin/w ...` exits 127 on hosts
 * without a system PHP. Anchor to the pinned/bundled binary when available.
 */
final class DeployPhpBinaryResolver
{
    public static function resolve(string $deployRoot): string
    {
        $candidates = [];
        $root = rtrim($deployRoot, "/\\");
        if ($root !== '') {
            $pinPath = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'php-binary.pin';
            if (is_file($pinPath)) {
                $pinned = trim((string)@file_get_contents($pinPath));
                if ($pinned !== '') {
                    $candidates[] = $pinned;
                }
            }
            $candidates[] = $root . DIRECTORY_SEPARATOR . 'extend' . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php';
        }
        $phpBinary = (string)\PHP_BINARY;
        if ($phpBinary !== '' && stripos(basename($phpBinary), 'fpm') === false) {
            $candidates[] = $phpBinary;
        }
        foreach ($candidates as $binary) {
            if ($binary !== '' && is_file($binary) && is_executable($binary)) {
                return $binary;
            }
        }

        return 'php';
    }

    /**
     * Rewrite leading `php` in each `&&` segment to the resolved binary while
     * keeping the policy-normalized command text (`php bin/w ...`) intact.
     */
    public static function rewriteCommand(string $command, string $deployRoot): string
    {
        $binary = self::resolve($deployRoot);
        if ($binary === 'php') {
            return $command;
        }
        $quoted = escapeshellarg($binary);

        return (string)\preg_replace_callback(
            '/(^|&&\s*)php(?=\s)/',
            static fn(array $matches): string => $matches[1] . $quoted,
            $command
        );
    }
}
