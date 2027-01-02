<?php

declare(strict_types=1);

namespace Weline\Cron\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Api\ConfigReader;

/**
 * 主机负载闸门：只拦「自动调度整轮」，不拦显式运行。
 *
 * 判定口径：loadavg_1 / CPU 核数 × 100，超过后台 `cron/load/max_percent`（默认 70%）时，
 * crontab 触发的本轮调度直接跳过，不派子进程、不改任务行状态，下一轮重新判定。
 * 显式入口（-f / 指定任务名 / -p 受管子进程 / 后台手动 SSE）不经过本闸门。
 * 取不到负载样本（Windows 无 sys_getloadavg 等）时放行，避免「测不到就把调度停死」。
 */
final class CronHostLoadGate
{
    public const MODULE = 'Weline_Cron';
    public const AREA = ConfigReader::area_BACKEND;

    public const KEY_MAX_PERCENT = 'cron/load/max_percent';
    public const DEFAULT_MAX_PERCENT = 70;

    /**
     * 硬天花板：负载越过该百分比时，连「重哨兵」也 shed，只留极轻哨兵。
     *
     * 2027-01-02 长安汉服 503 事故：max_percent=70 只 shed 批量任务，而哨兵里的
     * deploy_webhook_expect(70% CPU)/deploy_webhook_drain(56%)/bt_server_health_check(49%)
     * 每个都是整框架冷启动；5 站 × 每分钟 × 多个哨兵同时在 2 核机上跑，负载自持在
     * load 22（1100%）。CPU 被吃干后前端 WLS worker→master IPC 握手超时、READY 不足，
     * dispatcher 准入排队超时 → `x-wls-admission: timeout` 503。硬天花板把这类
     * 「重哨兵」在极端负载下停掉，等负载回落再恢复（deploy 由 webhook 直投，不依赖轮询）。
     */
    public const KEY_HARD_MAX_PERCENT = 'cron/load/hard_max_percent';
    /** 越过即 shed 重哨兵。150% ≈ load1 = 1.5×核数：Web 机到这个水位前端已明显劣化。 */
    public const DEFAULT_HARD_MAX_PERCENT = 150;

    /**
     * 极轻哨兵：任何负载下都放行（纯文件/DB 小查询，不加重负载，不跑会站死）。
     */
    private const ALWAYS_EXECUTE_NAMES = [
        'server_certificate_auto_renew',
        'server_attack_signal_monitor',
        'wls_error_scanner',
        'process_gc',
        // 生产任务行的 execute_name 是注册时刻的历史快照（中文），两侧都列。
        '攻击信号监控',
        'wls错误扫描',
    ];

    /**
     * 重哨兵：正常高负载（> max_percent）仍放行，但越过硬天花板即 shed。
     * 它们都是整框架冷启动，本身即负载源。
     */
    private const BOUNDED_EXECUTE_NAMES = [
        'websites_operations_maintenance',
        'websites_pool_certificate_maintenance',
        'websites_certificate_health_daily',
        'bt_server_health_check',
        // 固化排水是「降负载机制」，但真到硬天花板时它每分钟一轮也在抢 CPU；
        // 停它一轮不会造成不可逆后果（下一轮继续），故归为重哨兵。
        'theme_layout_solidify_drain',
        'theme_layout_origin_watch',
        'agent_schedule_runner',
        'deploy_webhook_expect',
        'deploy_webhook_drain',
    ];

    /**
     * 判断 execute_name 是否在豁免白名单内。
     *
     * @param bool $hardCeiling 是否已越过硬天花板：越过时只放行「极轻哨兵」，
     *                          重哨兵（整框架冷启动的 deploy_webhook_expect/drain、
     *                          bt_server_health_check 等）也 shed。
     */
    public function isExempt(string $executeName, bool $hardCeiling = false): bool
    {
        // 双侧归一：输入与名单同转小写比对（名单内中文条目不受 strtolower 影响，
        // 原位保留）；名单条目本身写入时即小写/中文形态，无需逐次再转。
        $name = \strtolower(\trim($executeName));
        if (\in_array($name, self::ALWAYS_EXECUTE_NAMES, true)) {
            return true;
        }

        return !$hardCeiling && \in_array($name, self::BOUNDED_EXECUTE_NAMES, true);
    }

    /**
     * @param null|\Closure(): ?array{cores?:int,load1?:float} $loadSampleProvider 仅测试使用；返回 null 表示取不到样本
     */
    public function __construct(
        private ?ConfigReader $reader = null,
        private readonly ?\Closure $loadSampleProvider = null,
        private readonly ?int $maxPercentOverride = null,
        private readonly ?int $hardMaxPercentOverride = null,
    ) {
    }

    /**
     * 懒取配置读取器：容器对 `?ConfigReader $reader = null` 会注入 null，
     * 这里显式取实例，保证后台阈值真的被读到而不是永远走兜底常量。
     */
    private function reader(): ConfigReader
    {
        return $this->reader ??= ObjectManager::getInstance(ConfigReader::class);
    }

    public function maxPercent(): int
    {
        return \max(1, \min(100, $this->maxPercentOverride ?? $this->configuredMaxPercent()));
    }

    /** 硬天花板百分比（越过则连重哨兵一起 shed）；不受 maxPercent 的 100 上限约束。 */
    public function hardMaxPercent(): int
    {
        if ($this->maxPercentOverride !== null) {
            // 测试用覆盖：硬天花板默认取覆盖值（单测可同时驱动两档）。
            return \max(1, $this->hardMaxPercentOverride ?? $this->maxPercentOverride);
        }

        return \max(1, $this->hardMaxPercentOverride ?? $this->configuredHardMaxPercent());
    }

    /**
     * 当前负载是否已越过硬天花板。
     *
     * @param array{available:bool,percent:float,cores:int,load1:float} $measure
     */
    public function exceedsHardCeiling(array $measure): bool
    {
        return !empty($measure['available']) && (float)$measure['percent'] > (float)$this->hardMaxPercent();
    }

    private function configuredHardMaxPercent(): int
    {
        try {
            $value = $this->reader()->get(
                self::KEY_HARD_MAX_PERCENT,
                self::MODULE,
                self::AREA,
                self::DEFAULT_HARD_MAX_PERCENT,
                ConfigReader::SCOPE_GLOBAL,
            );
        } catch (\Throwable) {
            return self::DEFAULT_HARD_MAX_PERCENT;
        }
        if (\is_numeric($value) && (int)$value > 0) {
            return (int)$value;
        }

        return self::DEFAULT_HARD_MAX_PERCENT;
    }

    /**
     * 配置库不可用（未安装/未升级/无表）时按默认阈值继续，绝不让调度因读配置失败而停摆。
     */
    private function configuredMaxPercent(): int
    {
        try {
            $value = $this->reader()->get(
                self::KEY_MAX_PERCENT,
                self::MODULE,
                self::AREA,
                self::DEFAULT_MAX_PERCENT,
                ConfigReader::SCOPE_GLOBAL,
            );
        } catch (\Throwable) {
            return self::DEFAULT_MAX_PERCENT;
        }
        if (\is_int($value)) {
            return $value;
        }
        if (\is_numeric($value)) {
            return (int)$value;
        }

        return self::DEFAULT_MAX_PERCENT;
    }

    /**
     * @return array{available:bool,percent:float,cores:int,load1:float}
     */
    public function measure(): array
    {
        $sample = $this->loadSampleProvider !== null
            ? $this->normalizeSample(($this->loadSampleProvider)())
            : $this->hostSample();
        if ($sample === null) {
            return ['available' => false, 'percent' => 0.0, 'cores' => 1, 'load1' => 0.0];
        }

        // 不夹紧到 100%：报数要能看出「超了多少」（例：4 核 load1=20 即 500%）。
        return [
            'available' => true,
            'percent' => \round($sample['load1'] / $sample['cores'] * 100, 2),
            'cores' => $sample['cores'],
            'load1' => $sample['load1'],
        ];
    }

    /**
     * @return null|array{cores:int,load1:float}
     */
    private function hostSample(): ?array
    {
        if (!\function_exists('sys_getloadavg')) {
            return null;
        }
        $avg = \sys_getloadavg();
        if (!\is_array($avg) || !isset($avg[0]) || !\is_numeric($avg[0])) {
            return null;
        }

        return ['cores' => self::detectCores(), 'load1' => (float)$avg[0]];
    }

    /**
     * 宿主逻辑核数：macOS 没有 /proc/cpuinfo，必须走 sysctl，否则会退化成分母 1 把百分比放大 N 倍。
     */
    public static function detectCores(): int
    {
        foreach (['WLS_HOST_NPROC', 'WLS_CPU_NUM'] as $env) {
            $n = (int)(\getenv($env) ?: 0);
            if ($n > 0) {
                return $n;
            }
        }
        if (\function_exists('swoole_cpu_num')) {
            $n = (int)\swoole_cpu_num();
            if ($n > 0) {
                return $n;
            }
        }
        if (\is_readable('/proc/cpuinfo')) {
            $n = (int)\preg_match_all('/^processor\s*:/m', (string)\file_get_contents('/proc/cpuinfo'));
            if ($n > 0) {
                return $n;
            }
        }
        if (\PHP_OS_FAMILY === 'Windows') {
            $n = (int)(\getenv('NUMBER_OF_PROCESSORS') ?: 0);
            if ($n > 0) {
                return $n;
            }
        }
        foreach (['hw.logicalcpu', 'hw.ncpu'] as $key) {
            // crontab 的 PATH 通常只有 /usr/bin:/bin，sysctl 在 /usr/sbin，必须先试绝对路径。
            foreach (['/usr/sbin/sysctl -n ' . $key, 'sysctl -n ' . $key] as $command) {
                $n = (int)\trim((string)@\shell_exec($command . ' 2>/dev/null'));
                if ($n > 0) {
                    return $n;
                }
            }
        }

        return 1;
    }

    /**
     * @param null|array{cores?:int,load1?:float} $sample
     *
     * @return null|array{cores:int,load1:float}
     */
    private function normalizeSample(?array $sample): ?array
    {
        if ($sample === null) {
            return null;
        }

        return [
            'cores' => \max(1, (int)($sample['cores'] ?? 1)),
            'load1' => \max(0.0, (float)($sample['load1'] ?? 0.0)),
        ];
    }

    /**
     * 返回 null 表示可以自动运行；返回数组表示本轮应跳过（附实测值供日志使用）。
     *
     * @return null|array{percent:float,threshold:int,cores:int,load1:float}
     */
    public function blocksAutomation(): ?array
    {
        $sample = $this->measure();
        if (!$sample['available']) {
            return null;
        }
        $threshold = $this->maxPercent();
        if ($sample['percent'] <= $threshold) {
            return null;
        }

        return [
            'percent' => $sample['percent'],
            'threshold' => $threshold,
            'cores' => $sample['cores'],
            'load1' => $sample['load1'],
        ];
    }
}
