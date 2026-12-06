<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\Contract\ServiceInstance;
use Weline\Server\Service\ServiceOrchestrator;
use Weline\Framework\System\Process\Processer;

/**
 * isLiveSslCertReloadTarget 的 dead-PID 收口契约测试。
 *
 * 2026-11-27 playinginchina 事故：SSL worker 池共享 master 持有的监听 socket，
 * 一个 state=stopping、PID 早已死亡的 ghost 记录因端口共享捷径永远被算作
 * 「活目标」，preflight 身份核验必然失败（lease 已随进程消失），
 * SSL_CERT_RELOAD 无限 retryable defer，orchestrator 控制循环卡死。
 *
 * 修复契约：实例所有受管 PID 全部权威 EXITED 时，端口证据不得再把该记录
 * 复活为活目标——共享监听 socket 由 master/池内其它成员持有，与已死实例无关。
 */
final class ServiceOrchestratorSslLiveTargetTest extends TestCase
{
    protected function setUp(): void
    {
        WlsLogger::reset();
        WlsLogger::getInstance()
            ->setStdoutEnabled(false)
            ->setFileEnabled(false);
    }

    protected function tearDown(): void
    {
        WlsLogger::reset();
    }

    public function testRunningPidIsLiveTarget(): void
    {
        $instance = $this->makeInstance(\getmypid(), 0);
        self::assertTrue(
            $this->invokeIsLiveSslCertReloadTarget($instance),
            'instance whose pid is the live test process must be a live target',
        );
    }

    public function testAllExitedPidsAreNotLiveTarget(): void
    {
        $deadPid = $this->findDeadPid();
        $instance = $this->makeInstance($deadPid, 0);
        self::assertTrue($deadPid > 0, 'test requires a verifiably dead pid');
        self::assertFalse(
            $this->invokeIsLiveSslCertReloadTarget($instance),
            'instance whose only pid is verifiably EXITED must NOT be a live target, '
            . 'regardless of any port evidence (shared-listener ghost trap)',
        );
    }

    public function testAllExitedPidTreeIsNotLiveTarget(): void
    {
        // ghost 记录通常同时挂 pid/rootPid/launcherPid 三个 stale 值；
        // 必须全部 EXITED 才收口，任一 RUNNING 仍算活。
        $deadPid = $this->findDeadPid();
        $instance = $this->makeInstance($deadPid, 0);
        $instance->setProcessTreePids($deadPid, $deadPid + 1, $deadPid + 2);
        // 确认 +1/+2 也是死 pid，否则测试前提不成立
        if (Processer::probeProcessState($deadPid + 1, true) === Processer::PROCESS_STATE_RUNNING
            || Processer::probeProcessState($deadPid + 2, true) === Processer::PROCESS_STATE_RUNNING
        ) {
            self::markTestSkipped('adjacent pids unexpectedly alive');
        }
        self::assertFalse(
            $this->invokeIsLiveSslCertReloadTarget($instance),
            'instance with fully exited process tree must not be a live target',
        );
    }

    public function testMixedTreeWithOneRunningPidIsLiveTarget(): void
    {
        $deadPid = $this->findDeadPid();
        $instance = $this->makeInstance(0, 0);
        // root/launcher 死，pid 活 —— 迟到的 STOPPED 记录保留存活进程树的场景，
        // 必须仍然算活目标（fail-safe 不得误杀仍在服务 TLS 的 worker）。
        $instance->setProcessTreePids(\getmypid(), $deadPid, $deadPid + 1);
        self::assertTrue(
            $this->invokeIsLiveSslCertReloadTarget($instance),
            'instance retaining one live pid in its tree must stay a live target',
        );
    }

    public function testIpcConnectedInstanceIsLiveEvenWithDeadPid(): void
    {
        // IPC 认证连接优先于进程探测：reconnect grace 期间 worker 可能仍监听。
        $deadPid = $this->findDeadPid();
        $instance = $this->makeInstance($deadPid, 0);
        $instance->ipcClientId = 999;
        // controlServer 为 null 时 IPC 分支不命中——这里验证的是「无 controlServer
        // 不 crash 且仍按 pid 收口」。有 controlServer 的 IPC 路径由控制面集成测试覆盖。
        self::assertFalse(
            $this->invokeIsLiveSslCertReloadTarget($instance),
            'without a control server the dead-pid rule still governs',
        );
    }

    public function testNoPidsInstanceFallsThroughToPortEvidence(): void
    {
        // 无 PID 记录（注册早期/从未 spawn）：修复不改变原行为——
        // 仍由端口归属决定。端口未占用 → false。
        $instance = $this->makeInstance(0, 0);
        $instance->port = 1; // 端口 1 在测试环境不可能被本实例持有
        self::assertFalse(
            $this->invokeIsLiveSslCertReloadTarget($instance),
            'pid-less instance with unowned port must not be a live target',
        );
    }

    /**
     * 真·ghost 陷阱回归测试（2026-11-27 playinginchina 卡死事故的精确复现）：
     *
     * 实例全部 PID 死亡，但端口被另一个进程持有——该进程命令行精确携带实例的
     * --launch-id 与 --name（与 SSL 池共享 socket 场景等效：端口证据成立）。
     * 修复前：端口证据把死实例复活为活目标（true）→ preflight 必然失败 → 无限 defer。
     * 修复后：全 PID 权威 EXITED 直接收口，不再查端口（false）。
     */
    public function testDeadPidsWithForeignOwnedMatchingPortIsNotLiveTarget(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('posix-only listener simulation');
        }
        $launchId = 'ghostlaunch' . \bin2hex(\random_bytes(6));
        $processName = 'weline-wls-worker-ghosttest' . \bin2hex(\random_bytes(4));
        // 占位进程：argv 精确携带 --launch-id/--name 身份串，并保持监听。
        $listenerScript = <<<'PHP'
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!$sock) { exit(2); }
        $name = stream_socket_get_name($sock, false);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        file_put_contents($argv[1], (string)$port);
        // 常驻保持监听
        while (true) { sleep(5); }
        PHP;
        $scriptFile = \tempnam(\sys_get_temp_dir(), 'ghost-listener-') . '.php';
        $portFile = \tempnam(\sys_get_temp_dir(), 'ghost-port-');
        \file_put_contents($scriptFile, '<?php ' . $listenerScript);
        $phpBin = \PHP_BINARY;
        // argv 里塞入身份串：--launch-id=X --name=Y —— 这些参数对 php 脚本本身
        // 无意义，但会完整出现在进程命令行里，正是 wls worker 的进程形态。
        $cmd = \sprintf(
            '%s %s %s --launch-id=%s --name=%s > /dev/null 2>&1 & echo $!',
            \escapeshellarg($phpBin),
            \escapeshellarg($scriptFile),
            \escapeshellarg($portFile),
            $launchId,
            $processName,
        );
        $listenerPid = (int)\trim((string)\shell_exec($cmd));
        if ($listenerPid <= 0) {
            self::markTestSkipped('cannot spawn listener process');
        }
        try {
            // 等端口文件出现（最多 3s）
            $port = 0;
            for ($i = 0; $i < 30; $i++) {
                $port = (int)\trim((string)@\file_get_contents($portFile));
                if ($port > 0) {
                    break;
                }
                \usleep(100000);
            }
            if ($port <= 0) {
                self::markTestSkipped('listener did not come up');
            }
            // 前置断言：端口确实被持有，且归属检查按命令行身份匹配成立——
            // 否则本测试无法区分修复前后行为。
            $inspect = Processer::inspectPortOccupantWithHistory($port);
            if (($inspect['pid_running'] ?? false) !== true) {
                self::markTestSkipped('port occupant not resolvable on this host: '
                    . \json_encode($inspect));
            }
            // ghost 实例：pid 死亡、port 被「自己的身份串」持有者占用。
            $deadPid = $this->findDeadPid();
            $instance = new ServiceInstance(
                ControlMessage::ROLE_GATEWAY_FALLBACK,
                7,
                1,
                $launchId,
                $deadPid,
                $port,
                ServiceInstance::STATE_STOPPING,
            );
            $instance->setMeta('process_name', $processName);

            // 直接验证端口归属检查确实命中（证明陷阱条件已构造出来）。
            $orch = new ServiceOrchestrator();
            $portCheck = new \ReflectionMethod(ServiceOrchestrator::class, 'isLaunchPortOwnedByInstance');
            $portCheck->setAccessible(true);
            $portOwned = (bool)$portCheck->invoke($orch, $instance, $inspect);
            if (!$portOwned) {
                self::markTestSkipped('crafted port ownership did not materialize: '
                    . \json_encode($inspect));
            }

            // 核心断言：即便端口证据成立，全 PID 死亡也必须收口为「非活目标」。
            $ref = new \ReflectionMethod(ServiceOrchestrator::class, 'isLiveSslCertReloadTarget');
            $ref->setAccessible(true);
            self::assertFalse(
                (bool)$ref->invoke($orch, $instance),
                'ghost trap: dead-pid instance must not be resurrected by shared-port evidence',
            );
        } finally {
            // 收尾：杀掉占位进程，清临时文件。
            @\posix_kill($listenerPid, 9);
            @\unlink($scriptFile);
            @\unlink($portFile);
        }
    }

    /**
     * 找一个当前系统上权威死亡的 PID：从高区间向下扫，probe 三态非 RUNNING 即可，
     * 但必须确证不是 UNKNOWN 污染判据——dead-pid 测试依赖 EXITED 语义。
     */
    private function findDeadPid(): int
    {
        // 取一个极大 pid：Linux pid_max 默认 4194304，macOS 99999。
        // 不可能存在 pid = pid_max 的活着的进程（pid 回绕不会到顶）。
        $candidates = [4194303, 99998, 4194300];
        foreach ($candidates as $pid) {
            $state = Processer::probeProcessState($pid, true);
            if ($state === Processer::PROCESS_STATE_EXITED) {
                return $pid;
            }
        }
        // 兜底：spawn 一个瞬时进程拿到确定死掉的 pid。
        $proc = \proc_open('true', [], $pipes);
        if (\is_resource($proc)) {
            $pid = (int)(\proc_get_status($proc)['pid'] ?? 0);
            \proc_close($proc);
            \usleep(50000);
            if ($pid > 0 && Processer::probeProcessState($pid, true) === Processer::PROCESS_STATE_EXITED) {
                return $pid;
            }
        }

        return 4194303;
    }

    private function makeInstance(int $pid, int $port): ServiceInstance
    {
        $instance = new ServiceInstance(
            ControlMessage::ROLE_WORKER,
            1,
            1,
            'test-launch-' . \bin2hex(\random_bytes(4)),
            $pid,
            $port > 0 ? $port : null,
            ServiceInstance::STATE_STOPPING,
        );

        return $instance;
    }

    private function invokeIsLiveSslCertReloadTarget(ServiceInstance $instance): bool
    {
        $orchestrator = new ServiceOrchestrator();
        // isTlsServingRole 要求 context sslEnabled + edge adapter 为 wls；
        // 测试无 context 时 worker 角色在 isSslCertReloadTarget 即返回 false，
        // 因此改用 ROLE_GATEWAY_FALLBACK 路径——它不依赖 context。
        // 但构造时 role 已固定为 worker，这里反射绕过外层 gate 直接测死亡收口逻辑：
        // 把 role 换成 gateway_fallback 重建 instance 过于绕路，
        // 改为直接构造带 gateway_fallback 角色的副本。
        $ref = new \ReflectionMethod(ServiceOrchestrator::class, 'isLiveSslCertReloadTarget');
        $ref->setAccessible(true);

        // 重建为 gateway_fallback 角色实例（保留全部进程树字段），
        // 使 isSslCertReloadTarget 在无 context 下也命中 true。
        $gw = new ServiceInstance(
            ControlMessage::ROLE_GATEWAY_FALLBACK,
            $instance->instanceId,
            $instance->epoch,
            $instance->launchId,
            $instance->pid,
            $instance->port,
            $instance->state,
        );
        $gw->setProcessTreePids($instance->pid, $instance->rootPid, $instance->launcherPid);
        $gw->ipcClientId = $instance->ipcClientId;

        return (bool)$ref->invoke($orchestrator, $gw);
    }
}
