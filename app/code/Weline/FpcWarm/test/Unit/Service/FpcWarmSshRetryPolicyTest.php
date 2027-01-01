<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmSshRetryPolicy;

/**
 * SSH 瞬时故障有界重试策略契约（2026-12-31 changanhanfu 事故）：
 *
 * 事故：远端 sshd 因资源耗尽（磁盘 99%）拒连约两小时，一次瞬时故障
 * 即把整个预热任务失败关闭（132 页失败），且 detectRemoteUser 丢弃了
 * 全部 ssh 诊断，后台只剩 remote_user_detect_failed 一个不透明串。
 *
 * 契约钉住三件事：
 *  - 只有白名单瞬时签名才重试；未知/永久错误立即失败关闭不重试；
 *  - 重试次数有硬上限（MAX_RETRIES），worker 生命周期有界；
 *  - 退避指数增长（30s → 120s → 480s），给自愈留窗口而非无界等待。
 */
final class FpcWarmSshRetryPolicyTest extends TestCase
{
    public function testTransientSignaturesMatchNetworkFailures(): void
    {
        // 2026-12-31 changanhanfu 事故真实错误串（sshd 资源耗尽拒连/超时）
        self::assertTrue(FpcWarmSshRetryPolicy::isTransient(
            'remote_user_detect_failed:exit255:ssh: connect to host changanhanfu port 22: Connection refused'
        ));
        self::assertTrue(FpcWarmSshRetryPolicy::isTransient(
            'remote_user_detect_failed:exit255:ssh: connect to host changanhanfu port 22: Connection timed out'
        ));
        self::assertTrue(FpcWarmSshRetryPolicy::isTransient(
            'rsync_failed:exit255:ssh: connect to host changanhanfu port 22: Connection reset by peer'
        ));
        self::assertTrue(FpcWarmSshRetryPolicy::isTransient('ssh: connect to host x port 22: No route to host'));
        self::assertTrue(FpcWarmSshRetryPolicy::isTransient('Connection closed by remote host'));
    }

    public function testPermanentErrorsAreNotRetried(): void
    {
        // 配置/鉴权/磁盘类错误必须立即失败关闭，不浪费重试窗口
        self::assertFalse(FpcWarmSshRetryPolicy::isTransient('Permission denied (publickey)'));
        self::assertFalse(FpcWarmSshRetryPolicy::isTransient('remote_activate_failed:exit1:tar: unexpected EOF'));
        self::assertFalse(FpcWarmSshRetryPolicy::isTransient('activate_package_missing'));
        self::assertFalse(FpcWarmSshRetryPolicy::isTransient(''));
    }

    public function testShouldRetryIsBoundedAndTransientOnly(): void
    {
        $err = 'remote_user_detect_failed:exit255:ssh: connect to host changanhanfu port 22: Connection refused';
        self::assertTrue(FpcWarmSshRetryPolicy::shouldRetry($err, 0));
        self::assertTrue(FpcWarmSshRetryPolicy::shouldRetry($err, 1));
        // 硬上限：已重试 MAX_RETRIES 次后不再重试
        self::assertFalse(FpcWarmSshRetryPolicy::shouldRetry($err, FpcWarmSshRetryPolicy::MAX_RETRIES));
        self::assertFalse(FpcWarmSshRetryPolicy::shouldRetry($err, FpcWarmSshRetryPolicy::MAX_RETRIES + 1));
        // 永久错误无论重试计数多少都不重试
        self::assertFalse(FpcWarmSshRetryPolicy::shouldRetry('Permission denied (publickey)', 0));
    }

    public function testBackoffSecondsIsExponential(): void
    {
        self::assertSame(30, FpcWarmSshRetryPolicy::backoffSeconds(1));
        self::assertSame(120, FpcWarmSshRetryPolicy::backoffSeconds(2));
        self::assertSame(480, FpcWarmSshRetryPolicy::backoffSeconds(3));
    }

    public function testMaxRetriesIsHardCap(): void
    {
        // 硬约束：worker 生命周期必须有界，重试次数必须有硬上限
        self::assertSame(2, FpcWarmSshRetryPolicy::MAX_RETRIES);
    }
}