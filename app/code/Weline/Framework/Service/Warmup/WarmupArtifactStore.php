<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Warmup;

/**
 * 启动产物文件层：内容寻址落盘（索引 + 内容分离），原子写，按代次 GC。
 *
 * 目录：var/cache/warmup/{task}/{key}.json（索引）+ {key}.bin（内容）
 */
final class WarmupArtifactStore
{
    public function __construct(private readonly string $root)
    {
    }

    public static function createDefault(): self
    {
        $bp = \defined('BP') ? (string)\BP : \getcwd();

        return new self(\rtrim($bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR
            . 'cache' . \DIRECTORY_SEPARATOR . 'warmup');
    }

    public function taskDir(string $task): string
    {
        $safe = (string)\preg_replace('/[^A-Za-z0-9_.-]/', '_', $task);

        return \rtrim($this->root, '\\/') . \DIRECTORY_SEPARATOR . $safe;
    }

    /**
     * 读产物；索引与内容任一缺失/损坏即视为未命中。
     *
     * @return array<string,mixed>|null
     */
    public function get(string $task, string $key): ?array
    {
        $dir = $this->taskDir($task);
        $indexPath = $dir . \DIRECTORY_SEPARATOR . $key . '.json';
        if (!\is_file($indexPath)) {
            return null;
        }
        $index = \json_decode((string)@\file_get_contents($indexPath), true);
        if (!\is_array($index)) {
            return null;
        }
        $payloadPath = $dir . \DIRECTORY_SEPARATOR . (string)($index['payload_file'] ?? '');
        if ($payloadPath === $dir . \DIRECTORY_SEPARATOR || !\is_file($payloadPath)) {
            return null;
        }
        $raw = (string)@\file_get_contents($payloadPath);
        if ((string)($index['payload_sha256'] ?? '') !== \hash('sha256', $raw)) {
            return null;
        }
        $artifact = \json_decode($raw, true);

        return \is_array($artifact) ? $artifact : null;
    }

    /**
     * 原子写产物（先写临时文件再 rename）。
     *
     * @param array<string,mixed> $artifact
     */
    public function put(string $task, string $key, array $artifact): bool
    {
        $dir = $this->taskDir($task);
        if (!\is_dir($dir) && !@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
            return false;
        }
        $raw = \json_encode($artifact, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($raw === false) {
            return false;
        }
        $payloadFile = $key . '.bin';
        $payloadPath = $dir . \DIRECTORY_SEPARATOR . $payloadFile;
        $tmpPayload = $payloadPath . '.tmp.' . \getmypid();
        if (@\file_put_contents($tmpPayload, $raw, \LOCK_EX) === false || !@\rename($tmpPayload, $payloadPath)) {
            @\unlink($tmpPayload);

            return false;
        }
        $index = [
            'task' => $task,
            'key' => $key,
            'payload_file' => $payloadFile,
            'payload_sha256' => \hash('sha256', $raw),
            'bytes' => \strlen($raw),
            'created_at' => \date('c'),
        ];
        $indexPath = $dir . \DIRECTORY_SEPARATOR . $key . '.json';
        $tmpIndex = $indexPath . '.tmp.' . \getmypid();

        return @\file_put_contents($tmpIndex, \json_encode($index, \JSON_UNESCAPED_SLASHES), \LOCK_EX) !== false
            && @\rename($tmpIndex, $indexPath);
    }

    /** 只保留每个任务最近的 $keep 个代次（按索引 mtime）。 */
    public function gc(string $task, int $keep = 3): void
    {
        $dir = $this->taskDir($task);
        $indexes = (array)\glob($dir . \DIRECTORY_SEPARATOR . '*.json');
        if (\count($indexes) <= $keep) {
            return;
        }
        \usort($indexes, static fn (string $a, string $b): int => (int)@\filemtime($b) <=> (int)@\filemtime($a));
        foreach (\array_slice($indexes, $keep) as $indexPath) {
            $key = \basename($indexPath, '.json');
            @\unlink($indexPath);
            @\unlink($dir . \DIRECTORY_SEPARATOR . $key . '.bin');
        }
    }
}
