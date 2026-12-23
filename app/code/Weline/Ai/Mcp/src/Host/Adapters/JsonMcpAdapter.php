<?php

declare(strict_types=1);

namespace LearningMcp\Host\Adapters;

use LearningMcp\Host\HostAdapter;
use LearningMcp\Host\HostContext;

/**
 * Shared behaviour for hosts that read a `mcpServers` object from JSON
 * (Cursor, Claude Code project scope, VS Code, generic .mcp.json).
 */
abstract class JsonMcpAdapter implements HostAdapter
{
    abstract protected function configPath(HostContext $context): string;

    /** @return list<string>|null */
    protected function environmentSignal(): ?array
    {
        return null;
    }

    public function detect(HostContext $context): ?array
    {
        $path = $this->configPath($context);
        if (is_file($path)) {
            return ['host' => $this->id(), 'confidence' => 85, 'evidence' => ['config:' . $path]];
        }
        $signal = $this->environmentSignal();
        if ($signal !== null) {
            return ['host' => $this->id(), 'confidence' => 90, 'evidence' => $signal];
        }

        return null;
    }

    public function capabilities(): array
    {
        return [
            'mcp_stdio' => true,
            'mcp_http' => false,
            'instructions_file' => false,
            'rules_file' => false,
            'hooks_pre_tool' => false,
            'hooks_post_tool' => false,
            'hooks_session' => false,
            'settings_ui' => false,
            'commands' => false,
            'skills' => false,
            'self_install' => true,
        ];
    }

    public function planInstall(HostContext $context): array
    {
        return [
            'host' => $this->id(),
            'operations' => [[
                'path' => $this->configPath($context),
                'format' => 'json',
                'action' => 'merge_json',
                'payload' => [
                    'mcpServers' => [
                        $context->serverName => $context->serverEntry(),
                    ],
                ],
                'description' => 'register ' . $context->serverName . ' in ' . $this->label(),
            ]],
            'warnings' => [],
        ];
    }

    public function status(HostContext $context): array
    {
        $path = $this->configPath($context);
        $registered = null;
        if (is_file($path)) {
            $document = json_decode((string) file_get_contents($path), true);
            $registered = is_array($document) && isset($document['mcpServers'][$context->serverName]);
        }

        return [
            'host' => $this->id(),
            'label' => $this->label(),
            'config' => $path,
            'exists' => is_file($path),
            'registered' => $registered,
        ];
    }

    public function planUninstall(HostContext $context): array
    {
        return [
            'host' => $this->id(),
            'operations' => [[
                'path' => $this->configPath($context),
                'format' => 'json',
                'action' => 'remove_json_key',
                'payload' => ['mcpServers', $context->serverName],
                'description' => 'remove ' . $context->serverName . ' from ' . $this->label(),
            ]],
            'warnings' => [],
        ];
    }
}
