<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeControlBroadcasterInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;

/**
 * 维护模式读/写/缓存。
 *
 * 单一职责：只负责维护模式状态；配置由回调读取，重建由回调通知。
 * Env::checkMaintenanceMode()/refreshMaintenanceCache()/setRuntimeMaintenanceMode() 保留为门面。
 */
final class MaintenanceGate
{
    /** 维护模式缓存刷新间隔（秒），可被 wls.maintenance_check_interval 覆盖。 */
    private const CHECK_INTERVAL = 1.0;

    private static ?bool $cached = null;

    private static float $lastCheck = 0.0;

    private ?bool $override = null;

    private float $overrideUntil = 0.0;

    /**
     * @param \Closure():array<string,mixed> $config
     * @param \Closure():void $onOverrideExpired
     */
    public function __construct(
        private readonly \Closure $config,
        private readonly \Closure $onOverrideExpired,
    ) {
    }

    public function isMaintenance(): bool
    {
        $now = \microtime(true);

        if ($this->override !== null) {
            if ($this->override && $this->overrideUntil > 0.0 && $now > $this->overrideUntil) {
                $this->override = null;
                $this->overrideUntil = 0.0;
                ($this->onOverrideExpired)();
            } else {
                self::$cached = $this->override;
                self::$lastCheck = $now;

                return self::$cached;
            }
        }

        $config = ($this->config)();
        $interval = ($config['wls'] ?? [])['maintenance_check_interval'] ?? self::CHECK_INTERVAL;

        if (self::$cached !== null && ($now - self::$lastCheck) < $interval) {
            return self::$cached;
        }

        self::$lastCheck = $now;

        if (Runtime::isPersistent()) {
            try {
                $maintenanceMode = $this->broadcaster()?->maintenanceMode();
            } catch (\Throwable) {
                $maintenanceMode = null;
            }
            if (\is_bool($maintenanceMode)) {
                self::$cached = $maintenanceMode;

                return self::$cached;
            }
        }

        // IPC 查询失败时，不再使用文件标志，退回到当前配置值（通常来自 env.php）
        self::$cached = (bool)($config['system']['maintenance'] ?? $config['maintenance'] ?? false);

        return self::$cached;
    }

    /**
     * 本进程短期覆盖维护模式（120 秒），避免旧 Worker 在维护关闭后长期返回维护页。
     */
    public function setOverride(bool $enabled): void
    {
        $now = \microtime(true);
        $this->override = $enabled;
        $this->overrideUntil = $enabled ? ($now + 120.0) : 0.0;
        self::$cached = $enabled;
        self::$lastCheck = $now;
    }

    public function clearOverride(): void
    {
        $this->override = null;
        $this->overrideUntil = 0.0;
    }

    /** IPC 已确认控制面状态：只更新本地缓存，不建立本进程覆盖。 */
    public function noteExternalState(bool $enabled): void
    {
        self::$cached = $enabled;
        self::$lastCheck = \microtime(true);
    }

    /** 强制刷新维护模式缓存（用于接收到 SIGUSR2 信号时）。 */
    public static function refresh(): void
    {
        self::$cached = null;
        self::$lastCheck = 0.0;
    }

    private function broadcaster(): ?RuntimeControlBroadcasterInterface
    {
        $provider = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(RuntimeControlBroadcasterInterface::class);

        return $provider instanceof RuntimeControlBroadcasterInterface ? $provider : null;
    }
}
