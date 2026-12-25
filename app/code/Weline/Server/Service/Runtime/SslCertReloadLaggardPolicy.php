<?php
declare(strict_types=1);

namespace Weline\Server\Service\Runtime;

/**
 * SSL_CERT_RELOAD preflight 过渡态滞后计数策略（纯静态、无副作用）。
 *
 * 背景（生产事故 2026-12-15 pb4a2ecba）：worker 卡在 registered 态
 * （READY 半转换陷阱）时，每次 reload 都在 preflight 阶段命中
 * tls_worker_transition_in_progress 并提前 return deferral——永远走不到
 * ACK 路径的 laggard 计数/替换机制，导致卡死 worker 11+ 小时无人替换
 * （生产日志单日 202 次 preflight deferred）。
 *
 * 本策略把「preflight 阶段哪些失败可计入滞后、计数如何推进、何时替换」
 * 的判定收口为纯函数，供 ServiceOrchestrator 在 preflight deferral 前调用；
 * 与 ACK 路径既有的 noteSslCertReloadDeferredLaggards 语义对齐（缺席重置、
 * 阈值触发），但计数面严格收窄到 registered 过渡态，避免误杀合法启动/排水。
 */
final class SslCertReloadLaggardPolicy
{
    /** 未上报 READY 的正常 bootstrap 宽限：Worker 冷启动/暖机可达 30–60s 以上。 */
    public const REGISTERED_BOOTSTRAP_MAX_AGE_SECONDS = 180.0;
    /** 已上报 READY 但卡在 registered 的半转换确认宽限。 */
    public const READY_REPORTED_TRANSITION_GRACE_SECONDS = 15.0;

    /**
     * 该 preflight 失败是否可计入「过渡态滞后」。
     *
     * 只有 registered 态的 tls_worker_transition_in_progress 且超过对应时间宽限可计数：
     * - 已上报 READY（ready_reported_at 非空）：超过半转换确认宽限才计入。
     * - 未上报 READY：仍处框架加载/bootstrap，registered_age 未超过宽限不计入。
     * - starting：有界合法启动过渡（startupTimeout 内），计入会误杀正常启动。
     * - draining/stopping：有界排水/停机（hard deadline 兜底），不由本机制管。
     * - 其它 code：capability 缺失 / 身份未验证 / 无 IPC 等各有处置语义，不计入。
     *
     * @param array<string,mixed> $context 兼容旧调用：缺省 ready_reported 键时保持原判定
     */
    public static function countablePreflightWedge(string $code, string $state, array $context = []): bool
    {
        if ($code !== 'tls_worker_transition_in_progress' || $state !== 'registered') {
            return false;
        }
        if (!\array_key_exists('ready_reported', $context)) {
            return true;
        }
        if (($context['ready_reported'] ?? false) === true) {
            return (float)($context['ready_wait_seconds'] ?? 0.0) >= self::READY_REPORTED_TRANSITION_GRACE_SECONDS;
        }

        return (float)($context['registered_age_seconds'] ?? 0.0) >= self::REGISTERED_BOOTSTRAP_MAX_AGE_SECONDS;
    }

    /**
     * 推进一轮 preflight 滞后计数。
     *
     * @param array<int,int> $counts 既有计数（client_id => 连续轮次）
     * @param array<int,array<string,mixed>> $failures 本轮 preflight 失败列表
     * @param int $threshold 连续多少轮后判定为滞后（返回替换名单）
     * @return array{counts: array<int,int>, laggards: list<int>}
     *         counts：推进后的计数表（缺席本轮 countable 集合的成员已重置移除）；
     *         laggards：达到阈值的 client_id 列表（调用方负责替换）。
     */
    public static function notePreflightRound(array $counts, array $failures, int $threshold): array
    {
        $seen = [];
        foreach ($failures as $failure) {
            if (!\is_array($failure)) {
                continue;
            }
            $clientId = (int)($failure['client_id'] ?? 0);
            if ($clientId < 1) {
                continue;
            }
            $code = (string)($failure['code'] ?? '');
            $state = (string)($failure['state'] ?? '');
            if (!self::countablePreflightWedge($code, $state, $failure)) {
                continue;
            }
            $seen[$clientId] = true;
            $counts[$clientId] = (int)($counts[$clientId] ?? 0) + 1;
        }

        // 缺席本轮 countable 集合的成员（恢复 READY / 转入合法过渡 / 被替换）
        // 计数重置——与 ACK 路径「恢复健康即清零」语义一致，防止跨代际残留。
        foreach (\array_keys($counts) as $clientId) {
            if (!isset($seen[$clientId])) {
                unset($counts[$clientId]);
            }
        }

        $laggards = [];
        foreach ($counts as $clientId => $count) {
            if ($count >= $threshold) {
                $laggards[] = (int)$clientId;
            }
        }

        return ['counts' => $counts, 'laggards' => $laggards];
    }
}
