<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

/**
 * 配置文件与有效配置。
 *
 * 单一职责：持有 env 文件覆盖、持久配置、运行时覆盖与有效配置；
 * 不处理维护模式、缓存合并、区域路由失效（这些仍由 Env 门面协调）。
 */
final class ConfigStore
{
    private ?string $envFileOverride = null;

    private array $persistent = [];

    private array $runtime = [];

    private array $effective = [];

    /** 历史查询覆盖袋；当前无写入方，保留以维持既有 isset 读取语义。 */
    private array $hasGetConfig = [];

    public function __construct(
        private readonly string $defaultEnvFile,
        private readonly array $defaultConfig = [],
    ) {
    }

    public function envFile(): string
    {
        return $this->envFileOverride ?? $this->defaultEnvFile;
    }

    public function useEnvFile(string $path): void
    {
        $path = \trim($path);
        $this->envFileOverride = $path === '' ? null : $path;
    }

    public function resetEnvFile(): void
    {
        $this->envFileOverride = null;
    }

    public function persistent(): array
    {
        return $this->persistent;
    }

    public function runtime(): array
    {
        return $this->runtime;
    }

    public function effective(): array
    {
        return $this->effective;
    }

    public function setPersistent(array $config): void
    {
        $this->persistent = $config;
    }

    public function mergeRuntime(array $config): void
    {
        $this->runtime = \array_replace_recursive($this->runtime, $config);
    }

    public function clearRuntime(): void
    {
        $this->runtime = [];
    }

    /** 由持久配置 + 运行时覆盖重算有效配置。 */
    public function rebuild(): array
    {
        $baseConfig = $this->persistent ?: $this->defaultConfig;
        $this->effective = $this->runtime === []
            ? $baseConfig
            : \array_replace_recursive($baseConfig, $this->runtime);

        return $this->effective;
    }

    public function remembered(string $name): mixed
    {
        return $this->hasGetConfig[$name] ?? null;
    }

    public function clearRemembered(): void
    {
        $this->hasGetConfig = [];
    }

    /**
     * Include env.php avoiding sticky OPcache entries that survive a peer process rewrite.
     *
     * @return array<string, mixed>|null
     */
    public function includeEnvFileFresh(string $path): ?array
    {
        $real = \realpath($path) ?: $path;
        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($real, true);
        }
        \clearstatcache(true, $real);

        $tmpDir = \dirname($real);
        $tmp = $tmpDir . \DIRECTORY_SEPARATOR . '.env.reload.' . \getmypid() . '.' . \str_replace('.', '', (string)\microtime(true)) . '.php';
        if (!@\copy($real, $tmp)) {
            $included = include $real;
            return \is_array($included) ? $included : null;
        }

        try {
            if (\function_exists('opcache_invalidate')) {
                @\opcache_invalidate($tmp, true);
            }
            $included = include $tmp;
            return \is_array($included) ? $included : null;
        } finally {
            @\unlink($tmp);
        }
    }

    /** @return resource|false */
    public function acquireWriteLock()
    {
        $lock = @\fopen($this->envFile() . '.lock', 'c+b');
        if (!\is_resource($lock)) {
            return false;
        }
        if (!@\flock($lock, \LOCK_EX)) {
            \fclose($lock);
            return false;
        }
        return $lock;
    }

    /**
     * Return null for an existing empty/invalid file so a writer cannot silently
     * replace local deployment settings with framework defaults.
     *
     * @return array<string, mixed>|null
     */
    public function readPersistentConfigForWrite(): ?array
    {
        if (!\is_file($this->envFile())) {
            return [];
        }
        if ((int) @\filesize($this->envFile()) <= 0) {
            return null;
        }

        try {
            $config = include $this->envFile();
        } catch (\Throwable) {
            return null;
        }

        return \is_array($config) ? $config : null;
    }

    public function assignValue(array &$config, string $key, mixed $value): void
    {
        if (!\str_contains($key, '.')) {
            $config[$key] = $value;
            return;
        }

        $keys = \explode('.', $key);
        $lastKey = \array_pop($keys);
        $cursor = &$config;
        foreach ($keys as $segment) {
            if (!isset($cursor[$segment]) || !\is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }
        $cursor[$lastKey] = $value;
    }

    /**
     * Stage a complete PHP config next to the target, flush it, then atomically
     * replace the target. Readers therefore observe either the old or new file,
     * never a file truncated by an opening "w" mode.
     *
     * @param array<string, mixed> $config
     */
    public function writeConfigFileAtomically(array $config, string $targetPath): bool
    {
        $directory = \dirname($targetPath);
        $permissions = @\fileperms($targetPath);
        $owner = @\fileowner($targetPath);
        $group = @\filegroup($targetPath);

        $temporaryPath = @\tempnam($directory, '.env.php.');
        if (!\is_string($temporaryPath) || $temporaryPath === '') {
            return false;
        }

        $handle = @\fopen($temporaryPath, 'wb');
        if (!\is_resource($handle)) {
            @\unlink($temporaryPath);
            return false;
        }

        $text = '<?php return ' . w_var_export($config, true) . ';';
        $written = 0;
        $length = \strlen($text);
        $writeSucceeded = true;
        try {
            while ($written < $length) {
                $bytes = @\fwrite($handle, \substr($text, $written));
                if (!\is_int($bytes) || $bytes <= 0) {
                    $writeSucceeded = false;
                    break;
                }
                $written += $bytes;
            }
            if ($writeSucceeded && !@\fflush($handle)) {
                $writeSucceeded = false;
            }
            if ($writeSucceeded && \function_exists('fsync') && !@\fsync($handle)) {
                $writeSucceeded = false;
            }
        } finally {
            \fclose($handle);
        }

        if (!$writeSucceeded) {
            @\unlink($temporaryPath);
            return false;
        }

        if (\is_int($owner)) {
            @\chown($temporaryPath, $owner);
        }
        if (\is_int($group)) {
            @\chgrp($temporaryPath, $group);
        }
        if (\is_int($permissions)) {
            @\chmod($temporaryPath, $permissions & 0777);
        }
        if (!@\rename($temporaryPath, $targetPath)) {
            @\unlink($temporaryPath);
            return false;
        }

        // Atomic replacement changes the inode while retaining the same path.
        // Long-lived workers and CLI test processes may otherwise keep serving
        // the previously compiled env.php from OPcache immediately after write.
        \clearstatcache(true, $targetPath);
        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($targetPath, true);
        }

        return true;
    }
}
