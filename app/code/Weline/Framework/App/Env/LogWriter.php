<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

use Weline\Framework\App\DirectoryList;

/**
 * 日志写入（无状态）。
 *
 * 单一职责：只写日志，不参与 Env 状态。
 * var 目录由构造回调提供（Env 门面传入 Paths::varDir），本类不反向引用 Env。
 */
final class LogWriter
{
    /** @var null|callable():string */
    private $varDir;

    /** @param null|callable():string $varDir */
    public function __construct(?callable $varDir = null)
    {
        $this->varDir = $varDir;
    }

    /**
     * Universal logging method with support for standard log formats
     *
     * @param string $filename Log filename (without path, with or without .log extension)
     * @param string $content Log message content
     * @param string $level Log level: INFO, ERROR, WARNING, NOTICE, DEBUG, QUERY, etc.
     * @param bool $compact Use compact single-line format (true) or verbose multi-line format (false)
     * @param bool $append Append to file (true) or overwrite (false)
     * @param int $debug_level Backtrace depth for file info (0 = immediate caller)
     * @return bool Success status
     */
    public function log(
        string $filename,
        string $content,
        string $level = 'INFO',
        bool $compact = true,
        bool $append = true,
        int $debug_level = 0
    ): bool {
        // Normalize line endings
        $content = str_replace("\r\n", "\n", $content);
        $content = str_replace("\r", "\n", $content);

        if (function_exists('w_log') && $append) {
            $channel = $this->normalizeLogChannel($filename);
            w_log(strtolower($level), $content, [], $channel);
            return true;
        }

        $timestamp = date('Y-m-d H:i:s');

        if ($compact) {
            // Standard compact format: [timestamp] [LEVEL] source - message
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $debug_level + 2);
            $caller = $backtrace[$debug_level + 1] ?? $backtrace[0];
            $sourceFile = basename($caller['file'] ?? 'unknown');
            $sourceLine = $caller['line'] ?? 0;

            // For multi-line content, make it single line or format as JSON
            if (str_contains($content, "\n")) {
                // Multi-line content: compress whitespace
                $content = preg_replace('/\s+/', ' ', trim($content));
            }

            $logEntry = "[{$timestamp}] [{$level}] {$sourceFile}:{$sourceLine} - {$content}\n";
        } else {
            // Verbose format for backward compatibility
            $header_line = '-------------------------' . $timestamp . ' ' . __('start') . '------------------' . "\n";
            $end_line = '-------------------------' . $timestamp . ' ' . __('end') . '------------------' . "\n";

            $backtrace = debug_backtrace();
            $caller = $backtrace[$debug_level];
            $file = $caller['file'] ?? 'unknown';
            $line = $caller['line'] ?? 0;
            $header_line .= '-------------------' . $file . ' line ' . $line . '------------------------' . "\n" . $header_line;
            $end_line .= '-------------------' . $file . ' line ' . $line . '------------------------' . "\n" . $end_line;

            $logEntry = $header_line . "\n" . $content . "\n" . $end_line . "\n\n";
        }

        $targetFile = $this->normalizeLogTargetFile($filename);
        if (!is_dir(dirname($targetFile))) {
            @mkdir(dirname($targetFile), 0777, true);
        }

        if ($append) {
            return file_put_contents($targetFile, $logEntry, FILE_APPEND) !== false;
        }
        return file_put_contents($targetFile, $logEntry) !== false;
    }

    private function normalizeLogChannel(string $filename): string
    {
        $value = trim($filename);
        if ($value === '') {
            return 'app';
        }

        $normalized = str_replace('\\', '/', $value);
        if (defined('BP')) {
            $projectRoot = str_replace('\\', '/', rtrim(BP, '\\/')) . '/';
            if (str_starts_with($normalized, $projectRoot)) {
                $normalized = substr($normalized, strlen($projectRoot));
            }
        }

        $normalized = ltrim($normalized, '/');
        if (str_starts_with($normalized, 'var/log/')) {
            $normalized = substr($normalized, strlen('var/log/'));
        }

        if ($normalized === '' || $normalized === '.') {
            return 'app';
        }

        $leaf = basename($normalized);
        if (in_array($leaf, ['exception.log', 'php_error.log', 'error.log', 'warning.log', 'notice.log', 'debug.log'], true)) {
            return substr($leaf, 0, -4);
        }

        return preg_replace('/\s+/', '_', $normalized) ?: 'app';
    }

    private function normalizeLogTargetFile(string $filename): string
    {
        $value = trim($filename);
        if ($value === '') {
            return $this->varDir() . 'log' . DS . 'app.log';
        }

        $normalized = str_replace('\\', '/', $value);
        if (preg_match('/^[A-Za-z]:\//', $normalized) === 1 || str_starts_with($normalized, '/')) {
            return str_replace('/', DS, $normalized);
        }

        $normalized = ltrim($normalized, '/');
        if (str_starts_with($normalized, 'var/log/')) {
            return BP . str_replace('/', DS, $normalized);
        }

        $safe = preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $normalized) ?: 'app';
        if (!str_ends_with(strtolower($safe), '.log')) {
            $safe .= '.log';
        }

        return $this->varDir() . 'log' . DS . $safe;
    }

    /**
     * SQL query logging with formatted output
     */
    public function sqlLog(string $filename, string $sql, bool $compact = true): bool
    {
        // Format SQL for readability if verbose mode
        if (!$compact) {
            $sql = \SqlFormatter::format($sql);
        }
        return $this->log($filename, $sql, 'QUERY', $compact, true, 1);
    }

    public function error(string $filename, string $message): bool
    {
        if (function_exists('w_log_error')) {
            w_log_error($message, [], $filename);
            return true;
        }
        return $this->log($filename, $message, 'ERROR', true, true, 0);
    }

    public function warning(string $filename, string $message): bool
    {
        if (function_exists('w_log_warning')) {
            w_log_warning($message, [], $filename);
            return true;
        }
        return $this->log($filename, $message, 'WARNING', true, true, 0);
    }

    public function info(string $filename, string $message): bool
    {
        if (function_exists('w_log_info')) {
            w_log_info($message, [], $filename);
            return true;
        }
        return $this->log($filename, $message, 'INFO', true, true, 0);
    }

    public function debug(string $filename, string $message): bool
    {
        if (function_exists('w_log_debug')) {
            w_log_debug($message, [], $filename);
            return true;
        }
        return $this->log($filename, $message, 'DEBUG', true, true, 0);
    }

    public function notice(string $filename, string $message): bool
    {
        if (function_exists('w_log_notice')) {
            w_log_notice($message, [], $filename);
            return true;
        }
        return $this->log($filename, $message, 'NOTICE', true, true, 0);
    }

    /** 已配置的日志类型路径解析；配置值仍由 Env 持有并传入。 */
    public function logPath(string $type, string $configured): string
    {
        unset($type);

        return DirectoryList::resolveConfiguredDataPathStatic($configured);
    }

    private function varDir(): string
    {
        return $this->varDir !== null ? (string)($this->varDir)() : Paths::varDir();
    }
}
