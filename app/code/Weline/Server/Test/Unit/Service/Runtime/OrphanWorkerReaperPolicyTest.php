<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Runtime\OrphanWorkerReaperPolicy;

/**
 * 孤儿 worker 收割策略测试（Master 侧防御纵深兜底）。
 *
 * 生产事故证据（2026-12-15 pb4a2ecba）：
 *   pid=550022 出生即 ipc_connect_failed（worker_ssl 当时无耗尽退出），
 *   从未注册进 Master 控制面，drain 链/存活审计都按注册表驱动、天然够不着，
 *   空转 4h43m+。Master 重启场景同理：内存注册表全丢，旧 worker 成永久孤儿。
 *
 * 判据（本测试锁定，宁可漏杀不可错杀）：
 *   1. cmdline 匹配本实例 worker 进程名（跨实例绝对不碰）；
 *   2. pid 不在 Master 注册表（注册表内的一律视为受管，哪怕状态异常）；
 *   3. 进程年龄 >= 宽限（默认 1200s，远大于滚动重启全链时长）；
 *   4. 必须在连续两轮扫描中都被判为候选（第一轮只记录目击），
 *      防止「扫描瞬间恰好注册在途」的竞态误杀。
 */
final class OrphanWorkerReaperPolicyTest extends TestCase
{
    private const INSTANCE = 'pb4a2ecba';
    private const GRACE = 1200;

    private function proc(int $pid, int $ppid, int $ageSeconds, string $cmdline): array
    {
        return ['pid' => $pid, 'ppid' => $ppid, 'age_seconds' => $ageSeconds, 'cmdline' => $cmdline];
    }

    private function orphanCmdline(): string
    {
        return 'php /www/wwwroot/site/bin/../app/code/Weline/Server/bin/worker_ssl.php '
            . 'weline-wls-worker-ssl-default-' . self::INSTANCE . ' --port=16314';
    }

    public function testUnregisteredAgedWorkerIsCandidate(): void
    {
        $procs = [$this->proc(550022, 1, 16000, $this->orphanCmdline())];
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        // 第一轮：只目击不杀
        self::assertSame([], $plan['kill']);
        self::assertArrayHasKey(550022, $plan['sightings']);
        // 第二轮（下一周期）：仍在候选集 → 收割
        $plan2 = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], $plan['sightings'], 1060.0, self::GRACE);
        self::assertSame([550022], $plan2['kill']);
    }

    public function testRegisteredPidIsNeverReaped(): void
    {
        $procs = [$this->proc(550022, 1, 16000, $this->orphanCmdline())];
        // 第一轮目击
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        // 第二轮：该 pid 已注册（即便高龄+曾目击）→ 除名且不杀
        $plan2 = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [550022 => true], $plan['sightings'], 1060.0, self::GRACE);
        self::assertSame([], $plan2['kill'], '注册表内的 pid 一律受管，永不收割');
        self::assertArrayNotHasKey(550022, $plan2['sightings'], '已注册进程应退出目击表');
    }

    public function testYoungProcessIsNotCandidate(): void
    {
        // 启动 5 分钟的新 worker：滚动重启补位/慢启动合法窗口内
        $procs = [$this->proc(999, 68064, 300, $this->orphanCmdline())];
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        self::assertSame([], $plan['kill']);
        self::assertArrayNotHasKey(999, $plan['sightings'], '未超宽限的进程不进目击表');
    }

    public function testOtherInstanceWorkerIsNeverTouched(): void
    {
        $foreign = 'php worker_ssl.php weline-wls-worker-ssl-default-amayum --port=16555';
        $procs = [$this->proc(777, 1, 99999, $foreign)];
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        self::assertSame([], $plan['kill']);
        self::assertSame([], $plan['sightings'], '跨实例进程绝对不进入任何收割簿记');
    }

    public function testNonWorkerProcessIsIgnored(): void
    {
        $procs = [
            $this->proc(555, 1, 99999, 'php /www/wwwroot/site/app/code/Weline/Server/bin/session_server.php 127.0.0.1'),
            $this->proc(556, 1, 99999, 'weline-wls-master --name=weline-wls-master-default-' . self::INSTANCE),
            $this->proc(557, 1, 99999, 'php artisan queue:work'),
        ];
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        self::assertSame([], $plan['sightings'], 'session_server/master/无关进程不得进目击表');
    }

    public function testSightingDropsWhenProcessDisappears(): void
    {
        $procs = [$this->proc(550022, 1, 16000, $this->orphanCmdline())];
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        self::assertArrayHasKey(550022, $plan['sightings']);
        // 第二轮进程已自然退出（D1 修复后自退）→ 目击表清空，不杀不存在的东西
        $plan2 = OrphanWorkerReaperPolicy::planReap([], self::INSTANCE, [], $plan['sightings'], 1060.0, self::GRACE);
        self::assertSame([], $plan2['kill']);
        self::assertSame([], $plan2['sightings']);
    }

    public function testFrontendWorkerVariantAlsoMatches(): void
    {
        $cmdline = 'php worker.php weline-wls-worker-default-' . self::INSTANCE . ' --port=16312';
        $procs = [$this->proc(12345, 1, 16000, $cmdline)];
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        self::assertArrayHasKey(12345, $plan['sightings'], '非 ssl 的 frontend worker 变体也应纳入收割面');
    }

    public function testReapListIsSortedDeterministic(): void
    {
        $procs = [
            $this->proc(550022, 1, 16000, $this->orphanCmdline()),
            $this->proc(550020, 1, 17000, $this->orphanCmdline()),
        ];
        $plan = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], [], 1000.0, self::GRACE);
        $plan2 = OrphanWorkerReaperPolicy::planReap($procs, self::INSTANCE, [], $plan['sightings'], 1060.0, self::GRACE);
        self::assertSame([550020, 550022], $plan2['kill'], '收割名单必须按 pid 排序保证日志/测试确定性');
    }
}
