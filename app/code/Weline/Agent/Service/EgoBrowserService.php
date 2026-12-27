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

    /**
     * 导入即清旧（替换语义）：先快照登记簿，导入成功后收割所有同源死副本，
     * 但排除本次导入新建的副本。导入失败则不收割（保留上一代替新鲜镜像），
     * 死副本留给下次成功导入或显式收割清理。
     *
     * @return array 导入结果 + reap 统计（success 时才有）
     */
    public function syncChromeWithReplacement(?string $profileDir = 'Default', int $timeout = 300): array
    {
        $sourceDir = ($profileDir === null || $profileDir === '') ? 'Default' : $profileDir;
        // 目录级快照：导入落地是同步写盘的，而 Local State 由浏览器懒写——
        // 用目录 diff 识别新副本无竞态；登记簿 diff 只作补充。
        $dirsBefore = $this->listProfileDirs();
        $stateBefore = $this->readLocalState();
        $idsBefore = array_keys($stateBefore['profile']['info_cache'] ?? []);
        $out = $this->syncChrome($profileDir, $timeout);
        if (!$out['success']) {
            $out['reap'] = null;
            return $out;
        }
        $dirsAfter = $this->listProfileDirs();
        $stateAfter = $this->readLocalState();
        $idsAfter = array_keys($stateAfter['profile']['info_cache'] ?? []);
        $newIds = array_values(array_unique(array_merge(
            array_diff($dirsAfter, $dirsBefore),
            array_diff($idsAfter, $idsBefore),
        )));
        $out['new_profiles'] = $newIds;
        $out['reap'] = $this->reapDeadImportCopies('chrome', $sourceDir, false, $newIds);
        return $out;
    }

    /** 当前 user-data 下的 Profile 目录名列表（不含 Default 等非导入目录） */
    private function listProfileDirs(): array
    {
        $dir = $this->dataDir();
        if ($dir === null) {
            return [];
        }
        $out = [];
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . 'Profile *', GLOB_ONLYDIR) ?: [] as $path) {
            $out[] = basename($path);
        }
        return $out;
    }

    /** ego user-data 目录探测（profile 实体与 Local State 所在处） */
    public function dataDir(): ?string
    {
        $home = getenv('HOME') ?: '';
        if ($home === '') {
            return null;
        }
        $candidates = [];
        if (PHP_OS_FAMILY === 'Darwin') {
            $candidates = [$home . '/Library/Application Support/Citro Labs/ego lite'];
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $local = getenv('LOCALAPPDATA') ?: '';
            if ($local !== '') {
                $candidates = [$local . '\\Citro Labs\\ego lite'];
            }
        } else {
            $candidates = [$home . '/.config/Citro Labs/ego lite'];
        }
        foreach ($candidates as $dir) {
            if (is_dir($dir)) {
                return $dir;
            }
        }
        return null;
    }

    /**
     * 读取 ego Local State（Chromium profile 登记簿）。浏览器运行中它会被周期覆写，
     * 调用方需要读到最新内容时再调用本方法，不要缓存结果。
     */
    public function readLocalState(): array
    {
        $dir = $this->dataDir();
        if ($dir === null) {
            return [];
        }
        $file = $dir . DIRECTORY_SEPARATOR . 'Local State';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /**
     * 计算同源导入副本中的「死副本」：同一来源（browser + 源 profile 目录 + 源身份）
     * 且从未被激活使用（active_time 为空）、不在 last_used / last_active_profiles 里。
     * 被使用过的副本（哪怕只用过一次）可能沉淀了 ego 内独立登录态，一律保护不删。
     *
     * @param list<string> $excludeIds 额外保护的 profile id（如本次导入新建的副本）
     * @return array{dead:list<string>,protected:list<string>,total_copies:int,reason:string}
     */
    public function findDeadImportCopies(string $browser, string $sourceProfileDir, array $excludeIds = []): array
    {
        $state = $this->readLocalState();
        $profileSection = $state['profile'] ?? [];
        $infoCache = $profileSection['info_cache'] ?? [];
        if (!is_array($infoCache) || $infoCache === []) {
            return ['dead' => [], 'protected' => [], 'total_copies' => 0, 'reason' => 'no info_cache'];
        }
        $lastUsed = (string)($profileSection['last_used'] ?? '');
        $lastActive = $profileSection['last_active_profiles'] ?? [];
        if (!is_array($lastActive)) {
            $lastActive = [];
        }
        $dead = [];
        $protected = [];
        $total = 0;
        foreach ($infoCache as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            if (($row['ego_import_source_browser'] ?? '') !== $browser) {
                continue;
            }
            if (($row['ego_import_source_profile_dir'] ?? '') !== $sourceProfileDir) {
                continue;
            }
            $total++;
            $id = (string)$id;
            $activeTime = (float)($row['active_time'] ?? 0);
            if ($activeTime > 0 || $id === $lastUsed || in_array($id, $lastActive, true) || in_array($id, $excludeIds, true)) {
                $protected[] = $id;
                continue;
            }
            $dead[] = $id;
        }
        return ['dead' => $dead, 'protected' => $protected, 'total_copies' => $total, 'reason' => ''];
    }

    /**
     * 收割同源死导入副本：删 profile 目录 + 从 Local State 登记簿剔除（原子写，先备份）。
     * ego 运行中删从未加载过的 profile 目录是安全的（浏览器进程没有它们的句柄/内存态）；
     * 登记簿采用原子写，即便浏览器随后用内存态覆写导致条目短暂复活，也只是无害条目，
     * 目录不会回来，下次收割再清。
     *
     * @param list<string> $excludeIds 额外保护的 profile id（如本次导入新建的副本）
     * @return array{dry_run:bool,dead:int,reaped:int,protected:int,errors:list<string>,backup:string}
     */
    public function reapDeadImportCopies(string $browser, string $sourceProfileDir, bool $dryRun = false, array $excludeIds = []): array
    {
        $result = ['dry_run' => $dryRun, 'dead' => 0, 'reaped' => 0, 'protected' => 0, 'errors' => [], 'backup' => ''];
        $dir = $this->dataDir();
        if ($dir === null) {
            $result['errors'][] = 'ego data dir not found';
            return $result;
        }
        $found = $this->findDeadImportCopies($browser, $sourceProfileDir, $excludeIds);
        $result['dead'] = count($found['dead']);
        $result['protected'] = count($found['protected']);
        if ($found['dead'] === []) {
            return $result;
        }
        if ($dryRun) {
            return $result;
        }

        $stateFile = $dir . DIRECTORY_SEPARATOR . 'Local State';
        // 备份登记簿（小文件，滚动单份），出错可人工还原条目。
        if (is_file($stateFile)) {
            $backup = $dir . DIRECTORY_SEPARATOR . 'Local State.reap-backup';
            if (@copy($stateFile, $backup)) {
                $result['backup'] = $backup;
            }
        }

        $reaped = [];
        foreach ($found['dead'] as $id) {
            // 目录名必须就是登记簿 key（形如 "Profile 123"），拒绝任何越界字符。
            if (!preg_match('/^Profile \d+$/', $id)) {
                $result['errors'][] = 'skip unexpected profile id: ' . $id;
                continue;
            }
            $target = $dir . DIRECTORY_SEPARATOR . $id;
            if (!is_dir($target)) {
                $reaped[] = $id;
                continue;
            }
            if ($this->removeDirTree($target, $dir)) {
                $reaped[] = $id;
            } else {
                $result['errors'][] = 'failed to remove: ' . $id;
            }
        }
        $result['reaped'] = count($reaped);

        // 登记簿剔除已成功删除的条目（重读最新内容再改，缩小与浏览器覆写的竞态窗口）。
        if ($reaped !== []) {
            $state = $this->readLocalState();
            if ($state !== []) {
                foreach ($reaped as $id) {
                    unset($state['profile']['info_cache'][$id]);
                }
                if (isset($state['profile']['profiles_order']) && is_array($state['profile']['profiles_order'])) {
                    $state['profile']['profiles_order'] = array_values(array_filter(
                        $state['profile']['profiles_order'],
                        static fn($v) => !in_array((string)$v, $reaped, true),
                    ));
                }
                $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($json !== false) {
                    $tmp = $stateFile . '.reap-tmp';
                    if (@file_put_contents($tmp, $json) !== false) {
                        if (!@rename($tmp, $stateFile)) {
                            @unlink($tmp);
                            $result['errors'][] = 'local state rename failed';
                        }
                    } else {
                        $result['errors'][] = 'local state write failed';
                    }
                }
            }
        }
        return $result;
    }

    /** 递归删除目录树；$base 防越界：目标必须位于 $base 之内 */
    private function removeDirTree(string $target, string $base): bool
    {
        $realBase = realpath($base);
        $realTarget = realpath($target);
        if ($realBase === false || $realTarget === false) {
            return false;
        }
        if ($realTarget === $realBase || !str_starts_with($realTarget, $realBase . DIRECTORY_SEPARATOR)) {
            return false;
        }
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($realTarget, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $path = $file->getPathname();
                if ($file->isDir() && !$file->isLink()) {
                    @rmdir($path);
                } else {
                    @unlink($path);
                }
            }
            return @rmdir($realTarget);
        } catch (\Throwable) {
            return false;
        }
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
            \Weline\Framework\Runtime\SchedulerSystem::usleep(50000);
        }
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = is_array($status) ? (int)$status['exitcode'] : 1;
        return ['success' => $code === 0, 'stdout' => $stdout, 'stderr' => $stderr, 'exit_code' => $code];
    }
}
