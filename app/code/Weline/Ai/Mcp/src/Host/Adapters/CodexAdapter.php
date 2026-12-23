<?php

declare(strict_types=1);

namespace LearningMcp\Host\Adapters;

use LearningMcp\Host\HostAdapter;
use LearningMcp\Host\HostContext;

/**
 * Codex CLI reads MCP servers from ~/.codex/config.toml. We only append our
 * own table and never rewrite the rest of the file.
 */
final class CodexAdapter implements HostAdapter
{
    public function id(): string
    {
        return 'codex';
    }

    public function label(): string
    {
        return 'Codex CLI';
    }

    public function detect(HostContext $context): ?array
    {
        $path = $this->configPath($context);
        if (is_file($path)) {
            return ['host' => 'codex', 'confidence' => 85, 'evidence' => ['config:' . $path]];
        }
        if (getenv('CODEX_THREAD_ID') !== false) {
            return ['host' => 'codex', 'confidence' => 90, 'evidence' => ['env:CODEX_THREAD_ID']];
        }

        return null;
    }

    public function capabilities(): array
    {
        return [
            'mcp_stdio' => true,
            'mcp_http' => false,
            'instructions_file' => true,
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
        $entry = $context->serverEntry();
        $args = array_map(
            static fn (string $argument): string => json_encode($argument, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '""',
            $entry['args'],
        );
        $header = '[mcp_servers.' . $context->serverName . ']';
        $lines = [
            $header,
            'command = ' . json_encode($entry['command'], JSON_UNESCAPED_SLASHES),
            'args = [' . implode(', ', $args) . ']',
        ];
        if (!empty($entry['env']) && is_array($entry['env'])) {
            $lines[] = '';
            $lines[] = '[mcp_servers.' . $context->serverName . '.env]';
            foreach ($entry['env'] as $key => $value) {
                $lines[] = $key . ' = ' . json_encode((string) $value, JSON_UNESCAPED_SLASHES);
            }
        }

        return [
            'host' => 'codex',
            'operations' => [[
                'path' => $this->configPath($context),
                'format' => 'toml',
                'action' => 'append_block',
                'payload' => ['header' => $header, 'block' => implode("\n", $lines) . "\n"],
                'description' => 'register ' . $context->serverName . ' in Codex config.toml',
            ]],
            'warnings' => [],
        ];
    }

    public function status(HostContext $context): array
    {
        $path = $this->configPath($context);
        $exists = is_file($path);
        $registered = $exists
            && str_contains((string) file_get_contents($path), '[mcp_servers.' . $context->serverName . ']');

        return [
            'host' => 'codex',
            'label' => $this->label(),
            'config' => $path,
            'exists' => $exists,
            'registered' => $registered,
        ];
    }

    public function planUninstall(HostContext $context): array
    {
        return [
            'host' => 'codex',
            'operations' => [[
                'path' => $this->configPath($context),
                'format' => 'toml',
                'action' => 'remove_toml_table',
                'payload' => ['header' => '[mcp_servers.' . $context->serverName . ']'],
                'description' => 'remove ' . $context->serverName . ' from Codex config.toml',
            ]],
            'warnings' => [],
        ];
    }

    private function configPath(HostContext $context): string
    {
        return $context->home . '/.codex/config.toml';
    }
}
