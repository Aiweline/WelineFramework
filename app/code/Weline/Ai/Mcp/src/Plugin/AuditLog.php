<?php

declare(strict_types=1);

namespace LearningMcp\Plugin;

/**
 * Append-only JSONL audit trail for plugin settings and future admin writes.
 */
final class AuditLog
{
    public function __construct(private readonly string $path)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @param array<string, mixed> $entry */
    public function append(array $entry): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create audit directory: ' . $directory);
        }
        $row = ['at' => gmdate('c')] + $entry;
        $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line === false || file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Unable to append audit entry: ' . $this->path);
        }
        @chmod($this->path, 0600);
    }

    /** @return list<array<string, mixed>> newest first */
    public function tail(int $limit = 50): array
    {
        if (!is_file($this->path) || $limit <= 0) {
            return [];
        }
        $lines = file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $rows = [];
        foreach (array_slice($lines, -$limit) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }

        return array_reverse($rows);
    }
}
