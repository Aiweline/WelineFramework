<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * ego lite 浏览器（ego-browser CLI）封装：
 * - 安装检测（macOS/Windows/Linux 路径探测 + 安装引导）
 * - Node 脚本执行（TaskSpace/Page 自动化 API）
 * - Chrome 主浏览器数据导入（真同步通道：ego-browser import）
 */
class EgoBrowserService
{
    /** ego-browser 可执行文件探测：PATH → 常见安装路径 */
    public function binaryPath(): ?string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $found = trim((string)shell_exec('command -v ego-browser 2>/dev/null'));
        if ($found !== '' && is_executable($found)) {
            return $cached = $found;
        }
        $candidates = [];
        $home = getenv('HOME') ?: '';
        if (PHP_OS_FAMILY === 'Darwin') {
            $candidates = [
                $home . '/.local/bin/ego-browser',
                '/Applications/ego lite.app/Contents/MacOS/ego-browser',
                '/Applications/ego-lite.app/Contents/MacOS/ego-browser',
                '/usr/local/bin/ego-browser',
                '/opt/homebrew/bin/ego-browser',
            ];
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $candidates = [
                getenv('LOCALAPPDATA') . '\\Programs\\ego-lite\\ego-browser.exe',
                getenv('LOCALAPPDATA') . '\\Programs\\ego lite\\ego-browser.exe',
                getenv('USERPROFILE') . '\\.local\\bin\\ego-browser.exe',
            ];
        } else {
            $candidates = [
                $home . '/.local/bin/ego-browser',
                '/usr/local/bin/ego-browser',
                '/usr/bin/ego-browser',
            ];
        }
        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path) && is_executable($path)) {
                return $cached = $path;
            }
        }
        return $cached = null;
    }

    public function isInstalled(): bool
    {
        return $this->binaryPath() !== null;
    }

    public function version(): string
    {
        $bin = $this->binaryPath();
        if ($bin === null) {
            return '';
        }
        $out = $this->run([$bin, '--version'], 10);
        if (!$out['success']) {
            return '';
        }
        // ego-browser --version 输出在 stderr
        $text = $out['stdout'] . "\n" . $out['stderr'];
        // 输出形如 "ego-browser 0.6.3.17"
        if (preg_match('/(\d+\.\d+[\d.]*)/', $text, $m)) {
            return $m[1];
        }
        return trim(explode("\n", $text)[0]);
    }

    /**
     * 运行 ego-browser nodejs 脚本（stdin 传入，避免转义地狱）
     * @return array{success:bool,stdout:string,stderr:string,exit_code:int}
     */
    public function runScript(string $js, int $timeout = 120): array
    {
        $bin = $this->binaryPath();
        if ($bin === null) {
            return ['success' => false, 'stdout' => '', 'stderr' => 'ego-browser 未安装', 'exit_code' => 127];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'egojs_');
        if ($tmp === false) {
            return ['success' => false, 'stdout' => '', 'stderr' => '无法创建临时脚本文件', 'exit_code' => 1];
        }
        file_put_contents($tmp, $js);
        $result = $this->runWithInput([$bin, 'nodejs'], $tmp, $timeout);
        @unlink($tmp);
        return $result;
    }

    /** 运行任意 ego-browser 子命令（如 import list / import --browser chrome） */
    public function runCommand(array $args, int $timeout = 120): array
    {
        $bin = $this->binaryPath();
        if ($bin === null) {
            return ['success' => false, 'stdout' => '', 'stderr' => 'ego-browser 未安装', 'exit_code' => 127];
        }
        return $this->run(array_merge([$bin], $args), $timeout);
    }

    /**
     * Chrome 可导入配置（ego-browser import list，JSON 输出）
     * @return array{success:bool,browsers:array,raw:string}
     */
    public function chromeImportList(): array
    {
        $out = $this->runCommand(['import', 'list'], 30);
        // ego-browser 子命令结果常输出在 stderr，合并后解析
        $text = trim($out['stdout'] . "\n" . $out['stderr']);
        if ($text === '') {
            return ['success' => false, 'browsers' => [], 'raw' => 'exit=' . $out['exit_code']];
        }
        $json = json_decode($text, true);
        if (!is_array($json)) {
            // CLI 可能先打非 JSON 行，截取第一个 { 到最后一个 }
            $s = strpos($text, '{');
            $e = strrpos($text, '}');
            if ($s !== false && $e !== false && $e > $s) {
                $json = json_decode(substr($text, $s, $e - $s + 1), true);
            }
        }
        return [
            'success' => is_array($json) && ($json['success'] ?? false) === true,
            'browsers' => is_array($json) ? ($json['browser_sources'] ?? []) : [],
            'raw' => $text,
        ];
    }

    /**
     * 同步 Chrome 主浏览器 profile 到 ego（真同步通道）
     * @param string|null $profileDir 为空时同步全部检测到的 profile；'Default' 等目录名
     */
    public function syncChrome(?string $profileDir = 'Default', int $timeout = 300): array
    {
        $args = ['import', '--browser', 'chrome', '--no-default'];
        if ($profileDir !== null && $profileDir !== '') {
            $args[] = '--profile';
            $args[] = $profileDir;
        }
        return $this->runCommand($args, $timeout);
    }

    /** 状态总览（API/前端用） */
    public function status(): array
    {
        $installed = $this->isInstalled();
        $data = [
            'installed' => $installed,
            'version' => $installed ? $this->version() : '',
            'os' => PHP_OS_FAMILY,
            'binary' => $this->binaryPath(),
            'install_hint' => $installed ? '' : $this->installHint(),
            'chrome' => $installed ? $this->chromeImportList() : ['success' => false, 'browsers' => [], 'raw' => ''],
        ];
        return $data;
    }

    /** 分平台安装引导文案 */
    public function installHint(): string
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => 'macOS：访问 https://lite.ego.app/ 下载安装 ego lite，完成首次启动向导（可选择导入 Chrome 数据），ego-browser 命令会自动注册到 PATH（通常为 ~/.local/bin/ego-browser）。',
            'Windows' => 'Windows：访问 https://lite.ego.app/ 下载安装 ego lite，完成首次启动向导后 ego-browser 命令即可用。',
            'Linux' => 'Linux 暂无官方安装包：请到 https://lite.ego.app/ 确认是否有 Linux 版本；没有则本机无法使用 ego-browser。',
            default => '请到 https://lite.ego.app/ 查看当前系统的安装方式。',
        };
    }

    /** @param list<string> $cmd */
    private function run(array $cmd, int $timeout): array
    {
        return $this->runWithInput($cmd, null, $timeout);
    }

    /**
     * @param list<string> $cmd
     * @param string|null $stdinFile 非空时把该文件内容喂给 stdin
     */
    private function runWithInput(array $cmd, ?string $stdinFile, int $timeout): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($cmd, $descriptors, $pipes, null, null);
        if (!is_resource($process)) {
            return ['success' => false, 'stdout' => '', 'stderr' => 'proc_open failed', 'exit_code' => 1];
        }
        if ($stdinFile !== null && is_file($stdinFile)) {
            $in = fopen($stdinFile, 'rb');
            if ($in) {
                stream_copy_to_stream($in, $pipes[0]);
                fclose($in);
            }
        }
        fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;
        $status = null;
        while (true) {
            $stdout .= (string)stream_get_contents($pipes[1]);
            $stderr .= (string)stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                $stdout .= (string)stream_get_contents($pipes[1]);
                $stderr .= (string)stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                return ['success' => false, 'stdout' => $stdout, 'stderr' => "timeout({$timeout}s)", 'exit_code' => 124];
            }
            usleep(50000);
        }
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = is_array($status) ? (int)$status['exitcode'] : 1;
        return ['success' => $code === 0, 'stdout' => $stdout, 'stderr' => $stderr, 'exit_code' => $code];
    }
}
