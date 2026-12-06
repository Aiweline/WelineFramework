<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Console\Server;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Server\Console\Server\Start;

/**
 * D-FW-27a 活性复核闸回归锁（2026-12-06 速批实施件）。
 *
 * 闸语义：「master 已发布控制端点但 startup_phase 未翻 running」的 CLI 超时
 * 场景下，实例可能完全健康（worker READY 可 serving，仅 dispatcher ack 饥饿
 * 阻塞 running 翻牌——W34/v21/deploy90 三事故同模式）。cleanup 击杀前必须
 * 复核活性，命中即降级 exit 2 degraded 放弃击杀。
 *
 * 双通道：
 *   1) startup-trace 本 epoch 出现 startup_acceptance_passed（权威——master
 *      亲自确认过全 worker READY 可 serving）；
 *   2) loopback 端口可连接（兜底——证明进程在 serving）。
 * 未命中维持击杀（真死实例不姑息）。
 */
final class StartStartupTimeoutLivenessTest extends TestCase
{
    /** @var list<string> */
    private array $appendedTraceLines = [];
    private string $traceFile;
    private ?int $originalSize = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->traceFile = Env::varDir() . 'log' . \DIRECTORY_SEPARATOR . 'wls-startup-trace.log';
        $this->originalSize = \is_file($this->traceFile) ? (int)\filesize($this->traceFile) : null;
    }

    protected function tearDown(): void
    {
        // trace 是生产/共享遥测日志——测试只追加且用完截回原始长度，绝不删除文件。
        if ($this->originalSize !== null && \is_file($this->traceFile)) {
            $handle = @\fopen($this->traceFile, 'cb');
            if (\is_resource($handle)) {
                @\ftruncate($handle, $this->originalSize);
                @\fclose($handle);
            }
        } elseif ($this->originalSize === null && \is_file($this->traceFile)) {
            // 测试前文件不存在且由本测试创建——删除还原。
            @\unlink($this->traceFile);
        }
        parent::tearDown();
    }

    private function expose(): object
    {
        return new class extends Start {
            public function probe(string $instanceName, array $instanceData): ?array
            {
                return $this->detectStartupTimeoutLiveness($instanceName, $instanceData);
            }

            public function exitCodeFor(bool $completed, ?array $evidence): int
            {
                // 生产可见性保持 private（不为了测试 weaken 封装）——反射注入。
                $prop = new \ReflectionProperty(Start::class, 'startupDegradedLivenessEvidence');
                $prop->setValue($this, $evidence);
                return $this->resolveStartupCommandExitCode($completed);
            }
        };
    }

    private function appendTraceLine(array $payload): void
    {
        $dir = \dirname($this->traceFile);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        \file_put_contents(
            $this->traceFile,
            \json_encode($payload, \JSON_UNESCAPED_SLASHES) . "\n",
            \FILE_APPEND | \LOCK_EX
        );
    }

    public function testAcceptancePassedInCurrentEpochProvesLiveness(): void
    {
        $epoch = 990001 + \random_int(0, 999);
        $this->appendTraceLine([
            'ts' => '2026-12-06T15:00:00+00:00',
            'event' => 'startup_acceptance_passed',
            'instance' => 'dfw27a-probe',
            'epoch' => $epoch,
        ]);

        $evidence = $this->expose()->probe('dfw27a-probe', ['epoch' => $epoch]);

        self::assertIsArray($evidence, '本 epoch acceptance_passed 在案必须命中活性');
        self::assertSame('acceptance_passed_trace', $evidence['channel']);
    }

    public function testAcceptancePassedInForeignEpochDoesNotEndorse(): void
    {
        $epoch = 980001 + \random_int(0, 999);
        // trace 里的 acceptance 属于别的 epoch（前代 master）——不得为当代背书。
        $this->appendTraceLine([
            'ts' => '2026-12-06T14:00:00+00:00',
            'event' => 'startup_acceptance_passed',
            'instance' => 'dfw27a-foreign',
            'epoch' => $epoch + 1000,
        ]);

        $evidence = $this->expose()->probe('dfw27a-foreign', [
            'epoch' => $epoch,
            // 关闭通道 2 干扰：不给任何可连端口。
            'port' => 0, 'control_port' => 0, 'worker_base_port' => 0,
        ]);

        self::assertNull($evidence, '前代 epoch 的 acceptance_passed 不得为当代背书（速批纪律 2）');
    }

    public function testAcceptanceOfOtherInstanceDoesNotEndorse(): void
    {
        $epoch = 970001 + \random_int(0, 999);
        $this->appendTraceLine([
            'ts' => '2026-12-06T15:00:00+00:00',
            'event' => 'startup_acceptance_passed',
            'instance' => 'dfw27a-other-instance',
            'epoch' => $epoch,
        ]);

        $evidence = $this->expose()->probe('dfw27a-this-instance', [
            'epoch' => $epoch,
            'port' => 0, 'control_port' => 0, 'worker_base_port' => 0,
        ]);

        self::assertNull($evidence, '其他实例名的 acceptance 不得为本实例背书');
    }

    public function testLoopbackPortProbeProvesLivenessAsFallback(): void
    {
        // 起一个临时 loopback 监听作为「活着的实例端口」。
        $server = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($server, '测试环境必须能起 loopback 监听');
        $name = (string)\stream_socket_get_name($server, false);
        $port = (int)\substr($name, (int)\strrpos($name, ':') + 1);

        try {
            $evidence = $this->expose()->probe('dfw27a-portprobe', [
                'epoch' => 0, // 关掉通道 1
                'port' => $port,
            ]);

            self::assertIsArray($evidence, '可连接端口必须命中兜底活性通道');
            self::assertSame('loopback_port_probe', $evidence['channel']);
        } finally {
            @\fclose($server);
        }
    }

    public function testDeadInstanceYieldsNoEvidence(): void
    {
        // 无 trace 证据 + 全端口不可连（192.0.2.x TEST-NET 不可路由 + 高端口未监听）。
        $evidence = $this->expose()->probe('dfw27a-dead', [
            'epoch' => 0,
            'port' => 1, // tcp/1 在 loopback 上几乎必然拒绝
            'control_port' => 0,
            'worker_base_port' => 0,
        ]);

        self::assertNull($evidence, '真死实例不得产生活性证据——维持击杀不姑息');
    }

    public function testExitCodeSemantics(): void
    {
        $exposer = $this->expose();
        self::assertSame(0, $exposer->exitCodeFor(true, null), '启动完成为 0');
        self::assertSame(1, $exposer->exitCodeFor(false, null), '失败且无活性证据为 1');
        self::assertSame(2, $exposer->exitCodeFor(false, [
            'channel' => 'acceptance_passed_trace',
            'detail' => 'fixture',
        ]), '失败但活性在位为 degraded 2');
    }
}
