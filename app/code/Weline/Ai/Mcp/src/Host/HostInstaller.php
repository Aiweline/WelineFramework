<?php

declare(strict_types=1);

namespace LearningMcp\Host;

/**
 * Applies host install plans with backups, idempotency and a rollback manifest.
 * Adapters never write; only this class touches host configuration files.
 */
final class HostInstaller
{
    public const MANIFEST_SCHEMA = 'weline-plugin-host-manifest.v1';

    public function __construct(private readonly string $manifestPath)
    {
    }

    /**
     * @param array{host: string, operations: list<array<string, mixed>>, warnings: list<string>} $plan
     * @return array{host: string, changed: list<string>, unchanged: list<string>, backups: array<string, string>, manifest: string}
     */
    public function apply(array $plan): array
    {
        $host = (string) ($plan['host'] ?? '');
        $changed = [];
        $unchanged = [];
        $backups = [];
        $manifest = $this->manifest();

        foreach ($plan['operations'] ?? [] as $operation) {
            $path = (string) ($operation['path'] ?? '');
            if ($path === '') {
                throw new \RuntimeException('Install operation requires a path.');
            }
            $previous = is_file($path) ? (string) file_get_contents($path) : null;
            $next = $this->render($operation, $previous);
            if ($next === null || $next === $previous) {
                $unchanged[] = $path;
                continue;
            }
            $backup = null;
            if ($previous !== null) {
                $backup = $path . '.weline-plugin.bak.' . gmdate('YmdHis') . '.' . bin2hex(random_bytes(3));
                if (!copy($path, $backup)) {
                    throw new \RuntimeException('Unable to back up ' . $path);
                }
                $backups[$path] = $backup;
            }
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException('Unable to create directory ' . $directory);
            }
            $temporary = $path . '.tmp.' . bin2hex(random_bytes(4));
            if (file_put_contents($temporary, $next, LOCK_EX) === false || !rename($temporary, $path)) {
                @unlink($temporary);
                throw new \RuntimeException('Unable to write ' . $path);
            }
            $changed[] = $path;
            $manifest['installed'][$host][] = [
                'path' => $path,
                'backup' => $backup,
                'action' => (string) ($operation['action'] ?? ''),
                'at' => gmdate('c'),
            ];
        }
        $this->writeManifest($manifest);

        return [
            'host' => $host,
            'changed' => $changed,
            'unchanged' => $unchanged,
            'backups' => $backups,
            'manifest' => $this->manifestPath,
        ];
    }

    /** @return array{host: string, restored: list<string>} */
    public function rollback(string $host): array
    {
        $manifest = $this->manifest();
        $restored = [];
        foreach (array_reverse($manifest['installed'][$host] ?? []) as $entry) {
            $path = (string) ($entry['path'] ?? '');
            $backup = $entry['backup'] ?? null;
            if ($path === '' || !is_string($backup) || !is_file($backup)) {
                continue;
            }
            if (copy($backup, $path)) {
                $restored[] = $path;
            }
        }
        $manifest['installed'][$host] = [];
        $this->writeManifest($manifest);

        return ['host' => $host, 'restored' => $restored];
    }

    /** @param array<string, mixed> $operation */
    private function render(array $operation, ?string $previous): ?string
    {
        $payload = $operation['payload'] ?? null;

        return match ((string) ($operation['action'] ?? '')) {
            'merge_json' => $this->mergeJson($previous, is_array($payload) ? $payload : []),
            'remove_json_key' => $this->removeJsonKey($previous, is_array($payload) ? $payload : []),
            'append_block' => $this->appendBlock($previous, is_array($payload) ? $payload : []),
            'remove_toml_table' => $this->removeTomlTable($previous, is_array($payload) ? $payload : []),
            default => throw new \RuntimeException('Unsupported install action: ' . (string) ($operation['action'] ?? '')),
        };
    }

    /** @param array<string, mixed> $payload */
    private function mergeJson(?string $previous, array $payload): string
    {
        if ($previous === null || trim($previous) === '') {
            $document = [];
        } else {
            $document = json_decode($previous, true);
            if (!is_array($document) || array_is_list($document) && $document !== []) {
                throw new \RuntimeException('Refusing to rewrite invalid or non-object JSON config.');
            }
        }

        return $this->encodeJson($this->deepMerge($document, $payload));
    }

    /** @param list<string> $payload */
    private function removeJsonKey(?string $previous, array $payload): ?string
    {
        if ($previous === null || $payload === []) {
            return null;
        }
        $document = json_decode($previous, true);
        if (!is_array($document)) {
            throw new \RuntimeException('Refusing to rewrite invalid JSON config.');
        }
        $last = array_pop($payload);
        $cursor = &$document;
        foreach ($payload as $segment) {
            if (!is_array($cursor[$segment] ?? null)) {
                return $previous;
            }
            $cursor = &$cursor[$segment];
        }
        if (is_string($last) && array_key_exists($last, $cursor)) {
            unset($cursor[$last]);
        }
        unset($cursor);

        return $this->encodeJson($document);
    }

    /** @param array<string, mixed> $payload */
    private function appendBlock(?string $previous, array $payload): ?string
    {
        $header = (string) ($payload['header'] ?? '');
        $block = (string) ($payload['block'] ?? '');
        if ($header === '' || $block === '') {
            throw new \RuntimeException('append_block requires header and block.');
        }
        $current = $previous ?? '';
        if (str_contains($current, $header)) {
            return $current;
        }
        if ($current === '') {
            return $block;
        }
        $separator = str_ends_with($current, "\n") ? "\n" : "\n\n";

        return $current . $separator . $block;
    }

    /** @param array<string, mixed> $payload */
    private function removeTomlTable(?string $previous, array $payload): ?string
    {
        if ($previous === null) {
            return null;
        }
        $header = (string) ($payload['header'] ?? '');
        if ($header === '') {
            throw new \RuntimeException('remove_toml_table requires a header.');
        }
        $prefix = rtrim($header, ']') . '.';
        $lines = preg_split('/\R/', $previous) ?: [];
        $output = [];
        $skipping = false;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === $header || str_starts_with($trimmed, $prefix)) {
                $skipping = true;
                continue;
            }
            if ($skipping && str_starts_with($trimmed, '[')) {
                $skipping = false;
            }
            if (!$skipping) {
                $output[] = $line;
            }
        }

        return implode("\n", $output);
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function deepMerge(array $target, array $source): array
    {
        foreach ($source as $key => $value) {
            if (is_array($value) && is_array($target[$key] ?? null)) {
                $target[$key] = $this->deepMerge($target[$key], $value);
            } else {
                $target[$key] = $value;
            }
        }

        return $target;
    }

    /** @param array<string, mixed> $document */
    private function encodeJson(array $document): string
    {
        if ($document === []) {
            return "{}\n";
        }
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Unable to encode JSON config.');
        }

        return $json . "\n";
    }

    /** @return array{schema: string, installed: array<string, list<array<string, mixed>>>} */
    private function manifest(): array
    {
        if (!is_file($this->manifestPath)) {
            return ['schema' => self::MANIFEST_SCHEMA, 'installed' => []];
        }
        $decoded = json_decode((string) file_get_contents($this->manifestPath), true);
        if (!is_array($decoded)) {
            return ['schema' => self::MANIFEST_SCHEMA, 'installed' => []];
        }
        if (!is_array($decoded['installed'] ?? null)) {
            $decoded['installed'] = [];
        }

        return $decoded;
    }

    /** @param array<string, mixed> $manifest */
    private function writeManifest(array $manifest): void
    {
        $directory = dirname($this->manifestPath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create manifest directory ' . $directory);
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($this->manifestPath, $json . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Unable to write manifest ' . $this->manifestPath);
        }
        @chmod($this->manifestPath, 0600);
    }
}
