<?php

declare(strict_types=1);

namespace Weline\Framework\System\Process;

/**
 * Unix batch-launcher script assembly: the inline PHP program that forks each
 * command, reports readiness over a private pipe, and kills/reaps children that
 * never became ready.
 *
 * Extracted from Processer (P12 God-file split, batch 2). Pure static string
 * helpers with no Processer state; Processer keeps thin delegates so its
 * reflective test contracts stay intact.
 */
final class UnixBatchLauncherScript
{
    /**
     * Kill-and-reap helper embedded into the launcher script.
     */
    public static function terminateAndReapCode(): string
    {
        return <<<'PHP'
static function (
    int $pid,
    bool $alreadyReaped,
    int|float $deadlineNanoseconds,
    callable $kill,
    callable $waitPid,
    callable $lastError,
    callable $monotonicClock,
    callable $pause,
): bool {
    if ($pid <= 0) {
        return false;
    }
    if ($alreadyReaped) {
        return true;
    }

    $kill($pid, defined('SIGKILL') ? SIGKILL : 9);
    $waitNoHang = defined('WNOHANG') ? WNOHANG : 1;
    $interrupted = defined('PCNTL_EINTR') ? PCNTL_EINTR : 4;
    while (true) {
        $status = 0;
        $waited = $waitPid($pid, $status, $waitNoHang);
        if ($waited === $pid) {
            return true;
        }
        if ($waited > 0) {
            return false;
        }
        if ($waited === -1 && $lastError() !== $interrupted) {
            return false;
        }

        $now = $monotonicClock();
        if ($now >= $deadlineNanoseconds) {
            return false;
        }
        $remainingMicroseconds = (int)ceil(($deadlineNanoseconds - $now) / 1_000);
        $pause(max(1, min(5_000, $remainingMicroseconds)));
    }
}
PHP;
    }

    /**
     * The launcher program itself. Arguments: base64 JSON items, base64 JSON
     * inherited descriptors to close, handshake timeout seconds.
     */
    public static function launcherCode(): string
    {
        $code = <<<'PHP'
(static function (array $arguments): void {
    $decoded = base64_decode((string)($arguments[1] ?? ''), true);
    $items = is_string($decoded) ? json_decode($decoded, true) : null;
    $closeFdsDecoded = base64_decode((string)($arguments[2] ?? ''), true);
    $closeFds = is_string($closeFdsDecoded) ? json_decode($closeFdsDecoded, true) : [];
    $closeFds = is_array($closeFds)
        ? array_values(array_filter(array_map('intval', $closeFds), static fn (int $fd): bool => $fd > 2))
        : [];
    if (!is_array($items)) {
        return;
    }
    $handshakeTimeout = (float)($arguments[3] ?? 4.0);
    if (!is_finite($handshakeTimeout) || $handshakeTimeout < 0.05 || $handshakeTimeout > 8.0) {
        $handshakeTimeout = 4.0;
    }
    $batchDeadline = hrtime(true) + round($handshakeTimeout * 1_000_000_000);
    // batchCreateUnix reserves 250ms beyond the handshake deadline. Keep the
    // kill/reap phase inside 200ms of that reserve so a non-waitable child can
    // never hold the launcher or its result pipes open indefinitely.
    $batchCleanupDeadline = $batchDeadline + 200_000_000;
    $writeResult = static function (string $id, int $pid): void {
        fwrite(STDOUT, $id . "\t" . $pid . "\n");
        fflush(STDOUT);
    };
    $writeFailure = static function (string $id, string $failure): void {
        $message = $id . ': ';
        if ($failure === 'setsid') {
            $message .= 'setsid failed';
        } elseif ($failure === 'chdir') {
            $message .= 'chdir failed';
        } elseif (preg_match('/\Aexec:([0-9]{1,10})\z/D', $failure, $match) === 1) {
            $errorCode = (int)$match[1];
            try {
                $errorText = function_exists('pcntl_strerror')
                    ? pcntl_strerror($errorCode)
                    : 'unknown';
            } catch (Throwable) {
                $errorText = 'unknown';
            }
            $message .= 'exec failed errno=' . $errorCode . ' message=' . $errorText;
        } elseif ($failure === 'timeout') {
            $message .= 'exec readiness timed out';
        } elseif ($failure === 'pipe') {
            $message .= 'exec readiness pipe failed';
        } elseif ($failure === 'exited') {
            $message .= 'child exited before exec readiness';
        } elseif ($failure === 'fork') {
            $message .= 'pcntl_fork failed';
        } elseif ($failure === 'poll') {
            $message .= 'exec readiness wait failed';
        } elseif ($failure === 'read') {
            $message .= 'exec readiness read failed';
        } elseif ($failure === 'invalid') {
            $message .= 'exec readiness response invalid';
        } elseif ($failure === 'reap') {
            $message .= 'child reap deadline expired';
        } else {
            $message .= 'exec readiness failed';
        }
        fwrite(STDERR, $message . "\n");
        fflush(STDERR);
    };
    $terminateAndReap = __WLS_UNIX_BATCH_TERMINATE_AND_REAP__;
    $killChild = static function (int $pid, int $signal): bool {
        return @posix_kill($pid, $signal);
    };
    $waitForChild = static function (int $pid, int &$status, int $options): int {
        return @pcntl_waitpid($pid, $status, $options);
    };
    $lastWaitError = static function (): int {
        return function_exists('pcntl_get_last_error') ? (int)pcntl_get_last_error() : 0;
    };
    $monotonicClock = static fn (): int|float => hrtime(true);
    $pause = static function (int $microseconds): void {
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    };
    try {
        $readinessNfdsType = PHP_OS_FAMILY === 'Darwin'
            ? 'unsigned int'
            : 'unsigned long';
        $readinessLibc = class_exists('FFI')
            ? FFI::cdef(
                'int pipe(int descriptors[2]);'
                . ' int fcntl(int descriptor, int command, ...);'
                . ' int close(int descriptor);'
                . ' long read(int descriptor, void *buffer, unsigned long count);'
                . ' long write(int descriptor, const void *buffer, unsigned long count);'
                . ' struct pollfd { int fd; short events; short revents; };'
                . ' int poll(struct pollfd *descriptors, '
                . $readinessNfdsType . ' count, int timeout);'
            )
            : null;
    } catch (Throwable) {
        $readinessLibc = null;
    }
    $createReadinessPipe = static function () use ($readinessLibc): ?array {
        if ($readinessLibc === null) {
            return null;
        }
        $descriptors = $readinessLibc->new('int[2]');
        if ($readinessLibc->pipe($descriptors) !== 0) {
            return null;
        }
        $readDescriptor = (int)$descriptors[0];
        $writeDescriptor = (int)$descriptors[1];
        // F_SETFD=2 and FD_CLOEXEC=1 are POSIX constants on Linux and macOS.
        if ($readinessLibc->fcntl($readDescriptor, 2, 1) !== 0
            || $readinessLibc->fcntl($writeDescriptor, 2, 1) !== 0
        ) {
            $readinessLibc->close($readDescriptor);
            $readinessLibc->close($writeDescriptor);
            return null;
        }
        return [$readDescriptor, $writeDescriptor];
    };
    $childFailure = static function ($libc, int $descriptor, string $failure): void {
        if ($libc === null || $descriptor < 0) {
            return;
        }
        $payload = $failure . "\n";
        $libc->write($descriptor, $payload, strlen($payload));
        $libc->close($descriptor);
        @posix_kill((int)getmypid(), defined('SIGKILL') ? SIGKILL : 9);
    };
    foreach ($items as $item) {
        if (!is_array($item) || !is_array($item['argv'] ?? null)) {
            continue;
        }
        $id = (string)($item['id'] ?? '');
        if (hrtime(true) >= $batchDeadline) {
            $writeFailure($id, 'timeout');
            $writeResult($id, 0);
            continue;
        }
        $readiness = $createReadinessPipe();
        if (!is_array($readiness) || count($readiness) !== 2) {
            $writeFailure($id, 'pipe');
            $writeResult($id, 0);
            continue;
        }
        [$readinessParent, $readinessChild] = $readiness;
        $pid = pcntl_fork();
        if ($pid === -1) {
            $readinessLibc->close($readinessParent);
            $readinessLibc->close($readinessChild);
            $writeFailure($id, 'fork');
            $writeResult($id, 0);
            continue;
        }
        if ($pid === 0) {
            $readinessLibc->close($readinessParent);
            try {
                $sessionId = function_exists('posix_setsid') ? @posix_setsid() : -1;
            } catch (Throwable) {
                $sessionId = -1;
            }
            if (!is_int($sessionId) || $sessionId < 0) {
                $childFailure($readinessLibc, $readinessChild, 'setsid');
                return;
            }
            if (!@chdir((string)($item['cwd'] ?? getcwd()))) {
                $childFailure($readinessLibc, $readinessChild, 'chdir');
                return;
            }
            $preserveFds = is_array($item['preserve_fds'] ?? null)
                ? array_fill_keys(array_map('intval', $item['preserve_fds']), true)
                : [];
            // proc_open has no POSIX close_fds option. The parent descriptor
            // map already replaced every Master resource with /dev/null; close
            // those replacement slots as well when the local PHP build exposes
            // FFI, so long-running Workers do not retain redundant descriptors.
            if ($closeFds !== [] && class_exists('FFI')) {
                try {
                    $libc = FFI::cdef('int close(int fd);');
                    foreach ($closeFds as $fd) {
                        if (isset($preserveFds[$fd])) {
                            continue;
                        }
                        $libc->close($fd);
                    }
                } catch (Throwable) {
                    // FFI may be disabled by policy. The descriptors remain
                    // harmless /dev/null replacements, never Master resources.
                }
            }
            @fclose(STDIN);
            @fclose(STDOUT);
            @fclose(STDERR);
            $stdin = @fopen('/dev/null', 'rb');
            $stdout = @fopen((string)($item['stdout'] ?? '/dev/null'), 'ab');
            if (!is_resource($stdout)) {
                $stdout = @fopen('/dev/null', 'ab');
            }
            $stderr = @fopen((string)($item['stderr'] ?? '/dev/null'), 'ab');
            if (!is_resource($stderr)) {
                $stderr = @fopen('/dev/null', 'ab');
            }
            $argv = array_values(array_map('strval', $item['argv']));
            $php = (string)array_shift($argv);
            try {
                @pcntl_exec($php, $argv);
            } catch (Throwable) {
                // Report only the failed phase through the private readiness
                // channel; exception text can contain host paths or argv.
            }
            $errorCode = function_exists('pcntl_get_last_error')
                ? max(0, (int)pcntl_get_last_error())
                : 0;
            $childFailure($readinessLibc, $readinessChild, 'exec:' . $errorCode);
            return;
        }
        $readinessLibc->close($readinessChild);
        $failure = '';
        $ready = false;
        $waited = 0;
        $remainingNanoseconds = max(0, $batchDeadline - hrtime(true));
        $timeoutMilliseconds = max(
            1,
            min(8_000, (int)ceil($remainingNanoseconds / 1_000_000)),
        );
        $pollDescriptor = $readinessLibc->new('struct pollfd[1]');
        $pollDescriptor[0]->fd = $readinessParent;
        $pollDescriptor[0]->events = 1; // POLLIN
        $pollDescriptor[0]->revents = 0;
        $pollResult = $readinessLibc->poll($pollDescriptor, 1, $timeoutMilliseconds);
        if ($pollResult === 0) {
            $failure = 'timeout';
        } elseif ($pollResult < 0) {
            $failure = 'poll';
        } else {
            $buffer = $readinessLibc->new('char[65]');
            $amount = (int)$readinessLibc->read($readinessParent, $buffer, 64);
            if ($amount === 0) {
                $waited = @pcntl_waitpid($pid, $status, WNOHANG);
                if ($waited === 0) {
                    $ready = true;
                } else {
                    $failure = 'exited';
                }
            } elseif ($amount > 0) {
                $failure = trim(FFI::string($buffer, $amount));
            } else {
                $failure = 'read';
            }
        }
        $readinessLibc->close($readinessParent);
        if ($ready) {
            $writeResult($id, $pid);
            continue;
        }
        $alreadyReaped = $waited === $pid;
        $reapDeadline = min($batchCleanupDeadline, hrtime(true) + 200_000_000);
        $reaped = $terminateAndReap(
            $pid,
            $alreadyReaped,
            $reapDeadline,
            $killChild,
            $waitForChild,
            $lastWaitError,
            $monotonicClock,
            $pause,
        );
        $writeFailure($id, $failure);
        if (!$reaped) {
            $writeFailure($id, 'reap');
        }
        $writeResult($id, 0);
    }
})($argv);
PHP;

        return \str_replace(
            '__WLS_UNIX_BATCH_TERMINATE_AND_REAP__',
            self::terminateAndReapCode(),
            $code,
        );
    }

    /**
     * @return array<string, int>
     */
    public static function parsePidMap(string $output): array
    {
        $result = [];
        foreach (\preg_split('/\r\n|\r|\n/', \trim($output)) ?: [] as $line) {
            [$id, $pid] = \array_pad(\explode("\t", $line, 2), 2, '');
            if ($id !== '' && \ctype_digit($pid)) {
                $result[$id] = (int) $pid;
            }
        }

        return $result;
    }

    /**
     * Terminate the launcher if still alive, then reap it.
     *
     * @param resource $launcher
     */
    public static function finish($launcher, bool $closeProcess = true): void
    {
        if (!\is_resource($launcher)) {
            return;
        }
        $status = @\proc_get_status($launcher);
        if (($status['running'] ?? false) === true) {
            @\proc_terminate($launcher);
            $deadlineNanoseconds = \hrtime(true) + 100_000_000;
            do {
                \Weline\Framework\Runtime\SchedulerSystem::usleep(5_000);
                $status = @\proc_get_status($launcher);
            } while (($status['running'] ?? false) === true && \hrtime(true) < $deadlineNanoseconds);
        }
        if (($status['running'] ?? false) === true && (int)($status['pid'] ?? 0) > 0) {
            @\posix_kill((int)$status['pid'], \SIGKILL);
        }
        if ($closeProcess) {
            @\proc_close($launcher);
        }
    }
}
