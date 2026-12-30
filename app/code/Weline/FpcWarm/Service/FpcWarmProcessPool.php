<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * 烘焙子进程池（常驻 worker）：每个 worker 是一个 `fpc:render --serve` 进程，
 * 一次 bootstrap 连续渲染多页（与 WLS worker 同样的长生命周期），避免每页冷启动。
 *
 * 为什么是子进程：Env 单例 + BP 等进程级常量决定「一个进程一个环境」，
 * 用 bootstrap 再启动一个进程就是一套完全隔离的环境（连线上只读库、Host=线上域名），
 * 主实例的 env/连接/ObjectManager 状态零改动。
 */
final class FpcWarmProcessPool
{
    public const DEFAULT_CONCURRENCY = 2;
    public const DEFAULT_TIMEOUT_SEC = 120;

    public function __construct(
        private readonly string $bp,
        private readonly string $envFile,
        private readonly string $host,
        private readonly string $scheme = 'https',
        private readonly int $concurrency = self::DEFAULT_CONCURRENCY,
        private readonly int $timeoutSec = self::DEFAULT_TIMEOUT_SEC,
        private readonly string $poisonFile = '',
        private readonly ?\Closure $recycleOnError = null,
    ) {
    }

    /**
     * 渲染一批路径，逐页回调（边烤边处理，不整批等）。
     *
     * @param list<string> $paths
     * @param callable(string $path, bool $ok, string $htmlOrError, int $exitCode, float $ms): void $onLeaf
     * @return array{ok:int,failed:int,details:list<array{path:string,ok:bool,exit:int,ms:float}>}
     */
    public function renderAll(array $paths, callable $onLeaf, ?callable $shouldStop = null): array
    {
        $queue = \array_values($paths);
        $result = ['ok' => 0, 'failed' => 0, 'details' => []];
        $max = \max(1, $this->concurrency);

        $workers = [];
        for ($i = 0; $i < $max; $i++) {
            try {
                $workers[$i] = $this->spawnServe();
            } catch (\RuntimeException) {
                // 起不来就缩容；至少一个失败时整体仍是空队列退出
            }
        }
        if ($workers === []) {
            return $result;
        }

        // 隧道被回收（看门狗 touch 标记文件）时，所有 worker 的 MySQL 连接都已失效：
        // 立刻换新 worker 并把在飞页放回队列，避免每页白等 timeout。
        $poisonMtime = $this->poisonMtime();
        $poisonResets = 0;
        $maxPoisonResets = 10;

        while ($queue !== [] || $this->anyBusy($workers)) {
            if ($shouldStop !== null && $shouldStop()) {
                break;
            }

            $nowMtime = $this->poisonMtime();
            if ($nowMtime > 0 && $nowMtime !== $poisonMtime && $poisonResets < $maxPoisonResets) {
                $poisonMtime = $nowMtime;
                $poisonResets++;
                foreach ($workers as $idx => &$w) {
                    if ($w['dead']) {
                        continue;
                    }
                    if ($w['inflight'] !== null) {
                        $queue[] = $w['inflight'];
                        $w['inflight'] = null;
                    }
                    $this->killWorker($w);
                    try {
                        $workers[$idx] = $this->spawnServe();
                    } catch (\RuntimeException) {
                        unset($workers[$idx]);
                    }
                }
                unset($w);
            }

            foreach ($workers as $idx => &$w) {
                if ($w['dead']) {
                    continue;
                }

                // 1) 派发：一个 worker 同时只做一页（请求-响应式，管道不会堆积）
                if ($w['inflight'] === null && $queue !== []) {
                    $path = (string)\array_shift($queue);
                    if (@\fwrite($w['stdin'], $path . "\n") === false) {
                        $this->killWorker($w);
                        $result['failed']++;
                        $result['details'][] = ['path' => $path, 'ok' => false, 'exit' => -1, 'ms' => 0.0];
                        $onLeaf($path, false, 'worker_write_failed', -1, 0.0);
                    } else {
                        @\fflush($w['stdin']);
                        $w['inflight'] = $path;
                        $w['sentAt'] = \microtime(true);
                    }
                }

                // 2) 排空输出（非阻塞，必须持续读，否则子进程写满管道即阻塞）
                $w['buffer'] .= (string)\stream_get_contents($w['stdout']);
                $w['stderr_buffer'] .= (string)\stream_get_contents($w['stderr']);
                if (\strlen($w['stderr_buffer']) > 262144) {
                    $w['stderr_buffer'] = \substr($w['stderr_buffer'], -65536);
                }

                // 3) 按行解析响应
                while (($pos = \strpos($w['buffer'], "\n")) !== false) {
                    $line = \substr($w['buffer'], 0, $pos);
                    $w['buffer'] = \substr($w['buffer'], $pos + 1);
                    $resp = \json_decode($line, true);
                    if (!\is_array($resp)) {
                        continue;
                    }
                    $path = (string)($resp['path'] ?? '');
                    if ($w['inflight'] === null || $path !== $w['inflight']) {
                        continue;
                    }
                    $ok = !empty($resp['ok']);
                    $body = $ok ? (string)\base64_decode((string)($resp['html_b64'] ?? ''), true) : (string)($resp['error'] ?? 'render_failed');
                    $ms = (float)($resp['ms'] ?? 0);
                    $w['inflight'] = null;
                    $result[$ok ? 'ok' : 'failed']++;
                    $result['details'][] = ['path' => $path, 'ok' => $ok, 'exit' => $ok ? 0 : 1, 'ms' => $ms];
                    $onLeaf($path, $ok, $body, $ok ? 0 : 1, $ms);
                    // 连接类错误说明该 worker 的库连接已废：换新进程，别让后续页继续踩坏连接。
                    if (!$ok && $this->recycleOnError !== null && ($this->recycleOnError)($body)) {
                        $this->killWorker($w);
                        try {
                            $workers[$idx] = $this->spawnServe();
                        } catch (\RuntimeException) {
                            unset($workers[$idx]);
                        }
                        continue 2;
                    }
                }

                // 4) 进程死亡 / 单页超时 → 该页失败并换新 worker
                $status = \proc_get_status($w['handle']);
                if (!$status['running']) {
                    if ($w['inflight'] !== null) {
                        $path = $w['inflight'];
                        $w['inflight'] = null;
                        $result['failed']++;
                        $result['details'][] = ['path' => $path, 'ok' => false, 'exit' => (int)($status['exitcode'] ?? -1), 'ms' => 0.0];
                        $onLeaf($path, false, 'worker_died: ' . \trim($w['stderr_buffer']), (int)($status['exitcode'] ?? -1), 0.0);
                    }
                    $this->closeWorker($w);
                    try {
                        $workers[$idx] = $this->spawnServe();
                    } catch (\RuntimeException) {
                        unset($workers[$idx]);
                    }
                    continue;
                }
                if ($w['inflight'] !== null && \microtime(true) - $w['sentAt'] > $this->timeoutSec) {
                    $path = $w['inflight'];
                    $w['inflight'] = null;
                    $result['failed']++;
                    $result['details'][] = ['path' => $path, 'ok' => false, 'exit' => -1, 'ms' => 0.0];
                    $onLeaf($path, false, 'timeout', -1, 0.0);
                    $this->killWorker($w);
                    try {
                        $workers[$idx] = $this->spawnServe();
                    } catch (\RuntimeException) {
                        unset($workers[$idx]);
                    }
                }
            }
            unset($w);

            if ($this->anyBusy($workers) || $queue !== []) {
                \usleep(20_000);
            }
        }

        foreach ($workers as &$w) {
            if (!$w['dead']) {
                $this->closeWorker($w);
            }
        }
        unset($w);

        return $result;
    }

    /** 隧道回收标记文件的 mtime（无标记文件返回 0）。 */
    private function poisonMtime(): int
    {
        if ($this->poisonFile === '' || !\is_file($this->poisonFile)) {
            return 0;
        }
        \clearstatcache(true, $this->poisonFile);

        return (int)@\filemtime($this->poisonFile);
    }

    /** @param array<int,array<string,mixed>> $workers */
    private function anyBusy(array $workers): bool
    {
        foreach ($workers as $w) {
            if (!$w['dead'] && $w['inflight'] !== null) {
                return true;
            }
        }

        return false;
    }

    private function originStaticBuildId(): string
    {
        if (!\is_file($this->envFile)) {
            return '';
        }
        $config = include $this->envFile;
        if (!\is_array($config)) {
            return '';
        }

        return \trim((string)($config['fpc_warm']['theme_build_id'] ?? ''));
    }

    /**
     * 起一个常驻渲染 worker（fpc:render --serve）。
     *
     * @return array<string,mixed>
     */
    private function spawnServe(): array
    {
        $cmd = [
            \PHP_BINARY,
            // MySQL 连接/读超时：隧道半死时 socket 读会永久挂起；超时后报错由池子换 worker 重试。
            '-d', 'mysqlnd.net_read_timeout=120',
            '-d', 'mysqlnd.net_connect_timeout=10',
            $this->bp . 'bin' . \DIRECTORY_SEPARATOR . 'w',
            'fpc:render',
            '--serve',
            '--host=' . $this->host,
            '--scheme=' . $this->scheme,
        ];

        $env = $_ENV;
        $env['WELINE_ENV_FILE'] = $this->envFile;
        $buildId = $this->originStaticBuildId();
        if ($buildId !== '') {
            $env['WELINE_STATIC_BUILD_ID'] = $buildId;
        }
        $overlay = \trim((string)(\getenv('WELINE_THEME_DESIGN_OVERLAY') ?: ''));
        if ($overlay !== '') {
            $env['WELINE_THEME_DESIGN_OVERLAY'] = $overlay;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = \proc_open($cmd, $descriptors, $pipes, $this->bp, $env);
        if (!\is_resource($proc)) {
            throw new \RuntimeException('fpc_warm_spawn_failed');
        }
        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);

        return [
            'handle' => $proc,
            'stdin' => $pipes[0],
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
            'buffer' => '',
            'stderr_buffer' => '',
            'inflight' => null,
            'sentAt' => 0.0,
            'dead' => false,
        ];
    }

    /** @param array<string,mixed> $w */
    private function killWorker(array &$w): void
    {
        @\proc_terminate($w['handle'], 9);
        $this->closeWorker($w);
    }

    /** @param array<string,mixed> $w */
    private function closeWorker(array &$w): void
    {
        if ($w['dead']) {
            return;
        }
        @\fclose($w['stdin']);
        @\fclose($w['stdout']);
        @\fclose($w['stderr']);
        @\proc_close($w['handle']);
        $w['dead'] = true;
        $w['inflight'] = null;
    }
}
