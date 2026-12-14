<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 作者：Administrator
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 * 日期：2024/9/27 10:17:25
 */

namespace Weline\Framework\System\Process;

use Weline\Framework\App\Env;
use Weline\Framework\System\Process\Driver\ProcessDriverFactory;
use Weline\Framework\System\Process\Driver\ProcessDriverInterface;

/**
 * 进程管理 Facade
 * 
 * 遵循里氏替换原则（LSP）和开闭原则（OCP）：
 * - OS 特定操作委托给 ProcessDriverInterface 实现
 * - 添加新系统支持只需创建新驱动，无需修改此类
 * 
 * @see ProcessDriverInterface 驱动接口
 * @see ProcessDriverFactory 驱动工厂
 */
class Processer
{
    /**
     * 进程日志是否启用的缓存（null=未检查，true/false=已检查结果）
     */
    private static ?bool $logEnabledCache = null;
    
    /**
     * PowerShell 可用性缓存（仅 Windows）
     */
    private static ?bool $powerShellAvailableCache = null;

    /** @var array<string, string> */
    private static array $windowsPersistentDriveRoots = [];

    /**
     * Windows batchCreate 非等待模式下的后台 helper 资源。
     *
     * 这些 PowerShell helper 负责异步批量拉起子进程；必须保留资源句柄，
     * 否则局部变量析构时可能触发阻塞性的 proc_close()。统一在后续调用或
     * 进程退出前做最佳努力回收，避免重新退回 cmd.exe 中间层。
     *
     * @var array<int, array{process: resource, started_at: float, termination_requested_at?: float, script_path: string, result_path: string, error_path: string, launch_items?: array<int, array<string, mixed>>}>
     */
    private static array $windowsDetachedBatchHelpers = [];

    private static bool $windowsDetachedBatchHelperShutdownRegistered = false;

    /**
     * Windows WLS children started directly by the long-lived Master.
     *
     * Keeping the proc_open resources makes the ownership model explicit and
     * removes PowerShell/Start-Process from the service startup path. Running
     * children are never TTL-reaped; normal WLS IPC owns their lifecycle.
     *
     * @var array<int, array{process: resource, pid: int, key: string, started_at: float}>
     */
    private static array $windowsMasterOwnedChildren = [];

    private static bool $windowsMasterOwnedChildShutdownRegistered = false;

    /**
     * POSIX WLS children launched directly and owned by the long-lived Master.
     *
     * @var array<int, array{process: resource, pid: int, key: string, started_at: float}>
     */
    private static array $unixMasterOwnedChildren = [];

    private static bool $unixMasterOwnedChildShutdownRegistered = false;

    /**
     * D-FW-28 批一：detached/foreground spawn 的 proc 句柄注册表（防僵尸）。
     *
     * 与 master-owned 注册表的语义差异：这些子进程设计为**比启动器活得久**
     * （nohup/detached 语义），shutdown 时**绝不 terminate**——只做非阻塞
     * 探测，死了才 proc_close 收割（秒回不占时间）；仍活的放弃收割，
     * 父进程退出后由 init 收养，天然无僵尸。
     * 三条路径保证「永久僵尸」从构造上不可能：
     *   1. 子进程短命 + 父继续跑 → 下次 create/入口机会收割；
     *   2. 子进程短命 + 父将退 → shutdown sweep 收割；
     *   3. 子进程长命 → 父退出时 init 收养，无僵尸期。
     *
     * @var array<int, resource> pid => proc_open resource
     */
    private static array $reapableProcs = [];

    private static bool $reapableProcsShutdownRegistered = false;

    /**
     * 已验证为受信任的 PID 缓存
     * 
     * 从 PID 文件读取的 PID 或已通过 isProcessManagerCreated 校验的 PID
     * 后续操作可跳过重复的命令行校验，大幅提升性能（Windows 上避免多次 PowerShell 调用）
     * 
     * 结构: [pid => true, ...]
     */
    private static array $trustedPidCache = [];
    private static array $orphanWelinePortHintCache = [];
    
    /**
     * 框架进程名前缀（用于安全校验，防止误杀非框架进程）
     */
    public const WELINE_PROCESS_PREFIX = 'weline-';
    /**
     * WLS 框架内置进程名前缀（如 weline-wls-worker-1）
     */
    public const WLS_PROCESS_PREFIX = 'weline-wls-';
    public const PROCESS_STATE_RUNNING = ProcessDriverInterface::PROCESS_STATE_RUNNING;
    public const PROCESS_STATE_EXITED = ProcessDriverInterface::PROCESS_STATE_EXITED;
    public const PROCESS_STATE_UNKNOWN = ProcessDriverInterface::PROCESS_STATE_UNKNOWN;
    public const PROCESS_STATE_IDENTITY_MISMATCH = 'identity_mismatch';
    private const PROCESS_RECORD_VERSION = 2;
    private const INDEX_STATE_VALID = 'valid';
    private const INDEX_STATE_ABSENT = 'absent';
    private const INDEX_STATE_UNREADABLE = 'unreadable';
    private const INDEX_STATE_CORRUPT = 'corrupt';
    
    /**
     * 进程名最大长度
     * Windows 命令行最大长度 8191，Linux 通常 4096
     * 保守取 200 以确保不会过长
     */
    public const PROCESS_NAME_MAX_LENGTH = 200;

    /**
     * PowerShell 5.x 对无 BOM 的 .ps1 常按系统 ANSI 解码；BP/参数含中文时会导致 Start-Process 路径错误、PID 回传为空。
     */
    private const WINDOWS_PS1_UTF8_BOM = "\xEF\xBB\xBF";
    private const WINDOWS_ISOLATED_BATCH_MARKER = '--weline-isolated-child';
    private const WINDOWS_ISOLATED_BATCH_ID_PREFIX = '--weline-isolated-batch=';
    private const WINDOWS_PROCESS_IMAGE_MAX_CHARACTERS = 32768;
    private const WINDOWS_PROCESS_COMMAND_QUERY_MAX_BYTES = 131072;

    private static function monotonicDeadlineFrom(
        int|float $startedAtNanoseconds,
        float $timeoutSeconds,
    ): int|float
    {
        $startedAtNanoseconds = \max(0, $startedAtNanoseconds);
        if (!\is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            return $startedAtNanoseconds;
        }

        $durationNanoseconds = $timeoutSeconds * 1_000_000_000;
        if (!\is_finite($durationNanoseconds)) {
            return $startedAtNanoseconds;
        }
        if (\is_float($startedAtNanoseconds)) {
            $deadlineNanoseconds = $startedAtNanoseconds + $durationNanoseconds;

            return \is_finite($deadlineNanoseconds) ? $deadlineNanoseconds : $startedAtNanoseconds;
        }

        $availableNanoseconds = \PHP_INT_MAX - $startedAtNanoseconds;
        if ($durationNanoseconds >= $availableNanoseconds) {
            return \PHP_INT_MAX;
        }

        return $startedAtNanoseconds + (int)\round($durationNanoseconds);
    }

    private static function monotonicElapsedSeconds(
        int|float $startedAtNanoseconds,
        int|float|null $finishedAtNanoseconds = null,
    ): float {
        $finishedAtNanoseconds ??= \hrtime(true);
        if (!\is_finite((float)$startedAtNanoseconds)
            || !\is_finite((float)$finishedAtNanoseconds)
        ) {
            return 0.0;
        }

        return \max(0.0, $finishedAtNanoseconds - $startedAtNanoseconds) / 1_000_000_000;
    }
    
    /*----------------------------------------进程名规范化区域------------------------------------------*/
    
    /**
     * 规范化进程名
     * 
     * 将任意字符串转换为可用于 Windows 和 Linux 命令行搜索的进程名。
     * 
     * 规则：
     * 1. 所有标点符号替换为 -
     * 2. 空格替换为 -
     * 3. 引号直接移除
     * 4. 多个连续 - 合并为一个
     * 5. 首尾 - 移除
     * 6. 统一小写（便于搜索匹配）
     * 7. 截断到最大长度
     * 
     * @param string $name 原始名称
     * @return string 规范化后的名称
     */
    public static function normalizeName(string $name): string
    {
        if (empty($name)) {
            return '';
        }
        
        // 1. 移除引号
        $name = \str_replace(['"', "'", '`'], '', $name);
        
        // 2. 标点符号和特殊字符替换为 -
        // 包括：. , ; : ! ? @ # $ % ^ & * ( ) [ ] { } | \ / < > = + ~ 空格
        $name = \preg_replace('/[.,;:!?@#$%^&*()[\]{}|\\\\\/\s<>=+~]+/', '-', $name);
        
        // 3. 多个连续 - 合并为一个
        $name = \preg_replace('/-+/', '-', $name);
        
        // 4. 首尾 - 移除
        $name = \trim($name, '-');
        
        // 5. 转小写
        $name = \strtolower($name);
        
        // 6. 截断到最大长度
        if (\strlen($name) > self::PROCESS_NAME_MAX_LENGTH) {
            $name = \substr($name, 0, self::PROCESS_NAME_MAX_LENGTH);
            // 如果截断后最后是 -，移除它
            $name = \rtrim($name, '-');
        }
        
        return $name ?: 'process';
    }

    /**
     * 从进程名 / cmdline 中抽取 WLS 项目作用域 token。
     *
     * 进程名格式由 {@see \Weline\Server\Service\MasterProcess::buildScopedProcessName()} 生成：
     *   weline-{role}-{instance}-p{8 位小写十六进制}[-{slot}]
     * 例如：
     *   - weline-wls-dispatcher-default-p16330cac
     *   - weline-wls-worker-default-p16330cac-3
     *   - --name=weline-wls-dispatcher-default-p16330cac
     *   - php /srv/site/bin/dispatcher.php --name=weline-wls-... --port=9981
     *
     * 仅当严格匹配 `-p[0-9a-f]{8}` 段时返回作用域，否则返回空字符串。
     * 老版本（无作用域段）的进程名会返回空字符串，调用方应将其按
     * "兼容性疑似自家进程" 处理。
     *
     * 该方法是纯字符串操作，跨平台、无副作用，可被启停判定路径直接使用。
     */
    public static function extractProjectScopeFromProcessName(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $candidate = \trim($value);
        if ($candidate === '') {
            return '';
        }

        if (\preg_match('/--name(?:=|\s+)(?:"([^"]+)"|\'([^\']+)\'|([^\s]+))/', $candidate, $matches) === 1) {
            foreach ([1, 2, 3] as $idx) {
                if (!empty($matches[$idx])) {
                    $candidate = (string) $matches[$idx];
                    break;
                }
            }
        }

        if (\preg_match('/-(p[0-9a-f]{8})(?:-\d+)?(?:\s|$)/', $candidate, $scopeMatches) === 1) {
            return (string) $scopeMatches[1];
        }

        return '';
    }

    private static function doesRecordedProcessNameMatchPort(string $value, int $port): bool
    {
        if ($port <= 0 || $value === '') {
            return false;
        }

        $quotedPort = \preg_quote((string) $port, '/');
        return \preg_match('/(?:localhost:|["\'\s=])' . $quotedPort . '(?:["\'\s]|$)/i', $value) === 1;
    }

    private static function nameIndexSuggestsWelinePort(int $port): bool
    {
        if ($port <= 0) {
            return false;
        }

        if (\array_key_exists($port, self::$orphanWelinePortHintCache)) {
            return self::$orphanWelinePortHintCache[$port];
        }

        return self::resolveWelinePnameByPortHint($port) !== '';
    }

    private static function looksLikeWelineProcessName(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        return \strpos($value, self::WELINE_PROCESS_PREFIX) !== false
            || \strpos($value, '--name=' . self::WELINE_PROCESS_PREFIX) !== false;
    }

    private static function resolveWelinePnameByPidHint(int $pid): string
    {
        if ($pid <= 0) {
            return '';
        }

        $record = self::readPidIndex()[$pid] ?? null;
        if (!\is_array($record)) {
            return '';
        }

        $pname = (string) ($record['pname'] ?? '');
        $jsonPath = (string) ($record['jsonPath'] ?? '');
        $identity = $jsonPath !== '' && \is_file($jsonPath)
            ? \json_decode((string) (@\file_get_contents($jsonPath) ?: ''), true)
            : null;
        if (!\is_array($identity)) {
            return '';
        }

        $recordedPname = (string) ($identity['pname'] ?? $pname);
        $processName = \trim((string) ($identity['process_name'] ?? ''));
        $launchId = \trim((string) ($identity['launch_id'] ?? ''));
        if ($recordedPname === '' || $processName === '' || $launchId === ''
            || !self::looksLikeWelineProcessName($recordedPname)) {
            return '';
        }

        $probe = self::probeManagedProcessIdentity(
            $pid,
            $processName,
            $launchId,
            $recordedPname,
            false
        );
        if ((string) ($probe['state'] ?? self::PROCESS_STATE_UNKNOWN) === self::PROCESS_STATE_RUNNING) {
            return $recordedPname;
        }

        return '';
    }

    /**
     * 在 pid_index 中查找与该端口可能关联的 weline 进程名（用于 history 推断）。
     * 命中返回原始 pname（含 --name= 前缀时保留），否则返回空串。
     */
    private static function resolveWelinePnameByPortHint(int $port): string
    {
        if ($port <= 0) {
            return '';
        }

        $pidIndex = self::readPidIndex();
        foreach ($pidIndex as $pid => $record) {
            $pname = (string) ($record['pname'] ?? '');
            if ($pname === '') {
                continue;
            }

            $taskName = \str_starts_with($pname, '--name=')
                ? \substr($pname, 7)
                : $pname;

            if (!self::looksLikeWelineProcessName($taskName) && !self::looksLikeWelineProcessName($pname)) {
                continue;
            }

            if (!self::doesRecordedProcessNameMatchPort($pname, $port)
                && !self::doesRecordedProcessNameMatchPort($taskName, $port)) {
                continue;
            }

            self::$orphanWelinePortHintCache[$port] = true;
            return $pname;
        }

        self::$orphanWelinePortHintCache[$port] = false;
        return '';
    }

    public static function inspectPortOccupantWithHistory(int $port): array
    {
        $inspect = self::inspectPortOccupant($port);
        if (!($inspect['in_use'] ?? false)) {
            return $inspect;
        }

        if ($inspect['is_weline'] ?? false) {
            return $inspect;
        }

        // Historical name/port indexes are advisory only. A Windows LISTEN row
        // can temporarily point at a PID that no longer exists; treating that
        // stale row as a live WLS owner blocks restart cleanup on ghost control
        // ports that cannot be killed.
        if (!($inspect['pid_running'] ?? false)) {
            return $inspect;
        }

        $hintedPname = self::resolveWelinePnameByPortHint($port);
        if ($hintedPname === '') {
            return $inspect;
        }

        // Historical indexes are diagnostic hints, never authority to classify
        // a live kernel PID as Weline. Promoting this hint used to let an old
        // Worker pname be combined with a new/foreign listener PID and then
        // killed as one fabricated identity.
        $inspect['historical_weline_hint'] = true;
        $inspect['port_index_advisory_pname'] = (string) (
            $inspect['port_index_advisory_pname'] ?? $hintedPname
        );
        if (!isset($inspect['advisory_scope']) || $inspect['advisory_scope'] === '') {
            $inspect['advisory_scope'] = self::extractProjectScopeFromProcessName($hintedPname);
        }

        return $inspect;
    }
    
    /**
     * 从命令行生成进程名
     * 
     * 如果命令行中包含 --name= 或 -name= 参数，提取并规范化；
     * 否则根据命令内容自动生成一个唯一且可搜索的名称。
     * 
     * 生成规则：
     * 1. 提取脚本文件名（不含路径和扩展名）
     * 2. 提取关键参数（如端口号）
     * 3. 添加 weline- 前缀
     * 4. 规范化
     * 
     * @param string $command 完整命令行
     * @return string 生成的进程名（已包含 weline- 前缀）
     */
    public static function generateProcessName(string $command): string
    {
        if (empty($command)) {
            return self::WELINE_PROCESS_PREFIX . 'unknown-' . \hrtime(true);
        }
        
        // 尝试从命令行提取现有的 --name 参数
        if (\preg_match('/--name[=\s]+([^\s]+)/', $command, $matches)) {
            $name = $matches[1];
            // 如果已经有 weline- 前缀，直接规范化返回
            if (\str_starts_with($name, self::WELINE_PROCESS_PREFIX)) {
                return self::normalizeName($name);
            }
            // 添加前缀并规范化
            return self::WELINE_PROCESS_PREFIX . self::normalizeName($name);
        }
        
        // 尝试短格式 -name
        if (\preg_match('/-name[=\s]+([^\s]+)/', $command, $matches)) {
            $name = $matches[1];
            if (\str_starts_with($name, self::WELINE_PROCESS_PREFIX)) {
                return self::normalizeName($name);
            }
            return self::WELINE_PROCESS_PREFIX . self::normalizeName($name);
        }
        
        // 没有 name 参数，自动生成
        return self::generateNameFromCommand($command);
    }
    
    /**
     * 根据命令内容自动生成进程名
     * 
     * @param string $command 完整命令行
     * @return string 生成的进程名
     */
    private static function generateNameFromCommand(string $command): string
    {
        $parts = [];
        
        // 1. 提取脚本文件名
        // 匹配 .php 文件
        if (\preg_match('/([a-zA-Z0-9_-]+)\.php/', $command, $matches)) {
            $parts[] = $matches[1];
        }
        
        // 2. 提取端口号（如果有）
        if (\preg_match('/(?:--?port[=\s]+|localhost:)(\d+)/', $command, $matches)) {
            $parts[] = 'port-' . $matches[1];
        }
        
        // 3. 提取 server 相关关键词
        if (\preg_match('/\b(server|worker|master|dispatcher|watcher)\b/i', $command, $matches)) {
            $type = \strtolower($matches[1]);
            if (!\in_array($type, $parts)) {
                \array_unshift($parts, $type);
            }
        }
        
        // 4. 如果还是空的，使用命令的 hash
        if (empty($parts)) {
            $parts[] = 'cmd-' . \substr(\md5($command), 0, 8);
        }
        
        // 组合并规范化
        $name = self::WELINE_PROCESS_PREFIX . self::normalizeName(\implode('-', $parts));

        return $name;
    }

    /**
     * 为模块自定义进程构建规范化进程名。
     *
     * 格式：weline-{moduleCode}-{name}
     * 示例：buildModuleProcessName('Weline_Payment', 'worker-1') → 'weline-weline-payment-worker-1'
     *
     * 用途：模块在 ServiceCommand 中使用此方法生成进程名，Master 通过进程名前缀区分框架/模块进程。
     *
     * @param string $moduleCode 模块代码（如 'Weline_Payment'），不含 'weline-' 前缀
     * @param string $name       自定义名称（如 'worker' / 'queue-1'）
     * @return string 完整的规范化进程名
     */
    public static function buildModuleProcessName(string $moduleCode, string $name): string
    {
        $normalizedCode = self::normalizeName($moduleCode);
        $normalizedName = self::normalizeName($name);
        return self::WELINE_PROCESS_PREFIX . $normalizedCode . '-' . $normalizedName;
    }

    /**
     * 确保命令包含 --name 参数
     * 
     * 如果命令中没有 --name 参数，自动添加一个。
     * 这样后续可以通过进程名查找。
     * 
     * @param string $command 原始命令
     * @return array{command: string, name: string} 包含修改后的命令和进程名
     */
    public static function ensureProcessName(string $command): array
    {
        $command = self::normalizeWindowsCommandLineEncoding($command);

        // 检查是否已有 --name 或 -name 参数
        if (\preg_match('/--?name[=\s]+/', $command)) {
            $name = self::generateProcessName($command);
            return [
                'command' => $command,
                'name' => $name,
            ];
        }
        
        // 没有 name 参数，生成一个并添加到命令中
        // Generated names must be stable across secret rotation and must never
        // derive their hash from credential values.
        $name = self::generateNameFromCommand(self::redactSensitiveProcessText($command));
        $command = $command . ' --name=' . $name;
        
        return [
            'command' => $command,
            'name' => $name,
        ];
    }
    
    /**
     * 从进程名或命令行获取统一的查找标识
     * 
     * 无论是通过 name 参数还是通过命令行，都能得到一致的查找标识。
     * 这样即使有的地方不给 name 参数，我们也能通过命令行转化后查找。
     * 
     * @param string $pname 进程名或命令行
     * @return string 统一的查找标识
     */
    public static function getSearchableIdentifier(string $pname): string
    {
        // 如果包含 --name= 参数，提取它
        if (\preg_match('/--name[=\s]+([^\s]+)/', $pname, $matches)) {
            return self::normalizeName($matches[1]);
        }
        
        // 如果是纯名字（不含空格和路径），直接规范化
        if (!\str_contains($pname, ' ') && !\str_contains($pname, '/') && !\str_contains($pname, '\\')) {
            return self::normalizeName($pname);
        }
        
        // 否则当作命令行处理
        return self::generateProcessName($pname);
    }
    
    /*----------------------------------------进程名规范化区域结束------------------------------------------*/
    
    /**
     * 获取当前系统对应的进程驱动
     * 
     * @return ProcessDriverInterface
     */
    public static function getDriver(): ProcessDriverInterface
    {
        return ProcessDriverFactory::getDriver();
    }
    
    /**
     * 检查当前是否为 Windows 系统
     * 
     * @return bool
     */
    public static function isWindows(): bool
    {
        return ProcessDriverFactory::isWindows();
    }
    
    /**
     * 检测 PowerShell 是否可用（带缓存）
     */
    private static function isPowerShellAvailable(): bool
    {
        if (!IS_WIN) {
            return false;
        }
        if (self::$powerShellAvailableCache !== null) {
            return self::$powerShellAvailableCache;
        }

        $disabledFunctions = \array_map('trim', \explode(',', \ini_get('disable_functions') ?: ''));
        if (!\function_exists('proc_open') || \in_array('proc_open', $disabledFunctions, true)) {
            self::$powerShellAvailableCache = false;
            return false;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $lastError = null;
        \set_error_handler(static function ($type, $msg) use (&$lastError): bool {
            $lastError = $msg;
            return true;
        });
        try {
            $process = @\proc_open(
                ['powershell', '-NoProfile', '-Command', '$PSVersionTable.PSVersion.Major'],
                $descriptors,
                $pipes,
                BP,
                null,
                ['bypass_shell' => true]
            );
        } finally {
            \restore_error_handler();
        }

        if (!\is_resource($process)) {
            self::$powerShellAvailableCache = false;
            return false;
        }

        $stdout = isset($pipes[1]) ? (string) (\stream_get_contents($pipes[1]) ?: '') : '';
        $stderr = isset($pipes[2]) ? (string) (\stream_get_contents($pipes[2]) ?: '') : '';
        if (isset($pipes[1])) {
            @\fclose($pipes[1]);
        }
        if (isset($pipes[2])) {
            @\fclose($pipes[2]);
        }
        if (isset($pipes[0])) {
            @\fclose($pipes[0]);
        }
        $code = @\proc_close($process);
        $stdout = \trim(\preg_replace('/^\xEF\xBB\xBF/', '', $stdout) ?? $stdout);
        self::$powerShellAvailableCache = ($code === 0 && $stdout !== '' && $stderr === '' && $lastError === null);
        return self::$powerShellAvailableCache;
    }
    
    public static function parseArgs(string $pname): array
    {
        $args = explode(' ', $pname);
        foreach ($args as $k => $arg) {
            // 第一个参数作为命令，但如果它是 --name=xxx 格式，也要解析
            if ($k == 0) {
                $args['command'] = $arg;
                // 如果命令本身就是 --name=xxx 格式，继续解析
                if (!str_contains($arg, '=')) {
                    continue;
                }
            }
            if (is_string($k)) {
                continue;
            }
            if (str_contains($arg, '=')) {
                $arg                      = explode('=', $arg);
                $args[trim($arg[0], '-')] = $arg[1] ?? true;
                continue;
            }
            # 参数名
            if (str_starts_with($arg, '-')) {
                $argName = trim($arg, '-');
                $next    = $args[$k + 1] ?? null;
                if (empty($next)) {
                    $args[$argName] = true;
                    $args[$arg]     = true;
                    continue;
                }
                if (str_starts_with($next, '-')) {
                    $args[$arg]     = true;
                    $args[$argName] = true;
                    $argName        = null;
                }
            } elseif (!empty($argName)) {
                if (!isset($args[$argName])) {
                    $args[$argName] = $arg;
                    if (is_array($args[$argName])) {
                        $args[$argName][] = $arg;
                    } else {
                        $args[$argName] = [$args[$argName], $arg];
                    }
                }
            }
        }
        return $args;
    }

    /**
     * 创建进程
     * 
     * 参考 Symfony Process 的 start() 方法的最佳实践：
     * - 使用 set_error_handler 捕获 proc_open 内部错误
     * - Windows 上使用 bypass_shell 选项避免 cmd.exe 中间层
     * - 多层回退策略确保在各种环境下都能启动进程
     * 
     * @param string $pname 进程命令（含参数）
     * @param bool $block 是否阻塞等待 PID（默认 true）
     * @param bool $foreground 是否前端模式（默认 false）
     *                         - false: 后台模式，输出到日志文件，窗口隐藏
     *                         - true: 前端模式，继承父进程控制台，输出直接显示在当前终端
     * @param bool|null $enableLog 是否启用日志记录（默认 null，跟随 env 配置 system.processer.log）
     *                        - true: 强制启用，后台模式下将 stdout/stderr 重定向到进程日志文件（追加模式）
     *                        - false: 强制禁用，后台模式下不记录日志，输出丢弃
     *                        - null: 跟随 env 配置 system.processer.log（默认 false）
     * @return int 进程 PID，失败返回 0
     */
    public static function create(string $pname, $block = true, bool $foreground = false, ?bool $enableLog = null): int
    {
        // D-FW-28 批一：机会收割已退出的 detached/foreground 子进程
        // （注册表为空时零成本；非阻塞，只收割已死的）。
        self::reapReapableProcs();

        // enableLog 为 null 时，跟随 env 配置
        if ($enableLog === null) {
            $enableLog = self::isLogEnabled();
        }

        // 确保进程有 --name 参数（如果没有则自动生成）
        $processInfo = self::ensureProcessName($pname);
        $pname = $processInfo['command'];
        
        // 阻塞模式 + 后台：先快速检测进程是否已在运行
        // 使用 getData + isRunningByPid 快速路径，避免慢的系统搜索
        if (self::shouldTryManagedProcessReuse((bool) $block, $foreground)) {
            $existingPid = (int) self::getData($pname, 'pid');
            if ($existingPid > 0) {
                $expectedProcessName = (string) ($processInfo['name'] ?? '');
                if (self::isManagedProcessRunning($existingPid, $expectedProcessName !== '' ? $expectedProcessName : null, '', $pname)) {
                    return $existingPid;
                }
                self::removePidFile($pname);
            }
        }
        
        # 获取驱动提供的函数检测（使用缓存）
        $driver = self::getDriver();
        
        # 检查可用的进程控制函数
        $disabledFunctions = \array_map('trim', \explode(',', \ini_get('disable_functions') ?: ''));
        $availableFunctions = [
            'proc_open' => \function_exists('proc_open') && !\in_array('proc_open', $disabledFunctions, true),
            'exec' => \function_exists('exec') && !\in_array('exec', $disabledFunctions, true),
            'shell_exec' => \function_exists('shell_exec') && !\in_array('shell_exec', $disabledFunctions, true),
            'popen' => \function_exists('popen') && !\in_array('popen', $disabledFunctions, true),
            'pclose' => \function_exists('pclose') && !\in_array('pclose', $disabledFunctions, true)
        ];
        
        
        $pid = 0;
        
        # ========== 前端模式：显示进程输出 ==========
        if ($foreground) {
            // Windows foreground launches must bypass cmd.exe; cmd can fail with
            // 0xc0000142 on some desktop sessions and block WLS startup.
            if (IS_WIN) {
                $pid = self::createWindowsForeground($pname, $enableLog, $availableFunctions);
                if ($pid > 0) {
                    return $pid;
                }
            }
            
            // Linux/macOS 前端模式：统一使用 proc_open（输出继承当前终端）
            // 不再使用 macOS osascript 打开新 Terminal，避免权限链路分叉与窗口残留问题。
            // exec 替换 shell 进程，确保 proc_get_status 返回的是子进程真实 PID
            if (!IS_WIN && $availableFunctions['proc_open']) {
                $execCommand = 'exec ' . $pname;
                $descriptorspec = [
                    0 => ['pipe', 'r'],
                    1 => STDOUT,
                    2 => STDERR,
                ];

                $lastError = null;
                \set_error_handler(function ($type, $msg) use (&$lastError) {
                    $lastError = $msg;
                    return true;
                });
                try {
                    $process = \proc_open($execCommand, $descriptorspec, $pipes, BP);
                } finally {
                    \restore_error_handler();
                }

                if (\is_resource($process)) {
                    $status = @\proc_get_status($process);
                    $pid = $status['pid'] ?? 0;
                    if (isset($pipes[0])) {
                        @\fclose($pipes[0]);
                    }
                    // D-FW-28 批一：原实现此处直接 return，proc 资源随作用域
                    // 弃置——PHP 8.4 GC 丢柄仅单次 WNOHANG，若子进程在我们弃置后
                    // 才退出则成不可收割僵尸（父进程存活多久僵尸就挂多久）。
                    // 正解：句柄入静态注册表，每次 create 入口+shutdown 时
                    // 机会收割（非阻塞探测，死了才 proc_close，不占时间）；
                    // 父进程退出后子进程由 init 收养，天然无僵尸——三路径全覆盖。
                    self::registerReapableProc($process);
                    if ($pid > 0) {
                        $pid = self::setPid($pname, $pid);
                    }
                    return $pid;
                }

                if ($enableLog && $lastError !== null) {
                    self::setOutput($pname, "[ERROR] proc_open failed (foreground): {$lastError}" . PHP_EOL, true);
                }
            }
            // 前端模式失败，回退到后台模式
        }
        
        # ========== 后台模式：根据 $enableLog 决定输出目标 ==========
        // $enableLog=true: stdout/stderr 追加到进程日志文件
        // $enableLog=false: stdout/stderr 丢弃（输出到 NUL / /dev/null）
        $logFile = $enableLog ? self::getLogFile($pname) : '';
        if ($enableLog && !self::prepareProcessLogFileForWrite($logFile)) {
            self::logLifecycleEvent('log_unwritable', $pname, 0, 'path=' . $logFile);
            $enableLog = false;
            $logFile = '';
        }
        $nullDevice = self::resolveNullDevice();

        // Windows 后台默认优先走 argv 快速路径（Start-Process ArgumentList 数组），
        // 失败时再回退到旧脚本路径，兼容历史行为。
        if (IS_WIN && !$foreground) {
            $argv = self::buildWindowsDetachedPhpArgvFromCommand($pname);
            if ($argv !== []) {
                $fastPathStartedAtNanoseconds = \hrtime(true);
                $pid = self::createWindowsDetachedPhpArgv($argv, BP, $pname, $enableLog);
                $fastPathCostMs = (int)\round(
                    self::monotonicElapsedSeconds($fastPathStartedAtNanoseconds) * 1000,
                );
                if ($pid > 0) {
                    if ($enableLog) {
                        self::setOutput(
                            $pname,
                            "[INFO] windows argv fast path success: pid={$pid}, cost_ms={$fastPathCostMs}" . PHP_EOL,
                            true
                        );
                    }
                    return $pid;
                }
                if ($enableLog) {
                    self::setOutput(
                        $pname,
                        "[WARN] windows argv fast path failed (cost_ms={$fastPathCostMs}), fallback to legacy start script" . PHP_EOL,
                        true
                    );
                }
            }
        }
        
        # ===== Windows 后台模式：proc_open(PowerShell Start-Process) =====
        # 通过 proc_open 调用 PowerShell Start-Process 创建真正独立的子进程。
        # Start-Process 创建的进程不受 proc_open 资源生命周期影响，
        # proc_close 只关闭 PowerShell 本身（它 Start-Process 后立即退出）。
        if (IS_WIN && $availableFunctions['proc_open']) {
            if ($enableLog) {
                self::setOutput($pname, PHP_EOL . '--- Process started at ' . \date('Y-m-d H:i:s') . ' ---' . PHP_EOL . $pname . PHP_EOL, true);
            }

            $phpBinary = self::isWindows() ? self::resolveWindowsPhpBinary() : PHP_BINARY;
            $arguments = $pname;
            if (\preg_match('/^"[^"]+"(.*)$/', $pname, $m)) {
                $arguments = \trim($m[1]);
            } elseif (\str_starts_with($pname, '"' . $phpBinary . '"')) {
                $arguments = \trim(\substr($pname, \strlen('"' . $phpBinary . '"')));
            } elseif (\str_starts_with($pname, $phpBinary)) {
                $arguments = \trim(\substr($pname, \strlen($phpBinary)));
            }

            $scriptPath = self::writeWindowsStartScript($phpBinary, $arguments, BP);
            if ($scriptPath === null) {
                if ($enableLog) {
                    self::setOutput($pname, "[ERROR] failed to prepare windows start script" . PHP_EOL);
                }
            } else {
                $descriptorspec = [
                    0 => ['file', $nullDevice, 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];

                $lastError = null;
                \set_error_handler(function ($type, $msg) use (&$lastError) {
                    $lastError = $msg;
                    return true;
                });
                try {
                    $psProcess = \proc_open(
                        self::buildWindowsPowerShellProcOpenCommand($scriptPath),
                        $descriptorspec,
                        $psPipes,
                        self::resolveWindowsHelperWorkingDirectory(),
                        null,
                        ['bypass_shell' => true]
                    );
                } finally {
                    \restore_error_handler();
                }

                if (\is_resource($psProcess)) {
                    $output = '';
                    $stderr = '';
                    if (isset($psPipes[1])) {
                        @\stream_set_blocking($psPipes[1], false);
                        $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), 0.35);
                        $buffer = '';
                        while (\hrtime(true) < $deadlineNanoseconds) {
                            $chunk = @\fread($psPipes[1], 256);
                            if (\is_string($chunk) && $chunk !== '') {
                                $buffer .= $chunk;
                                if (\str_contains($buffer, "\n")) {
                                    break;
                                }
                            } else {
                                \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
                            }
                        }
                        $output = \trim($buffer);
                        @\fclose($psPipes[1]);
                    }
                    if (isset($psPipes[2])) {
                        @\stream_set_blocking($psPipes[2], false);
                        $bufferErr = '';
                        $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), 0.1);
                        while (\hrtime(true) < $deadlineNanoseconds) {
                            $chunkErr = @\fread($psPipes[2], 256);
                            if (\is_string($chunkErr) && $chunkErr !== '') {
                                $bufferErr .= $chunkErr;
                            } else {
                                \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
                            }
                        }
                        $stderr = \trim($bufferErr);
                        @\fclose($psPipes[2]);
                    }
                    $status = @\proc_get_status($psProcess);
                    self::finishWindowsDetachedHelperProcess($psProcess, $status);
                    @\unlink($scriptPath);

                    if (\is_numeric($output) && $output !== '' && (int)$output > 0) {
                        $pid = (int)$output;
                        $pid = self::setPid($pname, $pid);
                        return $pid;
                    }

                    if ($enableLog && $stderr !== '') {
                        self::setOutput($pname, "[ERROR] start-process failed: {$stderr}" . PHP_EOL);
                    }
                    @\unlink($scriptPath);
                }
            }

            if ($enableLog && $lastError !== null) {
                self::setOutput($pname, "[ERROR] proc_open(powershell) failed: {$lastError}" . PHP_EOL);
            }
        }
        
        # ===== Linux/Mac 后台模式：proc_open + nohup =====
        if (!IS_WIN && $availableFunctions['proc_open']) {
            $escapedBp = \escapeshellarg(BP);
            // The backgrounded `cd && ...` list runs in a subshell. `exec`
            // replaces that exact PID with nohup/PHP so `$!` is the managed
            // process, not a short-lived launcher that pollutes pid_index.
            if ($enableLog) {
                $command = 'cd ' . $escapedBp . ' && exec nohup ' . $pname . ' >> "' . $logFile . '" 2>&1 & echo $!';
            } else {
                $command = 'cd ' . $escapedBp . ' && exec nohup ' . $pname . ' > /dev/null 2>&1 & echo $!';
            }
            
            if ($enableLog) {
                self::setOutput($pname, PHP_EOL . '--- Process started at ' . \date('Y-m-d H:i:s') . ' ---' . PHP_EOL . $command . PHP_EOL, true);
            }
            
            $descriptorspec = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            
            $lastError = null;
            \set_error_handler(function ($type, $msg) use (&$lastError) {
                $lastError = $msg;
                return true;
            });
            try {
                $process = \proc_open($command, $descriptorspec, $procPipes, BP);
            } finally {
                \restore_error_handler();
            }
            
            if (\is_resource($process)) {
                $pid = 0;
                // 先关闭 stdin 写端，避免子 shell 在读取 stdin 时阻塞导致不退出、父进程 stream_get_contents 永远等不到 EOF（Linux 不加 -frontend 时“退不出来”的根因）
                if (isset($procPipes[0])) {
                    @\fclose($procPipes[0]);
                    $procPipes[0] = null;
                }
                // 非阻塞模式也短暂读取一次 PID 回显，提升后台拉起稳定性（避免“已启动但无法确认”的抖动）
                if (isset($procPipes[1])) {
                    if ($block) {
                        \stream_set_blocking($procPipes[1], true);
                        $output = \stream_get_contents($procPipes[1]);
                        $output = \trim($output);
                        if (\is_numeric($output)) {
                            $pid = (int)$output;
                        }
                    } else {
                        \stream_set_blocking($procPipes[1], false);
                        $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), 0.35);
                        $buffer = '';
                        while (\hrtime(true) < $deadlineNanoseconds) {
                            $chunk = \fread($procPipes[1], 64);
                            if ($chunk !== false && $chunk !== '') {
                                $buffer .= $chunk;
                                if (\str_contains($buffer, "\n")) {
                                    break;
                                }
                            } else {
                                \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
                            }
                        }
                        $output = \trim($buffer);
                        if (\is_numeric($output)) {
                            $pid = (int)$output;
                        }
                    }
                }
                if ($block && $pid <= 0) {
                    $pid = (int) \proc_get_status($process)['pid'];
                }
                if (isset($procPipes[1])) @\fclose($procPipes[1]);
                if (isset($procPipes[2])) @\fclose($procPipes[2]);
                @\proc_close($process);
                
                if ($pid > 0) {
                    $pid = self::setPid($pname, $pid);
                    return $pid;
                }
                return 0;
            }
            
            if ($enableLog && $lastError !== null) {
                self::setOutput($pname, "[ERROR] proc_open failed: {$lastError}" . PHP_EOL);
            }
        }
        
        # 方案4: Linux/Mac nohup 后台启动
        if (!IS_WIN && $availableFunctions['exec']) {
            $redirect = $enableLog ? '>> "' . $logFile . '" 2>&1' : '> /dev/null 2>&1';
            $nohupCommand = 'nohup ' . $pname . ' ' . $redirect . ' & echo $!';
            $output = [];
            \exec($nohupCommand, $output);
            if (!empty($output) && \is_numeric($output[0])) {
                $pid = (int)$output[0];
                $pid = self::setPid($pname, $pid);
                return $pid;
            }
        }
        
        return 0;
    }

    /**
     * 使用原生 argv 拉起独立 PHP 子进程。
     *
     * POSIX 通过短命 pcntl launcher 直接 exec PHP；Windows 通过
     * Start-Process ArgumentList 数组启动。两条路径都不经过 shell 字符串解析，
     * 并返回实际 PHP 子进程 PID。
     *
     * @param list<string> $argv
     */
    public static function createDetachedPhpArgv(
        array $argv,
        string $cwd,
        string $processIdentity,
        ?bool $enableLog = null,
        ?string $outputPath = null,
        ?string $errorPath = null,
    ): int {
        $argv = self::normalizeManagedPhpArgv($argv);
        if ($argv === []) {
            throw new \InvalidArgumentException('Detached PHP argv is invalid or does not use the current PHP binary.');
        }

        $resolvedCwd = \realpath($cwd);
        if ($resolvedCwd === false || !\is_dir($resolvedCwd)) {
            throw new \InvalidArgumentException('Detached PHP working directory does not exist.');
        }

        if (IS_WIN) {
            $resolvedCwd = self::resolveWindowsPersistentPath($resolvedCwd);
            $argv = \array_map(
                static fn (string $argument): string => self::resolveWindowsPersistentPath($argument),
                $argv
            );
        }

        $processIdentity = \trim($processIdentity);
        if ($processIdentity === '' || \preg_match('/--?name[=\s]+/', $processIdentity) !== 1) {
            throw new \InvalidArgumentException('Detached PHP process identity requires an explicit --name.');
        }

        if (IS_WIN) {
            $pid = self::createWindowsDetachedPhpArgv(
                $argv,
                $resolvedCwd,
                $processIdentity,
                $enableLog,
                $outputPath,
                $errorPath,
            );
            if ($pid <= 0) {
                throw new \RuntimeException('Windows detached PHP argv launcher did not return a child PID.');
            }

            return $pid;
        }

        // WLS HTTP workers must not pcntl_fork() in-process: the child becomes a
        // zombie under the worker and never reaches the target argv. PHP-FPM
        // pools commonly disable pcntl_* as well. Both request runtimes use a
        // short-lived CLI helper that forks + setsid + exec instead.
        $inWlsWorker = \trim((string)(\getenv('WLS_WORKER_ID') ?: ($_ENV['WLS_WORKER_ID'] ?? '') )) !== '';
        $inFpmWorker = PHP_SAPI === 'fpm-fcgi';
        $pid = ($inWlsWorker || $inFpmWorker)
            ? self::createPosixDetachedPhpArgvOutOfProcess(
                $argv,
                $resolvedCwd,
                $processIdentity,
                $enableLog,
                $outputPath,
                $errorPath,
            )
            : self::createPosixDetachedPhpArgv(
                $argv,
                $resolvedCwd,
                $processIdentity,
                $enableLog,
                $outputPath,
                $errorPath,
            );
        if ($pid <= 0) {
            throw new \RuntimeException('POSIX detached PHP fork/exec did not return a child PID.');
        }

        // The launcher may have published this lease before the target exec
        // completed. Never reintroduce the raw PID into the generic trust
        // cache here; later operations must prove the live managed identity.
        return self::setPid($processIdentity, $pid, false);
    }

    /**
     * Start {@see bin/posix_detached_spawn.php} via proc_open so fork/exec runs
     * outside the WLS worker process.
     *
     * @param list<string> $argv
     */
    private static function createPosixDetachedPhpArgvOutOfProcess(
        array $argv,
        string $cwd,
        string $processIdentity,
        ?bool $enableLog,
        ?string $outputPath,
        ?string $errorPath,
    ): int {
        $helper = BP . 'app' . DS . 'code' . DS . 'Weline' . DS . 'Framework' . DS
            . 'System' . DS . 'Process' . DS . 'bin' . DS . 'posix_detached_spawn.php';
        if (!\is_file($helper)) {
            throw new \RuntimeException('POSIX detached spawn helper is missing: ' . $helper);
        }
        $cliPhpBinary = self::resolvePosixCliPhpBinary();
        $argv[0] = $cliPhpBinary;

        $logEnabled = $enableLog ?? self::isLogEnabled();
        $stdoutPath = '/dev/null';
        $stderrPath = '/dev/null';
        if ($logEnabled) {
            $candidate = $outputPath ?: self::getLogFile($processIdentity);
            if (self::prepareProcessLogFileForWrite($candidate)) {
                $stdoutPath = $candidate;
            }
            $errorCandidate = $errorPath ?: $stdoutPath;
            if (self::prepareProcessLogFileForWrite($errorCandidate)) {
                $stderrPath = $errorCandidate;
            }
        }

        $configJson = \json_encode([
            'cwd' => $cwd,
            'argv' => \array_values($argv),
            'stdout' => $stdoutPath,
            'stderr' => $stderrPath,
        ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (!\is_string($configJson) || $configJson === '') {
            throw new \RuntimeException('POSIX detached spawn config could not be encoded.');
        }
        if (\strlen($configJson) > 1_048_576) {
            throw new \RuntimeException('POSIX detached spawn config exceeds the secure size limit.');
        }

        $configDir = Env::varDir() . 'process' . DS . 'spawn';
        if (!\is_dir($configDir) && !@\mkdir($configDir, 0700, true) && !\is_dir($configDir)) {
            throw new \RuntimeException('POSIX detached spawn config directory is unavailable.');
        }
        \clearstatcache(true, $configDir);
        $configDirStat = @\lstat($configDir);
        $effectiveUid = \function_exists('posix_geteuid') ? @\posix_geteuid() : false;
        if (
            !\is_array($configDirStat)
            || (((int)($configDirStat['mode'] ?? 0) & 0170000) !== 0040000)
            || \is_link($configDir)
            || !\is_int($effectiveUid)
            || $effectiveUid < 0
            || (int)($configDirStat['uid'] ?? -1) !== $effectiveUid
        ) {
            throw new \RuntimeException('POSIX detached spawn config directory identity is unsafe.');
        }
        if (!@\chmod($configDir, 0700)) {
            throw new \RuntimeException('POSIX detached spawn config directory permissions could not be restricted.');
        }
        \clearstatcache(true, $configDir);
        $configDirStat = @\lstat($configDir);
        if (
            !\is_array($configDirStat)
            || (((int)($configDirStat['mode'] ?? 0) & 0170000) !== 0040000)
            || (((int)($configDirStat['mode'] ?? 0) & 0777) !== 0700)
            || (int)($configDirStat['uid'] ?? -1) !== $effectiveUid
        ) {
            throw new \RuntimeException('POSIX detached spawn config directory permissions are unsafe.');
        }

        $configPath = $configDir . DS . 'spawn-' . \bin2hex(\random_bytes(16)) . '.json';
        $configHandle = @\fopen($configPath, 'xb');
        if (!\is_resource($configHandle)) {
            throw new \RuntimeException('POSIX detached spawn config could not be written.');
        }
        $configReady = false;
        try {
            if (!@\chmod($configPath, 0600)) {
                throw new \RuntimeException('POSIX detached spawn config permissions could not be restricted.');
            }
            $configStat = @\fstat($configHandle);
            if (
                !\is_array($configStat)
                || (((int)($configStat['mode'] ?? 0) & 0170000) !== 0100000)
                || (((int)($configStat['mode'] ?? 0) & 0777) !== 0600)
                || (int)($configStat['nlink'] ?? 0) !== 1
                || (int)($configStat['uid'] ?? -1) !== $effectiveUid
            ) {
                throw new \RuntimeException('POSIX detached spawn config identity is unsafe.');
            }

            $remaining = $configJson;
            while ($remaining !== '') {
                $written = @\fwrite($configHandle, $remaining);
                if (!\is_int($written) || $written <= 0) {
                    throw new \RuntimeException('POSIX detached spawn config could not be written completely.');
                }
                $remaining = (string)\substr($remaining, $written);
            }
            if (!@\fflush($configHandle)) {
                throw new \RuntimeException('POSIX detached spawn config could not be flushed.');
            }
            if (!\function_exists('fsync') || !@\fsync($configHandle)) {
                throw new \RuntimeException('POSIX detached spawn config could not be synchronized.');
            }
            $configReady = true;
        } finally {
            @\fclose($configHandle);
            if (!$configReady) {
                @\unlink($configPath);
            }
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        try {
            $process = @\proc_open(
                [$cliPhpBinary, $helper, $configPath],
                $descriptors,
                $pipes,
                $cwd,
                self::buildDetachedSpawnEnvironment(),
                ['bypass_shell' => true]
            );
            if (!\is_resource($process)) {
                throw new \RuntimeException('POSIX detached spawn helper proc_open failed.');
            }

            if (isset($pipes[0]) && \is_resource($pipes[0])) {
                @\fclose($pipes[0]);
            }
            $stdout = isset($pipes[1]) && \is_resource($pipes[1])
                ? \trim((string)\stream_get_contents($pipes[1]))
                : '';
            $stderr = isset($pipes[2]) && \is_resource($pipes[2])
                ? \trim((string)\stream_get_contents($pipes[2]))
                : '';
            if (isset($pipes[1]) && \is_resource($pipes[1])) {
                @\fclose($pipes[1]);
            }
            if (isset($pipes[2]) && \is_resource($pipes[2])) {
                @\fclose($pipes[2]);
            }
            $exitCode = @\proc_close($process);
            if ($exitCode !== 0 || $stdout === '' || !\ctype_digit($stdout)) {
                throw new \RuntimeException(
                    'POSIX detached spawn helper failed'
                    . ($exitCode !== 0 ? " exit={$exitCode}" : '')
                    . ($stderr !== '' ? " stderr={$stderr}" : '')
                    . ($stdout !== '' ? " stdout={$stdout}" : '')
                );
            }

            return (int)$stdout;
        } finally {
            @\unlink($configPath);
        }
    }

    private static function resolvePosixCliPhpBinary(): string
    {
        $current = \realpath(PHP_BINARY) ?: PHP_BINARY;
        $candidates = [];
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || \basename($current) === 'php') {
            $candidates[] = $current;
        }
        $candidates[] = \dirname(\dirname($current)) . DS . 'bin' . DS . 'php';
        $candidates[] = \dirname($current) . DS . 'php';

        foreach (\array_unique($candidates) as $candidate) {
            $resolved = \realpath($candidate);
            if ($resolved !== false && \is_file($resolved) && \is_executable($resolved)) {
                return $resolved;
            }
        }

        throw new \RuntimeException('POSIX detached spawn CLI PHP binary is unavailable.');
    }

    /**
     * Environment for out-of-process detached workers.
     *
     * Strip WLS_* so queue:run / bin/w do not inherit HTTP-worker runtime hooks
     * (shared-memory clients, supervisor topology) from the parent WLS process.
     *
     * @return array<string, string>
     */
    private static function buildDetachedSpawnEnvironment(): array
    {
        $env = [];
        foreach ($_ENV as $key => $value) {
            if (!\is_string($key) || (!\is_scalar($value) && !$value instanceof \Stringable)) {
                continue;
            }
            if (\str_starts_with($key, 'WLS_')) {
                continue;
            }
            $env[$key] = (string)$value;
        }
        if (!isset($env['PATH']) || $env['PATH'] === '') {
            $path = \getenv('PATH');
            $env['PATH'] = \is_string($path) && $path !== ''
                ? $path
                : '/usr/bin:/bin:/usr/sbin:/sbin';
        }
        $env['WELINE_DETACHED_QUEUE_WORKER'] = '1';

        return $env;
    }

    /**
     * Fork the already-loaded CLI once, create a detached session, then exec the
     * requested PHP argv. This removes the extra PHP -r launcher from Master and
     * shared-sidecar cold starts while still giving the parent the real PID.
     *
     * @param list<string> $argv
     */
    private static function createPosixDetachedPhpArgv(
        array $argv,
        string $cwd,
        string $processIdentity,
        ?bool $enableLog,
        ?string $outputPath,
        ?string $errorPath,
    ): int {
        $disabledFunctions = \array_map(
            'trim',
            \explode(',', \ini_get('disable_functions') ?: '')
        );
        foreach ([
            'pcntl_fork',
            'pcntl_exec',
            'posix_setsid',
            'posix_kill',
            'stream_socket_pair',
        ] as $required) {
            if (!\function_exists($required)
                || \in_array($required, $disabledFunctions, true)
            ) {
                throw new \RuntimeException(
                    'POSIX detached PHP fork/exec requires function: ' . $required
                );
            }
        }

        $openFileDescriptors = self::listUnixOpenFileDescriptors();
        if ($openFileDescriptors === null) {
            throw new \RuntimeException(
                'POSIX detached PHP fork/exec cannot enumerate inherited descriptors.'
            );
        }

        $logEnabled = $enableLog ?? self::isLogEnabled();
        $stdoutPath = '/dev/null';
        $stderrPath = '/dev/null';
        if ($logEnabled) {
            $candidate = $outputPath ?: self::getLogFile($processIdentity);
            if (self::prepareProcessLogFileForWrite($candidate)) {
                $stdoutPath = $candidate;
            } else {
                self::logLifecycleEvent(
                    'log_unwritable',
                    $processIdentity,
                    0,
                    'detached fork/exec log unavailable'
                );
            }
            $errorCandidate = $errorPath ?: $stdoutPath;
            if (self::prepareProcessLogFileForWrite($errorCandidate)) {
                $stderrPath = $errorCandidate;
            }
        }

        $execGate = @\stream_socket_pair(
            \STREAM_PF_UNIX,
            \STREAM_SOCK_STREAM,
            \STREAM_IPPROTO_IP
        );
        if (!\is_array($execGate)
            || !\is_resource($execGate[0] ?? null)
            || !\is_resource($execGate[1] ?? null)
        ) {
            throw new \RuntimeException(
                'POSIX detached PHP fork/exec cannot create the lease authorization gate.'
            );
        }

        $pid = @\pcntl_fork();
        if ($pid < 0) {
            @\fclose($execGate[0]);
            @\fclose($execGate[1]);
            return 0;
        }
        if ($pid > 0) {
            @\fclose($execGate[1]);
            // A freshly forked PID can reuse a number previously cached by
            // this long-lived parent. Clear that cache before publishing any
            // pre-exec record, then keep this registration untrusted.
            self::untrustPid($pid);
            try {
                // The lease is committed before exec, but a raw PID must not
                // enter the parent's generic trust fast path. The exec'd child
                // may register itself in its own process after bootstrap.
                self::setPid($processIdentity, $pid, false);
            } catch (\Throwable $throwable) {
                self::untrustPid($pid);
                // The child has not called exec(). Closing the gate without GO
                // makes that exact child terminate itself; the parent never
                // signals an unleased raw PID.
                @\fwrite($execGate[0], 'A');
                @\fclose($execGate[0]);
                throw new \RuntimeException(
                    'POSIX detached PHP child did not publish its managed process lease'
                    . ' (pid=' . $pid
                    . ', name=' . self::getTaskName($processIdentity)
                    . ', child_action=self_fence).',
                    0,
                    $throwable
                );
            }

            $authorized = @\fwrite($execGate[0], 'G') === 1;
            @\fflush($execGate[0]);
            @\fclose($execGate[0]);
            if (!$authorized) {
                try {
                    self::removeManagedProcessLeaseRecord(
                        $pid,
                        $processIdentity,
                        self::getManagedIdentityLaunchId($processIdentity)
                    );
                } catch (\Throwable) {
                    // The child still fails closed on EOF. A stale exact lease
                    // is safer than signaling a PID whose ownership is unknown.
                }
                throw new \RuntimeException(
                    'POSIX detached PHP child lease authorization could not be delivered'
                    . ' (pid=' . $pid
                    . ', name=' . self::getTaskName($processIdentity)
                    . ', child_action=self_fence).'
                );
            }
            return $pid;
        }

        @\fclose($execGate[0]);
        $sessionId = @\posix_setsid();
        if (!\is_int($sessionId) || $sessionId <= 0) {
            @\fclose($execGate[1]);
            @\posix_kill((int)\getmypid(), \defined('SIGKILL') ? \SIGKILL : 9);
            exit(70);
        }
        $authorization = @\fread($execGate[1], 1);
        @\fclose($execGate[1]);
        if ($authorization !== 'G') {
            @\posix_kill((int)\getmypid(), \defined('SIGKILL') ? \SIGKILL : 9);
            exit(70);
        }

        if (!@\chdir($cwd)) {
            try {
                self::removeManagedProcessLeaseRecord(
                    (int)\getmypid(),
                    $processIdentity,
                    self::getManagedIdentityLaunchId($processIdentity)
                );
            } catch (\Throwable) {
                // The child still terminates before exec. Retaining an exact,
                // untrusted stale lease is safer than running from the wrong cwd.
            }
            @\posix_kill((int)\getmypid(), \defined('SIGKILL') ? \SIGKILL : 9);
            exit(70);
        }
        self::closeUnixDescriptorsBeforeExec($openFileDescriptors);
        @\fclose(\STDIN);
        @\fclose(\STDOUT);
        @\fclose(\STDERR);
        $stdin = @\fopen('/dev/null', 'rb');
        $stdout = @\fopen($stdoutPath, 'ab');
        if (!\is_resource($stdout)) {
            $stdout = @\fopen('/dev/null', 'ab');
        }
        $stderr = @\fopen($stderrPath, 'ab');
        if (!\is_resource($stderr)) {
            $stderr = @\fopen('/dev/null', 'ab');
        }

        $php = (string)\array_shift($argv);
        @\pcntl_exec($php, $argv);
        $errorCode = \function_exists('pcntl_get_last_error')
            ? \pcntl_get_last_error()
            : 0;
        $errorText = \function_exists('pcntl_strerror')
            ? \pcntl_strerror($errorCode)
            : 'unknown';
        @\fwrite(
            $stderr,
            '[ERROR] POSIX detached pcntl_exec failed errno=' . $errorCode
            . ' message=' . $errorText
            . ' executable=' . \basename($php)
            . PHP_EOL
        );
        @\fflush($stderr);
        @\posix_kill((int)\getmypid(), \defined('SIGKILL') ? \SIGKILL : 9);

        throw new \RuntimeException('POSIX detached pcntl_exec failed.');
    }

    /**
     * Close inherited descriptors in the forked child before pcntl_exec.
     *
     * @param list<int> $openFileDescriptors
     */
    private static function closeUnixDescriptorsBeforeExec(array $openFileDescriptors): void
    {
        if (\function_exists('get_resources')) {
            foreach (\get_resources('stream') as $resource) {
                if (!\is_resource($resource)
                    || $resource === \STDIN
                    || $resource === \STDOUT
                    || $resource === \STDERR
                ) {
                    continue;
                }
                try {
                    @\fclose($resource);
                } catch (\Throwable) {
                    // Another PHP resource alias may already have closed the
                    // same underlying descriptor.
                }
            }
        }

        if (!\class_exists(\FFI::class)) {
            return;
        }
        try {
            $libc = \FFI::cdef('int close(int fd);');
            foreach ($openFileDescriptors as $fd) {
                if ($fd > 2) {
                    $libc->close($fd);
                }
            }
        } catch (\Throwable) {
            // PHP streams were already closed; remaining native handles rely
            // on their close-on-exec flag.
        }
    }

    /**
     * @param array<int, mixed> $argv
     * @return list<string>
     */
    private static function normalizeManagedPhpArgv(array $argv): array
    {
        if (\count($argv) < 2) {
            return [];
        }

        $normalized = [];
        foreach (\array_values($argv) as $argument) {
            if (!\is_scalar($argument) && !$argument instanceof \Stringable) {
                return [];
            }
            $argument = (string)$argument;
            if ($argument === '' || \str_contains($argument, "\0")) {
                return [];
            }
            $normalized[] = $argument;
        }

        $expectedPhp = \realpath(PHP_BINARY) ?: PHP_BINARY;
        $actualPhp = \realpath($normalized[0]) ?: $normalized[0];
        $sameBinary = IS_WIN
            ? \strcasecmp($expectedPhp, $actualPhp) === 0
            : $expectedPhp === $actualPhp;

        return $sameBinary ? $normalized : [];
    }

    /**
     * Windows：用 PowerShell Start-Process，且 ArgumentList 为字符串数组，避免「整段命令行」经 ANSI/控制台编码后损坏（中文 BP、中文参数等），导致 PID 回传为空。
     *
     * @param list<string> $argv [php.exe 路径, 脚本绝对路径, ...脚本 argv]
     * @param string       $cwd  WorkingDirectory（一般为 BP）
     * @param string       $pnameForRegistry 与 {@see create()} 相同语义的命令行（须含 --name=），用于 setPid/日志
     */
    public static function createWindowsDetachedPhpArgv(
        array $argv,
        string $cwd,
        string $pnameForRegistry,
        ?bool $enableLog = null,
        ?string $outputPath = null,
        ?string $errorPath = null,
    ): int {
        if (!IS_WIN || \count($argv) < 2) {
            return 0;
        }

        $disabledFunctions = \array_map('trim', \explode(',', \ini_get('disable_functions') ?: ''));
        if (!\function_exists('proc_open') || \in_array('proc_open', $disabledFunctions, true)) {
            return 0;
        }

        if ($enableLog === null) {
            $enableLog = self::isLogEnabled();
        }

        $processInfo = self::ensureProcessName($pnameForRegistry);
        $pname = $processInfo['command'];

        if ($enableLog) {
            $outputPath = $outputPath ?: self::getLogFile($pname);
            if (!self::prepareProcessLogFileForWrite($outputPath)) {
                $outputPath = null;
            }
            $errorPath = $errorPath ?: (($outputPath ?: self::getLogFile($pname)) . '.stderr.log');
            if ($outputPath !== null
                && \strcasecmp(\str_replace('/', '\\', $outputPath), \str_replace('/', '\\', $errorPath)) === 0
            ) {
                $errorPath = $outputPath . '.stderr.log';
            }
            if (!self::prepareProcessLogFileForWrite($errorPath)) {
                $errorPath = null;
            }
        } else {
            $outputPath = null;
            $errorPath = null;
        }

        $scriptPath = self::writeWindowsStartScriptArgv($argv, $cwd, $outputPath, $errorPath);
        if ($scriptPath === null) {
            return 0;
        }

        if ($enableLog) {
            self::setOutput(
                $pname,
                PHP_EOL . '--- Process started at ' . \date('Y-m-d H:i:s') . " (Windows argv Start-Process)\n" . $pname . PHP_EOL,
                true
            );
        }

        $descriptorspec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $lastError = null;
        \set_error_handler(static function ($type, $msg) use (&$lastError): bool {
            $lastError = $msg;

            return true;
        });
        try {
            $psProcess = \proc_open(
                self::buildWindowsPowerShellProcOpenCommand($scriptPath),
                $descriptorspec,
                $psPipes,
                self::resolveWindowsHelperWorkingDirectory(),
                null,
                ['bypass_shell' => true]
            );
        } finally {
            \restore_error_handler();
        }

        $pid = 0;
        if (\is_resource($psProcess)) {
            if (isset($psPipes[0])) {
                @\fclose($psPipes[0]);
            }
            $output = '';
            $stderr = '';
            // 非阻塞读取 PID 回传，避免 PowerShell 脚本异常挂起拖慢 Master 启动编排。
            if (isset($psPipes[1])) {
                @\stream_set_blocking($psPipes[1], false);
            }
            if (isset($psPipes[2])) {
                @\stream_set_blocking($psPipes[2], false);
            }
            $deadlineNanoseconds = self::monotonicDeadlineFrom(
                \hrtime(true),
                self::resolveWindowsStartProcessPidEchoTimeout(),
            );
            while (\hrtime(true) < $deadlineNanoseconds) {
                if (isset($psPipes[1])) {
                    $chunk = @\fread($psPipes[1], 256);
                    if (\is_string($chunk) && $chunk !== '') {
                        $output .= $chunk;
                    }
                }
                if (isset($psPipes[2])) {
                    $chunkErr = @\fread($psPipes[2], 256);
                    if (\is_string($chunkErr) && $chunkErr !== '') {
                        $stderr .= $chunkErr;
                    }
                }
                if (\str_contains($output, "\n")) {
                    break;
                }
                \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
            }
            $output = \trim($output);
            $output = \preg_replace('/^\xEF\xBB\xBF/', '', $output) ?? $output;
            $stderr = \trim($stderr);
            if (isset($psPipes[1])) {
                @\fclose($psPipes[1]);
            }
            if (isset($psPipes[2])) {
                @\fclose($psPipes[2]);
            }
            $status = @\proc_get_status($psProcess);
            self::finishWindowsDetachedHelperProcess($psProcess, $status);
            @\unlink($scriptPath);

            if ($output !== '' && \ctype_digit($output) && (int) $output > 0) {
                $pid = (int) $output;
                $pid = self::setPid($pname, $pid);
            }

            if ($enableLog && $stderr !== '') {
                self::setOutput($pname, "[ERROR] start-process(argv) failed: {$stderr}" . PHP_EOL);
            }
        }

        if ($enableLog && $lastError !== null) {
            self::setOutput($pname, "[ERROR] proc_open(powershell argv) failed: {$lastError}" . PHP_EOL);
        }

        return $pid;
    }

    /**
     * 通过进程名查找 PHP 进程 PID
     * 
     * 委托给系统驱动实现
     *
     * @param string $pname 进程名
     * @return int PID，未找到返回 0
     */
    public static function findPhpProcessPid(string $pname): int
    {
        return self::getDriver()->findPhpProcessPid($pname);
    }

    /**
     * 启动 PHP 内置服务器并返回 PID
     * 
     * 委托给系统驱动实现
     *
     * @param string $docRoot 文档根目录
     * @param int $port 端口
     * @param string $logFile 日志文件
     * @return int PID，失败返回 0
     */
    public static function startBuiltInServer(string $docRoot, int $port, string $logFile): int
    {
        return self::getDriver()->startBuiltInServer($docRoot, $port, $logFile);
    }

    /**
     * 注册进程 PID。同时更新 name_index.json 和 pid_index.json 索引。
     * 
     * 注：不再创建 {pid}.pid 文件，反向查找统一使用 pid_index.json
     *
     * @param bool $trustPid false 仅用于 exec 前 pending lease；该 PID 不得
     *        进入父进程 generic trust fast path。
     */
    public static function setPid(string $pname, int $pid, bool $trustPid = true): int
    {
        $identitySource = self::normalizeWindowsCommandLineEncoding($pname);
        $pname = self::buildManagedIdentity($identitySource);
        $pid_file  = self::getPidFile($pname, $pid);
        $task_name = self::getTaskName($pname);

        $identityRecord = self::buildProcessIdentityRecord($pname, $pid, $task_name);
        $sourceLaunchId = self::getManagedIdentityLaunchId($identitySource);
        if ($sourceLaunchId !== '') {
            $identityRecord['launch_id'] = $sourceLaunchId;
        }
        $sourceEpoch = \trim(self::extractCommandLineArg($identitySource, 'epoch'));
        if ($sourceEpoch !== '' && \ctype_digit($sourceEpoch)) {
            $identityRecord['epoch'] = (int) $sourceEpoch;
        }
        $payloadData = \array_merge([
            'pid' => $pid,
            'time' => time(),
            'date' => date('Y-m-d H:i:s'),
            'pname' => $pname,
            'task_name' => $task_name,
        ], $identityRecord);
        $jsonFlags = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;
        if (\defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $jsonFlags |= \JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $payload = \json_encode($payloadData, $jsonFlags);
        if (!\is_string($payload) || $payload === '') {
            $payload = \json_encode([
                'pid' => $pid,
                'time' => \time(),
                'date' => \date('Y-m-d H:i:s'),
                'pname' => $pname,
                'task_name' => $task_name,
            ], $jsonFlags) ?: '{"pid":' . $pid . '}';
        }
        $dir = \dirname($pid_file);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }

        $registered = false;
        self::withManagedIndexLock(static function () use (
            $pid_file,
            $payload,
            $pname,
            $pid,
            $trustPid,
            &$registered
        ): void {
            $hadPreviousLease = \is_file($pid_file);
            $previousPayload = $hadPreviousLease ? @\file_get_contents($pid_file) : null;
            if ($hadPreviousLease && !\is_string($previousPayload)) {
                return;
            }

            $previousIndexes = self::updateIndexes($pname, $pid, $pid_file);
            if (!\is_array($previousIndexes)) {
                return;
            }

            $restoreIndexes = static function (array $snapshots): void {
                self::writeNameIndex((array)($snapshots['name'] ?? []));
                self::writePidIndex((array)($snapshots['pid'] ?? []));
                self::writePortIndex((array)($snapshots['port'] ?? []));
            };

            // The exact lease is the commit marker and is published last.
            if (!self::atomicWrite($pid_file, $payload)) {
                $restoreIndexes($previousIndexes);
                return;
            }

            $verified = self::getManagedProcessLeaseRecord($pid, $pname);
            if ($verified === []
                || self::buildManagedIdentity((string)($verified['pname'] ?? '')) !== $pname) {
                if (\is_string($previousPayload)) {
                    self::atomicWrite($pid_file, $previousPayload);
                } else {
                    @\unlink($pid_file);
                }
                $restoreIndexes($previousIndexes);
                return;
            }

            if ($trustPid) {
                self::markPidAsTrusted($pid);
            }
            $registered = true;
        }, true);

        if (!$registered) {
            throw new \RuntimeException(
                'Failed to publish managed process lease for ' . $task_name . ' (pid=' . $pid . ')'
            );
        }

        // 记录进程创建日志；只允许 canonical identity 跨日志边界。
        self::logLifecycleEvent('create', $pname, $pid);
        
        return $pid;
    }

    /**
     * @DESC          # 获取进程数据
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 下午5:13
     * 参数区：
     * @param string $pname
     * @param string $key
     * @return array|string
     */
    public static function getData(string $pname, string $key = ''): mixed
    {
        $pid_file = self::getPidFile($pname);
        if (!\is_file($pid_file)) {
            return $key ? null : [];
        }
        $raw = '';
        $fp  = @\fopen($pid_file, 'rb');
        if ($fp && \flock($fp, \LOCK_SH)) {
            $raw = \stream_get_contents($fp);
            \flock($fp, \LOCK_UN);
            \fclose($fp);
        } else {
            if ($fp) {
                \fclose($fp);
            }
            $raw = @\file_get_contents($pid_file) ?: '';
        }
        $data = \json_decode($raw, true) ?: [];
        
        // 从 PID 文件读取的 PID 自动标记为受信任（跳过后续命令行校验）
        if ($key && isset($data[$key])) {
            return $data[$key];
        }
        return $data;
    }

    /**
     * @DESC          # 设置进程数据
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 下午5:12
     * 参数区：
     * @param string $pname
     * @param string $key
     * @param string $value
     * @return array
     */
    public static function setData(string $pname, string $key, string $value): array
    {
        return self::setProcessMetadata($pname, [$key => $value]);
    }

    /**
     * 合并写入进程元数据。
     */
    public static function setProcessMetadata(string $pname, array $metadata): array
    {
        if (empty($metadata)) {
            $data = self::getData($pname);
            return \is_array($data) ? $data : [];
        }

        $pid_file = self::getPidFile($pname);
        $dir = \dirname($pid_file);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }

        $data = self::getData($pname);
        if (!\is_array($data)) {
            $data = [];
        }

        foreach ($metadata as $metaKey => $metaValue) {
            $data[$metaKey] = $metaValue;
        }

        self::atomicWrite($pid_file, \json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE));

        return $data;
    }

    /**
     * 通过 PID 读取进程记录。
     */
    public static function getProcessRecordByPid(int $pid): array
    {
        if ($pid <= 0) {
            return [];
        }

        $pidIndex = self::readPidIndex();
        $entry = $pidIndex[$pid] ?? null;
        if (!\is_array($entry)) {
            return [];
        }

        $jsonPath = (string) ($entry['jsonPath'] ?? '');
        if ($jsonPath !== '' && \is_file($jsonPath)) {
            $raw = @\file_get_contents($jsonPath);
            $data = \json_decode($raw ?: '', true);
            if (\is_array($data)) {
                return $data;
            }
        }

        $pname = (string) ($entry['pname'] ?? '');
        if ($pname === '') {
            return [];
        }

        $data = self::getData($pname);
        return \is_array($data) ? $data : [];
    }
    /**
     * Read one committed managed-process lease.
     *
     * The exact per-PID lease is the authority. Aggregate PID/name indexes are
     * rebuildable discovery caches: when present and valid they may veto an
     * explicit conflict, but absence or a publication window cannot erase an
     * otherwise valid exact lease.
     */
    public static function getManagedProcessLeaseRecord(int $pid, string $expectedPname): array
    {
        $expectedPname = \trim($expectedPname);
        if ($pid <= 0 || $expectedPname === '') {
            return [];
        }

        $expectedPnameKey = self::buildPnameKey($expectedPname);
        $expectedProcessName = self::getTaskName($expectedPname);
        $expectedManagedIdentity = self::buildManagedIdentity($expectedPname);
        $requiresExactGeneration = self::getManagedIdentityLaunchId($expectedManagedIdentity) !== ''
            || self::extractCommandLineArg($expectedManagedIdentity, 'epoch') !== '';
        if ($expectedPnameKey === '' || $expectedProcessName === '') {
            return [];
        }

        $jsonPath = self::getPidFile($expectedPname, $pid);
        if (!\is_file($jsonPath)) {
            return [];
        }

        $handle = @\fopen($jsonPath, 'rb');
        if (!\is_resource($handle) || !@\flock($handle, \LOCK_SH)) {
            if (\is_resource($handle)) {
                @\fclose($handle);
            }
            return [];
        }
        try {
            $content = \stream_get_contents($handle);
            $decoded = \is_string($content) ? \json_decode($content, true) : null;
            $record = \is_array($decoded) && \json_last_error() === \JSON_ERROR_NONE
                ? $decoded
                : [];
        } finally {
            @\flock($handle, \LOCK_UN);
            @\fclose($handle);
        }

        $recordedPname = \trim((string)($record['pname'] ?? ''));
        if ((int)($record['record_version'] ?? 0) !== self::PROCESS_RECORD_VERSION
            || (int)($record['pid'] ?? 0) !== $pid
            || $recordedPname === ''
            || ($requiresExactGeneration
                && self::buildManagedIdentity($recordedPname) !== $expectedManagedIdentity)
            || (string)($record['pname_key'] ?? '') !== $expectedPnameKey
            || self::buildPnameKey($recordedPname) !== $expectedPnameKey
            || self::getRecordedProcessName($record) !== $expectedProcessName) {
            return [];
        }

        $normalizePath = static function (string $path): string {
            $normalized = \str_replace('\\', '/', @\realpath($path) ?: $path);
            return PHP_OS_FAMILY === 'Windows' ? \strtolower($normalized) : $normalized;
        };
        $pathsEquivalent = static function (string $left, string $right) use ($normalizePath): bool {
            if (\is_link($left) || \is_link($right)) {
                return false;
            }
            if (\hash_equals($normalizePath($left), $normalizePath($right))) {
                return true;
            }
            if (PHP_OS_FAMILY !== 'Windows'
                || !\is_file($left)
                || !\is_file($right)
            ) {
                return false;
            }
            $leftName = \strtolower(\basename(\str_replace('\\', '/', $left)));
            $rightName = \strtolower(\basename(\str_replace('\\', '/', $right)));
            if ($leftName === '' || !\hash_equals($leftName, $rightName)) {
                return false;
            }
            $leftSize = @\filesize($left);
            $rightSize = @\filesize($right);
            if (!\is_int($leftSize)
                || !\is_int($rightSize)
                || $leftSize <= 0
                || $leftSize > 65_536
                || $leftSize !== $rightSize
            ) {
                return false;
            }
            $leftBytes = @\file_get_contents($left);
            $rightBytes = @\file_get_contents($right);

            return \is_string($leftBytes)
                && \is_string($rightBytes)
                && \hash_equals(\hash('sha256', $leftBytes), \hash('sha256', $rightBytes));
        };

        $pidSnapshot = self::readJsonIndexSnapshot(self::getPidIndexFile());
        if (($pidSnapshot['state'] ?? '') === self::INDEX_STATE_VALID) {
            $pidEntry = ((array)($pidSnapshot['data'] ?? []))[$pid] ?? null;
            if ($pidEntry !== null) {
                if (!\is_array($pidEntry)) {
                    // Corrupt index row: exact lease remains authority.
                    return $record;
                }
                $indexedPname = \trim((string)($pidEntry['pname'] ?? ''));
                $indexedPath = \trim((string)($pidEntry['jsonPath'] ?? ''));
                // True conflict: index claims a different managed identity for this PID.
                // Path-only mismatch is publication-window cache drift and must not
                // erase an otherwise valid exact lease (rolling reload batch fences).
                if ($indexedPname !== ''
                    && self::buildManagedIdentity($indexedPname)
                        !== self::buildManagedIdentity($recordedPname)
                ) {
                    return [];
                }
                unset($indexedPath);
            }
        }

        $nameSnapshot = self::readJsonIndexSnapshot(self::getNameIndexFile());
        if (($nameSnapshot['state'] ?? '') === self::INDEX_STATE_VALID) {
            $nameIndex = (array)($nameSnapshot['data'] ?? []);
            foreach ($nameIndex as $indexedPname => $entries) {
                if (!\is_array($entries)) {
                    continue;
                }
                foreach ($entries as $entry) {
                    if (!\is_array($entry) || (int)($entry['pid'] ?? 0) !== $pid) {
                        continue;
                    }
                    // Identity matches: path drift during index republish is non-fatal.
                    if (self::buildManagedIdentity((string)$indexedPname)
                        !== self::buildManagedIdentity($recordedPname)
                    ) {
                        return [];
                    }
                }
            }
        }

        return $record;
    }


    /**
     * 三态探测 PID，保留 unknown 以便生命周期控制面 fail closed。
     *
     * @return string self::PROCESS_STATE_RUNNING、EXITED 或 UNKNOWN
     */
    public static function probeProcessState(int $pid, bool $fresh = false): string
    {
        if ($pid <= 0) {
            return self::PROCESS_STATE_EXITED;
        }

        return self::getDriver()->probeProcessState($pid, $fresh);
    }

    /**
     * 对冻结的受管进程 lease 做身份感知三态探测。
     *
     * expectedProcessName 通常是 drain 前冻结的真实 OS command/title；
     * expectedPname 是 Processer 注册记录中的 canonical --name 身份。
     * command-style 子进程提供 requiredLiveArguments 时，expectedProcessName
     * 必须改为该 lease 的 canonical name，且 exact argv 同时构成身份围栏。
     * launch_id 必须存在于冻结 lease 与受管记录并精确一致。
     *
     * @return array{
     *     state: string,
     *     reason: string,
     *     pid: int,
     *     expected_process_name: string,
     *     expected_pname: string,
     *     expected_launch_id: string,
     *     recorded_process_name?: string,
     *     recorded_launch_id?: string,
     *     expected_identity_hash?: string,
     *     live_identity_hash?: string
     * }
     * @param array<string,string> $requiredLiveArguments Exact argv fences for
     *        command-style children whose POSIX process title is not replaced.
     */
    public static function probeManagedProcessIdentity(
        int $pid,
        string $expectedProcessName,
        string $expectedLaunchId = '',
        ?string $expectedPname = null,
        bool $fresh = false,
        array $requiredLiveArguments = []
    ): array {
        $processState = self::probeProcessState($pid, $fresh);
        $preflight = self::validateManagedProcessIdentitySnapshot(
            $pid,
            $expectedProcessName,
            $expectedLaunchId,
            $expectedPname,
            $processState,
            '',
            $requiredLiveArguments
        );
        if ($processState !== self::PROCESS_STATE_RUNNING
            || ($preflight['reason'] ?? '') !== 'live_identity_unavailable'
        ) {
            return $preflight;
        }

        $driver = self::getDriver();
        if ($fresh) {
            $driver->clearPortCache();
        }
        $liveIdentity = \trim($driver->getProcessCommandLine($pid));
        $exactLiveArguments = $requiredLiveArguments !== [] && !IS_WIN
            ? self::readExactProcessArguments($pid)
            : null;

        return self::validateManagedProcessIdentitySnapshot(
            $pid,
            $expectedProcessName,
            $expectedLaunchId,
            $expectedPname,
            $processState,
            $liveIdentity,
            $requiredLiveArguments,
            $exactLiveArguments
        );
    }

    /**
     * Probe a frozen managed-process set with one driver batch snapshot.
     *
     * Raw command lines remain private to Processer. Each request contains only
     * immutable expectations, and its exact managed lease is checked both before
     * and after the OS snapshot so PID reuse or lease publication races fail closed.
     *
     * @param array<int|string,array{
     *     pid:int,
     *     expected_process_name:string,
     *     expected_launch_id:string,
     *     expected_pname:string
     * }> $requests
     * @return array<int|string,array<string,mixed>>
     */
    public static function probeManagedProcessIdentities(array $requests, bool $fresh = false): array
    {
        $normalized = [];
        $results = [];
        $snapshotPids = [];

        foreach ($requests as $key => $request) {
            $request = \is_array($request) ? $request : [];
            $pid = (int)($request['pid'] ?? 0);
            $expectedProcessName = \trim((string)($request['expected_process_name'] ?? ''));
            $expectedLaunchId = \trim((string)($request['expected_launch_id'] ?? ''));
            $expectedPname = \trim((string)($request['expected_pname'] ?? ''));
            $normalized[$key] = [
                'pid' => $pid,
                'expected_process_name' => $expectedProcessName,
                'expected_launch_id' => $expectedLaunchId,
                'expected_pname' => $expectedPname,
            ];

            if ($pid <= 0) {
                $results[$key] = self::validateManagedProcessIdentitySnapshot(
                    $pid,
                    $expectedProcessName,
                    $expectedLaunchId,
                    $expectedPname,
                    self::PROCESS_STATE_EXITED,
                    ''
                );
                continue;
            }

            $managedLease = self::getManagedProcessLeaseRecord($pid, $expectedPname);
            $managedLaunchId = \trim((string)($managedLease['launch_id'] ?? ''));
            if ($managedLease === []
                || $expectedProcessName === ''
                || $expectedLaunchId === ''
                || $expectedPname === ''
                || $managedLaunchId === ''
                || !\hash_equals($expectedLaunchId, $managedLaunchId)
            ) {
                // A missing/conflicting lease may belong to a process which
                // already exited and was reaped. Use the tri-state instead of
                // assuming a live identity: EXITED is recoverable, while a
                // live or unreadable PID still fails closed in validation.
                $processState = self::probeProcessState($pid, $fresh);
                $results[$key] = self::validateManagedProcessIdentitySnapshot(
                    $pid,
                    $expectedProcessName,
                    $expectedLaunchId,
                    $expectedPname,
                    $processState,
                    ''
                );
                continue;
            }

            $snapshotPids[$pid] = true;
        }

        $snapshots = [];
        if ($snapshotPids !== []) {
            $driver = self::getDriver();
            if ($fresh) {
                $driver->clearPortCache();
            }
            $snapshots = $driver->getProcessCommandLines(\array_keys($snapshotPids));
        }

        foreach ($normalized as $key => $request) {
            if (\array_key_exists($key, $results)) {
                continue;
            }
            $pid = (int)$request['pid'];
            $liveIdentity = \trim((string)($snapshots[$pid] ?? ''));
            // The command-line snapshot alone cannot distinguish a reaped PID
            // from an unreadable one: both yield ''. Probe the tri-state first
            // so a dead leased process is classified exited (bounded reload
            // recovery) instead of unknown (fail-closed abort). A process that
            // exists but whose identity cannot be read stays unknown.
            $processState = self::probeProcessState($pid, $fresh);
            if ($processState !== self::PROCESS_STATE_EXITED && $liveIdentity !== '') {
                $processState = self::PROCESS_STATE_RUNNING;
            }
            $results[$key] = self::validateManagedProcessIdentitySnapshot(
                $pid,
                (string)$request['expected_process_name'],
                (string)$request['expected_launch_id'],
                (string)$request['expected_pname'],
                $processState,
                $liveIdentity
            );
            if ($liveIdentity === ''
                && ($results[$key]['state'] ?? self::PROCESS_STATE_UNKNOWN) === self::PROCESS_STATE_UNKNOWN
            ) {
                $results[$key]['reason'] = 'live_identity_unavailable';
            }
        }

        $ordered = [];
        foreach ($normalized as $key => $_request) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }

    /**
     * Validate one OS identity snapshot. Raw snapshots never cross the public
     * managed-process API boundary; callers can provide only frozen expectations.
     */
    private static function validateManagedProcessIdentitySnapshot(
        int $pid,
        string $expectedProcessName,
        string $expectedLaunchId,
        ?string $expectedPname,
        string $processState,
        string $liveIdentity,
        array $requiredLiveArguments = [],
        ?array $exactLiveArgv = null
    ): array {
        $expectedProcessName = \trim($expectedProcessName);
        $expectedLaunchId = \trim($expectedLaunchId);
        $expectedPname = \trim((string)$expectedPname);
        $liveIdentity = \trim($liveIdentity);
        $result = [
            'state' => self::PROCESS_STATE_UNKNOWN,
            'reason' => 'process_probe_unknown',
            'pid' => $pid,
            'expected_process_name' => $expectedProcessName,
            'expected_pname' => $expectedPname,
            'expected_launch_id' => $expectedLaunchId,
        ];

        if ($processState === self::PROCESS_STATE_EXITED) {
            $result['state'] = self::PROCESS_STATE_EXITED;
            $result['reason'] = 'process_exited';
            return $result;
        }
        if ($processState !== self::PROCESS_STATE_RUNNING) {
            return $result;
        }
        if ($expectedProcessName === '') {
            $result['reason'] = 'expected_live_identity_missing';
            return $result;
        }
        if ($expectedPname === '') {
            $result['reason'] = 'expected_pname_missing';
            return $result;
        }
        if ($expectedLaunchId === '') {
            $result['reason'] = 'expected_launch_id_missing';
            return $result;
        }

        $record = self::getManagedProcessLeaseRecord($pid, $expectedPname);
        if ($record === []) {
            $result['reason'] = 'managed_lease_record_missing_or_conflicting';
            return $result;
        }

        $recordedPid = (int)($record['pid'] ?? 0);
        if ($recordedPid <= 0) {
            $result['reason'] = 'recorded_pid_missing';
            return $result;
        }
        if ($recordedPid !== $pid) {
            $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
            $result['reason'] = 'recorded_pid_mismatch';
            return $result;
        }

        $recordedLaunchId = \trim((string)($record['launch_id'] ?? ''));
        $recordedProcessName = self::getRecordedProcessName($record);
        $recordedPname = \trim((string)($record['pname'] ?? ''));
        $result['recorded_launch_id'] = $recordedLaunchId;
        $result['recorded_process_name'] = $recordedProcessName;
        $result['recorded_pname'] = $recordedPname;
        if ($recordedLaunchId === '') {
            $result['reason'] = 'recorded_launch_id_missing';
            return $result;
        }
        if (!\hash_equals($expectedLaunchId, $recordedLaunchId)) {
            $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
            $result['reason'] = 'recorded_launch_id_mismatch';
            return $result;
        }
        if ($recordedPname === '') {
            $result['reason'] = 'recorded_pname_missing';
            return $result;
        }
        if (self::buildPnameKey($recordedPname) !== self::buildPnameKey($expectedPname)) {
            $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
            $result['reason'] = 'recorded_pname_mismatch';
            return $result;
        }

        $expectedCanonicalName = self::getTaskName($expectedPname);
        if ($recordedProcessName === '' || $expectedCanonicalName === '') {
            $result['reason'] = 'recorded_process_name_missing';
            return $result;
        }
        if ($recordedProcessName !== $expectedCanonicalName) {
            $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
            $result['reason'] = 'recorded_process_name_mismatch';
            return $result;
        }

        if ($requiredLiveArguments !== []) {
            if (!\hash_equals($expectedCanonicalName, $expectedProcessName)) {
                $result['reason'] = 'expected_process_name_conflicts_with_lease';
                return $result;
            }
            $requiredName = $requiredLiveArguments['name'] ?? null;
            $requiredLaunchId = $requiredLiveArguments['launch-id'] ?? null;
            if (!\is_string($requiredName)
                || !\hash_equals(
                    $expectedCanonicalName,
                    self::normalizeName($requiredName)
                )
                || !\is_string($requiredLaunchId)
                || !\hash_equals($expectedLaunchId, $requiredLaunchId)
            ) {
                $result['reason'] = 'expected_required_identity_invalid';
                return $result;
            }
        }

        if ($liveIdentity === '') {
            $result['reason'] = 'live_identity_unavailable';
            return $result;
        }

        $result['expected_identity_hash'] = \hash('sha256', $expectedProcessName);
        $result['live_identity_hash'] = \hash('sha256', $liveIdentity);
        $exactLiveArguments = null;
        if ($requiredLiveArguments !== [] && IS_WIN) {
            // Keep the existing Windows CIM rendered-command semantics.
            // POSIX exact argv hardening must not make Windows Cron/Queue
            // probes permanently unavailable.
            $requiredArgumentFailure = self::validateRenderedWindowsRequiredArguments(
                $liveIdentity,
                $requiredLiveArguments
            );
        } else {
            $exactLiveArguments = $requiredLiveArguments !== [] && $exactLiveArgv !== null
                ? self::collectExactCommandLineArguments($exactLiveArgv)
                : null;
            $requiredArgumentFailure = self::validateRequiredLiveArguments(
                $requiredLiveArguments,
                $exactLiveArguments
            );
        }
        if ($requiredArgumentFailure !== '') {
            $result['reason'] = $requiredArgumentFailure;
            return $result;
        }

        if ($requiredLiveArguments !== [] && !IS_WIN) {
            $liveLaunchId = (string)($exactLiveArguments['launch-id'][0] ?? '');
            $liveCanonicalName = (string)($exactLiveArguments['name'][0] ?? '');
        } else {
            $liveLaunchId = self::extractCommandLineArg($liveIdentity, 'launch-id');
            $liveCanonicalName = self::extractCommandLineArg($liveIdentity, 'name');
        }

        if (PHP_OS_FAMILY === 'Windows' || $requiredLiveArguments !== []) {
            // CIM exposes the immutable argv, not cli_set_process_title().
            // The generation token plus canonical process name is the identity
            // fence; command-style POSIX children additionally require their
            // caller-supplied argv fence above. Quoting and path rendering are
            // deliberately not compared.
            if ($liveLaunchId === '') {
                $result['reason'] = 'live_launch_id_missing';
                return $result;
            }
            if (!\hash_equals($expectedLaunchId, $liveLaunchId)) {
                $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
                $result['reason'] = 'live_launch_id_mismatch';
                return $result;
            }
            if ($liveCanonicalName === '') {
                $result['reason'] = 'live_pname_missing';
                return $result;
            }
            if (self::normalizeName($liveCanonicalName) !== $expectedCanonicalName) {
                $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
                $result['reason'] = 'live_pname_mismatch';
                return $result;
            }
        } else {
            // POSIX workers replace argv[0] with a generation-scoped title.
            if (!\hash_equals($expectedProcessName, $liveIdentity)) {
                $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
                $result['reason'] = 'live_identity_mismatch';
                return $result;
            }
            if ($liveLaunchId !== '' && !\hash_equals($expectedLaunchId, $liveLaunchId)) {
                $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
                $result['reason'] = 'live_launch_id_mismatch';
                return $result;
            }
            if ($liveCanonicalName !== ''
                && self::normalizeName($liveCanonicalName) !== $expectedCanonicalName) {
                $result['state'] = self::PROCESS_STATE_IDENTITY_MISMATCH;
                $result['reason'] = 'live_pname_mismatch';
                return $result;
            }
        }

        $result['state'] = self::PROCESS_STATE_RUNNING;
        $result['reason'] = 'identity_match';
        return $result;
    }

    /**
     * Validate only caller-declared non-secret argv fields. Values never cross
     * the result/log boundary; failures expose a stable reason code only.
     *
     * @param array<string,string> $requiredLiveArguments
     */
    private static function validateRequiredLiveArguments(
        array $requiredLiveArguments,
        ?array $exactLiveArguments = null
    ): string {
        if ($requiredLiveArguments === []) {
            return '';
        }
        if ($exactLiveArguments === null) {
            return 'live_required_argv_unavailable';
        }

        $seenNames = [];
        foreach ($requiredLiveArguments as $name => $expectedValue) {
            if (!\is_string($name)
                || \preg_match('/^[a-z0-9][a-z0-9_-]*$/iD', $name) !== 1
                || (!\is_string($expectedValue) && !\is_numeric($expectedValue))
                || (string)$expectedValue === ''
            ) {
                return 'expected_required_argument_invalid';
            }

            $normalizedName = \strtolower($name);
            if (isset($seenNames[$normalizedName])) {
                return 'expected_required_argument_invalid';
            }
            $seenNames[$normalizedName] = true;
            $actualValues = $exactLiveArguments[$normalizedName] ?? [];
            if ($actualValues === [] || (string)($actualValues[0] ?? '') === '') {
                return 'live_required_argument_missing';
            }
            if (\count($actualValues) !== 1) {
                return 'live_required_argument_duplicate';
            }
            $actualValue = (string)$actualValues[0];
            $expectedValue = (string)$expectedValue;
            if ($normalizedName === 'name') {
                if (!\hash_equals(
                    self::normalizeName($expectedValue),
                    self::normalizeName($actualValue)
                )) {
                    return 'live_required_argument_mismatch';
                }
                continue;
            }
            if (!\hash_equals($expectedValue, $actualValue)) {
                return 'live_required_argument_mismatch';
            }
        }

        return '';
    }

    /**
     * Preserve the pre-existing Windows CIM command-line behavior. Windows
     * does not expose the POSIX kernel argv sources used by the exact fence.
     *
     * @param array<string,string> $requiredLiveArguments
     */
    private static function validateRenderedWindowsRequiredArguments(
        string $liveIdentity,
        array $requiredLiveArguments
    ): string {
        foreach ($requiredLiveArguments as $name => $expectedValue) {
            if (!\is_string($name)
                || \preg_match('/^[a-z0-9][a-z0-9_-]*$/iD', $name) !== 1
                || (!\is_string($expectedValue) && !\is_numeric($expectedValue))
                || (string)$expectedValue === ''
            ) {
                return 'expected_required_argument_invalid';
            }

            $actualValue = self::extractCommandLineArg($liveIdentity, $name);
            if ($actualValue === '') {
                return 'live_required_argument_missing';
            }
            $expectedValue = (string)$expectedValue;
            if (\strtolower($name) === 'name') {
                if (!\hash_equals(
                    self::normalizeName($expectedValue),
                    self::normalizeName($actualValue)
                )) {
                    return 'live_required_argument_mismatch';
                }
                continue;
            }
            if (!\hash_equals($expectedValue, $actualValue)) {
                return 'live_required_argument_mismatch';
            }
        }

        return '';
    }

    /**
     * Parse only exact long-option argv tokens. A flag hidden in another
     * option's value, a script path, or a repeated key can never satisfy an
     * identity fence.
     *
     * @param list<string> $tokens
     * @return array<string,list<string>>
     */
    private static function collectExactCommandLineArguments(array $tokens): array
    {
        $arguments = [];
        $count = \count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = (string)$tokens[$index];
            if (\preg_match(
                '/^--([a-z0-9][a-z0-9_-]*)(?:=(.*))?$/iD',
                $token,
                $matches
            ) !== 1) {
                continue;
            }

            $name = \strtolower((string)$matches[1]);
            $hasInlineValue = \str_contains($token, '=');
            $value = $hasInlineValue ? (string)($matches[2] ?? '') : '';
            if (!$hasInlineValue && isset($tokens[$index + 1])
                && \preg_match(
                    '/^--[a-z0-9][a-z0-9_-]*(?:=.*)?$/iD',
                    (string)$tokens[$index + 1]
                ) !== 1
            ) {
                $value = (string)$tokens[++$index];
            }
            $arguments[$name][] = $value;
        }

        return $arguments;
    }

    /**
     * Read the kernel's original argv boundaries. A rendered command string is
     * never accepted for an exact identity fence because one argv value may
     * itself contain whitespace followed by a flag-shaped substring.
     *
     * @return list<string>|null
     */
    private static function readExactProcessArguments(int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }

        $procPath = '/proc/' . $pid . '/cmdline';
        if (PHP_OS_FAMILY === 'Linux'
            && \is_file($procPath)
            && \is_readable($procPath)
        ) {
            $raw = @\file_get_contents($procPath);
            if (!\is_string($raw) || $raw === '') {
                return null;
            }
            $arguments = \explode("\0", $raw);
            if ($arguments !== [] && $arguments[\count($arguments) - 1] === '') {
                \array_pop($arguments);
            }
            return $arguments !== [] ? \array_values($arguments) : null;
        }

        if (PHP_OS_FAMILY === 'Darwin') {
            return self::readDarwinExactProcessArguments($pid);
        }

        // Windows CIM and generic ps output expose a rendered command line,
        // not trustworthy argv boundaries. Unsupported platforms fail closed.
        return null;
    }

    /**
     * Read macOS KERN_PROCARGS2 directly. The buffer starts with argc, then the
     * executable path, alignment NULs, and exactly argc NUL-delimited argv
     * values. Environment entries that follow are intentionally ignored.
     *
     * @return list<string>|null
     */
    private static function readDarwinExactProcessArguments(int $pid): ?array
    {
        if (!\class_exists(\FFI::class)) {
            return null;
        }

        try {
            $libc = \FFI::cdef(
                'int sysctl(int *, unsigned int, void *, size_t *, void *, size_t);'
            );
            $mib = $libc->new('int[3]');
            $mib[0] = 1;  // CTL_KERN
            $mib[1] = 49; // KERN_PROCARGS2
            $mib[2] = $pid;
            $size = $libc->new('size_t');
            if ($libc->sysctl($mib, 3, null, \FFI::addr($size), null, 0) !== 0) {
                return null;
            }
            $length = (int)$size->cdata;
            if ($length < 8 || $length > 1_048_576) {
                return null;
            }

            $buffer = $libc->new('char[' . $length . ']');
            if ($libc->sysctl($mib, 3, $buffer, \FFI::addr($size), null, 0) !== 0) {
                return null;
            }
            $actualLength = (int)$size->cdata;
            if ($actualLength < 8 || $actualLength > $length) {
                return null;
            }
            $raw = \FFI::string($buffer, $actualLength);
        } catch (\Throwable) {
            return null;
        }

        $header = \unpack('largc', \substr($raw, 0, 4));
        $argc = (int)($header['argc'] ?? 0);
        if ($argc < 1 || $argc > 16_384) {
            return null;
        }

        $offset = 4;
        $executableEnd = \strpos($raw, "\0", $offset);
        if ($executableEnd === false) {
            return null;
        }
        $offset = $executableEnd + 1;
        while ($offset < $actualLength && $raw[$offset] === "\0") {
            $offset++;
        }

        $arguments = [];
        for ($index = 0; $index < $argc; $index++) {
            if ($offset >= $actualLength) {
                return null;
            }
            $argumentEnd = \strpos($raw, "\0", $offset);
            if ($argumentEnd === false) {
                return null;
            }
            $arguments[] = \substr($raw, $offset, $argumentEnd - $offset);
            $offset = $argumentEnd + 1;
        }

        return \count($arguments) === $argc ? $arguments : null;
    }

    /**
     * 身份安全地结束冻结进程 lease。
     *
     * 只有 fresh probe 得到 running + identity_match 才进入既有终止路径。
     * POSIX command-style required argv 路径当前没有稳定进程句柄，必须保留
     * lease 并 fail closed；Windows 与无 required argv 的旧调用保持原语义。
     * identity_mismatch 表示原 lease 已不再占有该 PID，视为 released，但绝不
     * 对当前 PID 发信号；unknown 始终 fail closed。
     *
     * @return array{
     *     state: string,
     *     reason: string,
     *     pid: int,
     *     terminated: bool,
     *     released: bool,
     *     initial_reason?: string
     * }
     * @param array<string,string> $requiredLiveArguments
     */
    public static function terminateManagedProcessLease(
        int $pid,
        string $expectedProcessName,
        string $expectedLaunchId = '',
        ?string $expectedPname = null,
        bool $tree = true,
        array $requiredLiveArguments = []
    ): array {
        $probe = self::probeManagedProcessIdentity(
            $pid,
            $expectedProcessName,
            $expectedLaunchId,
            $expectedPname,
            true,
            $requiredLiveArguments
        );
        $state = (string) ($probe['state'] ?? self::PROCESS_STATE_UNKNOWN);
        if ($state === self::PROCESS_STATE_EXITED
            || $state === self::PROCESS_STATE_IDENTITY_MISMATCH) {
            // The frozen lease no longer owns this PID. Never retain a trust
            // shortcut across exit/PID reuse, even though no signal is sent.
            self::untrustPid($pid);
            $probe['terminated'] = false;
            $probe['released'] = true;
            return $probe;
        }
        if ($state !== self::PROCESS_STATE_RUNNING) {
            $probe['terminated'] = false;
            $probe['released'] = false;
            return $probe;
        }

        if (!IS_WIN && $requiredLiveArguments !== []) {
            // POSIX exposes no portable stable process handle here. Even after
            // an exact argv probe, exit -> PID reuse can occur before a raw
            // PID signal. Preserve the lease and let the child handoff gate or
            // natural lifecycle stop it instead.
            $probe['state'] = self::PROCESS_STATE_UNKNOWN;
            $probe['reason'] = 'termination_unavailable_without_stable_handle';
            $probe['terminated'] = false;
            $probe['released'] = false;
            return $probe;
        }

        $initialReason = (string) ($probe['reason'] ?? 'identity_match');
        $driver = self::getDriver();
        // 只允许一次信号动作；若仍未退出，由调用方下一轮重新 fresh 验证身份后再决定。
        // 禁止复用传统驱动内部的 wait + retry，否则等待期间 PID 被复用时可能误杀新进程。
        $terminated = $driver->killProcessOnce($pid, $tree);

        $verifyDeadlineNanoseconds = \hrtime(true) + 50_000_000;
        do {
            $verified = self::probeManagedProcessIdentity(
                $pid,
                $expectedProcessName,
                $expectedLaunchId,
                $expectedPname,
                true,
                $requiredLiveArguments
            );
            $verifiedState = (string) ($verified['state'] ?? self::PROCESS_STATE_UNKNOWN);
            if ($verifiedState === self::PROCESS_STATE_EXITED
                || $verifiedState === self::PROCESS_STATE_IDENTITY_MISMATCH
                || \hrtime(true) >= $verifyDeadlineNanoseconds) {
                break;
            }
            // 仅等待 OS 回收，不会再次发信号；PID 若被复用，下一次身份探测会返回 mismatch。
            \Weline\Framework\Runtime\SchedulerSystem::usleep(5_000);
        } while (true);

        $verified['initial_reason'] = $initialReason;
        $verified['terminated'] = $terminated;
        $verified['released'] = $verifiedState === self::PROCESS_STATE_EXITED
            || $verifiedState === self::PROCESS_STATE_IDENTITY_MISMATCH;
        if ($verified['released']) {
            self::untrustPid($pid);
        }
        if (!$verified['released']) {
            $verified['reason'] = $verifiedState === self::PROCESS_STATE_RUNNING
                ? 'termination_failed_process_running'
                : 'termination_result_unverified';
        }

        return $verified;
    }

    /**
     * Terminate a bounded set of frozen managed-process leases without allowing
     * one malformed or unprobeable target to abort containment of later targets.
     *
     * Each target still passes through terminateManagedProcessLease(), so the
     * same fresh live-identity gate and fail-closed PID-reuse semantics apply.
     * The total budget is advisory for liveness: once exhausted, untouched
     * targets receive an explicit UNKNOWN outcome and are never signalled.
     *
     * @param array<int|string,array{
     *     pid:int,
     *     expected_process_name:string,
     *     expected_launch_id:string,
     *     expected_pname:string,
     *     required_live_arguments?:array<string,string>
     * }> $requests
     * @return array<int|string,array<string,mixed>>
     */
    public static function terminateManagedProcessLeases(
        array $requests,
        bool $tree = true,
        float $timeoutSeconds = 2.0
    ): array {
        $deadline = self::monotonicDeadlineFrom(
            \hrtime(true),
            \max(0.01, \min(10.0, $timeoutSeconds)),
        );
        $outcomes = [];

        foreach ($requests as $key => $request) {
            if (!\is_array($request)) {
                $outcomes[$key] = self::invalidManagedTerminationOutcome(0);
                continue;
            }

            $pid = (int)($request['pid'] ?? 0);
            $expectedProcessName = \trim((string)($request['expected_process_name'] ?? ''));
            $expectedLaunchId = \trim((string)($request['expected_launch_id'] ?? ''));
            $expectedPname = \trim((string)($request['expected_pname'] ?? ''));
            $requiredLiveArguments = $request['required_live_arguments'] ?? [];
            if ($pid <= 0
                || $expectedProcessName === ''
                || $expectedLaunchId === ''
                || $expectedPname === ''
                || !\is_array($requiredLiveArguments)
            ) {
                $outcomes[$key] = self::invalidManagedTerminationOutcome($pid);
                continue;
            }

            if (\hrtime(true) >= $deadline) {
                $outcomes[$key] = [
                    'state' => self::PROCESS_STATE_UNKNOWN,
                    'reason' => 'managed_termination_budget_exhausted',
                    'pid' => $pid,
                    'terminated' => false,
                    'released' => false,
                ];
                continue;
            }

            try {
                /** @var array<string,string> $requiredLiveArguments */
                $outcomes[$key] = self::terminateManagedProcessLease(
                    $pid,
                    $expectedProcessName,
                    $expectedLaunchId,
                    $expectedPname,
                    $tree,
                    $requiredLiveArguments,
                );
            } catch (\Throwable $throwable) {
                $outcomes[$key] = [
                    'state' => self::PROCESS_STATE_UNKNOWN,
                    'reason' => 'managed_termination_exception',
                    'pid' => $pid,
                    'terminated' => false,
                    'released' => false,
                    'error' => \substr(\trim($throwable->getMessage()), 0, 512),
                ];
            }
        }

        return $outcomes;
    }

    /** @return array{state:string,reason:string,pid:int,terminated:bool,released:bool} */
    private static function invalidManagedTerminationOutcome(int $pid): array
    {
        return [
            'state' => self::PROCESS_STATE_UNKNOWN,
            'reason' => 'managed_termination_request_invalid',
            'pid' => \max(0, $pid),
            'terminated' => false,
            'released' => false,
        ];
    }

    /**
     * 安全检查：PID 当前是否仍然匹配受管进程身份。
     */
    public static function isManagedProcessRunning(
        int $pid,
        ?string $expectedProcessName = null,
        string $expectedLaunchId = '',
        ?string $expectedPname = null
    ): bool {
        if ($pid <= 0) {
            return false;
        }

        $record = self::getProcessRecordByPid($pid);
        if ($expectedPname !== null && $expectedPname !== '') {
            $record['pname'] = $expectedPname;
            $record['pname_key'] = self::buildPnameKey($expectedPname);
        }
        if ($expectedProcessName !== null && $expectedProcessName !== '') {
            $record['process_name'] = self::normalizeName($expectedProcessName);
        }
        if ($expectedLaunchId !== '') {
            $record['launch_id'] = $expectedLaunchId;
        }

        if (empty($record)) {
            return self::processExists($pid);
        }

        return self::doesPidMatchRecordedIdentity($pid, $record);
    }

    private static function canOperateOnRegisteredPid(
        int $pid,
        ?string $expectedProcessName = null,
        string $expectedLaunchId = '',
        ?string $expectedPname = null
    ): bool {
        if ($pid <= 0) {
            return false;
        }

        $record = self::getProcessRecordByPid($pid);
        if ($record === []) {
            // A process name sampled from the current PID cannot recreate the
            // authority of a missing managed lease: the PID may have been
            // recycled after the index disappeared.
            return false;
        }
        if ($expectedPname !== null && $expectedPname !== '') {
            $recordedPname = \trim((string)($record['pname'] ?? ''));
            if ($recordedPname === ''
                || self::buildPnameKey($recordedPname) !== self::buildPnameKey($expectedPname)
            ) {
                return false;
            }
        }
        if ($expectedProcessName !== null && $expectedProcessName !== '') {
            $recordedProcessName = self::getRecordedProcessName($record);
            if ($recordedProcessName === ''
                || $recordedProcessName !== self::normalizeName($expectedProcessName)
            ) {
                return false;
            }
        }
        if ($expectedLaunchId !== '') {
            $recordedLaunchId = \trim((string)($record['launch_id'] ?? ''));
            if ($recordedLaunchId === '' || !\hash_equals($expectedLaunchId, $recordedLaunchId)) {
                return false;
            }
        }

        // Historical indexes are discovery caches only. A destructive
        // operation additionally requires the live OS command identity to
        // match the exact lease immediately before signalling.
        return self::doesPidMatchRecordedIdentity($pid, $record);
    }

    /**
     * 安全结束一个受管进程。
     */
    public static function killManagedProcess(
        int $pid,
        ?string $expectedProcessName = null,
        string $expectedLaunchId = '',
        ?string $expectedPname = null
    ): bool {
        if (!self::canOperateOnRegisteredPid($pid, $expectedProcessName, $expectedLaunchId, $expectedPname)) {
            return false;
        }

        return self::killByPid($pid, true);
    }

    /**
     * 安全结束一个受管进程树。
     */
    public static function killManagedProcessTree(
        int $pid,
        ?string $expectedProcessName = null,
        string $expectedLaunchId = '',
        ?string $expectedPname = null
    ): bool {
        if (!self::canOperateOnRegisteredPid($pid, $expectedProcessName, $expectedLaunchId, $expectedPname)) {
            return false;
        }

        return self::killProcessTreeByPid($pid, true);
    }

    /**
     * @DESC          # 获取进程pid
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 下午5:12
     * 参数区：
     * @param string $pname
     * @return int
     */
    public static function getPid(string $pname): int
    {
        $pid = self::getData($pname, 'pid') ?: 0;
        if ($pid) {
            // 验证 PID 是否仍在运行
            return (int) $pid;
        }
        // 使用驱动查找进程
        $result = self::findPhpProcessPid($pname);
        if ($result > 0) {
            self::setPid($pname, $result);
        }
        return $result;
    }

    /**
     * @DESC          # 获取父进程pid
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:11
     * 参数区：
     * @param string $pname
     * @return int
     */
    public static function getParentPid(string $pname): int
    {
        $pid  = self::getPidByName($pname);
        $ppid = self::getParentPidByPid($pid);
        return $ppid;
    }

    /**
     * @DESC          # 获取进程日志
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:11
     * 参数区：
     * @param string $pname
     * @return string
     */
    public static function getLogFile(string $pname): string
    {
        $pname = self::buildManagedIdentity($pname);
        $task_name = self::getTaskName($pname);
        $path      = Env::varDir() . 'process' . DS . $task_name . '.log';
        if (!is_file($path)) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            touch($path);
        }
        return $path;
    }

    private static function prepareProcessLogFileForWrite(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }
        if (!\is_dir($dir)) {
            return false;
        }

        \clearstatcache(true, $path);
        if (\is_file($path) && \is_writable($path)) {
            return true;
        }

        if (\file_exists($path)) {
            @\chmod($path, 0664);
            \clearstatcache(true, $path);
            if (\is_file($path) && \is_writable($path)) {
                return true;
            }

            // A writable process directory can remove stale root-owned logs even
            // when the file itself is not writable by the current user.
            @\unlink($path);
            \clearstatcache(true, $path);
        }

        if (!\file_exists($path)) {
            $handle = @\fopen($path, 'ab');
            if (\is_resource($handle)) {
                @\fclose($handle);
                @\chmod($path, 0664);
                return true;
            }
        }

        if (!IS_WIN) {
            self::repairProcessLogFileWithSudo($path);
            \clearstatcache(true, $path);
            if (\is_file($path) && \is_writable($path)) {
                return true;
            }
        }

        return false;
    }

    private static function repairProcessLogFileWithSudo(string $path): void
    {
        $user = self::getEffectiveUserName();
        if ($user === '') {
            return;
        }

        $group = self::getEffectiveGroupName();
        $owner = $group !== '' ? $user . ':' . $group : $user;
        $script = 'touch "$1" && chown -- "$2" "$1" && chmod u+rw,g+rw "$1"';
        $command = 'sudo -n sh -c ' . \escapeshellarg($script)
            . ' sh ' . \escapeshellarg($path)
            . ' ' . \escapeshellarg($owner)
            . ' 2>/dev/null';

        @\exec($command);
    }

    private static function getEffectiveUserName(): string
    {
        if (\function_exists('posix_geteuid') && \function_exists('posix_getpwuid')) {
            $info = @\posix_getpwuid((int) \posix_geteuid());
            if (\is_array($info) && !empty($info['name'])) {
                return (string) $info['name'];
            }
        }

        foreach (['USER', 'LOGNAME', 'USERNAME'] as $name) {
            $value = \getenv($name);
            if (\is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    private static function getEffectiveGroupName(): string
    {
        if (\function_exists('posix_getegid') && \function_exists('posix_getgrgid')) {
            $info = @\posix_getgrgid((int) \posix_getegid());
            if (\is_array($info) && !empty($info['name'])) {
                return (string) $info['name'];
            }
        }

        return '';
    }

    /**
     * @DESC          # 获取进程名
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 下午4:41
     * 参数区：
     * @param string $pname
     * @return string
     * @throws \Exception
     */
    /**
     * 获取进程任务名
     * 
     * 从进程名或命令行提取/生成一个规范化的任务名，用于 PID 文件等。
     * 使用统一的规范化规则，确保 Windows 和 Linux 都能通过该名称查找进程。
     * 
     * @param string $pname 进程名或命令行
     * @return string 规范化的任务名
     * @throws \Exception 如果进程名为空
     */
    public static function getTaskName(string $pname): string
    {
        if (empty($pname)) {
            throw new \Exception(__('进程名不能为空'));
        }
        
        // 优先从 --name 参数提取
        $args = self::parseArgs($pname);
        $task_name = $args['name'] ?? $args['process'] ?? '';
        
        if (!empty($task_name)) {
            // 规范化已有的名称
            return self::normalizeName($task_name);
        }
        
        // 没有 name 参数，尝试从命令提取
        // 移除 PHP 二进制路径
        $p_name_array = \explode(PHP_BINARY, $pname);
        $command_part = \array_pop($p_name_array);
        
        if (empty($command_part)) {
            $command_part = $pname;
        }
        
        // 若包含路径，只保留最后一段（文件名）
        if (\str_contains($command_part, \DIRECTORY_SEPARATOR) || \str_contains($command_part, '/')) {
            // 提取最后一个路径段
            $command_part = \preg_replace('#^.*[/\\\\]#', '', $command_part);
        }
        
        // 使用统一的规范化方法
        $task_name = self::normalizeName($command_part);
        
        return $task_name ?: 'process';
    }

    /**
     * @DESC          # 获取进程日志
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:11
     * 参数区：
     * @param string $pname
     * @return string
     */
    public static function getPidFile(string $pname, int $pid = 0): string
    {
        $pname = self::buildManagedIdentity($pname);
        $task_name = self::getTaskName($pname);
        $dir       = Env::varDir() . 'process' . DS . 'pid' . DS;
        if ($pid > 0) {
            $path = $dir . $task_name . '-' . $pid . '-pid.json';
            if (!\is_dir($dir)) {
                @\mkdir($dir, 0777, true);
            }
            return $path;
        }
        // pid=0: 从 name_index 查找已有条目的 jsonPath
        $nameIndex = self::readNameIndex();
        foreach (self::findManagedIdentityKeys($pname, $nameIndex) as $identityKey) {
            foreach ((array) ($nameIndex[$identityKey] ?? []) as $entry) {
                $entryPath = $entry['jsonPath'] ?? '';
                if ($entryPath && \is_file($entryPath)) {
                    return $entryPath;
                }
            }
        }
        // 无已有条目，返回默认路径（不创建文件）
        return $dir . $task_name . '-pid.json';
    }

    /**
     * @DESC          # 获取进程日志
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:11
     * 参数区：
     * @param string $pname
     * @return string
     */
    /**
     * @deprecated 已废弃，反向查找使用 pid_index.json，不再创建 {pid}.pid 文件
     * 保留仅为向后兼容，不创建文件
     */
    public static function getPidNameFile(int $pid): string
    {
        if (0 === $pid) {
            return '';
        }
        // 不再创建文件，仅返回路径（用于清理旧文件）
        return Env::varDir() . 'process' . DS . 'pid' . DS . $pid . '.pid';
    }

    /**
     * @DESC          # 移除进程日志文件
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午10:44
     * 参数区：
     * @param string $pname
     * @return true
     */
    public static function removeLogFile(string $pname)
    {
        $path = self::getLogFile($pname);
        if (is_file($path)) {
            unlink($path);
        }
        return true;
    }

    /**
     * 移除进程 PID 文件及相关索引
     * 
     * 删除 *-pid.json 文件并从 name_index/pid_index/port_index 移除对应项
     *
     * @param string $pname 进程名
     * @return bool Whether the indexes were inspected under the global lock
     */
    public static function removePidFile(string $pname): bool
    {
        $identity = self::buildManagedIdentity($pname);
        $processInfo = self::snapshotManagedIdentityPortReplacementInfo($identity);
        $result = self::withManagedIndexLock(static function () use ($identity, $processInfo): bool {
            $nameIndex = self::readNameIndex();
            $identityKeys = self::findManagedIdentityKeys($identity, $nameIndex);
            if ($identityKeys === []) {
                return true;
            }

            $pidIndex = self::readPidIndex();
            $portIndex = self::readPortIndex();
            $pidsToRemove = [];
            $portsByOwner = [];
            $jsonPathsToRemove = [];

            foreach ($identityKeys as $ownerPname) {
                foreach ((array) ($nameIndex[$ownerPname] ?? []) as $entry) {
                    $entryPid = (int) ($entry['pid'] ?? 0);
                    $jsonPath = (string) ($entry['jsonPath'] ?? '');
                    $data = [];
                    if ($jsonPath !== '' && \is_file($jsonPath)) {
                        $raw = @\file_get_contents($jsonPath);
                        $decoded = \json_decode($raw !== false ? $raw : '', true);
                        $data = \is_array($decoded) ? $decoded : [];
                    }

                    foreach ((array) ($data['ports'] ?? []) as $port) {
                        $portsByOwner[$ownerPname][(string) $port] = true;
                    }

                    $currentEntry = $entryPid > 0 ? ($pidIndex[$entryPid] ?? null) : null;
                    $currentOwner = \is_array($currentEntry) ? (string) ($currentEntry['pname'] ?? '') : '';
                    $currentPath = \is_array($currentEntry) ? (string) ($currentEntry['jsonPath'] ?? '') : '';
                    if ($entryPid > 0 && $currentOwner === $ownerPname
                        && ($currentPath === '' || $jsonPath === '' || $currentPath === $jsonPath)) {
                        $pidsToRemove[$entryPid] = $ownerPname;
                        if ($jsonPath !== '') {
                            $jsonPathsToRemove[$jsonPath] = true;
                        }
                        continue;
                    }

                    // An orphaned legacy name entry may have no pid_index row;
                    // only remove its file when the record itself still owns it.
                    if ($entryPid > 0 && $jsonPath !== ''
                        && ($currentOwner === '' || $currentPath !== $jsonPath)
                        && (int) ($data['pid'] ?? 0) === $entryPid
                        && self::buildManagedIdentity((string) ($data['pname'] ?? ''))
                            === self::buildManagedIdentity($ownerPname)) {
                        $jsonPathsToRemove[$jsonPath] = true;
                    }
                }
            }

            self::atomicUpdateNameIndex(static function (array $index) use ($identityKeys): array {
                foreach ($identityKeys as $identityKey) {
                    unset($index[$identityKey]);
                }

                return $index;
            });

            $pidChanged = false;
            foreach ($pidsToRemove as $pid => $ownerPname) {
                if ((string) ($pidIndex[$pid]['pname'] ?? '') !== $ownerPname) {
                    continue;
                }
                unset($pidIndex[$pid]);
                self::untrustPid((int) $pid);
                $pidChanged = true;
            }
            if ($pidChanged) {
                self::writePidIndex($pidIndex);
            }

            // A stale generation is never allowed to delete a port that has
            // already been reassigned. When the removed generation was still
            // the scalar representative, promote another live shared owner.
            $portChanged = false;
            foreach ($portsByOwner as $ownerPname => $ports) {
                foreach (\array_keys($ports) as $port) {
                    $portChanged = self::releasePortIndexRepresentative(
                        $portIndex,
                        (int) $port,
                        (string) $ownerPname,
                        $pidIndex,
                        $processInfo
                    ) || $portChanged;
                }
            }
            if ($portChanged) {
                self::writePortIndex($portIndex);
            }

            foreach (\array_keys($jsonPathsToRemove) as $jsonPath) {
                if (\is_file($jsonPath)) {
                    @\unlink($jsonPath);
                }
            }

            return true;
        }, true);

        return $result === true;
    }

    /**
     * Atomically unregister one frozen managed-process generation without
     * signaling the OS process. Every identity field is a compare-and-swap
     * precondition; mismatch leaves all records untouched.
     */
    public static function removeManagedProcessLeaseRecord(
        int $pid,
        string $expectedProcessName,
        string $expectedLaunchId
    ): bool {
        $expectedLaunchId = \trim($expectedLaunchId);
        if ($pid <= 0 || \trim($expectedProcessName) === '' || $expectedLaunchId === '') {
            return false;
        }

        $expectedName = self::getTaskName(self::buildManagedIdentity($expectedProcessName));
        $expectedPname = '--name=' . $expectedName;
        $preflightRecord = self::getManagedProcessLeaseRecord($pid, $expectedPname);
        $processInfo = self::snapshotIndexedProcessInfo(
            targetPorts: (array)($preflightRecord['ports'] ?? []),
            excludedPids: [$pid => true]
        );
        $result = self::withManagedIndexLock(static function () use (
            $pid,
            $expectedName,
            $expectedPname,
            $expectedLaunchId,
            $processInfo
        ): bool {
            $record = self::getManagedProcessLeaseRecord($pid, $expectedPname);
            if ($record === []) {
                return false;
            }

            $recordedPname = \trim((string)($record['pname'] ?? ''));
            $canonicalPname = self::buildManagedIdentity($recordedPname);
            $recordedLaunchId = \trim((string)($record['launch_id'] ?? ''));
            if ((int)($record['pid'] ?? 0) !== $pid
                || self::getRecordedProcessName($record) !== $expectedName
                || $recordedPname === ''
                || self::buildPnameKey($recordedPname) !== self::buildPnameKey($expectedPname)
                || $recordedLaunchId === ''
                || !\hash_equals($expectedLaunchId, $recordedLaunchId)
                || !\hash_equals($expectedLaunchId, self::getManagedIdentityLaunchId($canonicalPname))) {
                return false;
            }

            $jsonPath = self::getPidFile($expectedPname, $pid);
            $pidSnapshot = self::readJsonIndexSnapshot(self::getPidIndexFile());
            $nameSnapshot = self::readJsonIndexSnapshot(self::getNameIndexFile());
            $portSnapshot = self::readJsonIndexSnapshot(self::getPortIndexFile());
            foreach ([$pidSnapshot, $nameSnapshot, $portSnapshot] as $snapshot) {
                if (($snapshot['state'] ?? '') !== self::INDEX_STATE_VALID) {
                    return false;
                }
            }

            $pidIndex = (array)($pidSnapshot['data'] ?? []);
            $nameIndex = (array)($nameSnapshot['data'] ?? []);
            $portIndex = (array)($portSnapshot['data'] ?? []);
            $previousPidIndex = $pidIndex;
            $previousNameIndex = $nameIndex;
            $previousPortIndex = $portIndex;

            $pidEntry = $pidIndex[$pid] ?? null;
            if (!\is_array($pidEntry)) {
                return false;
            }
            $indexedPname = \trim((string)($pidEntry['pname'] ?? ''));
            $indexedPath = \trim((string)($pidEntry['jsonPath'] ?? ''));
            if ($indexedPname === ''
                || self::buildManagedIdentity($indexedPname) !== $canonicalPname
                || $indexedPath === '') {
                return false;
            }
            unset($pidIndex[$pid]);

            $entries = (array)($nameIndex[$recordedPname] ?? []);
            $nameIndex[$recordedPname] = \array_values(\array_filter(
                $entries,
                static fn(array $entry): bool => (int)($entry['pid'] ?? 0) !== $pid
                    || (string)($entry['jsonPath'] ?? '') !== $jsonPath
            ));
            if ($nameIndex[$recordedPname] === []) {
                unset($nameIndex[$recordedPname]);
            }
            foreach ((array)($record['ports'] ?? []) as $port) {
                self::releasePortIndexRepresentative(
                    $portIndex,
                    (int)$port,
                    $recordedPname,
                    $pidIndex,
                    $processInfo,
                    [$pid => true]
                );
            }

            if (!self::writePortIndex($portIndex)) {
                return false;
            }
            if (!self::writeNameIndex($nameIndex)) {
                self::writePortIndex($previousPortIndex);
                return false;
            }
            if (!self::writePidIndex($pidIndex)) {
                self::writeNameIndex($previousNameIndex);
                self::writePortIndex($previousPortIndex);
                return false;
            }
            if (\is_file($jsonPath) && !@\unlink($jsonPath)) {
                self::writePidIndex($previousPidIndex);
                self::writeNameIndex($previousNameIndex);
                self::writePortIndex($previousPortIndex);
                return false;
            }

            self::untrustPid($pid);
            return true;
        }, true);

        return $result === true;
    }

    /**
     * 清理已不存在进程的陈旧 *-pid.json 文件
     * 
     * 注：不再处理 {pid}.pid 文件（已废弃），改为清理陈旧的 JSON 文件
     *
     * @return int 删除的文件数量
     */
    public static function cleanupStalePidFiles(): int
    {
        $dir = Env::varDir() . 'process' . DS . 'pid' . DS;
        if (!\is_dir($dir)) {
            return 0;
        }
        $files = \glob($dir . '*-pid.json');
        $candidatePids = [];
        foreach ($files ?? [] as $path) {
            $data = \json_decode((string) (@\file_get_contents($path) ?: ''), true);
            $pid = \is_array($data) ? (int) ($data['pid'] ?? 0) : 0;
            if ($pid > 0) {
                $candidatePids[$pid] = true;
            }
        }

        $removed = self::cleanupStalePidFilesForPids(\array_keys($candidatePids));
        $initialPidIndex = self::readPidIndex();
        $initialPortIndex = self::readPortIndex();
        $processInfo = self::snapshotIndexedProcessInfo($initialPidIndex);
        $orphanRemoved = self::withManagedIndexLock(static function () use (
            $files,
            $processInfo,
            $initialPortIndex
        ): int {
            $pidIndex = self::filterPidIndexExistingJsonPaths(self::readPidIndex());
            $nameIndex = self::filterNameIndexByPidIndex(self::readNameIndex(), $pidIndex);
            $portIndex = self::readPortIndex();
            $extraRemoved = 0;

            foreach ($files ?? [] as $path) {
                if (!\is_file($path)) {
                    continue;
                }
                $data = \json_decode((string) (@\file_get_contents($path) ?: ''), true);
                $pid = \is_array($data) ? (int) ($data['pid'] ?? 0) : 0;
                if ($pid > 0) {
                    $current = \is_array($pidIndex[$pid] ?? null) ? $pidIndex[$pid] : [];
                    if ((string) ($current['jsonPath'] ?? '') === $path
                        || (bool) (($processInfo[$pid]['exists'] ?? false))) {
                        continue;
                    }
                }

                if (@\unlink($path)) {
                    $extraRemoved++;
                }
            }

            $portChanged = false;
            foreach ($portIndex as $port => $owner) {
                $port = (int) $port;
                if ($port <= 0 || $owner === ''
                    || (string) ($initialPortIndex[(string) $port] ?? '') !== (string) $owner) {
                    continue;
                }
                $representative = self::findLivePortIndexRepresentative(
                    $port,
                    $pidIndex,
                    $processInfo
                );
                if ($representative === $owner) {
                    continue;
                }
                if (!self::managedPortOwnerMatches((string) $owner, $representative)) {
                    $portChanged = self::releasePortIndexRepresentative(
                        $portIndex,
                        $port,
                        (string) $owner,
                        $pidIndex,
                        $processInfo
                    ) || $portChanged;
                    continue;
                }
                $portIndex[(string) $port] = $representative;
                $portChanged = true;
            }

            if (!self::writeNameIndex($nameIndex)
                || !self::writePidIndex($pidIndex)
                || ($portChanged && !self::writePortIndex($portIndex))) {
                return 0;
            }

            return $extraRemoved;
        }, true);

        return $removed + (\is_int($orphanRemoved) ? $orphanRemoved : 0);
    }

    /**
     * Fast orphan sweep for dead *-pid.json without per-PID shell probes.
     *
     * Queue workers and other short-lived managed processes can leave thousands of
     * dead leases when shutdown finalizers miss (SIGKILL) or historically failed
     * Unicode identity removal. The full {@see cleanupStalePidFiles()} path is too
     * expensive for Stop residual recovery; this method uses posix existence checks
     * only, unlinks dead JSON files, then compacts indexes once under the managed lock.
     */
    public static function cleanupDeadPidJsonOrphansFast(): int
    {
        $dir = Env::varDir() . 'process' . DS . 'pid' . DS;
        if (!\is_dir($dir)) {
            return 0;
        }

        $handle = @\opendir($dir);
        if (!\is_resource($handle)) {
            return 0;
        }

        $removedPaths = [];
        try {
            while (($leaf = @\readdir($handle)) !== false) {
                if ($leaf === '.' || $leaf === '..' || $leaf === '' || !\str_ends_with($leaf, '-pid.json')) {
                    continue;
                }
                $path = $dir . $leaf;
                if (!\is_file($path) || \is_link($path)) {
                    continue;
                }
                $raw = @\file_get_contents($path);
                $data = \is_string($raw) ? \json_decode($raw, true) : null;
                $pid = \is_array($data) ? (int)($data['pid'] ?? 0) : 0;
                if ($pid > 0 && self::isPidPresentForFastOrphanSweep($pid)) {
                    continue;
                }
                if (@\unlink($path)) {
                    $removedPaths[$path] = $pid > 0 ? $pid : 0;
                }
            }
        } finally {
            @\closedir($handle);
        }

        if ($removedPaths === []) {
            return 0;
        }

        $removedPids = [];
        foreach ($removedPaths as $pid) {
            if ($pid > 0) {
                $removedPids[$pid] = true;
                self::untrustPid($pid);
            }
        }

        self::withManagedIndexLock(static function () use ($removedPaths, $removedPids): void {
            $pidIndex = self::readPidIndex();
            $nameIndex = self::readNameIndex();
            $changed = false;

            foreach ($pidIndex as $pid => $entry) {
                $pid = (int)$pid;
                $path = \is_array($entry) ? (string)($entry['jsonPath'] ?? '') : '';
                if (isset($removedPids[$pid])
                    || ($path !== '' && isset($removedPaths[$path]))
                    || ($path !== '' && !\is_file($path))
                ) {
                    unset($pidIndex[$pid]);
                    $changed = true;
                }
            }

            foreach ($nameIndex as $owner => $entries) {
                if (!\is_array($entries)) {
                    unset($nameIndex[$owner]);
                    $changed = true;
                    continue;
                }
                $filtered = [];
                foreach ($entries as $entry) {
                    if (!\is_array($entry)) {
                        continue;
                    }
                    $entryPid = (int)($entry['pid'] ?? 0);
                    $jsonPath = (string)($entry['jsonPath'] ?? '');
                    if (isset($removedPids[$entryPid])
                        || ($jsonPath !== '' && isset($removedPaths[$jsonPath]))
                        || ($jsonPath !== '' && !\is_file($jsonPath))
                    ) {
                        $changed = true;
                        continue;
                    }
                    $filtered[] = $entry;
                }
                if ($filtered === []) {
                    unset($nameIndex[$owner]);
                    $changed = true;
                } else {
                    $nameIndex[$owner] = $filtered;
                }
            }

            if ($changed) {
                self::writePidIndex($pidIndex);
                self::writeNameIndex($nameIndex);
            }
        }, true);

        return \count($removedPaths);
    }

    private static function isPidPresentForFastOrphanSweep(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (\function_exists('posix_kill')) {
            if (@\posix_kill($pid, 0)) {
                return true;
            }
            // EPERM means the process exists but is not signalable by this uid.
            return \function_exists('posix_get_last_error') && \posix_get_last_error() === 1;
        }

        return self::processExists($pid);
    }

    /**
     * @param array<mixed> $entries
     * @return list<array{pid:int,jsonPath:string}>
     */
    private static function filterNameIndexEntriesForRemovedPid(
        array $entries,
        int $pid,
        string $expectedPath
    ): array {
        $filtered = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry)) {
                continue;
            }

            $entryPid = (int)($entry['pid'] ?? 0);
            $jsonPath = (string)($entry['jsonPath'] ?? '');
            if ($entryPid <= 0 || $jsonPath === '') {
                continue;
            }
            if ($entryPid === $pid && $jsonPath === $expectedPath) {
                continue;
            }

            $filtered[] = [
                'pid' => $entryPid,
                'jsonPath' => $jsonPath,
            ];
        }

        return $filtered;
    }

    /**
     * Migrate the legacy owner => process-record shape to the current
     * owner => list<{pid,jsonPath}> shape without weakening validation for
     * arbitrary malformed index data.
     *
     * @param array<mixed> $entries
     * @return list<array{pid:int,jsonPath:string}>|null
     */
    private static function normalizeNameIndexEntriesForUpdate(array $entries): ?array
    {
        if (\array_key_exists('pid', $entries) || \array_key_exists('jsonPath', $entries)) {
            $entries = [$entries];
        }

        $normalized = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry)) {
                return null;
            }

            $pid = (int)($entry['pid'] ?? 0);
            $jsonPath = \trim((string)($entry['jsonPath'] ?? ''));
            if ($pid <= 0 || $jsonPath === '') {
                return null;
            }
            $normalized[] = [
                'pid' => $pid,
                'jsonPath' => $jsonPath,
            ];
        }

        return $normalized;
    }

    /**
     * Cleanup only PID records touched by the current operation.
     *
     * The full cleanupStalePidFiles() path scans every *-pid.json and may need
     * command-line identity checks for many live Windows processes. Stop/restart
     * hot paths already know their candidate PID set, so they should avoid that
     * global sweep and remove only records whose candidate process is gone.
     *
     * @param list<int>|array<int> $pids
     */
    public static function cleanupStalePidFilesForPids(array $pids): int
    {
        $uniquePids = \array_values(\array_unique(\array_filter(
            \array_map('intval', $pids),
            static fn (int $pid): bool => $pid > 0
        )));
        if ($uniquePids === []) {
            return 0;
        }

        $initialPidIndex = self::readPidIndex();
        if ($initialPidIndex === []) {
            return 0;
        }

        // Probe every indexed PID once outside the lock. Besides the explicit
        // stale candidates, this snapshot is used to promote a surviving owner
        // when a shared port's scalar representative is removed.
        $processInfo = self::snapshotIndexedProcessInfo($initialPidIndex);
        $result = self::withManagedIndexLock(static function () use (
            $uniquePids,
            $initialPidIndex,
            $processInfo
        ): int {
            $pidIndex = self::readPidIndex();
            $nameIndex = self::readNameIndex();
            $portIndex = self::readPortIndex();
            $removed = [];
            $removedOwnersByPort = [];

            foreach ($uniquePids as $pid) {
                $expectedEntry = \is_array($initialPidIndex[$pid] ?? null)
                    ? $initialPidIndex[$pid]
                    : [];
                $currentEntry = \is_array($pidIndex[$pid] ?? null) ? $pidIndex[$pid] : [];
                $expectedOwner = (string) ($expectedEntry['pname'] ?? '');
                $expectedPath = (string) ($expectedEntry['jsonPath'] ?? '');
                if ($expectedOwner === '' || $expectedPath === ''
                    || (string) ($currentEntry['pname'] ?? '') !== $expectedOwner
                    || (string) ($currentEntry['jsonPath'] ?? '') !== $expectedPath
                    || !\is_file($expectedPath)) {
                    continue;
                }

                $info = \is_array($processInfo[$pid] ?? null) ? $processInfo[$pid] : [];
                if ((bool) ($info['exists'] ?? false)) {
                    continue;
                }

                $data = \json_decode((string) (@\file_get_contents($expectedPath) ?: ''), true);
                if (!\is_array($data)
                    || (int) ($data['pid'] ?? 0) !== $pid
                    || !self::managedPortOwnerMatches((string) ($data['pname'] ?? ''), $expectedOwner)) {
                    continue;
                }

                unset($pidIndex[$pid]);
                foreach ($nameIndex as $owner => $entries) {
                    $nameIndex[$owner] = self::filterNameIndexEntriesForRemovedPid(
                        (array) $entries,
                        $pid,
                        $expectedPath
                    );
                    if ($nameIndex[$owner] === []) {
                        unset($nameIndex[$owner]);
                    }
                }
                foreach ((array) ($data['ports'] ?? []) as $port) {
                    $port = (int) $port;
                    if ($port > 0) {
                        $removedOwnersByPort[$port][$expectedOwner] = true;
                    }
                }
                $removed[$pid] = [
                    'jsonPath' => $expectedPath,
                ];
            }

            if ($removed === []) {
                return 0;
            }

            $portChanged = false;
            foreach ($removedOwnersByPort as $port => $owners) {
                foreach (\array_keys($owners) as $owner) {
                    $portChanged = self::releasePortIndexRepresentative(
                        $portIndex,
                        (int) $port,
                        (string) $owner,
                        $pidIndex,
                        $processInfo,
                        \array_fill_keys(\array_map('intval', \array_keys($removed)), true)
                    ) || $portChanged;
                }
            }

            if (($portChanged && !self::writePortIndex($portIndex))
                || !self::writeNameIndex($nameIndex)
                || !self::writePidIndex($pidIndex)) {
                return 0;
            }

            foreach ($removed as $pid => $record) {
                $jsonPath = (string) ($record['jsonPath'] ?? '');
                if ($jsonPath !== '' && \is_file($jsonPath)) {
                    @\unlink($jsonPath);
                }
                self::untrustPid((int) $pid);
            }

            return \count($removed);
        }, true);

        return \is_int($result) ? $result : 0;
    }

    /**
     * @DESC          # 杀死进程
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午10:45
     * 参数区：
     * @param string $pname
     * @return bool
     */
    public static function kill(string $pname)
    {
        // 快速路径：先从文件获取 PID（< 1ms）
        // 不调用 getPidByName()，它会触发慢的系统进程搜索
        $record = self::getData($pname);
        $pid = (int) ($record['pid'] ?? 0);
        if ($pid <= 0) {
            // 没有 PID 文件记录，清理残留文件
            self::removePidFile($pname);
            self::removeLogFile($pname);
            return false;
        }
        if (!\is_array($record) || !self::doesRecordedPidIdentityAllowOperation($pid, $record)) {
            return false;
        }
        // 清理 PID 文件（避免累积）
        return self::killManagedProcess(
            $pid,
            (string) ($record['process_name'] ?? ''),
            (string) ($record['launch_id'] ?? ''),
            $pname
        );
    }


    /**
     * @DESC          # 判断进程是否在运行
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午10:45
     * 参数区：
     * @param string $pname
     * @return bool
     */
    public static function running(string $pname): bool
    {
        // 快速路径：先从文件获取 PID（< 1ms）
        $record = self::getData($pname);
        $pid = (int) ($record['pid'] ?? 0);
        if ($pid > 0 && self::isManagedProcessRunning(
            $pid,
            !empty($record['process_name']) ? (string) $record['process_name'] : null,
            (string) ($record['launch_id'] ?? ''),
            $pname
        )) {
            return true;
        }
        
        // 慢路径：文件中 PID 无效，尝试完整 getPid（可能触发系统搜索）
        // 注意：Windows 上这个调用可能很慢（5-30秒），建议只在必要时使用
        $pid = self::findPhpProcessPid($pname);
        if (empty($pid)) {
            return false;
        }
        return self::isManagedProcessRunning(
            $pid,
            !empty($record['process_name']) ? (string) $record['process_name'] : null,
            (string) ($record['launch_id'] ?? ''),
            $pname
        );
    }

    /**
     * @DESC          # 判断进程是否在运行
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午10:45
     * 参数区：
     * @param string $pname
     * @return bool
     */
    /**
     * 销毁进程并清理所有相关资源
     *
     * 完整流程：
     * 1. 从 PID 文件获取进程 PID
     * 2. 验证进程是否为受信任的框架进程
     * 3. 杀死进程
     * 4. 清理 PID 文件和日志文件
     * 5. 从受信任缓存移除 PID
     *
     * @param string $pname 进程名或 --name=xxx 格式
     * @return bool 是否成功销毁
     */
    public static function destroy(string $pname): bool
    {
        // kill() 已经包含完整的清理逻辑（PID文件、日志文件、受信任缓存）
        return self::kill($pname);
    }


    /**
     * @DESC          # 获取进程输出
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午10:45
     * 参数区：
     * @param string $pname
     * @return string|false
     */
    public static function output(string $pname): string|false
    {
        $path = self::getLogFile($pname);
        return file_get_contents($path);
    }


    /**
     * @DESC          # 写入进程日志
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:11
     * 参数区：
     * @param string $pname
     * @param string $content
     * @return false|int
     */
    public static function setOutput(string $pname, string $content, bool $append = true): false|int
    {
        $managedIdentity = self::buildManagedIdentity($pname);
        $path = self::getLogFile($managedIdentity);
        if (!self::prepareProcessLogFileForWrite($path)) {
            return false;
        }

        // Never rewrite the full launch command down to --name=... — that made
        // process logs look like `exec nohup --name=...` and hid real argv failures.
        // Only redact secrets; keep the command line diagnosable.
        $content = self::redactSensitiveProcessText($content);

        return @file_put_contents($path, $content, $append ? FILE_APPEND : 0);
    }

    /*----------------------------------------进程日志配置区域------------------------------------------*/
    
    /**
     * 检查进程管理日志是否启用
     * 
     * 读取 env.php 中的 system.processer.log 配置项。
     * 默认 false（不启用），需要在 env.php 中显式设置为 true 才启用。
     * 
     * 结果会缓存到静态变量中，WLS 常驻进程下仅首次读取配置文件。
     * 
     * @return bool 是否启用日志
     */
    public static function isLogEnabled(): bool
    {
        if (self::$logEnabledCache !== null) {
            return self::$logEnabledCache;
        }
        
        try {
            self::$logEnabledCache = (bool) Env::get('system.processer.log', false);
        } catch (\Throwable $e) {
            // 框架未初始化时（如极早期启动阶段），默认不启用
            self::$logEnabledCache = false;
        }
        
        return self::$logEnabledCache;
    }
    
    /**
     * 强制设置进程日志开关（覆盖 env 配置）
     * 
     * 用于 WLS -log 参数等场景：即使 env 配置为 false，
     * 通过此方法设置为 true 后，所有后续进程创建都会启用日志。
     * 
     * @param bool $enabled 是否启用
     */
    public static function setLogEnabled(bool $enabled): void
    {
        self::$logEnabledCache = $enabled;
    }
    
    /**
     * 清除日志启用缓存（用于 WLS 热重载后重新读取配置）
     */
    public static function clearLogEnabledCache(): void
    {
        self::$logEnabledCache = null;
    }
    
    /*----------------------------------------通过Pid操作函数区域------------------------------------------*/
    /**
     * @DESC          # 通过pid获取父进程pid
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:12
     * 参数区：
     * @param int $pid
     * @return int
     */
    public static function getParentPidByPid(int $pid): int
    {
        if ($pid <= 0) {
            return 0;
        }
        
        if (IS_WIN) {
            // 优先使用 PowerShell CIM（wmic 已废弃）
            $out = [];
            $code = 0;
            @\exec(
                'powershell -NoProfile -Command "(Get-CimInstance Win32_Process -Filter '
                . "'ProcessId={$pid}'"
                . ' -ErrorAction SilentlyContinue).ParentProcessId" 2>NUL',
                $out,
                $code
            );
            if ($code === 0 && !empty($out[0]) && \is_numeric(\trim($out[0]))) {
                return (int)\trim($out[0]);
            }
            return 0;
        }
        
        // Linux/Mac：优先使用 /proc（零开销），回退到 ps
        $ppidFile = "/proc/{$pid}/status";
        if (\is_file($ppidFile)) {
            $status = @\file_get_contents($ppidFile);
            if ($status !== false && \preg_match('/^PPid:\s+(\d+)/m', $status, $m)) {
                return (int) $m[1];
            }
        }
        
        $out = [];
        @\exec("ps -p {$pid} -o ppid= 2>/dev/null", $out);
        if (!empty($out[0])) {
            return (int) \trim($out[0]);
        }
        
        return 0;
    }

    /**
     * @DESC          # 通过pid移除进程日志文件
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午10:44
     * 参数区：
     * @param string $pname
     * @return true
     */
    public static function removeLogFileByPid(int $pid)
    {
        $pname = self::getNameByPid($pid);
        return self::removeLogFile($pname);
    }

    /**
     * @DESC          # 通过pid获取进程日志文件
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:12
     * 参数区：
     * @param int $pid
     * @return string
     */
    public static function getLogFileByPid(int $pid): string
    {
        $pname = self::getNameByPid($pid);
        return self::getLogFile($pname);
    }

    /**
     * @DESC          # 通过pid杀死进程（仅杀己方进程）
     *
     * 安全策略：杀前校验 isProcessManagerCreated($pid)，非己方进程拒绝杀并返回 false。
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午10:45
     * 参数区：
     * @param int $pid
     * @param bool $skipCheck 是否跳过己方进程校验（内部调用时可跳过，默认 false）
     * @return bool
     */
    public static function killByPid(int $pid, bool $skipCheck = false)
    {
        if ($pid <= 0) {
            return false;
        }
        
        // 己方进程校验：非己方进程拒绝杀
        if (!$skipCheck && !self::isProcessManagerCreated($pid)) {
            return false;
        }

        if (IS_WIN && $skipCheck) {
            $result = self::dispatchBatchSignal([$pid], 9);
            self::untrustPid($pid);
            if (($result[$pid] ?? false) === true) {
                self::finalizeBatchGracefulKillPid($pid, 'force kill dispatched async');
            }

            return (bool) ($result[$pid] ?? false);
        }

        $pname   = self::getNameByPid($pid);
        $logfile = '';
        if ($pname && $pname !== 'unknown') {
            $logfile = self::getLogFile($pname);
        }
        
        // 使用驱动执行 kill 操作
        $result = self::getDriver()->killProcess($pid);
        
        // 从受信任缓存移除（防止 PID 复用时误信任）
        self::untrustPid($pid);

        if ($pname && $pname !== 'unknown' && $result) {
            // 记录杀进程日志
            self::logLifecycleEvent('kill', $pname, $pid);
            # 卸载pid文件
            self::removePidFile($pname);
            # 卸载日志文件
            self::removeLogFile($pname);
        }
        return $result;
    }
    
    /**
     * 通过 PID 杀死进程树（包括所有子进程）
     *
     * 安全策略：杀前校验 isProcessManagerCreated($pid)，非己方进程拒绝杀并返回 false。
     *
     * @param int $pid 进程 ID
     * @param bool $skipCheck 是否跳过己方进程校验（内部调用时可跳过，默认 false）
     * @return bool 是否成功
     */
    public static function killProcessTreeByPid(int $pid, bool $skipCheck = false): bool
    {
        if ($pid <= 0) {
            return false;
        }

        // 己方进程校验：非己方进程拒绝杀
        if (!$skipCheck && !self::isProcessManagerCreated($pid)) {
            return false;
        }

        if (IS_WIN && $skipCheck) {
            $result = self::dispatchBatchKillProcessTreesWindows([$pid]);
            self::untrustPid($pid);

            return (int) ($result['killed'] ?? 0) > 0;
        }

        $pname = self::getNameByPid($pid);
        $logfile = '';
        if ($pname && $pname !== 'unknown') {
            $logfile = self::getLogFile($pname);
        }

        // 记录杀进程日志（先记录，失败时补充失败原因）
        $killAttemptLog = 'kill_tree_attempt';

        // 使用驱动执行 killProcessTree 操作
        $result = self::getDriver()->killProcessTree($pid);

        // 如果 killProcessTree 失败，添加重试机制（特别是 Windows 上 taskkill 可能因权限问题首次失败）
        if (!$result) {
            for ($retry = 0; $retry < 3; $retry++) {
                // 等待 500ms 后重试
                usleep(500000);
                $result = self::getDriver()->killProcessTree($pid);
                if ($result) {
                    $killAttemptLog = 'kill_tree_retry_success';
                    break;
                }
            }
        }

        // 如果 killProcessTree 仍然失败，尝试使用 killProcess（单进程杀死）作为回退
        if (!$result) {
            for ($retry = 0; $retry < 3; $retry++) {
                $result = self::getDriver()->killProcess($pid);
                if ($result) {
                    $killAttemptLog = 'kill_single_retry_success';
                    break;
                }
                usleep(500000);
            }
        }

        // 从受信任缓存移除（防止 PID 复用时误信任）
        self::untrustPid($pid);

        if ($pname && $pname !== 'unknown') {
            if ($result) {
                // 记录杀进程日志
                self::logLifecycleEvent('kill', $pname, $pid, $killAttemptLog);
                # 卸载pid文件
                self::removePidFile($pname);
                # 卸载日志文件
                self::removeLogFile($pname);
            } else {
                // 记录杀进程失败日志
                self::logLifecycleEvent('kill_failed', $pname, $pid, 'kill_tree_failed_after_retries');
            }
        }
        return $result;
    }
    
    /**
     * 向指定进程发送信号（跨平台委托到驱动）
     *
     * @param int $pid 进程 ID
     * @param int $signal 信号值（如 SIGTERM/SIGUSR1/SIGHUP）
     * @param bool $skipCheck 是否跳过己方进程校验
     * @return bool 是否发送成功
     */
    public static function sendSignal(int $pid, int $signal, bool $skipCheck = false): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (!$skipCheck && !self::isProcessManagerCreated($pid)) {
            return false;
        }
        return self::getDriver()->sendSignal($pid, $signal);
    }
    
    /*----------------------------------------优雅停止与批量管理区域------------------------------------------*/
    
    /**
     * 优雅停止进程（带可配置超时）
     * 
     * 三阶段停止协议：
     * 1. 发送 SIGTERM（优雅终止）
     * 2. 等待指定超时时间
     * 3. 若仍存活，发送 SIGKILL（强制终止）
     * 
     * 适用场景：WLS Worker 需要更长时间处理完当前请求
     * 
     * @param int $pid 进程 ID
     * @param float $timeout 等待超时（秒），默认 5.0
     * @param bool $skipCheck 是否跳过己方进程校验
     * @return bool 是否成功停止
     */
    public static function gracefulKill(int $pid, float $timeout = 5.0, bool $skipCheck = false): bool
    {
        if ($pid <= 0) {
            return false;
        }
        
        if (!$skipCheck && !self::isProcessManagerCreated($pid)) {
            return false;
        }
        
        self::getDriver()->sendSignal($pid, 15);
        if ($timeout > 0.0) {
            \Weline\Framework\Runtime\SchedulerSystem::usleep((int) \round($timeout * 1000000));
        }

        $result = self::getDriver()->killProcess($pid);
        
        $pname = self::getNameByPid($pid);
        if ($pname !== 'unknown') {
            self::logLifecycleEvent('graceful_kill', $pname, $pid, 'force killed after timeout');
            self::removePidFile($pname);
        }
        
        return $result;
    }
    
    /**
     * 批量停止多个进程并等待
     * 
     * 策略：
     * 1. 同时向所有进程发送 SIGTERM
     * 2. 轮询等待所有进程退出
     * 3. 超时后对剩余进程发送 SIGKILL
     * 
     * 这比逐个停止更高效，因为所有进程可以并行处理退出逻辑
     * 
     * @param int[] $pids 进程 ID 列表
     * @param float $timeout 等待超时（秒），默认 5.0
     * @param bool $skipCheck 是否跳过己方进程校验
     * @return array{killed: int, failed: int, remaining: int[]} 停止统计
     */
    public static function batchGracefulKill(array $pids, float $timeout = 5.0, bool $skipCheck = false): array
    {
        $result = [
            'killed' => 0,
            'failed' => 0,
            'remaining' => [],
        ];
        
        if (empty($pids)) {
            return $result;
        }
        
        // 过滤有效 PID
        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }
            if (!$skipCheck && !self::isProcessManagerCreated($pid)) {
                $result['failed']++;
                continue;
            }
            $validPids[] = $pid;
        }
        
        if (empty($validPids)) {
            return $result;
        }

        if (IS_WIN) {
            $batched = self::batchKillProcessTreesWindows($validPids);
            if ($batched !== null) {
                $result['killed'] += $batched['killed'];
                $result['failed'] += $batched['failed'];
                $result['remaining'] = $batched['remaining'];

                return $result;
            }
        }
        
        self::batchSendSignal($validPids, 15);
        if ($timeout > 0.0) {
            \Weline\Framework\Runtime\SchedulerSystem::usleep((int) \round($timeout * 1000000));
        }

        foreach ($validPids as $pid) {
            if (self::getDriver()->killProcess($pid)) {
                $result['killed']++;
                self::finalizeBatchGracefulKillPid($pid, 'force killed');
            } else {
                $result['failed']++;
                $result['remaining'][] = $pid;
            }
        }
        
        return $result;
    }

    /**
     * 批量强制终止进程树。
     *
     * Windows 下优先合并成单条 taskkill /T /F 命令，避免逐个树杀带来的长尾延迟。
     *
     * @param int[] $pids
     * @return array{killed: int, failed: int, remaining: int[]}
     */
    public static function batchKillProcessTrees(array $pids, bool $skipCheck = false): array
    {
        $result = [
            'killed' => 0,
            'failed' => 0,
            'remaining' => [],
        ];

        if (empty($pids)) {
            return $result;
        }

        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }
            if (!$skipCheck && !self::isProcessManagerCreated($pid)) {
                $result['failed']++;
                continue;
            }
            $validPids[$pid] = $pid;
        }

        if ($validPids === []) {
            return $result;
        }

        if (IS_WIN) {
            $batched = self::batchKillProcessTreesWindows(\array_values($validPids));
            if ($batched !== null) {
                $result['killed'] += $batched['killed'];
                $result['failed'] += $batched['failed'];
                $result['remaining'] = $batched['remaining'];
                return $result;
            }
        }

        return self::batchKillProcessTreesPosix(\array_values($validPids));
    }

    /**
     * Dispatch process-tree termination without waiting for Windows taskkill to
     * finish walking every child. Hot stop paths should treat dispatch as the
     * completion signal and leave any later residue to the next cleanup pass.
     *
     * @param int[] $pids
     * @return array{killed: int, failed: int, remaining: int[]}
     */
    public static function dispatchBatchKillProcessTrees(array $pids, bool $skipCheck = false): array
    {
        $result = [
            'killed' => 0,
            'failed' => 0,
            'remaining' => [],
        ];

        if (empty($pids)) {
            return $result;
        }

        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }
            if (!$skipCheck && !self::isProcessManagerCreated($pid)) {
                $result['failed']++;
                continue;
            }
            $validPids[$pid] = $pid;
        }

        if ($validPids === []) {
            return $result;
        }

        if (IS_WIN) {
            return self::dispatchBatchKillProcessTreesWindows(\array_values($validPids));
        }

        return self::batchKillProcessTrees(\array_values($validPids), true);
    }
    
    /**
     * 批量并发创建进程（使用 Fiber）
     * 
     * 适用于需要同时启动多个进程的场景（如 WLS 启动多个 Worker）。
     * 使用 Fiber 并发执行 proc_open，减少串行等待时间。
     * 
     * @param array<string, array{command: string, block?: bool, foreground?: bool, enableLog?: bool|null, childOwnsPid?: bool, isolateParentHandles?: bool, windowsArgv?: list<string>, cwd?: string, inheritDescriptors?: array<int, resource>}> $commands
     *        键为标识符，值为命令配置数组
     * @return array<string, int> 标识符 => PID（0 表示启动失败）
     */
    public static function batchCreate(array $commands): array
    {
        if (empty($commands)) {
            return [];
        }

        if (\count($commands) === 1) {
            $key = \array_key_first($commands);
            $config = $commands[$key];
            if (!IS_WIN || (bool) ($config['childOwnsPid'] ?? false)) {
                $optimizedResults = self::tryBatchCreateOptimized($commands);
                if ($optimizedResults !== null) {
                    return $optimizedResults;
                }

                if ((bool) ($config['childOwnsPid'] ?? false)) {
                    if (!IS_WIN) {
                        throw new \RuntimeException(
                            'Unix batch process creation is unavailable; refusing to register a child-owned PID in the parent.'
                        );
                    }
                    throw new \RuntimeException(
                        'Windows batch process creation is unavailable; refusing to register a child-owned PID in the parent.'
                    );
                }
                if (self::hasInheritedDescriptors($commands)) {
                    throw new \RuntimeException(
                        'Unix inherited-descriptor process creation is unavailable; refusing to launch without the required descriptor.'
                    );
                }
            }
            $pid = self::create(
                $config['command'],
                $config['block'] ?? false,
                $config['foreground'] ?? false,
                $config['enableLog'] ?? null
            );

            return [$key => $pid];
        }

        $optimizedResults = self::tryBatchCreateOptimized($commands);
        if ($optimizedResults !== null) {
            return $optimizedResults;
        }

        if (IS_WIN) {
            throw new \RuntimeException(
                'Windows batch process creation is unavailable; refusing to fall back to serial create() startup.'
            );
        }
        if (self::hasInheritedDescriptors($commands)) {
            throw new \RuntimeException(
                'Unix inherited-descriptor batch creation is unavailable; refusing to launch without the required descriptors.'
            );
        }
        foreach ($commands as $config) {
            if ((bool) ($config['childOwnsPid'] ?? false)) {
                throw new \RuntimeException(
                    'Unix batch process creation is unavailable; refusing to register a child-owned PID in the parent.'
                );
            }
        }

        $results = [];
        foreach ($commands as $key => $config) {
            try {
                $results[$key] = self::create(
                    $config['command'],
                    $config['block'] ?? false,
                    $config['foreground'] ?? false,
                    $config['enableLog'] ?? null
                );
            } catch (\Throwable) {
                $results[$key] = 0;
            }
        }

        return $results;
    }

    /**
     * Start one arbitrary Windows executable through the existing WMI broker.
     *
     * The exact argv never passes through cmd.exe or shell tokenization, and
     * the WMI-created broker prevents the child from inheriting the caller's
     * console and remote-exec handles. The returned PID is the Start-Process
     * child PID; callers with a stronger native identity (for example an
     * nginx pid file) must keep using that identity as the final authority.
     *
     * @param list<string> $argv
     */
    public static function createWindowsIsolatedArgv(
        array $argv,
        string $cwd,
        string $processIdentity,
    ): int {
        if (!IS_WIN) {
            throw new \RuntimeException('Windows isolated argv launch is available only on Windows.');
        }
        if ($argv === [] || !\array_is_list($argv)) {
            throw new \InvalidArgumentException('Windows isolated argv launch requires a non-empty argv list.');
        }

        $normalizedArgv = [];
        foreach ($argv as $index => $argument) {
            if (!\is_string($argument) || \preg_match('/[\r\n\0]/', $argument) === 1) {
                throw new \InvalidArgumentException('Windows isolated argv contains an unsafe argument.');
            }
            if ($index === 0 && \trim($argument) === '') {
                throw new \InvalidArgumentException('Windows isolated argv executable is empty.');
            }
            $normalizedArgv[] = $argument;
        }

        $resolvedCwd = self::resolveWindowsPersistentPath($cwd);
        if ($resolvedCwd === '' || !\is_dir($resolvedCwd)) {
            throw new \InvalidArgumentException('Windows isolated argv working directory is unavailable.');
        }
        $processIdentity = self::buildManagedIdentity($processIdentity);
        if (self::getTaskName($processIdentity) === '') {
            throw new \InvalidArgumentException('Windows isolated argv process identity is empty.');
        }

        $key = 'windows-isolated-exact-argv';
        $results = self::batchCreate([
            $key => [
                'command' => $key . ' ' . $processIdentity,
                'windowsArgv' => $normalizedArgv,
                'cwd' => $resolvedCwd,
                'block' => false,
                'foreground' => false,
                'enableLog' => false,
                'childOwnsPid' => true,
                'isolateParentHandles' => true,
            ],
        ]);

        return (int)($results[$key] ?? 0);
    }

    /**
     * @param array<string, array{command: string, block?: bool, foreground?: bool, enableLog?: bool|null, childOwnsPid?: bool, isolateParentHandles?: bool, windowsArgv?: list<string>, cwd?: string, inheritDescriptors?: array<int, resource>}> $commands
     * @return array<string, int>|null
     */
    private static function tryBatchCreateOptimized(array $commands): ?array
    {
        if (IS_WIN) {
            return self::batchCreateWindows($commands);
        }

        return self::batchCreateUnix($commands);
    }

    /**
     * Launch a Unix batch through its explicitly selected ownership lane.
     * Master-owned WLS child processes start directly so their real PID is
     * available immediately. Other managed processes keep the short-lived
     * PHP/pcntl launcher, which isolates sessions before exec.
     *
     * @param array<string, array{command: string, block?: bool, foreground?: bool, enableLog?: bool|null, childOwnsPid?: bool, inheritDescriptors?: array<int, resource>}> $commands
     * @return array<string, int>|null
     */
    private static function batchCreateUnix(array $commands): ?array
    {
        foreach ($commands as $config) {
            if ((bool) ($config['foreground'] ?? false)) {
                if ((bool)($config['masterOwned'] ?? false)) {
                    throw new \InvalidArgumentException(
                        'POSIX Master-owned processes cannot run in foreground mode.'
                    );
                }
                return null;
            }
        }

        // A launcher descriptor map applies to every child it forks. Split
        // mixed batches by descriptor identity so a listener inherited by WLS
        // Workers can never leak into unrelated Session/Memory/Dispatcher
        // processes, even when FFI close(2) is unavailable.
        $descriptorGroups = self::groupUnixCommandsByInheritedDescriptors($commands);
        if (\count($descriptorGroups) > 1) {
            $groupedResults = [];
            foreach ($descriptorGroups as $group) {
                $groupResults = self::batchCreateUnix($group);
                if ($groupResults === null) {
                    return null;
                }
                foreach ($groupResults as $key => $pid) {
                    $groupedResults[$key] = $pid;
                }
            }
            foreach ($commands as $key => $config) {
                unset($config);
                $groupedResults[$key] ??= 0;
            }

            return $groupedResults;
        }

        $masterOwnedRequested = false;
        if ($commands !== []) {
            $firstConfig = $commands[\array_key_first($commands)];
            $masterOwnedRequested = (bool)($firstConfig['masterOwned'] ?? false);
        }
        $requiredFunctions = $masterOwnedRequested
            ? ['proc_open', 'proc_get_status']
            : [
                'proc_open',
                'pcntl_fork',
                'pcntl_exec',
                'pcntl_waitpid',
                'posix_setsid',
                'posix_kill',
            ];
        $disabledFunctions = \array_map('trim', \explode(',', \ini_get('disable_functions') ?: ''));
        foreach ($requiredFunctions as $function) {
            if (!\function_exists($function) || \in_array($function, $disabledFunctions, true)) {
                if ($masterOwnedRequested) {
                    throw new \RuntimeException(
                        'POSIX Master-owned process support is unavailable: ' . $function
                    );
                }
                return null;
            }
        }
        if (!$masterOwnedRequested) {
            try {
                if (!\class_exists(\FFI::class)) {
                    return null;
                }
                // The optimized launcher requires an explicit FD_CLOEXEC
                // readiness pipe. PHP stream pipes do not guarantee that flag.
                \FFI::cdef('int pipe(int descriptors[2]);');
            } catch (\Throwable) {
                return null;
            }
        }

        $inheritedDescriptors = [];
        if ($commands !== []) {
            $firstConfig = $commands[\array_key_first($commands)];
            $inheritedDescriptors = self::normalizeUnixInheritedDescriptors(
                $firstConfig['inheritDescriptors'] ?? []
            );
        }
        $openFileDescriptors = self::listUnixOpenFileDescriptors();
        if ($openFileDescriptors === null) {
            if ($masterOwnedRequested) {
                throw new \RuntimeException(
                    'POSIX Master-owned process launch cannot enumerate open descriptors.'
                );
            }
            return null;
        }

        $startedAtNanoseconds = \hrtime(true);
        $results = [];
        $prepared = [];
        // Strict preflight: callers may provide an already separated argv.
        // Legacy command inputs are still parsed into argv here, but neither path
        // is ever delegated to a shell by the POSIX launcher.
        foreach ($commands as $key => $config) {
            $command = (string)($config['command'] ?? '');
            if ($command === '') {
                $results[$key] = 0;
                continue;
            }
            $processInfo = self::ensureProcessName($command);
            $processCommand = (string)$processInfo['command'];
            $explicitArgv = $config['argv'] ?? null;
            $argv = \is_array($explicitArgv)
                ? self::normalizeManagedPhpArgv($explicitArgv)
                : self::parseUnixManagedPhpArgv($processCommand);
            if ($argv === []) {
                if ((bool)($config['masterOwned'] ?? false)) {
                    throw new \InvalidArgumentException(
                        'POSIX Master-owned process requires a valid managed PHP argv.'
                    );
                }
                return null;
            }
            $cwd = (string)($config['cwd'] ?? BP);
            $cwd = \realpath($cwd) ?: '';
            if ($cwd === '' || !\is_dir($cwd)) {
                if ((bool)($config['masterOwned'] ?? false)) {
                    throw new \InvalidArgumentException(
                        'POSIX Master-owned process working directory is unavailable.'
                    );
                }
                return null;
            }
            $enableLog = $config['enableLog'] ?? null;
            if ($enableLog === null) {
                $enableLog = self::isLogEnabled();
            }
            $prepared[$key] = [
                'argv' => $argv,
                'cwd' => $cwd,
                'command' => $processCommand,
                'process_name' => (string)($processInfo['name'] ?? ''),
                'block' => (bool)($config['block'] ?? false),
                'enable_log' => (bool)$enableLog,
                'output_log_file' => \trim((string)($config['outputLogFile'] ?? '')),
                'child_owns_pid' => (bool)($config['childOwnsPid'] ?? false),
                'master_owned' => (bool)($config['masterOwned'] ?? false),
                'preserve_fds' => \array_keys(self::normalizeUnixInheritedDescriptors(
                    $config['inheritDescriptors'] ?? []
                )),
            ];
        }

        $launchItems = [];
        foreach ($prepared as $key => $item) {
            if (self::shouldTryManagedProcessReuse((bool) $item['block'], false)) {
                $processCommand = (string) $item['command'];
                $existingPid = (int) self::getData($processCommand, 'pid');
                if ($existingPid > 0 && self::isManagedProcessRunning(
                    $existingPid,
                    $item['process_name'] !== '' ? (string) $item['process_name'] : null,
                    '',
                    $processCommand
                )) {
                    $results[$key] = $existingPid;
                    continue;
                }
                if ($existingPid > 0) {
                    self::removePidFile($processCommand);
                }
            }
            $enableLog = (bool) $item['enable_log'];
            $processCommand = (string) $item['command'];
            $explicitLogFile = $enableLog ? (string)($item['output_log_file'] ?? '') : '';
            $logFile = $enableLog
                ? ($explicitLogFile !== '' ? $explicitLogFile : self::getLogFile($processCommand))
                : '';
            if ($enableLog && !self::prepareProcessLogFileForWrite($logFile)) {
                if ($explicitLogFile !== '') {
                    throw new \RuntimeException('Explicit process output log is unavailable.');
                }
                self::logLifecycleEvent('log_unwritable', $processCommand, 0, 'path=' . $logFile);
                $enableLog = false;
                $logFile = '';
            }
            if ($enableLog && $explicitLogFile !== '') {
                @\file_put_contents(
                    $logFile,
                    PHP_EOL . '--- Process started at ' . \date('Y-m-d H:i:s') . ' ---' . PHP_EOL
                    . '[INFO] unix managed PHP process launch' . PHP_EOL,
                    \FILE_APPEND | \LOCK_EX,
                );
            } elseif ($enableLog) {
                self::setOutput(
                    $processCommand,
                    PHP_EOL . '--- Process started at ' . \date('Y-m-d H:i:s') . ' ---' . PHP_EOL
                    . '[INFO] unix managed PHP process launch' . PHP_EOL . $processCommand . PHP_EOL,
                    true
                );
            }
            $id = \base64_encode((string) $key);
            $launchItems[$id] = [
                'id' => $id,
                'argv' => $item['argv'],
                'cwd' => (string)$item['cwd'],
                'stdout' => $enableLog ? $logFile : '/dev/null',
                'stderr' => $enableLog ? $logFile : '/dev/null',
                'command' => $processCommand,
                'child_owns_pid' => (bool) $item['child_owns_pid'],
                'block' => (bool) $item['block'],
                'master_owned' => (bool) $item['master_owned'],
                'preserve_fds' => $item['preserve_fds'],
                'result_key' => $key,
            ];
        }
        if ($launchItems === []) {
            return $results;
        }

        $masterOwnedResults = self::batchCreateUnixMasterOwned(
            $commands,
            $launchItems,
            $results,
            $inheritedDescriptors,
            $openFileDescriptors,
            $startedAtNanoseconds,
        );
        if ($masterOwnedResults !== null) {
            return $masterOwnedResults;
        }

        $payload = \json_encode(\array_values($launchItems), \JSON_UNESCAPED_SLASHES);
        if (!\is_string($payload)) {
            return null;
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        foreach ($openFileDescriptors as $fd) {
            if ($fd > 2 && !isset($inheritedDescriptors[$fd])) {
                $descriptors[$fd] = ['file', '/dev/null', 'r'];
            }
        }
        foreach ($inheritedDescriptors as $fd => $resource) {
            $descriptors[$fd] = $resource;
        }
        \ksort($descriptors, \SORT_NUMERIC);

        $launcherFileDescriptors = \array_values(\array_unique(\array_merge(
            $openFileDescriptors,
            \array_keys($inheritedDescriptors)
        )));
        \sort($launcherFileDescriptors, \SORT_NUMERIC);

        $resultTimeout = self::resolveUnixBatchCreateResultTimeout(\count($launchItems));
        $handshakeTimeout = \max(0.05, $resultTimeout - 0.25);
        $submitStartedAtNanoseconds = \hrtime(true);
        $launcher = @\proc_open(
            [
                PHP_BINARY,
                '-r',
                self::unixBatchLauncherCode(),
                \base64_encode($payload),
                \base64_encode((string) \json_encode($launcherFileDescriptors)),
                (string)$handshakeTimeout,
            ],
            $descriptors,
            $pipes,
            BP,
            null,
            ['bypass_shell' => true]
        );
        if (!\is_resource($launcher)) {
            return null;
        }
        @\stream_set_blocking($pipes[1], false);
        @\stream_set_blocking($pipes[2], false);
        $submitNanoseconds = \max(0, \hrtime(true) - $submitStartedAtNanoseconds);

        $stdout = '';
        $stderr = '';
        $resultStartedAtNanoseconds = \hrtime(true);
        $deadlineNanoseconds = self::monotonicDeadlineFrom(
            $resultStartedAtNanoseconds,
            $resultTimeout,
        );
        $launcherStatus = [];
        do {
            $stdout .= (string) (@\fread($pipes[1], 8192) ?: '');
            $stderr .= (string) (@\fread($pipes[2], 8192) ?: '');
            $launcherStatus = @\proc_get_status($launcher) ?: [];
            if (\substr_count($stdout, "\n") >= \count($launchItems)
                || ($launcherStatus['running'] ?? false) !== true) {
                break;
            }
            \Weline\Framework\Runtime\SchedulerSystem::usleep(5_000);
        } while (\hrtime(true) < $deadlineNanoseconds);

        // Keep the result pipes open while reaping the short-lived launcher.
        // Closing them first can deliver SIGPIPE before a scheduler-delayed
        // launcher has flushed its last PID records. The launcher is still
        // bounded by resultTimeout and finishUnixBatchLauncher's hard grace;
        // already-forked children are never launched a second time.
        $launcherRunningAfterCollection = ($launcherStatus['running'] ?? false) === true;
        self::finishUnixBatchLauncher($launcher, false);
        $stdout .= (string) (@\stream_get_contents($pipes[1]) ?: '');
        $stderr .= (string) (@\stream_get_contents($pipes[2]) ?: '');
        @\fclose($pipes[1]);
        @\fclose($pipes[2]);
        self::finishUnixBatchLauncher($launcher);
        $pidMap = self::parseUnixBatchLauncherPidMap($stdout);

        foreach ($launchItems as $id => $item) {
            $key = $item['result_key'];
            $pid = (int) ($pidMap[$id] ?? 0);
            $results[$key] = $pid > 0
                ? ((bool) $item['child_owns_pid'] ? $pid : self::setPid((string) $item['command'], $pid))
                : 0;
        }
        foreach ($commands as $key => $config) {
            unset($config);
            $results[$key] ??= 0;
        }
        if (\trim($stderr) !== '') {
            \error_log('[Processer] unix batch launcher: ' . self::redactSensitiveProcessText(\trim($stderr)));
        }

        $finishedAtNanoseconds = \hrtime(true);
        $timing = \json_encode([
            'item_count' => \count($commands),
            'submitted_count' => \count($launchItems),
            'returned_count' => \count($pidMap),
            'missing_count' => \max(0, \count($launchItems) - \count($pidMap)),
            'fallback_count' => 0,
            'result_timeout_ms' => \round($resultTimeout * 1000, 3),
            'launcher_running_after_collection' => $launcherRunningAfterCollection,
            'submit_ms' => \round($submitNanoseconds / 1_000_000, 3),
            'result_ms' => \round(
                \max(0, $finishedAtNanoseconds - $resultStartedAtNanoseconds) / 1_000_000,
                3,
            ),
            'total_ms' => \round(
                \max(0, $finishedAtNanoseconds - $startedAtNanoseconds) / 1_000_000,
                3,
            ),
        ], \JSON_UNESCAPED_SLASHES);
        \error_log('[Processer] batchCreateUnix timing ' . ($timing !== false ? $timing : '{}'));

        return $results;
    }

    /**
     * Launch child-owned POSIX processes directly from the long-lived Master.
     *
     * The descriptor map isolates every Master descriptor while mapping the
     * shared Direct listener to FD 3. proc_open returns the real Worker PID as
     * soon as the child exists, so reload and slot repair never wait for a
     * second full PHP launcher to bootstrap merely to echo that PID.
     *
     * @param array<string|int, array<string, mixed>> $commands
     * @param array<string, array<string, mixed>> $launchItems
     * @param array<string|int, int> $results
     * @param array<int, resource> $inheritedDescriptors
     * @param list<int> $openFileDescriptors
     * @return array<string|int, int>|null
     */
    private static function batchCreateUnixMasterOwned(
        array $commands,
        array $launchItems,
        array $results,
        array $inheritedDescriptors,
        array $openFileDescriptors,
        int|float $startedAtNanoseconds,
    ): ?array {
        if (IS_WIN || $launchItems === []) {
            return null;
        }

        $masterOwnedRequested = false;
        foreach ($launchItems as $item) {
            if ((bool)($item['master_owned'] ?? false)) {
                $masterOwnedRequested = true;
                break;
            }
        }
        if (!$masterOwnedRequested) {
            return null;
        }

        foreach ($launchItems as $id => $item) {
            $argv = \is_array($item['argv'] ?? null)
                ? self::normalizeManagedPhpArgv($item['argv'])
                : [];
            $cwd = (string)($item['cwd'] ?? '');
            if (!(bool)($item['child_owns_pid'] ?? false)
                || !(bool)($item['master_owned'] ?? false)
                || (bool)($item['block'] ?? false)
                || $argv === []
                || $cwd === ''
                || !\is_dir($cwd)
            ) {
                throw new \InvalidArgumentException(
                    'Invalid POSIX Master-owned process configuration for key=' . (string)$id
                );
            }
            foreach (['stdout', 'stderr'] as $streamField) {
                $path = (string)($item[$streamField] ?? '/dev/null');
                if ($path !== '/dev/null' && ($path === '' || !\is_dir(\dirname($path)))) {
                    throw new \RuntimeException(
                        'POSIX Master-owned process log directory is unavailable.'
                    );
                }
            }
            $launchItems[$id]['argv'] = $argv;
        }

        self::reapUnixMasterOwnedChildren();
        self::reapReapableProcs();
        $submitStartedAtNanoseconds = \hrtime(true);
        $started = [];
        $failed = 0;
        foreach ($launchItems as $item) {
            $key = $item['result_key'];
            $stdoutPath = (string)($item['stdout'] ?? '/dev/null');
            $stderrPath = (string)($item['stderr'] ?? '/dev/null');
            $stdoutPath = $stdoutPath !== '' ? $stdoutPath : '/dev/null';
            $stderrPath = $stderrPath !== '' ? $stderrPath : '/dev/null';
            $descriptors = [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $stdoutPath, 'ab'],
                2 => ['file', $stderrPath, 'ab'],
            ];
            foreach ($openFileDescriptors as $fd) {
                if ($fd > 2 && !isset($inheritedDescriptors[$fd])) {
                    $descriptors[$fd] = ['file', '/dev/null', 'r'];
                }
            }
            foreach ($inheritedDescriptors as $fd => $resource) {
                $descriptors[$fd] = $resource;
            }
            \ksort($descriptors, \SORT_NUMERIC);

            \set_error_handler(static function (): bool {
                return true;
            });
            $pipes = [];
            try {
                $process = @\proc_open(
                    $item['argv'],
                    $descriptors,
                    $pipes,
                    (string)$item['cwd'],
                    null,
                    ['bypass_shell' => true, 'suppress_errors' => true],
                );
            } finally {
                \restore_error_handler();
            }
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    @\fclose($pipe);
                }
            }

            $status = \is_resource($process) ? @\proc_get_status($process) : [];
            $pid = (int)($status['pid'] ?? 0);
            if (!\is_resource($process)
                || $pid <= 0
                || ($status['running'] ?? false) !== true
            ) {
                if (\is_resource($process)) {
                    self::finishUnixMasterOwnedChild($process, $pid, true);
                }
                $failed++;
                $results[$key] = 0;
                $failure = \json_encode([
                    'key' => (string)$key,
                    'reason' => 'proc_open_or_pid_unavailable',
                ], \JSON_UNESCAPED_SLASHES);
                \error_log('[Processer] POSIX Master-owned launch failed '
                    . ($failure !== false ? $failure : '{}'));
                continue;
            }

            $started[] = ['process' => $process, 'pid' => $pid, 'key' => (string)$key];
            self::rememberUnixMasterOwnedChild($process, $pid, (string)$key);
            $results[$key] = $pid;
        }
        foreach ($commands as $key => $config) {
            unset($config);
            $results[$key] ??= 0;
        }

        $finishedAtNanoseconds = \hrtime(true);
        $timing = \json_encode([
            'mode' => 'master_owned_proc_open',
            'item_count' => \count($commands),
            'submitted_count' => \count($launchItems),
            'returned_count' => \count($started),
            'missing_count' => $failed,
            'submit_ms' => \round(
                \max(0, $finishedAtNanoseconds - $submitStartedAtNanoseconds) / 1_000_000,
                3,
            ),
            'total_ms' => \round(
                \max(0, $finishedAtNanoseconds - $startedAtNanoseconds) / 1_000_000,
                3,
            ),
        ], \JSON_UNESCAPED_SLASHES);
        \error_log('[Processer] batchCreateUnix timing ' . ($timing !== false ? $timing : '{}'));

        return $results;
    }

    /**
     * @param resource $process
     */
    private static function rememberUnixMasterOwnedChild($process, int $pid, string $key): void
    {
        self::registerUnixMasterOwnedChildShutdown();
        self::$unixMasterOwnedChildren[$pid] = [
            'process' => $process,
            'pid' => $pid,
            'key' => $key,
            'started_at' => \hrtime(true) / 1_000_000_000,
        ];
    }

    private static function registerUnixMasterOwnedChildShutdown(): void
    {
        if (self::$unixMasterOwnedChildShutdownRegistered) {
            return;
        }
        self::$unixMasterOwnedChildShutdownRegistered = true;
        \register_shutdown_function(static function (): void {
            // A Direct Worker without its owning Master must not keep accepting
            // public connections through an inherited listener.
            self::reapUnixMasterOwnedChildren(true);
        });
    }

    private static function reapUnixMasterOwnedChildren(bool $force = false): void
    {
        foreach (self::$unixMasterOwnedChildren as $pid => $child) {
            $process = $child['process'] ?? null;
            if (!\is_resource($process)) {
                unset(self::$unixMasterOwnedChildren[$pid]);
                continue;
            }
            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) === true && !$force) {
                continue;
            }
            if (self::finishUnixMasterOwnedChild($process, (int)$pid, $force)) {
                unset(self::$unixMasterOwnedChildren[$pid]);
            }
        }
    }

    /**
     * Close a Master-owned child resource without an unbounded proc_close().
     *
     * @param resource $process
     */
    private static function finishUnixMasterOwnedChild($process, int $pid, bool $terminate): bool
    {
        if (!\is_resource($process)) {
            return true;
        }

        $status = @\proc_get_status($process);
        $running = ($status['running'] ?? false) === true;
        if ($running && $terminate) {
            @\proc_terminate($process);
            $termDeadline = \hrtime(true) + 100_000_000;
            do {
                \Weline\Framework\Runtime\SchedulerSystem::usleep(5_000);
                $status = @\proc_get_status($process);
                $running = ($status['running'] ?? false) === true;
            } while ($running && \hrtime(true) < $termDeadline);

            if ($running && $pid > 0 && \function_exists('posix_kill')) {
                @\posix_kill($pid, \defined('SIGKILL') ? \SIGKILL : 9);
                $killDeadline = \hrtime(true) + 50_000_000;
                do {
                    \Weline\Framework\Runtime\SchedulerSystem::usleep(5_000);
                    $status = @\proc_get_status($process);
                    $running = ($status['running'] ?? false) === true;
                } while ($running && \hrtime(true) < $killDeadline);
            }
        }

        if ($running) {
            return false;
        }
        @\proc_close($process);

        return true;
    }

    /**
     * D-FW-28 批一：登记 detached/foreground spawn 的 proc 句柄（防僵尸）。
     *
     * 语义与 master-owned 注册表根本不同：这些子进程设计为**比启动器
     * 活得久**（如 nohup/长存 worker），因此收割路径**绝不 terminate、
     * 绝不阻塞等待**——只做非阻塞探测：已退出（含僵尸态）则 proc_close
     * 秒收（实测 ~0ms）；仍活则放弃本轮收割。三路径保证永久僵尸不可能：
     *   1. 子短命+父续跑 → 后续 create/批处理入口机会收割（reapReapableProcs）；
     *   2. 子短命+父将退 → shutdown sweep 收割；
     *   3. 子长命 → 父退出后 init 收养，收割责任随父子关系消亡转移。
     *
     * @param resource $process proc_open 资源
     */
    private static function registerReapableProc($process): void
    {
        if (!\is_resource($process)) {
            return;
        }
        $status = @\proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        if ($pid <= 0) {
            // 拿不到 pid 的句柄无从索引——立即尝试收割，收不掉也只能放弃。
            if (!($status['running'] ?? false)) {
                @\proc_close($process);
            }
            return;
        }
        self::$reapableProcs[$pid] = $process;

        if (self::$reapableProcsShutdownRegistered) {
            return;
        }
        self::$reapableProcsShutdownRegistered = true;
        \register_shutdown_function(static function (): void {
            self::reapReapableProcs();
        });
    }

    /**
     * 机会收割：非阻塞遍历注册表，只收割**已退出**的子进程。
     *
     * proc_close 对已死子进程瞬间返回（不占时间），对仍活子进程会阻塞——
     * 因此必须先 proc_get_status 探测，running 的直接跳过（绝不等）。
     * shutdown 阶段同一逻辑：detached 子进程设计比启动器活得久，
     * terminate 不在本卫士职责内。
     */
    private static function reapReapableProcs(): void
    {
        foreach (self::$reapableProcs as $pid => $process) {
            if (!\is_resource($process)) {
                unset(self::$reapableProcs[$pid]);
                continue;
            }
            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) === true) {
                continue;
            }
            @\proc_close($process);
            unset(self::$reapableProcs[$pid]);
        }
    }

    /**
     * @param array<string|int, array<string, mixed>> $commands
     */
    private static function hasInheritedDescriptors(array $commands): bool
    {
        foreach ($commands as $config) {
            if (self::normalizeUnixInheritedDescriptors($config['inheritDescriptors'] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string|int, array<string, mixed>> $commands
     * @return array<string, array<string|int, array<string, mixed>>>
     */
    private static function groupUnixCommandsByInheritedDescriptors(array $commands): array
    {
        $groups = [];
        foreach ($commands as $key => $config) {
            $descriptors = self::normalizeUnixInheritedDescriptors($config['inheritDescriptors'] ?? []);
            $signatureParts = [];
            foreach ($descriptors as $fd => $resource) {
                $signatureParts[] = $fd . ':' . \get_resource_id($resource);
            }
            $signature = $signatureParts === [] ? 'none' : \implode(',', $signatureParts);
            $signature .= '|master_owned=' . ((bool)($config['masterOwned'] ?? false) ? '1' : '0');
            $groups[$signature][$key] = $config;
        }

        return $groups;
    }

    /**
     * @return array<int, resource>
     */
    private static function normalizeUnixInheritedDescriptors(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }
        if (!\is_array($value)) {
            throw new \InvalidArgumentException('inheritDescriptors must be an fd => stream resource map.');
        }

        $normalized = [];
        foreach ($value as $fd => $resource) {
            $fd = (int)$fd;
            if ($fd < 3 || $fd > 255 || !\is_resource($resource)) {
                throw new \InvalidArgumentException(
                    'inheritDescriptors accepts only stream resources mapped to file descriptors 3..255.'
                );
            }
            $normalized[$fd] = $resource;
        }
        \ksort($normalized, \SORT_NUMERIC);

        return $normalized;
    }

    private static function resolveUnixBatchCreateResultTimeout(int $pendingCount): float
    {
        if ($pendingCount <= 0) {
            return 0.0;
        }

        $configured = (float) (Env::get('system.processer.unix_batch_create_result_timeout_sec', 0) ?? 0);
        if ($configured > 0.0) {
            return \max(0.1, \min(10.0, $configured));
        }

        // Fork/exec is normally far below 100ms, but a busy host can defer the
        // short-lived launcher for several scheduler quanta. This deadline is
        // only a failure bound: successful batches return immediately. Five
        // seconds prevents a heavily loaded POSIX host from killing the clean
        // exec launcher before it emits its PID; larger batches remain bounded.
        return \min(8.0, \max(5.0, 1.0 + ($pendingCount * 0.05)));
    }

    /**
     * @return list<int>|null
     */
    private static function listUnixOpenFileDescriptors(): ?array
    {
        foreach (['/proc/self/fd', '/dev/fd'] as $directory) {
            if (!\is_dir($directory)) {
                continue;
            }
            $entries = @\scandir($directory);
            if (!\is_array($entries)) {
                continue;
            }
            $fds = [];
            foreach ($entries as $entry) {
                if (\ctype_digit($entry) && (int) $entry > 2) {
                    $fds[(int) $entry] = (int) $entry;
                }
            }
            \sort($fds, \SORT_NUMERIC);

            return \array_values($fds);
        }

        return null;
    }

    /**
     * Parse only a managed PHP command. Shell operators outside quotes are
     * rejected because the optimized launcher never delegates to a shell.
     *
     * @return list<string>
     */
    private static function parseUnixManagedPhpArgv(string $command): array
    {
        $tokens = [];
        $token = '';
        $quote = '';
        $started = false;
        $length = \strlen($command);
        for ($index = 0; $index < $length; $index++) {
            $char = $command[$index];
            if ($quote !== '') {
                if ($char === $quote) {
                    $quote = '';
                } elseif ($char === '\\' && $quote === '"' && $index + 1 < $length) {
                    $token .= $command[++$index];
                } else {
                    $token .= $char;
                }
                $started = true;
                continue;
            }
            if ($char === "'" || $char === '"') {
                $quote = $char;
                $started = true;
                continue;
            }
            if ($char === '\\') {
                if (++$index >= $length) {
                    return [];
                }
                $token .= $command[$index];
                $started = true;
                continue;
            }
            if (\ctype_space($char)) {
                if ($started) {
                    $tokens[] = $token;
                    $token = '';
                    $started = false;
                }
                continue;
            }
            if (\str_contains("|&;<>()`\$\r\n", $char)) {
                return [];
            }
            $token .= $char;
            $started = true;
        }
        if ($quote !== '') {
            return [];
        }
        if ($started) {
            $tokens[] = $token;
        }
        if (\count($tokens) < 2) {
            return [];
        }
        $expectedPhp = \realpath(PHP_BINARY);
        $actualPhp = \realpath((string) $tokens[0]);
        if ($expectedPhp === false || $actualPhp === false || $expectedPhp !== $actualPhp) {
            return [];
        }

        return \array_values(\array_map('strval', $tokens));
    }

    private static function unixBatchLauncherTerminateAndReapCode(): string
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

    private static function unixBatchLauncherCode(): string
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
            self::unixBatchLauncherTerminateAndReapCode(),
            $code,
        );
    }

    /**
     * @return array<string, int>
     */
    private static function parseUnixBatchLauncherPidMap(string $output): array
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
     * @param resource $launcher
     */
    private static function finishUnixBatchLauncher($launcher, bool $closeProcess = true): void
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

    /**
     * Resolve and validate explicit child stdout/stderr destinations.
     *
     * @param array<string, mixed> $config
     * @return array{stdout: string, stderr: string}|null
     */
    private static function resolveExplicitProcessOutputLogs(
        array $config,
        bool $enableLog,
        bool $requireDistinct,
    ): ?array {
        if (!$enableLog) {
            return null;
        }

        $outputLog = \trim((string)($config['outputLogFile'] ?? ''));
        $stdoutLog = \trim((string)($config['stdoutLogFile'] ?? $outputLog));
        $stderrLog = \trim((string)($config['stderrLogFile'] ?? $outputLog));
        if ($outputLog === '' && $stdoutLog === '' && $stderrLog === '') {
            return null;
        }
        if ($stdoutLog === '' || $stderrLog === '') {
            throw new \RuntimeException('Explicit process stdout and stderr logs must both be configured.');
        }

        foreach (\array_values(\array_unique([$stdoutLog, $stderrLog])) as $logFile) {
            if (!self::prepareProcessLogFileForWrite($logFile)) {
                throw new \RuntimeException('Explicit process output log is unavailable.');
            }
        }

        if ($requireDistinct) {
            $stdoutIdentity = (string)(@\realpath($stdoutLog) ?: $stdoutLog);
            $stderrIdentity = (string)(@\realpath($stderrLog) ?: $stderrLog);
            $stdoutIdentity = \strtolower(\str_replace('\\', '/', $stdoutIdentity));
            $stderrIdentity = \strtolower(\str_replace('\\', '/', $stderrIdentity));
            if ($stdoutIdentity === $stderrIdentity) {
                throw new \RuntimeException(
                    'Windows isolated process output logs must use distinct stdout and stderr files.'
                );
            }
        }

        return ['stdout' => $stdoutLog, 'stderr' => $stderrLog];
    }

    /**
     * @param array<string, array{command: string, block?: bool, foreground?: bool, enableLog?: bool|null, childOwnsPid?: bool, isolateParentHandles?: bool, windowsArgv?: list<string>, cwd?: string}> $commands
     * @return array<string, int>|null
     */
    private static function batchCreateWindows(array $commands): ?array
    {
        $timingStartedAtNanoseconds = \hrtime(true);
        $timings = [];
        $phaseStartedAtNanoseconds = $timingStartedAtNanoseconds;
        self::reapWindowsMasterOwnedChildren();
        self::reapWindowsDetachedBatchHelpers();
        $timings['reap'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        $disabledFunctions = \array_map('trim', \explode(',', \ini_get('disable_functions') ?: ''));
        $procOpenAvailable = \function_exists('proc_open') && !\in_array('proc_open', $disabledFunctions, true);
        if (!$procOpenAvailable) {
            self::logWindowsBatchCreateUnavailable($commands, 'proc_open unavailable or disabled');
            return null;
        }

        $results = [];
        $batchLaunchItems = [];
        $requiresParentHandleIsolation = false;
        $phaseStartedAtNanoseconds = \hrtime(true);

        foreach ($commands as $key => $config) {
            $command = (string) ($config['command'] ?? '');
            if ($command === '') {
                $results[$key] = 0;
                continue;
            }

            $enableLog = $config['enableLog'] ?? null;
            if ($enableLog === null) {
                $enableLog = self::isLogEnabled();
            }

            $processInfo = self::ensureProcessName($command);
            $processCommand = $processInfo['command'];
            $block = (bool) ($config['block'] ?? false);
            $foreground = (bool) ($config['foreground'] ?? false);

            if (self::shouldTryManagedProcessReuse($block, $foreground)) {
                $existingPid = (int) self::getData($processCommand, 'pid');
                if ($existingPid > 0) {
                    $results[$key] = $existingPid;
                    continue;
                }
            }

            $explicitLogs = self::resolveExplicitProcessOutputLogs(
                $config,
                (bool)$enableLog,
                (bool)($config['isolateParentHandles'] ?? false),
            );
            $explicitLogFile = $explicitLogs['stdout'] ?? '';
            if ($enableLog && $explicitLogFile !== '') {
                if (!self::prepareProcessLogFileForWrite($explicitLogFile)) {
                    throw new \RuntimeException('Explicit process output log is unavailable.');
                }
                $stdoutLog = $explicitLogs['stdout'];
                $stderrLog = $explicitLogs['stderr'];
                @\file_put_contents(
                    $explicitLogFile,
                    PHP_EOL . '--- Process started at ' . \date('Y-m-d H:i:s') . ' ---' . PHP_EOL
                    . '[INFO] windows managed PHP process launch' . PHP_EOL,
                    \FILE_APPEND | \LOCK_EX,
                );
            } elseif ($enableLog) {
                $logFile = self::getLogFile($processCommand);
                $stdoutLog = $logFile . '.stdout.log';
                $stderrLog = $logFile . '.stderr.log';
                self::setOutput(
                    $processCommand,
                    PHP_EOL . '--- Process started at ' . \date('Y-m-d H:i:s') . ' ---' . PHP_EOL
                    . $processCommand . PHP_EOL
                    . "[INFO] batch stdout log: {$stdoutLog}" . PHP_EOL
                    . "[INFO] batch stderr log: {$stderrLog}" . PHP_EOL,
                    true
                );
            } else {
                $stdoutLog = '';
                $stderrLog = '';
            }

            $arguments = '';
            $argumentList = [];
            $configuredArgv = \is_array($config['windowsArgv'] ?? null)
                ? \array_values(\array_map('strval', $config['windowsArgv']))
                : [];
            $detachedPhpArgv = $configuredArgv !== []
                ? $configuredArgv
                : self::buildWindowsDetachedPhpArgvFromCommand($processCommand);
            if ($detachedPhpArgv !== []) {
                $phpBinary = (string) ($detachedPhpArgv[0] ?? PHP_BINARY);
                $argumentList = \array_values(\array_slice($detachedPhpArgv, 1));
                $arguments = \implode(' ', $argumentList);
            } else {
                [$phpBinary, $arguments] = self::splitPhpCommandForStartProcess($processCommand);
                $argumentList = self::tokenizeCommandLineArguments($arguments);
            }
            $processName = self::extractCommandLineArg($processCommand, 'name');
            $item = [
                'key' => (string) $key,
                'command' => $processCommand,
                'php' => $phpBinary,
                'arguments' => $arguments,
                'argument_list' => $argumentList,
                'exact_argv' => $configuredArgv !== [],
                'process_name' => $processName,
                'cwd' => (string)($config['cwd'] ?? BP),
                'enable_log' => $enableLog,
                'stdout_log' => $stdoutLog,
                'stderr_log' => $stderrLog,
                'block' => $block,
                'foreground' => $foreground,
                'child_owns_pid' => (bool) ($config['childOwnsPid'] ?? false),
                'isolate_parent_handles' => (bool) ($config['isolateParentHandles'] ?? false),
            ];

            $requiresParentHandleIsolation = $requiresParentHandleIsolation || $item['isolate_parent_handles'];
            $batchLaunchItems[] = $item;
        }

        if ($batchLaunchItems === []) {
            return $results;
        }

        $timings['prepare'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        $masterOwnedResults = $requiresParentHandleIsolation
            ? null
            : self::batchCreateWindowsMasterOwned(
                $batchLaunchItems,
                $results,
                $timingStartedAtNanoseconds,
                $timings,
            );
        if ($masterOwnedResults !== null) {
            return $masterOwnedResults;
        }

        if ($requiresParentHandleIsolation) {
            return self::batchCreateWindowsDetachedHelpers(
                $batchLaunchItems,
                $results,
                $timingStartedAtNanoseconds,
                $timings,
                self::resolveWindowsBatchCreateHelperParallelism(
                    \count($batchLaunchItems),
                    true,
                )
            );
        }

        $waitForResults = \defined('WELINE_BATCH_CREATE_WAIT_RESULTS') && WELINE_BATCH_CREATE_WAIT_RESULTS;
        if (!$waitForResults) {
            return self::batchCreateWindowsDetachedHelpers(
                $batchLaunchItems,
                $results,
                $timingStartedAtNanoseconds,
                $timings,
                self::resolveWindowsBatchCreateHelperParallelism(
                    \count($batchLaunchItems),
                    false,
                )
            );
        }

        $phaseStartedAtNanoseconds = \hrtime(true);
        $resultPath = \tempnam(\sys_get_temp_dir(), 'weline-batch-result-');
        $errorPath = \tempnam(\sys_get_temp_dir(), 'weline-batch-error-');
        if ($resultPath === false || $resultPath === '' || $errorPath === false || $errorPath === '') {
            self::logWindowsBatchCreateUnavailable($batchLaunchItems, 'temp file allocation failed');
            return null;
        }
        $scriptPath = self::writeWindowsBatchCreateScript($batchLaunchItems, $resultPath, $errorPath);
        if ($scriptPath === null) {
            self::logWindowsBatchCreateUnavailable($batchLaunchItems, 'PowerShell script write failed');
            @\unlink($resultPath);
            @\unlink($errorPath);
            return null;
        }

        $lastError = null;
        \set_error_handler(static function ($type, $msg) use (&$lastError): bool {
            $lastError = $msg;

            return true;
        });
        try {
            $psProcess = @\proc_open(
                self::buildWindowsPowerShellProcOpenCommand($scriptPath),
                [
                    0 => ['pipe', 'r'],
                    // Do not use the Windows NUL pseudo-file here: PHP on
                    // UNC/Parallels shared folders can resolve it relative to
                    // the current path and fail proc_open(NUL). The helper
                    // writes diagnostics to $errorPath/resultPath, so stdout is
                    // only a short PowerShell side channel and can be closed.
                    1 => ['pipe', 'w'],
                    2 => ['file', $errorPath, 'a'],
                ],
                $psPipes,
                self::resolveWindowsHelperWorkingDirectory(),
                null,
                ['bypass_shell' => true]
            );
        } finally {
            \restore_error_handler();
        }
        $timings['submit'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        if (\is_resource($psProcess) && isset($psPipes[0])) {
            @\fclose($psPipes[0]);
        }
        if (\is_resource($psProcess) && isset($psPipes[1])) {
            @\fclose($psPipes[1]);
        }

        if (!\is_resource($psProcess)) {
            self::logWindowsBatchCreateUnavailable(
                $batchLaunchItems,
                'proc_open PowerShell helper failed' . ($lastError !== null ? ': ' . $lastError : '')
            );
            @\unlink($scriptPath);
            @\unlink($resultPath);
            @\unlink($errorPath);
            return null;
        }

        $phaseStartedAtNanoseconds = \hrtime(true);
        self::waitForWindowsBatchCreateHelper($psProcess, $resultPath, \count($batchLaunchItems));
        $output = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents($resultPath) ?: ''));
        $stderr = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents($errorPath) ?: ''));
        @\unlink($scriptPath);
        @\unlink($resultPath);
        @\unlink($errorPath);
        $timings['result'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        $phaseStartedAtNanoseconds = \hrtime(true);
        $diagnostic = \trim(\implode(' | ', \array_filter([$output, $stderr], static fn (string $text): bool => $text !== '')));
        $pidMap = self::parseWindowsBatchCreatePidMap($output);
        $pidResolutionItems = self::collectLaunchItemsNeedingPidResolution($batchLaunchItems, $pidMap, true);
        $resolvedPidMap = self::waitForManagedProcessLaunchBatch($pidResolutionItems, 5.0);

        foreach ($batchLaunchItems as $item) {
            $key = (string) $item['key'];
            $pid = (int) ($pidMap[$key] ?? $resolvedPidMap[$key] ?? 0);
            if ($pid <= 0 && !empty($item['enable_log']) && $diagnostic !== '') {
                self::setOutput($item['command'], "[ERROR] batchCreate(raw output) {$diagnostic}" . PHP_EOL, true);
            }
            $results[$key] = self::recordWindowsBatchCreatePid($item, $pid);
        }
        $timings['pid_record'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        foreach ($commands as $key => $config) {
            unset($config);
            if (!\array_key_exists($key, $results)) {
                $results[$key] = 0;
            }
        }

        self::logWindowsBatchCreateTiming(
            'wait',
            $timingStartedAtNanoseconds,
            $timings,
            1,
            \count($batchLaunchItems)
        );

        return $results;
    }

    /**
     * Start a complete non-blocking child-owned batch directly from Master.
     *
     * On Windows, proc_open with an argv array and bypass_shell returns the
     * real PHP PID immediately. WLS already requires children to publish their
     * authoritative identity over IPC, so adding PowerShell and Start-Process
     * only delays process creation and weakens ownership. This branch is
     * intentionally all-or-nothing: a partial direct batch is terminated and
     * startup fails instead of silently mixing process topologies.
     *
     * @param array<int, array{key: string, command: string, php: string, arguments: string, argument_list?: list<string>, exact_argv?: bool, process_name: string, cwd: string, enable_log: bool, stdout_log: string, stderr_log: string, block: bool, foreground: bool, child_owns_pid: bool}> $launchItems
     * @param array<string, int> $results
     * @param array<string, float> $timings
     * @return array<string, int>|null
     */
    private static function batchCreateWindowsMasterOwned(
        array $launchItems,
        array $results,
        int|float $timingStartedAtNanoseconds,
        array $timings,
    ): ?array {
        if ($launchItems === []) {
            return $results;
        }

        foreach ($launchItems as $item) {
            $arguments = $item['argument_list'] ?? null;
            if (!(bool)($item['child_owns_pid'] ?? false)
                || (bool)($item['isolate_parent_handles'] ?? false)
                || (bool)($item['block'] ?? false)
                || (bool)($item['foreground'] ?? false)
                || !(bool)($item['exact_argv'] ?? false)
                || \trim((string)($item['php'] ?? '')) === ''
                || !\is_array($arguments)
            ) {
                return null;
            }

            $expectedPhp = \realpath(PHP_BINARY) ?: PHP_BINARY;
            $actualPhp = \realpath((string)$item['php']) ?: (string)$item['php'];
            if (\strcasecmp($expectedPhp, $actualPhp) !== 0) {
                return null;
            }
            $requestedCwd = (string)($item['cwd'] ?? BP);
            $childCwd = self::resolveWindowsBatchChildWorkingDirectory($requestedCwd);
            if ($childCwd === '' || !\is_dir($childCwd)) {
                throw new \RuntimeException('Windows Master-owned process cwd is unavailable: ' . $childCwd);
            }
            foreach (['stdout_log', 'stderr_log'] as $logField) {
                $logPath = (string)($item[$logField] ?? '');
                if ((bool)($item['enable_log'] ?? false)
                    && ($logPath === '' || !\is_dir(\dirname($logPath)))
                ) {
                    throw new \RuntimeException(
                        'Windows Master-owned process log directory is unavailable for ' . (string)($item['key'] ?? '')
                    );
                }
            }
        }

        $phaseStartedAtNanoseconds = \hrtime(true);
        $started = [];
        foreach ($launchItems as $item) {
            $key = (string)($item['key'] ?? '');
            $phpBinary = (string)($item['php'] ?? '');
            $arguments = \array_values(\array_map(
                static fn (mixed $argument): string => (string)$argument,
                $item['argument_list'] ?? [],
            ));
            $argv = [$phpBinary, ...$arguments];
            $requestedCwd = (string)($item['cwd'] ?? BP);
            $childCwd = self::resolveWindowsBatchChildWorkingDirectory($requestedCwd);
            // Plain "NUL" breaks under UNC/Parallels shares (proc_open resolves it
            // relative to cwd). Device-namespace \\.\NUL stays absolute.
            $nullDevice = self::resolveNullDevice();
            $stdoutPath = (bool)($item['enable_log'] ?? false)
                ? (string)($item['stdout_log'] ?? '')
                : $nullDevice;
            $stderrPath = (bool)($item['enable_log'] ?? false)
                ? (string)($item['stderr_log'] ?? '')
                : $nullDevice;
            if ($stdoutPath === '') {
                $stdoutPath = $nullDevice;
            }
            if ($stderrPath === '') {
                $stderrPath = $nullDevice;
            }

            $environment = null;
            if ($childCwd !== $requestedCwd) {
                $inheritedEnvironment = \getenv();
                if (\is_array($inheritedEnvironment)) {
                    $inheritedEnvironment['WELINE_START_PROCESS_CWD'] = $requestedCwd;
                    $environment = $inheritedEnvironment;
                }
            }

            $lastError = null;
            \set_error_handler(static function ($type, $message) use (&$lastError): bool {
                $lastError = (string)$message;
                return true;
            });
            try {
                $process = @\proc_open(
                    $argv,
                    [
                        0 => ['file', $nullDevice, 'r'],
                        1 => ['file', $stdoutPath, 'ab'],
                        2 => ['file', $stderrPath, 'ab'],
                    ],
                    $pipes,
                    $childCwd,
                    $environment,
                    ['bypass_shell' => true, 'suppress_errors' => true],
                );
            } finally {
                \restore_error_handler();
            }

            $status = \is_resource($process) ? @\proc_get_status($process) : [];
            $pid = (int)($status['pid'] ?? 0);
            if (!\is_resource($process) || $pid <= 0) {
                if (\is_resource($process)) {
                    @\proc_terminate($process);
                }
                self::terminateWindowsMasterOwnedBatch($started);
                throw new \RuntimeException(
                    'Windows Master-owned process launch failed for ' . $key
                    . ($lastError !== null && $lastError !== '' ? ': ' . $lastError : '')
                );
            }

            $started[] = ['process' => $process, 'pid' => $pid, 'key' => $key];
            self::rememberWindowsMasterOwnedChild($process, $pid, $key);
            $results[$key] = $pid;
        }

        $timings['submit'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);
        $phaseStartedAtNanoseconds = \hrtime(true);
        try {
            $results = self::resolveWindowsMasterOwnedEmulatedBatchPids(
                $launchItems,
                $results,
            );
        } catch (\Throwable $throwable) {
            self::terminateWindowsMasterOwnedBatch($started);
            throw $throwable;
        }
        $timings['result'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        $phaseStartedAtNanoseconds = \hrtime(true);
        foreach ($launchItems as $item) {
            $key = (string)($item['key'] ?? '');
            $results[$key] = self::recordWindowsBatchCreatePid(
                $item,
                (int)($results[$key] ?? 0),
            );
        }
        $timings['pid_record'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);
        self::logWindowsBatchCreateTiming(
            'master_owned_proc_open',
            $timingStartedAtNanoseconds,
            $timings,
            0,
            \count($launchItems),
        );

        return $results;
    }

    /**
     * Rebind x64-on-ARM64 proc_open transition PIDs to their durable leaves.
     *
     * Native Windows keeps the proc_open PID. Under the emulated profile, the
     * original PID is only a topology root: every committed child must be the
     * unique exact argv/slot/lease leaf below that root before the credential
     * store is allowed to capture its process-birth identity.
     *
     * @param array<int,array<string,mixed>> $launchItems
     * @param array<string,int> $launcherPidMap
     * @param null|\Closure(array<int,array<string,mixed>>,float,bool):array<string,int> $resolver
     * @param null|\Closure(int):bool $pidIsRunning
     * @return array<string,int>
     */
    private static function resolveWindowsMasterOwnedEmulatedBatchPids(
        array $launchItems,
        array $launcherPidMap,
        ?bool $emulatedRuntimeProfile = null,
        ?\Closure $resolver = null,
        ?\Closure $pidIsRunning = null,
    ): array {
        $emulatedRuntimeProfile ??= self::windowsBatchEmulatedRuntimeProfileActive();
        if (!$emulatedRuntimeProfile) {
            return $launcherPidMap;
        }

        $topologyRootPidMap = [];
        foreach ($launchItems as $item) {
            $key = \trim((string)($item['key'] ?? ''));
            $launcherPid = (int)($launcherPidMap[$key] ?? 0);
            if ($key === '' || $launcherPid <= 0) {
                throw new \RuntimeException(
                    'Windows emulated Master-owned child has no observable transition PID.'
                );
            }
            $topologyRootPidMap[$key] = $launcherPid;
        }

        $pending = self::collectLaunchItemsNeedingPidResolution(
            $launchItems,
            $launcherPidMap,
            false,
            true,
            $topologyRootPidMap,
        );
        if (\count($pending) !== \count($launchItems)) {
            throw new \RuntimeException(
                'Windows emulated Master-owned child identity is not exact enough for PID rebinding.'
            );
        }

        $timeout = \max(
            self::resolveWindowsBatchCreateNonBlockingPidResolutionTimeout(
                \count($pending),
                true,
                true,
            ),
            self::resolveWindowsBatchCreateChildOwnedPidResolutionTimeout($pending),
        );
        $resolvedPidMap = $resolver !== null
            ? $resolver($pending, $timeout, true)
            : self::waitForManagedProcessLaunchBatch($pending, $timeout, true);
        $pidIsRunning ??= static fn (int $pid): bool => self::isRunningByPid($pid);

        $finalPidMap = $launcherPidMap;
        foreach ($launchItems as $item) {
            $key = (string)($item['key'] ?? '');
            $resolvedPid = (int)($resolvedPidMap[$key] ?? 0);
            $launcherPid = (int)($launcherPidMap[$key] ?? 0);
            if ($resolvedPid > 0 && $pidIsRunning($resolvedPid)) {
                $finalPidMap[$key] = $resolvedPid;
                continue;
            }
            if ($launcherPid > 0 && $pidIsRunning($launcherPid)) {
                $finalPidMap[$key] = $launcherPid;
                continue;
            }
            throw new \RuntimeException(
                'Windows emulated Master-owned child did not publish one durable process identity: ' . $key
            );
        }

        return $finalPidMap;
    }

    /**
     * @param resource $process
     */
    private static function rememberWindowsMasterOwnedChild($process, int $pid, string $key): void
    {
        self::registerWindowsMasterOwnedChildShutdown();
        self::$windowsMasterOwnedChildren[$pid] = [
            'process' => $process,
            'pid' => $pid,
            'key' => $key,
            'started_at' => \hrtime(true) / 1_000_000_000,
        ];
    }

    private static function registerWindowsMasterOwnedChildShutdown(): void
    {
        if (self::$windowsMasterOwnedChildShutdownRegistered) {
            return;
        }
        self::$windowsMasterOwnedChildShutdownRegistered = true;
        \register_shutdown_function(static function (): void {
            // Normal WLS shutdown/reload owns drain and termination through
            // authenticated IPC. A generic PHP shutdown hook must not kill a
            // live generation merely because the Master is rotating.
            self::reapWindowsMasterOwnedChildren(false);
        });
    }

    private static function reapWindowsMasterOwnedChildren(bool $force = false): void
    {
        foreach (self::$windowsMasterOwnedChildren as $index => $child) {
            $process = $child['process'] ?? null;
            if (!\is_resource($process)) {
                unset(self::$windowsMasterOwnedChildren[$index]);
                continue;
            }
            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) === true) {
                if ($force) {
                    @\proc_terminate($process);
                } else {
                    continue;
                }
            }
            unset(self::$windowsMasterOwnedChildren[$index]);
        }
        if (self::$windowsMasterOwnedChildren !== []) {
            self::$windowsMasterOwnedChildren = \array_values(self::$windowsMasterOwnedChildren);
        }
    }

    /**
     * @param array<int, array{process: resource, pid: int, key: string}> $started
     */
    private static function terminateWindowsMasterOwnedBatch(array $started): void
    {
        foreach ($started as $child) {
            $process = $child['process'] ?? null;
            if (\is_resource($process)) {
                @\proc_terminate($process);
            }
            $pid = (int)($child['pid'] ?? 0);
            if ($pid > 0) {
                unset(self::$windowsMasterOwnedChildren[$pid]);
            }
        }
    }

    /**
     * Start a bounded number of PowerShell helpers in the default non-blocking Windows path.
     *
     * A single helper that calls Start-Process repeatedly can serialize several
     * seconds of Windows console startup overhead per child. A fixed launcher
     * pool overlaps that overhead without spawning one PowerShell process per
     * child. WLS children can then register through IPC without holding the
     * master in batchCreate().
     *
     * @param array<int, array{key: string, command: string, php: string, arguments: string, argument_list?: list<string>, process_name: string, cwd: string, enable_log: bool, stdout_log: string, stderr_log: string, block: bool, foreground: bool, child_owns_pid: bool}> $batchLaunchItems
     * @param array<string, int> $results
     * @param array<string, float> $timings
     * @return array<string, int>
     */
    private static function batchCreateWindowsDetachedHelpers(
        array $batchLaunchItems,
        array $results,
        int|float|null $timingStartedAtNanoseconds = null,
        array $timings = [],
        ?int $parallelism = null
    ): array {
        $timingStartedAtNanoseconds ??= \hrtime(true);
        $itemCount = \count($batchLaunchItems);
        $batchRequiresHandleIsolation = false;
        foreach ($batchLaunchItems as $item) {
            $batchRequiresHandleIsolation = $batchRequiresHandleIsolation
                || (bool)($item['isolate_parent_handles'] ?? false);
        }
        $emulatedRuntimeProfile = self::windowsBatchEmulatedRuntimeProfileActive();
        $resultBudgetSeconds = self::resolveWindowsBatchCreateNonBlockingResultRowTimeout(
            $itemCount,
            $batchRequiresHandleIsolation,
            $emulatedRuntimeProfile,
        );
        $parallelism ??= self::resolveWindowsBatchCreateHelperParallelism($itemCount);
        $parallelism = \min(\max(1, $itemCount), \max(1, \min(8, $parallelism)));
        $groups = \array_fill(0, $parallelism, []);

        foreach ($batchLaunchItems as $index => $item) {
            $key = (string) ($item['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $groups[$index % $parallelism][] = $item;
            $results[$key] = 0;
        }

        $phaseStartedAtNanoseconds = \hrtime(true);
        $helpers = [];
        foreach ($groups as $launchItems) {
            if ($launchItems === []) {
                continue;
            }

            $attempt = self::openWindowsDetachedBatchHelper($launchItems);
            if (\is_array($attempt['helper'])) {
                $helpers[] = $attempt['helper'];
                continue;
            }

            \error_log(
                '[Processer] batchCreateWindows lane fallback items=' . \count($launchItems)
                . ' reason=' . $attempt['reason']
            );
            $fallbackDeadlineNanoseconds = self::monotonicDeadlineFrom(
                \hrtime(true),
                self::resolveWindowsBatchCreateLaneFallbackBudget(\count($launchItems)),
            );
            $fallbackLimit = \min(8, \count($launchItems));
            foreach ($launchItems as $index => $item) {
                if ($index >= $fallbackLimit || \hrtime(true) >= $fallbackDeadlineNanoseconds) {
                    self::logWindowsBatchCreateUnavailable(
                        [$item],
                        'per-item lane fallback budget exhausted after: ' . $attempt['reason']
                    );
                    continue;
                }

                $itemAttempt = self::openWindowsDetachedBatchHelper([$item]);
                if (\is_array($itemAttempt['helper'])) {
                    $helpers[] = $itemAttempt['helper'];
                    continue;
                }

                self::logWindowsBatchCreateUnavailable(
                    [$item],
                    'per-item lane fallback failed: ' . $itemAttempt['reason']
                );
            }
        }
        $timings['submit'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);


        $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), $resultBudgetSeconds);

        $phaseStartedAtNanoseconds = \hrtime(true);
        $pidMap = [];
        if ($helpers !== []) {
            do {
                $pendingHelpers = 0;
                foreach ($helpers as $helper) {
                    $output = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents((string) $helper['result_path']) ?: ''));
                    $pidMap += self::parseWindowsBatchCreatePidMap($output);

                    $allRowsReady = true;
                    foreach ($helper['launch_items'] as $item) {
                        if ((int) ($pidMap[(string) ($item['key'] ?? '')] ?? 0) <= 0) {
                            $allRowsReady = false;
                            break;
                        }
                    }
                    if ($allRowsReady) {
                        continue;
                    }

                    $process = $helper['process'] ?? null;
                    $status = \is_resource($process) ? @\proc_get_status($process) : [];
                    if ((bool)($helper['isolate_parent_handles'] ?? false)
                        || ($status['running'] ?? false) === true
                    ) {
                        $pendingHelpers++;
                    }
                }

                if ($pendingHelpers <= 0 || \hrtime(true) >= $deadlineNanoseconds) {
                    break;
                }

                \Weline\Framework\Runtime\SchedulerSystem::usleep(20_000);
            } while (true);

            foreach ($helpers as $helper) {
                $output = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents((string) $helper['result_path']) ?: ''));
                $pidMap += self::parseWindowsBatchCreatePidMap($output);
            }
        }
        $timings['result'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        $phaseStartedAtNanoseconds = \hrtime(true);
        $topologyRootPidMap = self::windowsBatchTopologyRootPidMap($helpers);
        $pidResolutionItems = self::collectLaunchItemsNeedingPidResolution(
            $batchLaunchItems,
            $pidMap,
            false,
            $batchRequiresHandleIsolation && $emulatedRuntimeProfile,
            $topologyRootPidMap,
        );
        $pidResolutionTimeout = \max(
            self::resolveWindowsBatchCreateNonBlockingPidResolutionTimeout(
                \count($pidResolutionItems),
                $batchRequiresHandleIsolation,
                $emulatedRuntimeProfile,
            ),
            self::resolveWindowsBatchCreateChildOwnedPidResolutionTimeout($pidResolutionItems),
        );
        // Result-row waiting and managed-process adoption are two different
        // recovery paths. On Windows/UNC, PowerShell may start children and then
        // fail to flush result rows before the row deadline; still give the
        // process-name/launch-id registry path its own short budget so WLS does
        // not report live dispatcher/workers as pid=0.
        $resolvedPidMap = $pidResolutionTimeout > 0.0
            ? self::waitForManagedProcessLaunchBatch(
                $pidResolutionItems,
                $pidResolutionTimeout,
                $batchRequiresHandleIsolation && $emulatedRuntimeProfile,
            )
            : [];

        foreach ($helpers as $helper) {
            $stderr = \trim(self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents((string) $helper['error_path']) ?: '')));
            $rememberLaunchItems = [];
            foreach ($helper['launch_items'] as $item) {
                $key = (string) ($item['key'] ?? '');
                $pid = self::selectWindowsBatchCreatePid(
                    $item,
                    (int)($pidMap[$key] ?? 0),
                    (int)($resolvedPidMap[$key] ?? 0),
                );
                $results[$key] = self::recordWindowsBatchCreatePid($item, $pid);
                $item['launcher_pid_recorded'] = !(bool) ($item['child_owns_pid'] ?? false)
                    && (int) $results[$key] > 0;
                $rememberLaunchItems[] = $item;
                if ($pid <= 0 && !empty($item['enable_log'])) {
                    if ($stderr !== '') {
                        self::setOutput($item['command'], '[ERROR] batchCreate(raw output) ' . $stderr . PHP_EOL, true);
                    } else {
                        $argv0 = '';
                        if (\is_array($item['argument_list'] ?? null) && isset($item['argument_list'][0])) {
                            $argv0 = (string) $item['argument_list'][0];
                        }
                        $diagnostic = $argv0 !== ''
                            ? ' argv0=' . $argv0 . ' cwd=' . (string) ($item['cwd'] ?? '')
                            : '';
                        self::setOutput(
                            $item['command'],
                            '[WARN] batchCreate helper returned no PID within the startup deadline; child IPC registration may still recover it.' . $diagnostic . PHP_EOL,
                            true
                        );
                    }
                }
            }

            $process = $helper['process'] ?? null;
            if (\is_resource($process)) {
                self::rememberWindowsDetachedBatchHelper(
                    $process,
                    (string) ($helper['script_path'] ?? ''),
                    (string) ($helper['result_path'] ?? ''),
                    (string) ($helper['error_path'] ?? ''),
                    (string) ($helper['stdout_path'] ?? ''),
                    $rememberLaunchItems,
                    (bool)($helper['isolate_parent_handles'] ?? false),
                    (string)($helper['isolated_batch_id'] ?? ''),
                    (int)($helper['isolated_broker_pid'] ?? 0),
                    (string)($helper['isolated_submission_state'] ?? 'not_required'),
                    (string)($helper['submitter_script_path'] ?? '')
                );
            }
        }

        foreach ($batchLaunchItems as $item) {
            $key = (string) ($item['key'] ?? '');
            if ($key !== '' && !\array_key_exists($key, $results)) {
                $results[$key] = 0;
            }
        }
        $timings['pid_record'] = self::monotonicElapsedSeconds($phaseStartedAtNanoseconds);

        self::logWindowsBatchCreateTiming(
            'parallel_helpers',
            $timingStartedAtNanoseconds,
            $timings,
            \count($helpers),
            $itemCount
        );

        return $results;
    }

    /**
     * @param array<int, array<string, mixed>> $launchItems
     * @return array{helper: array{process: resource, script_path: string, result_path: string, error_path: string, launch_items: array<int, array<string, mixed>>, isolate_parent_handles?: bool, isolated_batch_id?: string, isolated_broker_pid?: int}|null, reason: string}
     */
    private static function openWindowsDetachedBatchHelper(array $launchItems): array
    {
        $isolateParentHandles = false;
        foreach ($launchItems as $item) {
            $isolateParentHandles = $isolateParentHandles
                || (bool)($item['isolate_parent_handles'] ?? false);
        }

        $isolatedBatchId = '';
        $submissionPath = '';
        if ($isolateParentHandles) {
            try {
                $isolatedBatchId = \bin2hex(\random_bytes(16));
            } catch (\Throwable $exception) {
                return ['helper' => null, 'reason' => 'isolated batch id allocation failed: ' . $exception->getMessage()];
            }
            $submissionPath = (string)(\tempnam(\sys_get_temp_dir(), 'weline-batch-submit-') ?: '');
        }

        $resultPath = \tempnam(\sys_get_temp_dir(), 'weline-batch-result-');
        $errorPath = \tempnam(\sys_get_temp_dir(), 'weline-batch-error-');
        $stdoutPath = \tempnam(\sys_get_temp_dir(), 'weline-batch-stdout-');
        if (($isolateParentHandles && $submissionPath === '')
            || $resultPath === false
            || $resultPath === ''
            || $errorPath === false
            || $errorPath === ''
            || $stdoutPath === false
            || $stdoutPath === ''
        ) {
            if (\is_string($resultPath) && $resultPath !== '') {
                @\unlink($resultPath);
            }
            if (\is_string($errorPath) && $errorPath !== '') {
                @\unlink($errorPath);
            }
            if (\is_string($stdoutPath) && $stdoutPath !== '') {
                @\unlink($stdoutPath);
            }
            if ($submissionPath !== '') {
                @\unlink($submissionPath);
            }

            return ['helper' => null, 'reason' => 'temp file allocation failed'];
        }

        $scriptPath = self::writeWindowsBatchCreateScript(
            $launchItems,
            $resultPath,
            $errorPath,
            $isolateParentHandles,
            $isolatedBatchId,
            $submissionPath
        );
        if ($scriptPath === null) {
            @\unlink($resultPath);
            @\unlink($errorPath);
            @\unlink($stdoutPath);
            if ($submissionPath !== '') {
                @\unlink($submissionPath);
            }

            return ['helper' => null, 'reason' => 'PowerShell script write failed'];
        }

        $submitterScriptPath = '';
        $helperCommand = self::buildWindowsPowerShellProcOpenCommand($scriptPath);
        $helperLabel = 'PowerShell';
        if ($isolateParentHandles) {
            $workingDirectory = self::resolveWindowsHelperWorkingDirectory();
            if ($workingDirectory === null) {
                @\unlink($scriptPath);
                @\unlink($resultPath);
                @\unlink($errorPath);
                @\unlink($stdoutPath);
                @\unlink($submissionPath);

                return ['helper' => null, 'reason' => 'isolated helper working directory unavailable'];
            }
            $submitterScriptPath = (string)(self::writeWindowsWmiBatchSubmitterScript(
                $scriptPath,
                $isolatedBatchId,
                $submissionPath,
                $workingDirectory,
            ) ?? '');
            if ($submitterScriptPath === '') {
                @\unlink($scriptPath);
                @\unlink($resultPath);
                @\unlink($errorPath);
                @\unlink($stdoutPath);
                @\unlink($submissionPath);

                return ['helper' => null, 'reason' => 'WMI submitter script write failed'];
            }
            $helperCommand = self::buildWindowsCscriptProcOpenCommand($submitterScriptPath);
            $helperLabel = 'cscript WMI submitter';
        }

        $lastError = null;
        \set_error_handler(static function ($type, $msg) use (&$lastError): bool {
            $lastError = $msg;

            return true;
        });
        try {
            $psProcess = @\proc_open(
                $helperCommand,
                [
                    0 => ['pipe', 'r'],
                    // PowerShell can emit progress/CLIXML on startup. NUL is
                    // unreliable from UNC shared-folder working directories and
                    // a closed pipe can abort the helper before PID rows are
                    // written, so stdout goes to a bounded temp file instead.
                    1 => ['file', $stdoutPath, 'w'],
                    2 => ['file', $errorPath, 'a'],
                ],
                $psPipes,
                self::resolveWindowsHelperWorkingDirectory(),
                null,
                ['bypass_shell' => true]
            );
        } finally {
            \restore_error_handler();
        }

        if (\is_resource($psProcess) && isset($psPipes[0])) {
            @\fclose($psPipes[0]);
        }

        if (!\is_resource($psProcess)) {
            @\unlink($scriptPath);
            @\unlink($resultPath);
            @\unlink($errorPath);
            @\unlink($stdoutPath);
            if ($submitterScriptPath !== '') {
                @\unlink($submitterScriptPath);
            }
            if ($submissionPath !== '') {
                @\unlink($submissionPath);
            }

            return [
                'helper' => null,
                'reason' => 'proc_open ' . $helperLabel . ' failed'
                    . ($lastError !== null ? ': ' . $lastError : ''),
            ];
        }

        $isolatedBrokerPid = 0;
        $isolatedSubmissionState = 'not_required';
        if ($isolateParentHandles) {
            $submission = self::waitForWindowsIsolatedBatchSubmission(
                $psProcess,
                $submissionPath,
                $stdoutPath,
                $isolatedBatchId,
                $scriptPath,
                2.0
            );
            $status = @\proc_get_status($psProcess);
            self::finishWindowsDetachedHelperProcess($psProcess, $status);
            if ($submitterScriptPath !== '' && @\unlink($submitterScriptPath)) {
                $submitterScriptPath = '';
            }

            // Re-read both durable channels after the submitter is closed, then
            // converge by unique batch identity before classifying ambiguity.
            $afterClose = self::inspectWindowsIsolatedBatchSubmission(
                [$submissionPath, $stdoutPath],
                $isolatedBatchId
            );
            if ($afterClose['state'] === 'committed'
                || ($submission['state'] !== 'committed' && $afterClose['state'] === 'negative_ack')
            ) {
                $submission = $afterClose;
            }
            if (self::windowsIsolatedBatchSubmissionNeedsBrokerLookup($submission)) {
                $resolvedBrokerPid = self::findWindowsIsolatedBatchBrokerPid($isolatedBatchId, $scriptPath);
                if ($resolvedBrokerPid > 0) {
                    $submission = ['state' => 'committed', 'broker_pid' => $resolvedBrokerPid];
                }
            }

            $isolatedSubmissionState = (string)($submission['state'] ?? 'ambiguous');
            $isolatedBrokerPid = (int)($submission['broker_pid'] ?? 0);
            @\unlink($submissionPath);

            if ($isolatedSubmissionState !== 'committed') {
                $isolatedSubmissionState = 'ambiguous';
            }
        }

        return [
            'helper' => [
                'process' => $psProcess,
                'script_path' => $scriptPath,
                'result_path' => $resultPath,
                'error_path' => $errorPath,
                'stdout_path' => $stdoutPath,
                'launch_items' => $launchItems,
                'isolate_parent_handles' => $isolateParentHandles,
                'isolated_batch_id' => $isolatedBatchId,
                'isolated_broker_pid' => $isolatedBrokerPid,
                'isolated_submission_state' => $isolatedSubmissionState,
                'submitter_script_path' => $submitterScriptPath,
            ],
            'reason' => '',
        ];
    }

    /** @param array{state?:string,broker_pid?:int} $submission */
    private static function windowsIsolatedBatchSubmissionNeedsBrokerLookup(array $submission): bool
    {
        return !\hash_equals('committed', (string)($submission['state'] ?? ''))
            || (int)($submission['broker_pid'] ?? 0) <= 0;
    }

    /**
     * Bind every launch item to the exact isolated broker whose durable
     * submission acknowledgement committed that helper. The short-lived
     * Start-Process PID remains discovery evidence; the committed broker is
     * the stable topology authority on Windows ARM64 x64 emulation.
     *
     * @param array<int, array<string,mixed>> $helpers
     * @return array<string,int>
     */
    private static function windowsBatchTopologyRootPidMap(array $helpers): array
    {
        $roots = [];
        foreach ($helpers as $helper) {
            if (!\hash_equals(
                'committed',
                (string)($helper['isolated_submission_state'] ?? ''),
            )) {
                continue;
            }
            $brokerPid = (int)($helper['isolated_broker_pid'] ?? 0);
            if ($brokerPid <= 0) {
                continue;
            }
            foreach ((array)($helper['launch_items'] ?? []) as $item) {
                $key = \trim((string)($item['key'] ?? ''));
                if ($key !== '') {
                    $roots[$key] = $brokerPid;
                }
            }
        }

        return $roots;
    }

    /**
     * Wait for the short-lived parent submitter to commit a WMI-created broker.
     *
     * @param resource $process
     * @return array{state: string, broker_pid: int}
     */
    private static function waitForWindowsIsolatedBatchSubmission(
        $process,
        string $submissionPath,
        string $stdoutPath,
        string $batchId,
        string $scriptPath,
        float $timeoutSeconds
    ): array {
        $ambiguous = ['state' => 'ambiguous', 'broker_pid' => 0];
        if (!\is_resource($process)
            || \preg_match('/^[a-f0-9]{32}$/D', $batchId) !== 1
            || $submissionPath === ''
            || $scriptPath === ''
        ) {
            return $ambiguous;
        }

        $paths = [$submissionPath, $stdoutPath];
        $deadlineNanoseconds = self::monotonicDeadlineFrom(
            \hrtime(true),
            \max(0.2, \min(3.0, $timeoutSeconds)),
        );
        do {
            $observed = self::inspectWindowsIsolatedBatchSubmission($paths, $batchId);
            if ($observed['state'] === 'committed') {
                return $observed;
            }
            if ($observed['state'] === 'negative_ack') {
                $brokerPid = self::findWindowsIsolatedBatchBrokerPid($batchId, $scriptPath);
                return $brokerPid > 0
                    ? ['state' => 'committed', 'broker_pid' => $brokerPid]
                    : $observed;
            }

            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) !== true) {
                break;
            }

            \Weline\Framework\Runtime\SchedulerSystem::usleep(20_000);
        } while (\hrtime(true) < $deadlineNanoseconds);

        $observed = self::inspectWindowsIsolatedBatchSubmission($paths, $batchId);
        if ($observed['state'] === 'committed') {
            return $observed;
        }

        $brokerPid = self::findWindowsIsolatedBatchBrokerPid($batchId, $scriptPath);
        if ($brokerPid > 0) {
            return ['state' => 'committed', 'broker_pid' => $brokerPid];
        }

        return $observed['state'] === 'negative_ack' ? $observed : $ambiguous;
    }

    /**
     * @param list<string> $paths
     * @return array{state: string, broker_pid: int}
     */
    private static function inspectWindowsIsolatedBatchSubmission(array $paths, string $batchId): array
    {
        $observed = ['state' => 'none', 'broker_pid' => 0];
        foreach ($paths as $path) {
            $payload = (string)(@\file_get_contents($path) ?: '');
            $parsed = self::parseWindowsIsolatedBatchSubmission($payload, $batchId);
            if ($parsed['state'] === 'committed') {
                return $parsed;
            }
            if ($parsed['state'] === 'ambiguous'
                || ($parsed['state'] === 'negative_ack' && $observed['state'] === 'none')
            ) {
                $observed = $parsed;
            }
        }

        return $observed;
    }

    /**
     * @return array{state: string, broker_pid: int}
     */
    private static function parseWindowsIsolatedBatchSubmission(string $payload, string $batchId): array
    {
        $payload = self::normalizeWindowsPowerShellPipeOutput($payload);
        foreach (\preg_split('/\r\n|\r|\n/', \trim($payload)) ?: [] as $line) {
            $parts = \explode("\t", \trim((string)$line));
            if (\count($parts) !== 3 || !\ctype_digit((string)$parts[2])) {
                continue;
            }

            if ((string)$parts[0] === 'WELINE_ISOLATED_SUBMIT'
                && \hash_equals($batchId, (string)$parts[1])
                && (int)$parts[2] > 0
            ) {
                return ['state' => 'committed', 'broker_pid' => (int)$parts[2]];
            }
            if (!\hash_equals($batchId, (string)$parts[0])) {
                continue;
            }

            $state = (string)$parts[1];
            $brokerPid = (int)$parts[2];
            if ($state === 'committed' && $brokerPid > 0) {
                return ['state' => 'committed', 'broker_pid' => $brokerPid];
            }
            if ($state === 'failed' && $brokerPid === 0) {
                return ['state' => 'negative_ack', 'broker_pid' => 0];
            }
            if ($state === 'ambiguous') {
                return ['state' => 'ambiguous', 'broker_pid' => $brokerPid];
            }
        }

        return ['state' => 'none', 'broker_pid' => 0];
    }

    private static function findWindowsIsolatedBatchBrokerPid(string $batchId, string $scriptPath): int
    {
        if (\preg_match('/^[a-f0-9]{32}$/D', $batchId) !== 1 || $scriptPath === '') {
            return 0;
        }

        $candidatePids = [];
        foreach (['powershell.exe', 'powershell'] as $processName) {
            foreach (self::getProcessIdsByName($processName) as $candidatePid) {
                $candidatePids[(int)$candidatePid] = true;
            }
        }

        foreach (\array_keys($candidatePids) as $candidatePid) {
            if ($candidatePid <= 0 || !self::isRunningByPid($candidatePid)) {
                continue;
            }
            $commandLine = self::getProcessCommandLine($candidatePid, true);
            if (self::windowsIsolatedBatchBrokerCommandMatches($commandLine, $batchId, $scriptPath)) {
                return $candidatePid;
            }
        }

        return 0;
    }

    /**
     * Terminate an isolated batch broker only through the process object which
     * was opened before identity verification. A PID may be recycled between a
     * command-line lookup and a later PID-based signal; retaining one HANDLE
     * fences every observation and the signal to the same kernel process.
     *
     * @param array<string,mixed> $helper
     */
    private static function terminateWindowsIsolatedBatchBrokerByHandle(array $helper): bool
    {
        $brokerPid = (int)($helper['isolated_broker_pid'] ?? 0);
        $batchId = (string)($helper['isolated_batch_id'] ?? '');
        $scriptPath = (string)($helper['script_path'] ?? '');
        if (!self::isWindows()
            || $brokerPid <= 0
            || \preg_match('/^[a-f0-9]{32}$/D', $batchId) !== 1
            || $scriptPath === ''
            || \str_contains($scriptPath, "\0")
            || PHP_INT_SIZE < 8
            || !\extension_loaded('FFI')
            || !\class_exists(\FFI::class)
            || !\function_exists('iconv')
        ) {
            return false;
        }

        $ffiEnabled = \strtolower(\trim((string)\ini_get('ffi.enable')));
        if (\in_array($ffiEnabled, ['', '0', 'off', 'false', 'no'], true)) {
            return false;
        }

        try {
            $ffi = \FFI::cdef(
                <<<'CDEF'
typedef unsigned short USHORT;
typedef unsigned short WCHAR;
typedef unsigned long DWORD;
typedef unsigned long ULONG;
typedef long NTSTATUS;
typedef int BOOL;
typedef void *HANDLE;
typedef struct _WLS_UNICODE_STRING {
    USHORT Length;
    USHORT MaximumLength;
    WCHAR *Buffer;
} WLS_UNICODE_STRING;
typedef NTSTATUS (*WLS_NT_QUERY_INFORMATION_PROCESS)(
    HANDLE ProcessHandle,
    ULONG ProcessInformationClass,
    void *ProcessInformation,
    ULONG ProcessInformationLength,
    ULONG *ReturnLength
);
HANDLE OpenProcess(DWORD dwDesiredAccess, BOOL bInheritHandle, DWORD dwProcessId);
BOOL QueryFullProcessImageNameW(
    HANDLE hProcess,
    DWORD dwFlags,
    WCHAR *lpExeName,
    DWORD *lpdwSize
);
DWORD WaitForSingleObject(HANDLE hHandle, DWORD dwMilliseconds);
BOOL TerminateProcess(HANDLE hProcess, unsigned int uExitCode);
BOOL CloseHandle(HANDLE hObject);
DWORD GetLastError(void);
HANDLE GetModuleHandleA(const char *lpModuleName);
void *GetProcAddress(HANDLE hModule, const char *lpProcName);
CDEF,
                'kernel32.dll',
            );
            // PROCESS_TERMINATE | SYNCHRONIZE | PROCESS_QUERY_LIMITED_INFORMATION.
            $processHandle = $ffi->OpenProcess(0x00101001, 0, $brokerPid);
            if (\FFI::isNull($processHandle)) {
                // ERROR_INVALID_PARAMETER proves that the recorded PID no
                // longer names a process. Every other error is unverifiable.
                return (int)$ffi->GetLastError() === 87;
            }
        } catch (\Throwable) {
            return false;
        }

        try {
            $imagePath = self::windowsProcessImagePathFromHandle($ffi, $processHandle);
            $imageName = $imagePath === null
                ? ''
                : \strtolower(\basename(\str_replace('\\', '/', $imagePath)));
            if ($imageName !== 'powershell.exe') {
                return false;
            }

            $commandLine = self::windowsProcessCommandLineFromHandle($ffi, $processHandle);
            if ($commandLine === null
                || !self::windowsIsolatedBatchBrokerCommandMatches($commandLine, $batchId, $scriptPath)
            ) {
                return false;
            }

            $wait = (int)$ffi->WaitForSingleObject($processHandle, 0);
            if ($wait === 0) { // WAIT_OBJECT_0: the verified broker already exited.
                return true;
            }
            if ($wait !== 258) { // WAIT_TIMEOUT; WAIT_FAILED remains unverifiable.
                return false;
            }

            if ((int)$ffi->TerminateProcess($processHandle, 1) === 0) {
                // It may have exited between the zero-time wait and signal.
                return (int)$ffi->WaitForSingleObject($processHandle, 0) === 0;
            }

            // TerminateProcess is asynchronous. Do not discard the broker's
            // script/results until exit of this same process object is visible.
            return (int)$ffi->WaitForSingleObject($processHandle, 100) === 0;
        } catch (\Throwable) {
            return false;
        } finally {
            try {
                $ffi->CloseHandle($processHandle);
            } catch (\Throwable) {
                // The stable process authority ends with this scope.
            }
        }
    }

    private static function windowsProcessImagePathFromHandle(\FFI $ffi, mixed $processHandle): ?string
    {
        try {
            $buffer = $ffi->new('WCHAR[' . self::WINDOWS_PROCESS_IMAGE_MAX_CHARACTERS . ']');
            $length = $ffi->new('DWORD[1]');
            $length[0] = self::WINDOWS_PROCESS_IMAGE_MAX_CHARACTERS;
            if ((int)$ffi->QueryFullProcessImageNameW($processHandle, 0, $buffer, $length) === 0) {
                return null;
            }

            $characterCount = (int)$length[0];
            if ($characterCount < 1 || $characterCount >= self::WINDOWS_PROCESS_IMAGE_MAX_CHARACTERS) {
                return null;
            }
            $rawPath = \FFI::string($ffi->cast('char *', $buffer), $characterCount * 2);
            $imagePath = @\iconv('UTF-16LE', 'UTF-8', $rawPath);
            if (!\is_string($imagePath)
                || $imagePath === ''
                || \str_contains($imagePath, "\0")
            ) {
                return null;
            }

            return $imagePath;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function windowsProcessCommandLineFromHandle(\FFI $ffi, mixed $processHandle): ?string
    {
        try {
            $ntdll = $ffi->GetModuleHandleA('ntdll.dll');
            if (\FFI::isNull($ntdll)) {
                return null;
            }
            $queryAddress = $ffi->GetProcAddress($ntdll, 'NtQueryInformationProcess');
            if (\FFI::isNull($queryAddress)) {
                return null;
            }
            $queryProcess = $ffi->cast('WLS_NT_QUERY_INFORMATION_PROCESS', $queryAddress);

            // ProcessCommandLineInformation (60) returns a UNICODE_STRING and
            // its UTF-16 payload in one caller-owned buffer.
            $requiredLength = $ffi->new('ULONG[1]');
            $requiredLength[0] = 0;
            $queryProcess($processHandle, 60, null, 0, $requiredLength);
            $bufferLength = (int)$requiredLength[0];
            if ($bufferLength < 16 || $bufferLength > self::WINDOWS_PROCESS_COMMAND_QUERY_MAX_BYTES) {
                return null;
            }

            $buffer = $ffi->new('unsigned char[' . $bufferLength . ']');
            $status = (int)$queryProcess(
                $processHandle,
                60,
                $buffer,
                $bufferLength,
                $requiredLength,
            );
            if ($status < 0 || (int)$requiredLength[0] > $bufferLength) {
                return null;
            }

            $unicode = $ffi->cast('WLS_UNICODE_STRING *', $buffer)[0];
            $commandBytes = (int)$unicode->Length;
            if ($commandBytes < 2
                || ($commandBytes % 2) !== 0
                || $commandBytes > (int)$unicode->MaximumLength
                || $commandBytes > ($bufferLength - 16)
                || \FFI::isNull($unicode->Buffer)
            ) {
                return null;
            }

            $rawCommand = \FFI::string(
                $ffi->cast('char *', $unicode->Buffer),
                $commandBytes,
            );
            $commandLine = @\iconv('UTF-16LE', 'UTF-8', $rawCommand);
            if (!\is_string($commandLine)
                || $commandLine === ''
                || \str_contains($commandLine, "\0")
            ) {
                return null;
            }

            return $commandLine;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function windowsIsolatedBatchBrokerCommandMatches(
        string $commandLine,
        string $batchId,
        string $scriptPath
    ): bool {
        if ($commandLine === ''
            || \str_contains($commandLine, "\0")
            || \preg_match('/^[a-f0-9]{32}$/D', $batchId) !== 1
            || $scriptPath === ''
            || \str_contains($scriptPath, "\0")
        ) {
            return false;
        }

        $tokens = self::tokenizeWindowsIdentityCommandLineArguments($commandLine);
        if (\count($tokens) < 5) {
            return false;
        }
        $executable = \strtolower(\basename(\str_replace('\\', '/', (string)$tokens[0])));
        if (!\in_array($executable, ['powershell.exe', 'powershell'], true)) {
            return false;
        }

        $fileIndex = null;
        foreach ($tokens as $index => $token) {
            if (\strcasecmp((string)$token, '-File') !== 0) {
                continue;
            }
            if ($fileIndex !== null) {
                return false;
            }
            $fileIndex = $index;
        }
        if ($fileIndex === null
            || $fileIndex < 1
            || \count($tokens) !== $fileIndex + 4
        ) {
            return false;
        }

        $actualScript = \strtolower(\str_replace('/', '\\', (string)$tokens[$fileIndex + 1]));
        $expectedScript = \strtolower(\str_replace('/', '\\', $scriptPath));
        return \hash_equals($expectedScript, $actualScript)
            && \hash_equals(self::WINDOWS_ISOLATED_BATCH_MARKER, (string)$tokens[$fileIndex + 2])
            && \hash_equals(
                self::WINDOWS_ISOLATED_BATCH_ID_PREFIX . $batchId,
                (string)$tokens[$fileIndex + 3],
            );
    }

    /**
     * Parse the deliberately simple broker command grammar without rewriting
     * Windows path separators. The general command tokenizer decodes doubled
     * backslashes and would corrupt an exact UNC script identity.
     *
     * @return list<string>
     */
    private static function tokenizeWindowsIdentityCommandLineArguments(string $commandLine): array
    {
        $matched = \preg_match_all(
            '/"([^"\r\n]*)"|([^\s"\r\n]+)/',
            $commandLine,
            $matches,
            \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL,
        );
        if ($matched === false || $matched === 0) {
            return [];
        }

        $tokens = [];
        $cursor = 0;
        foreach ($matches as $match) {
            $whole = (string)$match[0][0];
            $offset = (int)$match[0][1];
            $gap = \substr($commandLine, $cursor, $offset - $cursor);
            if (($tokens === [] && \trim($gap) !== '')
                || ($tokens !== [] && \preg_match('/^\s+$/D', $gap) !== 1)
            ) {
                return [];
            }

            $quoted = $match[1][1] >= 0 ? (string)$match[1][0] : null;
            $unquoted = $match[2][1] >= 0 ? (string)$match[2][0] : null;
            $tokens[] = $quoted ?? $unquoted ?? '';
            $cursor = $offset + \strlen($whole);
        }

        return \trim(\substr($commandLine, $cursor)) === '' ? $tokens : [];
    }


    private static function resolveWindowsBatchCreateLaneFallbackBudget(int $itemCount): float
    {
        $configured = (float) (Env::get('system.processer.windows_batch_create_lane_fallback_timeout_sec', 0) ?? 0);
        if ($configured > 0.0) {
            return \max(0.1, \min(2.0, $configured));
        }

        return \min(1.0, \max(0.2, \max(1, $itemCount) * 0.1));
    }

    /**
     * @param array<int|string, array<string, mixed>> $items
     */
    private static function logWindowsBatchCreateUnavailable(array $items, string $reason): void
    {
        $reason = \trim($reason) !== '' ? \trim($reason) : 'unknown failure';
        $logged = false;

        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }

            $command = (string) ($item['command'] ?? '');
            if ($command === '') {
                continue;
            }

            $enableLog = $item['enable_log'] ?? $item['enableLog'] ?? null;
            if ($enableLog === null) {
                $enableLog = self::isLogEnabled();
            }

            if ((bool) $enableLog) {
                self::setOutput(
                    $command,
                    '[ERROR] batchCreateWindows unavailable: ' . $reason . PHP_EOL,
                    true
                );
            }
            $logged = true;
        }

        \error_log('[Processer] batchCreateWindows unavailable: ' . $reason . ($logged ? '' : ' (no command log target)'));
    }

    private static function resolveWindowsBatchCreateHelperParallelism(
        int $itemCount,
        bool $isolateParentHandles = false,
        ?bool $emulatedRuntimeProfile = null,
    ): int {
        $emulatedRuntimeProfile ??= self::windowsBatchEmulatedRuntimeProfileActive();
        if ($isolateParentHandles && $emulatedRuntimeProfile) {
            // Every isolated lane requires its own synchronous WMI broker
            // commit before PID adoption can begin. On Windows ARM64 running
            // x64 PHP, opening several lanes serially can consume the first
            // child's entire authorization window. One broker still launches
            // the batch asynchronously, but exposes every Start-Process root
            // before the shared exact-topology scan starts.
            return 1;
        }

        $configured = Env::get('system.processer.windows_batch_create_helper_parallelism', null);
        if (\is_numeric($configured) && (int)$configured > 0) {
            return \min(\max(1, $itemCount), \max(1, \min(8, (int)$configured)));
        }

        $adaptive = match (true) {
            $itemCount >= 16 => 8,
            $itemCount >= 8 => 6,
            default => 4,
        };

        return \min(\max(1, $itemCount), $adaptive);
    }

    /**
     * @param array{command?: string, child_owns_pid?: bool} $item
     */
    private static function recordWindowsBatchCreatePid(array $item, int $pid): int
    {
        if ($pid <= 0) {
            return 0;
        }
        if ((bool) ($item['child_owns_pid'] ?? false)) {
            return $pid;
        }

        $command = (string) ($item['command'] ?? '');

        return $command !== '' ? self::setPid($command, $pid) : $pid;
    }

    /**
     * @param array<string, float> $timings
     */
    private static function logWindowsBatchCreateTiming(
        string $mode,
        int|float $startedAtNanoseconds,
        array $timings,
        int $helperCount,
        int $itemCount
    ): void {
        $milliseconds = static fn (float $seconds): float => \round(\max(0.0, $seconds) * 1000, 3);
        $payload = [
            'mode' => $mode,
            'helper_count' => \max(0, $helperCount),
            'item_count' => \max(0, $itemCount),
            'prepare_ms' => $milliseconds((float) ($timings['prepare'] ?? 0.0)),
            'submit_ms' => $milliseconds((float) ($timings['submit'] ?? 0.0)),
            'result_ms' => $milliseconds((float) ($timings['result'] ?? 0.0)),
            'pid_record_ms' => $milliseconds((float) ($timings['pid_record'] ?? 0.0)),
            'reap_ms' => $milliseconds((float) ($timings['reap'] ?? 0.0)),
            'total_ms' => $milliseconds(self::monotonicElapsedSeconds($startedAtNanoseconds)),
        ];
        $encoded = \json_encode($payload, \JSON_UNESCAPED_SLASHES);

        \error_log('[Processer] batchCreateWindows timing ' . ($encoded !== false ? $encoded : '{}'));
    }

    /**
     * Display flags such as foreground must not change whether a managed
     * process can be reused. Reuse follows block semantics only.
     */
    private static function shouldTryManagedProcessReuse(bool $block, bool $foreground): bool
    {
        unset($foreground);
        return $block;
    }

    /**
     * Blocking callers may wait longer for managed PID resolution. Non-blocking
     * WLS startup still needs a short best-effort PID pass, otherwise every
     * child returns 0 and upper layers fall into slow recovery/adoption paths.
     *
     * @param array<int, array{key: string, block?: bool, child_owns_pid?: bool}> $launchItems
     * @param array<string, int> $pidMap
     * @return array<int, array<string, mixed>>
     */
    private static function collectBlockingLaunchItemsNeedingPidResolution(array $launchItems, array $pidMap): array
    {
        return self::collectLaunchItemsNeedingPidResolution($launchItems, $pidMap, true);
    }

    /**
     * @param array<int, array{key: string, block?: bool}> $launchItems
     * @param array<string, int> $pidMap
     * @return array<int, array<string, mixed>>
     */
    private static function collectLaunchItemsNeedingPidResolution(
        array $launchItems,
        array $pidMap,
        bool $blockingOnly,
        bool $allowNonChildOwnedTransition = false,
        array $topologyRootPidMap = [],
    ): array
    {
        $pending = [];
        foreach ($launchItems as $item) {
            $key = (string)($item['key'] ?? '');
            $launcherPid = (int)($pidMap[$key] ?? 0);
            if (($blockingOnly && !(bool)($item['block'] ?? false))
                || ($launcherPid > 0
                    && !self::windowsBatchChildPidRequiresResolution($item)
                    && (!$allowNonChildOwnedTransition
                        || !self::windowsBatchTransitionPidRequiresResolution($item, true)))
            ) {
                continue;
            }

            // Start-Process is an OS-observed discovery root, never the final
            // child authority on the emulated transition path.
            $item['launcher_pid'] = $launcherPid;
            $item['topology_root_pid'] = (int)($topologyRootPidMap[$key] ?? 0);
            $pending[] = $item;
        }

        return $pending;
    }

    /** @param array{command?:string,child_owns_pid?:bool} $item */
    private static function windowsBatchChildPidRequiresResolution(array $item): bool
    {
        return self::windowsBatchTransitionPidRequiresResolution($item, false);
    }

    /** @param array{command?:string,child_owns_pid?:bool} $item */
    private static function windowsBatchTransitionPidRequiresResolution(
        array $item,
        bool $allowNonChildOwned,
    ): bool {
        if (!$allowNonChildOwned && !(bool)($item['child_owns_pid'] ?? false)) {
            return false;
        }

        $command = (string)($item['command'] ?? '');
        $launchId = self::extractCommandLineArg($command, 'launch-id');
        if ($launchId === '') {
            return false;
        }
        if (self::extractCommandLineArg($command, 'slot-id') !== ''
            && self::extractCommandLineArg($command, 'lease-id') !== ''
        ) {
            return true;
        }

        // The detached Master predates the slot/lease child protocol. Its
        // exact argv still carries a random launch identity and a unique
        // instance/name tuple, so it must participate in the same committed
        // WMI-broker topology resolution instead of trusting a late result row.
        return self::windowsBatchExactMasterArgvIdentity($item) !== null
            || self::windowsBatchExactSharedSidecarArgvIdentity($item) !== null;
    }

    /**
     * @param array<string,mixed> $item
     * @return array{instance:string,name:string,launch_id:string,script:string}|null
     */
    private static function windowsBatchExactMasterArgvIdentity(array $item): ?array
    {
        $arguments = $item['argument_list'] ?? null;
        if (!(bool)($item['exact_argv'] ?? false)
            || !\is_array($arguments)
            || !\array_is_list($arguments)
        ) {
            return null;
        }

        $tokens = \array_values(\array_map('strval', $arguments));
        $startIndex = \array_search('server:start', $tokens, true);
        if (!\is_int($startIndex)
            || $startIndex < 1
            || !isset($tokens[$startIndex + 1])
            || \str_starts_with($tokens[$startIndex + 1], '--')
            || !\in_array('--master-only', $tokens, true)
        ) {
            return null;
        }

        $name = '';
        $launchId = '';
        foreach ($tokens as $token) {
            if (\str_starts_with($token, '--name=')) {
                if ($name !== '') {
                    return null;
                }
                $name = \substr($token, \strlen('--name='));
            } elseif (\str_starts_with($token, '--launch-id=')) {
                if ($launchId !== '') {
                    return null;
                }
                $launchId = \substr($token, \strlen('--launch-id='));
            }
        }

        $expectedName = \trim((string)($item['process_name'] ?? ''));
        $expectedLaunchId = \trim(self::extractCommandLineArg(
            (string)($item['command'] ?? ''),
            'launch-id',
        ));
        if ($name === ''
            || $launchId === ''
            || $expectedName === ''
            || $expectedLaunchId === ''
            || !\hash_equals($expectedName, $name)
            || !\hash_equals($expectedLaunchId, $launchId)
            || \preg_match('/^[a-f0-9]{32}$/D', $launchId) !== 1
        ) {
            return null;
        }

        return [
            'instance' => $tokens[$startIndex + 1],
            'name' => $name,
            'launch_id' => $launchId,
            'script' => $tokens[$startIndex - 1],
        ];
    }

    /**
     * Authenticate the exact argv used by the shared Session/Memory sidecars.
     *
     * These children predate the slot/lease Worker protocol. Windows ARM64
     * can replace their short-lived x64 Start-Process PID with a durable leaf,
     * so the broker-bound topology scan must be able to identify that leaf
     * without weakening the match to a display name or a global PID search.
     *
     * @param array<string,mixed> $item
     * @return array{php:string,arguments:list<string>,script_index:int}|null
     */
    private static function windowsBatchExactSharedSidecarArgvIdentity(array $item): ?array
    {
        $arguments = $item['argument_list'] ?? null;
        $php = \trim((string)($item['php'] ?? ''));
        if (!(bool)($item['child_owns_pid'] ?? false)
            || !(bool)($item['exact_argv'] ?? false)
            || !\is_array($arguments)
            || !\array_is_list($arguments)
            || $php === ''
            || \str_contains($php, "\0")
        ) {
            return null;
        }

        $tokens = [];
        foreach ($arguments as $argument) {
            $argument = (string)$argument;
            if ($argument === '' || \str_contains($argument, "\0")) {
                return null;
            }
            $tokens[] = $argument;
        }

        $scriptIndexes = [];
        foreach ($tokens as $index => $token) {
            if (\strcasecmp(
                \basename(\str_replace('\\', '/', $token)),
                'session_server.php',
            ) === 0) {
                $scriptIndexes[] = $index;
            }
        }
        if (\count($scriptIndexes) !== 1) {
            return null;
        }
        $scriptIndex = (int)$scriptIndexes[0];
        if (!isset($tokens[$scriptIndex + 3])
            || \trim($tokens[$scriptIndex + 1]) === ''
            || !\ctype_digit($tokens[$scriptIndex + 2])
            || (int)$tokens[$scriptIndex + 2] < 1
            || (int)$tokens[$scriptIndex + 2] > 65535
            || \trim($tokens[$scriptIndex + 3]) === ''
        ) {
            return null;
        }

        $options = [];
        foreach ($tokens as $token) {
            if (!\str_starts_with($token, '--') || !\str_contains($token, '=')) {
                continue;
            }
            [$key, $value] = \explode('=', \substr($token, 2), 2);
            if ($key === '' || isset($options[$key])) {
                return null;
            }
            $options[$key] = $value;
        }

        foreach ([
            'instance-name',
            'token-file-name',
            'bootstrap-instance',
            'log-instance-name',
            'launch-id',
            'name',
        ] as $requiredOption) {
            if (\trim((string)($options[$requiredOption] ?? '')) === '') {
                return null;
            }
        }
        if (!\hash_equals('1', (string)($options['shared-service'] ?? ''))
            || \preg_match('/^[a-f0-9]{32}$/D', (string)$options['launch-id']) !== 1
        ) {
            return null;
        }
        $role = (string)($options['role'] ?? 'session_server');
        if (!\in_array($role, ['session_server', 'memory_server'], true)) {
            return null;
        }

        $expectedName = \trim((string)($item['process_name'] ?? ''));
        $expectedLaunchId = \trim(self::extractCommandLineArg(
            (string)($item['command'] ?? ''),
            'launch-id',
        ));
        if ($expectedName === ''
            || $expectedLaunchId === ''
            || !\hash_equals($expectedName, (string)$options['name'])
            || !\hash_equals($expectedLaunchId, (string)$options['launch-id'])
        ) {
            return null;
        }

        return [
            'php' => $php,
            'arguments' => $tokens,
            'script_index' => $scriptIndex,
        ];
    }

    private static function windowsBatchEmulatedRuntimeProfileActive(
        ?array $detectedProfile = null,
    ): bool {
        $detectedProfile ??= \Weline\Framework\Console\PhpCliRuntimePreflight::inspect();

        return !empty($detectedProfile['requires_jit_isolation'])
            && \hash_equals(
                \Weline\Framework\Console\PhpCliRuntimePreflight::PROFILE,
                \trim((string)($detectedProfile['profile'] ?? '')),
            );
    }

    /**
     * A child-owned PID row is only the Start-Process observation. Windows on
     * ARM64 may replace that x64 emulation process with a second process which
     * has the same argv but a different PID. The child lease is therefore the
     * only authoritative PID and receives a bounded registration budget.
     *
     * @param array<int, array{child_owns_pid?: bool}> $pendingItems
     */
    private static function resolveWindowsBatchCreateChildOwnedPidResolutionTimeout(array $pendingItems): float
    {
        foreach ($pendingItems as $item) {
            if (!(bool)($item['child_owns_pid'] ?? false)) {
                continue;
            }

            $configured = (float)(Env::get(
                'system.processer.windows_child_owned_pid_resolution_timeout_sec',
                15,
            ) ?? 15);

            return \max(1.0, \min(60.0, $configured > 0.0 ? $configured : 15.0));
        }

        return 0.0;
    }

    /**
     * @param array{child_owns_pid?: bool} $item
     */
    private static function selectWindowsBatchCreatePid(array $item, int $launcherPid, int $registeredPid): int
    {
        if ($registeredPid > 0 && self::isRunningByPid($registeredPid)) {
            return $registeredPid;
        }

        // The registered child identity wins whenever available. A still-live
        // Start-Process PID remains a valid fallback on native Windows, while
        // an exited ARM64 x64-emulation transition PID is never returned.
        return $launcherPid > 0 && self::isRunningByPid($launcherPid) ? $launcherPid : 0;
    }

    private static function resolveWindowsBatchCreateNonBlockingPidResolutionTimeout(
        int $pendingCount,
        bool $isolateParentHandles = false,
        bool $emulatedRuntimeProfile = false,
        ?float $configuredOverride = null,
    ): float {
        if ($pendingCount <= 0) {
            return 0.0;
        }

        $configured = $configuredOverride ?? (float) (Env::get(
            'system.processer.windows_batch_create_nonblocking_pid_resolution_timeout_sec',
            0,
        ) ?? 0);
        if ($configured > 0.0) {
            return $isolateParentHandles && $emulatedRuntimeProfile
                ? \max(0.1, \min(60.0, $configured))
                : \max(0.02, \min(1.0, $configured));
        }
        if ($isolateParentHandles && $emulatedRuntimeProfile) {
            // Parent-PID constrained CIM observations are sub-second even on
            // Windows ARM64 x64 emulation. Keep a bounded window for the
            // durable execution leaf to appear without permitting a global
            // process-table scan to define the startup budget.
            return 8.0;
        }

        return \min(0.8, \max(0.15, 0.08 + ($pendingCount * 0.06)));
    }

    private static function resolveWindowsBatchCreateTransitionScanDelay(
        float $timeoutSeconds,
        bool $allowNonChildOwnedTransition,
    ): float {
        if ($allowNonChildOwnedTransition) {
            // Windows ARM64 can expose the x64 Start-Process transition several
            // seconds before its durable execution leaf. A single early CIM
            // sample therefore observes a PID that has exited by commit time.
            // Wait for that bounded transition to settle, then take one
            // broker/launcher-parent constrained snapshot.
            return \min(4.0, \max(1.0, $timeoutSeconds / 2.0));
        }

        return \min(7.0, \max(1.0, $timeoutSeconds / 2.0));
    }

    private static function resolveWindowsBatchCreateNonBlockingResultRowTimeout(
        int $pendingCount,
        bool $isolateParentHandles = false,
        bool $emulatedRuntimeProfile = false,
        ?float $configuredOverride = null,
    ): float {
        if ($pendingCount <= 0) {
            return 0.0;
        }

        $configured = $configuredOverride ?? (float) (Env::get(
            'system.processer.windows_batch_create_nonblocking_result_timeout_sec',
            0,
        ) ?? 0);
        if ($configured > 0.0) {
            return $isolateParentHandles && $emulatedRuntimeProfile
                ? \max(0.05, \min(30.0, $configured))
                : \max(0.05, \min(8.0, $configured));
        }
        if ($isolateParentHandles && $emulatedRuntimeProfile) {
            // One WMI-owned broker intentionally launches this batch in a
            // single, isolated process. Windows 11 ARM64 may spend roughly
            // four seconds in each x64 Start-Process transition, so the old
            // sub-eight-second window discarded the authoritative launcher
            // PIDs before a six-child WLS batch had been submitted. Keep the
            // wait bounded, but long enough to collect every per-item row;
            // those PIDs become exact topology roots for the later leaf scan.
            return \min(30.0, \max(8.0, 2.0 + ($pendingCount * 4.0)));
        }

        // Keep the native default non-blocking path strictly sub-second. Slow
        // native shared folders can opt into the existing bounded setting.
        return \min(0.6, \max(0.15, 0.08 + ($pendingCount * 0.06)));
    }

    /**
     * @param resource $process
     */
    private static function waitForWindowsBatchCreateResultRows(
        $process,
        string $resultPath,
        int $expectedRows,
        float $timeoutSeconds
    ): void {
        if (!\is_resource($process) || $timeoutSeconds <= 0.0) {
            return;
        }

        $expectedRows = \max(1, $expectedRows);
        $deadlineNanoseconds = self::monotonicDeadlineFrom(
            \hrtime(true),
            \max(0.05, $timeoutSeconds),
        );
        do {
            if (self::countWindowsBatchResultRows($resultPath) >= $expectedRows) {
                break;
            }

            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) !== true) {
                break;
            }

            \Weline\Framework\Runtime\SchedulerSystem::usleep(20_000);
        } while (\hrtime(true) < $deadlineNanoseconds);
    }

    /**
     * @return array<string, int>
     */
    private static function parseWindowsBatchCreatePidMap(string $output): array
    {
        $pidMap = [];
        $lines = \preg_split('/\r\n|\r|\n/', \trim($output)) ?: [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }

            $parts = \explode("\t", $line, 2);
            if (\count($parts) !== 2) {
                continue;
            }

            $pid = \trim((string) $parts[1]);
            if (\is_numeric($pid) && (int) $pid > 0) {
                $pidMap[(string) $parts[0]] = (int) $pid;
            }
        }

        return $pidMap;
    }

    /**
     * Wait for the one-shot Windows batch helper as a batch, not per child.
     * The helper writes one result row per requested child after issuing all
     * Start-Process calls. If it hangs, we cap the wait and still let IPC
     * register/ready fill in child state later.
     *
     * @param resource $process
     */
    private static function waitForWindowsBatchCreateHelper($process, string $resultPath, int $expectedRows): void
    {
        if (!\is_resource($process)) {
            return;
        }

        $expectedRows = \max(1, $expectedRows);
        $timeoutSeconds = self::resolveWindowsBatchCreateHelperTimeout($expectedRows);
        $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), $timeoutSeconds);
        $status = @\proc_get_status($process);

        do {
            if (self::countWindowsBatchResultRows($resultPath) >= $expectedRows) {
                break;
            }

            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) !== true) {
                break;
            }

            \Weline\Framework\Runtime\SchedulerSystem::usleep(20_000);
        } while (\hrtime(true) < $deadlineNanoseconds);

        $status = @\proc_get_status($process);
        if (($status['running'] ?? false) === true) {
            @\proc_terminate($process);
            $status = @\proc_get_status($process);
        }

        // Intentionally skip proc_close(): on Windows the helper can be reported
        // as exited while proc_close() still blocks behind the detached child
        // process/console plumbing. The caller already closed pipes and only
        // needs best-effort helper cleanup before the CLI exits.
    }

    private static function resolveWindowsBatchCreateHelperTimeout(int $expectedRows): float
    {
        $configured = (float) (Env::get('system.processer.windows_batch_create_helper_timeout_sec', 0) ?? 0);
        if ($configured > 0.0) {
            return \max(0.2, \min(10.0, $configured));
        }

        return \min(5.0, \max(0.75, 0.25 + ($expectedRows * 0.15)));
    }

    private static function countWindowsBatchResultRows(string $resultPath): int
    {
        if (!\is_file($resultPath)) {
            return 0;
        }

        $content = (string) (@\file_get_contents($resultPath) ?: '');
        $content = \trim(self::normalizeWindowsPowerShellPipeOutput($content));
        if ($content === '') {
            return 0;
        }

        $rows = \preg_split('/\r\n|\r|\n/', $content) ?: [];

        return \count(\array_filter($rows, static fn (string $row): bool => \trim($row) !== ''));
    }

    /**
     * Windows detached PowerShell helpers have occasionally blocked for minutes
     * inside proc_close() even after the child process was already started and
     * a PID had been returned. We prefer a small bounded wait here and skip the
     * blocking close path if the helper refuses to exit promptly.
     *
     * @param resource $process
     * @param array<string,mixed>|null $status
     */
    private static function finishWindowsDetachedHelperProcess($process, ?array $status = null): void
    {
        if (!\is_resource($process)) {
            return;
        }

        $status ??= @\proc_get_status($process);
        if (($status['running'] ?? false) === true) {
            @\proc_terminate($process);
            $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), 0.1);
            do {
                \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
                $status = @\proc_get_status($process);
                if (($status['running'] ?? false) !== true) {
                    break;
                }
            } while (\hrtime(true) < $deadlineNanoseconds);
        }

        // Do not call proc_close() here on Windows detached helpers. In
        // practice proc_close() can wait behind the detached child process and
        // turn an async launch into a multi-second synchronous stall.
    }

    private static function resolveWindowsBatchChildWorkingDirectory(string $cwd): string
    {
        if (!self::isWindows()) {
            return $cwd;
        }

        $cwd = self::resolveWindowsPersistentPath($cwd);
        $trimmed = \trim($cwd);
        if ($trimmed !== '' && !\str_starts_with($trimmed, '\\\\')) {
            return $cwd;
        }

        // Start-Process may route process creation through Windows console/CMD
        // plumbing. CMD refuses UNC current directories and silently falls back
        // to the Windows directory, which makes WLS worker/dispatcher launch rows
        // come back with pid=0. Worker scripts are passed as absolute arguments,
        // so only the launcher working directory needs a local fallback.
        return self::resolveWindowsHelperWorkingDirectory()
            ?: (\sys_get_temp_dir() ?: 'C:\\Windows\\Temp');
    }

    /**
     * Resolve a local working directory accepted by Windows Start-Process.
     * Absolute executable and script arguments keep the original project path.
     */
    public static function resolveWindowsStartProcessWorkingDirectory(string $cwd): string
    {
        return self::resolveWindowsBatchChildWorkingDirectory($cwd);
    }

    /**
     * Resolve a temporary drive created by CMD `pushd \\\\server\\share` to
     * its persistent UNC root before a detached process inherits the path.
     * Drive mappings disappear when the invoking CMD executes `popd`; keeping
     * the drive letter in argv/cwd would therefore strand the WLS process.
     */
    public static function resolveWindowsPersistentPath(string $path): string
    {
        if (!self::isWindows()) {
            return $path;
        }

        $trimmed = \trim($path);
        if ($trimmed === '' || \str_starts_with($trimmed, '\\\\')) {
            return $path;
        }
        $equalsAt = \strpos($trimmed, '=');
        if ($equalsAt !== false && $equalsAt > 1 && $trimmed[0] === '-') {
            $value = \substr($trimmed, $equalsAt + 1);
            $resolvedValue = self::resolveWindowsPersistentPath($value);
            if ($resolvedValue !== $value) {
                return \substr($trimmed, 0, $equalsAt + 1) . $resolvedValue;
            }
        }
        if (\preg_match('/^([a-z]):(?:(?:[\\\\\/])(.*))?$/i', $trimmed, $matches) !== 1) {
            return $path;
        }

        $drive = \strtoupper((string)$matches[1]);
        $root = self::resolveWindowsPersistentDriveRoot($drive);
        if ($root === '') {
            return $path;
        }

        $tail = \substr($trimmed, 2);
        if ($tail === '') {
            return $root;
        }

        return \rtrim($root, '\\\\/') . '\\' . \ltrim(\str_replace('/', '\\', $tail), '\\');
    }

    private static function resolveWindowsPersistentDriveRoot(string $drive): string
    {
        $drive = \strtoupper(\trim($drive));
        if (\preg_match('/^[A-Z]$/', $drive) !== 1) {
            return '';
        }
        if (\array_key_exists($drive, self::$windowsPersistentDriveRoots)) {
            return self::$windowsPersistentDriveRoots[$drive];
        }

        $inheritedDrive = \strtoupper(\trim((string)\getenv('WELINE_PERSISTENT_PROJECT_DRIVE')));
        $inheritedRoot = \trim((string)\getenv('WELINE_PERSISTENT_PROJECT_ROOT'));
        if ($inheritedDrive === $drive . ':' && \str_starts_with($inheritedRoot, '\\\\')) {
            return self::$windowsPersistentDriveRoots[$drive] = \rtrim($inheritedRoot, '\\\\/');
        }

        $command = '$welineDrive = Get-PSDrive -PSProvider FileSystem -Name '
            . self::toPowerShellSingleQuoted($drive)
            . ' -ErrorAction SilentlyContinue; '
            . 'if ($null -ne $welineDrive -and $null -ne $welineDrive.DisplayRoot) '
            . '{ [Console]::Out.Write([string]$welineDrive.DisplayRoot) }';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @\proc_open(
            [
                self::resolveWindowsPowerShellExecutable(),
                '-NoProfile',
                '-NonInteractive',
                '-Command',
                $command,
            ],
            $descriptors,
            $pipes,
            self::resolveWindowsHelperWorkingDirectory(),
            null,
            ['bypass_shell' => true]
        );
        if (!\is_resource($process)) {
            return self::$windowsPersistentDriveRoots[$drive] = '';
        }

        if (isset($pipes[0])) {
            @\fclose($pipes[0]);
        }
        if (isset($pipes[1])) {
            @\stream_set_blocking($pipes[1], false);
        }
        if (isset($pipes[2])) {
            @\stream_set_blocking($pipes[2], false);
        }

        $output = '';
        $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), 2.0);
        $status = null;
        do {
            if (isset($pipes[1])) {
                $chunk = @\fread($pipes[1], 4096);
                if (\is_string($chunk) && $chunk !== '') {
                    $output .= $chunk;
                }
            }
            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) !== true) {
                break;
            }
            \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
        } while (\hrtime(true) < $deadlineNanoseconds);

        if (isset($pipes[1])) {
            $chunk = @\stream_get_contents($pipes[1]);
            if (\is_string($chunk) && $chunk !== '') {
                $output .= $chunk;
            }
            @\fclose($pipes[1]);
        }
        if (isset($pipes[2])) {
            @\fclose($pipes[2]);
        }
        if (($status['running'] ?? false) === true) {
            self::finishWindowsDetachedHelperProcess($process, $status);
        } else {
            @\proc_close($process);
        }

        $root = \trim(\preg_replace('/^\\xEF\\xBB\\xBF/', '', $output) ?? $output);
        if (!\str_starts_with($root, '\\\\')) {
            return self::$windowsPersistentDriveRoots[$drive] = '';
        }

        $root = \rtrim($root, '\\\\/');
        self::$windowsPersistentDriveRoots[$drive] = $root;
        \putenv('WELINE_PERSISTENT_PROJECT_DRIVE=' . $drive . ':');
        \putenv('WELINE_PERSISTENT_PROJECT_ROOT=' . $root);
        $_ENV['WELINE_PERSISTENT_PROJECT_DRIVE'] = $drive . ':';
        $_ENV['WELINE_PERSISTENT_PROJECT_ROOT'] = $root;

        return $root;
    }

    /**
     * @param array<int, array{key: string, command: string, php: string, arguments: string, process_name: string, cwd: string, enable_log: bool, foreground: bool}> $launchItems
     */
    private static function writeWindowsBatchCreateScript(
        array $launchItems,
        string $resultPath,
        string $errorPath,
        bool $isolateParentHandles = false,
        string $isolatedBatchId = '',
        string $submissionPath = ''
    ): ?string {
        $script = self::buildWindowsBatchCreateScript(
            $launchItems,
            $resultPath,
            $errorPath,
            $isolateParentHandles,
            $isolatedBatchId,
            $submissionPath
        );
        if ($script === null) {
            return null;
        }

        $tmpBase = \tempnam(\sys_get_temp_dir(), 'weline-batch-create-');
        if ($tmpBase === false || $tmpBase === '') {
            return null;
        }

        $scriptPath = $tmpBase . '.ps1';
        if ($isolateParentHandles && \preg_match('/["\r\n\0]/', $scriptPath) === 1) {
            @\unlink($tmpBase);
            return null;
        }
        @\unlink($tmpBase);

        if (@\file_put_contents($scriptPath, self::WINDOWS_PS1_UTF8_BOM . $script) === false) {
            @\unlink($scriptPath);
            return null;
        }

        return $scriptPath;
    }

    /**
     * @param array<int, array{key: string, command: string, process_name: string}> $launchItems
     * @return array<string, int>
     */
    private static function waitForManagedProcessLaunchBatch(
        array $launchItems,
        float $timeoutSeconds = 5.0,
        bool $allowNonChildOwnedTransition = false,
    ): array
    {
        if ($launchItems === []) {
            return [];
        }

        $pending = [];
        foreach ($launchItems as $item) {
            $key = (string)($item['key'] ?? '');
            $pendingItem = self::normalizeWindowsBatchPendingLaunchItem($item);
            if ($key === '' || $pendingItem === null) {
                continue;
            }
            $pending[$key] = $pendingItem;
        }

        if ($pending === []) {
            return [];
        }

        $resolved = [];
        $allowSystemScan = \in_array(\strtolower(\trim((string) Env::get(
            'system.processer.windows_batch_create_pid_resolution_system_scan',
            '0'
        ))), ['1', 'true', 'yes', 'on'], true);
        $startedAtNanoseconds = \hrtime(true);
        $deadlineNanoseconds = self::monotonicDeadlineFrom(
            $startedAtNanoseconds,
            \max(0.1, $timeoutSeconds),
        );
        $exactScanNotBeforeNanoseconds = self::monotonicDeadlineFrom(
            $startedAtNanoseconds,
            self::resolveWindowsBatchCreateTransitionScanDelay(
                $timeoutSeconds,
                $allowNonChildOwnedTransition,
            ),
        );
        $lastExactScanNanoseconds = 0;
        do {
            foreach ($pending as $key => $item) {
                // Fast path: WLS children register their own exact managed
                // identity. This is O(1) file/index lookup and avoids the very
                // slow Windows command-line scan in the startup hot path.
                $registeredRecord = self::getData($item['command']);
                $registeredPid = (int)($registeredRecord['pid'] ?? 0);
                if ($registeredPid > 0
                    && self::windowsBatchRegisteredPidCanResolveLaunchItem($registeredRecord, $item)
                    && self::isRunningByPid($registeredPid)
                ) {
                    $resolved[$key] = $registeredPid;
                    unset($pending[$key]);
                }
            }

            $nowNanoseconds = \hrtime(true);
            if ($pending !== []
                && $nowNanoseconds >= $exactScanNotBeforeNanoseconds
                && ($lastExactScanNanoseconds <= 0
                    || ($nowNanoseconds - $lastExactScanNanoseconds) >= 2_000_000_000)
            ) {
                $lastExactScanNanoseconds = $nowNanoseconds;
                foreach (self::findWindowsBatchTransitionPids(
                    $pending,
                    $allowNonChildOwnedTransition,
                ) as $key => $transitionPid) {
                    if (!isset($pending[$key]) || $transitionPid <= 0) {
                        continue;
                    }
                    $resolved[$key] = $transitionPid;
                    unset($pending[$key]);
                }
            }

            foreach ($pending as $key => $item) {
                if (!$allowSystemScan) {
                    continue;
                }

                foreach (self::getProcessIdsByName($item['process_name']) as $candidatePid) {
                    $candidatePid = (int) $candidatePid;
                    if ($candidatePid <= 0) {
                        continue;
                    }

                    if (!self::canOperateOnRegisteredPid(
                        $candidatePid,
                        $item['process_name'],
                        (string) $item['launch_id'],
                        $item['command']
                    )) {
                        continue;
                    }

                    $resolved[$key] = $candidatePid;
                    unset($pending[$key]);
                    break;
                }
            }

            if ($pending === []) {
                break;
            }

            \Weline\Framework\Runtime\SchedulerSystem::usleep(50_000);
        } while (\hrtime(true) < $deadlineNanoseconds);

        return $resolved;
    }

    /**
     * Preserve every field needed to authenticate a pending Windows launch.
     * In particular, detached Master uses exact argv rather than the
     * slot/lease child grammar; reducing the item to its display command makes
     * that launch permanently ineligible for broker-bound topology adoption.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null
     */
    private static function normalizeWindowsBatchPendingLaunchItem(array $item): ?array
    {
        $command = (string)($item['command'] ?? '');
        $processName = (string)($item['process_name'] ?? '');
        if ($command === '' || $processName === '') {
            return null;
        }

        $pending = [
            'command' => $command,
            'process_name' => $processName,
            'launch_id' => self::extractCommandLineArg($command, 'launch-id'),
            'child_owns_pid' => (bool)($item['child_owns_pid'] ?? false),
            'launcher_pid' => (int)($item['launcher_pid'] ?? 0),
            'topology_root_pid' => (int)($item['topology_root_pid'] ?? 0),
        ];
        if (!(bool)($item['exact_argv'] ?? false)) {
            return $pending;
        }

        $arguments = $item['argument_list'] ?? null;
        if (!\is_array($arguments) || !\array_is_list($arguments)) {
            return null;
        }
        $php = \trim((string)($item['php'] ?? ''));
        if ($php === '' || \str_contains($php, "\0")) {
            return null;
        }
        $pending['exact_argv'] = true;
        $pending['php'] = $php;
        $pending['argument_list'] = \array_values(\array_map('strval', $arguments));

        return $pending;
    }

    /**
     * @param array<string,mixed> $record
     * @param array{command:string,process_name:string,launch_id:string} $item
     */
    private static function windowsBatchRegisteredPidMatchesLaunchItem(array $record, array $item): bool
    {
        $expectedLaunchId = (string)$item['launch_id'];
        $recordedLaunchId = \trim((string)($record['launch_id'] ?? ''));
        $expectedProcessName = self::normalizeName((string)$item['process_name']);
        $recordedProcessName = self::getRecordedProcessName($record);
        $expectedPnameKey = self::buildPnameKey((string)$item['command']);
        $recordedPnameKey = (string)($record['pname_key'] ?? '');

        return $expectedLaunchId !== ''
            && $recordedLaunchId !== ''
            && \hash_equals($expectedLaunchId, $recordedLaunchId)
            && $expectedProcessName !== ''
            && $recordedProcessName !== ''
            && \hash_equals($expectedProcessName, $recordedProcessName)
            && $expectedPnameKey !== ''
            && $recordedPnameKey !== ''
            && \hash_equals($expectedPnameKey, $recordedPnameKey);
    }

    /**
     * A child-owned registration can be published by both the x64 transition
     * process and its durable execution leaf on Windows ARM64. The first row
     * is therefore evidence for discovery, not authority; only the exact
     * command/topology scan below may commit that PID. Native Windows reaches
     * the same scan as a unique exact-command process.
     *
     * @param array<string,mixed> $record
     * @param array{child_owns_pid?:bool,command:string,process_name:string,launch_id:string} $item
     */
    private static function windowsBatchRegisteredPidCanResolveLaunchItem(array $record, array $item): bool
    {
        if (!self::windowsBatchRegisteredPidMatchesLaunchItem($record, $item)) {
            return false;
        }
        if (!(bool)($item['child_owns_pid'] ?? false)) {
            return true;
        }

        $registeredPid = (int)($record['pid'] ?? 0);
        $launcherPid = (int)($item['launcher_pid'] ?? 0);
        return $registeredPid > 0
            && $launcherPid > 0
            && $registeredPid === $launcherPid;
    }

    /**
     * Resolve the unique live process created by the Windows ARM64 x64
     * emulation transition. This discovery never authorizes a signal: the
     * caller immediately binds the returned PID to the managed-child
     * credential ledger and its process-birth identity.
     *
     * @param array{command:string,process_name:string,launch_id:string} $item
     */
    private static function findWindowsBatchTransitionPid(array $item): int
    {
        $resolved = self::findWindowsBatchTransitionPids(['candidate' => $item]);

        return (int)($resolved['candidate'] ?? 0);
    }

    /**
     * Capture one Windows topology snapshot for the complete pending batch.
     * PowerShell/CIM startup dominates this path on ARM64 x64 emulation, so
     * serial per-child scans can exceed the shared startup deadline.
     *
     * @param array<string, array{command:string,process_name:string,launch_id:string,child_owns_pid?:bool}> $items
     * @return array<string,int>
     */
    private static function findWindowsBatchTransitionPids(
        array $items,
        bool $allowNonChildOwnedTransition = false,
    ): array {
        if (!self::isWindows() || $items === []) {
            return [];
        }

        $eligible = [];
        $processNames = [];
        foreach ($items as $key => $item) {
            if (!self::windowsBatchTransitionPidRequiresResolution(
                $item,
                $allowNonChildOwnedTransition,
            ) || !self::windowsBatchLiveCommandMatchesLaunchItem((string)$item['command'], $item)
            ) {
                continue;
            }
            $processName = \trim((string)$item['process_name']);
            if ($processName === '') {
                continue;
            }
            $eligible[(string)$key] = $item;
            $processNames[$processName] = true;
        }
        if ($eligible === []) {
            return [];
        }

        $topologyRootPids = [];
        foreach ($eligible as $item) {
            $launcherPid = (int)($item['launcher_pid'] ?? 0);
            if ($launcherPid > 0) {
                $topologyRootPids[$launcherPid] = true;
            }
            $topologyRootPid = (int)($item['topology_root_pid'] ?? 0);
            if ($topologyRootPid > 0) {
                $topologyRootPids[$topologyRootPid] = true;
            }
        }
        if ($allowNonChildOwnedTransition && $topologyRootPids === []) {
            return [];
        }

        $snapshot = self::getDriver()->findProcessTopologyByNames(
            \array_keys($processNames),
            \array_keys($topologyRootPids),
        );
        if ($snapshot === []) {
            return [];
        }

        return self::selectWindowsBatchTransitionPidsFromSnapshot(
            $eligible,
            $snapshot,
            $allowNonChildOwnedTransition,
        );
    }

    /**
     * @param array<string, array{command:string,process_name:string,launch_id:string}> $items
     * @param array<int, array{pid:int,parent_pid:int,command_line:string}> $snapshot
     * @return array<string,int>
     */
    private static function selectWindowsBatchTransitionPidsFromSnapshot(
        array $items,
        array $snapshot,
        bool $requireLauncherDescendant = false,
    ): array {
        $resolved = [];
        foreach ($items as $key => $item) {
            $matchedPids = [];
            $parentByPid = [];
            foreach ($snapshot as $row) {
                $pid = (int)($row['pid'] ?? 0);
                $parentPid = (int)($row['parent_pid'] ?? 0);
                $commandLine = (string)($row['command_line'] ?? '');
                if ($pid <= 0 || $parentPid < 0) {
                    continue;
                }
                $parentByPid[$pid] = $parentPid;
                if (self::windowsBatchLiveCommandMatchesLaunchItem($commandLine, $item)) {
                    $matchedPids[$pid] = $pid;
                }
            }

            if ($requireLauncherDescendant) {
                $launcherPid = (int)($item['launcher_pid'] ?? 0);
                $topologyRootPid = (int)($item['topology_root_pid'] ?? 0);
                if ($topologyRootPid <= 0) {
                    $topologyRootPid = $launcherPid;
                }
                if ($topologyRootPid <= 0) {
                    continue;
                }
                $matchedPids = \array_filter(
                    $matchedPids,
                    static fn(int $pid): bool => self::windowsBatchPidDescendsFromLauncher(
                        $pid,
                        $topologyRootPid,
                        $parentByPid,
                    ),
                );
            }

            $selected = self::selectWindowsBatchTransitionLeafPid(
                \array_values($matchedPids),
                $parentByPid,
            );
            if ($selected > 0) {
                $resolved[(string)$key] = $selected;
            }
        }

        return $resolved;
    }

    /** @param array<int,int> $parentByPid */
    private static function windowsBatchPidDescendsFromLauncher(
        int $pid,
        int $launcherPid,
        array $parentByPid,
    ): bool {
        $visited = [];
        while ($pid > 0 && !isset($visited[$pid])) {
            $visited[$pid] = true;
            $pid = (int)($parentByPid[$pid] ?? 0);
            if ($pid === $launcherPid) {
                return true;
            }
        }

        return false;
    }

    /**
     * An ARM64 x64-emulation transition can briefly expose both the original
     * process and an exact-command child. Only a unique deepest child is the
     * durable PHP process; unrelated duplicate identities remain ambiguous.
     *
     * @param list<int> $matchedPids
     * @param array<int,int> $parentByPid
     */
    private static function selectWindowsBatchTransitionLeafPid(array $matchedPids, array $parentByPid): int
    {
        $matched = [];
        foreach ($matchedPids as $pid) {
            $pid = (int)$pid;
            if ($pid > 0) {
                $matched[$pid] = true;
            }
        }
        if (\count($matched) < 2) {
            return \count($matched) === 1 ? (int)\array_key_first($matched) : 0;
        }

        $parentsWithMatchedChildren = [];
        $matchedEdges = 0;
        foreach (\array_keys($matched) as $pid) {
            $parentPid = (int)($parentByPid[$pid] ?? 0);
            if ($parentPid > 0 && isset($matched[$parentPid])) {
                $parentsWithMatchedChildren[$parentPid] = true;
                $matchedEdges++;
            }
        }
        if ($matchedEdges < 1) {
            return 0;
        }

        $leaves = \array_values(\array_filter(
            \array_keys($matched),
            static fn(int $pid): bool => !isset($parentsWithMatchedChildren[$pid]),
        ));

        return \count($leaves) === 1 ? (int)$leaves[0] : 0;
    }

    /**
     * @param array{command:string,process_name:string,launch_id:string} $item
     */
    private static function windowsBatchLiveCommandMatchesLaunchItem(string $liveCommand, array $item): bool
    {
        $expectedCommand = (string)$item['command'];
        if ($liveCommand === '' || $expectedCommand === '' || \str_contains($liveCommand, "\0")) {
            return false;
        }

        $masterIdentity = self::windowsBatchExactMasterArgvIdentity($item);
        if ($masterIdentity !== null) {
            $liveTokens = self::tokenizeCommandLineArguments($liveCommand);
            $startIndex = \array_search('server:start', $liveTokens, true);
            if (!\is_int($startIndex)
                || $startIndex < 1
                || !isset($liveTokens[$startIndex + 1])
                || !\in_array('--master-only', $liveTokens, true)
                || !\hash_equals($masterIdentity['instance'], $liveTokens[$startIndex + 1])
                || \strcasecmp(
                    \str_replace('/', '\\', $masterIdentity['script']),
                    \str_replace('/', '\\', $liveTokens[$startIndex - 1]),
                ) !== 0
            ) {
                return false;
            }

            return \hash_equals(
                $masterIdentity['name'],
                self::extractCommandLineArg($liveCommand, 'name'),
            ) && \hash_equals(
                $masterIdentity['launch_id'],
                self::extractCommandLineArg($liveCommand, 'launch-id'),
            );
        }

        $sidecarIdentity = self::windowsBatchExactSharedSidecarArgvIdentity($item);
        if ($sidecarIdentity !== null) {
            $liveTokens = self::tokenizeCommandLineArguments($liveCommand);
            $expectedTokens = [$sidecarIdentity['php'], ...$sidecarIdentity['arguments']];
            if (\count($liveTokens) !== \count($expectedTokens)) {
                return false;
            }

            $scriptTokenIndex = $sidecarIdentity['script_index'] + 1;
            foreach ($expectedTokens as $index => $expectedToken) {
                $actualToken = (string)($liveTokens[$index] ?? '');
                if ($index === 0 || $index === $scriptTokenIndex) {
                    if (\strcasecmp(
                        \str_replace('/', '\\', $expectedToken),
                        \str_replace('/', '\\', $actualToken),
                    ) !== 0) {
                        return false;
                    }
                    continue;
                }
                if (!\hash_equals($expectedToken, $actualToken)) {
                    return false;
                }
            }

            return true;
        }

        $requiredArguments = [
            'name',
            'launch-id',
            'slot-id',
            'lease-id',
            'epoch',
            'master-pid',
        ];
        foreach ($requiredArguments as $argument) {
            $expected = self::extractCommandLineArg($expectedCommand, $argument);
            $actual = self::extractCommandLineArg($liveCommand, $argument);
            if ($expected === '' || $actual === '' || !\hash_equals($expected, $actual)) {
                return false;
            }
        }

        // WLS child commands do not share one synthetic instance option:
        // sidecars use --instance-name, the Dispatcher carries
        // --windows-listener-wls-instance, and Workers bind the instance in
        // their canonical --name. Compare every instance option actually
        // present in the submitted command without requiring one that the
        // child protocol never emits.
        foreach (['instance-name', 'windows-listener-wls-instance', 'bootstrap-instance'] as $argument) {
            $expected = self::extractCommandLineArg($expectedCommand, $argument);
            if ($expected === '') {
                continue;
            }
            $actual = self::extractCommandLineArg($liveCommand, $argument);
            if ($actual === '' || !\hash_equals($expected, $actual)) {
                return false;
            }
        }

        return \hash_equals(
            self::normalizeName((string)$item['process_name']),
            self::normalizeName(self::extractCommandLineArg($liveCommand, 'name')),
        ) && \hash_equals(
            (string)$item['launch_id'],
            self::extractCommandLineArg($liveCommand, 'launch-id'),
        );
    }

    /**
     * Launch a visible Windows console for frontend workers without routing
     * through cmd.exe, then poll by command-line identity if PID echo is delayed.
     */
    private static function createWindowsForeground(string $pname, bool $enableLog, array $availableFunctions): int
    {
        if (empty($availableFunctions['proc_open'])) {
            if ($enableLog) {
                self::setOutput($pname, "[ERROR] windows foreground launch requires proc_open to bypass cmd.exe" . PHP_EOL, true);
            }

            return 0;
        }

        [$phpBinary, $arguments] = self::splitPhpCommandForStartProcess($pname);
        $windowTitle = self::resolveWindowsForegroundWindowTitle($pname);
        $result = self::launchWindowsForegroundPhpProcess($phpBinary, $arguments, BP, $windowTitle);
        $directPid = (int) ($result['pid'] ?? 0);
        if ($directPid > 0) {
            return self::setPid($pname, $directPid);
        }

        $phpPid = self::waitForManagedProcessLaunch($pname, 5.0);
        if ($phpPid > 0) {
            return self::setPid($pname, $phpPid);
        }
        if ($enableLog && (string) ($result['error'] ?? '') !== '') {
            self::setOutput($pname, "[WARN] windows foreground direct launch failed: " . (string) $result['error'] . PHP_EOL, true);
        }

        return 0;
    }

    /**
     * Windows：将命令行中的 PHP_BINARY（常为 GBK）替换为 UTF-8，避免混编码导致 json_encode 失败。
     */
    private static function normalizeWindowsCommandLineEncoding(string $command): string
    {
        if (!self::isWindows() || $command === '') {
            return $command;
        }

        $phpBinary = \defined('PHP_BINARY') ? (string) PHP_BINARY : '';
        if ($phpBinary === '') {
            return $command;
        }

        $phpUtf8 = self::normalizeWindowsPathForUtf8Script($phpBinary);
        if ($phpUtf8 === $phpBinary) {
            return $command;
        }

        return \str_replace(
            ['"' . $phpBinary . '"', $phpBinary],
            ['"' . $phpUtf8 . '"', $phpUtf8],
            $command
        );
    }

    private static function resolveWindowsPhpBinary(): string
    {
        static $resolved = null;
        if ($resolved === null) {
            $resolved = self::normalizeWindowsPathForUtf8Script(
                \defined('PHP_BINARY') ? (string) PHP_BINARY : 'php'
            );
        }

        return $resolved;
    }

    /**
     * Windows：PHP_BINARY 等系统 API 返回的路径常为 ANSI（如 CP936），
     * 而 .ps1 以 UTF-8 BOM 写出；不转换会导致 Start-Process 找不到 php.exe。
     */
    private static function normalizeWindowsPathForUtf8Script(string $value): string
    {
        if (!self::isWindows() || $value === '') {
            return $value;
        }

        if (\function_exists('mb_check_encoding') && \mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (\function_exists('mb_convert_encoding')) {
            $converted = \mb_convert_encoding($value, 'UTF-8', 'CP936');
            if (\is_string($converted) && $converted !== '') {
                return $converted;
            }
        }

        if (\function_exists('iconv')) {
            $converted = \iconv('CP936', 'UTF-8//IGNORE', $value);
            if (\is_string($converted) && $converted !== '') {
                return $converted;
            }
        }

        return $value;
    }

    private static function normalizeWindowsStartProcessValue(string $value): string
    {
        $value = self::normalizeWindowsPathForUtf8Script($value);
        if (!self::isWindows() || $value === '') {
            return $value;
        }

        if (\preg_match('/^([A-Za-z]):\\\\/', $value, $matches) !== 1) {
            return $value;
        }

        $valueDrive = \strtoupper((string) $matches[1]);
        $bpDrive = '';
        if (\defined('BP') && \preg_match('/^([A-Za-z]):\\\\/', (string) BP, $bpMatches) === 1) {
            $bpDrive = \strtoupper((string) $bpMatches[1]);
        }
        if ($bpDrive === '' || $valueDrive !== $bpDrive) {
            return $value;
        }

        $remoteRoot = self::resolveWindowsMappedDriveRemoteRoot($valueDrive);
        if ($remoteRoot === '') {
            return $value;
        }
        if (\str_starts_with($remoteRoot, '\\') && !\str_starts_with($remoteRoot, '\\\\')) {
            $remoteRoot = '\\' . $remoteRoot;
        }

        return \rtrim($remoteRoot, '\\/') . \substr($value, 2);
    }

    private static function resolveWindowsMappedDriveRemoteRoot(string $drive): string
    {
        static $cache = [];

        $drive = \strtoupper(\substr(\trim($drive), 0, 1));
        if ($drive === '' || !\preg_match('/^[A-Z]$/', $drive)) {
            return '';
        }
        if (\array_key_exists($drive, $cache)) {
            return $cache[$drive];
        }

        $cache[$drive] = '';
        $disabledFunctions = \array_map('trim', \explode(',', \ini_get('disable_functions') ?: ''));
        if (!\function_exists('exec') || \in_array('exec', $disabledFunctions, true)) {
            return '';
        }

        $lines = [];
        $exitCode = 1;
        @\exec('cmd.exe /d /c net use ' . $drive . ': 2>NUL', $lines, $exitCode);
        if ($lines === []) {
            return '';
        }

        foreach ($lines as $line) {
            if (\preg_match('/(\\\\\\\\[^\s]+)/u', (string) $line, $matches) === 1) {
                $cache[$drive] = \rtrim((string) $matches[1], '\\/');
                break;
            }
        }

        return $cache[$drive];
    }

    /**
     * PowerShell 单引号字符串字面量（值内单引号加倍）。
     */
    private static function toPowerShellSingleQuoted(string $value): string
    {
        $value = self::normalizeWindowsStartProcessValue($value);

        return "'" . \str_replace("'", "''", $value) . "'";
    }

    private static function quoteWindowsCommandLineArg(string $argument): string
    {
        if ($argument === '') {
            return '""';
        }

        if (!\preg_match('/[\s"]/', $argument)) {
            return $argument;
        }

        $quoted = '"';
        $slashes = 0;
        $length = \strlen($argument);
        for ($i = 0; $i < $length; $i++) {
            $char = $argument[$i];
            if ($char === '\\') {
                $slashes++;
                continue;
            }
            if ($char === '"') {
                $quoted .= \str_repeat('\\', ($slashes * 2) + 1) . '"';
                $slashes = 0;
                continue;
            }
            if ($slashes > 0) {
                $quoted .= \str_repeat('\\', $slashes);
                $slashes = 0;
            }
            $quoted .= $char;
        }
        if ($slashes > 0) {
            $quoted .= \str_repeat('\\', $slashes * 2);
        }

        return $quoted . '"';
    }

    /**
     * @param list<string> $argv
     */
    private static function buildWindowsCommandLineFromArgv(array $argv): string
    {
        return \implode(' ', \array_map(
            static fn (string $argument): string => self::quoteWindowsCommandLineArg($argument),
            $argv
        ));
    }

    /**
     * @param list<string> $values
     */
    private static function buildPowerShellArrayLiteral(array $values): string
    {
        if ($values === []) {
            return '@()';
        }

        return "@(\n"
            . \implode(",\n", \array_map(
                static fn (string $value): string => '    ' . self::toPowerShellSingleQuoted($value),
                $values
            ))
            . "\n)";
    }

    /**
     * 生成使用 Start-Process -ArgumentList @(...) 的启动脚本（UTF-8 BOM），供 {@see createWindowsDetachedPhpArgv} 使用。
     *
     * @param list<string> $argv
     */
    private static function writeWindowsStartScriptArgv(
        array $argv,
        string $workingDir,
        ?string $outputPath = null,
        ?string $errorPath = null,
    ): ?string
    {
        if (\count($argv) < 2) {
            return null;
        }

        $argv = \array_map(
            static fn (string $argument): string => self::resolveWindowsPersistentPath($argument),
            $argv
        );
        $projectWorkingDir = self::resolveWindowsPersistentPath($workingDir);
        $workingDir = self::resolveWindowsStartProcessWorkingDirectory($projectWorkingDir);
        $outputPath = $outputPath === null ? '' : self::resolveWindowsPersistentPath($outputPath);
        $errorPath = $errorPath === null ? '' : self::resolveWindowsPersistentPath($errorPath);
        $redirectScript = '';
        if ($outputPath !== '') {
            $redirectScript .= "\n    \$startArgs.RedirectStandardOutput = "
                . self::toPowerShellSingleQuoted($outputPath);
        }
        if ($errorPath !== '') {
            $redirectScript .= "\n    \$startArgs.RedirectStandardError = "
                . self::toPowerShellSingleQuoted($errorPath);
        }
        $template = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$phpExe = __PHP__
$wd = __WD__
$env:WELINE_START_PROCESS_CWD = __PROJECT_WD__
$argList = __ARGS__
try {
    Set-Location -LiteralPath $wd -ErrorAction Stop
} catch {
    [Console]::Error.WriteLine("Failed to set working directory: $($_.Exception.Message)")
    exit 1
}
try {
    $startArgs = @{
        FilePath = $phpExe
        WorkingDirectory = $wd
        WindowStyle = 'Hidden'
        PassThru = $true
        ErrorAction = 'Stop'
    }
    if ($argList.Count -gt 0) {
        $startArgs.ArgumentList = $argList
    }__REDIRECTS__
    $process = Start-Process @startArgs
    if ($null -ne $process -and [int]$process.Id -gt 0) {
        [Console]::Out.WriteLine([string]$process.Id)
        exit 0
    }
    [Console]::Error.WriteLine('Start-Process did not return a process id')
    exit 1
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
}
POWERSHELL;

        $script = \str_replace(
            ['__PHP__', '__WD__', '__PROJECT_WD__', '__ARGS__', '__REDIRECTS__'],
            [
                self::toPowerShellSingleQuoted((string) $argv[0]),
                self::toPowerShellSingleQuoted($workingDir),
                self::toPowerShellSingleQuoted($projectWorkingDir),
                self::buildPowerShellArrayLiteral(\array_map('strval', \array_slice($argv, 1))),
                $redirectScript,
            ],
            $template
        );

        $tmpBase = \tempnam(\sys_get_temp_dir(), 'weline-start-argv-');
        if ($tmpBase === false || $tmpBase === '') {
            return null;
        }

        $scriptPath = $tmpBase . '.ps1';
        @\unlink($tmpBase);

        if (@\file_put_contents($scriptPath, self::WINDOWS_PS1_UTF8_BOM . $script) === false) {
            @\unlink($scriptPath);

            return null;
        }

        return $scriptPath;
    }

    private static function writeWindowsStartScript(string $phpBinary, string $arguments, string $workingDir): ?string
    {
        $phpBinary = self::resolveWindowsPersistentPath($phpBinary);
        $argumentList = \array_map(
            static fn (string $argument): string => self::resolveWindowsPersistentPath($argument),
            self::tokenizeCommandLineArguments($arguments)
        );
        $arguments = self::buildWindowsCommandLineFromArgv($argumentList);
        $projectWorkingDir = self::resolveWindowsPersistentPath($workingDir);
        $workingDir = self::resolveWindowsStartProcessWorkingDirectory($projectWorkingDir);
        $template = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$phpExe = __PHP__
$wd = __WD__
$env:WELINE_START_PROCESS_CWD = __PROJECT_WD__
$arguments = __ARGUMENTS__
try {
    Set-Location -LiteralPath $wd -ErrorAction Stop
} catch {
    [Console]::Error.WriteLine("Failed to set working directory: $($_.Exception.Message)")
    exit 1
}
try {
    $startArgs = @{
        FilePath = $phpExe
        WorkingDirectory = $wd
        WindowStyle = 'Hidden'
        PassThru = $true
        ErrorAction = 'Stop'
    }
    if ($arguments -ne '') {
        $startArgs.ArgumentList = $arguments
    }
    $process = Start-Process @startArgs
    if ($null -ne $process -and [int]$process.Id -gt 0) {
        [Console]::Out.WriteLine([string]$process.Id)
        exit 0
    }
    [Console]::Error.WriteLine('Start-Process did not return a process id')
    exit 1
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
}
POWERSHELL;

        $script = \str_replace(
            ['__PHP__', '__WD__', '__PROJECT_WD__', '__ARGUMENTS__'],
            [
                self::toPowerShellSingleQuoted($phpBinary),
                self::toPowerShellSingleQuoted($workingDir),
                self::toPowerShellSingleQuoted($projectWorkingDir),
                self::toPowerShellSingleQuoted(\trim($arguments)),
            ],
            $template
        );

        $tmpBase = \tempnam(\sys_get_temp_dir(), 'weline-start-');
        if ($tmpBase === false || $tmpBase === '') {
            return null;
        }

        $scriptPath = $tmpBase . '.ps1';
        @\unlink($tmpBase);

        if (@\file_put_contents($scriptPath, self::WINDOWS_PS1_UTF8_BOM . $script) === false) {
            @\unlink($scriptPath);
            return null;
        }

        return $scriptPath;
    }

    /**
     * @param list<string> $arguments
     */
    private static function writeWindowsForegroundPhpStartScript(
        string $phpBinary,
        array $arguments,
        string $workingDir,
        string $windowTitle = ''
    ): ?string {
        $windowTitle = self::normalizeWindowsForegroundWindowTitle($windowTitle);
        $phpBinary = self::resolveWindowsPersistentPath($phpBinary);
        $arguments = \array_map(
            static fn (string $argument): string => self::resolveWindowsPersistentPath($argument),
            $arguments
        );
        $projectWorkingDir = self::resolveWindowsPersistentPath($workingDir);
        $workingDir = self::resolveWindowsStartProcessWorkingDirectory($projectWorkingDir);
        $argList = self::buildPowerShellArrayLiteral($arguments);
        $template = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$phpExe = __PHP__
$wd = __WD__
$env:WELINE_START_PROCESS_CWD = __PROJECT_WD__
$windowTitle = __WINDOW_TITLE__
$argList = __ARGS__
try {
    if ($windowTitle -ne '') {
        $Host.UI.RawUI.WindowTitle = $windowTitle
    }
} catch {
}
try {
    Set-Location -LiteralPath $wd -ErrorAction Stop
} catch {
    [Console]::Error.WriteLine("Failed to set working directory: $($_.Exception.Message)")
    exit 1
}
$startArgs = @{
    FilePath = $phpExe
    WorkingDirectory = $wd
    WindowStyle = 'Normal'
    PassThru = $true
    ErrorAction = 'Stop'
}
if ($argList.Count -gt 0) {
    $startArgs.ArgumentList = $argList
}
try {
    $p = Start-Process @startArgs
    [Console]::Out.WriteLine([string]$p.Id)
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
}
POWERSHELL;

        $script = \str_replace(
            ['__PHP__', '__WD__', '__PROJECT_WD__', '__WINDOW_TITLE__', '__ARGS__'],
            [
                self::toPowerShellSingleQuoted($phpBinary),
                self::toPowerShellSingleQuoted($workingDir),
                self::toPowerShellSingleQuoted($projectWorkingDir),
                self::toPowerShellSingleQuoted($windowTitle),
                $argList,
            ],
            $template
        );

        $tmpBase = \tempnam(\sys_get_temp_dir(), 'weline-foreground-php-');
        if ($tmpBase === false || $tmpBase === '') {
            return null;
        }

        $startScriptPath = $tmpBase . '.ps1';
        @\unlink($tmpBase);

        if (@\file_put_contents($startScriptPath, self::WINDOWS_PS1_UTF8_BOM . $script) === false) {
            @\unlink($startScriptPath);
            return null;
        }

        return $startScriptPath;
    }

    /**
     * @return array{pid:int,error:string}
     */
    private static function launchWindowsForegroundPhpProcess(
        string $phpBinary,
        string $arguments,
        string $workingDir,
        string $windowTitle = ''
    ): array {
        $argv = self::tokenizeCommandLineArguments($arguments);
        $startScriptPath = self::writeWindowsForegroundPhpStartScript($phpBinary, $argv, $workingDir, $windowTitle);
        if ($startScriptPath === null) {
            return ['pid' => 0, 'error' => 'failed to prepare foreground php start script'];
        }

        $descriptorspec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $lastError = null;
        \set_error_handler(static function ($type, $msg) use (&$lastError): bool {
            $lastError = $msg;

            return true;
        });
        try {
            $psProcess = \proc_open(
                self::buildWindowsPowerShellProcOpenCommand($startScriptPath),
                $descriptorspec,
                $psPipes,
                $workingDir,
                null,
                ['bypass_shell' => true]
            );
        } finally {
            \restore_error_handler();
        }

        $pid = 0;
        $output = '';
        $stderr = '';
        if (\is_resource($psProcess)) {
            if (isset($psPipes[0])) {
                @\fclose($psPipes[0]);
            }
            if (isset($psPipes[1])) {
                @\stream_set_blocking($psPipes[1], false);
            }
            if (isset($psPipes[2])) {
                @\stream_set_blocking($psPipes[2], false);
            }

            $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), 0.5);
            while (\hrtime(true) < $deadlineNanoseconds) {
                if (isset($psPipes[1])) {
                    $chunk = @\fread($psPipes[1], 512);
                    if (\is_string($chunk) && $chunk !== '') {
                        $output .= $chunk;
                    }
                }
                if (isset($psPipes[2])) {
                    $chunkErr = @\fread($psPipes[2], 512);
                    if (\is_string($chunkErr) && $chunkErr !== '') {
                        $stderr .= $chunkErr;
                    }
                }
                if (\str_contains($output, "\n")) {
                    break;
                }
                $status = @\proc_get_status($psProcess);
                if (($status['running'] ?? false) !== true) {
                    break;
                }
                \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
            }

            $output = \trim(self::normalizeWindowsPowerShellPipeOutput($output));
            $output = \preg_replace('/^\xEF\xBB\xBF/', '', $output) ?? $output;
            $stderr = \trim(self::normalizeWindowsPowerShellPipeOutput($stderr));
            foreach (\preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
                $line = \trim((string) $line);
                if ($line !== '' && \ctype_digit($line) && (int) $line > 0) {
                    $pid = (int) $line;
                    break;
                }
            }

            if (isset($psPipes[1])) {
                @\fclose($psPipes[1]);
            }
            if (isset($psPipes[2])) {
                @\fclose($psPipes[2]);
            }
            $status = @\proc_get_status($psProcess);
            self::finishWindowsDetachedHelperProcess($psProcess, $status);
        }

        @\unlink($startScriptPath);

        $error = \trim(\implode(' | ', \array_filter([
            (string) $lastError,
            $stderr,
        ], static fn (string $value): bool => $value !== '')));
        if ($error === '' && $pid <= 0) {
            $error = 'no pid returned';
        }

        return ['pid' => $pid, 'error' => $error];
    }

    private static function waitForManagedProcessLaunch(string $pname, float $timeoutSeconds = 5.0): int
    {
        $deadlineNanoseconds = self::monotonicDeadlineFrom(
            \hrtime(true),
            \max(0.1, $timeoutSeconds),
        );
        $processName = self::extractCommandLineArg($pname, 'name');
        $launchId = self::extractCommandLineArg($pname, 'launch-id');
        do {
            if ($processName !== '') {
                foreach (self::getProcessIdsByName($processName) as $candidatePid) {
                    $candidatePid = (int) $candidatePid;
                    if ($candidatePid <= 0) {
                        continue;
                    }

                    if (self::canOperateOnRegisteredPid($candidatePid, $processName, $launchId, $pname)) {
                        return self::setPid($pname, $candidatePid);
                    }
                }
            }

            $pid = self::getPid($pname);
            if ($pid > 0) {
                return $pid;
            }

            \Weline\Framework\Runtime\SchedulerSystem::usleep(100_000);
        } while (\hrtime(true) < $deadlineNanoseconds);

        return 0;
    }

    private static function normalizeWindowsForegroundWindowTitle(string $windowTitle): string
    {
        $windowTitle = \trim(\str_replace(["\r", "\n"], ' ', $windowTitle));
        if ($windowTitle === '') {
            return 'weline-process';
        }

        $windowTitle = (string) \preg_replace('/[^A-Za-z0-9._-]+/', '-', $windowTitle);
        $windowTitle = \trim($windowTitle, '-');

        return $windowTitle !== '' ? $windowTitle : 'weline-process';
    }

    private static function resolveWindowsForegroundWindowTitle(string $pname): string
    {
        $windowTitle = self::extractCommandLineArg($pname, 'window-title');
        if ($windowTitle === '') {
            $windowTitle = self::extractCommandLineArg($pname, 'name');
        }
        if ($windowTitle === '') {
            $windowTitle = self::generateProcessName($pname);
        }

        return self::normalizeWindowsForegroundWindowTitle($windowTitle);
    }

    private static function escapePowerShellLiteral(string $value): string
    {
        return \str_replace("'", "''", $value);
    }

    private static function resolveWindowsStartProcessPidEchoTimeout(): float
    {
        $configured = (float) (Env::get('system.processer.windows_start_process_pid_echo_timeout_sec', 0) ?? 0);
        if ($configured > 0.0) {
            return \max(0.2, \min(5.0, $configured));
        }

        return 2.0;
    }

    /**
     * Null device path for proc_open/fopen descriptors.
     *
     * Plain `NUL` is resolved relative to the current working directory by PHP on
     * UNC/Parallels shared folders and fails with "No such file or directory".
     * The device-namespace form `\\.\NUL` stays absolute.
     */
    public static function resolveNullDevice(): string
    {
        if (!self::isWindows()) {
            return '/dev/null';
        }

        return '\\\\.\\NUL';
    }

    private static function resolveWindowsHelperWorkingDirectory(): ?string
    {
        if (!self::isWindows()) {
            return BP;
        }

        foreach ([\sys_get_temp_dir(), (string) \getenv('TEMP'), (string) \getenv('TMP'), (string) \getenv('SystemRoot')] as $candidate) {
            $candidate = \rtrim(\trim($candidate), '\\/');
            if ($candidate !== '' && @\is_dir($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function buildWindowsPowerShellProcOpenCommand(string $scriptPath): array
    {
        return [
            self::resolveWindowsPowerShellExecutable(),
            '-NoProfile',
            '-NonInteractive',
            '-ExecutionPolicy',
            'Bypass',
            '-File',
            $scriptPath,
        ];
    }

    private static function writeWindowsWmiBatchSubmitterScript(
        string $brokerScriptPath,
        string $batchId,
        string $submissionPath,
        string $workingDirectory,
    ): ?string {
        $script = self::buildWindowsWmiBatchSubmitterScript(
            $brokerScriptPath,
            $batchId,
            $submissionPath,
            $workingDirectory,
        );
        if ($script === null) {
            return null;
        }

        $tmpBase = \tempnam(\sys_get_temp_dir(), 'weline-wmi-submit-');
        if (!\is_string($tmpBase) || $tmpBase === '') {
            return null;
        }
        $scriptPath = $tmpBase . '.vbs';
        @\unlink($tmpBase);
        if (@\file_put_contents($scriptPath, $script) === false) {
            @\unlink($scriptPath);
            return null;
        }

        return $scriptPath;
    }

    private static function buildWindowsWmiBatchSubmitterScript(
        string $brokerScriptPath,
        string $batchId,
        string $submissionPath,
        string $workingDirectory,
    ): ?string {
        if (\preg_match('/^[a-f0-9]{32}$/D', $batchId) !== 1) {
            return null;
        }
        foreach ([$brokerScriptPath, $submissionPath, $workingDirectory] as $value) {
            if ($value === '' || \preg_match('/[\r\n\0]/', $value) === 1) {
                return null;
            }
        }

        $powerShell = self::resolveWindowsPowerShellExecutable();
        if ($powerShell === '' || \preg_match('/[\r\n\0]/', $powerShell) === 1) {
            return null;
        }
        $commandLine = self::buildWindowsCommandLineFromArgv([
            $powerShell,
            '-NoProfile',
            '-NonInteractive',
            '-ExecutionPolicy',
            'Bypass',
            '-File',
            $brokerScriptPath,
            self::WINDOWS_ISOLATED_BATCH_MARKER,
            self::WINDOWS_ISOLATED_BATCH_ID_PREFIX . $batchId,
        ]);

        $batch = self::toWindowsVbsStringLiteral($batchId);
        $submission = self::toWindowsVbsStringLiteral($submissionPath);
        $command = self::toWindowsVbsStringLiteral($commandLine);
        $working = self::toWindowsVbsStringLiteral($workingDirectory);
        $marker = self::toWindowsVbsStringLiteral('WELINE_ISOLATED_SUBMIT');

        return \implode("\r\n", [
            'Option Explicit',
            'Dim processClass, brokerPid, returnValue, fso, outputFile, submissionLine',
            'Dim commandLine, workingDirectory, submissionPath, batchId',
            'commandLine = ' . $command,
            'workingDirectory = ' . $working,
            'submissionPath = ' . $submission,
            'batchId = ' . $batch,
            'brokerPid = 0',
            'returnValue = 1',
            'On Error Resume Next',
            'Set processClass = GetObject("winmgmts:\\\\.\\root\\cimv2:Win32_Process")',
            'If Err.Number = 0 Then',
            '    returnValue = processClass.Create(commandLine, workingDirectory, Null, brokerPid)',
            'End If',
            'If Err.Number <> 0 Or returnValue <> 0 Or brokerPid <= 0 Then',
            '    submissionLine = batchId & vbTab & "failed" & vbTab & "0"',
            '    Set fso = CreateObject("Scripting.FileSystemObject")',
            '    Set outputFile = fso.CreateTextFile(submissionPath, True, False)',
            '    If Err.Number = 0 Then outputFile.Write submissionLine',
            '    If Err.Number = 0 Then outputFile.Close',
            '    WScript.Quit 1',
            'End If',
            'submissionLine = batchId & vbTab & "committed" & vbTab & CStr(brokerPid)',
            'Set fso = CreateObject("Scripting.FileSystemObject")',
            'Set outputFile = fso.CreateTextFile(submissionPath, True, False)',
            'If Err.Number = 0 Then outputFile.Write submissionLine',
            'If Err.Number = 0 Then outputFile.Close',
            'WScript.Echo ' . $marker . ' & vbTab & batchId & vbTab & CStr(brokerPid)',
            'WScript.Quit 0',
            '',
        ]);
    }

    /** @return list<string> */
    private static function buildWindowsCscriptProcOpenCommand(string $scriptPath): array
    {
        return [
            self::resolveWindowsCscriptExecutable(),
            '//B',
            '//NoLogo',
            '//T:5',
            $scriptPath,
        ];
    }

    private static function resolveWindowsCscriptExecutable(): string
    {
        if (!self::isWindows()) {
            return 'cscript';
        }

        $systemRoot = \rtrim((string)(\getenv('SystemRoot') ?: \getenv('windir') ?: 'C:\\Windows'), '\\/');
        foreach ([
            $systemRoot . '\\Sysnative\\cscript.exe',
            $systemRoot . '\\System32\\cscript.exe',
            $systemRoot . '\\SysWOW64\\cscript.exe',
        ] as $candidate) {
            if (\is_file($candidate)) {
                return $candidate;
            }
        }

        return 'cscript.exe';
    }

    private static function toWindowsVbsStringLiteral(string $value): string
    {
        return '"' . \str_replace('"', '""', $value) . '"';
    }

    private static function resolveWindowsPowerShellExecutable(): string
    {
        if (!self::isWindows()) {
            return 'powershell';
        }

        $systemRoot = \rtrim((string) (\getenv('SystemRoot') ?: \getenv('windir') ?: 'C:\\Windows'), '\\/');
        $candidates = [
            $systemRoot . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe',
            $systemRoot . '\\Sysnative\\WindowsPowerShell\\v1.0\\powershell.exe',
            $systemRoot . '\\SysWOW64\\WindowsPowerShell\\v1.0\\powershell.exe',
            $systemRoot . '\\System32\\powershell.exe',
        ];

        $path = (string) \getenv('PATH');
        if ($path !== '') {
            foreach (\explode(PATH_SEPARATOR, $path) as $directory) {
                $directory = \trim($directory, " \t\n\r\0\x0B\"'");
                if ($directory !== '') {
                    $candidates[] = \rtrim($directory, '\\/') . '\\powershell.exe';
                    $candidates[] = \rtrim($directory, '\\/') . '\\powershell';
                }
            }
        }

        foreach (\array_unique($candidates) as $candidate) {
            if (\is_file($candidate)) {
                return $candidate;
            }
        }

        return 'powershell';
    }

    /**
     * @param resource $process
     */
    private static function rememberWindowsDetachedBatchHelper(
        $process,
        string $scriptPath,
        string $resultPath,
        string $errorPath,
        string $stdoutPath = '',
        array $launchItems = [],
        bool $isolateParentHandles = false,
        string $isolatedBatchId = '',
        int $isolatedBrokerPid = 0,
        string $isolatedSubmissionState = 'not_required',
        string $submitterScriptPath = ''
    ): void
    {
        if (!\is_resource($process)) {
            return;
        }

        self::registerWindowsDetachedBatchHelperShutdown();
        self::$windowsDetachedBatchHelpers[] = [
            'process' => $process,
            'started_at' => \hrtime(true) / 1_000_000_000,
            'script_path' => $scriptPath,
            'result_path' => $resultPath,
            'error_path' => $errorPath,
            'stdout_path' => $stdoutPath,
            'launch_items' => $launchItems,
            'isolate_parent_handles' => $isolateParentHandles,
            'isolated_batch_id' => $isolatedBatchId,
            'isolated_broker_pid' => $isolatedBrokerPid,
            'isolated_submission_state' => $isolatedSubmissionState,
            'submitter_script_path' => $submitterScriptPath,
        ];
    }

    private static function registerWindowsDetachedBatchHelperShutdown(): void
    {
        if (self::$windowsDetachedBatchHelperShutdownRegistered) {
            return;
        }

        self::$windowsDetachedBatchHelperShutdownRegistered = true;
        \register_shutdown_function(static function (): void {
            self::reapWindowsDetachedBatchHelpers(true);
        });
    }

    private static function reapWindowsDetachedBatchHelpers(bool $force = false): void
    {
        if (self::$windowsDetachedBatchHelpers === []) {
            return;
        }

        $nowNanoseconds = \hrtime(true);
        $now = $nowNanoseconds / 1_000_000_000;
        $helperTtlSeconds = self::resolveWindowsDetachedBatchHelperTtl();
        $forceDeadlineNanoseconds = $force
            ? self::monotonicDeadlineFrom($nowNanoseconds, 0.1)
            : null;
        foreach (self::$windowsDetachedBatchHelpers as $key => $helper) {
            $age = \max(0.0, $now - (float)($helper['started_at'] ?? $now));
            if ((bool)($helper['isolate_parent_handles'] ?? false)
                && (string)($helper['isolated_submission_state'] ?? '') === 'ambiguous'
            ) {
                $resolvedBrokerPid = self::findWindowsIsolatedBatchBrokerPid(
                    (string)($helper['isolated_batch_id'] ?? ''),
                    (string)($helper['script_path'] ?? '')
                );
                if ($resolvedBrokerPid > 0) {
                    $helper['isolated_broker_pid'] = $resolvedBrokerPid;
                    self::$windowsDetachedBatchHelpers[$key]['isolated_broker_pid'] = $resolvedBrokerPid;
                }
                if (!$force && $age < $helperTtlSeconds) {
                    continue;
                }
            }


            if ((bool)($helper['isolate_parent_handles'] ?? false)) {
                if (!$force && $age < $helperTtlSeconds) {
                    continue;
                }

                // Never split identity observation and termination across raw
                // PID operations. Unknown HANDLE/identity state is retained so
                // a recycled PID cannot authorize cleanup or a signal.
                if (!self::terminateWindowsIsolatedBatchBrokerByHandle($helper)) {
                    continue;
                }
            }


            $process = $helper['process'] ?? null;
            if (!\is_resource($process)) {
                self::recordCompletedWindowsDetachedHelperPids($helper);
                self::flushWindowsDetachedBatchHelperDiagnostics($helper, 'complete');
                self::cleanupWindowsDetachedBatchHelperFiles($helper);
                unset(self::$windowsDetachedBatchHelpers[$key]);
                continue;
            }

            $status = @\proc_get_status($process);
            if (($status['running'] ?? false) === true) {
                $age = \max(0.0, $now - (float) ($helper['started_at'] ?? $now));
                if (!$force && $age < $helperTtlSeconds) {
                    continue;
                }

                $lastTerminateAt = (float) ($helper['termination_requested_at'] ?? 0.0);
                if ($force || $lastTerminateAt <= 0.0 || ($now - $lastTerminateAt) >= 0.1) {
                    @\proc_terminate($process);
                    self::$windowsDetachedBatchHelpers[$key]['termination_requested_at']
                        = \hrtime(true) / 1_000_000_000;
                }
                $status = @\proc_get_status($process);

                if ($force) {
                    while (($status['running'] ?? false) === true
                        && \hrtime(true) < $forceDeadlineNanoseconds
                    ) {
                        \Weline\Framework\Runtime\SchedulerSystem::usleep(10_000);
                        $status = @\proc_get_status($process);
                    }
                }

                // A termination request stops the helper from launching more
                // children. Keep its files/resource until exit is observable so
                // late PID rows and diagnostics are not destroyed prematurely.
                if (($status['running'] ?? false) === true) {
                    continue;
                }
            }

            self::recordCompletedWindowsDetachedHelperPids($helper);
            self::finishWindowsDetachedHelperProcess($process, $status);
            self::flushWindowsDetachedBatchHelperDiagnostics(
                $helper,
                'complete'
            );
            self::cleanupWindowsDetachedBatchHelperFiles($helper);
            unset(self::$windowsDetachedBatchHelpers[$key]);
        }

        if (self::$windowsDetachedBatchHelpers !== []) {
            self::$windowsDetachedBatchHelpers = \array_values(self::$windowsDetachedBatchHelpers);
        }
    }

    private static function resolveWindowsDetachedBatchHelperTtl(): float
    {
        $configured = (float) (Env::get('system.processer.windows_batch_create_detached_helper_ttl_sec', 10) ?? 10);

        return \max(1.0, \min(60.0, $configured > 0.0 ? $configured : 10.0));
    }

    /**
     * @param array{result_path?: string, launch_items?: array<int, array<string, mixed>>} $helper
     */
    private static function recordCompletedWindowsDetachedHelperPids(array $helper): void
    {
        $launchItems = \is_array($helper['launch_items'] ?? null) ? $helper['launch_items'] : [];
        if ($launchItems === []) {
            return;
        }

        $output = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents((string) ($helper['result_path'] ?? '')) ?: ''));
        $pidMap = self::parseWindowsBatchCreatePidMap($output);
        foreach ($launchItems as $item) {
            if ((bool) ($item['child_owns_pid'] ?? false) || (bool) ($item['launcher_pid_recorded'] ?? false)) {
                continue;
            }

            $key = (string) ($item['key'] ?? '');
            $pid = (int) ($pidMap[$key] ?? 0);
            if ($key !== '' && $pid > 0) {
                self::recordWindowsBatchCreatePid($item, $pid);
            }
        }
    }

    /**
     * @param array{script_path?: string, result_path?: string, error_path?: string} $helper
     */
    private static function cleanupWindowsDetachedBatchHelperFiles(array $helper): void
    {
        foreach (['script_path', 'submitter_script_path', 'result_path', 'error_path', 'stdout_path'] as $field) {
            $path = (string) ($helper[$field] ?? '');
            if ($path !== '') {
                @\unlink($path);
            }
        }
    }

    /**
     * @param array{result_path?: string, error_path?: string, launch_items?: array<int, array<string, mixed>>} $helper
     */
    private static function flushWindowsDetachedBatchHelperDiagnostics(array $helper, string $reason): void
    {
        $launchItems = \is_array($helper['launch_items'] ?? null) ? $helper['launch_items'] : [];
        if ($launchItems === []) {
            return;
        }

        $output = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents((string) ($helper['result_path'] ?? '')) ?: ''));
        $stderr = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents((string) ($helper['error_path'] ?? '')) ?: ''));
        $stdout = self::normalizeWindowsPowerShellPipeOutput((string) (@\file_get_contents((string) ($helper['stdout_path'] ?? '')) ?: ''));
        $pidMap = self::parseWindowsBatchCreatePidMap($output);
        $stderr = \trim($stderr);
        $stdout = \trim($stdout);
        $reason = \trim($reason) !== '' ? \trim($reason) : 'finished';

        foreach ($launchItems as $item) {
            if (empty($item['enable_log'])) {
                continue;
            }

            $command = (string) ($item['command'] ?? '');
            if ($command === '') {
                continue;
            }

            $key = (string) ($item['key'] ?? '');
            if ($stderr !== '') {
                self::setOutput($command, "[ERROR] batchCreate(helper {$reason}) {$stderr}" . PHP_EOL, true);
                continue;
            }

            if ($stdout !== '') {
                $stdoutSummary = \strlen($stdout) > 1000
                    ? \substr($stdout, 0, 1000) . '...'
                    : $stdout;
                self::setOutput($command, "[INFO] batchCreate(helper {$reason}) stdout: " . $stdoutSummary . PHP_EOL, true);
            }

            if ($key !== '' && (int) ($pidMap[$key] ?? 0) <= 0 && $reason === 'timeout') {
                self::setOutput(
                    $command,
                    "[WARN] batchCreate helper timed out before returning a PID; child IPC registration may still recover it." . PHP_EOL,
                    true
                );
            }
        }
    }

    /**
     * Snapshot the WLS/PHP safety environment and the user-local profile
     * identity before crossing the WMI process boundary. Windows treats null
     * and an empty value as unset; non-empty values are preserved exactly.
     *
     * @return array<string, string|null>
     */
    private static function collectWindowsIsolatedBatchEnvironment(): array
    {
        $criticalNames = [
            'PHPRC',
            'PHP_INI_SCAN_DIR',
            'LOCALAPPDATA',
            'USERPROFILE',
            'WELINE_PHP_CLI_RUNTIME_PROFILE',
            'WLS_PHP_RUNTIME_SAFETY_PROFILE',
        ];
        $snapshot = \array_fill_keys($criticalNames, null);
        $processEnvironment = \getenv();
        $sources = [
            \is_array($_ENV ?? null) ? $_ENV : [],
            \is_array($processEnvironment) ? $processEnvironment : [],
        ];

        foreach ($sources as $source) {
            foreach ($source as $name => $value) {
                $normalizedName = \strtoupper(\trim((string)$name));
                if (\preg_match('/^[A-Z_][A-Z0-9_]*$/D', $normalizedName) !== 1
                    || (!\str_starts_with($normalizedName, 'WELINE_')
                        && !\str_starts_with($normalizedName, 'WLS_')
                        && !\in_array($normalizedName, $criticalNames, true))
                    || $value === null
                    || $value === false
                    || (!\is_scalar($value) && !$value instanceof \Stringable)
                ) {
                    continue;
                }

                $snapshot[$normalizedName] = (string)$value;
            }
        }

        \ksort($snapshot);
        return $snapshot;
    }


    /**
     * @param array<int, array{key: string, command: string, php: string, arguments: string, argument_list?: list<string>, process_name: string, cwd: string, enable_log: bool, foreground: bool}> $launchItems
     */
    private static function buildWindowsBatchCreateScript(
        array $launchItems,
        string $resultPath,
        string $errorPath,
        bool $isolateParentHandles = false,
        string $isolatedBatchId = '',
        string $submissionPath = ''
    ): ?string {
        $lines = [
            '$ErrorActionPreference = ' . self::toPowerShellSingleQuoted('Continue'),
            '$resultFile = ' . self::toPowerShellSingleQuoted($resultPath),
            '$errorFile = ' . self::toPowerShellSingleQuoted($errorPath),
            'function Add-WelineResult([string]$key, [int]$welineProcessId) { Add-Content -LiteralPath $resultFile -Value ($key + "`t" + [string]$welineProcessId) -Encoding UTF8 }',
            'function Add-WelineError([string]$key, [string]$message) { if ($message -ne ' . self::toPowerShellSingleQuoted('') . ') { Add-Content -LiteralPath $errorFile -Value ($key + ": " + $message) -Encoding UTF8 } }',
        ];
        if ($isolateParentHandles) {
            $powerShell = self::resolveWindowsPowerShellExecutable();
            $brokerWorkingDirectory = self::resolveWindowsHelperWorkingDirectory();
            if (\preg_match('/^[a-f0-9]{32}$/D', $isolatedBatchId) !== 1
                || $submissionPath === ''
                || !\is_file($powerShell)
                || $brokerWorkingDirectory === null
                || !\is_dir($brokerWorkingDirectory)
                || \str_starts_with($brokerWorkingDirectory, '\\\\')
            ) {
                return null;
            }
            foreach ([$powerShell, $brokerWorkingDirectory, $submissionPath, $resultPath, $errorPath] as $strictPath) {
                if ($strictPath === '' || \preg_match('/["\r\n\0]/', $strictPath) === 1) {
                    return null;
                }
            }

            $launchKeys = [];
            foreach ($launchItems as $item) {
                $launchKey = (string)($item['key'] ?? '');
                if ($launchKey === '') {
                    return null;
                }
                $launchKeys[] = $launchKey;
            }
            if ($launchKeys === []) {
                return null;
            }
            $isolatedEnvironment = self::collectWindowsIsolatedBatchEnvironment();
            $isolatedEnvironment['WLS_WINDOWS_ISOLATED_BATCH_COMMIT_GRACE'] = '1';
            \ksort($isolatedEnvironment);

            $lines[] = '$welineBatchId = ' . self::toPowerShellSingleQuoted($isolatedBatchId);
            $lines[] = '$welineSubmissionFile = ' . self::toPowerShellSingleQuoted($submissionPath);
            $lines[] = '$welinePowerShell = ' . self::toPowerShellSingleQuoted($powerShell);
            $lines[] = '$welineWorkingDirectory = ' . self::toPowerShellSingleQuoted($brokerWorkingDirectory);
            $lines[] = '$welineIsolationMarker = ' . self::toPowerShellSingleQuoted(self::WINDOWS_ISOLATED_BATCH_MARKER);
            $lines[] = '$welineBatchIdentity = ' . self::toPowerShellSingleQuoted(
                self::WINDOWS_ISOLATED_BATCH_ID_PREFIX . $isolatedBatchId
            );
            $lines[] = 'if ($args.Count -lt 1 -or [string]$args[0] -ne $welineIsolationMarker) {';
            $lines[] = '    Set-Content -LiteralPath $resultFile -Value ' . self::toPowerShellSingleQuoted('') . ' -NoNewline -Encoding UTF8';
            $lines[] = '    Set-Content -LiteralPath $errorFile -Value ' . self::toPowerShellSingleQuoted('') . ' -NoNewline -Encoding UTF8';
            $lines[] = '    Set-Content -LiteralPath $welineSubmissionFile -Value ' . self::toPowerShellSingleQuoted('') . ' -NoNewline -Encoding UTF8';
            $lines[] = '    try {';
            $lines[] = '        $welineCommandLine = '
                . self::toPowerShellSingleQuoted('"')
                . ' + $welinePowerShell + '
                . self::toPowerShellSingleQuoted('" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "')
                . ' + $PSCommandPath + '
                . self::toPowerShellSingleQuoted('" ')
                . ' + $welineIsolationMarker + '
                . self::toPowerShellSingleQuoted(' ')
                . ' + $welineBatchIdentity';
            $lines[] = '        $welineProcessClass = [WMIClass]'
                . self::toPowerShellSingleQuoted('\\\\.\\root\\cimv2:Win32_Process');
            $lines[] = '        $welineSpawn = $welineProcessClass.Create($welineCommandLine, $welineWorkingDirectory, $null)';
            $lines[] = '        $welineReturnValue = [int]$welineSpawn.ReturnValue';
            $lines[] = '        $welineBrokerPid = [int]$welineSpawn.ProcessId';
            $lines[] = '        if ($null -eq $welineSpawn -or $welineReturnValue -ne 0 -or $welineBrokerPid -le 0) { throw "Win32_Process.Create failed: return=$welineReturnValue pid=$welineBrokerPid" }';
            $lines[] = '        [Console]::Out.WriteLine('
                . self::toPowerShellSingleQuoted('WELINE_ISOLATED_SUBMIT')
                . ' + [char]9 + $welineBatchId + [char]9 + [string]$welineBrokerPid)';
            $lines[] = '        $welineCommitLine = $welineBatchId + [char]9 + ' . self::toPowerShellSingleQuoted('committed') . ' + [char]9 + [string]$welineBrokerPid';
            $lines[] = '        $welineCommitTemp = $welineSubmissionFile + ' . self::toPowerShellSingleQuoted('.') . ' + [string]$PID + ' . self::toPowerShellSingleQuoted('.tmp');
            $lines[] = '        Set-Content -LiteralPath $welineCommitTemp -Value $welineCommitLine -NoNewline -Encoding UTF8 -ErrorAction Stop';
            $lines[] = '        Move-Item -LiteralPath $welineCommitTemp -Destination $welineSubmissionFile -Force -ErrorAction Stop';
            $lines[] = '        exit 0';
            $lines[] = '    } catch {';
            $lines[] = '        $welineSubmitError = [string]$_.Exception.Message';
            $lines[] = '        Add-WelineError ' . self::toPowerShellSingleQuoted('__broker__') . ' $welineSubmitError';
            foreach ($launchKeys as $launchKey) {
                $lines[] = '        Add-WelineResult ' . self::toPowerShellSingleQuoted($launchKey) . ' 0';
            }
            $lines[] = '        try { Set-Content -LiteralPath $welineSubmissionFile -Value ($welineBatchId + [char]9 + ' . self::toPowerShellSingleQuoted('failed') . ' + [char]9 + ' . self::toPowerShellSingleQuoted('0') . ') -NoNewline -Encoding UTF8 } catch {}';
            $lines[] = '        exit 1';
            $lines[] = '    }';
            $lines[] = '}';
            foreach ($isolatedEnvironment as $environmentName => $environmentValue) {
                $environmentNameLiteral = self::toPowerShellSingleQuoted($environmentName);
                if ($environmentValue === null) {
                    $lines[] = '[System.Environment]::SetEnvironmentVariable('
                        . $environmentNameLiteral
                        . ', $null, [System.EnvironmentVariableTarget]::Process)';
                    continue;
                }

                $lines[] = '[System.Environment]::SetEnvironmentVariable('
                    . $environmentNameLiteral
                    . ', '
                    . self::toPowerShellSingleQuoted($environmentValue)
                    . ', [System.EnvironmentVariableTarget]::Process)';
            }

        }

        $lines[] = 'Set-Content -LiteralPath $resultFile -Value ' . self::toPowerShellSingleQuoted('') . ' -NoNewline -Encoding UTF8';
        $lines[] = 'Set-Content -LiteralPath $errorFile -Value ' . self::toPowerShellSingleQuoted('') . ' -NoNewline -Encoding UTF8';



        foreach ($launchItems as $item) {
            $key = (string) ($item['key'] ?? '');
            $php = self::resolveWindowsPersistentPath((string) ($item['php'] ?? ''));
            $cwd = self::resolveWindowsPersistentPath((string) ($item['cwd'] ?? BP));
            $argumentList = $item['argument_list'] ?? self::tokenizeCommandLineArguments((string) ($item['arguments'] ?? ''));
            $arguments = \array_map(
                static fn (mixed $argument): string => self::resolveWindowsPersistentPath((string) $argument),
                $argumentList
            );
            $startProcessCwd = self::resolveWindowsBatchChildWorkingDirectory($cwd);
            $argumentLine = self::buildWindowsCommandLineFromArgv($arguments);
            $foreground = !empty($item['foreground']);
            $stdoutLog = (string) ($item['stdout_log'] ?? '');
            $stderrLog = (string) ($item['stderr_log'] ?? '');
            $redirectChildOutput = !(self::isWindows() && \str_starts_with(\trim($cwd), '\\\\'));

            if ($key === '' || $php === '') {
                return null;
            }

            $lines[] = 'try {';
            $lines[] = '    $env:WELINE_START_PROCESS_CWD = ' . self::toPowerShellSingleQuoted($cwd);
            $lines[] = '    $startArgs = @{';
            $lines[] = '        FilePath = ' . self::toPowerShellSingleQuoted($php);
            $lines[] = '        WorkingDirectory = ' . self::toPowerShellSingleQuoted($startProcessCwd);
            $lines[] = '        WindowStyle = ' . self::toPowerShellSingleQuoted($foreground ? 'Normal' : 'Hidden');
            $lines[] = '        PassThru = $true';
            $lines[] = '        ErrorAction = ' . self::toPowerShellSingleQuoted('Stop');
            $lines[] = '    }';
            if ($redirectChildOutput && $stdoutLog !== '') {
                $lines[] = '    $startArgs.RedirectStandardOutput = ' . self::toPowerShellSingleQuoted($stdoutLog);
            }
            if ($redirectChildOutput && $stderrLog !== '') {
                $lines[] = '    $startArgs.RedirectStandardError = ' . self::toPowerShellSingleQuoted($stderrLog);
            }
            if ($argumentLine !== '') {
                $lines[] = '    $startArgs.ArgumentList = ' . self::toPowerShellSingleQuoted($argumentLine);
            }
            $lines[] = '    $p = Start-Process @startArgs';
            $lines[] = '    Add-WelineResult ' . self::toPowerShellSingleQuoted($key) . ' ([int]$p.Id)';
            $lines[] = '} catch {';
            $lines[] = '    $welineBatchStartError = [string]$_.Exception.Message';
            $lines[] = '    Add-WelineError ' . self::toPowerShellSingleQuoted($key) . ' $welineBatchStartError';
            if ($stderrLog !== '') {
                $lines[] = '    Add-Content -LiteralPath ' . self::toPowerShellSingleQuoted($stderrLog) . ' -Value (' . self::toPowerShellSingleQuoted('[batch-start-error] ') . ' + $welineBatchStartError) -Encoding UTF8';
            }
            $lines[] = '    Add-WelineResult ' . self::toPowerShellSingleQuoted($key) . ' 0';
            $lines[] = '}';
        }
        $lines[] = 'Remove-Item -LiteralPath $PSCommandPath -Force -ErrorAction SilentlyContinue';

        return \implode(PHP_EOL, $lines) . PHP_EOL;
    }

    private static function normalizeWindowsPowerShellPipeOutput(string $output): string
    {
        if ($output === '') {
            return '';
        }

        $looksUtf16Le = \str_starts_with($output, "\xFF\xFE")
            || \substr_count($output, "\x00") > (\strlen($output) / 8);
        if (!$looksUtf16Le) {
            return self::stripWindowsPowerShellOutputBom($output);
        }

        $decoded = \function_exists('mb_convert_encoding')
            ? \mb_convert_encoding($output, 'UTF-8', 'UTF-16LE')
            : \iconv('UTF-16LE', 'UTF-8//IGNORE', $output);

        if ($decoded === false || $decoded === '') {
            return $output;
        }

        return self::stripWindowsPowerShellOutputBom(\preg_replace('/^\x{FEFF}/u', '', $decoded) ?? $decoded);
    }

    private static function stripWindowsPowerShellOutputBom(string $output): string
    {
        if ($output === '') {
            return '';
        }

        return \preg_replace('/^\xEF\xBB\xBF/', '', $output) ?? $output;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function splitPhpCommandForStartProcess(string $command): array
    {
        $command = self::normalizeWindowsCommandLineEncoding($command);
        $phpBinary = self::resolveWindowsPhpBinary();
        $arguments = $command;

        if (\str_starts_with($command, '"' . $phpBinary . '"')) {
            return [$phpBinary, \trim(\substr($command, \strlen('"' . $phpBinary . '"')))];
        }

        if (\str_starts_with($command, $phpBinary)) {
            return [$phpBinary, \trim(\substr($command, \strlen($phpBinary)))];
        }

        if (\preg_match('/^"([^"]+)"(.*)$/', $command, $matches)) {
            $candidateBinary = (string) ($matches[1] ?? '');
            if ($candidateBinary !== ''
                && \strcasecmp(
                    \str_replace('/', '\\', self::normalizeWindowsPathForUtf8Script($candidateBinary)),
                    \str_replace('/', '\\', $phpBinary)
                ) === 0) {
                return [self::normalizeWindowsPathForUtf8Script($candidateBinary), \trim((string) ($matches[2] ?? ''))];
            }
        }

        return [$phpBinary, $arguments];
    }

    /**
     * 将完整命令行拆为 argv 列表，供 Windows Start-Process ArgumentList 使用。
     *
     * @return list<string>
     */
    private static function buildWindowsDetachedPhpArgvFromCommand(string $command): array
    {
        [$phpBinary, $arguments] = self::splitPhpCommandForStartProcess($command);
        $tokens = self::tokenizeCommandLineArguments($arguments);
        if ($tokens === []) {
            return [];
        }

        return [$phpBinary, ...$tokens];
    }

    /**
     * 命令行参数轻量分词（支持双引号包裹参数）。
     *
     * @return list<string>
     */
    private static function tokenizeCommandLineArguments(string $arguments): array
    {
        $arguments = \trim($arguments);
        if ($arguments === '') {
            return [];
        }

        \preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|(\\S+)/', $arguments, $matches, \PREG_SET_ORDER);
        $tokens = [];
        foreach ($matches as $m) {
            if (isset($m[1]) && $m[1] !== '') {
                $tokens[] = self::decodeQuotedCommandLineToken($m[1]);
                continue;
            }
            if (isset($m[2]) && $m[2] !== '') {
                $tokens[] = $m[2];
            }
        }

        return $tokens;
    }

    private static function decodeQuotedCommandLineToken(string $token): string
    {
        // Windows command lines commonly carry absolute paths like
        // "E:\...\var\tmp\foo.php" or "...\\bin\\dispatcher.php".
        // stripcslashes() would turn \t/\b/\n into control chars and corrupt
        // the script path before Start-Process receives it.
        return \str_replace(['\\"', '\\\\'], ['"', '\\'], $token);
    }
    
    /**
     * 批量并发发送信号（使用 Fiber）
     * 
     * 适用于需要同时向多个进程发送信号的场景（如批量终止）。
     * 
     * @param int[] $pids 进程 ID 列表
     * @param int $signal 信号（默认 15 = SIGTERM）
     * @return array<int, bool> PID => 是否成功发送
     */
    public static function batchSendSignal(array $pids, int $signal = 15): array
    {
        if (empty($pids)) {
            return [];
        }

        if (IS_WIN) {
            $batched = self::batchSendSignalWindows($pids, $signal);
            if ($batched !== null) {
                return $batched;
            }
        }
        
        $results = [];
        $driver = self::getDriver();
        
        // 小批量时直接串行（Fiber 开销可能超过收益）
        if (\count($pids) <= 3) {
            foreach ($pids as $pid) {
                $pid = (int) $pid;
                if ($pid > 0) {
                    $results[$pid] = $driver->sendSignal($pid, $signal);
                }
            }
            return $results;
        }
        
        $fibers = [];
        
        // 为每个 PID 创建 Fiber
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }
            $fibers[$pid] = new \Fiber(function () use ($driver, $pid, $signal): bool {
                return $driver->sendSignal($pid, $signal);
            });
        }
        
        // 启动所有 Fiber
        foreach ($fibers as $pid => $fiber) {
            try {
                $fiber->start();
            } catch (\Throwable $e) {
                $results[$pid] = false;
                unset($fibers[$pid]);
            }
        }
        
        // 收集结果
        foreach ($fibers as $pid => $fiber) {
            try {
                if ($fiber->isTerminated()) {
                    $results[$pid] = $fiber->getReturn();
                } else {
                    $results[$pid] = false;
                }
            } catch (\Throwable $e) {
                $results[$pid] = false;
            }
        }
        
        return $results;
    }

    /**
     * 批量派发信号但不等待子进程真正退出。
     *
     * stopAll 阶段 3 只负责把终止意图尽快派发出去，实际退出校验统一交给后续阶段，
     * 避免 Master 在 Windows 上同步等待 taskkill 完成而阻塞控制面。
     *
     * @param int[] $pids
     * @return array<int, bool>
     */
    public static function dispatchBatchSignal(array $pids, int $signal = 15): array
    {
        if (empty($pids)) {
            return [];
        }

        if (IS_WIN) {
            $dispatched = self::dispatchBatchSignalWindows($pids, $signal);
            if ($dispatched !== null) {
                return $dispatched;
            }
        }

        return self::batchSendSignal($pids, $signal);
    }

    /**
     * @param int[] $pids
     * @return array<int, bool>|null
     */
    private static function batchSendSignalWindows(array $pids, int $signal): ?array
    {
        if (!\in_array($signal, [9, 15], true)) {
            return null;
        }

        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid > 0) {
                $validPids[$pid] = $pid;
            }
        }

        if ($validPids === []) {
            return [];
        }

        $results = [];
        foreach (\array_chunk(\array_values($validPids), 32) as $chunk) {
            $command = self::buildWindowsBatchSignalCommand($chunk);
            $output = [];
            $returnCode = 0;
            self::execute($command, $output, $returnCode);
            \Weline\Framework\Runtime\SchedulerSystem::usleep(200000);

            $running = self::batchCheckRunning($chunk);
            foreach ($chunk as $pid) {
                $results[$pid] = !($running[$pid] ?? false);
            }
        }

        return $results;
    }

    /**
     * @param int[] $pids
     * @return array<int, bool>|null
     */
    private static function dispatchBatchSignalWindows(array $pids, int $signal): ?array
    {
        if (!\in_array($signal, [9, 15], true)) {
            return null;
        }

        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid > 0) {
                $validPids[$pid] = $pid;
            }
        }

        if ($validPids === []) {
            return [];
        }

        $results = [];
        foreach (\array_chunk(\array_values($validPids), 32) as $chunk) {
            $command = self::buildWindowsAsyncBatchSignalCommand($chunk);
            $output = [];
            $returnCode = 0;
            self::execute($command, $output, $returnCode);

            $chunkSucceeded = ($returnCode === 0);
            foreach ($chunk as $pid) {
                $results[$pid] = $chunkSucceeded;
            }
        }

        return $results;
    }

    /**
     * @param int[] $pids
     * @return array{killed: int, failed: int, remaining: int[]}|null
     */
    private static function batchKillProcessTreesWindows(array $pids): ?array
    {
        if ($pids === []) {
            return [
                'killed' => 0,
                'failed' => 0,
                'remaining' => [],
            ];
        }

        $result = [
            'killed' => 0,
            'failed' => 0,
            'remaining' => [],
        ];

        $pids = \array_values($pids);
        $command = self::buildWindowsBatchTreeKillCommand($pids);
        $output = [];
        $returnCode = 0;
        self::execute($command, $output, $returnCode);

        if ($returnCode !== 0) {
            $result['failed'] += \count($pids);
            $result['remaining'] = $pids;
            return $result;
        }

        foreach ($pids as $pid) {
            $result['killed']++;
            self::untrustPid((int) $pid);
            self::finalizeBatchGracefulKillPid($pid, 'force tree kill dispatched');
        }

        return $result;
    }

    /**
     * @param int[] $pids
     * @return array{killed: int, failed: int, remaining: int[]}
     */
    private static function dispatchBatchKillProcessTreesWindows(array $pids): array
    {
        $result = [
            'killed' => 0,
            'failed' => 0,
            'remaining' => [],
        ];
        if ($pids === []) {
            return $result;
        }

        $command = self::buildWindowsAsyncBatchTreeKillCommand($pids);
        $output = [];
        $returnCode = 0;
        self::execute($command, $output, $returnCode);
        if ($returnCode !== 0) {
            $result['failed'] += \count($pids);
            $result['remaining'] = $pids;
            return $result;
        }

        foreach ($pids as $pid) {
            $result['killed']++;
            self::untrustPid((int) $pid);
            self::finalizeBatchGracefulKillPid((int) $pid, 'force tree kill dispatched async');
        }

        return $result;
    }

    /**
     * @param int[] $pids
     * @return array{killed: int, failed: int, remaining: int[]}
     */
    private static function batchKillProcessTreesPosix(array $pids): array
    {
        $rootPids = \array_values(\array_unique(\array_filter(
            \array_map('intval', $pids),
            static fn (int $pid): bool => $pid > 0
        )));

        $result = [
            'killed' => 0,
            'failed' => 0,
            'remaining' => [],
        ];
        if ($rootPids === []) {
            return $result;
        }

        $targetPids = self::collectBatchProcessTreePids($rootPids);
        if ($targetPids === []) {
            return $result;
        }

        self::sendPosixSignalToPids($targetPids, 15);
        \Weline\Framework\Runtime\SchedulerSystem::usleep(150000);

        $runningAfterTerm = self::partitionRunningPids($targetPids)['running'];
        if ($runningAfterTerm !== []) {
            self::sendPosixSignalToPids($runningAfterTerm, 9);
            \Weline\Framework\Runtime\SchedulerSystem::usleep(150000);
        }

        $remainingTargetPids = self::partitionRunningPids($targetPids)['running'];
        if ($remainingTargetPids !== []) {
            self::sendPosixSignalToPidsWithSudo($remainingTargetPids, 9);
            \Weline\Framework\Runtime\SchedulerSystem::usleep(150000);
            $remainingTargetPids = self::partitionRunningPids($targetPids)['running'];
        }

        $remainingMap = \array_fill_keys($remainingTargetPids, true);
        foreach ($rootPids as $pid) {
            if (isset($remainingMap[$pid])) {
                $result['failed']++;
                $result['remaining'][] = $pid;
                continue;
            }
            $result['killed']++;
            self::finalizeBatchGracefulKillPid($pid, 'force tree kill confirmed');
        }
        foreach ($remainingTargetPids as $pid) {
            if (!\in_array($pid, $rootPids, true)) {
                $result['remaining'][] = $pid;
            }
        }
        $result['remaining'] = \array_values(\array_unique(\array_map('intval', $result['remaining'])));

        return $result;
    }

    /**
     * @param int[] $pids
     */
    private static function sendPosixSignalToPids(array $pids, int $signal): void
    {
        $pids = \array_values(\array_unique(\array_filter(
            \array_map('intval', $pids),
            static fn (int $pid): bool => $pid > 0
        )));
        if ($pids === []) {
            return;
        }

        if (\function_exists('posix_kill')) {
            foreach ($pids as $pid) {
                @\posix_kill($pid, $signal);
            }
            return;
        }

        @\exec(self::buildPosixKillCommand($pids, $signal));
    }

    /**
     * @param int[] $pids
     */
    private static function sendPosixSignalToPidsWithSudo(array $pids, int $signal): void
    {
        $pids = \array_values(\array_unique(\array_filter(
            \array_map('intval', $pids),
            static fn (int $pid): bool => $pid > 0
        )));
        if ($pids === []) {
            return;
        }

        @\exec(self::buildPosixKillCommand($pids, $signal, true));
    }

    /**
     * @param int[] $pids
     */
    private static function buildPosixKillCommand(array $pids, int $signal, bool $sudo = false): string
    {
        $pidArgs = \implode(' ', \array_values(\array_unique(\array_filter(
            \array_map('intval', $pids),
            static fn (int $pid): bool => $pid > 0
        ))));

        return ($sudo ? 'sudo -n ' : '') . 'kill -' . $signal . ' ' . $pidArgs . ' 2>/dev/null';
    }

    /**
     * @param int[] $rootPids
     * @return int[]
     */
    private static function collectBatchProcessTreePids(array $rootPids): array
    {
        $rootPids = \array_values(\array_unique(\array_filter(
            \array_map('intval', $rootPids),
            static fn (int $pid): bool => $pid > 0
        )));
        if ($rootPids === []) {
            return [];
        }

        $childrenByParent = [];
        $lines = [];
        @\exec('ps -eo pid=,ppid= 2>/dev/null', $lines);
        foreach ($lines as $line) {
            $parts = \preg_split('/\s+/', \trim((string) $line));
            if (\count($parts) < 2) {
                continue;
            }
            $pid = (int) $parts[0];
            $ppid = (int) $parts[1];
            if ($pid <= 0 || $ppid <= 0) {
                continue;
            }
            $childrenByParent[$ppid][] = $pid;
        }

        $targets = [];
        $stack = $rootPids;
        while ($stack !== []) {
            $pid = (int) \array_pop($stack);
            if ($pid <= 0 || isset($targets[$pid])) {
                continue;
            }
            $targets[$pid] = true;
            foreach (($childrenByParent[$pid] ?? []) as $childPid) {
                $stack[] = (int) $childPid;
            }
        }

        return \array_map('intval', \array_keys($targets));
    }

    /**
     * @param int[] $pids
     */
    private static function buildWindowsBatchSignalCommand(array $pids): string
    {
        $pidArgs = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid > 0) {
                $pidArgs[] = '/PID ' . $pid;
            }
        }

        return 'taskkill /F ' . \implode(' ', $pidArgs) . ' 2>NUL';
    }

    /**
     * Windows：用 start /B 脱离当前 CLI，避免 taskkill /T 在父进程内同步扫完整棵子树。
     */
    private static function wrapWindowsDetachedAsyncCommand(string $command): string
    {
        $command = \trim($command);
        if ($command === '') {
            return $command;
        }

        if (\preg_match('/\s2>NUL\s*$/i', $command)) {
            $command = (string) \preg_replace('/\s2>NUL\s*$/i', '', $command) . ' 1>NUL 2>NUL';
        } elseif (!\preg_match('/1>NUL/i', $command)) {
            $command .= ' 1>NUL 2>NUL';
        }

        return 'cmd /d /c start "" /B cmd /d /c "' . $command . '"';
    }

    /**
     * @param int[] $pids
     */
    private static function buildWindowsAsyncBatchSignalCommand(array $pids): string
    {
        return self::wrapWindowsDetachedAsyncCommand(self::buildWindowsBatchSignalCommand($pids));
    }

    /**
     * @param int[] $pids
     */
    private static function buildWindowsAsyncBatchTreeKillCommand(array $pids): string
    {
        return self::wrapWindowsDetachedAsyncCommand(self::buildWindowsBatchTreeKillCommand($pids));
    }

    /**
     * @param int[] $pids
     */
    private static function buildWindowsBatchTreeKillCommand(array $pids): string
    {
        $pidArgs = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid > 0) {
                $pidArgs[] = '/PID ' . $pid;
            }
        }

        return 'taskkill /F /T ' . \implode(' ', $pidArgs) . ' 2>NUL';
    }

    /**
     * @param int[] $pids
     * @return array{running: int[], exited: int[]}
     */
    private static function partitionRunningPids(array $pids): array
    {
        $state = [
            'running' => [],
            'exited' => [],
        ];

        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }

            $validPids[$pid] = $pid;
        }

        $runningMap = self::batchCheckRunning(\array_values($validPids));
        foreach ($validPids as $pid) {
            if ($runningMap[$pid] ?? false) {
                $state['running'][] = $pid;
            } else {
                $state['exited'][] = $pid;
            }
        }

        return $state;
    }

    private static function finalizeBatchGracefulKillPid(int $pid, string $detail): void
    {
        $pname = self::getNameByPid($pid);
        if ($pname === 'unknown') {
            return;
        }

        self::logLifecycleEvent('batch_kill', $pname, $pid, $detail);
        self::removePidFile($pname);
    }

    /**
     * 批量检查多个进程的运行状态
     * 
     * @param int[] $pids 进程 ID 列表
     * @return array<int, bool> PID => 是否运行
     */
    public static function batchCheckRunning(array $pids): array
    {
        $result = [];
        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid > 0) {
                $validPids[$pid] = $pid;
            }
        }

        if ($validPids === []) {
            return $result;
        }

        if (IS_WIN) {
            $fastResult = self::batchCheckRunningWindows(\array_values($validPids));
            if ($fastResult !== null) {
                return $fastResult;
            }
        }

        $processInfo = self::batchGetProcessInfo(\array_values($validPids));
        foreach ($validPids as $pid) {
            if (\array_key_exists($pid, $processInfo)) {
                $result[$pid] = (bool)($processInfo[$pid]['exists'] ?? false);
                continue;
            }
            try {
                $result[$pid] = self::getDriver()->isRunningByPid($pid);
            } catch (\Throwable) {
                // A missing/failed snapshot is not proof of process exit. Keep
                // lifecycle callers fail closed instead of releasing the PID.
                $result[$pid] = true;
            }
        }

        return $result;
    }

    /**
     * Windows 下小批量 PID 查询优先走 tasklist /FI，避免每次 stop 都扫描全量进程表。
     *
     * @param int[] $pids
     * @return array<int, bool>|null
     */
    private static function batchCheckRunningWindows(array $pids): ?array
    {
        if (\count($pids) === 0) {
            return [];
        }

        $results = [];
        $validPids = [];
        foreach ($pids as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }
            $validPids[$pid] = $pid;
            $results[$pid] = false;
        }

        if ($validPids === []) {
            return $results;
        }

        $processInfo = self::batchGetProcessInfo(\array_values($validPids));
        foreach ($validPids as $pid) {
            $results[$pid] = (bool)($processInfo[$pid]['exists'] ?? false);
        }

        return $results;
    }
    
    /**
     * 等待多个进程全部退出
     * 
     * @param int[] $pids 进程 ID 列表
     * @param float $timeout 超时时间（秒）
     * @return array{exited: int[], remaining: int[]} 退出的 PID 和仍在运行的 PID
     */
    public static function waitForExit(array $pids, float $timeout = 5.0): array
    {
        $result = [
            'exited' => [],
            'remaining' => [],
        ];
        
        if (empty($pids)) {
            return $result;
        }
        
        $deadlineNanoseconds = self::monotonicDeadlineFrom(\hrtime(true), \max(0.0, $timeout));
        $stillRunning = \array_map('intval', $pids);
        
        while (\hrtime(true) < $deadlineNanoseconds && !empty($stillRunning)) {
            $runningMap = self::batchCheckRunning($stillRunning);
            $newStillRunning = [];
            foreach ($stillRunning as $pid) {
                if ($runningMap[$pid] ?? false) {
                    $newStillRunning[] = $pid;
                } else {
                    $result['exited'][] = $pid;
                }
            }
            $stillRunning = $newStillRunning;
            
            if (!empty($stillRunning)) {
                \Weline\Framework\Runtime\SchedulerSystem::usleep(100000); // 100ms
            }
        }
        
        $result['remaining'] = $stillRunning;
        return $result;
    }
    
    /**
     * 按进程名前缀优雅停止（先 SIGTERM，超时后 SIGKILL）
     * 
     * 适用场景：停止某个 WLS 实例的所有 Worker
     * 
     * @param string $prefix 进程名前缀（如 weline-master-default-）
     * @param float $timeout 等待超时（秒）
     * @return array{killed: int, failed: int} 停止统计
     */
    public static function gracefulKillByPrefix(string $prefix, float $timeout = 5.0): array
    {
        // 安全校验：prefix 必须包含 weline-
        if (empty($prefix) || \strpos($prefix, self::WELINE_PROCESS_PREFIX) === false) {
            return ['killed' => 0, 'failed' => 0];
        }
        
        // 收集匹配前缀的 PID
        $pids = [];
        $nameIndex = self::readNameIndex();
        
        foreach ($nameIndex as $pname => $entries) {
            $taskName = '';
            try {
                $taskName = self::getTaskName($pname);
            } catch (\Exception $e) {
                continue;
            }
            
            if (\str_starts_with($taskName, $prefix) || \str_starts_with($pname, '--name=' . $prefix)) {
                foreach ($entries as $entry) {
                    $pid = (int) ($entry['pid'] ?? 0);
                    if ($pid > 0) {
                        $pids[] = $pid;
                    }
                }
            }
        }
        
        if (empty($pids)) {
            return ['killed' => 0, 'failed' => 0];
        }
        
        $result = self::batchGracefulKill($pids, $timeout, true);
        return [
            'killed' => $result['killed'],
            'failed' => $result['failed'] + \count($result['remaining']),
        ];
    }

    /**
     * 检查端口是否被占用（是否有进程在监听该端口，可用于判断能否 bind）
     *
     * 仅以 LISTENING 为准：kill 掉监听进程后，可能仍有 ESTABLISHED/TIME_WAIT 连接，
     * 不应算作“占用”，否则会出现“已 kill-port 释放，但 start 仍报非框架进程占用”的逻辑错误。
     *
     * @param int $port 端口号
     * @return bool true=被占用（有进程在监听），false=可用
     */
    public static function isPortInUse(int $port): bool
    {
        return self::getDriver()->isPortInUse($port);
    }
    
    /**
     * 清除端口缓存
     * 
     * @param int|null $port 指定端口，null 清除全部
     */
    public static function clearPortCache(?int $port = null): void
    {
        self::getDriver()->clearPortCache($port);
        if ($port !== null) {
            unset(self::$orphanWelinePortHintCache[$port]);
        } else {
            self::$orphanWelinePortHintCache = [];
        }
    }

    /**
     * Prove a TCP port is bindable on the local loopback interface.
     *
     * Used after stop/restart when netstat/lsof can briefly disagree with the
     * kernel about whether a listener is still live.
     */
    public static function isPortFreeByBindProbe(int $port, string $host = '127.0.0.1'): bool
    {
        if ($port <= 0 || $port > 65535) {
            return true;
        }

        $socketHost = \strcasecmp($host, 'localhost') === 0 ? '127.0.0.1' : $host;
        if (\extension_loaded('sockets')
            && \function_exists('socket_create')
            && \function_exists('socket_bind')
        ) {
            $family = \str_contains($socketHost, ':') ? \AF_INET6 : \AF_INET;
            $socket = @\socket_create($family, \SOCK_STREAM, \SOL_TCP);
            if ($socket !== false) {
                @\socket_set_option($socket, \SOL_SOCKET, \SO_REUSEADDR, 1);
                $bound = @\socket_bind($socket, $socketHost, $port);
                @\socket_close($socket);
                if ($bound) {
                    return true;
                }
            }
        }

        $addressHost = \str_contains($host, ':') && !\str_starts_with($host, '[')
            ? '[' . $host . ']'
            : $host;
        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_server(
            'tcp://' . $addressHost . ':' . $port,
            $errno,
            $errstr,
            \STREAM_SERVER_BIND
        );
        if (\is_resource($socket)) {
            @\fclose($socket);
            return true;
        }

        return false;
    }
    
    /**
     * 查找可用端口
     * 
     * @param int $startPort 起始端口
     * @param int $maxAttempts 最大尝试次数
     * @return int 可用端口
     */
    public static function findAvailablePort(int $startPort = 9980, int $maxAttempts = 50): int
    {
        for ($i = 0; $i < $maxAttempts; $i++) {
            $port = $startPort + $i;
            if (!self::isPortInUse($port)) {
                return $port;
            }
        }
        # 显式返回 0，表示端口池已耗尽
        return 0;
    }
    
    /**
     * 通过进程名杀死进程（仅杀己方进程）
     * 
     * 安全策略：
     * 1. 若 processName 不以 weline- 开头，视为非己方进程，直接返回 false
     * 2. 对每个 pid 杀前再校验命令行含 weline-，非己方不杀
     * 
     * @param string $processName 进程名（--name= 参数值）
     * @param int $maxRetries 最大重试次数
     * @return bool 是否成功杀死
     */
    public static function killByProcessName(string $processName, int $maxRetries = 3): bool
    {
        unset($maxRetries);
        if ($processName === '' || \strpos($processName, self::WELINE_PROCESS_PREFIX) === false) {
            return false;
        }

        $pname = '--name=' . $processName;
        $pid = (int) self::getData($pname, 'pid');
        if ($pid > 0) {
            return self::killManagedProcess($pid, $processName, '', $pname);
        }

        $pids = self::getProcessIdsByName($processName);
        if ($pids === []) {
            self::removePidFile($pname);
            return true;
        }

        $result = self::batchKillProcessTrees($pids, true);
        if (($result['failed'] ?? 0) === 0 && ($result['remaining'] ?? []) === []) {
            self::removePidFile($pname);
            return true;
        }

        return false;
    }
    
    /**
     * 查找并终止占用指定端口的进程（仅杀己方进程）
     * 
     * 安全策略：取得占用端口的 pid 后，杀前校验 isProcessManagerCreated($pid)，
     * 非己方进程拒绝杀并返回 false。
     * 
     * @param int $port 端口号
     * @param int $maxRetries 最大重试次数
     * @return bool 是否成功终止（端口已释放）
     */
    public static function killProcessByPort(int $port, int $maxRetries = 3): bool
    {
        for ($retry = 0; $retry < $maxRetries; $retry++) {
            // 检查端口是否已经释放
            if (!self::isPortInUse($port)) {
                return true;
            }
            
            // 获取占用端口的 PID
            $pid = self::getProcessIdByPort($port);
            if ($pid <= 0) {
                // 端口被占用但无法获取 PID，等待后重试
                \Weline\Framework\Runtime\SchedulerSystem::usleep(500000);
                continue;
            }
            
            // 己方进程校验：非己方进程拒绝杀
            if (!self::isProcessManagerCreated($pid)) {
                return false;
            }
            
            // 杀死进程
            self::killByPid($pid, true); // skipCheck=true 因为已经校验过
            
            // 等待进程退出
            \Weline\Framework\Runtime\SchedulerSystem::usleep(300000); // 300ms
            
            // 验证端口是否已释放
            if (!self::isPortInUse($port)) {
                return true;
            }
            
            // 未释放，等待更长时间后重试
            \Weline\Framework\Runtime\SchedulerSystem::usleep(200000); // 200ms
        }
        
        // 最后一次检查
        return !self::isPortInUse($port);
    }
    
    /**
     * 强制释放端口（更激进的方式，仅杀己方进程）
     * 
     * 安全策略：取得 pid 后先校验 isProcessManagerCreated($pid)，
     * 非己方进程拒绝杀并返回 false。
     * 
     * @param int $port 端口号
     * @return bool 是否成功释放
     */
    public static function forceReleasePort(int $port): bool
    {
        // 检查端口是否已释放
        if (!self::isPortInUse($port)) {
            return true;
        }
        
        // 先尝试普通方式（killProcessByPort 内部已有己方校验）
        if (self::killProcessByPort($port, 3)) {
            return true;
        }
        
        // 获取占用端口的 PID
        $pid = self::getProcessIdByPort($port);
        if ($pid <= 0) {
            return !self::isPortInUse($port);
        }
        
        // 己方进程校验：非己方进程拒绝杀
        if (!self::isProcessManagerCreated($pid)) {
            return false;
        }
        
        // 使用驱动强制释放端口
        return self::getDriver()->forceReleasePort($port);
    }
    
    /**
     * 检查进程是否存在（通过 PID）
     * 
     * @param int $pid 进程 ID
     * @return bool 进程是否存在
     */
    public static function processExists(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        return self::isRunningByPid($pid);
    }
    
    /**
     * 快速检查框架管理的进程是否已退出
     * 
     * 优化策略：
     * 1. 检查 pid_index.json，如果 PID 不在索引中，直接返回 true（已退出）
     * 2. 如果 PID 在索引中，调用系统命令确认进程真实状态
     * 
     * 适用场景：等待框架自己启动的进程退出（如 WLS Master/Worker）。
     * 前提条件：进程必须是通过 Processer::create() 或 setPid() 注册的，
     *           且进程退出时会调用 removePidFile() 清理索引。
     * 
     * @param int $pid 进程 ID
     * @return bool 进程是否已退出
     */
    public static function hasExitedFast(int $pid): bool
    {
        if ($pid <= 0) {
            return true;
        }
        
        $pidIndex = self::readPidIndex();
        if (!isset($pidIndex[$pid])) {
            return true;
        }
        
        return !self::isRunningByPid($pid);
    }
    
    /*----------------------------------------索引文件操作区域（SOLID: SRP - 单独职责）------------------------------------------*/
    
    /**
     * 获取 name_index.json 文件路径
     * 结构: pname → [{ pid, jsonPath }, ...]（一对多）
     */
    public static function getNameIndexFile(): string
    {
        return Env::varDir() . 'process' . DS . 'pid' . DS . 'name_index.json';
    }
    
    /**
     * 获取 pid_index.json 文件路径
     * 结构: pid → { pname, jsonPath }
     */
    public static function getPidIndexFile(): string
    {
        return Env::varDir() . 'process' . DS . 'pid' . DS . 'pid_index.json';
    }
    
    /**
     * 获取 port_index.json 文件路径
     * 结构: port(string) → pname
     */
    public static function getPortIndexFile(): string
    {
        return Env::varDir() . 'process' . DS . 'pid' . DS . 'port_index.json';
    }
    
    /**
     * 获取进程生命周期日志文件路径
     */
    public static function getLifecycleLogFile(): string
    {
        return Env::varDir() . 'process' . DS . 'lifecycle.log';
    }
    
    /**
     * 原子写入文件（先写 .tmp 再 rename，避免半写）
     * 
     * @param string $path 目标文件路径
     * @param string $content 文件内容
     * @return bool 是否成功
     */
    private static function atomicWrite(string $path, string $content): bool
    {
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }

        $writeAll = static function ($stream, string $data): bool {
            $offset = 0;
            $length = \strlen($data);
            while ($offset < $length) {
                $written = @\fwrite($stream, \substr($data, $offset));
                if (!\is_int($written) || $written <= 0) {
                    return false;
                }
                $offset += $written;
            }
            return true;
        };

        $tmpPath = $path . '.' . \getmypid() . '.' . (string)\hrtime(true) . '.tmp';
        $fp = @\fopen($tmpPath, 'xb');
        if (!\is_resource($fp)) {
            return false;
        }
        if (!@\flock($fp, \LOCK_EX)) {
            @\fclose($fp);
            @\unlink($tmpPath);
            return false;
        }

        $tmpReady = $writeAll($fp, $content) && @\fflush($fp);
        if ($tmpReady && \function_exists('fsync')) {
            @\fsync($fp);
        }
        @\flock($fp, \LOCK_UN);
        @\fclose($fp);
        if (!$tmpReady) {
            @\unlink($tmpPath);
            return false;
        }
        if (@\rename($tmpPath, $path)) {
            return true;
        }

        // Windows may reject rename-over-existing. Keep the live target present
        // and replace it under LOCK_EX so LOCK_SH readers see a complete version.
        if (!\is_file($path)) {
            @\unlink($tmpPath);
            return false;
        }
        $target = @\fopen($path, 'r+b');
        if (!\is_resource($target) || !@\flock($target, \LOCK_EX)) {
            if (\is_resource($target)) {
                @\fclose($target);
            }
            @\unlink($tmpPath);
            return false;
        }

        @\rewind($target);
        $previous = \stream_get_contents($target);
        $previous = \is_string($previous) ? $previous : '';
        $replaced = @\rewind($target)
            && @\ftruncate($target, 0)
            && $writeAll($target, $content)
            && @\fflush($target);
        if ($replaced && \function_exists('fsync')) {
            @\fsync($target);
        }
        if (!$replaced) {
            @\rewind($target);
            @\ftruncate($target, 0);
            $writeAll($target, $previous);
            @\fflush($target);
        }

        @\flock($target, \LOCK_UN);
        @\fclose($target);
        @\unlink($tmpPath);
        return $replaced;
    }

    /**
     * Serialize managed PID/name/port index transactions across parent and child
     * registration paths. The callback fallback preserves historical best-effort
     * registration when the lock file cannot be created; security-sensitive CAS
     * removals opt into fail-closed behavior.
     */
    private static function withManagedIndexLock(callable $callback, bool $failClosed = false): mixed
    {
        $dir = Env::varDir() . 'process' . DS . 'pid' . DS;
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }

        $lock = @\fopen($dir . 'managed_index.lock', 'c+');
        if (!\is_resource($lock)) {
            return $failClosed ? null : $callback();
        }
        if (!@\flock($lock, \LOCK_EX)) {
            @\fclose($lock);
            return $failClosed ? null : $callback();
        }

        try {
            return $callback();
        } finally {
            @\flock($lock, \LOCK_UN);
            @\fclose($lock);
        }
    }
    
    /**
     * Read one index without collapsing corruption or lock failures into an
     * apparently valid empty index.
     *
     * @return array{state:string,data:array<string|int,mixed>,sha256:string}
     */
    /**
     * 索引信封解包（BUG-375 自愈）：索引文件合法形态是裸条目表；
     * {"state":..., "data":{...}} 是历史/测试伪迹，解包后返回 data。
     */
    private static function unwrapIndexEnvelope(array $decoded): array
    {
        if (\array_key_exists('state', $decoded)
            && \array_key_exists('data', $decoded)
            && \count($decoded) === 2
            && \is_array($decoded['data'])
            && \in_array($decoded['state'], [
                self::INDEX_STATE_VALID,
                self::INDEX_STATE_ABSENT,
                self::INDEX_STATE_UNREADABLE,
                self::INDEX_STATE_CORRUPT,
            ], true)
        ) {
            return $decoded['data'];
        }
        return $decoded;
    }

    private static function readJsonIndexSnapshot(string $path): array
    {
        if (!\is_file($path)) {
            return ['state' => self::INDEX_STATE_ABSENT, 'data' => [], 'sha256' => ''];
        }

        $handle = @\fopen($path, 'rb');
        if (!\is_resource($handle)) {
            return ['state' => self::INDEX_STATE_UNREADABLE, 'data' => [], 'sha256' => ''];
        }
        if (!@\flock($handle, \LOCK_SH)) {
            @\fclose($handle);
            return ['state' => self::INDEX_STATE_UNREADABLE, 'data' => [], 'sha256' => ''];
        }

        try {
            $content = \stream_get_contents($handle);
        } finally {
            @\flock($handle, \LOCK_UN);
            @\fclose($handle);
        }
        if (!\is_string($content)) {
            return ['state' => self::INDEX_STATE_UNREADABLE, 'data' => [], 'sha256' => ''];
        }

        $decoded = \json_decode($content, true);
        if (!\is_array($decoded) || \json_last_error() !== \JSON_ERROR_NONE) {
            return [
                'state' => self::INDEX_STATE_CORRUPT,
                'data' => [],
                'sha256' => \hash('sha256', $content),
            ];
        }

        // BUG-375（2026-12-04 R267）：信封态自愈——历史/测试伪迹可能把索引写成
        // {"state":"valid","data":{...}}。原实现把信封当条目表，键 "state" 非数字
        // pid 直接毒化 updateIndexes 校验（return null → setPid 抛错 → 共享子进程
        // 租约发布全灭）。索引文件的合法形态恒为裸条目表，信封是外来污染：
        // 仅当顶层恰好是 state+data 两键且 state 为已知状态时解包，其余原样返回。
        $decoded = self::unwrapIndexEnvelope($decoded);

        return [
            'state' => self::INDEX_STATE_VALID,
            'data' => $decoded,
            'sha256' => \hash('sha256', $content),
        ];
    }

    /**
     * 读取 name_index.json
     * @return array<string, list<array{pid: int, jsonPath: string}>>
     */
    public static function readNameIndex(): array
    {
        $path = self::getNameIndexFile();
        if (!\is_file($path)) {
            return [];
        }
        $fp = @\fopen($path, 'rb');
        if (!$fp) {
            return [];
        }
        $data = [];
        if (\flock($fp, \LOCK_SH)) {
            $content = \stream_get_contents($fp);
            \flock($fp, \LOCK_UN);
            $data = \json_decode($content ?: '', true) ?: [];
        }
        \fclose($fp);
        return self::unwrapIndexEnvelope($data);
    }
    
    /**
     * 写入 name_index.json（原子写）
     * @param array<string, list<array{pid: int, jsonPath: string}>> $data
     */
    public static function writeNameIndex(array $data): bool
    {
        $path = self::getNameIndexFile();
        // 进程名可含 UTF-8 业务名（如中文 execute_name）；个别来源可能带入
        // 非法字节序列，缺 SUBSTITUTE 时 json_encode 返回 false → atomicWrite
        // TypeError → 整个 managed lease 发布失败（cron 中文任务实测全挂）。
        return self::atomicWrite($path, \json_encode(
            $data,
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }
    
    /**
     * 原子更新 name_index.json（排他锁内完成读-改-写，防止并发竞态）
     * 
     * @param callable(array): array $modifier 接收当前 name_index 数据，返回修改后的数据
     * @return bool 是否成功
     */
    public static function atomicUpdateNameIndex(callable $modifier): bool
    {
        $path = self::getNameIndexFile();
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }
        
        $fp = @\fopen($path, 'c+');
        if (!$fp) {
            return false;
        }
        
        if (!\flock($fp, \LOCK_EX)) {
            \fclose($fp);
            return false;
        }
        
        $content = \stream_get_contents($fp);
        $data = \json_decode($content ?: '', true) ?: [];
        
        $data = $modifier($data);
        
        // 清理空数组 key
        foreach ($data as $key => $entries) {
            if (empty($entries)) {
                unset($data[$key]);
            }
        }
        
        \ftruncate($fp, 0);
        \rewind($fp);
        \fwrite($fp, \json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE));
        \fflush($fp);
        \flock($fp, \LOCK_UN);
        \fclose($fp);
        
        return true;
    }
    
    /**
     * 读取 pid_index.json
     * @return array<int, array{pname: string, jsonPath: string}>
     */
    public static function readPidIndex(): array
    {
        $path = self::getPidIndexFile();
        if (!\is_file($path)) {
            return [];
        }
        $fp = @\fopen($path, 'rb');
        if (!$fp) {
            return [];
        }
        $data = [];
        if (\flock($fp, \LOCK_SH)) {
            $content = \stream_get_contents($fp);
            \flock($fp, \LOCK_UN);
            $data = \json_decode($content ?: '', true) ?: [];
        }
        \fclose($fp);
        return self::unwrapIndexEnvelope($data);
    }
    
    /**
     * 写入 pid_index.json（原子写）
     * @param array<int, array{pname: string, jsonPath: string}> $data
     */
    public static function writePidIndex(array $data): bool
    {
        $path = self::getPidIndexFile();
        return self::atomicWrite($path, \json_encode(
            $data,
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }
    
    /**
     * 读取 port_index.json
     * @return array<string, string> port(string) => pname
     */
    public static function readPortIndex(): array
    {
        $path = self::getPortIndexFile();
        if (!\is_file($path)) {
            return [];
        }
        $fp = @\fopen($path, 'rb');
        if (!$fp) {
            return [];
        }
        $data = [];
        if (\flock($fp, \LOCK_SH)) {
            $content = \stream_get_contents($fp);
            \flock($fp, \LOCK_UN);
            $data = \json_decode($content ?: '', true) ?: [];
        }
        \fclose($fp);
        return self::unwrapIndexEnvelope($data);
    }
    
    /**
     * 写入 port_index.json（原子写）
     * @param array<string, string> $data port(string) => pname
     */
    public static function writePortIndex(array $data): bool
    {
        $path = self::getPortIndexFile();
        return self::atomicWrite($path, \json_encode(
            $data,
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }
    
    /*----------------------------------------name_index 一对多查询 API------------------------------------------*/
    
    /**
     * 检查进程是否存活（多 PID 时，有一个活着就算存活）
     */
    public static function isAliveByName(string $pname): bool
    {
        $nameIndex = self::readNameIndex();
        foreach (self::findManagedIdentityKeys($pname, $nameIndex) as $identityKey) {
            foreach ((array) ($nameIndex[$identityKey] ?? []) as $entry) {
                $pid = (int) ($entry['pid'] ?? 0);
                if ($pid > 0 && self::isRunningByPid($pid)) {
                    return true;
                }
            }
        }
        return false;
    }
    
    /**
     * 获取指定进程名下的所有 PID（不过滤存活状态）
     * @return array<int>
     */
    public static function getAllPidsByName(string $pname): array
    {
        $pids = [];
        $nameIndex = self::readNameIndex();
        foreach (self::findManagedIdentityKeys($pname, $nameIndex) as $identityKey) {
            foreach ((array) ($nameIndex[$identityKey] ?? []) as $entry) {
                $pid = (int) ($entry['pid'] ?? 0);
                if ($pid > 0) {
                    $pids[$pid] = $pid;
                }
            }
        }
        return \array_values($pids);
    }
    
    /**
     * 杀死指定名字的所有进程（stop 场景：全部关闭）
     * @return int 成功杀死的数量
     */
    public static function killAllByName(string $pname, bool $force = false): int
    {
        $killed = 0;
        foreach (self::getAllPidsByName($pname) as $pid) {
            if ($pid > 0 && self::killByPid($pid, $force)) {
                $killed++;
            }
        }
        return $killed;
    }

    private static function buildProcessIdentityRecord(string $pname, int $pid, string $taskName): array
    {
        $record = [
            'record_version' => self::PROCESS_RECORD_VERSION,
            'pname_key' => self::buildPnameKey($pname),
            'process_name' => $taskName,
        ];

        if ($pid <= 0) {
            return $record;
        }

        $identitySource = $pname;
        $processName = self::extractCommandLineArg($identitySource, 'name');
        $launchId = self::extractCommandLineArg($identitySource, 'launch-id');
        $epoch = self::extractCommandLineArg($identitySource, 'epoch');

        // Self-registration usually passes pname as "--name=..." only. Generation
        // fences (--launch-id / --epoch) live on argv; pull them so public lease
        // confirmation can match the child's READY proof. Without this, Dispatcher
        // pid records lack launch_id and READY fails with
        // "managed-process record is unavailable".
        if ($pid === \getmypid()
            && ($launchId === '' || $epoch === '' || $processName === '')
        ) {
            $argvSource = self::buildIdentitySourceFromCurrentArgv();
            if ($argvSource !== '') {
                if ($processName === '') {
                    $processName = self::extractCommandLineArg($argvSource, 'name');
                }
                if ($launchId === '') {
                    $launchId = self::extractCommandLineArg($argvSource, 'launch-id');
                }
                if ($epoch === '') {
                    $epoch = self::extractCommandLineArg($argvSource, 'epoch');
                }
            }
        }

        // Newly-created managed processes already carry stable identity flags in
        // the command we used to launch them. Avoid an immediate WMI command-line
        // query on Windows startup; later control paths still verify live PIDs.
        if ($pid !== \getmypid() && $processName === '' && $launchId === '' && $epoch === '') {
            $cmdLine = self::getProcessCommandLine($pid);
            if ($cmdLine !== '') {
                $identitySource = $cmdLine;
                $record['command_line_hash'] = \sha1($cmdLine);
                $processName = self::extractCommandLineArg($identitySource, 'name');
                $launchId = self::extractCommandLineArg($identitySource, 'launch-id');
                $epoch = self::extractCommandLineArg($identitySource, 'epoch');
            }
        }

        if ($processName !== '') {
            $record['process_name'] = self::normalizeName($processName);
        }

        if ($launchId !== '') {
            $record['launch_id'] = $launchId;
        }

        if ($epoch !== '' && \is_numeric($epoch)) {
            $record['epoch'] = (int) $epoch;
        }

        return $record;
    }

    private static function buildPnameKey(string $pname): string
    {
        if ($pname === '') {
            return '';
        }

        return '--name=' . self::getTaskName($pname);
    }

    private static function getRecordedProcessName(array $record): string
    {
        $processName = (string) ($record['process_name'] ?? '');
        if ($processName !== '') {
            return self::normalizeName($processName);
        }

        $taskName = (string) ($record['task_name'] ?? '');
        if ($taskName !== '') {
            return self::normalizeName($taskName);
        }

        $pname = (string) ($record['pname'] ?? '');
        if ($pname !== '') {
            return self::getTaskName($pname);
        }

        return '';
    }

    /**
     * @param array<int, array{pname: string, jsonPath: string}> $pidIndex
     * @return array<int, array{pname: string, jsonPath: string}>
     */
    private static function filterPidIndexExistingJsonPaths(array $pidIndex): array
    {
        $filtered = [];
        foreach ($pidIndex as $pid => $record) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }

            $pname = (string) ($record['pname'] ?? '');
            $jsonPath = (string) ($record['jsonPath'] ?? '');
            if ($pname === '' || $jsonPath === '' || !\is_file($jsonPath)) {
                continue;
            }

            $filtered[$pid] = [
                'pname' => $pname,
                'jsonPath' => $jsonPath,
            ];
        }

        return $filtered;
    }

    /**
     * @param array<string, list<array{pid: int, jsonPath: string}>> $nameIndex
     * @param array<int, array{pname: string, jsonPath: string}> $pidIndex
     * @return array<string, list<array{pid: int, jsonPath: string}>>
     */
    private static function filterNameIndexByPidIndex(array $nameIndex, array $pidIndex): array
    {
        if ($nameIndex === [] || $pidIndex === []) {
            return [];
        }

        $filtered = [];
        foreach ($nameIndex as $pname => $entries) {
            $validEntries = [];
            foreach ($entries as $entry) {
                $pid = (int) ($entry['pid'] ?? 0);
                if ($pid <= 0 || !isset($pidIndex[$pid])) {
                    continue;
                }

                $pidRecord = $pidIndex[$pid];
                $jsonPath = (string) ($entry['jsonPath'] ?? '');
                if ($jsonPath === ''
                    || $jsonPath !== (string) ($pidRecord['jsonPath'] ?? '')
                    || $pname !== (string) ($pidRecord['pname'] ?? '')) {
                    continue;
                }

                $validEntries[] = [
                    'pid' => $pid,
                    'jsonPath' => $jsonPath,
                ];
            }

            if ($validEntries !== []) {
                $filtered[$pname] = \array_values($validEntries);
            }
        }

        return $filtered;
    }

    private static function doesPidMatchRecordedIdentity(int $pid, array $record): bool
    {
        if ($pid <= 0 || !self::isRunningByPid($pid)) {
            return false;
        }

        $expectedPnameKey = (string) ($record['pname_key'] ?? '');
        if ($expectedPnameKey === '' && !empty($record['pname'])) {
            $expectedPnameKey = self::buildPnameKey((string) $record['pname']);
        }

        $expectedProcessName = self::getRecordedProcessName($record);
        $expectedLaunchId = (string) ($record['launch_id'] ?? '');

        $pidIndex = self::readPidIndex();
        $indexedPname = (string) ($pidIndex[$pid]['pname'] ?? '');
        if ($expectedPnameKey !== '' && $indexedPname !== ''
            && self::buildPnameKey($indexedPname) !== $expectedPnameKey) {
            return false;
        }

        $cmdLine = self::getProcessCommandLine($pid);
        if ($cmdLine !== '') {
            $expectedCommandLineHash = (string) ($record['command_line_hash'] ?? '');
            if ($expectedCommandLineHash !== '' && \sha1($cmdLine) === $expectedCommandLineHash) {
                return true;
            }

            if ($expectedProcessName !== '') {
                $actualProcessName = self::extractCommandLineArg($cmdLine, 'name');
                if ($actualProcessName !== '') {
                    if (self::normalizeName($actualProcessName) !== $expectedProcessName) {
                        return false;
                    }
                } elseif (\strpos($cmdLine, '--name=' . $expectedProcessName) === false
                    && \strpos($cmdLine, '--name ' . $expectedProcessName) === false) {
                    return false;
                }
            }

            if ($expectedLaunchId !== ''
                && !self::launchIdMatchesCommandLine($cmdLine, $expectedLaunchId)
            ) {
                return false;
            }

            return true;
        }

        // PID 与 pid_index/name_index 都可能跨系统重启残留并被系统进程复用。
        // 无法读取当前 OS 命令行时，历史索引只能作为诊断线索，不能证明当前 PID 仍属于 Weline。
        // 返回 false 保证停止/清理流程绝不向身份未知的进程发送信号。
        return false;
    }

    /**
     * Compare an indexed launch_id against the live OS command line.
     *
     * Roles such as Master publish `--name=` without `--launch-id=`. A historical
     * pid-index launch_id must not veto a live name match when the OS command
     * never advertised a launch-id. When the command does advertise one, it must
     * equal the expected value exactly.
     */
    private static function launchIdMatchesCommandLine(
        string $cmdLine,
        string $expectedLaunchId
    ): bool {
        if ($expectedLaunchId === '') {
            return true;
        }

        $actualLaunchId = self::extractCommandLineArg($cmdLine, 'launch-id');
        if ($actualLaunchId === '') {
            return true;
        }

        return \hash_equals($expectedLaunchId, $actualLaunchId);
    }

    private static function doesRecordedPidIdentityAllowOperation(int $pid, array $record): bool
    {
        if ($pid <= 0) {
            return false;
        }

        $expectedPnameKey = (string) ($record['pname_key'] ?? '');
        if ($expectedPnameKey === '' && !empty($record['pname'])) {
            $expectedPnameKey = self::buildPnameKey((string) $record['pname']);
        }

        $pidIndex = self::readPidIndex();
        $indexedPname = (string) ($pidIndex[$pid]['pname'] ?? '');
        if ($expectedPnameKey !== '' && $indexedPname !== ''
            && self::buildPnameKey($indexedPname) !== $expectedPnameKey) {
            return false;
        }

        foreach ([
            (string) ($record['pname'] ?? ''),
            (string) ($record['task_name'] ?? ''),
            self::getRecordedProcessName($record),
            $indexedPname,
        ] as $identity) {
            if ($identity !== '' && \strpos($identity, self::WELINE_PROCESS_PREFIX) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Join current CLI argv into a probeable identity string for self setPid().
     */
    private static function buildIdentitySourceFromCurrentArgv(): string
    {
        $argv = $_SERVER['argv'] ?? null;
        if (!\is_array($argv) || $argv === []) {
            return '';
        }

        $parts = [];
        foreach ($argv as $token) {
            if (!\is_scalar($token)) {
                continue;
            }
            $token = \trim((string)$token);
            if ($token !== '') {
                $parts[] = $token;
            }
        }

        return $parts !== [] ? \implode(' ', $parts) : '';
    }

    private static function extractCommandLineArg(string $commandLine, string $name): string
    {
        if ($commandLine === '' || $name === '') {
            return '';
        }

        $pattern = "/--" . \preg_quote($name, '/') . "(?:=|\\s+)(?:\"([^\"]+)\"|'([^']+)'|([^\\s\"']+))/i";
        if (!\preg_match($pattern, $commandLine, $matches)) {
            return '';
        }

        foreach ([1, 2, 3] as $index) {
            if (!empty($matches[$index])) {
                return (string) $matches[$index];
            }
        }

        return '';
    }

    /** @return list<string> */
    private static function extractCommandLineArgumentValues(string $commandLine, string $name): array
    {
        if ($commandLine === ''
            || $name === ''
            || \preg_match('/^[a-z0-9][a-z0-9-]*$/Di', $name) !== 1
        ) {
            return [];
        }

        $pattern = "/(?:^|\\s)--" . \preg_quote($name, '/')
            . "(?:=|\\s+)(?:\"([^\"]+)\"|'([^']+)'|([^\\s\"']+))(?=\\s|$)/i";
        if (\preg_match_all($pattern, $commandLine, $matches, \PREG_SET_ORDER) < 1) {
            return [];
        }

        $values = [];
        foreach ($matches as $match) {
            foreach ([1, 2, 3] as $index) {
                if (isset($match[$index]) && $match[$index] !== '') {
                    $values[] = (string)$match[$index];
                    break;
                }
            }
        }

        return $values;
    }

    /**
     * Build the only identity that may cross the managed-process persistence and
     * logging boundary. Executable argv deliberately remains unchanged.
     *
     * Field order is fixed so the parent launcher and child self-registration
     * converge on one name_index key even when their executable argv order differs.
     */
    private static function buildManagedIdentity(string $source): string
    {
        $source = self::normalizeWindowsCommandLineEncoding($source);
        $name = self::extractCommandLineArg($source, 'name');
        if ($name === ''
            && \preg_match("/(?:^|\\s)-name(?:=|\\s+)(?:\"([^\"]+)\"|'([^']+)'|([^\\s]+))/i", $source, $matches) === 1) {
            foreach ([1, 2, 3] as $index) {
                if (!empty($matches[$index])) {
                    $name = (string) $matches[$index];
                    break;
                }
            }
        }

        if ($name === '') {
            $redacted = \trim(self::redactSensitiveProcessText($source));
            // Bare task/process tokens (no whitespace/path/flag) may include Unicode
            // queue names such as queue-i18n-ai翻译-*. Never hash those to weline-cmd-*:
            // lease removal passes the same bare token and must resolve the real --name=.
            if ($redacted !== ''
                && !\str_contains($redacted, ' ')
                && !\str_contains($redacted, "\t")
                && !\str_contains($redacted, '/')
                && !\str_contains($redacted, '\\')
                && !\str_starts_with($redacted, '-')
                && \preg_match('/^[\p{L}\p{N}_.:@-]+$/u', $redacted) === 1
            ) {
                $name = $redacted;
            } else {
                $name = self::generateNameFromCommand($redacted !== '' ? $redacted : 'process');
            }
        }

        $parts = ['--name=' . self::normalizeName($name)];
        $launchId = self::extractCommandLineArg($source, 'launch-id');
        if ($launchId !== '') {
            // rawurldecode + rawurlencode makes the representation idempotent,
            // whitespace/control bytes safe, and platform-neutral.
            $parts[] = '--launch-id=' . \rawurlencode(\rawurldecode($launchId));
        }
        $epoch = \trim(self::extractCommandLineArg($source, 'epoch'));
        if ($epoch !== '' && \ctype_digit($epoch) && (int) $epoch > 0) {
            $parts[] = '--epoch=' . (int) $epoch;
        }

        return \implode(' ', $parts);
    }

    /**
     * Return the decoded launch generation from a canonical or legacy identity.
     */
    private static function getManagedIdentityLaunchId(string $identity): string
    {
        $launchId = self::extractCommandLineArg($identity, 'launch-id');

        return $launchId !== '' ? \rawurldecode($launchId) : '';
    }

    /**
     * Resolve exact canonical, legacy command-key, and name-only generation keys.
     * Name-only callers intentionally address every generation of that process;
     * generation-aware callers address only the canonical-equivalent lease.
     *
     * @param array<string, mixed> $nameIndex
     * @return list<string>
     */
    private static function findManagedIdentityKeys(string $source, array $nameIndex): array
    {
        $canonical = self::buildManagedIdentity($source);
        $targetName = self::getTaskName($canonical);
        $hasGeneration = self::getManagedIdentityLaunchId($canonical) !== ''
            || self::extractCommandLineArg($canonical, 'epoch') !== '';
        $keys = [];

        foreach (\array_keys($nameIndex) as $candidate) {
            if (!\is_string($candidate) || $candidate === '') {
                continue;
            }
            $candidateCanonical = self::buildManagedIdentity($candidate);
            if ($candidateCanonical === $canonical
                || (!$hasGeneration && self::getTaskName($candidateCanonical) === $targetName)) {
                $keys[$candidate] = true;
            }
        }

        return \array_keys($keys);
    }

    /**
     * Remove known secret option values from diagnostics without changing argv.
     */
    private static function redactSensitiveProcessText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $names = '(?:master[_-]?token|proxy[_-]?protocol[_-]?v2[_-]?secret|access[_-]?token|refresh[_-]?token|auth[_-]?token|session[_-]?token|api[_-]?key|password|passwd|pwd|secret|token|credential|cookie)';
        $value = '(?:"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|[^\\s]+)';
        $redacted = \preg_replace(
            '/((?:--?|\/)' . $names . '(?:=|:|\\s+))' . $value . '/i',
            '$1[REDACTED]',
            $text
        );
        if (!\is_string($redacted)) {
            $redacted = $text;
        }

        $envRedacted = \preg_replace(
            '/\\b(' . $names . ')\\s*=\\s*' . $value . '/i',
            '$1=[REDACTED]',
            $redacted
        );

        return \is_string($envRedacted) ? $envRedacted : $redacted;
    }
    
    /*----------------------------------------索引更新区域------------------------------------------*/

    /**
     * Build the replacement liveness snapshot for every lease removed by one
     * managed identity. Leases without ports never need an OS process probe.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function snapshotManagedIdentityPortReplacementInfo(string $identity): array
    {
        $nameIndex = self::readNameIndex();
        $pidIndex = self::readPidIndex();
        $ports = [];
        $excludedPids = [];

        foreach (self::findManagedIdentityKeys($identity, $nameIndex) as $ownerPname) {
            foreach ((array)($nameIndex[$ownerPname] ?? []) as $entry) {
                $entryPid = (int)($entry['pid'] ?? 0);
                if ($entryPid > 0) {
                    $excludedPids[$entryPid] = true;
                }

                $jsonPath = (string)($entry['jsonPath'] ?? '');
                if ($jsonPath === '' || !\is_file($jsonPath)) {
                    continue;
                }
                $decoded = \json_decode((string)(@\file_get_contents($jsonPath) ?: ''), true);
                if (!\is_array($decoded)) {
                    continue;
                }
                foreach ((array)($decoded['ports'] ?? []) as $port) {
                    $port = (int)$port;
                    if ($port > 0) {
                        $ports[$port] = $port;
                    }
                }
            }
        }

        return self::snapshotIndexedProcessInfo($pidIndex, \array_values($ports), $excludedPids);
    }

    /**
     * Capture candidate liveness before entering the managed index transaction.
     * When target ports are supplied, only leases that declare one of those
     * ports are probed. New registrations after this snapshot remain
     * authoritative through their own setProcessPorts() transaction.
     *
     * @param array<int, array{pname:string,jsonPath:string}>|null $pidIndex
     * @param int[]|null $targetPorts Null keeps the full snapshot behavior; an empty array skips OS probes.
     * @param array<int, true> $excludedPids
     * @return array<int, array<string, mixed>>
     */
    private static function snapshotIndexedProcessInfo(
        ?array $pidIndex = null,
        ?array $targetPorts = null,
        array $excludedPids = []
    ): array
    {
        $pidIndex ??= self::readPidIndex();
        if ($targetPorts === null) {
            $pids = \array_values(\array_filter(\array_map(
                'intval',
                \array_keys($pidIndex)
            ), static fn(int $pid): bool => $pid > 0));

            return $pids !== [] ? self::batchGetProcessInfo($pids) : [];
        }

        $targetPortSet = [];
        foreach ($targetPorts as $port) {
            $port = (int)$port;
            if ($port > 0) {
                $targetPortSet[$port] = true;
            }
        }
        if ($targetPortSet === []) {
            return [];
        }

        $pids = [];
        foreach ($pidIndex as $candidatePid => $entry) {
            $candidatePid = (int)$candidatePid;
            if ($candidatePid <= 0 || isset($excludedPids[$candidatePid]) || !\is_array($entry)) {
                continue;
            }

            $jsonPath = (string)($entry['jsonPath'] ?? '');
            if ($jsonPath === '' || !\is_file($jsonPath)) {
                continue;
            }
            $decoded = \json_decode((string)(@\file_get_contents($jsonPath) ?: ''), true);
            if (!\is_array($decoded) || (int)($decoded['pid'] ?? 0) !== $candidatePid) {
                continue;
            }
            foreach ((array)($decoded['ports'] ?? []) as $port) {
                if (isset($targetPortSet[(int)$port])) {
                    $pids[$candidatePid] = $candidatePid;
                    break;
                }
            }
        }

        return $pids !== [] ? self::batchGetProcessInfo(\array_values($pids)) : [];
    }

    /**
     * Port-index values are advisory canonical process identities. Equality must
     * include launch_id/epoch; name-only comparison lets an old generation erase
     * a new generation that reused the same slot.
     */
    private static function managedPortOwnerMatches(string $currentOwner, string $expectedOwner): bool
    {
        if ($currentOwner === '' || $expectedOwner === '') {
            return false;
        }

        return self::buildManagedIdentity($currentOwner) === self::buildManagedIdentity($expectedOwner);
    }

    /**
     * Find a live managed record that still declares the shared port. The caller
     * passes pidIndex after deleting the old lease, so a removed generation can
     * never immediately nominate itself again.
     *
     * @param array<int, array{pname:string,jsonPath:string}> $pidIndex
     * @param array<int, array<string,mixed>> $processInfo
     * @param array<int, true> $excludedPids
     */
    private static function findLivePortIndexRepresentative(
        int $port,
        array $pidIndex,
        array $processInfo,
        array $excludedPids = []
    ): string {
        if ($port <= 0) {
            return '';
        }

        $selectedOwner = '';
        $selectedTime = PHP_INT_MIN;
        $selectedPid = 0;
        foreach ($pidIndex as $candidatePid => $entry) {
            $candidatePid = (int) $candidatePid;
            if ($candidatePid <= 0 || isset($excludedPids[$candidatePid])) {
                continue;
            }
            $info = \is_array($processInfo[$candidatePid] ?? null) ? $processInfo[$candidatePid] : [];
            if (!(bool) ($info['exists'] ?? false)) {
                continue;
            }

            $owner = (string) ($entry['pname'] ?? '');
            $jsonPath = (string) ($entry['jsonPath'] ?? '');
            if ($owner === '' || $jsonPath === '' || !\is_file($jsonPath)) {
                continue;
            }
            $decoded = \json_decode((string) (@\file_get_contents($jsonPath) ?: ''), true);
            if (!\is_array($decoded)
                || (int) ($decoded['pid'] ?? 0) !== $candidatePid
                || !self::managedPortOwnerMatches((string) ($decoded['pname'] ?? ''), $owner)) {
                continue;
            }

            $declaresPort = false;
            foreach ((array) ($decoded['ports'] ?? []) as $candidatePort) {
                if ((int) $candidatePort === $port) {
                    $declaresPort = true;
                    break;
                }
            }
            if (!$declaresPort) {
                continue;
            }

            $recordTime = (int) ($decoded['time'] ?? 0);
            if ($selectedOwner === '' || $recordTime > $selectedTime
                || ($recordTime === $selectedTime && $candidatePid > $selectedPid)) {
                $selectedOwner = $owner;
                $selectedTime = $recordTime;
                $selectedPid = $candidatePid;
            }
        }

        return $selectedOwner;
    }

    /**
     * Compare-and-swap release of one advisory port representative. If another
     * live managed lease still declares the port, atomically point the scalar
     * index at that lease instead of deleting the port mapping.
     *
     * @param array<string,string> $portIndex
     * @param array<int, array{pname:string,jsonPath:string}> $pidIndex
     * @param array<int, array<string,mixed>> $processInfo
     * @param array<int, true> $excludedPids
     */
    private static function releasePortIndexRepresentative(
        array &$portIndex,
        int $port,
        string $expectedOwner,
        array $pidIndex,
        array $processInfo,
        array $excludedPids = []
    ): bool {
        if ($port <= 0) {
            return false;
        }
        $portKey = (string) $port;
        $currentOwner = (string) ($portIndex[$portKey] ?? '');
        if (!self::managedPortOwnerMatches($currentOwner, $expectedOwner)) {
            return false;
        }

        $replacement = self::findLivePortIndexRepresentative(
            $port,
            $pidIndex,
            $processInfo,
            $excludedPids
        );
        if ($replacement !== '') {
            if ($replacement === $currentOwner) {
                return false;
            }
            $portIndex[$portKey] = $replacement;
            return true;
        }

        unset($portIndex[$portKey]);
        return true;
    }
    
    /**
     * 更新索引（setPid 调用后同步更新 name_index 和 pid_index）
     * 
     * 写顺序：name_index -> pid_index -> port_index；exact lease 由调用方最后提交。
     * 
     * @param string $pname 进程名
     * @param int $pid 进程 ID
     * @param string $jsonPath PID JSON 文件路径
     */
    private static function updateIndexes(string $pname, int $pid, string $jsonPath): ?array
    {
        $nameSnapshot = self::readJsonIndexSnapshot(self::getNameIndexFile());
        $pidSnapshot = self::readJsonIndexSnapshot(self::getPidIndexFile());
        $portSnapshot = self::readJsonIndexSnapshot(self::getPortIndexFile());
        foreach ([$nameSnapshot, $pidSnapshot, $portSnapshot] as $snapshot) {
            $state = (string)($snapshot['state'] ?? self::INDEX_STATE_UNREADABLE);
            if (!\in_array($state, [self::INDEX_STATE_VALID, self::INDEX_STATE_ABSENT], true)) {
                return null;
            }
        }

        $nameIndex = (array)($nameSnapshot['data'] ?? []);
        $pidIndex = (array)($pidSnapshot['data'] ?? []);
        $portIndex = (array)($portSnapshot['data'] ?? []);
        $previous = [
            'name' => $nameIndex,
            'pid' => $pidIndex,
            'port' => $portIndex,
        ];

        foreach ($nameIndex as $identity => $entries) {
            if (!\is_string($identity) || !\is_array($entries)) {
                return null;
            }
            $entries = self::normalizeNameIndexEntriesForUpdate($entries);
            if ($entries === null) {
                return null;
            }
            $filtered = [];
            foreach ($entries as $entry) {
                if ((int)$entry['pid'] !== $pid) {
                    $filtered[] = $entry;
                }
            }
            if ($filtered === []) {
                unset($nameIndex[$identity]);
            } else {
                $nameIndex[$identity] = $filtered;
            }
        }

        foreach ($pidIndex as $indexedPid => $entry) {
            if ((int)$indexedPid <= 0
                || !\is_array($entry)
                || \trim((string)($entry['pname'] ?? '')) === ''
                || \trim((string)($entry['jsonPath'] ?? '')) === '') {
                return null;
            }
        }
        foreach ($portIndex as $port => $owner) {
            if ((int)$port <= 0 || !\is_string($owner) || \trim($owner) === '') {
                return null;
            }
        }

        $nameIndex[$pname] = [['pid' => $pid, 'jsonPath' => $jsonPath]];
        $pidIndex[$pid] = ['pname' => $pname, 'jsonPath' => $jsonPath];

        if (!self::writeNameIndex($nameIndex)) {
            return null;
        }
        if (!self::writePidIndex($pidIndex)) {
            self::writeNameIndex($previous['name']);
            return null;
        }
        if (!self::writePortIndex($portIndex)) {
            self::writePidIndex($previous['pid']);
            self::writeNameIndex($previous['name']);
            return null;
        }

        return $previous;
    }
    
    /**
     * 设置进程监听端口（更新 PID 文件的 ports 字段，并同步 port_index）
     * 
     * 调用时机：进程启动并确认监听端口后调用
     * 
     * @param string $pname 进程名
     * @param array $ports 端口数组，如 [19443, 80]
     */
    public static function setProcessPorts(string $pname, array $ports): void
    {
        $pname = self::buildManagedIdentity($pname);
        // Port publication normally only adds the freshly bound listener. A
        // full Windows process-table snapshot here costs seconds and does no
        // useful work unless an older lease owned ports that may need a live
        // replacement. Restrict the probe to those exact historical ports.
        $processInfo = self::snapshotManagedIdentityPortReplacementInfo($pname);
        self::withManagedIndexLock(static function () use ($pname, $ports, $processInfo): void {
            $pidFile = self::getPidFile($pname, (int) \getmypid());
            if (!\is_file($pidFile)) {
                return;
            }

            // 读取现有 PID 文件
            $data = [];
            $fp = @\fopen($pidFile, 'rb');
            if ($fp && \flock($fp, \LOCK_SH)) {
                $content = \stream_get_contents($fp);
                \flock($fp, \LOCK_UN);
                $data = \json_decode($content ?: '', true) ?: [];
            }
            if ($fp) {
                \fclose($fp);
            }

            if (empty($data)) {
                return;
            }

            // 获取旧端口列表
            $oldPorts = isset($data['ports']) ? (array) $data['ports'] : [];
            $pid = (int) ($data['pid'] ?? \getmypid());
            $newPortMap = [];
            foreach ($ports as $port) {
                $port = (int) $port;
                if ($port > 0) {
                    $newPortMap[$port] = true;
                }
            }

            // 更新 port_index：先移除旧端口，再添加新端口
            $portIndex = self::readPortIndex();
            $pidIndex = self::readPidIndex();

            // 只释放本进程不再声明的旧端口；若共享端口仍有其它
            // live lease，CAS 改指存活代表成员而不是直接删除。
            foreach ($oldPorts as $oldPort) {
                $oldPort = (int) $oldPort;
                if ($oldPort <= 0 || isset($newPortMap[$oldPort])) {
                    continue;
                }
                self::releasePortIndexRepresentative(
                    $portIndex,
                    $oldPort,
                    $pname,
                    $pidIndex,
                    $processInfo,
                    $pid > 0 ? [$pid => true] : []
                );
            }

            // 添加新端口
            foreach (\array_keys($newPortMap) as $port) {
                $key = (string) (int) $port;
                $portIndex[$key] = $pname;
            }

            self::writePortIndex($portIndex);

            // 更新 PID 文件
            $data['ports'] = \array_map('intval', \array_keys($newPortMap));
            $fp = @\fopen($pidFile, 'cb');
            if ($fp && \flock($fp, \LOCK_EX)) {
                \ftruncate($fp, 0);
                \fwrite($fp, \json_encode($data));
                \flock($fp, \LOCK_UN);
                \fclose($fp);
            } else {
                if ($fp) {
                    \fclose($fp);
                }
                @\file_put_contents($pidFile, \json_encode($data));
            }
        });
    }
    
    /**
     * 通过端口获取进程 PID（优先索引，回退系统命令）
     * 
     * 分层策略：
     * 1. 优选：port_index → pname → name_index → pid，验证 isRunningByPid
     * 2. 索引无效时：清理该端口索引项，回退到 getProcessIdByPort（系统命令）
     * 
     * @param int $port 端口号
     * @return int 进程 ID，未找到返回 0
     */
    public static function getPidByPort(int $port): int
    {
        if ($port <= 0) {
            return 0;
        }
        $portKey = (string) $port;

        // 1. 优选路径：从 port_index 获取 pname
        $portIndex = self::readPortIndex();
        if (isset($portIndex[$portKey])) {
            $pname = (string) $portIndex[$portKey];
            $nameIndex = self::readNameIndex();
            $entries = (array) ($nameIndex[$pname] ?? []);
            $candidatePids = [];
            foreach ($entries as $entry) {
                $pid = (int) ($entry['pid'] ?? 0);
                if ($pid > 0) {
                    $candidatePids[$pid] = true;
                }
            }
            $processInfo = $candidatePids !== []
                ? self::batchGetProcessInfo(\array_keys($candidatePids))
                : [];
            foreach ($entries as $entry) {
                $pid = (int) ($entry['pid'] ?? 0);
                if ($pid > 0 && (bool) ($processInfo[$pid]['exists'] ?? false)) {
                    return $pid;
                }
            }

            // Delegate stale record removal to the generation-safe CAS path.
            // Then repair only the same advisory owner observed above; a new
            // generation that replaced the mapping in the meantime is untouched.
            self::cleanupStalePidFilesForPids(\array_keys($candidatePids));
            $replacementPidIndex = self::readPidIndex();
            $replacementProcessInfo = self::snapshotIndexedProcessInfo($replacementPidIndex);
            self::withManagedIndexLock(static function () use (
                $port,
                $pname,
                $replacementPidIndex,
                $replacementProcessInfo
            ): void {
                $currentPortIndex = self::readPortIndex();
                if (self::releasePortIndexRepresentative(
                    $currentPortIndex,
                    $port,
                    $pname,
                    $replacementPidIndex,
                    $replacementProcessInfo
                )) {
                    self::writePortIndex($currentPortIndex);
                }
            }, true);
        }

        // 2. 回退路径：使用系统命令
        return self::getProcessIdByPort($port);
    }
    
    /*----------------------------------------进程生命周期日志区域------------------------------------------*/
    
    /**
     * 记录进程生命周期事件（ISO 8601 时间戳）
     * 
     * 日志格式: 2025-02-04T12:00:00+08:00 [EVENT] pname=xxx pid=123 message
     * 
     * @param string $event 事件类型 (create/destroy/kill)
     * @param string $pname 进程名
     * @param int $pid 进程 ID
     * @param string $message 附加消息（可选）
     */
    public static function logLifecycleEvent(string $event, string $pname, int $pid, string $message = ''): void
    {
        // 日志未启用时跳过
        if (!self::isLogEnabled()) {
            return;
        }
        
        $logFile = self::getLifecycleLogFile();
        $dir = \dirname($logFile);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }
        
        // ISO 8601 时间戳
        $timestamp = \date('c'); // e.g. 2025-02-04T12:00:00+08:00
        $eventUpper = \strtoupper(self::redactSensitiveProcessText($event));
        $managedIdentity = self::buildManagedIdentity($pname);
        $taskName = '';
        try {
            $taskName = self::getTaskName($managedIdentity);
        } catch (\Exception $e) {
            $taskName = 'unknown';
        }

        if ($pname !== '' && $pname !== $managedIdentity) {
            $message = \str_replace($pname, $managedIdentity, $message);
        }
        $message = self::redactSensitiveProcessText($message);
        
        $logLine = "{$timestamp} [{$eventUpper}] pname={$taskName} pid={$pid}";
        if ($message !== '') {
            $logLine .= " {$message}";
        }
        $logLine .= \PHP_EOL;
        
        // 追加写入（不加锁，日志允许少量乱序）
        @\file_put_contents($logFile, $logLine, \FILE_APPEND);
    }
    
    /*----------------------------------------GC（垃圾回收）区域------------------------------------------*/
    
    /**
     * 进程管理 GC（统一垃圾回收入口）
     * 
     * 日志清理职责：
     * - 所有日志清理仅由 GC 执行
     * - 进程管理内除 GC 外不得清理日志
     * 
     * 执行内容：
     * 1. 清理 7 天前的生命周期日志条目
     * 2. 清理已不存活进程的索引项（name_index/pid_index/port_index）
     * 3. 清理已不存活进程的 PID 文件（*-pid.json 和 {pid}.pid）
     * 
     * 由 Framework Cron 定时调用
     * 
     * @param int $logRetentionDays 日志保留天数（默认 7 天）
     * @return array 清理统计
     */
    public static function runProcessGc(int $logRetentionDays = 7): array
    {
        $stats = [
            'log_lines_removed' => 0,
            'stale_pids_removed' => 0,
            'stale_json_files_removed' => 0,
            'legacy_pid_files_removed' => 0,
            'detached_logs_removed' => 0,
        ];
        
        // 1. 清理 N 天前的生命周期日志
        $stats['log_lines_removed'] = self::cleanupLifecycleLog($logRetentionDays);
        
        // 2. 清理陈旧索引项（根据 name_index 遍历，检查 pid 是否存活）
        $cleanupResult = self::cleanupStaleIndexEntries();
        $stats['stale_pids_removed'] = $cleanupResult['removed'];
        $stats['stale_json_files_removed'] = $cleanupResult['json_removed'];
        
        // 3. 清理陈旧的 *-pid.json 文件（进程不存活的）
        $stats['stale_json_files_removed'] += self::cleanupStalePidFiles();
        
        // 4. 清理历史遗留的 {pid}.pid 文件（已废弃机制）
        $stats['legacy_pid_files_removed'] = self::cleanupLegacyPidFiles();

        // 5. 清理脱离进程的 var/process/*.log（不含 lifecycle.log）
        $stats['detached_logs_removed'] = self::cleanupDetachedProcessLogs($logRetentionDays);
        
        return $stats;
    }
    
    /**
     * 清理脱离进程的 var/process/*.log（queue-search 等任务日志）。
     * lifecycle.log 仍走 cleanupLifecycleLog 行级裁剪。
     */
    private static function cleanupDetachedProcessLogs(int $days): int
    {
        $dir = Env::varDir() . 'process' . DS;
        if (!\is_dir($dir)) {
            return 0;
        }
        $cutoff = \time() - (\max(1, $days) * 86400);
        $removed = 0;
        $files = \glob($dir . '*.log') ?: [];
        foreach ($files as $path) {
            if (!\is_file($path)) {
                continue;
            }
            if (\basename($path) === 'lifecycle.log') {
                continue;
            }
            $mtime = \filemtime($path);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }
            if (\unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * 清理历史遗留的 {pid}.pid 文件
     * 
     * 这些文件来自旧版机制，现已被 pid_index.json 替代
     * 
     * @return int 删除的文件数量
     */
    private static function cleanupLegacyPidFiles(): int
    {
        $dir = Env::varDir() . 'process' . DS . 'pid' . DS;
        if (!\is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        // 匹配 {数字}.pid 格式的文件
        $files = \glob($dir . '*.pid');
        foreach ($files ?? [] as $path) {
            $base = \basename($path, '.pid');
            // 只处理纯数字文件名（如 12345.pid）
            if ($base === '' || !\is_numeric($base)) {
                continue;
            }
            // 直接删除这些遗留文件
            @\unlink($path);
            $removed++;
        }
        return $removed;
    }
    
    /**
     * 清理生命周期日志中 N 天前的条目
     * 
     * @param int $days 保留天数
     * @return int 删除的行数
     */
    private static function cleanupLifecycleLog(int $days): int
    {
        $logFile = self::getLifecycleLogFile();
        if (!\is_file($logFile)) {
            return 0;
        }
        
        $lines = @\file($logFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if ($lines === false || empty($lines)) {
            return 0;
        }
        
        $cutoffTime = \time() - ($days * 86400);
        $newLines = [];
        $removed = 0;
        
        foreach ($lines as $line) {
            // 解析行首 ISO 8601 时间戳
            if (\preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2})/', $line, $matches)) {
                $timestamp = \strtotime($matches[1]);
                if ($timestamp !== false && $timestamp < $cutoffTime) {
                    $removed++;
                    continue;
                }
            }
            $newLines[] = $line;
        }
        
        if ($removed > 0) {
            @\file_put_contents($logFile, \implode(\PHP_EOL, $newLines) . \PHP_EOL);
        }
        
        return $removed;
    }
    
    /**
     * 清理陈旧索引项（遍历 name_index，检查 pid 是否存活，不存活则移除）
     * 
     * Loop 防护：此方法仅直接读写索引和文件，不调用 getPid/getData/getPidByPort 等查询方法
     * 
     * @return array 清理统计
     */
    private static function cleanupStaleIndexEntries(): array
    {
        $candidatePids = [];
        foreach (self::readNameIndex() as $entries) {
            foreach ((array) $entries as $entry) {
                $pid = (int) ($entry['pid'] ?? 0);
                if ($pid > 0) {
                    $candidatePids[$pid] = true;
                }
            }
        }
        foreach (\array_keys(self::readPidIndex()) as $pid) {
            $pid = (int) $pid;
            if ($pid > 0) {
                $candidatePids[$pid] = true;
            }
        }

        // One generation-safe implementation owns stale pid/name/port removal.
        // The subsequent cleanupStalePidFiles() pass still removes malformed or
        // legacy orphan files that have no pid_index authority.
        $removed = self::cleanupStalePidFilesForPids(\array_keys($candidatePids));

        return ['removed' => $removed, 'json_removed' => $removed];
    }
    
    /**
     * 获取进程命令行（用于识别进程类型）
     * 
     * 委托给系统驱动实现，确保跨平台兼容
     *
     * @param int $pid 进程 ID
     * @param bool $fresh 是否先失效驱动缓存再读取
     * @return string 命令行，获取失败返回空字符串
     */
    public static function getProcessCommandLine(int $pid, bool $fresh = false): string
    {
        if ($pid <= 0) {
            return '';
        }
        $driver = self::getDriver();
        if ($fresh) {
            $driver->clearPortCache();
        }

        return $driver->getProcessCommandLine($pid);
    }

    /**
     * 检测指定 PID 的进程是否由进程管理器创建（命令行含 weline- 标识）
     * 
     * 进程管理器只允许操作自己创建的进程，非己方进程一律不杀。
     * 判定依据：进程的命令行中包含 weline- 前缀。
     * 
     * 性能优化：使用 trustedPidCache 缓存已验证的 PID，避免重复的 PowerShell/WMI 调用
     * 
     * @param int $pid 进程 ID
     * @return bool 是否是进程管理器创建的进程
     */
    public static function isProcessManagerCreated(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        
        // 快速路径：检查缓存
        if (isset(self::$trustedPidCache[$pid])) {
            return true;
        }
        
        $cmdLine = self::getProcessCommandLine($pid);
        if ($cmdLine === '') {
            return false;
        }
        
        // 检测命令行中是否包含 weline- 标识
        $isTrusted = \strpos($cmdLine, self::WELINE_PROCESS_PREFIX) !== false;
        
        // 缓存验证结果
        if ($isTrusted) {
            self::$trustedPidCache[$pid] = true;
        }
        
        return $isTrusted;
    }
    
    /**
     * 将 PID 标记为受信任（从 PID 文件读取的）
     * 
     * 跳过后续的命令行校验，大幅提升性能
     * 
     * @param int $pid 进程 ID
     */
    public static function markPidAsTrusted(int $pid): void
    {
        if ($pid > 0) {
            self::$trustedPidCache[$pid] = true;
        }
    }
    
    /**
     * 从受信任缓存中移除 PID
     * 
     * 进程被杀死后调用，防止 PID 复用时误信任
     * 
     * @param int $pid 进程 ID
     */
    public static function untrustPid(int $pid): void
    {
        unset(self::$trustedPidCache[$pid]);
    }
    
    /**
     * 清空受信任 PID 缓存
     */
    public static function clearTrustedPidCache(): void
    {
        self::$trustedPidCache = [];
    }
    
    /**
     * 检测指定 PID 的进程是否是 Weline 框架服务器进程（Worker/HTTP重定向/Master）
     *
     * 判断策略（按优先级）：
     * 1. 命令行中包含 --name=weline- 或 weline-worker/weline-dispatcher 等标识
     * 2. pid_index.json 中存在该 PID 的记录（进程名以 weline- 开头）
     *
     * 用于：端口被占用时，判断是否是框架进程，如果不是则不乱杀。
     *
     * @param int $pid 进程 ID
     * @return bool 是否是 Weline 框架进程
     */
    public static function isWelineServerProcess(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        
        // 策略1：通过命令行判断
        $cmdLine = self::getProcessCommandLine($pid);
        if ($cmdLine !== '') {
            // cli_set_process_title 会把 /proc/pid/cmdline 换成短标题
            // （如 weline-wls-worker-… / weline-wls-maintenance-http-…），
            // 不再含 worker.php / --name=；须先按 Weline 前缀认身份，否则 READY 永久 foreign。
            if (self::looksLikeWelineProcessName($cmdLine)) {
                return true;
            }
            // Master 进程：通过 bin/w (或 bin\w) CLI 入口启动的 server 命令
            // 命令行形如 php bin/w server:start ... 或 php bin/w s:start ...
            $processName = self::extractCommandLineArg($cmdLine, 'name');
            if ($processName !== '' && \str_starts_with(self::normalizeName($processName), self::WELINE_PROCESS_PREFIX)) {
                return true;
            }
            if ((\strpos($cmdLine, 'bin/w ') !== false || \strpos($cmdLine, 'bin\\w ') !== false)
                && (\strpos($cmdLine, 'server:start') !== false || \strpos($cmdLine, 's:start') !== false)) {
                return true;
            }
            if (\strpos($cmdLine, '--name=' . self::WELINE_PROCESS_PREFIX) !== false) {
                return true;
            }
            if (\strpos($cmdLine, 'weline-master-') !== false || \strpos($cmdLine, 'weline-dispatcher-') !== false) {
                return true;
            }
            if (\strpos($cmdLine, 'weline-worker') !== false || \strpos($cmdLine, 'weline-http-redirect') !== false) {
                return true;
            }
            if (\strpos($cmdLine, 'worker.php') !== false || \strpos($cmdLine, 'worker_ssl.php') !== false) {
                return true;
            }
            if (\strpos($cmdLine, 'http_redirect_worker.php') !== false) {
                return true;
            }
            if (\strpos($cmdLine, 'dispatcher.php') !== false || \strpos($cmdLine, 'dispatcher_ssl.php') !== false) {
                return true;
            }
            $sharedServiceFlag = self::extractCommandLineArg($cmdLine, 'shared-service');
            if ($sharedServiceFlag === '1' && \strpos($cmdLine, 'session_server.php') !== false) {
                return true;
            }
            if (\strpos($cmdLine, 'weline-wls-session-') !== false || \strpos($cmdLine, 'weline-wls-memory-') !== false) {
                return true;
            }
        }
        
        // 策略2：pid_index 只能定位冻结 lease，不能凭 PID 数字本身
        // 证明当前内核进程身份。PID 复用或旧索引必须通过完整 identity
        // probe；缺 process_name/launch_id/canonical pname 时 fail closed。
        $pidEntry = self::readPidIndex()[$pid] ?? null;
        if (\is_array($pidEntry)) {
            $jsonPath = (string) ($pidEntry['jsonPath'] ?? '');
            $indexedPname = (string) ($pidEntry['pname'] ?? '');
            $record = $jsonPath !== '' && \is_file($jsonPath)
                ? \json_decode((string) (@\file_get_contents($jsonPath) ?: ''), true)
                : null;
            if (\is_array($record)) {
                $processName = \trim((string) ($record['process_name'] ?? ''));
                $launchId = \trim((string) ($record['launch_id'] ?? ''));
                $recordedPname = (string) ($record['pname'] ?? $indexedPname);
                if ($processName !== '' && $launchId !== '' && $recordedPname !== ''
                    && self::looksLikeWelineProcessName($recordedPname)) {
                    $probe = self::probeManagedProcessIdentity(
                        $pid,
                        $processName,
                        $launchId,
                        $recordedPname,
                        true
                    );
                    return (string) ($probe['state'] ?? self::PROCESS_STATE_UNKNOWN)
                        === self::PROCESS_STATE_RUNNING;
                }
            }
        }
        
        return false;
    }
    
    /**
     * 检测指定端口是否被 Weline 框架进程占用
     *
     * 判断策略（按优先级）：
     * 1. 从 port_index.json 查找（最快，进程刚启动时可能已注册端口）
     * 2. 通过系统命令获取 PID，再判断是否是框架进程
     *
     * @param int $port 端口号
     * @return bool 是否被框架进程占用
     */
    public static function isPortUsedByWeline(int $port): bool
    {
        return (bool) (self::inspectPortOccupantWithHistory($port)['is_weline'] ?? false);
    }
    
    /**
     * 统一检查端口占用归属，避免“端口仍可连但 PID 已失效”被误判。
     *
     * state:
     * - free:    端口空闲
     * - weline:  明确为框架进程占用（或 port_index 命中框架进程名）
     * - foreign: 明确为非框架进程占用
     * - orphan:  端口被占用但 PID 不可用/失效
     *
     * 返回字段：
     * - in_use / pid / pid_running / is_weline / state（既有契约，向后兼容）
     * - pname  与 kernel listener PID 对应的进程标识；只有无法确认 PID 身份时才回退 advisory 值
     * - scope  WLS 进程的项目作用域 token（如 p16330cac），命中 weline 时尽量填；非 weline 或无法识别时为空字符串
     * - kernel_listener_pid / kernel_listener_pname  内核监听 owner，必须一起解释
     * - port_index_advisory_pname  scalar port_index 的代表成员，只作诊断，不能与 kernel PID 拼成进程身份
     *
     * @return array{
     *   in_use:bool,
     *   pid:int,
     *   pid_running:bool,
     *   is_weline:bool,
     *   state:string,
     *   pname:string,
     *   scope:string,
     *   kernel_listener_pid:int,
     *   kernel_listener_pname:string,
     *   port_index_advisory_pname:string,
     *   pid_index_pname:string,
     *   pname_source:string,
     *   kernel_is_weline:bool,
     *   historical_weline_hint:bool
     * }
     */
    public static function inspectPortOccupant(int $port): array
    {
        if (!self::isPortInUse($port)) {
            return [
                'in_use' => false,
                'pid' => 0,
                'pid_running' => false,
                'is_weline' => false,
                'state' => 'free',
                'pname' => '',
                'scope' => '',
                'process_name' => '',
                'kernel_listener_pid' => 0,
                'kernel_listener_pname' => '',
                'port_index_advisory_pname' => '',
                'pid_index_pname' => '',
                'pname_source' => '',
                'kernel_is_weline' => false,
                'historical_weline_hint' => false,
                'advisory_scope' => '',
            ];
        }

        $portIndexSuggestsWeline = false;
        $portIndexPname = '';
        $portKey = (string) $port;
        $portIndex = self::readPortIndex();
        if (isset($portIndex[$portKey])) {
            $portIndexPname = (string) $portIndex[$portKey];
            $portIndexSuggestsWeline = self::looksLikeWelineProcessName($portIndexPname);
        }

        $pid = self::getProcessIdByPort($port);
        if ($pid <= 0) {
            return [
                'in_use' => true,
                'pid' => 0,
                'pid_running' => false,
                // Advisory port_index / name hints are the only identity left when
                // the kernel listener PID cannot be resolved (common without
                // privileged ss -p). Do not force is_weline=false or startup
                // treats our own dispatcher as a foreign orphan.
                'is_weline' => $portIndexSuggestsWeline || self::nameIndexSuggestsWelinePort($port),
                'state' => 'orphan',
                'pname' => $portIndexPname,
                'scope' => self::extractProjectScopeFromProcessName($portIndexPname),
                'process_name' => '',
                'kernel_listener_pid' => 0,
                'kernel_listener_pname' => '',
                'port_index_advisory_pname' => $portIndexPname,
                'pid_index_pname' => '',
                'pname_source' => $portIndexPname !== '' ? 'port_index_advisory' : '',
                'kernel_is_weline' => false,
                'historical_weline_hint' => $portIndexSuggestsWeline,
                'advisory_scope' => self::extractProjectScopeFromProcessName($portIndexPname),
            ];
        }

        $pidRunning = self::isRunningByPid($pid);
        if (!$pidRunning) {
            $advisoryWeline = $portIndexSuggestsWeline || self::nameIndexSuggestsWelinePort($port);
            return [
                'in_use' => true,
                'pid' => $pid,
                'pid_running' => false,
                'is_weline' => $advisoryWeline,
                'state' => 'orphan',
                'pname' => $portIndexPname,
                'scope' => self::extractProjectScopeFromProcessName($portIndexPname),
                'process_name' => '',
                'kernel_listener_pid' => $pid,
                'kernel_listener_pname' => '',
                'port_index_advisory_pname' => $portIndexPname,
                'pid_index_pname' => '',
                'pname_source' => $portIndexPname !== '' ? 'port_index_advisory' : '',
                'kernel_is_weline' => false,
                'historical_weline_hint' => $portIndexSuggestsWeline,
                'advisory_scope' => self::extractProjectScopeFromProcessName($portIndexPname),
            ];
        }

        $pidIndexPname = self::resolveWelinePnameByPidHint($pid);
        $kernelIsWeline = $pidIndexPname !== '' || self::isWelineServerProcess($pid);
        $isWeline = $kernelIsWeline;

        // Kernel PID identity is authoritative. The scalar port index may name
        // a Worker representative while the actual shared listener belongs to
        // Master, so it is exposed separately and never preferred here.
        $pname = $pidIndexPname;
        $pnameSource = $pname !== '' ? 'pid_index' : '';
        if ($pname === '' && $kernelIsWeline) {
            $cmdLine = self::getProcessCommandLine($pid);
            if ($cmdLine !== '' && self::looksLikeWelineProcessName($cmdLine)) {
                $pname = $cmdLine;
                $pnameSource = 'kernel_command_line';
            } else {
                $indexed = self::getNameByPid($pid);
                if ($indexed !== 'unknown' && $indexed !== ''
                    && self::looksLikeWelineProcessName($indexed)) {
                    $pname = $indexed;
                    $pnameSource = 'pid_name_index';
                }
            }
        }
        if ($pname === '' && $portIndexPname !== '') {
            $pname = $portIndexPname;
            $pnameSource = 'port_index_advisory';
        }

        $scope = $kernelIsWeline
            ? self::extractProjectScopeFromProcessName($pname)
            : '';

        return [
            'in_use' => true,
            'pid' => $pid,
            'pid_running' => true,
            'is_weline' => $isWeline,
            'state' => $isWeline ? 'weline' : 'foreign',
            'pname' => $pname,
            'scope' => $scope,
            'process_name' => $pname,
            'kernel_listener_pid' => $pid,
            'kernel_listener_pname' => $kernelIsWeline ? $pname : '',
            'port_index_advisory_pname' => $portIndexPname,
            'pid_index_pname' => $pidIndexPname,
            'pname_source' => $pnameSource,
            'kernel_is_weline' => $kernelIsWeline,
            'historical_weline_hint' => $portIndexSuggestsWeline && !$kernelIsWeline,
            'advisory_scope' => self::extractProjectScopeFromProcessName($portIndexPname),
        ];
    }
    
    /**
     * 通过进程名检测进程是否在运行
     * 
     * 用于多 Master 架构下，通过进程名（如 weline-master-{instance}-{worker_id}）检测特定进程
     * 
     * @param string $processName 进程名（--name= 参数值）
     * @return bool 进程是否在运行
     */
    /**
     * 通过进程名检测进程是否在运行
     * 
     * 委托给系统驱动实现，确保跨平台兼容
     * 
     * 注意：此方法在 Windows 上可能较慢（需要搜索进程列表），
     * 推荐使用快速路径：getData($pname, 'pid') + isRunningByPid($pid)
     * 
     * @param string $processName 进程名（--name= 参数值）
     * @return bool 进程是否在运行
     */
    public static function isProcessRunningByName(string $processName): bool
    {
        if (empty($processName)) {
            return false;
        }

        return !empty(self::getProcessIdsByName($processName));
    }
    
    /**
     * 通过进程名获取进程 ID 列表
     * 
     * @param string $processName 进程名（--name= 参数值）
     * @return int[] 进程 ID 列表
     */
    public static function getProcessIdsByName(string $processName): array
    {
        if (empty($processName)) {
            return [];
        }

        $pname = '--name=' . $processName;
        $pids = [];

        // 快速路径：优先使用 Processer 已登记的 PID。
        $pid = (int) self::getData($pname, 'pid');
        if ($pid > 0 && self::canOperateOnRegisteredPid($pid, $processName, '', $pname)) {
            $pids[$pid] = true;
        }

        // 慢路径：系统级按命令行搜索，但必须再次校验受管身份，避免误命中仅“提到”该 name 的其它进程。
        foreach (self::getDriver()->findProcessesByName($processName) as $candidatePid) {
            $candidatePid = (int) $candidatePid;
            if ($candidatePid <= 0) {
                continue;
            }
            if (self::canOperateOnRegisteredPid($candidatePid, $processName, '', $pname)) {
                $pids[$candidatePid] = true;
            }
        }

        return \array_map('intval', \array_keys($pids));
    }
    
    /**
     * 杀死指定进程名的所有进程（旧方法，使用系统命令）
     * 
     * 用于多 Master 架构下，杀死特定实例的所有 Worker
     * 
     * @deprecated 使用 killByProcessNamePrefix() 替代，后者使用 name_index 更高效
     * @param string $processNamePrefix 进程名前缀（如 weline-master-{instance}）
     * @return int 成功杀死的进程数
     */
    public static function killProcessesByNamePrefix(string $processNamePrefix): int
    {
        // 委托给新方法
        return self::killByProcessNamePrefix($processNamePrefix);
    }
    
    /**
     * 从 var/process（name_index）中按前缀枚举进程名
     *
     * 用于在杀逃逸进程前从进程目录明确找到匹配的进程，再配合 killByProcessNamePrefix 使用。
     *
     * @param string $prefix 进程名前缀（如 weline-wls-master- 或 weline-wls-master-default）
     * @return array<string> 匹配的 pname 列表（name_index 的 key）
     */
    public static function getProcessNamesByPrefix(string $prefix): array
    {
        if (empty($prefix) || \strpos($prefix, self::WELINE_PROCESS_PREFIX) === false) {
            return [];
        }
        $nameIndex = self::readNameIndex();
        $matched = [];
        foreach ($nameIndex as $pname => $entries) {
            $taskName = '';
            try {
                $taskName = self::getTaskName($pname);
            } catch (\Exception $e) {
                continue;
            }
            if (\str_starts_with($taskName, $prefix) || \str_starts_with($pname, '--name=' . $prefix)) {
                $matched[] = $pname;
            }
        }
        return $matched;
    }

    /**
     * 枚举指定前缀下当前仍存活的受管 Weline 进程 PID。
     *
     * @return list<int>
     */
    public static function getProcessIdsByPrefix(string $prefix): array
    {
        if (empty($prefix) || \strpos($prefix, self::WELINE_PROCESS_PREFIX) === false) {
            return [];
        }

        $candidatePids = [];
        $pidExpectedNames = [];
        $pidExpectedPnames = [];
        $currentPid = \getmypid();
        $nameIndex = self::readNameIndex();
        foreach ($nameIndex as $pname => $entries) {
            $taskName = '';
            try {
                $taskName = self::getTaskName($pname);
            } catch (\Throwable) {
                continue;
            }

            if (!\str_starts_with($taskName, $prefix) && !\str_starts_with($pname, '--name=' . $prefix)) {
                continue;
            }

            foreach ($entries as $entry) {
                $pid = (int) ($entry['pid'] ?? 0);
                if ($pid <= 0 || $pid === $currentPid) {
                    continue;
                }

                $candidatePids[$pid] = true;
                $pidExpectedNames[$pid] = $taskName !== '' ? $taskName : null;
                $pidExpectedPnames[$pid] = $pname;
            }
        }

        if ($candidatePids === []) {
            return [];
        }

        $processInfo = self::batchGetProcessInfo(\array_map('intval', \array_keys($candidatePids)));
        $pids = [];
        foreach (\array_keys($candidatePids) as $pid) {
            $pid = (int) $pid;
            $info = \is_array($processInfo[$pid] ?? null) ? $processInfo[$pid] : [];
            if (!(bool) ($info['exists'] ?? false) || (bool) ($info['is_zombie'] ?? false)) {
                continue;
            }
            if (self::isManagedProcessRunning(
                $pid,
                $pidExpectedNames[$pid] ?? null,
                '',
                (string) ($pidExpectedPnames[$pid] ?? '')
            )) {
                $pids[$pid] = true;
            }
        }

        return \array_map('intval', \array_keys($pids));
    }

    /**
     * 按进程名前缀批量杀进程（使用 name_index 查找，仅杀己方进程）
     * 
     * 用途：例如前缀 weline-master-default- 可杀该实例下所有 worker；
     * 逃逸 Master 清理时可由 getProcessNamesByPrefix 从 var/process 找到旧 master 再按此前缀杀。
     * 
     * 安全策略：
     * 1. prefix 必须包含 weline-，否则返回 0
     * 2. 每个 PID 杀前校验命令行含 weline-，非己方进程跳过
     * 3. 不在此方法内改索引，由 GC 或读路径懒清理统一移除
     * 
     * @param string $prefix 进程名前缀
     * @return int 成功杀死的进程数
     */
    public static function killByProcessNamePrefix(string $prefix): int
    {
        return self::killByProcessNamePrefixes([$prefix]);
    }

    /**
     * 按多个进程名前缀一次性批量杀进程树。
     *
     * @param list<string> $prefixes
     * @return int 成功杀死的进程数
     */
    public static function killByProcessNamePrefixes(array $prefixes): int
    {
        $prefixes = \array_values(\array_unique(\array_filter(
            \array_map('strval', $prefixes),
            static fn (string $prefix): bool => $prefix !== ''
                && \strpos($prefix, self::WELINE_PROCESS_PREFIX) !== false
        )));
        // 安全校验：prefix 必须包含 weline-
        if ($prefixes === []) {
            return 0;
        }
        
        $targetPids = [];
        $currentPid = \getmypid();
        
        // 1. 从 name_index 读取所有进程
        $nameIndex = self::readNameIndex();
        
        // 2. 按前缀匹配收集所有 PID（一对多）
        foreach ($nameIndex as $pname => $entries) {
            $taskName = '';
            try {
                $taskName = self::getTaskName($pname);
            } catch (\Throwable) {
                $taskName = \str_starts_with($pname, '--name=')
                    ? \substr($pname, 7)
                    : $pname;
            }

            foreach ($prefixes as $prefix) {
                if (!\str_starts_with($taskName, $prefix) && !\str_starts_with($pname, '--name=' . $prefix)) {
                    continue;
                }

                foreach ($entries as $entry) {
                    $pid = (int) ($entry['pid'] ?? 0);
                    if ($pid <= 0 || $pid === $currentPid) {
                        continue;
                    }
                    $targetPids[$pid] = [
                        'pname' => (string) $pname,
                        'taskName' => (string) $taskName,
                    ];
                }

                break;
            }
        }
        if ($targetPids === []) {
            return 0;
        }

        $processInfo = self::batchGetProcessInfo(\array_map('intval', \array_keys($targetPids)));
        $livePids = [];
        foreach (\array_keys($targetPids) as $pid) {
            $pid = (int)$pid;
            $info = \is_array($processInfo[$pid] ?? null) ? $processInfo[$pid] : [];
            if ((bool)($info['exists'] ?? false) && !(bool)($info['is_zombie'] ?? false)) {
                $commandLine = (string) ($info['command'] ?? '');
                if ($commandLine === '') {
                    $commandLine = self::getProcessCommandLine($pid);
                }
                $expected = \is_array($targetPids[$pid] ?? null) ? $targetPids[$pid] : [];
                $expectedTaskName = (string) ($expected['taskName'] ?? '');
                if (!self::commandLineMatchesManagedProcessName($commandLine, $expectedTaskName)) {
                    continue;
                }
                $livePids[] = $pid;
            }
        }

        if ($livePids === []) {
            return 0;
        }

        $result = self::batchKillProcessTrees($livePids, true);
        
        return (int) ($result['killed'] ?? 0);
    }

    /**
     * Prefix-based cleanup must validate the live command line, not only stale pid/name indexes.
     */
    private static function commandLineMatchesManagedProcessName(string $commandLine, string $expectedTaskName): bool
    {
        if ($commandLine === '' || $expectedTaskName === '') {
            return false;
        }

        $actualProcessName = self::extractCommandLineArg($commandLine, 'name');
        if ($actualProcessName === '') {
            $actualProcessName = self::extractCommandLineArg($commandLine, 'process');
        }
        if ($actualProcessName === '') {
            return false;
        }

        return self::normalizeName($actualProcessName) === self::normalizeName($expectedTaskName);
    }

    /**
     * 从进程命令行提取 --name=xxx 中的任务名。
     */
    private static function extractTaskNameFromProcessCommand(string $commandLine): string
    {
        $commandLine = \trim($commandLine);
        if ($commandLine === '') {
            return '';
        }
        if (!\preg_match('/--name=("([^"]+)"|\'([^\']+)\'|([^\\s"]+))/', $commandLine, $matches)) {
            return '';
        }
        $raw = (string) ($matches[2] ?? $matches[3] ?? $matches[4] ?? '');
        return \trim($raw);
    }
    
    /**
     * 通过端口获取进程 ID
     * 
     * @param int $port 端口号
     * @return int 进程 ID，未找到返回 0
     */
    public static function getProcessIdByPort(int $port): int
    {
        return self::getDriver()->getProcessIdByPort($port);
    }
    
    /**
     * 检查进程是否运行中（通过 PID）
     * 
     * 委托给系统驱动实现
     * 
     * @param int $pid 进程ID
     * @return bool 进程是否运行
     */
    public static function isRunningByPid(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        return self::getDriver()->isRunningByPid($pid);
    }
    
    /**
     * 获取进程详细信息
     * 
     * @param int $pid 进程ID
     * @return array 进程信息
     */
    public static function getProcessInfo(int $pid): array
    {
        return self::getDriver()->getProcessInfo($pid);
    }
    
    /**
     * 批量获取多个进程的详细信息
     * 
     * 单次系统调用获取多个进程信息，避免逐个查询的性能开销
     * Windows 上单次 PowerShell 调用 vs N 次调用可提升 10-50 倍性能
     * 
     * @param int[] $pids 进程 ID 数组
     * @return array<int, array{pid: int, exists: bool, name: string, command: string, memory: string, cpu: string, start_time: string}>
     */
    public static function batchGetProcessInfo(array $pids): array
    {
        return self::getDriver()->batchGetProcessInfo($pids);
    }

    /**
     * @DESC          # 通过pid获取进程输出
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:12
     * 参数区：
     * @param int $pid
     * @return string|false
     */
    public static function outputByPid(int $pid): string|false
    {
        $pname = self::getNameByPid($pid);
        $path  = self::getLogFile($pname);
        return file_get_contents($path);
    }

    /**
     * @DESC          # 通过pid设置进程输出到日志
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:12
     * 参数区：
     * @param int $pid
     * @param string $content
     * @return false|int
     */
    public static function setOutputByPid(int $pid, string $content): false|int
    {
        $pname = self::getNameByPid($pid);
        $path  = self::getLogFile($pname);
        if (!self::prepareProcessLogFileForWrite($path)) {
            return false;
        }

        return @file_put_contents($path, $content, FILE_APPEND);
    }

    /**
     * @DESC          # 通过进程名获取pid
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:13
     * 参数区：
     * @param string $pname
     * @return int
     */
    public static function getPidByName(string $pname): int
    {
        return self::getPid($pname);
    }

    /**
     * @DESC          # 通过pid获取进程名
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/9/27 上午11:13
     * 参数区：
     * @param int $pid
     * @return string
     */
    /**
     * 通过 PID 获取进程名
     * 
     * 使用 pid_index.json 进行反向查找（不再使用 {pid}.pid 文件）
     */
    public static function getNameByPid(int $pid): string
    {
        if ($pid <= 0) {
            return 'unknown';
        }
        $pidIndex = self::readPidIndex();
        if (isset($pidIndex[$pid]) && !empty($pidIndex[$pid]['pname'])) {
            return $pidIndex[$pid]['pname'];
        }
        return 'unknown';
    }

    /**
     * @DESC          # 执行命令并获取输出（遵循SOLID原则，统一使用进程类执行命令）
     *
     * @AUTH  秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2024/12/19
     * 参数区：
     * @param string $command 要执行的命令
     * @param array &$output 输出数组（引用传递）
     * @param int &$returnCode 返回码（引用传递）
     * @return bool 是否执行成功
     */
    private static function executeWindowsCommandBypassShell(string $command, array &$output, int &$returnCode): bool
    {
        $isWin = \defined('IS_WIN')
            ? (bool) \constant('IS_WIN')
            : (\strtoupper(\substr(PHP_OS, 0, 3)) === 'WIN');
        if (!$isWin || !\function_exists('proc_open')) {
            return false;
        }

        [$command, $mergeStderr] = self::stripWindowsCommandRedirections($command);
        if ($command === '' || self::containsWindowsShellSyntax($command)) {
            return false;
        }

        $argv = self::tokenizeCommandLineArguments($command);
        if ($argv === []) {
            return false;
        }

        $program = \strtolower(\basename(\str_replace('\\', '/', (string) ($argv[0] ?? ''))));
        $directPrograms = [
            'powershell' => true,
            'powershell.exe' => true,
            'taskkill' => true,
            'taskkill.exe' => true,
            'tasklist' => true,
            'tasklist.exe' => true,
            'wmic' => true,
            'wmic.exe' => true,
            'netstat' => true,
            'netstat.exe' => true,
        ];
        if (!isset($directPrograms[$program])) {
            return false;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @\proc_open($argv, $descriptors, $pipes, BP, null, ['bypass_shell' => true]);
        if (!\is_resource($process)) {
            return false;
        }

        $stdout = isset($pipes[1]) ? (string) (\stream_get_contents($pipes[1]) ?: '') : '';
        $stderr = isset($pipes[2]) ? (string) (\stream_get_contents($pipes[2]) ?: '') : '';
        foreach ([0, 1, 2] as $pipeIndex) {
            if (isset($pipes[$pipeIndex]) && \is_resource($pipes[$pipeIndex])) {
                @\fclose($pipes[$pipeIndex]);
            }
        }

        $returnCode = @\proc_close($process);
        if ($mergeStderr || $stderr !== '') {
            if ($stdout !== '' && !\str_ends_with($stdout, "\n") && !\str_ends_with($stdout, "\r")) {
                $stdout .= PHP_EOL;
            }
            $stdout .= $stderr;
        }

        $stdout = self::normalizeWindowsPowerShellPipeOutput($stdout);
        $output = $stdout !== ''
            ? (\preg_split('/\r\n|\r|\n/', \rtrim($stdout, "\r\n")) ?: [])
            : [];

        return true;
    }

    /**
     * @return array{0:string,1:bool}
     */
    private static function stripWindowsCommandRedirections(string $command): array
    {
        $mergeStderr = false;
        foreach (['/\s+2>\s*NUL\b/i', '/\s+1>\s*NUL\b/i', '/\s+>\s*NUL\b/i'] as $pattern) {
            $command = \preg_replace($pattern, '', $command) ?? $command;
        }
        $command = \preg_replace_callback(
            '/\s+2>\s*&1\b/i',
            static function () use (&$mergeStderr): string {
                $mergeStderr = true;
                return '';
            },
            $command
        ) ?? $command;

        return [\trim($command), $mergeStderr];
    }

    private static function containsWindowsShellSyntax(string $command): bool
    {
        $inQuotes = false;
        $length = \strlen($command);
        for ($i = 0; $i < $length; $i++) {
            $char = $command[$i];
            if ($char === '"') {
                $inQuotes = !$inQuotes;
                continue;
            }

            if (!$inQuotes && \in_array($char, ['|', '&', '<', '>'], true)) {
                return true;
            }
        }

        return $inQuotes;
    }

    public static function execute(string $command, array &$output = [], int &$returnCode = 0): bool
    {
        if (self::executeWindowsCommandBypassShell($command, $output, $returnCode)) {
            return $returnCode === 0;
        }

        // 检查可用的命令执行函数
        $availableFunctions = [
            'exec' => function_exists('exec'),
            'shell_exec' => function_exists('shell_exec'),
        ];

        // 优先使用 exec（更可靠，不依赖 passthru）
        if ($availableFunctions['exec']) {
            // 执行命令并捕获输出（包含错误输出）
            exec($command . ' 2>&1', $output, $returnCode);
            return $returnCode === 0;
        }

        // 备选：使用 shell_exec
        if ($availableFunctions['shell_exec']) {
            $result = shell_exec($command . ' 2>&1');
            $output = $result ? explode("\n", trim($result)) : [];
            $returnCode = $result !== null ? 0 : 1;
            return $returnCode === 0;
        }

        // 所有方法都不可用
        $output = ['错误：没有可用的命令执行函数（exec 或 shell_exec）'];
        $returnCode = -1;
        return false;
    }
}
