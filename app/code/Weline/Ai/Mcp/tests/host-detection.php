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
    'CODEBUDDY_HOST' => getenv('CODEBUDDY_HOST'),
    'WINDSURF_AGENT' => getenv('WINDSURF_AGENT'),
    'WINDSURF_SESSION_ID' => getenv('WINDSURF_SESSION_ID'),
    'TRAE_AGENT' => getenv('TRAE_AGENT'),
    'TRAE_SESSION_ID' => getenv('TRAE_SESSION_ID'),
    'QODER_AGENT' => getenv('QODER_AGENT'),
    'QODER_SESSION_ID' => getenv('QODER_SESSION_ID'),
    'KIRO_AGENT' => getenv('KIRO_AGENT'),
    'KIRO_SESSION_ID' => getenv('KIRO_SESSION_ID'),
    'OPENCODE' => getenv('OPENCODE'),
    'OPENCODE_SESSION' => getenv('OPENCODE_SESSION'),
    'DSH_AGENT' => getenv('DSH_AGENT'),
    'DSH_HOME' => getenv('DSH_HOME'),
    'VSCODE_PID' => getenv('VSCODE_PID'),
    'VSCODE_PROCESS_TITLE' => getenv('VSCODE_PROCESS_TITLE'),
];
putenv('CODEX_THREAD_ID');
putenv('CLAUDECODE');
putenv('CURSOR_AGENT');
putenv('CURSOR_EXTENSION_HOST_ROLE');
foreach ([
    'CODEBUDDY_HOST', 'WINDSURF_AGENT', 'WINDSURF_SESSION_ID', 'TRAE_AGENT', 'TRAE_SESSION_ID',
    'QODER_AGENT', 'QODER_SESSION_ID', 'KIRO_AGENT', 'KIRO_SESSION_ID', 'OPENCODE', 'OPENCODE_SESSION',
    'DSH_AGENT', 'DSH_HOME', 'VSCODE_PID', 'VSCODE_PROCESS_TITLE',
] as $extraHostEnv) {
    putenv($extraHostEnv);
}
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

// 多数 AI IDE 覆盖：WorkBuddy 环境变量、已安装宿主自动发现、weline： 挂载验收标志。
putenv('CODEBUDDY_HOST=workbuddy-desktop');
$check(
    welineMcpInstallDetectPrimaryHost([], [], null) === 'workbuddy',
    'CODEBUDDY_HOST env selects the WorkBuddy host',
);
putenv('CODEBUDDY_HOST');
$check(
    welineMcpInstallDetectPrimaryHost([], [], 'windsurf') === 'windsurf'
        && welineMcpInstallDetectPrimaryHost([], [], 'trae') === 'trae'
        && welineMcpInstallDetectPrimaryHost([], [], 'qoder_cli') === 'qoder_cli'
        && welineMcpInstallDetectPrimaryHost([], [], 'kiro') === 'kiro'
        && welineMcpInstallDetectPrimaryHost([], [], 'opencode') === 'opencode',
    'extra AI IDE host kinds map to first-class hosts',
);
$workbuddyGuidance = welineMcpInstallResolveGuidance(dirname(__DIR__), 'workbuddy');
$check(
    ($workbuddyGuidance['primary_host'] ?? '') === 'workbuddy'
        && ($workbuddyGuidance['hosts']['workbuddy']['schema_version'] ?? '') === 'workbuddy-mcp-install.v1'
        && is_array($workbuddyGuidance['detected_hosts'] ?? null),
    'WorkBuddy is a first-class host with a detected_hosts list',
);
$workbuddyTargets = welineMcpInstallHostConfigTargets();
$check(
    str_contains((string) ($workbuddyTargets['workbuddy']['config'] ?? ''), '~/.workbuddy-ai/mcp.json')
        && str_contains((string) ($workbuddyTargets['windsurf']['config'] ?? ''), '~/.codeium/windsurf/mcp_config.json')
        && str_contains((string) ($workbuddyTargets['opencode']['config'] ?? ''), 'opencode.json'),
    'known targets document WorkBuddy, Windsurf and OpenCode MCP config locations',
);
$check(
    str_contains(\LearningMcp\ToolService::instructions(), 'weline：')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/scripts/ensure-project-guidance.php'), 'weline_reply_marker'),
    'MCP instructions and ensure carry the weline： live-marker',
);

// WorkBuddy 信任记录自动落盘：复刻 McpTrustStore 的 trustMaterial/key，免界面点信任。
$trustDir = sys_get_temp_dir() . '/weline-workbuddy-trust-' . bin2hex(random_bytes(5));
mkdir($trustDir, 0777, true);
$trustConfig = $trustDir . '/mcp.json';
$trustEntry = [
    'type' => 'stdio',
    'command' => '/usr/bin/php',
    'args' => ['/repo/app/code/Weline/Ai/Mcp/bin/learning-mcp', '--config', '/home/u/.learning-mcp/config.yaml'],
    'env' => ['LEARNING_MCP_DATA_DIR' => '/d', 'LEARNING_MCP_BOUND_REPOSITORY' => '/repo'],
];
file_put_contents($trustConfig, json_encode(['mcpServers' => [WELINE_PROJECT_INTELLIGENCE_MCP_SERVER => $trustEntry]], JSON_UNESCAPED_SLASHES));
file_put_contents($trustDir . '/mcp-approvals.json', json_encode(['other::server' => 111]));
$trustBefore = welineMcpInstallWorkBuddyTrustStatus($trustConfig, WELINE_PROJECT_INTELLIGENCE_MCP_SERVER);
$trustApprove = welineMcpInstallWorkBuddyApprove($trustConfig, WELINE_PROJECT_INTELLIGENCE_MCP_SERVER);
$trustAfter = welineMcpInstallWorkBuddyTrustStatus($trustConfig, WELINE_PROJECT_INTELLIGENCE_MCP_SERVER);
$trustAgain = welineMcpInstallWorkBuddyApprove($trustConfig, WELINE_PROJECT_INTELLIGENCE_MCP_SERVER);
$trustRecords = json_decode((string) file_get_contents($trustDir . '/mcp-approvals.json'), true);
$expectedMaterial = '/usr/bin/php|--config,/home/u/.learning-mcp/config.yaml,/repo/app/code/Weline/Ai/Mcp/bin/learning-mcp|LEARNING_MCP_BOUND_REPOSITORY,LEARNING_MCP_DATA_DIR';
$check(
    welineMcpInstallWorkBuddyTrustMaterial($trustEntry) === $expectedMaterial
        && ($trustBefore['reason'] ?? '') === 'trust_pending'
        && ($trustApprove['written'] ?? false) === true
        && ($trustAfter['trusted'] ?? false) === true
        && ($trustAgain['written'] ?? true) === false
        && ($trustAgain['reason'] ?? '') === 'already_trusted'
        && is_array($trustRecords)
        && ($trustRecords['other::server'] ?? null) === 111
        && is_numeric($trustRecords[$trustAfter['key'] ?? ''] ?? null),
    'WorkBuddy trust material/key matches McpTrustStore and stamping is idempotent',
);
@unlink($trustConfig);
@unlink($trustDir . '/mcp-approvals.json');
@rmdir($trustDir);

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
