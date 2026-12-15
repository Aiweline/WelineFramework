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
    /**
     * 该 preflight 失败是否可计入「过渡态滞后」。
     *
     * 只有 registered 态的 tls_worker_transition_in_progress 可计数：
     * - starting：有界合法启动过渡（startupTimeout 内），计入会误杀正常启动。
     * - draining/stopping：有界排水/停机（hard deadline 兜底），不由本机制管。
     * - 其它 code：capability 缺失 / 身份未验证 / 无 IPC 等各有处置语义，
     *   不属于「READY 半转换陷阱」，不计入。
     */
    public static function countablePreflightWedge(string $code, string $state): bool
    {
        return $code === 'tls_worker_transition_in_progress'
            && $state === 'registered';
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
            if (!self::countablePreflightWedge($code, $state)) {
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
