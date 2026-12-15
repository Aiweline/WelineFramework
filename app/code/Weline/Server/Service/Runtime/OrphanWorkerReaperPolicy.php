<?php
declare(strict_types=1);

namespace Weline\Server\Service\Runtime;

/**
 * 孤儿 worker 收割策略（纯静态、无副作用）。
 *
 * 背景（生产事故 2026-12-15 pb4a2ecba）：pid=550022 出生即 ipc_connect_failed，
 * 从未注册进 Master 控制面；drain 链、liveness 审计、滚动看门狗全部按注册表驱动，
 * 天然够不着未注册进程 → 空转 4h43m+。Master 非受控死亡重启后内存注册表全丢，
 * 同理产生永久孤儿。本策略只回答「杀谁」，进程枚举与信号投递由调用方（Master 侧）执行。
 *
 * 设计约束（宁可漏杀不可错杀）：
 * - 跨实例绝对不碰（实例名后缀精确匹配）；
 * - 注册表内的 pid 一律受管，状态再异常也由既有 drain/liveness 机制处置；
 * - 年龄宽限默认 1200s，覆盖滚动重启全链最长合法窗口；
 * - 两轮连续目击才收割，消除「扫描瞬间注册在途」竞态。
 */
final class OrphanWorkerReaperPolicy
{
    /**
     * 判定 cmdline 是否属于指定实例的业务 worker（frontend worker / ssl worker）。
     * session_server / memory_server / master / dispatcher 一律不匹配。
     */
    public static function isInstanceWorkerCmdline(string $cmdline, string $instanceName): bool
    {
        if ($instanceName === '') {
            return false;
        }
        $suffix = '-' . $instanceName;
        // 进程名形如 weline-wls-worker[-ssl]-default-<instance>，空格或结尾界定，
        // 防止 pb4a2ecba2 之类前缀误配。
        foreach (['weline-wls-worker-ssl-default', 'weline-wls-worker-default'] as $prefix) {
            $needle = $prefix . $suffix;
            $pos = \strpos($cmdline, $needle);
            if ($pos === false) {
                continue;
            }
            $after = \substr($cmdline, $pos + \strlen($needle), 1);
            if ($after === '' || $after === ' ' || $after === "\t") {
                return true;
            }
        }
        return false;
    }

    /**
     * 推进一轮收割计划。
     *
     * @param array<int,array{pid:int,ppid:int,age_seconds:int,cmdline:string}> $processes
     *        本机进程快照（由调用方枚举 /proc 或 ps 提供）。
     * @param string $instanceName 当前 Master 实例名
     * @param array<int,bool> $registeredPids 注册表内全部 pid（受管集合）
     * @param array<int,float> $sightings 上一轮目击表（pid => 首次目击 monotonic）
     * @param float $now 当前 monotonic 秒
     * @param int $graceSeconds 年龄宽限
     * @return array{kill: list<int>, sightings: array<int,float>}
     *         kill：本轮应 SIGTERM 的 pid（两轮连续目击且仍满足全部判据），按 pid 升序；
     *         sightings：推进后的目击表（进程消失/已注册/不再候选的条目已清除）。
     */
    public static function planReap(
        array $processes,
        string $instanceName,
        array $registeredPids,
        array $sightings,
        float $now,
        int $graceSeconds = 1200,
    ): array {
        $candidates = [];
        foreach ($processes as $proc) {
            $pid = (int)($proc['pid'] ?? 0);
            if ($pid <= 1) {
                continue;
            }
            if (isset($registeredPids[$pid])) {
                continue;
            }
            if ((int)($proc['age_seconds'] ?? 0) < $graceSeconds) {
                continue;
            }
            if (!self::isInstanceWorkerCmdline((string)($proc['cmdline'] ?? ''), $instanceName)) {
                continue;
            }
            $candidates[$pid] = true;
        }

        $nextSightings = [];
        $kill = [];
        foreach (\array_keys($candidates) as $pid) {
            $firstSeen = (float)($sightings[$pid] ?? 0.0);
            if ($firstSeen <= 0.0) {
                // 第一轮目击：只记账不杀。
                $nextSightings[$pid] = $now;
                continue;
            }
            // 连续两轮候选：判定为无人认领的孤儿，收割。
            $nextSightings[$pid] = $firstSeen;
            $kill[] = (int)$pid;
        }

        \sort($kill, SORT_NUMERIC);
        return ['kill' => $kill, 'sightings' => $nextSightings];
    }
}
