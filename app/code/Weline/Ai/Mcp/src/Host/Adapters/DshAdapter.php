<?php

declare(strict_types=1);

namespace LearningMcp\Host\Adapters;

use LearningMcp\Host\HostAdapter;
use LearningMcp\Host\HostContext;
use LearningMcp\Plugin\SettingsStore;

/**
 * DSH is a hook-capable host that owns its own plugin/MCP registration.
 * weline-plugin contributes the shared settings surface (managed from the
 * Weline backend) and reports DSH state; it never rewrites DSH configuration.
 */
final class DshAdapter implements HostAdapter
{
    public function id(): string
    {
        return 'dsh';
    }

    public function label(): string
    {
        return 'DSH';
    }

    public function detect(HostContext $context): ?array
    {
        $path = $context->home . '/.dsh';
        if (is_dir($path)) {
            return ['host' => 'dsh', 'confidence' => 80, 'evidence' => ['dir:' . $path]];
        }

        return null;
    }

    public function capabilities(): array
    {
        return [
            'mcp_stdio' => true,
            'mcp_http' => false,
            'instructions_file' => true,
            'rules_file' => true,
            'hooks_pre_tool' => true,
            'hooks_post_tool' => true,
            'hooks_session' => true,
            'settings_ui' => true,
            'commands' => true,
            'skills' => true,
            'self_install' => false,
        ];
    }

    public function planInstall(HostContext $context): array
    {
        return [
            'host' => 'dsh',
            'operations' => [],
            'warnings' => [
                'DSH owns its MCP/plugin registration; no DSH config file is written.',
                'weline-plugin settings are managed at the Weline web admin: ' . SettingsStore::defaultPath(),
            ],
        ];
    }

    public function status(HostContext $context): array
    {
        return [
            'host' => 'dsh',
            'label' => $this->label(),
            'config' => $context->home . '/.dsh',
            'exists' => is_dir($context->home . '/.dsh'),
            'registered' => null,
            'settings' => SettingsStore::defaultPath(),
            'policy_manifest' => $this->policyManifest($context),
            'managed_by' => 'dsh-host',
        ];
    }

    /**
     * The host-agnostic policy package shipped with the DSH adapter, when installed.
     * WELINE_DSH_POLICY_MANIFEST overrides discovery for non-standard profiles.
     */
    private function policyManifest(HostContext $context): ?string
    {
        $configured = getenv('WELINE_DSH_POLICY_MANIFEST');
        if (is_string($configured) && $configured !== '') {
            return is_file($configured) ? $configured : null;
        }
        foreach (glob($context->home . '/.dsh/profiles/*/weline-better-dsh/packages/weline-policy/manifest.json') ?: [] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function planUninstall(HostContext $context): array
    {
        return [
            'host' => 'dsh',
            'operations' => [],
            'warnings' => ['DSH configuration is owned by the DSH host and is not modified by weline-plugin.'],
        ];
    }
}
