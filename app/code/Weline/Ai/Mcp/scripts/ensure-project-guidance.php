<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'project-guidance-reload-policy.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'project-guidance-cursor-mcp-stability.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'project-guidance-runtime-time.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'project-guidance-required-tools.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'project-guidance-host-editor-rules.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'GitSafetyPolicy.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Support.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Config.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'ProcessRunner.php';

/**
 * Step 0 bootstrap: verify Weline project guidance host state and auto-repair when possible.
 *
 * Agents must run this before prepare_project. It repairs MCP registration/approval,
 * checks Git dev-branch policy inputs, and probes the local STDIO MCP process.
 */

if (($argv[1] ?? '') === '--restart-codex-host') {
    exit(welineGuidanceRestartCodexHost(
        (int) ($argv[2] ?? 0),
        (int) ($argv[3] ?? 0),
        (int) ($argv[4] ?? 0),
        (string) ($argv[5] ?? ''),
        (string) ($argv[6] ?? ''),
    ));
}

$mcpRoot = dirname(__DIR__);
$repoRoot = welineGuidanceResolveRepoRoot($mcpRoot);
if ($repoRoot === null) {
    welineGuidanceEmit([
        'schema_version' => 'project-guidance-bootstrap.v1',
        'status' => 'blocked',
        'ready' => false,
        'blocker' => [
            'code' => 'REPO_ROOT_INVALID',
            'message' => 'Unable to resolve framework repository root.',
        ],
    ], 1);
}

$repairs = [];
$branch = welineGuidanceGitBranch($repoRoot);
$branchOk = $branch === 'dev';

$hostEditorRules = welineGuidanceSyncHostEditorRules($repoRoot);
if (($hostEditorRules['changed'] ?? false) === true) {
    $repairs[] = 'synced_cursor_host_editor_rules';
}

$sourceState = welineGuidanceSourceState($mcpRoot);
$hostRuntime = welineGuidanceHostRuntimeState((int) $sourceState['latest_mtime']);

$ensureScript = $mcpRoot . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'ensure-host-mcp-registrations.php';
$hostRuntimeKind = (string) ($hostRuntime['kind'] ?? 'other');
$hostArguments = match ($hostRuntimeKind) {
    'codex_app_server' => ['--host-runtime=codex_app_server'],
    'cursor' => ['--host-runtime=cursor'],
    'claude' => ['--host-runtime=claude'],
    'workbuddy' => ['--host-runtime=workbuddy'],
    'windsurf' => ['--host-runtime=windsurf'],
    'trae' => ['--host-runtime=trae'],
    'qoder_cli' => ['--host-runtime=qoder_cli'],
    'kiro' => ['--host-runtime=kiro'],
    'opencode' => ['--host-runtime=opencode'],
    'cline' => ['--host-runtime=cline'],
    'roo' => ['--host-runtime=roo'],
    'dsh' => ['--host-runtime=dsh'],
    default => [],
};
$ensure = welineGuidanceRunPhp($ensureScript, $repoRoot, $hostArguments);
if (($ensure['exit_code'] ?? 1) !== 0) {
    welineGuidanceEmit([
        'schema_version' => 'project-guidance-bootstrap.v1',
        'status' => 'blocked',
        'ready' => false,
        'repository' => $repoRoot,
        'git_branch' => $branch,
        'git_branch_ok' => $branchOk,
        'repairs' => $repairs,
        'ensure_mcp' => $ensure,
        'blocker' => [
            'code' => 'HOST_MCP_GUIDANCE_FAILED',
            'message' => 'Unable to resolve host MCP install guidance.',
        ],
        'agent_next_action' => 'Report ensure-project-guidance failure; bootstrap must not write host MCP configs.',
    ], 1);
}

$ensurePayload = is_array($ensure['json'] ?? null) ? $ensure['json'] : [];
$primaryHost = (string) ($ensurePayload['primary_host'] ?? 'unknown');
$activeHost = $ensurePayload['hosts'][$primaryHost]['host'] ?? null;
$hostReady = $ensurePayload['primary_ready'] ?? null;
$hostMcpInstall = [
    'schema_version' => $ensurePayload['schema_version'] ?? 'host-mcp-install-guidance.v1',
    'writes_host_config' => false,
    'primary_host' => $ensurePayload['primary_host'] ?? null,
    'primary_ready' => $hostReady,
    'hosts' => $ensurePayload['hosts'] ?? null,
    'detected_hosts' => $ensurePayload['detected_hosts'] ?? [],
    'workbuddy_trust' => $ensurePayload['workbuddy_trust'] ?? null,
    'registration' => $ensurePayload['registration'] ?? null,
    'agent_next_action' => $ensurePayload['agent_next_action'] ?? null,
];
if (($ensurePayload['workbuddy_trust']['written'] ?? false) === true) {
    $repairs[] = 'stamped_workbuddy_mcp_trust';
}
$userMcp = welineGuidanceUserMcpPath();
$mcpConfigChanged = false;

$codexPlugin = welineGuidanceEnsureCodexPlugin($repoRoot, $mcpRoot, $hostRuntime, $sourceState);
if (($codexPlugin['ready'] ?? false) !== true) {
    welineGuidanceEmit([
        'schema_version' => 'project-guidance-bootstrap.v1',
        'status' => 'blocked',
        'ready' => false,
        'repository' => $repoRoot,
        'git_branch' => $branch,
        'git_branch_ok' => $branchOk,
        'mcp_source' => $sourceState,
        'host_runtime' => $hostRuntime,
        'codex_plugin' => $codexPlugin,
        'repairs' => $repairs,
        'blocker' => [
            'code' => 'CODEX_PLUGIN_REFRESH_FAILED',
            'message' => 'The Codex plugin could not be refreshed to the single-registration generation.',
        ],
        'agent_next_action' => 'Report the deterministic installer failure; do not continue with an old MCP handle.',
    ], 1);
}
if (($codexPlugin['changed'] ?? false) === true) {
    $repairs[] = 'refreshed_codex_plugin_single_registration';
}


$stdio = welineGuidanceProbeStdioMcp($repoRoot, $mcpRoot);
$stdioOk = (bool) ($stdio['ready'] ?? false);
$missingRequiredTools = is_array($stdio['missing_required_tools'] ?? null)
    ? $stdio['missing_required_tools']
    : [];
$cursorMcpProcess = $primaryHost === 'cursor'
    ? welineGuidanceCursorMcpProcessState((int) $sourceState['latest_mtime'])
    : ['kind' => 'cursor_mcp_process', 'pid' => 0, 'current' => true, 'reason' => 'inactive_host_not_probed'];
$reloadDecision = welineGuidanceReloadDecision(
    $hostRuntime,
    $mcpConfigChanged,
    (($codexPlugin['changed'] ?? false) === true),
    $cursorMcpProcess,
    $missingRequiredTools,
);
$cursorBounceRequired = (bool) ($reloadDecision['cursor_mcp_bounce_required'] ?? false);
$cursorBounceRecommended = (bool) ($reloadDecision['cursor_mcp_bounce_recommended'] ?? false);
$restart = ['scheduled' => false, 'reason' => $reloadDecision['reason']];
$cursorBounce = ['attempted' => false, 'bounced' => false, 'reason' => $reloadDecision['reason']];
// Host processes are shared by other tasks. A source generation change must not
// restart the app-server. Mere source-mtime stale recommends a new Agent turn;
// SIGTERM bounce only when required (dead pid / WELINE_MCP_FORCE_BOUNCE=1).
if ($branchOk && $stdioOk && $hostReady !== false && $cursorBounceRequired) {
    $cursorBounce = welineGuidanceBounceCursorMcpProcess($cursorMcpProcess, $userMcp);
    if (($cursorBounce['bounced'] ?? false) === true) {
        $repairs[] = 'bounced_cursor_mcp_process_for_tool_catalog';
    }
}

$status = 'ready';
$blocker = null;
$nextAction = 'Local STDIO is ready. Verify the current session exposes all mcp_required_tools. For any engineering/coding task, MUST call prepare_project with repository and a stable client_session_id, then obey agent_guidance.hard_constraints before edits. If tools remain missing after a new Agent turn, refresh only this MCP connection/catalog through the host when supported; preserve runnable STDIO and use the documented bounded fallback. Do not restart the shared app-server. Once weline-mcp is attached and used, start the session reply with "weline：" as the live-marker; do NOT print it before attachment.';
if ($reloadDecision['plugin_refresh_deferred']) {
    $nextAction = 'Codex plugin files were refreshed non-blockingly; local STDIO remains ready. Verify all mcp_required_tools in the current session; for engineering, prepare_project remains mandatory once tools are visible. No app-server restart is required.';
}
// 宿主不在支持表内时，Agent 必须自行完成注册：否则会出现「ensure 报 ready、
// 会话里却一个 Weline 工具都没有」，进而把工程任务静默降级成裸读硬规则。
if ($primaryHost === 'unknown') {
    $nextAction = 'This host is not in the supported MCP host table (primary_host=unknown). Local STDIO is ready, but this session may expose no Weline tool at all. Resolve this host\'s MCP config location yourself (see host_mcp_install.hosts.unknown.install.steps[0].known_targets), write host_mcp_install.registration (command/args/env) into it, enable the server inside the host, then open a new session and verify every mcp_required_tool is exposed before prepare_project. Do not ask the user to hand-edit Settings, and do not treat primary_host=unknown as "nothing to do".';
}

if (!$branchOk) {
    $status = 'blocked';
    $blocker = [
        'code' => 'GIT_BRANCH_FORBIDDEN',
        'message' => 'Framework development requires branch dev. Run git switch dev, then rerun ensure-project-guidance.',
        'details' => [
            'current_branch' => $branch,
            'required_branch' => 'dev',
            'next_action' => 'git switch dev',
        ],
    ];
    $nextAction = 'Run git switch dev, rerun ensure-project-guidance, then prepare_project.';
} elseif (!$stdioOk) {
    $status = 'blocked';
    $blocker = [
        'code' => 'MCP_STDIO_FAILED',
        'message' => 'Local learning-mcp STDIO probe failed after automatic host repair.',
        'details' => $stdio,
    ];
    $nextAction = 'Stop with blocked HOST_MCP_NOT_ATTACHED; include stdio probe details.';
} elseif ($missingRequiredTools !== []) {
    $status = 'blocked';
    $blocker = [
        'code' => 'MCP_REQUIRED_TOOLS_MISSING',
        'message' => 'STDIO tools/list is missing required index/skill tools after host repair.',
        'details' => [
            'missing_required_tools' => $missingRequiredTools,
            'tools' => $stdio['tools'] ?? [],
            'next_action' => 'Repair ToolService definitions, rerun ensure-project-guidance, then start a new Agent turn.',
        ],
    ];
    $nextAction = 'Stop with MCP_REQUIRED_TOOLS_MISSING; do not call prepare_project through an incomplete tool catalog. Coding may continue with host-native tools.';
} elseif ($hostReady === false) {
    $status = 'host_install_needed';
    $nextAction = (string) ($hostMcpInstall['agent_next_action'] ?? 'Execute host_mcp_install steps in this session, rerun ensure-project-guidance, then prepare_project (engineering mandatory when MCP attaches).');
} elseif ($cursorBounceRequired) {
    $status = 'host_repair_needed';
    $nextAction = (($cursorBounce['bounced'] ?? false) === true)
        ? 'Cursor Helper mcp-process was bounced so tools/list can refresh. Start a new Agent turn in this workspace, rerun ensure-project-guidance, verify index/skill tools are visible, then prepare_project (mandatory for engineering). Do NOT use Developer: Reload Window (kills all agents).'
        : ((($cursorBounce['deferred'] ?? false) === true)
            ? 'Cursor MCP bounce was debounced (recent repair). Start a new Agent turn only; do not touch mcp.json or Reload Window. Rerun ensure-project-guidance after the new turn, then prepare_project.'
            : 'Cursor MCP transport looks dead or force-bounce was requested. Start a new Agent turn after ensure-project-guidance; for engineering, prepare_project remains mandatory once tools reappear. Do NOT use Developer: Reload Window.');
} elseif ($cursorBounceRecommended) {
    // Soft: keep ready so interactive STDIO stays usable. A child that runs the current source
    // swaps itself in place on its next idle tick, so this branch only describes a child that
    // predates that mechanism (or a package-only edit whose scripts/ change the runtime never
    // loads). Never turn this into a host restart instruction.
    $nextAction = 'The recorded learning-mcp child started before the newest package source mtime, so ensure did not SIGTERM-bounce it. A child running the current source re-execs itself in place on its next idle tick (same pid, no initialize, no host restart needed). If MCP_RUNTIME_STALE still refuses tools, that child predates the self-reload mechanism and needs one host re-lease (new session or new window) - a one-time bootstrap, not a recurring step. Set WELINE_MCP_FORCE_BOUNCE=1 only if the live transport is dead. Do NOT toggle MCP in Settings and do NOT use Developer: Reload Window. Check health.project_intelligence.index_refresh_worker if sibling cognition calls time out.';
}

welineGuidanceEmit([
    'schema_version' => 'project-guidance-bootstrap.v1',
    'status' => $status,
    'ready' => $status === 'ready',
    'repository' => $repoRoot,
    'git_branch' => $branch,
    'git_branch_ok' => $branchOk,
    'host_editor_rules' => $hostEditorRules,
    'mcp_init_check' => [
        'schema_version' => 'mcp-init-check.v1',
        'server' => 'weline_project_intelligence',
        'correct' => $status === 'ready' ? null : false,
        'verdict' => $status,
        'may_call_prepare_project' => $status === 'ready',
        'checks' => [
            'git_branch_dev' => $branchOk,
            'stdio_probe' => $stdioOk,
            'stdio_required_tools' => $missingRequiredTools === [],
            'host_registration_ready' => $hostReady,
            'host_attached' => null,
            'host_runtime_current' => null,
            'session_tool_catalog' => 'unknown_verify_in_chat',
        ],
        'missing_required_tools' => $missingRequiredTools,
        'primary_host' => $hostMcpInstall['primary_host'] ?? null,
        'note' => 'ready and may_call_prepare_project describe local bootstrap readiness. correct, host_attached and session_tool_catalog cannot be established outside the active conversation; verify every mcp_required_tool there. Installed editor binaries and app-server uptime do not prove MCP attachment.',
    ],
    'mcp_stdio' => $stdio,
    'mcp_required_tools' => welineGuidanceRequiredMcpTools(),
    'mcp_source' => $sourceState,
    'host_runtime' => $hostRuntime,
    'cursor_mcp_process' => $cursorMcpProcess,
    'codex_plugin' => $codexPlugin,
    'host_reload_policy' => $reloadDecision,
    'host_restart' => $restart,
    'cursor_mcp_bounce' => $cursorBounce,
    'mcp_host' => $activeHost,
    'host_mcp_install' => $hostMcpInstall,
    'weline_reply_marker' => 'weline：',
    'ensure_mcp' => [
        'writes_host_config' => false,
        'primary_ready' => $hostReady,
        'primary_host' => $ensurePayload['primary_host'] ?? null,
    ],
    'repairs' => array_values(array_unique($repairs)),
    'blocker' => $blocker,
    // Local STDIO MCP has no OAuth. Never tell agents to call Cursor mcp_auth —
    // that only opens the host auth toast. Missing tools => new Agent turn or HOST_MCP_NOT_ATTACHED.
    'agent_next_action' => $nextAction,
], $status === 'ready' ? 0 : 1);

/** @param array<string,mixed> $payload */
function welineGuidanceEmit(array $payload, int $exitCode): never
{
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit($exitCode);
}

/** @return array<string,mixed> */

function welineGuidanceResolveRepoRoot(string $mcpRoot): ?string
{
    $cursor = $mcpRoot;
    for ($i = 0; $i < 8; $i++) {
        $codeRoot = $cursor . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'code';
        if (is_dir($codeRoot) && (is_dir($cursor . DIRECTORY_SEPARATOR . '.git') || is_dir($cursor . DIRECTORY_SEPARATOR . '.cursor'))) {
            return $cursor;
        }
        $parent = dirname($cursor);
        if ($parent === $cursor) {
            break;
        }
        $cursor = $parent;
    }

    return null;
}

function welineGuidanceGitBranch(string $repoRoot): string
{
    $result = welineGuidanceExec(['git', '-C', $repoRoot, 'symbolic-ref', '--short', '-q', 'HEAD'], $repoRoot);
    if (($result['exit_code'] ?? 1) !== 0) {
        return '';
    }

    return trim($result['stdout']);
}

function welineGuidanceUserMcpPath(): ?string
{
    $home = getenv('HOME') ?: '';
    if ($home === '') {
        return null;
    }

    return $home . DIRECTORY_SEPARATOR . '.cursor' . DIRECTORY_SEPARATOR . 'mcp.json';
}

/** @param list<string> $arguments
 *  @return array<string,mixed>
 */
function welineGuidanceRunPhp(string $script, string $cwd, array $arguments = []): array
{
    $php = PHP_BINARY;
    if ($php === '' || !is_file($php)) {
        $php = 'php';
    }
    $result = welineGuidanceExec(array_merge([$php, $script], $arguments), $cwd);
    $json = json_decode(trim($result['stdout']), true);

    return [
        'exit_code' => $result['exit_code'],
        'stdout' => trim($result['stdout']),
        'stderr' => trim($result['stderr']),
        'json' => is_array($json) ? $json : null,
    ];
}

/** @return array<string,mixed> */
function welineGuidanceProbeStdioMcp(string $repoRoot, string $mcpRoot): array
{
    $entry = $mcpRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'learning-mcp';
    if (!is_file($entry)) {
        return ['ready' => false, 'reason' => 'entry_missing'];
    }

    $php = PHP_BINARY;
    if ($php === '' || !is_file($php)) {
        $php = 'php';
    }

    $configPath = welineGuidanceConfigPath($mcpRoot);
    $command = [$php, $entry];
    if ($configPath !== null) {
        $command[] = '--config';
        $command[] = $configPath;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $repoRoot, null, ['bypass_shell' => true]); // nosemgrep: php.lang.security.exec-use.exec-use
    if (!is_resource($process)) {
        return ['ready' => false, 'reason' => 'proc_open_failed'];
    }

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $messages = [
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2024-11-05',
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'guidance-bootstrap', 'version' => '1'],
        ]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass()],
    ];
    foreach ($messages as $message) {
        $payload = json_encode($message, JSON_THROW_ON_ERROR);
        if ($payload === false) {
            continue;
        }
        fwrite($pipes[0], $payload . "\n");
    }
    fflush($pipes[0]);

    $stdout = '';
    $deadline = microtime(true) + 10.0;
    while (microtime(true) < $deadline) {
        $chunk = stream_get_contents($pipes[1]);
        if (is_string($chunk) && $chunk !== '') {
            $stdout .= $chunk;
        }
        if (substr_count($stdout, "\n") >= 2) {
            break;
        }
        usleep(20_000);
    }

    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $toolLine = null;
    $tools = [];
    foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
        if (!str_contains($line, '"tools"')) {
            continue;
        }
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            continue;
        }
        $listed = $decoded['result']['tools'] ?? null;
        if (!is_array($listed)) {
            continue;
        }
        $toolLine = $line;
        foreach ($listed as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            $name = trim((string) ($tool['name'] ?? ''));
            if ($name !== '') {
                $tools[] = $name;
            }
        }
        break;
    }
    $tools = array_values(array_unique($tools));
    $missing = welineGuidanceMissingRequiredMcpTools($tools);

    return [
        'ready' => $toolLine !== null,
        'exit_code' => $exitCode,
        'stderr' => trim((string) $stderr),
        'tool_count' => count($tools),
        'tools' => $tools,
        'missing_required_tools' => $missing,
        'required_tools' => welineGuidanceRequiredMcpTools(),
    ];
}

/**
 * Locate the Cursor Helper mcp-process that owns learning-mcp for this repo.
 *
 * @return array<string,mixed>
 */
function welineGuidanceCursorMcpProcessState(int $latestSourceMtime): array
{
    if (!is_executable('/bin/ps')) {
        return ['kind' => 'unavailable', 'current' => true, 'reason' => 'ps_missing'];
    }
    $cwd = dirname(__DIR__);
    $listed = welineGuidanceExec(['/bin/ps', '-ax', '-o', 'pid=,ppid=,etime=,command='], $cwd);
    if (($listed['exit_code'] ?? 1) !== 0) {
        return ['kind' => 'unavailable', 'current' => true, 'reason' => 'ps_failed'];
    }
    $lines = preg_split('/\R/', (string) ($listed['stdout'] ?? '')) ?: [];
    $needle = 'learning-mcp';
    $candidates = [];
    $learningParents = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, $needle)) {
            continue;
        }
        if (!preg_match('/^(\d+)\s+(\d+)\s+(\S+)\s+(.+)$/', $line, $matches)) {
            continue;
        }
        $pid = (int) $matches[1];
        $ppid = (int) $matches[2];
        $elapsed = (string) $matches[3];
        $command = (string) $matches[4];
        $learningParents[$ppid] = true;
        $parent = welineGuidanceProcessInfo($ppid);
        $parentCommand = (string) ($parent['command'] ?? '');
        if (!str_contains($parentCommand, 'mcp-process')) {
            continue;
        }
        $startedEpoch = welineGuidanceStartedEpochFromElapsed($elapsed, time());
        $candidates[] = [
            'kind' => 'cursor_mcp_process',
            'pid' => $pid,
            'parent_pid' => $ppid,
            'parent_command' => $parentCommand,
            'command' => $command,
            'elapsed' => $elapsed,
            'started_epoch' => $startedEpoch,
            'source_latest_mtime' => $latestSourceMtime,
            'current' => $startedEpoch > 0 && $startedEpoch >= $latestSourceMtime,
            // Live child observed via /bin/ps — soft-stale must not SIGTERM.
            'alive' => true,
        ];
    }
    if ($candidates !== []) {
        usort($candidates, static fn (array $a, array $b): int => ((int) $b['started_epoch']) <=> ((int) $a['started_epoch']));

        return $candidates[0];
    }

    // Cursor shared-process MCP routing often keeps Helper mcp-process alive
    // without a persistent learning-mcp child (STDIO is leased on demand).
    // Treating that idle helper as orphan_no_learning_mcp_child and SIGTERM-
    // bouncing it closes Renderer↔McpProcess MessagePort and breaks IDE
    // CallDynamicTool while local STDIO / cursor-agent mcp list-tools still work.
    // Only bounce when a real learning-mcp under mcp-process is stale vs source
    // (handled above). Idle helpers are current/no-op.
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (!preg_match('/^(\d+)\s+(\d+)\s+(\S+)\s+(.+)$/', $line, $matches)) {
            continue;
        }
        $pid = (int) $matches[1];
        $ppid = (int) $matches[2];
        $elapsed = (string) $matches[3];
        $command = trim((string) $matches[4]);
        // Exact Cursor Helper title only — shell wrappers that embed the needle
        // in argv must not be treated as the mcp-process.
        if ($command !== 'Cursor Helper: mcp-process'
            && !str_ends_with($command, 'Cursor Helper: mcp-process')) {
            continue;
        }
        if (isset($learningParents[$pid])) {
            continue;
        }
        $startedEpoch = welineGuidanceStartedEpochFromElapsed($elapsed, time());

        return [
            'kind' => 'cursor_mcp_process',
            'pid' => $pid,
            'parent_pid' => $ppid,
            'parent_command' => $command,
            'command' => $command,
            'elapsed' => $elapsed,
            'started_epoch' => $startedEpoch,
            'source_latest_mtime' => $latestSourceMtime,
            'current' => true,
            'reason' => 'shared_process_idle_helper',
        ];
    }

    return ['kind' => 'cursor_mcp_process', 'pid' => 0, 'current' => true, 'reason' => 'not_running'];
}

function welineGuidanceConfigPath(string $mcpRoot): ?string
{
    $configured = getenv('LEARNING_MCP_CONFIG');
    if (is_string($configured) && trim($configured) !== '' && is_file($configured)) {
        return $configured;
    }
    $home = getenv('HOME') ?: '';
    if ($home === '') {
        return null;
    }
    $path = $home . DIRECTORY_SEPARATOR . '.learning-mcp' . DIRECTORY_SEPARATOR . 'config.yaml';
    if (!is_file($path)) {
        $example = $mcpRoot . DIRECTORY_SEPARATOR . 'config.example.yaml';
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        if (is_file($example)) {
            @copy($example, $path);
        }
    }

    return is_file($path) ? $path : null;
}

/** @param list<string> $command
 *  @return array{exit_code:int,stdout:string,stderr:string}
 */
function welineGuidanceExec(array $command, string $cwd): array
{
    try {
        \LearningMcp\GitSafetyPolicy::assertNonDestructive($command);
    } catch (RuntimeException $exception) {
        return ['exit_code' => 126, 'stdout' => '', 'stderr' => $exception->getMessage()];
    }
    $descriptors = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]); // nosemgrep: php.lang.security.exec-use.exec-use
    if (!is_resource($process)) {
        return ['exit_code' => 127, 'stdout' => '', 'stderr' => 'proc_open failed'];
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit_code' => proc_close($process),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

/** @return array{generation:string,latest_mtime:int,file_count:int} */
function welineGuidanceSourceState(string $mcpRoot): array
{
    $files = [];
    foreach (['bin', 'src', 'scripts'] as $directory) {
        $root = $mcpRoot . DIRECTORY_SEPARATOR . $directory;
        if (!is_dir($root)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($mcpRoot) + 1));
            if (!welineGuidanceRuntimeSourcePath($relative)) {
                continue;
            }
            $files[$relative] = $path;
        }
    }
    foreach (['install.sh', 'install.ps1', 'config.example.yaml', 'composer.json'] as $relative) {
        $path = $mcpRoot . DIRECTORY_SEPARATOR . $relative;
        if (is_file($path)) {
            $files[$relative] = $path;
        }
    }
    ksort($files, SORT_STRING);

    $hash = hash_init('sha256');
    $latestMtime = 0;
    foreach ($files as $relative => $path) {
        hash_update($hash, $relative . "\0");
        if (!@hash_update_file($hash, $path)) {
            hash_update($hash, 'unreadable');
        }
        $mtime = @filemtime($path);
        if (is_int($mtime)) {
            $latestMtime = max($latestMtime, $mtime);
        }
    }

    return [
        'generation' => hash_final($hash),
        'latest_mtime' => $latestMtime,
        'file_count' => count($files),
    ];
}

function welineGuidanceRuntimeSourcePath(string $relative): bool
{
    if (str_starts_with($relative, 'bin/')) {
        return true;
    }
    $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

    return in_array($extension, ['php', 'sh', 'ps1', 'json', 'yaml', 'yml'], true);
}

/** @return array<string,mixed> */
function welineGuidanceHostRuntimeState(int $latestSourceMtime): array
{
    $cursor = getmypid();
    for ($depth = 0; $depth < 12 && is_int($cursor) && $cursor > 1; $depth++) {
        $process = welineGuidanceProcessInfo($cursor);
        if ($process === null) {
            break;
        }
        if (str_contains($process['command'], ' app-server')) {
            return [
                'kind' => 'codex_app_server',
                'pid' => $process['pid'],
                'parent_pid' => $process['parent_pid'],
                'started_at' => $process['started_at'],
                'started_epoch' => $process['started_epoch'],
                'elapsed' => $process['elapsed'],
                'source_latest_mtime' => $latestSourceMtime,
                'current' => $process['started_epoch'] >= $latestSourceMtime,
            ];
        }
        $cursor = $process['parent_pid'];
    }

    if (getenv('CURSOR_AGENT') || getenv('CURSOR_EXTENSION_HOST_ROLE')) {
        return [
            'kind' => 'cursor',
            'source_latest_mtime' => $latestSourceMtime,
            'current' => true,
            'reason' => 'cursor_agent_env',
        ];
    }
    if (getenv('CLAUDECODE')) {
        return [
            'kind' => 'claude',
            'source_latest_mtime' => $latestSourceMtime,
            'current' => true,
            'reason' => 'claude_env',
        ];
    }
    if (getenv('CODEBUDDY_HOST')) {
        return [
            'kind' => 'workbuddy',
            'source_latest_mtime' => $latestSourceMtime,
            'current' => true,
            'reason' => 'codebuddy_host_env',
        ];
    }

    return [
        'kind' => 'other',
        'source_latest_mtime' => $latestSourceMtime,
        'current' => true,
    ];
}

/** @return array{pid:int,parent_pid:int,started_at:string,started_epoch:int,elapsed:string,command:string}|null */
function welineGuidanceProcessInfo(int $pid): ?array
{
    if ($pid <= 1 || !is_executable('/bin/ps')) {
        return null;
    }
    $cwd = dirname(__DIR__);
    $parent = welineGuidanceExec(['/bin/ps', '-p', (string) $pid, '-o', 'ppid='], $cwd);
    $started = welineGuidanceExec(['/bin/ps', '-p', (string) $pid, '-o', 'lstart='], $cwd);
    $elapsed = welineGuidanceExec(['/bin/ps', '-p', (string) $pid, '-o', 'etime='], $cwd);
    $command = welineGuidanceExec(['/bin/ps', '-p', (string) $pid, '-o', 'command='], $cwd);
    if (($parent['exit_code'] ?? 1) !== 0
        || ($elapsed['exit_code'] ?? 1) !== 0
        || ($command['exit_code'] ?? 1) !== 0) {
        return null;
    }
    $startedAt = trim($started['stdout'] ?? '');
    $elapsedText = trim($elapsed['stdout'] ?? '');
    $startedEpoch = welineGuidanceStartedEpochFromElapsed($elapsedText, time());

    return [
        'pid' => $pid,
        'parent_pid' => (int) trim($parent['stdout'] ?? '0'),
        'started_at' => $startedAt,
        'started_epoch' => $startedEpoch,
        'elapsed' => $elapsedText,
        'command' => trim($command['stdout'] ?? ''),
    ];
}

/** @param array<string,mixed> $hostRuntime
 *  @param array<string,mixed> $sourceState
 *  @return array<string,mixed>
 */
function welineGuidanceEnsureCodexPlugin(
    string $repoRoot,
    string $mcpRoot,
    array $hostRuntime,
    array $sourceState,
): array {
    if (($hostRuntime['kind'] ?? 'other') !== 'codex_app_server') {
        return ['ready' => true, 'changed' => false, 'mode' => 'not_codex_host'];
    }
    $home = getenv('HOME') ?: '';
    if ($home === '') {
        return ['ready' => false, 'changed' => false, 'reason' => 'home_missing'];
    }
    $manifest = $home . '/.learning-mcp/codex-marketplace/plugins/weline-project-intelligence/.codex-plugin/plugin.json';
    $generationFile = dirname($manifest) . '/../.weline-generation.json';
    $payload = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : null;
    $generationPayload = is_file($generationFile)
        ? json_decode((string) file_get_contents($generationFile), true)
        : null;
    $artifactGeneration = is_array($generationPayload)
        ? (string) ($generationPayload['source_generation'] ?? '')
        : '';
    $manifestMtime = is_file($manifest) ? (int) (@filemtime($manifest) ?: 0) : 0;
    // Codex caches the installed plugin artifact. Keep the single shared
    // registration, but refresh that cache when its source-generation marker
    // is stale; otherwise a new task can retain a dead MCP transport.
    $needsRefresh = welineGuidanceCodexPluginNeedsRefresh(
        $payload,
        $artifactGeneration,
        (string) ($sourceState['generation'] ?? ''),
    );
    if (!$needsRefresh) {
        return [
            'ready' => true,
            'changed' => false,
            'mode' => 'single_shared_registration',
            'manifest' => $manifest,
            'manifest_mtime' => $manifestMtime,
            'declares_mcp_server' => false,
            'artifact_generation' => $artifactGeneration,
            'source_generation_current' => hash_equals((string) ($sourceState['generation'] ?? ''), $artifactGeneration),
        ];
    }

    $installer = $mcpRoot . '/scripts/install.php';
    $install = welineGuidanceRunPhp($installer, $repoRoot, ['install']);
    $payload = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : null;
    $generationPayload = is_file($generationFile)
        ? json_decode((string) file_get_contents($generationFile), true)
        : null;
    $artifactGeneration = is_array($generationPayload)
        ? (string) ($generationPayload['source_generation'] ?? '')
        : '';
    $ready = ($install['exit_code'] ?? 1) === 0
        && is_array($payload)
        && !array_key_exists('mcpServers', $payload)
        && hash_equals((string) ($sourceState['generation'] ?? ''), $artifactGeneration);

    return [
        'ready' => $ready,
        'changed' => $ready,
        'mode' => 'single_shared_registration',
        'manifest' => $manifest,
        'manifest_mtime' => is_file($manifest) ? (int) (@filemtime($manifest) ?: 0) : 0,
        'declares_mcp_server' => is_array($payload) && array_key_exists('mcpServers', $payload),
        'artifact_generation' => $artifactGeneration,
        'install_exit_code' => $install['exit_code'] ?? 1,
        'install_stderr' => $install['stderr'] ?? '',
    ];
}

/** @param array<string,mixed> $hostRuntime
 *  @return array<string,mixed>
 */
function welineGuidanceScheduleCodexHostRestart(array $hostRuntime): array
{
    $pid = (int) ($hostRuntime['pid'] ?? 0);
    $parentPid = (int) ($hostRuntime['parent_pid'] ?? 0);
    $startedEpoch = (int) ($hostRuntime['started_epoch'] ?? 0);
    $home = getenv('HOME') ?: '';
    if ($pid <= 1 || $parentPid <= 1 || $startedEpoch <= 0 || $home === '') {
        return ['scheduled' => false, 'reason' => 'host_identity_invalid'];
    }
    $directory = $home . '/.learning-mcp/host-restarts';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        return ['scheduled' => false, 'reason' => 'receipt_directory_failed'];
    }
    $label = 'com.weline.codex-appserver-restart.' . $pid;
    $pending = $directory . '/pending-' . $pid . '.json';
    $plist = $directory . '/' . $label . '.plist';
    if (is_file($pending)
        && (time() - (int) (@filemtime($pending) ?: 0)) < 120
        && welineGuidanceLaunchdJobLoaded($label)) {
        return [
            'scheduled' => true,
            'reason' => 'already_scheduled',
            'pending' => $pending,
            'launchd_label' => $label,
        ];
    }
    if (is_file($pending)) {
        @unlink($pending);
    }
    if (is_file($plist)) {
        @unlink($plist);
    }
    $handle = @fopen($pending, 'x');
    if (!is_resource($handle)) {
        return ['scheduled' => false, 'reason' => 'pending_lock_failed'];
    }
    fwrite($handle, json_encode([
        'schema_version' => 'codex-host-restart.v1',
        'state' => 'scheduled',
        'old_pid' => $pid,
        'old_started_epoch' => $startedEpoch,
        'scheduled_at' => date(DATE_ATOM),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    fclose($handle);

    $php = PHP_BINARY !== '' && is_file(PHP_BINARY) ? PHP_BINARY : 'php';
    $log = $directory . '/helper-' . $pid . '.log';
    $plistPayload = welineGuidanceRestartPlist(
        $label,
        [$php, __FILE__, '--restart-codex-host', (string) $pid, (string) $parentPid, (string) $startedEpoch, $pending, $label],
        $log,
    );
    if (@file_put_contents($plist, $plistPayload, LOCK_EX) === false) {
        @unlink($pending);
        return ['scheduled' => false, 'reason' => 'launchd_plist_write_failed'];
    }
    @chmod($plist, 0600);
    $domain = welineGuidanceLaunchdDomain();
    if ($domain === null) {
        @unlink($pending);
        @unlink($plist);
        return ['scheduled' => false, 'reason' => 'launchd_domain_unavailable'];
    }
    welineGuidanceExec(['/bin/launchctl', 'bootout', $domain . '/' . $label], $directory);
    $launch = welineGuidanceExec(['/bin/launchctl', 'bootstrap', $domain, $plist], $directory);
    if (($launch['exit_code'] ?? 1) !== 0) {
        @unlink($pending);
        @unlink($plist);
        return ['scheduled' => false, 'reason' => 'launchd_bootstrap_failed', 'stderr' => trim($launch['stderr'] ?? '')];
    }

    return [
        'scheduled' => true,
        'reason' => 'source_or_registration_generation_changed',
        'old_pid' => $pid,
        'pending' => $pending,
        'receipt' => $directory . '/receipt-' . $pid . '.json',
        'launchd_label' => $label,
        'helper_log' => $log,
    ];
}

function welineGuidanceRestartCodexHost(
    int $pid,
    int $parentPid,
    int $startedEpoch,
    string $pending,
    string $label,
): int
{
    usleep(2_000_000);
    $directory = dirname($pending);
    $receipt = $directory . '/receipt-' . $pid . '.json';
    try {
        $process = welineGuidanceProcessInfo($pid);
        if ($process === null) {
            welineGuidanceWriteRestartReceipt($receipt, 'superseded', $pid, 0, 'old_process_already_gone');
            return 0;
        }
        $identityMatches = $process['parent_pid'] === $parentPid
            && abs($process['started_epoch'] - $startedEpoch) <= 2
            && str_contains($process['command'], ' app-server');
        if (!$identityMatches) {
            welineGuidanceWriteRestartReceipt($receipt, 'aborted', $pid, 0, 'process_identity_changed');
            return 2;
        }

        $kill = welineGuidanceExec(['/bin/kill', '-TERM', (string) $pid], $directory);
        if (($kill['exit_code'] ?? 1) !== 0) {
            welineGuidanceWriteRestartReceipt($receipt, 'failed', $pid, 0, trim($kill['stderr'] ?? 'kill_failed'));
            return 3;
        }

        $newPid = 0;
        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline) {
            $newPid = welineGuidanceFindCodexAppServerChild($parentPid, $pid);
            if ($newPid > 1) {
                break;
            }
            usleep(200_000);
        }
        welineGuidanceWriteRestartReceipt(
            $receipt,
            $newPid > 1 ? 'restarted' : 'terminated_waiting_for_respawn',
            $pid,
            $newPid,
            $newPid > 1 ? 'new_app_server_observed' : 'parent_app_has_not_respawned_yet',
        );

        return 0;
    } finally {
        @unlink($pending);
        welineGuidanceUnloadRestartJob($label, $directory);
    }
}

/** @param list<string> $arguments */
function welineGuidanceRestartPlist(string $label, array $arguments, string $log): string
{
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $argumentXml = implode("\n", array_map(
        static fn (string $argument): string => '        <string>' . $escape($argument) . '</string>',
        $arguments,
    ));

    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
        . '<plist version="1.0">' . "\n"
        . '<dict>' . "\n"
        . '    <key>Label</key>' . "\n"
        . '    <string>' . $escape($label) . '</string>' . "\n"
        . '    <key>ProgramArguments</key>' . "\n"
        . '    <array>' . "\n"
        . $argumentXml . "\n"
        . '    </array>' . "\n"
        . '    <key>RunAtLoad</key>' . "\n"
        . '    <true/>' . "\n"
        . '    <key>KeepAlive</key>' . "\n"
        . '    <false/>' . "\n"
        . '    <key>ProcessType</key>' . "\n"
        . '    <string>Background</string>' . "\n"
        . '    <key>StandardOutPath</key>' . "\n"
        . '    <string>' . $escape($log) . '</string>' . "\n"
        . '    <key>StandardErrorPath</key>' . "\n"
        . '    <string>' . $escape($log) . '</string>' . "\n"
        . '</dict>' . "\n"
        . '</plist>' . "\n";
}

function welineGuidanceLaunchdDomain(): ?string
{
    if (function_exists('posix_getuid')) {
        $uid = posix_getuid();
        return is_int($uid) && $uid >= 0 ? 'gui/' . $uid : null;
    }
    $result = welineGuidanceExec(['/usr/bin/id', '-u'], dirname(__DIR__));
    $uid = (int) trim($result['stdout'] ?? '');

    return ($result['exit_code'] ?? 1) === 0 && $uid >= 0 ? 'gui/' . $uid : null;
}

function welineGuidanceLaunchdJobLoaded(string $label): bool
{
    $domain = welineGuidanceLaunchdDomain();
    if ($domain === null || !is_executable('/bin/launchctl')) {
        return false;
    }
    $result = welineGuidanceExec(['/bin/launchctl', 'print', $domain . '/' . $label], dirname(__DIR__));

    return ($result['exit_code'] ?? 1) === 0;
}

function welineGuidanceUnloadRestartJob(string $label, string $directory): void
{
    if ($label === '') {
        return;
    }
    @unlink($directory . '/' . $label . '.plist');
    $domain = welineGuidanceLaunchdDomain();
    if ($domain !== null && is_executable('/bin/launchctl')) {
        welineGuidanceExec(['/bin/launchctl', 'bootout', $domain . '/' . $label], $directory);
    }
}

function welineGuidanceFindCodexAppServerChild(int $parentPid, int $oldPid): int
{
    $result = welineGuidanceExec(['/bin/ps', '-axo', 'pid=,ppid=,command='], dirname(__DIR__));
    if (($result['exit_code'] ?? 1) !== 0) {
        return 0;
    }
    foreach (preg_split('/\R/', $result['stdout']) ?: [] as $line) {
        if (!preg_match('/^\s*(\d+)\s+(\d+)\s+(.+)$/', $line, $match)) {
            continue;
        }
        $candidatePid = (int) $match[1];
        if ($candidatePid !== $oldPid && (int) $match[2] === $parentPid && str_contains($match[3], ' app-server')) {
            return $candidatePid;
        }
    }

    return 0;
}

function welineGuidanceWriteRestartReceipt(
    string $path,
    string $state,
    int $oldPid,
    int $newPid,
    string $message,
): void {
    @file_put_contents($path, json_encode([
        'schema_version' => 'codex-host-restart.v1',
        'state' => $state,
        'old_pid' => $oldPid,
        'new_pid' => $newPid,
        'message' => $message,
        'completed_at' => date(DATE_ATOM),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
}
