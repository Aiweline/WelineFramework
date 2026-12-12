<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

/**
 * 数据库配置选择与沙盒覆盖。
 *
 * 单一职责：只负责 db 配置选择与沙盒覆盖；配置由回调读取。
 * Env::getDbConfig() 保留为非 final 门面，保证 Weline\Api\App\Env 可继续覆写。
 */
final class DbConfig
{
    private bool $sandboxOverride = false;

    /**
     * @param \Closure():array<string,mixed> $config
     * @param array<string,mixed> $defaultDb
     */
    public function __construct(
        private readonly \Closure $config,
        private readonly array $defaultDb = [],
    ) {
    }

    public function getDbConfig(): array
    {
        $config = ($this->config)();
        if ($this->isSandboxMode()) {
            $sandboxDb = $config['sandbox_db'] ?? [];
            if ($sandboxDb) {
                return $sandboxDb;
            }
            // 仅显式沙盒隔离开发允许回退 SQLite
            return [
                'type' => 'sqlite',
                'path' => BP . 'sandbox.db.sqlite',
            ];
        }
        $dbConfig = $config['db'] ?? [];
        if ($dbConfig) {
            return $dbConfig;
        }

        // 主运行时默认 PostgreSQL；SQLite 只能由 sandbox_db 或显式配置启用
        return $this->defaultDb;
    }

    /** 强制开启沙盒模式（针对当前请求）。 */
    public function enableSandboxMode(): void
    {
        $this->sandboxOverride = true;
    }

    /** 关闭沙盒模式强制（针对当前请求）。 */
    public function disableSandboxMode(): void
    {
        $this->sandboxOverride = false;
    }

    /** 判断当前是否处于沙盒模式（包含业务强制）。 */
    public function isSandboxMode(): bool
    {
        return $this->sandboxOverride || (\defined('SANDBOX') && SANDBOX);
    }
}
