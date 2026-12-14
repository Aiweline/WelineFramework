<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Warmup;

/**
 * 启动产物内存层：把文件层产物发布到 WLS 共享内存服务，worker 启动直接取。
 *
 * 内存服务不可用（未启动/连接失败）时全部降级为未命中，绝不影响启动。
 */
final class WarmupMemoryTier
{
    private const NAMESPACE_NAME = 'warmup';
    private const DEFAULT_TTL = 86400;

    private ?object $service = null;
    private bool $unavailable = false;

    public function __construct(private readonly ?object $injectedService = null)
    {
    }

    /**
     * @return array<string,mixed>|null
     */
    public function get(string $task, string $key): ?array
    {
        $service = $this->service();
        if ($service === null) {
            return null;
        }
        try {
            $value = $service->get(self::NAMESPACE_NAME, $task . ':' . $key);

            return \is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $artifact
     */
    public function put(string $task, string $key, array $artifact): bool
    {
        $service = $this->service();
        if ($service === null) {
            return false;
        }
        try {
            return (bool)$service->set(self::NAMESPACE_NAME, $task . ':' . $key, $artifact, self::DEFAULT_TTL);
        } catch (\Throwable) {
            return false;
        }
    }

    private function service(): ?object
    {
        if ($this->unavailable) {
            return null;
        }
        if ($this->service !== null) {
            return $this->service;
        }
        if ($this->injectedService !== null) {
            return $this->service = $this->injectedService;
        }
        $class = 'Weline\\Server\\Shared\\Service\\SharedMemoryService';
        if (!\class_exists($class)) {
            $this->unavailable = true;

            return null;
        }
        try {
            // 连接池 min_idle=0：此处只构造客户端，不建 TCP。
            $this->service = new $class();
        } catch (\Throwable) {
            $this->unavailable = true;

            return null;
        }

        return $this->service;
    }
}
