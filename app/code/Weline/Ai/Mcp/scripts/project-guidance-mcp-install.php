<?php

declare(strict_types=1);

/**
 * Host MCP install guidance — probe host state and emit session-executable steps.
 *
 * Bootstrap scripts must NOT write host MCP config files. The agent session
 * performs registration using the returned commands/documents.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'project-guidance-mcp-server.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'project-guidance-cursor-mcp-stability.php';

/** @return array<string,mixed> */
function welineMcpInstallResolveGuidance(string $mcpRoot, ?string $hostKind = null): array
{
    $context = welineMcpServerBuildContext($mcpRoot);
    $repoRoot = $context['repo_root'];
    $serverConfig = $context['server_config'];
    $serverName = WELINE_PROJECT_INTELLIGENCE_MCP_SERVER;

    $primaryHost = welineMcpInstallDetectPrimaryHost([], [], $hostKind);
    $inactiveHost = ['ready' => null, 'binary_found' => false, 'reason' => 'inactive_host_not_probed'];
    $cursorProbe = $primaryHost === 'cursor' ? welineMcpInstallProbeCursor($repoRoot) : $inactiveHost;
    $claudeProbe = $primaryHost === 'claude' ? welineMcpInstallProbeClaude($repoRoot) : $inactiveHost;
    $inactiveZedHost = ['ready' => null, 'config_path' => null, 'reason' => 'inactive_host_not_probed'];
    $zedProbe = $primaryHost === 'zed' ? welineMcpInstallProbeZed() : $inactiveZedHost;

    // Cursor project config: Weline only. Cognition lives in user ~/.cursor/mcp.json (single落点).
    $cursorWelineDocument = [
        'mcpServers' => [
            $serverName => $serverConfig,
        ],
    ];
    // Unknown-host fallback document may include both for hosts that use one file.
    $cursorDocument = $cursorWelineDocument;
    $vscodeDocument = welineMcpInstallVscodeDocument($serverConfig, $serverName);
    $claudeAdd = welineMcpInstallClaudeAddCommand($serverName, $serverConfig, $context);

    $cursorInstallSteps = [
        welineMcpInstallBuildWriteJsonStep(
            '.cursor/mcp.json',
            $cursorWelineDocument,
            rtrim($repoRoot, "/\\") . DIRECTORY_SEPARATOR . '.cursor' . DIRECTORY_SEPARATOR . 'mcp.json',
            [],
        ),
    ];
    $cursorInstallSteps[] = [
        'kind' => 'shell',
        'command' => 'cursor-agent mcp enable ' . $serverName,
        'cwd' => $repoRoot,
        'optional' => false,
    ];

    $hosts = [
        'codex' => welineMcpInstallHostEnvelope(
            'codex-mcp-install.v1',
            ['ready' => null, 'reason' => 'session_tool_catalog_not_probed'],
            null,
        ),
        'cursor' => welineMcpInstallHostEnvelope(
            'cursor-mcp-install.v1',
            $cursorProbe,
            $cursorProbe['ready'] !== false ? null : [
                'mode' => 'session_install',
                'summary' => 'Write project Cursor MCP for Weline (idempotent); then approve/enable via cursor-agent. Skip any write_json step with noop=true. Never Reload Window—new Agent turn only.',
                'steps' => $cursorInstallSteps,
            ],
        ),
        'claude' => welineMcpInstallHostEnvelope(
            'claude-mcp-install.v1',
            $claudeProbe,
            $claudeProbe['ready'] !== false ? null : [
                'mode' => 'session_install',
                'summary' => 'Register the STDIO MCP with Claude Code project scope.',
                'steps' => [
                    [
                        'kind' => 'shell',
                        'command' => $claudeAdd,
                        'cwd' => $repoRoot,
                        'optional' => false,
                    ],
                ],
            ],
        ),
        'vscode' => welineMcpInstallHostEnvelope(
            'vscode-mcp-install.v1',
            ['ready' => true, 'reason' => 'manual_workspace_attach'],
            [
                'mode' => 'session_install',
                'summary' => 'Write VS Code workspace MCP config when using Copilot Agent (skip write when noop).',
                'steps' => [
                    welineMcpInstallBuildWriteJsonStep(
                        '.vscode/mcp.json',
                        $vscodeDocument,
                        rtrim($repoRoot, "/\\") . DIRECTORY_SEPARATOR . '.vscode' . DIRECTORY_SEPARATOR . 'mcp.json',
                    ),
                ],
            ],
        ),
        // Zed：用户级 settings.json 是 JSONC（// 注释 + 尾逗号），只允许锚点插入，禁止整文件重写。
        'zed' => welineMcpInstallHostEnvelope(
            'zed-mcp-install.v1',
            $zedProbe,
            ($zedProbe['ready'] ?? null) === true
                ? null
                : welineMcpInstallZedInstallPlan(
                    (string) ($zedProbe['config_path'] ?? '~/.config/zed/settings.json'),
                    $serverName,
                    $serverConfig,
                ),
        ),
        // 宿主不在支持表内不等于无事可做：给出 Agent 自我注册的可执行步骤，
        // 否则换一个编辑器就会退化成「ensure 说 ready、会话里却一个工具都没有」。
        'unknown' => welineMcpInstallHostEnvelope(
            'unknown-host-mcp-install.v1',
            ['ready' => null, 'reason' => 'host_not_in_supported_table'],
            [
                'mode' => 'agent_resolve_host_config',
                'summary' => 'MANDATORY self-install before fallback: this host is not in the supported table, which is NOT "nothing to do". The agent MUST resolve its own MCP config location (known_targets, or the host documentation when unlisted), write the registration (command/args/env) into it only when not semantically equivalent, enable the server inside the host, open a new session, and verify every mcp_required_tool before prepare_project. Only when install is provably impossible for this host may the agent fall back to reading AI硬规则索引.md—and it must state what it tried and why it failed. Do not ask the user to hand-edit Settings; never Reload Window; never hand-write editor rule files.',
                'steps' => [
                    [
                        'kind' => 'resolve_host_mcp_config',
                        'required' => true,
                        'document' => $cursorDocument,
                        'known_targets' => welineMcpInstallHostConfigTargets(),
                        'fallback' => 'When the host is not listed, locate its MCP config from the host documentation, write registration there only if unequal, enable the server, then open a new session.',
                    ],
                    [
                        'kind' => 'verify_session_tools',
                        'required' => true,
                        'tools_source' => 'ensure-project-guidance.mcp_required_tools',
                        'reason' => 'Local guidance cannot observe the session tool catalog; missing tools mean the host is still not attached.',
                    ],
                ],
            ],
        ),
    ];

    $hosts += welineMcpInstallExtraHostEnvelopes($serverName, $serverConfig);
    $detectedHosts = welineMcpInstallDetectInstalledHosts($serverName, $hosts);

    $primaryReady = $hosts[$primaryHost]['host']['ready'] ?? null;
    $nextAction = 'Verify the current session exposes the required Weline tools, then call prepare_project. Local host guidance cannot observe the session tool catalog. Attached ⇒ start the session reply with "weline：" (live-marker); do NOT print the marker before attachment.';
    if ($primaryReady === false) {
        $nextAction = 'Execute host_mcp_install.hosts.' . $primaryHost . '.install.steps in this session (skip write_json when noop=true; do not ask the user to open Settings; do not Reload Window), rerun ensure-project-guidance, then prepare_project. After the MCP attaches, start the session reply with "weline：" (live-marker).';
        if ($primaryHost === 'zed') {
            $nextAction = 'Execute host_mcp_install.hosts.zed.install.steps[0] as a single anchor insertion right after "context_servers": { in the user-level Zed JSONC settings: keep the // comments and trailing commas, never rewrite the file, never re-serialize it, and stop if the anchor is missing or occurs more than once. Then enable the server in Zed (Settings → AI → MCP Servers) and open a NEW Agent session (running sessions do not hot-load MCP), then verify every mcp_required_tool before prepare_project. After the MCP attaches, start the session reply with "weline：" (live-marker).';
        }
    } elseif ($primaryHost === 'unknown') {
        $nextAction = 'Install the MCP into your own host BEFORE any doc fallback (mcp_call_scope SELF-INSTALL): primary_host=unknown means this host is not in the supported table, not "nothing to do". Resolve this host\'s MCP config location yourself (host_mcp_install.hosts.unknown.install.steps[].known_targets, or the host documentation when unlisted), write host_mcp_install.registration (command/args/env) into it only when not semantically equivalent, enable the server inside the host, then open a new session and verify every mcp_required_tool is exposed before prepare_project. Do not ask the user to hand-edit Settings or Reload Window. Reading AI硬规则索引.md instead of installing is allowed ONLY after the install path is proven impossible on this host, and the reason must be reported.';
    }

    return [
        'schema_version' => 'host-mcp-install-guidance.v1',
        'status' => 'ok',
        'writes_host_config' => false,
        'server' => $serverName,
        'repository' => $repoRoot,
        'registration' => $serverConfig,
        'primary_host' => $primaryHost,
        'primary_ready' => $primaryReady,
        'hosts' => $hosts,
        'detected_hosts' => $detectedHosts,
        'agent_next_action' => $nextAction,
    ];
}


/** @param array<string,mixed> $serverConfig
 *  @return array<string,mixed>
 */
function welineMcpInstallVscodeDocument(array $serverConfig, string $serverName): array
{
    $entry = [
        'type' => 'stdio',
        'command' => (string) ($serverConfig['command'] ?? 'php'),
        'args' => is_array($serverConfig['args'] ?? null) ? array_values($serverConfig['args']) : [],
    ];
    if (isset($serverConfig['cwd']) && is_string($serverConfig['cwd']) && $serverConfig['cwd'] !== '') {
        $entry['cwd'] = $serverConfig['cwd'];
    }
    if (isset($serverConfig['env']) && is_array($serverConfig['env']) && $serverConfig['env'] !== []) {
        $entry['env'] = $serverConfig['env'];
    }

    $servers = [
        $serverName => $entry,
    ];
    return [
        'servers' => $servers,
    ];
}

/** @param array<string,mixed> $context */
function welineMcpInstallClaudeAddCommand(string $serverName, array $serverConfig, array $context): string
{
    $parts = ['claude', 'mcp', 'add', '--scope', 'project', '--transport', 'stdio'];
    $env = is_array($serverConfig['env'] ?? null) ? $serverConfig['env'] : [];
    foreach ($env as $key => $value) {
        if (!is_string($key) || !is_scalar($value)) {
            continue;
        }
        $parts[] = '-e';
        $parts[] = $key . '=' . (string) $value;
    }
    $parts[] = '--';
    $parts[] = $serverName;
    $parts[] = (string) ($serverConfig['command'] ?? $context['php'] ?? 'php');
    foreach (is_array($serverConfig['args'] ?? null) ? $serverConfig['args'] : [] as $arg) {
        if (is_string($arg) && $arg !== '') {
            $parts[] = $arg;
        }
    }

    return implode(' ', array_map(static fn (string $part): string => str_contains($part, ' ') ? escapeshellarg($part) : $part, $parts));
}

/** @param array<string,mixed> $probe
 *  @param array<string,mixed>|null $install
 *  @return array<string,mixed>
 */
function welineMcpInstallHostEnvelope(string $schema, array $probe, ?array $install): array
{
    return [
        'schema_version' => $schema,
        'host' => $probe,
        'install' => $install,
    ];
}

/** @param array<string,mixed> $cursorProbe
 *  @param array<string,mixed> $claudeProbe
 */
function welineMcpInstallDetectPrimaryHost(array $cursorProbe, array $claudeProbe, ?string $hostKind = null): string
{
    // Keep the probe parameters for existing callers; installed binaries are not
    // evidence of which host owns this task. ensure passes its process evidence.
    if ($hostKind === null || $hostKind === '') {
        $hostKind = getenv('CODEX_THREAD_ID') ? 'codex_app_server' : '';
        if ($hostKind === '' && getenv('CLAUDECODE')) {
            $hostKind = 'claude';
        }
        // Cursor Agent / extensionHost always export CURSOR_AGENT (or role) even
        // when TERM_PROGRAM is empty — without this, ensure skips mcp-process bounce.
        if ($hostKind === '' && (getenv('CURSOR_AGENT') || getenv('CURSOR_EXTENSION_HOST_ROLE'))) {
            $hostKind = 'cursor';
        }
        // WorkBuddy 桌面端：CODEBUDDY_HOST=workbuddy-desktop（WorkBuddy 家族）。
        if ($hostKind === '' && getenv('CODEBUDDY_HOST')) {
            $hostKind = 'workbuddy';
        }
        // Windsurf / Trae / Qoder / Kiro / OpenCode / Dsh 的 Agent 终端环境。
        if ($hostKind === '' && (getenv('WINDSURF_AGENT') || getenv('WINDSURF_SESSION_ID'))) {
            $hostKind = 'windsurf';
        }
        if ($hostKind === '' && (getenv('TRAE_AGENT') || getenv('TRAE_SESSION_ID'))) {
            $hostKind = 'trae';
        }
        if ($hostKind === '' && (getenv('QODER_AGENT') || getenv('QODER_SESSION_ID'))) {
            $hostKind = 'qoder_cli';
        }
        if ($hostKind === '' && (getenv('KIRO_AGENT') || getenv('KIRO_SESSION_ID'))) {
            $hostKind = 'kiro';
        }
        if ($hostKind === '' && (getenv('OPENCODE') || getenv('OPENCODE_SESSION'))) {
            $hostKind = 'opencode';
        }
        if ($hostKind === '' && (getenv('DSH_AGENT') || getenv('DSH_HOME'))) {
            $hostKind = 'dsh';
        }
        if ($hostKind === '' && getenv('VSCODE_PID')) {
            // VS Code 系 IDE 共用 VSCODE_PID，只能靠进程标题区分具体产品。
            $title = (string) (getenv('VSCODE_PROCESS_TITLE') ?: '');
            foreach (['Cursor' => 'cursor', 'Windsurf' => 'windsurf', 'Trae' => 'trae', 'Qoder' => 'qoder_cli', 'Kiro' => 'kiro', 'Cline' => 'cline', 'Roo' => 'roo'] as $needle => $kind) {
                if ($title !== '' && stripos($title, $needle) !== false) {
                    $hostKind = $kind;
                    break;
                }
            }
        }
        if ($hostKind === '') {
            $hostKind = strtolower((string) (getenv('TERM_PROGRAM') ?: ''));
        }
    }
    return match ($hostKind) {
        'codex_app_server', 'codex' => 'codex',
        'cursor' => 'cursor',
        'claude', 'claude_code' => 'claude',
        'vscode' => 'vscode',
        // Zed 的 agent 终端导出 TERM_PROGRAM=zed（同时带 ZED_TERM / ZED_ENVIRONMENT）。
        'zed' => 'zed',
        'workbuddy', 'workbuddy-desktop', 'workbuddy_desktop', 'codebuddy' => 'workbuddy',
        'windsurf' => 'windsurf',
        'trae' => 'trae',
        'qoder', 'qoder_cli' => 'qoder_cli',
        'kiro' => 'kiro',
        'opencode' => 'opencode',
        'cline' => 'cline',
        'roo', 'roo_code' => 'roo',
        'dsh' => 'dsh',
        default => 'unknown',
    };
}

/** @return array<string,mixed> */
function welineMcpInstallProbeCursor(string $repoRoot): array
{
    $binary = welineMcpInstallFindCursorAgent();
    if ($binary === null) {
        return [
            'ready' => false,
            'binary_found' => false,
            'reason' => 'cursor-agent_not_found',
        ];
    }

    $result = welineMcpServerExec([$binary, 'mcp', 'list'], $repoRoot);
    $line = null;
    foreach (preg_split('/\R/', trim($result['stdout'])) ?: [] as $row) {
        if (str_starts_with($row, WELINE_PROJECT_INTELLIGENCE_MCP_SERVER . ':')) {
            $line = $row;
            break;
        }
    }

    return [
        'ready' => is_string($line) && str_contains($line, ': ready'),
        'binary_found' => true,
        'binary' => $binary,
        'line' => $line,
        'needs_approval' => is_string($line) && str_contains($line, 'needs approval'),
        'exit_code' => $result['exit_code'],
    ];
}

/** @return array<string,mixed> */
function welineMcpInstallProbeClaude(string $repoRoot): array
{
    $binary = welineMcpInstallFindClaudeCli();
    if ($binary === null) {
        return [
            'ready' => false,
            'binary_found' => false,
            'reason' => 'claude_cli_not_found',
        ];
    }

    $result = welineMcpServerExec([$binary, 'mcp', 'list'], $repoRoot);
    $ready = false;
    $line = null;
    foreach (preg_split('/\R/', trim($result['stdout'])) ?: [] as $row) {
        if (!str_contains($row, WELINE_PROJECT_INTELLIGENCE_MCP_SERVER)) {
            continue;
        }
        $line = $row;
        $lower = strtolower($row);
        $ready = !str_contains($lower, 'pending approval')
            && !str_contains($lower, 'error')
            && !str_contains($lower, 'disabled');
        break;
    }

    return [
        'ready' => $ready,
        'binary_found' => true,
        'binary' => $binary,
        'line' => $line,
        'exit_code' => $result['exit_code'],
    ];
}

/** Zed 用户级 settings.json 路径；无法解析 HOME 时返回 null。 */
function welineMcpInstallZedConfigPath(): ?string
{
    $home = welineMcpServerTryResolveHome();

    return $home === null ? null : $home . '/.config/zed/settings.json';
}

/** Zed 没有 CLI 探针：只对用户级 JSONC 做子串判定，绝不解析
 *  （行首 // 注释与尾逗号会让严格 json_decode 失败，改前也一样失败）。
 *  @return array<string,mixed>
 */
function welineMcpInstallProbeZed(): array
{
    $path = welineMcpInstallZedConfigPath();
    if ($path === null) {
        return ['ready' => null, 'config_path' => null, 'reason' => 'zed_home_unresolved'];
    }
    if (!is_file($path)) {
        return ['ready' => false, 'config_path' => $path, 'reason' => 'zed_settings_not_found'];
    }
    $contents = @file_get_contents($path);
    if (!is_string($contents)) {
        return ['ready' => null, 'config_path' => $path, 'reason' => 'zed_settings_unreadable'];
    }
    // settings.json 里的键名用连字符，MCP serverInfo 用下划线，两种都认。
    $underscored = WELINE_PROJECT_INTELLIGENCE_MCP_SERVER;
    $hyphenated = str_replace('_', '-', $underscored);
    $registered = str_contains($contents, $underscored) || str_contains($contents, $hyphenated);

    return [
        'ready' => $registered,
        'config_path' => $path,
        'reason' => $registered ? 'zed_settings_registered' : 'zed_settings_missing_entry',
    ];
}

/** Zed 的安装计划：用户级 JSONC 只能锚点插入，不能整文件重写。
 *  @param array<string,mixed> $serverConfig
 *  @return array<string,mixed>
 */
function welineMcpInstallZedInstallPlan(string $configPath, string $serverName, array $serverConfig): array
{
    $env = is_array($serverConfig['env'] ?? null) ? $serverConfig['env'] : [];
    // Zed 的 context_servers 条目只支持 command/args/env，不支持 cwd。
    $entry = [
        'command' => (string) ($serverConfig['command'] ?? 'php'),
        'args' => is_array($serverConfig['args'] ?? null) ? array_values($serverConfig['args']) : [],
    ];
    if ($env !== []) {
        $entry['env'] = $env;
    }

    return [
        'mode' => 'session_install',
        'summary' => 'Zed 的 MCP 注册在用户级 settings.json（JSONC：含行首 // 注释与尾逗号）。只允许锚点插入：在 "context_servers": { 之后新增一条本服务配置，保留既有注释与尾逗号；禁止整文件重写，禁止 json_decode→json_encode 回写。写入后在 Zed 内启用该 server，并新开 Agent 会话——已运行的会话不会热加载。',
        'config_path' => $configPath,
        'anchor' => '"context_servers": {',
        'context_server_entry' => [$serverName => $entry],
        'steps' => [
            [
                'kind' => 'edit_jsonc_anchor',
                'required' => true,
                'config_path' => $configPath,
                'anchor' => '"context_servers": {',
                'insert_after_anchor' => [$serverName => $entry],
                'rules' => [
                    '保留 // 注释与尾逗号；禁止整文件重写或重新序列化。',
                    '先断言锚点恰好出现 1 次再插入；出现 0 次或多次时停手并报告。',
                    '服务名已存在（语义等价注册）时跳过，不重复写入。',
                ],
            ],
            [
                'kind' => 'enable_in_host',
                'required' => true,
                'how' => 'Zed → Settings → AI → MCP Servers：确认该 server 为 active（绿点）；未启用则在 Zed 内启用。',
            ],
            [
                'kind' => 'verify_session_tools',
                'required' => true,
                'tools_source' => 'ensure-project-guidance.mcp_required_tools',
                'reason' => 'Zed 不提供 CLI 探针，本地 guidance 看不到会话工具目录；必须新开 Agent 会话后逐个确认 mcp_required_tool 可见。',
            ],
        ],
        'notes' => [
            'Zed 无 CLI 探针：本探针只做 settings.json 子串判定，不能证明会话真的挂上了。',
            'settings.json 键名用连字符（如 weline-project-intelligence），与 MCP serverInfo 下划线常量不同名，两种都认。',
        ],
    ];
}

/** 已知宿主的 MCP 注册位置与启用方式。
 *  未命中支持表时由 Agent 据此定位，避免每换一个编辑器就重新考古一次。
 *  @return array<string,array<string,string>>
 */
function welineMcpInstallHostConfigTargets(): array
{
    return [
        'cursor' => [
            'config' => '.cursor/mcp.json',
            'activate' => 'cursor-agent mcp enable ' . WELINE_PROJECT_INTELLIGENCE_MCP_SERVER,
        ],
        'claude' => [
            'config' => 'claude mcp add --scope project --transport stdio',
            'activate' => 'claude mcp list 确认该服务不是 pending approval',
        ],
        'vscode' => [
            'config' => '.vscode/mcp.json',
            'activate' => 'Copilot Agent 会话内重新加载 MCP',
        ],
        'zed' => [
            'config' => '~/.config/zed/settings.json（用户级 JSONC：键名 context_servers.<server>，必须保留 // 注释与尾逗号，只能锚点插入）',
            'activate' => 'Zed → Settings → AI → MCP Servers 确认 server 为 active；然后新开 Agent 会话（已运行会话不会热加载）',
        ],
        'codex' => [
            'config' => '~/.learning-mcp/codex-marketplace/plugins/weline-project-intelligence/.codex-plugin/plugin.json',
            'activate' => '由 ensure 自动维护，无需 Agent 手写',
        ],
        'workbuddy' => [
            'config' => '~/.workbuddy-ai/mcp.json',
            'activate' => 'ensure 自动把信任记录写入 ~/.workbuddy-ai/mcp-approvals.json（与界面点「信任」同一条，无需人工点击），重启 WorkBuddy 后新开会话生效',
        ],
        // Qoder 家族：CLI 与桌面 GUI 是两条通道，桌面 GUI 的 --strict-mcp-config 白名单
        // 会读项目注册但永不连接，误判为「配置没写对」会浪费整轮排障。
        'qoder_cli' => [
            'config' => '.qoder/settings.local.json（项目级）或 ~/.qoder/settings.json（用户级），mcpServers 键名 ' . WELINE_PROJECT_INTELLIGENCE_MCP_SERVER,
            'activate' => '新开 qoder CLI 会话后确认工具目录出现该服务；已运行会话不会热加载',
        ],
        'qoder_desktop' => [
            'config' => '聊天流不可自助安装：桌面 worker 由 GUI 以 --strict-mcp-config + 白名单拉起，项目级注册会被读到但永不连接；仅当启动时显式不带 strict 且 --allowed-mcp-server-names 含本服务名才可挂载',
            'activate' => '按 AGENTS.md 降级路径宿主 Read AI硬规则索引.md；需要机器判定链路时用本地 STDIO 直驱探针（node bin/weline-mcp.js / php bin/learning-mcp）',
        ],
        'windsurf' => [
            'config' => '~/.codeium/windsurf/mcp_config.json（mcpServers 键）',
            'activate' => '新开 Cascade/Agent 会话后确认工具目录出现该服务（已运行会话不会热加载）',
        ],
        'trae' => [
            'config' => '~/.trae/mcp.json（mcpServers 键；文件不存在时用 Trae 设置 → MCP → 手动添加 JSON）',
            'activate' => '新开 Trae Agent 会话后确认工具目录出现该服务',
        ],
        'kiro' => [
            'config' => '~/.kiro/settings/mcp.json（mcpServers 键）',
            'activate' => '新开 Kiro Agent 会话后确认工具目录出现该服务',
        ],
        'opencode' => [
            'config' => '~/.config/opencode/opencode.json（mcp.<server>：type=local、command=[php, script, --config, ...]、environment）',
            'activate' => '新开 opencode 会话后确认工具目录出现该服务',
        ],
        'cline' => [
            'config' => '~/Library/Application Support/Code/User/globalStorage/saoudrizwan.claude-dev/settings/cline_mcp_settings.json（mcpServers 键）',
            'activate' => 'Cline 面板 MCP Servers 确认 weline_project_intelligence 为 connected；新开会话',
        ],
        'roo' => [
            'config' => '~/Library/Application Support/Code/User/globalStorage/rooveterinaryinc.roo-cline/settings/mcp_settings.json（mcpServers 键）',
            'activate' => 'Roo 面板 MCP Servers 确认 weline_project_intelligence 为 connected；新开会话',
        ],
        'dsh' => [
            'config' => '~/.dsh/（dsh 宿主；MCP 注册以 dsh 文档为准，本机 ~/.dsh/AGENTS.md 是规则镜像）',
            'activate' => '按 dsh 文档注册后新开 dsh 会话；无法注册时降级宿主 Read AI硬规则索引.md',
        ],
    ];
}

function welineMcpInstallFindCursorAgent(): ?string
{
    $home = welineMcpServerTryResolveHome();
    $candidates = ['cursor-agent', 'agent'];
    if ($home !== null) {
        $candidates[] = $home . '/.local/bin/cursor-agent';
        $candidates[] = $home . '/.local/bin/agent';
    }
    foreach ($candidates as $candidate) {
        if ($candidate === 'cursor-agent' || $candidate === 'agent') {
            $which = trim((string) shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null'));
            if ($which !== '' && is_file($which)) {
                return $which;
            }
            continue;
        }
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }

    return null;
}

function welineMcpInstallFindClaudeCli(): ?string
{
    $home = welineMcpServerTryResolveHome();
    $candidates = ['claude'];
    if ($home !== null) {
        $candidates[] = $home . '/.local/bin/claude';
    }
    foreach ($candidates as $candidate) {
        if ($candidate === 'claude') {
            $which = trim((string) shell_exec('command -v claude 2>/dev/null'));
            if ($which !== '' && is_file($which)) {
                return $which;
            }
            continue;
        }
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * 额外宿主（WorkBuddy / Windsurf / Trae / Qoder / Kiro / OpenCode / Cline / Roo / Dsh）的
 * 一等安装信封：每个都带 probe + 可执行的 session_install 步骤，让 Agent 能「检测到就装」，
 * 而不是退回 unknown 让每个 IDE 重新考古配置位置。
 *
 * @param array<string,mixed> $serverConfig
 * @return array<string,array<string,mixed>>
 */
function welineMcpInstallExtraHostEnvelopes(string $serverName, array $serverConfig): array
{
    $home = welineMcpServerTryResolveHome();
    $paths = welineMcpInstallExtraHostConfigPaths($home);
    $definitions = welineMcpInstallExtraHostDefinitions();
    $envelopes = [];
    foreach ($definitions as $host => $definition) {
        $configPath = $paths[$host] ?? null;
        $probe = welineMcpInstallProbeJsonMcpConfig($configPath, $serverName);
        if ($host === 'workbuddy') {
            $probe = welineMcpInstallWorkBuddyEnrichProbe($probe, $configPath, $serverName);
        }
        $install = ($probe['ready'] ?? null) === true
            ? null
            : welineMcpInstallExtraHostPlan($host, $configPath, $serverName, $serverConfig, $definition);
        $envelopes[$host] = welineMcpInstallHostEnvelope($definition['schema'], $probe, $install);
    }

    return $envelopes;
}

/** @return array<string,array{schema:string,summary:string,activate:string,with_type?:bool,manual?:bool}> */
function welineMcpInstallExtraHostDefinitions(): array
{
    return [
        'workbuddy' => [
            'schema' => 'workbuddy-mcp-install.v1',
            'summary' => 'Write the WorkBuddy custom MCP entry into ~/.workbuddy-ai/mcp.json (mcpServers, type=stdio) and stamp the trust record into ~/.workbuddy-ai/mcp-approvals.json.',
            'activate' => '信任记录由 ensure 自动写入 ~/.workbuddy-ai/mcp-approvals.json（与界面点「信任」写的是同一份记录，无需人工点击）；重启 WorkBuddy 后新开会话生效（信任快照只在 daemon 启动时加载）。',
            'with_type' => true,
        ],
        'windsurf' => [
            'schema' => 'windsurf-mcp-install.v1',
            'summary' => 'Write the Windsurf MCP entry into ~/.codeium/windsurf/mcp_config.json (mcpServers).',
            'activate' => '新开 Cascade/Agent 会话（已运行会话不会热加载）。',
        ],
        'trae' => [
            'schema' => 'trae-mcp-install.v1',
            'summary' => 'Write the Trae MCP entry into ~/.trae/mcp.json (mcpServers); if Trae ignores it, add the same JSON via Settings → MCP.',
            'activate' => '新开 Trae Agent 会话。',
        ],
        'qoder_cli' => [
            'schema' => 'qoder-mcp-install.v1',
            'summary' => 'Write the Qoder CLI MCP entry into ~/.qoder/settings.json (mcpServers).',
            'activate' => '新开 qoder CLI 会话（已运行会话不会热加载）。',
        ],
        'kiro' => [
            'schema' => 'kiro-mcp-install.v1',
            'summary' => 'Write the Kiro MCP entry into ~/.kiro/settings/mcp.json (mcpServers).',
            'activate' => '新开 Kiro Agent 会话。',
        ],
        'opencode' => [
            'schema' => 'opencode-mcp-install.v1',
            'summary' => 'Write the OpenCode MCP entry into ~/.config/opencode/opencode.json under mcp.<server> (type=local, command array, environment).',
            'activate' => '新开 opencode 会话。',
        ],
        'cline' => [
            'schema' => 'cline-mcp-install.v1',
            'summary' => 'Write the Cline MCP entry into the VS Code globalStorage cline_mcp_settings.json (mcpServers).',
            'activate' => 'Cline 面板 MCP Servers 确认 connected；新开会话。',
        ],
        'roo' => [
            'schema' => 'roo-mcp-install.v1',
            'summary' => 'Write the Roo Code MCP entry into the VS Code globalStorage mcp_settings.json (mcpServers).',
            'activate' => 'Roo 面板 MCP Servers 确认 connected；新开会话。',
        ],
        'dsh' => [
            'schema' => 'dsh-mcp-install.v1',
            'summary' => 'dsh 宿主无稳定公开的 MCP 配置文件；按 dsh 文档注册，无法注册时降级宿主 Read AI硬规则索引.md。',
            'activate' => '按 dsh 文档注册后新开 dsh 会话。',
            'manual' => true,
        ],
    ];
}

/** @return array<string,?string> */
function welineMcpInstallExtraHostConfigPaths(?string $home): array
{
    $h = $home ?? '';

    return [
        'workbuddy' => $h !== '' ? $h . '/.workbuddy-ai/mcp.json' : null,
        'windsurf' => $h !== '' ? $h . '/.codeium/windsurf/mcp_config.json' : null,
        'trae' => $h !== '' ? $h . '/.trae/mcp.json' : null,
        'qoder_cli' => $h !== '' ? $h . '/.qoder/settings.json' : null,
        'kiro' => $h !== '' ? $h . '/.kiro/settings/mcp.json' : null,
        'opencode' => $h !== '' ? $h . '/.config/opencode/opencode.json' : null,
        'cline' => $h !== '' ? $h . '/Library/Application Support/Code/User/globalStorage/saoudrizwan.claude-dev/settings/cline_mcp_settings.json' : null,
        'roo' => $h !== '' ? $h . '/Library/Application Support/Code/User/globalStorage/rooveterinaryinc.roo-cline/settings/mcp_settings.json' : null,
        'dsh' => $h !== '' ? $h . '/.dsh' : null,
    ];
}

/**
 * 通用 mcpServers / opencode mcp JSON 配置探测（只读，不写文件）。
 *
 * @return array{ready:?bool,config_path:?string,reason:string}
 */
function welineMcpInstallProbeJsonMcpConfig(?string $configPath, string $serverName): array
{
    if ($configPath === null || $configPath === '') {
        return ['ready' => null, 'config_path' => null, 'reason' => 'host_config_path_unresolved'];
    }
    if (is_dir($configPath)) {
        return ['ready' => null, 'config_path' => $configPath, 'reason' => 'host_config_unverified'];
    }
    if (!is_file($configPath)) {
        return ['ready' => false, 'config_path' => $configPath, 'reason' => 'config_not_found'];
    }
    $contents = @file_get_contents($configPath);
    if (!is_string($contents)) {
        return ['ready' => null, 'config_path' => $configPath, 'reason' => 'config_unreadable'];
    }
    $document = json_decode($contents, true);
    if (is_array($document)) {
        $registered = is_array($document['mcpServers'][$serverName] ?? null)
            || is_array($document['mcp'][$serverName] ?? null);
    } else {
        $registered = str_contains($contents, $serverName);
    }

    return [
        'ready' => $registered,
        'config_path' => $configPath,
        'reason' => $registered ? 'registered' : 'missing_entry',
    ];
}

/**
 * 额外宿主的安装计划：稳定 JSON 配置的宿主给 write_json 深合并步骤，其余给人工/文档解析指引。
 *
 * @param array<string,mixed> $serverConfig
 * @param array{schema:string,summary:string,activate:string,with_type?:bool,manual?:bool} $definition
 * @return array<string,mixed>
 */
function welineMcpInstallExtraHostPlan(string $host, ?string $configPath, string $serverName, array $serverConfig, array $definition): array
{
    if (($definition['manual'] ?? false) === true || $configPath === null || $configPath === '') {
        return [
            'mode' => 'manual_or_agent_resolve',
            'summary' => $definition['summary'],
            'steps' => [
                [
                    'kind' => 'resolve_host_mcp_config',
                    'required' => true,
                    'document' => ['mcpServers' => [$serverName => $serverConfig]],
                    'known_targets' => welineMcpInstallHostConfigTargets(),
                ],
                [
                    'kind' => 'enable_in_host',
                    'required' => true,
                    'how' => $definition['activate'],
                ],
                [
                    'kind' => 'verify_session_tools',
                    'required' => true,
                    'tools_source' => 'ensure-project-guidance.mcp_required_tools',
                    'reason' => '本地 guidance 看不到会话工具目录；新开会话确认 mcp_required_tool 全部可见，并以会话回复输出 weline： 作为挂载验收标志。',
                ],
            ],
        ];
    }
    if ($host === 'opencode') {
        $command = array_merge(
            [(string) ($serverConfig['command'] ?? 'php')],
            array_values(is_array($serverConfig['args'] ?? null) ? $serverConfig['args'] : []),
        );
        $entry = [
            'type' => 'local',
            'command' => $command,
            'enabled' => true,
        ];
        if (is_array($serverConfig['env'] ?? null) && $serverConfig['env'] !== []) {
            $entry['environment'] = $serverConfig['env'];
        }
        $document = ['mcp' => [$serverName => $entry]];
    } else {
        $entry = $serverConfig;
        if (($definition['with_type'] ?? false) === true) {
            $entry = ['type' => 'stdio'] + $entry;
        }
        if ($host === 'workbuddy') {
            // WorkBuddy 的 trustMaterial 含 cwd，表单只认 type/command/args/env/cwd/url/headers/timeout；
            // 只写它认识的字段，避免计划文档与实际落盘不一致导致信任哈希漂移。
            $entry = ['type' => 'stdio'] + array_intersect_key(
                $entry,
                ['type' => true, 'command' => true, 'args' => true, 'env' => true],
            );
        }
        $document = ['mcpServers' => [$serverName => $entry]];
    }

    $steps = [
        [
            'kind' => 'write_json',
            'required' => true,
            'config_path' => $configPath,
            'document' => $document,
            'rules' => [
                '先读当前文件并按 JSON 深合并：只加/更新本服务条目，保留其它 server 与未知键。',
                '现有条目语义等价（command/args/env 一致）时跳过写入。',
            ],
        ],
    ];
    if ($host === 'workbuddy') {
        $steps[] = [
            'kind' => 'stamp_host_trust',
            'required' => true,
            'how' => '写入 ~/.workbuddy-ai/mcp-approvals.json 的 "<sha256(trustMaterial)>::' . $serverName . '" 记录（与 WorkBuddy 界面「信任」写的是同一条），无需人工点击。',
            'command' => 'php ' . dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'ensure-workbuddy-mcp-trust.php --server=' . $serverName,
            'config_hash' => welineMcpInstallWorkBuddyConfigHash($entry),
            'effect' => '信任快照只在 WorkBuddy daemon 启动时加载：写入后重启 WorkBuddy 再新开会话生效；本会话不会热加载。',
        ];
    }
    $steps[] = [
        'kind' => 'enable_in_host',
        'required' => true,
        'how' => $definition['activate'],
    ];
    $steps[] = [
        'kind' => 'verify_session_tools',
        'required' => true,
        'tools_source' => 'ensure-project-guidance.mcp_required_tools',
        'reason' => '本地 guidance 看不到会话工具目录；新开会话确认 mcp_required_tool 全部可见，并以会话回复输出 weline： 作为挂载验收标志。',
    ];

    return [
        'mode' => 'session_install',
        'summary' => $definition['summary'],
        'config_path' => $configPath,
        'steps' => $steps,
    ];
}

/**
 * 本机已安装/有配置目录的 AI IDE 自动发现（只读）。能自动检测到就装：
 * Agent 对 installed=true 且 registered=false 的宿主直接执行 hosts[<host>].install.steps。
 *
 * @param array<string,array<string,mixed>> $hosts
 * @return list<array{host:string,installed:bool,evidence:list<string>,config_path:?string,registered:?bool}>
 */
function welineMcpInstallDetectInstalledHosts(string $serverName, array $hosts): array
{
    $home = welineMcpServerTryResolveHome();
    if ($home === null) {
        return [];
    }
    $signals = [
        'cursor' => [$home . '/.cursor', '/Applications/Cursor.app'],
        'claude' => [$home . '/.claude', $home . '/.claude.json', $home . '/.local/bin/claude'],
        'vscode' => [$home . '/Library/Application Support/Code', $home . '/.vscode'],
        'zed' => [$home . '/.config/zed'],
        'codex' => [$home . '/.codex'],
        'workbuddy' => [$home . '/.workbuddy-ai', '/Applications/WorkBuddy AI.app', '/Applications/WorkBuddy.app'],
        'windsurf' => [$home . '/.codeium/windsurf', '/Applications/Windsurf.app'],
        'trae' => [$home . '/.trae', '/Applications/Trae CN.app', '/Applications/Trae.app'],
        'qoder_cli' => [$home . '/.qoder', '/Applications/Qoder CN.app', '/Applications/Qoder.app'],
        'kiro' => [$home . '/.kiro', '/Applications/Kiro.app'],
        'opencode' => [$home . '/.config/opencode', '/Applications/OpenCode.app'],
        'cline' => [$home . '/Library/Application Support/Code/User/globalStorage/saoudrizwan.claude-dev'],
        'roo' => [$home . '/Library/Application Support/Code/User/globalStorage/rooveterinaryinc.roo-cline'],
        'dsh' => [$home . '/.dsh'],
    ];
    $detected = [];
    foreach ($signals as $host => $paths) {
        $evidence = [];
        foreach ($paths as $path) {
            if (is_dir($path) || is_file($path)) {
                $evidence[] = 'path:' . $path;
            }
        }
        if ($evidence === []) {
            continue;
        }
        $probe = is_array($hosts[$host]['host'] ?? null) ? $hosts[$host]['host'] : [];
        $detected[] = [
            'host' => $host,
            'installed' => true,
            'evidence' => $evidence,
            'config_path' => $probe['config_path'] ?? null,
            'registered' => $probe['ready'] ?? null,
        ];
    }

    return $detected;
}

/**
 * WorkBuddy 自定义 MCP 的信任记录文件（与 WorkBuddy McpTrustStore 同路径：<config_dir>/mcp-approvals.json）。
 */
function welineMcpInstallWorkBuddyApprovalsPath(?string $configPath): ?string
{
    if ($configPath === null || $configPath === '') {
        return null;
    }

    return dirname($configPath) . DIRECTORY_SEPARATOR . 'mcp-approvals.json';
}

/**
 * 复刻 WorkBuddy McpTrustStore 的 trustMaterial（桌面端 app.asar main/server.js）：
 * stdio = command|sorted(args).join(',')|sorted(envKeys).join(',')[|cwd]
 * configHash = sha256(material)，approval key = "<configHash>::<serverName>"。
 * WorkBuddy 用 JS 默认 sort（UTF-16 码元）；本服务 args/env 键均为 ASCII 或 BMP 字符，
 * PHP SORT_STRING（UTF-8 字节序）与之一致。
 *
 * @param array<string,mixed> $entry mcp.json 里该 server 的原始条目
 */
function welineMcpInstallWorkBuddyTrustMaterial(array $entry): string
{
    $command = is_string($entry['command'] ?? null) ? $entry['command'] : '';
    $args = [];
    if (is_array($entry['args'] ?? null)) {
        foreach ($entry['args'] as $arg) {
            if (is_string($arg)) {
                $args[] = $arg;
            } elseif (is_int($arg) || is_float($arg)) {
                $args[] = (string) $arg;
            } elseif (is_bool($arg)) {
                $args[] = $arg ? 'true' : 'false';
            }
        }
    }
    sort($args, SORT_STRING);
    $envKeys = [];
    if (is_array($entry['env'] ?? null)) {
        foreach (array_keys($entry['env']) as $key) {
            if (is_string($key)) {
                $envKeys[] = $key;
            }
        }
    }
    sort($envKeys, SORT_STRING);
    $parts = [$command, implode(',', $args), implode(',', $envKeys)];
    $cwd = $entry['cwd'] ?? null;
    if (is_string($cwd) && trim($cwd) !== '') {
        $parts[] = $cwd;
    }

    return implode('|', $parts);
}

/** @param array<string,mixed> $entry */
function welineMcpInstallWorkBuddyConfigHash(array $entry): string
{
    return hash('sha256', welineMcpInstallWorkBuddyTrustMaterial($entry));
}

/**
 * 读取 WorkBuddy mcp.json 当前条目并计算信任状态（只读）。
 *
 * @return array{ok:bool,registered:bool,trusted:?bool,config_hash:?string,key:?string,approvals_path:?string,reason:string}
 */
function welineMcpInstallWorkBuddyTrustStatus(?string $configPath, string $serverName): array
{
    $approvalsPath = welineMcpInstallWorkBuddyApprovalsPath($configPath);
    $status = [
        'ok' => false,
        'registered' => false,
        'trusted' => null,
        'config_hash' => null,
        'key' => null,
        'approvals_path' => $approvalsPath,
        'reason' => 'config_missing',
    ];
    if ($configPath === null || $configPath === '' || !is_file($configPath)) {
        return $status;
    }
    $raw = @file_get_contents($configPath);
    if (!is_string($raw)) {
        $status['reason'] = 'config_unreadable';

        return $status;
    }
    $document = json_decode($raw, true);
    $entry = is_array($document) ? ($document['mcpServers'][$serverName] ?? null) : null;
    if (!is_array($entry)) {
        $status['reason'] = 'entry_missing';

        return $status;
    }
    if (!is_string($entry['command'] ?? null) || $entry['command'] === '') {
        $status['reason'] = 'not_stdio';

        return $status;
    }
    $hash = welineMcpInstallWorkBuddyConfigHash($entry);
    $key = $hash . '::' . $serverName;
    $status['ok'] = true;
    $status['registered'] = true;
    $status['config_hash'] = $hash;
    $status['key'] = $key;
    $status['trusted'] = false;
    $status['reason'] = 'trust_pending';
    if ($approvalsPath === null || !is_file($approvalsPath)) {
        return $status;
    }
    $approvalsRaw = @file_get_contents($approvalsPath);
    if (!is_string($approvalsRaw)) {
        $status['reason'] = 'approvals_unreadable';

        return $status;
    }
    $approvals = json_decode($approvalsRaw, true);
    if (is_array($approvals) && isset($approvals[$key]) && is_numeric($approvals[$key])) {
        $status['trusted'] = true;
        $status['reason'] = 'trusted';
    }

    return $status;
}

/**
 * 把信任记录写进 WorkBuddy 的 mcp-approvals.json（幂等，保留已有其它条目）。
 * 写的就是界面点「信任」时 McpTrustStore::approve 落盘的同一条记录。
 *
 * @return array{ok:bool,written:bool,approvals_path:?string,config_hash:?string,key:?string,reason:string}
 */
function welineMcpInstallWorkBuddyApprove(?string $configPath, string $serverName): array
{
    $status = welineMcpInstallWorkBuddyTrustStatus($configPath, $serverName);
    $result = [
        'ok' => false,
        'written' => false,
        'approvals_path' => $status['approvals_path'],
        'config_hash' => $status['config_hash'],
        'key' => $status['key'],
        'reason' => $status['reason'],
    ];
    if ($status['registered'] !== true) {
        return $result;
    }
    if ($status['trusted'] === true) {
        $result['ok'] = true;
        $result['reason'] = 'already_trusted';

        return $result;
    }
    $approvalsPath = $status['approvals_path'];
    if ($approvalsPath === null) {
        return $result;
    }
    $approvals = [];
    if (is_file($approvalsPath)) {
        $raw = @file_get_contents($approvalsPath);
        if (!is_string($raw)) {
            $result['reason'] = 'approvals_unreadable';

            return $result;
        }
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $result['reason'] = 'approvals_invalid_json';

                return $result;
            }
            foreach ($decoded as $existingKey => $approvedAt) {
                if (is_string($existingKey) && is_numeric($approvedAt)) {
                    $approvals[$existingKey] = (int) $approvedAt;
                }
            }
        }
    }
    $approvals[(string) $status['key']] = (int) floor(microtime(true) * 1000);
    $encoded = json_encode($approvals, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($encoded) || @file_put_contents($approvalsPath, $encoded . "\n", LOCK_EX) === false) {
        $result['reason'] = 'approvals_write_failed';

        return $result;
    }
    $result['ok'] = true;
    $result['written'] = true;
    $result['reason'] = 'stamped';

    return $result;
}

/**
 * WorkBuddy 探测增强：已注册但未授信视为未就绪（reason=trust_pending），
 * 驱动 ensure 自动补写信任记录，而不是停在「等用户点信任」。
 *
 * @param array<string,mixed> $probe
 * @return array<string,mixed>
 */
function welineMcpInstallWorkBuddyEnrichProbe(array $probe, ?string $configPath, string $serverName): array
{
    if (($probe['ready'] ?? null) !== true) {
        return $probe;
    }
    $trust = welineMcpInstallWorkBuddyTrustStatus($configPath, $serverName);
    $probe['trusted'] = $trust['trusted'];
    $probe['trust_config_hash'] = $trust['config_hash'];
    $probe['approvals_path'] = $trust['approvals_path'];
    if ($trust['trusted'] !== true) {
        $probe['ready'] = false;
        $probe['reason'] = $trust['reason'];
    }

    return $probe;
}
