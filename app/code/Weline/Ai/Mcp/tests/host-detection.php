<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/project-guidance-mcp-install.php';
require_once dirname(__DIR__) . '/scripts/project-guidance-reload-policy.php';
require_once dirname(__DIR__) . '/src/bootstrap.php';

$failed = false;
$check = static function (bool $passed, string $label) use (&$failed): void {
    fwrite($passed ? STDOUT : STDERR, sprintf("[%s] %s\n", $passed ? 'PASS' : 'FAIL', $label));
    $failed = $failed || !$passed;
};
$installed = ['binary_found' => true, 'ready' => true];
$check(
    welineMcpInstallDetectPrimaryHost($installed, $installed, 'codex_app_server') === 'codex',
    'Codex runtime wins over installed Cursor and Claude binaries',
);
$check(
    welineMcpInstallDetectPrimaryHost($installed, $installed, 'cursor') === 'cursor',
    'explicit cursor host kind maps to cursor',
);
$check(
    welineMcpInstallDetectPrimaryHost($installed, $installed, 'other') === 'unknown',
    'installed editor binaries do not prove the active host',
);

$unknownGuidance = welineMcpInstallResolveGuidance(dirname(__DIR__), 'other');
$unknownInstall = $unknownGuidance['hosts']['unknown']['install'] ?? null;
$check(
    is_array($unknownInstall) && ($unknownInstall['mode'] ?? '') === 'agent_resolve_host_config',
    'unknown host gets an actionable agent-resolve plan instead of a dead end',
);
$unknownProbe = $unknownGuidance['hosts']['unknown']['host'] ?? [];
$check(
    array_key_exists('ready', $unknownProbe) && $unknownProbe['ready'] === null
        && array_key_exists('primary_ready', $unknownGuidance) && $unknownGuidance['primary_ready'] === null,
    'unknown host keeps primary_ready null so host reload policy is unchanged',
);
$unknownTargets = is_array($unknownInstall)
    ? ($unknownInstall['steps'][0]['known_targets'] ?? [])
    : [];
$check(
    ($unknownTargets['workbuddy']['config'] ?? '') === '~/.workbuddy-ai/mcp.json',
    'unknown-host targets document the WorkBuddy MCP config location',
);
$check(
    str_contains((string) ($unknownGuidance['agent_next_action'] ?? ''), 'primary_host=unknown'),
    'unknown-host next action tells the agent to self-register instead of doing nothing',
);
$check(
    ($unknownGuidance['registration']['command'] ?? '') !== ''
        && is_array($unknownGuidance['registration']['args'] ?? null),
    'unknown-host guidance still carries the registration payload for any editor',
);

$previousCursorAgent = getenv('CURSOR_AGENT');
$previousCursorRole = getenv('CURSOR_EXTENSION_HOST_ROLE');
$previousCodexThread = getenv('CODEX_THREAD_ID');
$previousClaude = getenv('CLAUDECODE');
$previousTerm = getenv('TERM_PROGRAM');
putenv('CODEX_THREAD_ID');
putenv('CLAUDECODE');
putenv('TERM_PROGRAM');
putenv('CURSOR_EXTENSION_HOST_ROLE');
putenv('CURSOR_AGENT=1');
$check(
    welineMcpInstallDetectPrimaryHost([], [], null) === 'cursor',
    'CURSOR_AGENT env selects cursor without TERM_PROGRAM',
);
putenv('CURSOR_AGENT');
if ($previousCursorAgent !== false) {
    putenv('CURSOR_AGENT=' . $previousCursorAgent);
}
if ($previousCursorRole !== false) {
    putenv('CURSOR_EXTENSION_HOST_ROLE=' . $previousCursorRole);
}
if ($previousCodexThread !== false) {
    putenv('CODEX_THREAD_ID=' . $previousCodexThread);
}
if ($previousClaude !== false) {
    putenv('CLAUDECODE=' . $previousClaude);
}
if ($previousTerm !== false) {
    putenv('TERM_PROGRAM=' . $previousTerm);
}

$zedEnvSnapshot = [
    'CODEX_THREAD_ID' => getenv('CODEX_THREAD_ID'),
    'CLAUDECODE' => getenv('CLAUDECODE'),
    'CURSOR_AGENT' => getenv('CURSOR_AGENT'),
    'CURSOR_EXTENSION_HOST_ROLE' => getenv('CURSOR_EXTENSION_HOST_ROLE'),
    'TERM_PROGRAM' => getenv('TERM_PROGRAM'),
];
putenv('CODEX_THREAD_ID');
putenv('CLAUDECODE');
putenv('CURSOR_AGENT');
putenv('CURSOR_EXTENSION_HOST_ROLE');
putenv('TERM_PROGRAM=zed');
$check(
    welineMcpInstallDetectPrimaryHost([], [], null) === 'zed',
    'TERM_PROGRAM=zed selects the zed host without other host env vars',
);
foreach ($zedEnvSnapshot as $zedEnvKey => $zedEnvValue) {
    putenv($zedEnvValue === false ? $zedEnvKey : $zedEnvKey . '=' . $zedEnvValue);
}

$zedGuidance = welineMcpInstallResolveGuidance(dirname(__DIR__), 'zed');
$check(
    ($zedGuidance['primary_host'] ?? '') === 'zed'
        && is_array($zedGuidance['hosts']['zed'] ?? null)
        && ($zedGuidance['hosts']['zed']['schema_version'] ?? '') === 'zed-mcp-install.v1',
    'zed is a first-class host entry with its own install envelope',
);
$zedProbe = is_array($zedGuidance['hosts']['zed']['host'] ?? null) ? $zedGuidance['hosts']['zed']['host'] : [];
$check(
    array_key_exists('ready', $zedProbe) && array_key_exists('config_path', $zedProbe),
    'zed probe reports readiness plus the settings path without parsing JSONC',
);
$zedTargets = welineMcpInstallHostConfigTargets();
$check(
    str_contains((string) ($zedTargets['zed']['config'] ?? ''), '~/.config/zed/settings.json'),
    'known targets document the Zed user-level JSONC settings path',
);
$zedPlan = welineMcpInstallZedInstallPlan('~/.config/zed/settings.json', WELINE_PROJECT_INTELLIGENCE_MCP_SERVER, [
    'command' => 'php',
    'args' => ['/tmp/learning-mcp'],
    'cwd' => '/tmp/repo',
    'env' => ['LEARNING_MCP_BOUND_REPOSITORY' => '/tmp/repo'],
]);
$check(
    ($zedPlan['mode'] ?? '') === 'session_install'
        && str_contains((string) ($zedPlan['summary'] ?? ''), '禁止整文件重写')
        && str_contains((string) ($zedPlan['summary'] ?? ''), '保留')
        && ($zedPlan['anchor'] ?? '') === '"context_servers": {',
    'zed install plan forbids whole-file rewrite and protects JSONC comments',
);
$zedEntry = is_array($zedPlan['context_server_entry'][WELINE_PROJECT_INTELLIGENCE_MCP_SERVER] ?? null)
    ? $zedPlan['context_server_entry'][WELINE_PROJECT_INTELLIGENCE_MCP_SERVER]
    : [];
$check(
    isset($zedEntry['command'], $zedEntry['args'])
        && !array_key_exists('cwd', $zedEntry)
        && ($zedEntry['env']['LEARNING_MCP_BOUND_REPOSITORY'] ?? '') === '/tmp/repo',
    'zed context_servers entry keeps command/args/env and drops unsupported cwd',
);

$decision = welineGuidanceReloadDecision(['kind' => 'codex_app_server', 'current' => false], false, true);
$check(
    $decision['reload_required'] === false && $decision['plugin_refresh_deferred'] === true,
    'source changes do not require restarting the Codex app-server',
);

$temporary = sys_get_temp_dir() . '/weline-host-detection-' . bin2hex(random_bytes(5));
$runner = new \LearningMcp\ProcessRunner();
try {
    $result = $runner->run([
        PHP_BINARY,
        dirname(__DIR__) . '/scripts/install.php',
        'install',
        '--dry-run',
        '--config=' . $temporary . '/config.yaml',
        '--marketplace-dir=' . $temporary . '/marketplace',
    ], dirname(__DIR__), '', 30);
    $check($result['exit_code'] === 0, 'isolated installer generates the real plugin configuration');
    $configuration = json_decode((string) file_get_contents(
        $temporary . '/marketplace/plugins/weline-project-intelligence/.mcp.json',
    ), true, 512, JSON_THROW_ON_ERROR);
    $enabled = $configuration['mcpServers']['weline-project-intelligence']['enabled_tools'] ?? [];
    $expected = [
        'code_graph_query',
        'compliance_explain',
        'compliance_findings',
        'compliance_rulesets',
        'compliance_scan',
        'get_indexed_document',
        'get_skill',
        'health',
        'prepare_project',
        'project_index_status',
        'repair_project_docs',
        'resolve_skill',
        'resolve_task_context',
        'search_project_knowledge',
    ];
    $sortedEnabled = is_array($enabled) ? $enabled : [];
    sort($sortedEnabled);
    $check($sortedEnabled === $expected, 'plugin enabled_tools equals the index, compliance and knowledge tools');
} finally {
    if (is_dir($temporary)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($temporary);
    }
}

exit($failed ? 1 : 0);
