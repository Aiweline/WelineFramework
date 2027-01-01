<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * SSH 瞬时故障有界重试策略（纯静态、可单测，参照 WorkerIpcReconnectPolicy 既有模式）。
 *
 * 背景（2026-12-31 changanhanfu FPC 预热推送事故）：
 * 远端 sshd 因资源耗尽（磁盘 99%）拒连约两小时，一次瞬时故障
 * （Connection refused / Connection timed out）即把整个预热任务失败关闭，
 * 不重试、无诊断——任务原因只剩 remote_user_detect_failed 一个不透明串。
 *
 * 策略：
 *  - 白名单签名命中才重试：只重试已知可短期自愈的网络层瞬时故障；
 *    未知错误按永久故障处理，立即失败关闭，不浪费重试窗口（fail-closed）；
 *  - 重试次数有硬上限 MAX_RETRIES + 指数退避，worker 生命周期有界；
 *  - 纯静态函数、无副作用，可直接单测。
 */
final class FpcWarmSshRetryPolicy
{
    /** 重试次数硬上限：超过即按永久故障失败关闭，worker 生命周期有界。 */
    public const MAX_RETRIES = 2;

    /** 首次重试退避基数（秒）。 */
    private const BACKOFF_BASE_SECONDS = 30;

    /** 退避倍数：第 n 次重试退避 = 基数 * 倍数^(n-1)，即 30s → 120s → 480s。 */
    private const BACKOFF_FACTOR = 4;

    /**
     * 瞬时签名白名单（大小写敏感子串匹配）。
     * 覆盖 ssh/rsync 网络层可短期自愈的瞬时故障；未列出的错误一律不重试。
     * 形态与 FpcWarmSshLaneService 产出的错误串对齐（rsync_failed:exit255:...、
     * remote_user_detect_failed:exit255:... 等内嵌 ssh 原始诊断）。
     */
    private const TRANSIENT_SIGNATURES = [
        'Connection refused',
        'Connection timed out',
        'Connection reset',
        'Connection closed by',
        'No route to host',
        'Network is unreachable',
        'ssh: connect to host',
        'rsync_failed:exit255',
    ];

    /** 错误串是否命中瞬时签名。空串不命中（fail-closed）。 */
    public static function isTransient(string $error): bool
    {
        if ($error === '') {
            return false;
        }
        foreach (self::TRANSIENT_SIGNATURES as $sig) {
            if (\str_contains($error, $sig)) {
                return true;
            }
        }

        return false;
    }

    /** 是否应重试：命中瞬时签名 且 重试次数未达硬上限。 */
    public static function shouldRetry(string $error, int $retriesUsed): bool
    {
        return self::isTransient($error) && $retriesUsed < self::MAX_RETRIES;
    }

    /** 第 n 次重试（1 基）的退避秒数：30 / 120 / 480 … 纯函数，不与 MAX_RETRIES 耦合。 */
    public static function backoffSeconds(int $retry): int
    {
        return (int)\round(self::BACKOFF_BASE_SECONDS * (self::BACKOFF_FACTOR ** ($retry - 1)));
    }
}