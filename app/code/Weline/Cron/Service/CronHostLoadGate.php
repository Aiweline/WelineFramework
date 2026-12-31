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
     * 高负载豁免白名单：即使超阈值也必须执行的哨兵任务（execute_name）。
     *
     * 2026-11-26 长安汉服事故：主机负载 95-130% 期间，cron 整轮跳过导致
     * 「证书续签 / 站点健康检查 / 攻击监控 / 错误扫描」全部停摆。这些任务
     * 本身很轻（扫文件、发通知、健康 probe），不会加重负载，但不跑就会站死证死。
     *
     * 不在白名单的批量任务（SEO、i18n、feed、pixel、翻译等）超阈值时仍被 shed。
     */
    private const EXEMPT_EXECUTE_NAMES = [
        'server_certificate_auto_renew',
        'server_attack_signal_monitor',
        'websites_operations_maintenance',
        'websites_pool_certificate_maintenance',
        'websites_certificate_health_daily',
        'bt_server_health_check',
        'wls_error_scanner',
        'process_gc',
        // 生产任务行的 execute_name 是注册时刻的历史快照，不随 cron 类
        // execute_name() 返回值演进——changanhanfu 生产实证（2026-11-30 直查
        // w_weline_cron_task）：攻击监控与错误扫描两行存的是中文注册名而非
        // 类当前返回的 snake_case。两侧都列，否则这两个哨兵在 shed 模式照死。
        '攻击信号监控',
        'wls错误扫描',
        // D-FW-23b：固化排水是「降负载机制」而非负载源——槽位 bake 落盘后
        // 类目/产品/购物车/checkout 恢复 FPC 可发布，直接掐断 SSR 风暴的根。
        // 若它被 shed：固化风暴推高负载 → 排水被杀 → 风暴继续推高负载
        // （2026-11-29 生产实证的死亡螺旋）。它与哨兵任务同属「不跑站就死」类。
        'theme_layout_solidify_drain',
        // 2026-12-01 R121 立法：agent_schedule_runner 是用户显式承诺的派单器
        // 而非批量负载源——用户配置的「每天 08:30 生产视频」这类定时承诺，
        // 在宿主高负载窗口（实测负载 78-105% 持续整个下午）会被 shed 静默跳票，
        // 用户零感知（无告警无失败记录，next_run_at 从未到期语义下连「错过」
        // 都不留痕）。它与 SEO/i18n 批量任务的本质差异：批量任务晚跑一轮只是
        // 延迟，承诺型调度错过就是违约。派单器本身很轻（DB 扫行+引擎 invoke），
        // 重的是下游 LLM/工具工作——那部分有自己的超时/熔断/并发护栏（BUG-65）
        // 控制爆炸半径，不应由 shed 这层违约换稳。
        'agent_schedule_runner',
        // 2026-12-04 BUG-354 根治立法：theme_layout_origin_watch 是静态镜像的
        // 「自愈机制」而非负载源——nginx try_files 命中陈旧叶即永不回源
        // （mirrorAfterResolve 逻辑自锁），它是 dev/prod 静态资产唯一的主动
        // 重发通道。若它被 shed：镜像叶陈旧 → JS/CSS 迭代部署链失效 → dev
        // 验收全部读到化石版本（BUG-353 验收初判假失败的直接元凶）。它与
        // solidify_drain 同属「不跑链就死」类：扫描是只读 stat+哈希对比，
        // 无变化时零写零网络，不加重负载。
        'theme_layout_origin_watch',
        // 2026-12-31 部署链路哨兵：deploy_webhook_expect/drain 是 tag 部署的唯一入口，
        // 不跑 = 永远不部署。它们极轻（ls-remote + 入队 / 消费队列），不加重负载，
        // 属「不跑链就死」哨兵同级。生产 execute_name 为 snake_case（类当前返回值）。
        'deploy_webhook_expect',
        'deploy_webhook_drain',
    ];

    /**
     * 判断 execute_name 是否在高负载豁免白名单内。
     */
    public function isExempt(string $executeName): bool
    {
        // 双侧归一：输入与名单同转小写比对（名单内中文条目不受 strtolower 影响，
        // 原位保留）；名单条目本身写入时即小写/中文形态，无需逐次再转。
        return \in_array(\strtolower(\trim($executeName)), self::EXEMPT_EXECUTE_NAMES, true);
    }

    /**
     * @param null|\Closure(): ?array{cores?:int,load1?:float} $loadSampleProvider 仅测试使用；返回 null 表示取不到样本
     */
    public function __construct(
        private ?ConfigReader $reader = null,
        private readonly ?\Closure $loadSampleProvider = null,
        private readonly ?int $maxPercentOverride = null,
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
    private static function detectCores(): int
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
