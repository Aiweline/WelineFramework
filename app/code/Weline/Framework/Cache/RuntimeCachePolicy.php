<?php

declare(strict_types=1);

namespace Weline\Framework\Cache;

use Weline\Framework\App\Env;

final class RuntimeCachePolicy implements \Weline\Framework\Runtime\ProcessSharedInterface
{
    public function ttl(string $path, int $default, int $min = 1, int $max = 86400): int
    {
        $value = $this->value($path, $default);
        if ($value === '' || !is_numeric($value)) {
            $value = $default;
        }
        return max($min, min($max, (int)$value));
    }

    public function secondsFloat(string $path, float $default, float $min = 0.001, float $max = 5.0): float
    {
        $value = $this->value($path, $default);
        if ($value === '' || !is_numeric($value)) {
            $value = $default;
        }
        return max($min, min($max, (float)$value));
    }

    public function memoryOptions(array $options = []): array
    {
        $configured = $this->configuredMemoryOptions();
        $options['connect_timeout'] = $configured['connect_timeout'] ?? 0.08;
        $options['timeout'] = $configured['timeout'] ?? 0.12;
        $options['acquire_timeout'] = $configured['acquire_timeout'] ?? 0.08;
        return $options;
    }

    /**
     * Explicit cache.runtime_policy.memory overrides only (no built-in
     * defaults). Shared-state clients that have their own base budgets merge
     * these without being tightened to this class's dev-oriented defaults.
     *
     * @return array{connect_timeout?:float,timeout?:float,acquire_timeout?:float}
     */
    public function configuredMemoryOptions(): array
    {
        $cacheConfig = (array)Env::getInstance()->getConfig('cache');
        $memory = \is_array($cacheConfig['runtime_policy']['memory'] ?? null)
            ? $cacheConfig['runtime_policy']['memory']
            : [];
        $options = [];
        foreach (['connect_timeout', 'timeout', 'acquire_timeout'] as $key) {
            if (isset($memory[$key]) && \is_numeric($memory[$key])) {
                $options[$key] = \max(0.001, \min(5.0, (float)$memory[$key]));
            }
        }
        return $options;
    }

    private function value(string $path, mixed $default): mixed
    {
        $cacheConfig = (array)Env::getInstance()->getConfig('cache');
        $value = is_array($cacheConfig['runtime_policy'] ?? null) ? $cacheConfig['runtime_policy'] : [];
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }
}
