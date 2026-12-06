<?php

declare(strict_types=1);

/**
 * External session-detach helper for resumable task Runners.
 *
 * argv: [spawn.php, readyFile, phpBinary, ...runtime:task:run arguments]
 *
 * The READY file is written by the detached second child only after
 * posix_setsid() and the daemonizing second fork succeed, so the HTTP launcher
 * never observes a Runner that still belongs to the request process tree.
 */

if (!function_exists('pcntl_exec') || !function_exists('pcntl_fork')) {
    fwrite(STDERR, "pcntl_fork/pcntl_exec unavailable\n");
    exit(127);
}

$argv = $_SERVER['argv'] ?? [];
array_shift($argv); // spawn.php
$readyFile = (string)array_shift($argv);
$phpBinary = (string)array_shift($argv);
if ($readyFile === '' || $phpBinary === '' || $argv === []) {
    fwrite(STDERR, "invalid Runner argv\n");
    exit(127);
}

$child = @pcntl_fork();
if ($child < 0) {
    fwrite(STDERR, "pcntl_fork failed\n");
    exit(127);
}
if ($child > 0) {
    exit(0);
}

if (function_exists('posix_setsid')) {
    $sessionId = @posix_setsid();
    if (!is_int($sessionId) || $sessionId <= 0) {
        fwrite(STDERR, "posix_setsid failed\n");
        exit(127);
    }
}

$runner = @pcntl_fork();
if ($runner < 0) {
    fwrite(STDERR, "Runner daemon fork failed\n");
    exit(127);
}
if ($runner > 0) {
    exit(0);
}

$pid = getmypid() ?: 0;

// This helper can be launched from an HTTP/WLS worker. The detached Runner is
// a normal CLI process and must not inherit worker identity: Runtime would
// otherwise bootstrap WlsRuntime again and the task command would never run.
$wlsIdentityVariables = [
    'WLS_PROCESS_ROLE',
    'WLS_INSTANCE',
    'WLS_INSTANCE_NAME',
    'WLS_WORKER_ID',
    'WLS_WORKER_COUNT',
    'WLS_RUNTIME_TOPOLOGY',
    'WLS_PORT',
    'WLS_PUBLIC_ORIGIN',
    'WLS_REQUEST_COUNT',
    'WLS_PROCESS_TAG',
    'WLS_WORKER_PID',
];
foreach ($wlsIdentityVariables as $name) {
    unset($_SERVER[$name], $_ENV[$name]);
    if (!@\putenv($name)) {
        fwrite(STDERR, "unable to clear inherited WLS Runner identity\n");
        exit(127);
    }
}

if ($pid < 1 || @file_put_contents($readyFile, (string)$pid, LOCK_EX) === false) {
    fwrite(STDERR, "unable to publish Runner ready pid\n");
    exit(127);
}

// 继承 FD 清场（2026-11-27 socket-inheritance 事故立法）：本 helper 可能从
// WLS HTTP worker 拉起，fork+exec 链带着 worker 的监听 socket 等描述符——
// master 死后端口被僵尸 runtime:task 持有永不释放。pcntl_exec 无 close-on-exec
// 语义且 posix_close 不可用（PHP 8.4.27 macOS 实测），改经 bash shim 扫
// /dev/fd 关闭 fd≥3 后 exec 目标。argv 无 argv0（pcntl_exec path 即 argv0，
// 实测）；bash -c 的 script 后第一个参数是 $0，其后才是 $@。
$execArgv = array_values($argv);
$bash = null;
foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
    if (is_file($candidate) && is_executable($candidate)) {
        $bash = $candidate;
        break;
    }
}
$shimmed = false;
if ($bash !== null && is_dir('/dev/fd')) {
    $closeScript = 'for fd in /dev/fd/*; do n=${fd##*/}; case "$n" in 0|1|2|""|*[!0-9]*) continue;; esac; [ "$n" -ge 3 ] && eval "exec $n>&-" 2>/dev/null; done; exec "$@"';
    if (@pcntl_exec($bash, ['-c', $closeScript, 'bash', $phpBinary, ...$execArgv])) {
        $shimmed = true; // 不可达：exec 成功即替换进程映像
    }
}
if (!$shimmed) {
    @pcntl_exec($phpBinary, $execArgv);
}
fwrite(STDERR, "pcntl_exec failed\n");
exit(127);
