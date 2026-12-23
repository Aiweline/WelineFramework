<?php

declare(strict_types=1);

namespace LearningMcp\Host\Adapters;

use LearningMcp\Host\HostContext;

final class CursorAdapter extends JsonMcpAdapter
{
    public function id(): string
    {
        return 'cursor';
    }

    public function label(): string
    {
        return 'Cursor';
    }

    protected function configPath(HostContext $context): string
    {
        return $context->home . '/.cursor/mcp.json';
    }

    protected function environmentSignal(): ?array
    {
        return getenv('CURSOR_AGENT') !== false ? ['env:CURSOR_AGENT'] : null;
    }
}

final class ClaudeCodeAdapter extends JsonMcpAdapter
{
    public function id(): string
    {
        return 'claude-code';
    }

    public function label(): string
    {
        return 'Claude Code';
    }

    protected function configPath(HostContext $context): string
    {
        return $context->repository . '/.mcp.json';
    }

    protected function environmentSignal(): ?array
    {
        return getenv('CLAUDECODE') !== false ? ['env:CLAUDECODE'] : null;
    }
}

final class VscodeAdapter extends JsonMcpAdapter
{
    public function id(): string
    {
        return 'vscode';
    }

    public function label(): string
    {
        return 'VS Code / Copilot';
    }

    protected function configPath(HostContext $context): string
    {
        return $context->repository . '/.vscode/mcp.json';
    }

    protected function environmentSignal(): ?array
    {
        if (getenv('VSCODE_PID') !== false || getenv('TERM_PROGRAM') === 'vscode') {
            return ['env:VSCODE'];
        }

        return null;
    }
}

final class GenericAdapter extends JsonMcpAdapter
{
    public function id(): string
    {
        return 'generic';
    }

    public function label(): string
    {
        return 'Generic MCP (.mcp.json)';
    }

    protected function configPath(HostContext $context): string
    {
        return $context->home . '/.mcp.json';
    }
}
