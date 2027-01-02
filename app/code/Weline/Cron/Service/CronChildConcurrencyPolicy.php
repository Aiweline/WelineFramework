<?php

declare(strict_types=1);

namespace Weline\Cron\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Api\ConfigReader;

/**
 * 受管子进程并发闸：自动调度轮限制「同一时刻在跑的 cron 子进程数」。
 *
 * 背景（2027-01-02 长安汉服 503 事故实证）：MariaDB/MySQL 下每个到期任务都独立
 * spawn 一个整框架 PHP 进程（原先为满足「每分钟都跑」去掉了软闸）。2 核机器上
 * 同时常驻 20–31 个 `cron:task:run -process`，CPU 长期饱和（load 21–22），
 * 前端 WLS worker 拿不到 CPU → worker→master IPC 握手超时、READY 槽位不足 →
 * dispatcher 准入排队超时 → `x-wls-admission: timeout` 503。
 *
 * 与旧软闸的差别：这里限的是「同时在跑的子进程数」，不是「本轮可派发任务数」。
 * 超限的任务保持 due 状态顺延到下一轮，不会像旧软闸那样让每分钟到期任务永远
 * 抢不到名额（那正是软闸被移除的原因）。
 */
final class CronChildConcurrencyPolicy
{
    public const MODULE = 'Weline_Cron';
    public const AREA = ConfigReader::area_BACKEND;
    /** 后台可配：0 = 不限并发（回滚开关）；不配则按核数自适应。 */
    public const KEY_MAX_CHILDREN = 'cron/concurrency/max_children';
    public const UNLIMITED = 0;
    private const MIN_CAP = 2;
    /** 读不到配置时的哨兵：与「显式配 0」区分。 */
    private const UNSET = -1;

    public function __construct(
        private ?ConfigReader $reader = null,
        private readonly ?int $capOverride = null,
        private readonly ?int $coresOverride = null,
    ) {
    }

    /** 有效并发上限；0 表示不限。 */
    public function cap(): int
    {
        return $this->capOverride ?? $this->configuredCap();
    }

    /** @param int $runningChildren 本轮派发前已在跑（status=RUNNING）的子进程数 */
    public function allows(int $runningChildren): bool
    {
        $cap = $this->cap();

        return $cap <= self::UNLIMITED || $runningChildren < $cap;
    }

    /** 未配置时的自适应默认：每 4 核允许 1 个并发子进程，至少 2（8 核 → 2）。
     *
     * 不要按「核数」给满：子进程是整框架冷启动，会和前端 WLS worker 抢 CPU。
     * 5 站同机时按站点各自计数，总额 = 站数 × cap，必须留出 Web 的余量。
     */
    public static function defaultCap(int $cores): int
    {
        return \max(self::MIN_CAP, (int)\ceil(\max(1, $cores) / 4));
    }

    private function configuredCap(): int
    {
        try {
            $value = ($this->reader ??= ObjectManager::getInstance(ConfigReader::class))->get(
                self::KEY_MAX_CHILDREN,
                self::MODULE,
                self::AREA,
                self::UNSET,
                ConfigReader::SCOPE_GLOBAL,
            );
        } catch (\Throwable) {
            $value = self::UNSET;
        }
        if (\is_numeric($value) && (int)$value >= self::UNLIMITED) {
            return (int)$value;
        }

        return self::defaultCap($this->coresOverride ?? CronHostLoadGate::detectCores());
    }
}
