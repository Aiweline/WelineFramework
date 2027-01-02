<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Autostart;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Autostart\LinuxSystemdAutostartInstaller;
use Weline\Server\Service\Autostart\LinuxSystemdAutostartPlanner;

final class LinuxSystemdAutostartPlannerTest extends TestCase
{
    public function testPlanIsIdempotentAndMarked(): void
    {
        $planner = new LinuxSystemdAutostartPlanner();
        $plan = $planner->plan([
            'project_root' => '/www/wwwroot/demo',
            'php_binary' => '/usr/local/bin/php',
            'run_user' => 'weline',
            'instance' => 'default',
            'project_hash' => 'abcdef0123456789',
            'worker_count' => 2,
            'worker_memory_limit' => '512M',
            'php_memory_limit' => '1024M',
            'use_dispatcher' => true,
            'cli_memory_flag' => '1024M',
            'health_port' => 9981,
        ]);

        self::assertSame('weline-wls-pabcdef01-default', $plan['unit_basename']);
        self::assertStringContainsString(LinuxSystemdAutostartPlanner::MARKER . '=1', $plan['service_body']);
        self::assertStringContainsString(
            LinuxSystemdAutostartPlanner::FINGERPRINT_HEADER . '=' . $plan['fingerprint'],
            $plan['service_body'],
        );
        self::assertStringContainsString('--dispatcher', $plan['script_body']);
        // -n 是 server:reload 的 no-wait 参数，不能传给 server:start
        self::assertStringNotContainsString("'server:start' 'default' '-n'", $plan['script_body']);
        self::assertStringContainsString('--worker-memory-limit=512M', $plan['script_body']);
        self::assertStringContainsString('server:shared:start', $plan['script_body']);
        // 参数必须按位置传给内层 bash；拼进 -c "…" 字符串会把 -n/--dispatcher 打坏（systemd exit 2）
        self::assertStringContainsString(
            '/bin/bash -c \'cd "$0" || exit 1; exec "$@"\'',
            $plan['script_body'],
        );
        self::assertStringNotContainsString('bin/w \"$@\"" _', $plan['script_body']);
        self::assertStringContainsString('Must probe WLS', $plan['health_script_body']);
        self::assertStringContainsString('has_wls_marker', $plan['health_script_body']);
        // 端口必须来自解析后的启动配置，不得再写死 9510（曾导致 health 永远探空端口）
        self::assertStringContainsString('PROBE_PORT=9981', $plan['health_script_body']);
        self::assertStringNotContainsString('9510', $plan['health_script_body']);
        self::assertStringNotContainsString('probe "http://127.0.0.1/"', $plan['health_script_body']);
        // 自愈必须交给 systemd 拉起服务单元，不能在本 oneshot 单元的 cgroup 里 exec 启动脚本
        self::assertStringContainsString(
            "SERVICE_UNIT='weline-wls-pabcdef01-default.service'",
            $plan['health_script_body'],
        );
        self::assertStringContainsString('systemctl start "$SERVICE_UNIT"', $plan['health_script_body']);
        self::assertStringContainsString('exec "$START" start', $plan['health_script_body']);
        // 启动宽限：activating/刚 active 不得重启，且重启期间持有 health 锁避免叠加重启。
        self::assertStringContainsString('STARTUP_GRACE_SEC=300', $plan['health_script_body']);
        self::assertStringContainsString('startup_grace_active()', $plan['health_script_body']);
        self::assertStringContainsString('if [ "$st" = "activating" ]; then', $plan['health_script_body']);
        self::assertStringContainsString('ExecMainStartTimestampMonotonic', $plan['health_script_body']);
        self::assertStringContainsString('WLS startup grace active', $plan['health_script_body']);
        self::assertStringContainsString('heal cooldown remaining', $plan['health_script_body']);
        self::assertStringNotContainsString('exec 9>&-', $plan['health_script_body']);
        self::assertStringContainsString('exec systemctl restart "$SERVICE_UNIT"', $plan['health_script_body']);
        self::assertStringContainsString('exec systemctl start "$SERVICE_UNIT"', $plan['health_script_body']);
        // 健康服务自身必须给足等待 WLS 启动完成的超时（默认 90s 会提前杀掉 systemctl）。
        self::assertStringContainsString('TimeoutStartSec=660', $plan['health_service_body']);
        self::assertTrue($planner->isInstallSatisfied(
            [
                $plan['service_unit'] => $plan['service_body'],
                $plan['health_service_unit'] => $plan['health_service_body'],
                $plan['health_timer_unit'] => $plan['health_timer_body'],
            ],
            $plan['fingerprint'],
            true,
            true,
        ));
        self::assertFalse($planner->isInstallSatisfied(
            [
                $plan['service_unit'] => $plan['service_body'],
            ],
            $plan['fingerprint'],
            true,
            false,
        ));
        self::assertFalse($planner->isInstallSatisfied(
            [
                $plan['service_unit'] => $plan['service_body'],
                $plan['health_service_unit'] => $plan['health_service_body'],
                $plan['health_timer_unit'] => $plan['health_timer_body'],
            ],
            'deadbeef',
            true,
            true,
        ));
    }

    public function testPlanRejectsMissingHealthPort(): void
    {
        $planner = new LinuxSystemdAutostartPlanner();
        $spec = [
            'project_root' => '/www/wwwroot/demo',
            'php_binary' => '/usr/local/bin/php',
            'run_user' => 'weline',
            'instance' => 'default',
            'project_hash' => 'abcdef0123456789',
            'worker_count' => 2,
            'worker_memory_limit' => '512M',
            'php_memory_limit' => '1024M',
            'use_dispatcher' => true,
            'cli_memory_flag' => '1024M',
        ];

        foreach ([null, 0, 70000] as $invalidPort) {
            $candidate = $spec;
            if ($invalidPort !== null) {
                $candidate['health_port'] = $invalidPort;
            }
            try {
                $planner->plan($candidate);
                self::fail('health_port must be required (invalid: ' . var_export($invalidPort, true) . ')');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testFingerprintCoversHealthPort(): void
    {
        $base = [
            'project_root' => '/www/wwwroot/demo',
            'php_binary' => '/usr/local/bin/php',
            'run_user' => 'weline',
            'instance' => 'default',
            'project_hash' => 'abcdef0123456789',
            'worker_count' => 2,
            'worker_memory_limit' => '512M',
            'php_memory_limit' => '1024M',
            'use_dispatcher' => true,
            'cli_memory_flag' => '1024M',
        ];
        $planner = new LinuxSystemdAutostartPlanner();
        $a = $planner->plan($base + ['health_port' => 9981]);
        $b = $planner->plan($base + ['health_port' => 9982]);
        $c = $planner->plan($base + ['health_port' => 9981]);

        self::assertNotSame($a['fingerprint'], $b['fingerprint'], 'health_port must affect fingerprint');
        self::assertSame($a['fingerprint'], $c['fingerprint'], 'fingerprint must be idempotent');
    }

    public function testInstallerSkipsNonLinuxAndDisabled(): void
    {
        $darwin = new LinuxSystemdAutostartInstaller(osFamily: 'Darwin');
        self::assertSame('skipped', $darwin->ensure([], 'default', true)['status']);

        $linux = new LinuxSystemdAutostartInstaller(osFamily: 'Linux');
        self::assertSame('skipped', $linux->ensure([], 'default', false)['status']);
    }

    public function testEdgeProbeInjectedWhenAdapterIsNginx(): void
    {
        $planner = new LinuxSystemdAutostartPlanner();
        $base = [
            'project_root' => '/www/wwwroot/demo',
            'php_binary' => '/usr/local/bin/php',
            'run_user' => 'weline',
            'instance' => 'default',
            'project_hash' => 'abcdef0123456789',
            'worker_count' => 2,
            'worker_memory_limit' => '512M',
            'php_memory_limit' => '1024M',
            'use_dispatcher' => true,
            'cli_memory_flag' => '1024M',
            'health_port' => 9981,
        ];
        $noEdge = $planner->plan($base);
        self::assertStringNotContainsString('probe_edge', $noEdge['health_script_body']);
        self::assertStringNotContainsString('restart_edge', $noEdge['health_script_body']);

        $withEdge = $planner->plan($base + [
            'edge_adapter' => 'nginx',
            'edge_public_host' => 'www.example.com',
            'edge_http_port' => 80,
            'edge_https_port' => 443,
        ]);
        // 边缘探针、边缘修复分支与只重启 nginx 的命令都必须出现
        self::assertStringContainsString('probe_edge', $withEdge['health_script_body']);
        self::assertStringContainsString('restart_edge', $withEdge['health_script_body']);
        self::assertStringContainsString('EDGE_HOST=\'www.example.com\'', $withEdge['health_script_body']);
        self::assertStringContainsString('EDGE_HTTPS_PORT=443', $withEdge['health_script_body']);
        self::assertStringContainsString('server:nginx:start', $withEdge['health_script_body']);
        self::assertStringContainsString('--owner=\'default\'', $withEdge['health_script_body']);
        // healthy() 必须纳入边缘探针（边缘死 = 不健康，否则会漏判）
        self::assertStringContainsString('edge_listening && probe_edge', $withEdge['health_script_body']);
        // 边缘参数必须影响指纹，否则同一台机切换 edge_adapter 不会触发重装
        self::assertNotSame($noEdge['fingerprint'], $withEdge['fingerprint']);
    }

    public function testStartFallbackOnlyMatchesHttpWorkerLinesAndScriptPassesBashSyntaxCheck(): void
    {
        $planner = new LinuxSystemdAutostartPlanner();
        $plan = $planner->plan([
            'project_root' => '/www/wwwroot/demo',
            'php_binary' => '/usr/local/bin/php',
            'run_user' => 'weline',
            'instance' => 'default',
            'project_hash' => 'abcdef0123456789',
            'worker_count' => 2,
            'worker_memory_limit' => '512M',
            'php_memory_limit' => '1024M',
            'use_dispatcher' => true,
            'cli_memory_flag' => '1024M',
            'health_port' => 21946,
        ]);

        $script = $plan['script_body'];
        self::assertStringContainsString("grep -E 'HTTP Worker' | grep -qE '运行中|Running'", $script);
        self::assertStringNotContainsString('*运行中*|*Running*', $script);

        // 生成脚本本身必须通过 bash -n 语法检查
        $tmp = tempnam(sys_get_temp_dir(), 'wls-autostart-sh-');
        self::assertIsString($tmp);
        try {
            file_put_contents($tmp, $script);
            exec('bash -n ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
            self::assertSame(0, $rc, '生成的自启脚本 bash -n 失败：' . implode("\n", $out));
        } finally {
            @unlink($tmp);
        }

        // health 脚本同样必须通过 bash -n
        $tmpHealth = tempnam(sys_get_temp_dir(), 'wls-autostart-health-sh-');
        self::assertIsString($tmpHealth);
        try {
            file_put_contents($tmpHealth, $plan['health_script_body']);
            $outHealth = [];
            exec('bash -n ' . escapeshellarg($tmpHealth) . ' 2>&1', $outHealth, $rcHealth);
            self::assertSame(0, $rcHealth, '生成的 health 脚本 bash -n 失败：' . implode("\n", $outHealth));
        } finally {
            @unlink($tmpHealth);
        }

        // 模拟 server:status 只有 sidecar 运行、HTTP Worker 全停：grep 行级过滤后不应命中
        $fakeStatus = "  ○ Master (PID: -) 已停止\n"
            . "  ├─ Session Server #1 (PID: 10) ● 运行中\n"
            . "  ├─ Memory Service #1 (PID: 11) ● 运行中\n"
            . "  ├─ HTTP Worker #1 (PID: 12) ○ 已停止\n"
            . "  状态：全部停止 (0/2)\n";
        exec("printf '%s' " . escapeshellarg($fakeStatus) . " | grep -E 'HTTP Worker' | grep -qE '运行中|Running'", $o1, $rc1);
        self::assertNotSame(0, $rc1, '只有 sidecar 运行中、HTTP Worker 全停时绝不能误判为运行');

        $runningStatus = "  ● Master (PID: 9) 运行中\n"
            . "  ├─ Session Server #1 (PID: 10) ● 运行中\n"
            . "  └─ HTTP Worker #1 (PID: 12) ● 运行中\n";
        exec("printf '%s' " . escapeshellarg($runningStatus) . " | grep -E 'HTTP Worker' | grep -qE '运行中|Running'", $o2, $rc2);
        self::assertSame(0, $rc2, 'HTTP Worker 确实运行中时必须命中');
    }
}
