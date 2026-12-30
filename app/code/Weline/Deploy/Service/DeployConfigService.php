<?php

declare(strict_types=1);

namespace Weline\Deploy\Service;

use Weline\SystemConfig\Api\ConfigStore as SystemConfig;

class DeployConfigService
{
    public const MODULE = 'Weline_Deploy';
    public const CONFIG_KEY = 'deploy_settings';

    public const TRIGGER_MODE_BRANCH = 'branch';
    public const TRIGGER_MODE_TAG    = 'tag';
    public const TRIGGER_MODE_BOTH   = 'both';

    public const TRIGGER_MODES = [
        self::TRIGGER_MODE_BRANCH,
        self::TRIGGER_MODE_TAG,
        self::TRIGGER_MODE_BOTH,
    ];

    public const SECRET_KEYS = [
        'project_token',
        'core_repo_token',
        'webhook_secret',
        'cloudflare_api_token',
        'deploy_probe_token',
    ];

    public function __construct(
        private readonly SystemConfig $systemConfig
    ) {
    }

    public function getDefaults(): array
    {
        return [
            'deploy_root' => '',
            'project_repo_url' => '',
            'project_branch' => '',
            'project_remote' => 'origin',
            'project_username' => '',
            'project_token' => '',
            'git_update_mode' => 'reset',
            'deploy_force_reset' => '0',
            'deploy_switch_branch' => '0',
            'git_submodule_update' => '0',
            'backup_before_deploy' => '',
            'clean_before_deploy' => '',
            'run_composer_install' => '0',
            'composer_command' => 'composer install --no-dev --prefer-dist --optimize-autoloader',
            'post_deploy_command' => '',
            'core_repo_url' => '',
            'core_branch_default' => '',
            'core_repo_username' => '',
            'core_repo_token' => '',
            'core_auto_update_enabled' => '0',
            'webhook_host' => '127.0.0.1',
            'webhook_port' => '9097',
            'webhook_path' => '',
            'webhook_secret' => '',
            'webhook_pierce_ack_hash' => '',
            'webhook_branch' => '',
            'webhook_bash' => 'bash',
            'webhook_enabled' => '0',
            'cron_update_enabled' => '1',
            'deploy_trigger_mode' => self::TRIGGER_MODE_TAG,
            'webhook_allow_tag_deploy' => '0',
            'webhook_tag_prefix' => '',
            'deploy_probe_token' => '',
            'cloudflare_enabled' => '0',
            'cloudflare_api_token' => '',
            'cloudflare_zone_id' => '',
        ];
    }

    /**
     * Webhook ingress enabled. Reads stored only (never merge defaults).
     * Absent key + non-empty webhook_path → enabled (legacy).
     */
    public function isWebhookEnabled(): bool
    {
        $stored = $this->getStoredSettings();
        if (array_key_exists('webhook_enabled', $stored)) {
            return (string)$stored['webhook_enabled'] === '1';
        }

        return trim((string)($stored['webhook_path'] ?? '')) !== '';
    }

    /**
     * Cron remote-poll auto-enqueue. Reads stored only; absent key → enabled.
     */
    public function isCronUpdateEnabled(): bool
    {
        $stored = $this->getStoredSettings();
        if (array_key_exists('cron_update_enabled', $stored)) {
            return (string)$stored['cron_update_enabled'] === '1';
        }

        return true;
    }

    /**
     * 核心自动更新（核心仓 Tag 轮询 → core:update -t）。默认关闭，只读 stored。
     * 缺席即关闭：核心更新是高权限操作，不能像业务发布那样默认开启。
     */
    public function isCoreAutoUpdateEnabled(): bool
    {
        $stored = $this->getStoredSettings();

        return array_key_exists('core_auto_update_enabled', $stored)
            && (string)$stored['core_auto_update_enabled'] === '1';
    }

    /**
     * Persist channel defaults once so Config UI save cannot clobber legacy webhook.
     *
     * Product default (HARD): Cron + Tag — sites poll origin for new tags; Webhook is optional.
     * Core auto-update is OFF by default (high-privilege channel, opt-in via backend).
     *
     * @return bool true when stored settings were written
     */
    public function ensureChannelDefaults(): bool
    {
        $stored = $this->getStoredSettings();
        $changed = false;

        if (!array_key_exists('webhook_enabled', $stored)) {
            $path = trim((string)($stored['webhook_path'] ?? ''));
            $stored['webhook_enabled'] = $path !== '' ? '1' : '0';
            $changed = true;
        }
        if (!array_key_exists('cron_update_enabled', $stored)) {
            $stored['cron_update_enabled'] = '1';
            $changed = true;
        }
        // Absent trigger mode → pin Tag (do not infer branch from legacy allow_tag=0).
        if (!array_key_exists('deploy_trigger_mode', $stored)
            || !in_array((string)$stored['deploy_trigger_mode'], self::TRIGGER_MODES, true)
        ) {
            $stored['deploy_trigger_mode'] = self::TRIGGER_MODE_TAG;
            $changed = true;
        }
        if (!array_key_exists('core_auto_update_enabled', $stored)) {
            $stored['core_auto_update_enabled'] = '0';
            $changed = true;
        }
        if (!$changed) {
            return false;
        }

        return $this->saveSettings(array_merge($this->getDefaults(), $stored));
    }

    /**
     * 获取生效的触发模式（兼容旧配置 webhook_allow_tag_deploy）。
     *
     * 产品默认：仅 Tag。未写 deploy_trigger_mode 时不再把 allow_tag=0 当成「仅分支」。
     */
    public function getEffectiveTriggerMode(): string
    {
        $storedSettings = $this->getStoredSettings();
        $mode = (string)($storedSettings['deploy_trigger_mode'] ?? '');

        if ($mode !== '' && in_array($mode, self::TRIGGER_MODES, true)) {
            return $mode;
        }

        // Legacy: allow_tag=1 → both; otherwise product default Tag (not branch).
        if (array_key_exists('webhook_allow_tag_deploy', $storedSettings)
            && (string)($storedSettings['webhook_allow_tag_deploy'] ?? '0') === '1'
        ) {
            return self::TRIGGER_MODE_BOTH;
        }

        return self::TRIGGER_MODE_TAG;
    }

    public function getSettings(): array
    {
        return array_merge($this->getDefaults(), $this->getStoredSettings());
    }

    public function getStoredSettings(): array
    {
        try {
            $raw = $this->systemConfig->getConfig(self::CONFIG_KEY, self::MODULE, SystemConfig::area_BACKEND);
        } catch (\Throwable) {
            return [];
        }

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $allowed = array_keys($this->getDefaults());
        return array_intersect_key($decoded, array_flip($allowed));
    }

    public function saveSettings(array $settings): bool
    {
        $allowed = array_keys($this->getDefaults());
        $filtered = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $settings)) {
                continue;
            }
            $value = $settings[$key];
            if (is_bool($value)) {
                $filtered[$key] = $value ? '1' : '0';
                continue;
            }
            if (is_int($value) || is_float($value)) {
                $filtered[$key] = (string)$value;
                continue;
            }
            if (is_string($value)) {
                $filtered[$key] = trim($value);
            }
        }

        $saved = $this->systemConfig->setConfig(
            self::CONFIG_KEY,
            json_encode($filtered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            self::MODULE,
            SystemConfig::area_BACKEND
        );

        if ($saved && (
            array_key_exists('webhook_path', $filtered)
            || array_key_exists('webhook_enabled', $filtered)
        )) {
            try {
                (new DeployWebhookRouteService($this))->clearCache();
            } catch (\Throwable) {
            }
        }

        return $saved;
    }

    public function getProjectDeployConfig(): array
    {
        $settings = $this->getSettings();
        $map = [
            'project_repo_url' => 'GIT_REPO_URL',
            'project_branch' => 'GIT_BRANCH',
            'project_username' => 'GIT_USERNAME',
            'project_token' => 'GIT_TOKEN',
            'backup_before_deploy' => 'BACKUP_BEFORE_DEPLOY',
            'clean_before_deploy' => 'CLEAN_BEFORE_DEPLOY',
            'project_remote' => 'GIT_REMOTE_NAME',
            'run_composer_install' => 'RUN_COMPOSER_INSTALL',
            'composer_command' => 'COMPOSER_COMMAND',
            'post_deploy_command' => 'POST_DEPLOY_COMMAND',
            'git_update_mode' => 'GIT_UPDATE_MODE',
        ];

        return $this->mappedNonEmptyConfig($settings, $map);
    }

    public function getCoreUpdateConfig(): array
    {
        $settings = $this->getSettings();
        $map = [
            'core_repo_url' => 'repo_url',
            'core_branch_default' => 'branch_default',
            'core_repo_token' => 'repo_token',
            'core_repo_username' => 'repo_username',
        ];

        return $this->mappedNonEmptyConfig($settings, $map);
    }

    public function getWebhookShellConfig(): array
    {
        $settings = $this->getSettings();
        $map = [
            'deploy_root' => 'DEPLOY_ROOT',
            'project_remote' => 'GIT_REMOTE',
            'project_repo_url' => 'GIT_REMOTE_URL',
            'project_branch' => 'GIT_BRANCH',
            'git_update_mode' => 'GIT_UPDATE_MODE',
            'deploy_force_reset' => 'DEPLOY_FORCE_RESET',
            'deploy_switch_branch' => 'DEPLOY_SWITCH_BRANCH',
            'git_submodule_update' => 'GIT_SUBMODULE_UPDATE',
            'run_composer_install' => 'RUN_COMPOSER_INSTALL',
            'composer_command' => 'COMPOSER_COMMAND',
            'post_deploy_command' => 'POST_DEPLOY_COMMAND',
            'webhook_host' => 'WEBHOOK_HOST',
            'webhook_port' => 'WEBHOOK_PORT',
            'webhook_path' => 'WEBHOOK_PATH',
            'webhook_secret' => 'WEBHOOK_SECRET',
            'webhook_branch' => 'WEBHOOK_BRANCH',
            'webhook_bash' => 'WEBHOOK_BASH',
            'deploy_trigger_mode' => 'DEPLOY_TRIGGER_MODE',
            'webhook_allow_tag_deploy' => 'WEBHOOK_ALLOW_TAG_DEPLOY',
            'webhook_tag_prefix' => 'WEBHOOK_TAG_PREFIX',
            'cloudflare_enabled' => 'CLOUDFLARE_ENABLED',
            'cloudflare_api_token' => 'CLOUDFLARE_API_TOKEN',
            'cloudflare_zone_id' => 'CLOUDFLARE_ZONE_ID',
        ];

        return $this->mappedNonEmptyConfig($settings, $map);
    }

    private function mappedNonEmptyConfig(array $settings, array $map): array
    {
        $config = [];
        foreach ($map as $sourceKey => $targetKey) {
            $value = $settings[$sourceKey] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $config[$targetKey] = trim($value);
            }
        }

        return $config;
    }
}
