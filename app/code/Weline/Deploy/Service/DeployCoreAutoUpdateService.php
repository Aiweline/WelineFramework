<?php

declare(strict_types=1);

namespace Weline\Deploy\Service;

use Weline\Framework\App\Env;

/**
 * 核心发布通道（Cron 轮询核心仓库 Tag → core:update -t <tag>）。
 *
 * 与业务 deploy:release 通道分离：
 * - 默认关闭（core_auto_update_enabled=0），后台开启后才轮询核心仓库 Tag；
 * - 应用状态独立存 var/deploy/core-auto-update.json，不污染发布历史 current.json；
 * - 与业务发布共用 DeployReleaseFlightGate（var/deploy/release.lock），并发时 skip；
 * - 失败冷却 15 分钟，同一 Tag 最多尝试 3 次，避免每分钟重复备份/失败。
 */
class DeployCoreAutoUpdateService
{
    public const DEFAULT_REPO_GITHUB = 'https://github.com/Aiweline/WelineFramework.git';
    public const DEFAULT_REPO_GITEE = 'https://gitee.com/aiweline/WelineFramework.git';

    public const RETRY_INTERVAL_SECONDS = 900;
    public const MAX_ATTEMPTS_PER_TAG = 3;
    private const TAG_LIST_TIMEOUT_SECONDS = 20;

    private const ENV_KEY_MAP = [
        'CORE_UPDATE_REPO_URL' => 'repo_url',
        'CORE_UPDATE_BRANCH_DEFAULT' => 'branch_default',
        'CORE_UPDATE_REPO_TOKEN' => 'repo_token',
        'CORE_UPDATE_REPO_USERNAME' => 'repo_username',
    ];

    public function __construct(
        private readonly DeployConfigService $config,
        private readonly DeployGitMetadataService $git,
        private readonly DeployCoreUpdateService $coreUpdate,
    ) {
    }

    public function statePath(string $deployRoot): string
    {
        $root = rtrim($deployRoot, "/\\");

        return $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'deploy'
            . DIRECTORY_SEPARATOR . 'core-auto-update.json';
    }

    /**
     * @return array<string, mixed>
     */
    public function readState(string $deployRoot): array
    {
        $path = $this->statePath($deployRoot);
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function writeState(string $deployRoot, array $state): void
    {
        $path = $this->statePath($deployRoot);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            return;
        }
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $json . "\n", LOCK_EX) !== false) {
            @rename($tmp, $path);
        }
    }

    /**
     * 一次轮询：启用时取核心仓最新 Tag，未应用且不在冷却/重试上限内则执行核心更新。
     *
     * @return array{skipped:bool,reason:string,tag:string,branch:string,success:bool,message:string,backup_id:string}
     */
    public function tick(?int $now = null): array
    {
        $now = $now ?? time();
        $result = [
            'skipped' => false,
            'reason' => '',
            'tag' => '',
            'branch' => '',
            'success' => false,
            'message' => '',
            'backup_id' => '',
        ];

        if (!$this->config->isCoreAutoUpdateEnabled()) {
            $result['skipped'] = true;
            $result['reason'] = 'core_auto_update_disabled';

            return $result;
        }

        $settings = $this->config->getSettings();
        $root = trim((string)($settings['deploy_root'] ?? ''));
        if ($root === '') {
            $root = rtrim(BP, "\\/");
        }
        if ($root === '' || !is_dir($root)) {
            $result['skipped'] = true;
            $result['reason'] = 'deploy_root_missing';

            return $result;
        }

        $coreConfig = $this->resolveCoreConfig();
        $branch = trim((string)($coreConfig['branch_default'] ?? ''));
        if ($branch === '') {
            $branch = 'dev';
        }
        $result['branch'] = $branch;

        $tags = $this->collectRemoteTags($this->resolveRepoCandidates($coreConfig), $root);
        if ($tags === []) {
            $result['skipped'] = true;
            $result['reason'] = 'remote_unreachable_or_no_tag';

            return $result;
        }

        \usort($tags, [DeployWebhookExpectWatchService::class, 'compareTags']);
        $newest = (string)\end($tags);
        $result['tag'] = $newest;

        $state = $this->readState($root);
        $lastApplied = trim((string)($state['last_applied_tag'] ?? ''));
        if ($lastApplied !== ''
            && DeployWebhookExpectWatchService::compareTags($lastApplied, $newest) >= 0
        ) {
            $result['skipped'] = true;
            $result['reason'] = 'already_updated';

            return $result;
        }

        $lastAttemptTag = trim((string)($state['last_attempt_tag'] ?? ''));
        $lastAttemptSuccess = !empty($state['last_attempt_success']);
        $sameFailedTag = $lastAttemptTag === $newest && !$lastAttemptSuccess;
        if ($sameFailedTag) {
            $attempts = (int)($state['attempts'] ?? 0);
            if ($attempts >= self::MAX_ATTEMPTS_PER_TAG) {
                $result['skipped'] = true;
                $result['reason'] = 'failed_max_attempts';

                return $result;
            }
            $lastAttemptAt = (int)($state['last_attempt_at'] ?? 0);
            if ($lastAttemptAt > 0 && ($now - $lastAttemptAt) < self::RETRY_INTERVAL_SECONDS) {
                $result['skipped'] = true;
                $result['reason'] = 'retry_cooldown';

                return $result;
            }
        }

        $runResult = $this->coreUpdate->run($branch, $newest);
        if (!empty($runResult['busy'])) {
            // 业务发布正在执行：不记失败、不消耗重试次数，下一轮再试。
            $result['skipped'] = true;
            $result['reason'] = 'release_busy';

            return $result;
        }

        $success = !empty($runResult['success']);
        $message = (string)($runResult['message'] ?? '');
        $backupId = (string)($runResult['backup_id'] ?? '');
        $attempts = $sameFailedTag ? ((int)($state['attempts'] ?? 0) + 1) : 1;

        $state['last_attempt_tag'] = $newest;
        $state['last_attempt_at'] = $now;
        $state['last_attempt_success'] = $success;
        $state['attempts'] = $success ? 0 : $attempts;
        $state['branch'] = $branch;
        $state['message'] = $message;
        $state['backup_id'] = $backupId;
        if ($success) {
            $state['last_applied_tag'] = $newest;
            $state['last_applied_at'] = date('c', $now);
        }
        $this->writeState($root, $state);

        $result['success'] = $success;
        $result['message'] = $message;
        $result['backup_id'] = $backupId;

        return $result;
    }

    /**
     * 核心更新配置：env.php core_update → .env CORE_UPDATE_* → 后台 DeployConfigService（后台最高优先级）。
     *
     * @return array<string, mixed>
     */
    private function resolveCoreConfig(): array
    {
        $config = [];
        try {
            $fromEnv = Env::getInstance()->getConfig('core_update');
            if (is_array($fromEnv)) {
                $config = array_merge($config, $fromEnv);
            }
        } catch (\Throwable) {
        }

        $envFile = rtrim(BP, "\\/") . DIRECTORY_SEPARATOR . '.env';
        if (is_file($envFile) && is_readable($envFile)) {
            $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach (is_array($lines) ? $lines : [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);
                if ((str_starts_with($value, '"') && str_ends_with($value, '"'))
                    || (str_starts_with($value, "'") && str_ends_with($value, "'"))
                ) {
                    $value = substr($value, 1, -1);
                }
                if (isset(self::ENV_KEY_MAP[$key])) {
                    $config[self::ENV_KEY_MAP[$key]] = $value;
                }
            }
        }

        try {
            $config = array_merge($config, $this->config->getCoreUpdateConfig());
        } catch (\Throwable) {
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $coreConfig
     * @return list<string>
     */
    private function resolveRepoCandidates(array $coreConfig): array
    {
        $configured = trim((string)($coreConfig['repo_url'] ?? ''));
        if ($configured !== '') {
            return [$this->buildRepoUrlWithAuth($configured, $coreConfig)];
        }

        return [
            $this->buildRepoUrlWithAuth(self::DEFAULT_REPO_GITHUB, $coreConfig),
            $this->buildRepoUrlWithAuth(self::DEFAULT_REPO_GITEE, $coreConfig),
        ];
    }

    /**
     * @param array<string, mixed> $coreConfig
     */
    private function buildRepoUrlWithAuth(string $repo, array $coreConfig): string
    {
        $token = trim((string)($coreConfig['repo_token'] ?? ''));
        $username = trim((string)($coreConfig['repo_username'] ?? ''));
        if ($token === '' || !str_starts_with($repo, 'http')) {
            return $repo;
        }
        $parsed = parse_url($repo);
        if ($parsed === false || !isset($parsed['host'])) {
            return $repo;
        }
        $scheme = (string)($parsed['scheme'] ?? 'https');
        $host = (string)$parsed['host'];
        $path = (string)($parsed['path'] ?? '');
        if (isset($parsed['port']) && $parsed['port'] !== 80 && $parsed['port'] !== 443) {
            $host .= ':' . $parsed['port'];
        }
        $user = $username !== '' ? $username : 'oauth2';

        return $scheme . '://' . rawurlencode($user) . ':' . rawurlencode($token) . '@' . $host . $path;
    }

    /**
     * 汇总所有可达仓库候选的 Tag（双源同名去重）。
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    private function collectRemoteTags(array $candidates, string $root): array
    {
        $tags = [];
        foreach ($candidates as $repoUrl) {
            $names = $this->git->listRemoteTagNamesWithTimeout($repoUrl, $root, self::TAG_LIST_TIMEOUT_SECONDS);
            if ($names === null) {
                continue;
            }
            foreach ($names as $name) {
                $name = trim((string)$name);
                if ($name !== '' && DeployCoreUpdateService::isValidTagName($name)) {
                    $tags[$name] = true;
                }
            }
        }

        return array_keys($tags);
    }
}
