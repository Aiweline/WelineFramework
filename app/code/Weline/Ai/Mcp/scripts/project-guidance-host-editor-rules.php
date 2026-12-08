<?php

declare(strict_types=1);

/**
 * Ensure helper: sync MCP-generated Cursor alwaysApply rules into the repo worktree.
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Support.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Config.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'ProjectResolver.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'HostEditorRulesGenerator.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'HostCursorHooksGenerator.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'HostAgentProtocolGenerator.php';
require_once dirname(__FILE__) . DIRECTORY_SEPARATOR . 'project-guidance-mcp-server.php';

/**
 * @return array<string, mixed>
 */
function welineGuidanceSyncHostEditorRules(string $repoRoot): array
{
    $mcpRoot = dirname(__DIR__);
    $configPath = \LearningMcp\Config::defaultPath();

    $rulesAndHooks = \LearningMcp\HostEditorRulesGenerator::syncCursorRulesAndHooks($repoRoot, $mcpRoot, $configPath);
    // Host-agnostic cold-start protocol: inject the MCP-generated block into
    // AGENTS.md / CLAUDE.md so EVERY host session (not only Cursor) learns that
    // weline_project_intelligence exists and prepare_project is mandatory.
    $agentsProtocol = \LearningMcp\HostAgentProtocolGenerator::syncAgentsProtocol($repoRoot, $mcpRoot);
    // Claude Code 项目级注册：仓根 .mcp.json 必须有 weline 条目（禁留空壳）。
    $projectMcpJson = ['schema_version' => 'project-mcp-json-sync.v1', 'ready' => false, 'changed' => false, 'reason' => 'context_failed'];
    try {
        $context = welineMcpServerBuildContext($mcpRoot);
        $projectMcpJson = \LearningMcp\HostAgentProtocolGenerator::syncProjectMcpJson(
            $repoRoot,
            $context['server_config'],
            WELINE_PROJECT_INTELLIGENCE_MCP_SERVER,
        );
    } catch (\Throwable $exception) {
        $projectMcpJson['reason'] = 'exception:' . substr($exception->getMessage(), 0, 200);
    }

    return [
        'schema_version' => 'host-editor-rules-sync.v2',
        'ready' => (bool) ($rulesAndHooks['ready'] ?? false)
            && (bool) ($agentsProtocol['ready'] ?? false)
            && (bool) ($projectMcpJson['ready'] ?? false),
        'changed' => (bool) ($rulesAndHooks['changed'] ?? false)
            || (bool) ($agentsProtocol['changed'] ?? false)
            || (bool) ($projectMcpJson['changed'] ?? false),
        'written' => array_values(array_unique(array_merge(
            is_array($rulesAndHooks['written'] ?? null) ? $rulesAndHooks['written'] : [],
            is_array($agentsProtocol['written'] ?? null) ? $agentsProtocol['written'] : [],
            ($projectMcpJson['changed'] ?? false) === true ? ['.mcp.json'] : [],
        ))),
        'paths' => array_merge(
            is_array($rulesAndHooks['paths'] ?? null) ? $rulesAndHooks['paths'] : [],
            is_array($agentsProtocol['paths'] ?? null) ? $agentsProtocol['paths'] : [],
            isset($projectMcpJson['path']) ? ['.mcp.json' => (string) $projectMcpJson['path']] : [],
        ),
        'rules_hooks' => $rulesAndHooks,
        'agents_protocol' => $agentsProtocol,
        'project_mcp_json' => $projectMcpJson,
        'reason' => trim(
            (string) ($rulesAndHooks['reason'] ?? '')
            . ';' . (string) ($agentsProtocol['reason'] ?? '')
            . ';.mcp.json:' . (string) ($projectMcpJson['reason'] ?? ''),
            ';',
        ),
    ];
}
