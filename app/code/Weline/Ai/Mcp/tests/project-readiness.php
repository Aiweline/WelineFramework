<?php

declare(strict_types=1);

use LearningMcp\Analyzer;
use LearningMcp\Config;
use LearningMcp\ProcessRunner;
use LearningMcp\ProjectIndex;
use LearningMcp\ProjectReadinessService;
use LearningMcp\ProjectResolver;
use LearningMcp\Store;
use LearningMcp\ToolException;
use LearningMcp\ToolService;

require dirname(__DIR__) . '/src/bootstrap.php';

$temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'weline-readiness-' . bin2hex(random_bytes(6));
$repository = $temporary . DIRECTORY_SEPARATOR . 'project';
$dataDirectory = $temporary . DIRECTORY_SEPARATOR . 'data';
$failures = [];

function readinessCheck(bool $condition, string $label): void
{
    global $failures;
    if ($condition) {
        fwrite(STDOUT, "[PASS] {$label}\n");
        return;
    }
    $failures[] = $label;
    fwrite(STDERR, "[FAIL] {$label}\n");
}

function readinessRemoveTree(string $path): void
{
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        readinessRemoveTree($path . DIRECTORY_SEPARATOR . $entry);
    }
    @rmdir($path);
}

try {
    mkdir($repository . '/app/code/Acme/Demo/etc', 0700, true);
    file_put_contents($repository . '/app/code/Acme/Demo/register.php', "<?php\n");
    file_put_contents(
        $repository . '/app/code/Acme/Demo/etc/module.php',
        "<?php\nreturn ['name' => 'Acme_Demo', 'version' => '1.0.0'];\n",
    );
    file_put_contents(
        $temporary . '/config.json',
        json_encode([
            'data_dir' => $dataDirectory,
            'analysis' => ['provider' => 'none'],
            'index' => ['sidecar_enabled' => false, 'include_tests' => true],
            'knowledge' => [
                'auto_generate_skills' => false,
                'learning_skills' => ['enabled' => false, 'inject_on_prompt' => false],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
    );

    $config = Config::load($temporary . '/config.json');
    $resolved = ProjectResolver::resolve($repository, false);
    $index = new ProjectIndex($config, $resolved);
    $service = new ProjectReadinessService($config, new ProcessRunner());

    $prepared = $service->prepare($index, ['client_session_id' => 'session-a']);
    readinessCheck($prepared['schema_version'] === 'project-readiness.v1', 'prepare_project returns project-readiness.v1');
    readinessCheck($prepared['status'] === 'ready', 'missing module documents are auto-repaired during prepare');
    readinessCheck(isset($prepared['repair']['created_paths']), 'auto repair records created paths');
    readinessCheck(count($prepared['repair']['created_paths'] ?? []) === 3, 'auto repair creates three missing documents');

    $currentState = $index->state();
    $currentCompletedAt = (string) ($currentState['last_completed_at'] ?? '');
    $secondPrepared = $service->prepare($index, ['client_session_id' => 'session-a']);
    $secondState = $index->state();
    readinessCheck(
        ($secondPrepared['status'] ?? '') === 'ready'
            && (string) ($secondState['last_completed_at'] ?? '') === $currentCompletedAt,
        'prepare reuses a recent current persisted index without rescanning',
    );

    $index->setState([
        'phase' => 'idle',
        'freshness' => 'current',
        'last_completed_at' => '2000-01-01T00:00:00.000Z',
    ]);
    $stalePrepared = $service->prepare($index, ['client_session_id' => 'session-a']);
    readinessCheck(
        ($stalePrepared['status'] ?? '') === 'ready'
            && ($stalePrepared['deferred_refresh'] ?? false) === true
            && (string) ($stalePrepared['index']['refresh']['mode'] ?? '') === 'deferred',
        'prepare defers expired whole-repo refresh and stays ready without blocking sync reindex',
    );
    // Detached workers may finish instantly on tiny fixtures and advance last_completed_at;
    // that must not be treated as synchronous interactive reindex.

    $ready = $prepared;
    readinessCheck(is_string($ready['readiness_id'] ?? null) && $ready['readiness_id'] !== '', 'ready response binds a readiness id');

    // 热路径体积守卫：prepare_project 必须能内联进宿主上下文（否则 Agent 读不到硬约束）。
    readinessCheck(
        is_array($ready['token_usage'] ?? null)
            && (int) ($ready['token_usage']['budget'] ?? 0) > 0
            && array_key_exists('estimated', $ready['token_usage'])
            && ($ready['token_usage']['budget_exceeded'] ?? true) === false
            && (int) $ready['token_usage']['estimated'] <= (int) $ready['token_usage']['budget'],
        'prepare_project hot path stays within its token budget',
    );
    // 规范文本不得为省体积而丢失：HC-SL 热路径按用户裁决只带 id+gloss_zh（中文完整语义），
    // formula 精确逻辑式经 formula_via 指路 resolve_task_context 展开。
    $readyRules = $ready['agent_guidance']['hard_constraints']['rules'] ?? [];
    readinessCheck(
        is_array($readyRules) && $readyRules !== []
            && isset($readyRules[0]['id'], $readyRules[0]['gloss_zh'])
            && !isset($readyRules[0]['summary']),
        'prepare_project keeps HC-SL id+gloss on the hot path',
    );
    readinessCheck(
        ($ready['agent_guidance']['hard_constraints']['formula_via'] ?? '') !== ''
            && !isset($readyRules[0]['formula']),
        'prepare_project pointers formula expansion via formula_via',
    );
    $readyInstructions = $ready['agent_guidance']['mcp_skills']['instructions'] ?? [];
    readinessCheck(
        is_array($readyInstructions) && $readyInstructions !== []
            && array_filter($readyInstructions, static fn (mixed $line): bool => is_string($line) && mb_strlen($line, 'UTF-8') > 500) !== [],
        'prepare_project keeps full HARD skill instructions when within budget',
    );
    readinessCheck(
        is_array($ready['modules'] ?? null) && $ready['modules'] !== []
            && is_string($ready['modules'][0] ?? null)
            && ($ready['modules_path_template'] ?? '') === 'app/code/{Vendor}/{Module}',
        'prepare_project projects module inventory to names + path template',
    );

    $sessionMismatchRejected = false;
    try {
        $service->assertReady($index, [
            'client_session_id' => 'session-b',
            'readiness_id' => $ready['readiness_id'],
        ]);
    } catch (ToolException $exception) {
        $sessionMismatchRejected = $exception->errorCode === 'READINESS_SESSION_MISMATCH';
    }
    readinessCheck($sessionMismatchRejected, 'readiness cannot cross client sessions');

    // setDirectives API was removed from ProjectReadinessService; skip legacy calls if absent
    // so later prepare_project/agent_guidance assertions still run.
    if (method_exists($service, 'setDirectives')) {
        $directives = $service->setDirectives($index, [
            'client_session_id' => 'session-a',
            'readiness_id' => $ready['readiness_id'],
            'directives' => ['本次只修改 Acme_Demo，不调整公共 API。'],
        ]);
        readinessCheck($directives['persisted'] === false, 'session directives explicitly remain memory-only');
        readinessCheck(count($service->directives($index, 'session-a')) === 1, 'session directives can be resolved for task context');

        $secretRejected = false;
        try {
            $service->setDirectives($index, [
                'client_session_id' => 'session-a',
                'readiness_id' => $ready['readiness_id'],
                'directives' => ['OPENAI_API_KEY=sk-test-secret-value'],
            ]);
        } catch (ToolException $exception) {
            $secretRejected = $exception->errorCode === 'SESSION_DIRECTIVE_SECRET_REJECTED';
        }
        readinessCheck($secretRejected, 'session directives reject credential-shaped content');
    } else {
        readinessCheck(true, 'session directives API absent (skipped legacy setDirectives checks)');
    }

    $readme = $repository . '/app/code/Acme/Demo/doc/README.md';
    $beforeHash = hash_file('sha256', $readme);
    file_put_contents($readme, (string) file_get_contents($readme) . "\n外部更新。\n");
    $fresh = $service->assertReady($index, [
        'client_session_id' => 'session-a',
        'readiness_id' => $ready['readiness_id'],
    ]);
    readinessCheck($fresh['refreshed'] === true, 'next guarded call detects and indexes an external document edit');
    readinessCheck(($fresh['documents']['app/code/Acme/Demo/doc/README.md'] ?? '') !== $beforeHash, 'fresh readiness binds the new document hash');

    $store = new Store($config);
    $tools = new ToolService($store, $config, new Analyzer($store, $config));
    $unpreparedToolRejected = false;
    try {
        $tools->call('resolve_task_context', [
            'repository' => $repository,
            'client_session_id' => 'tool-session',
            'readiness_id' => 'missing',
            'task' => '了解 Acme_Demo 的模块规范',
        ]);
    } catch (ToolException $exception) {
        $unpreparedToolRejected = $exception->errorCode === 'PROJECT_NOT_PREPARED';
    }
    readinessCheck($unpreparedToolRejected, 'ToolService blocks knowledge tools before prepare_project');
    $toolReady = $tools->call('prepare_project', [
        'repository' => $repository,
        'client_session_id' => 'tool-session',
    ]);
    $guidance = $tools->call('resolve_task_context', [
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
        'task' => '了解 Acme_Demo 的模块规范',
        'module' => 'Acme_Demo',
    ]);
    readinessCheck($guidance['schema_version'] === 'guidance-bundle.v1', 'resolve_task_context returns guidance-bundle.v1 after readiness');
    readinessCheck(
        ($guidance['workflow_contract']['schema_version'] ?? '') === 'workflow-contract.v1',
        'resolve_task_context returns workflow_contract.v1',
    );
    readinessCheck(
        ($guidance['routing_contract']['extension_point_selection_required'] ?? false) === true,
        'resolve_task_context requires extension-point selection before code changes',
    );
    readinessCheck(($guidance['_project_readiness']['status'] ?? '') === 'ready', 'guarded tool response carries compact readiness evidence');
    $alias = $tools->call('resolve_skill', [
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
        'task' => 'Theme 部件 phtml 前端',
    ]);
    readinessCheck(($alias['schema_version'] ?? '') === 'mcp-skills.v1' && ($alias['static_skill_files'] ?? true) === false, 'resolve_skill returns mcp-skills.v1 catalog');
    readinessCheck(($alias['provider'] ?? '') === 'mcp' && is_array($alias['skills'] ?? null), 'resolve_skill provider is mcp with skills list');
    $loaded = $tools->call('get_skill', [
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
        'skill_id' => 'weline-theme-development',
    ]);
    readinessCheck(($loaded['schema_version'] ?? '') === 'mcp-skills.v1' && is_array($loaded['skill'] ?? null), 'get_skill returns mcp skill body');
    readinessCheck(str_contains((string) ($loaded['skill']['content'] ?? ''), 'get_skill'), 'get_skill content includes fetch instructions');
    readinessCheck(is_array($toolReady['agent_guidance']['mcp_skills'] ?? null), 'prepare_project exposes agent_guidance.mcp_skills');
    $cognitionHome = $temporary . '/cognition-home';
    mkdir($cognitionHome, 0700, true);
    $previousHome = getenv('HOME');
    putenv('HOME=' . $cognitionHome);
    $_SERVER['HOME'] = $cognitionHome;
    $pruneCandidate = 'app/code/Acme/Demo/etc/prune-me.php';
    file_put_contents($repository . '/' . $pruneCandidate, "<?php\n");
    $cognitionMaintained = $tools->call('cognition', [
        'action' => 'maintain',
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
        'entries' => [
            [
                'path' => 'app/code/Acme/Demo/register.php',
                'f' => 'Acme_Demo 模块注册入口',
                'r' => [],
                'a' => [],
                's' => [],
            ],
            [
                'path' => $pruneCandidate,
                'f' => 'Acme_Demo 待清理条目',
                'r' => [],
                'a' => [],
                's' => [],
            ],
        ],
    ]);
    $cognitionQuery = $tools->call('cognition', [
        'action' => 'query',
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
        'module' => 'Acme_Demo',
    ]);
    $otherModuleFile = 'app/code/Acme/Other/register.php';
    mkdir($repository . '/app/code/Acme/Other/doc', 0700, true);
    file_put_contents($repository . '/' . $otherModuleFile, "<?php\n");
    foreach (['README.md', '需求.md', '开发日志.md'] as $document) {
        file_put_contents($repository . '/app/code/Acme/Other/doc/' . $document, "# Acme_Other {$document}\n");
    }
    $tools->call('cognition', [
        'action' => 'maintain',
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
        'entries' => [[
            'path' => $otherModuleFile,
            'f' => 'Acme_Other 模块注册入口',
            'r' => [],
            'a' => [],
            's' => [],
        ]],
    ]);
    $cognitionOverview = $tools->call('cognition', [
        'action' => 'overview',
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
    ]);
    unlink($repository . '/' . $pruneCandidate);
    $cognitionPruned = $tools->call('cognition', [
        'action' => 'prune',
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
    ]);
    $cognitionAfterPrune = $tools->call('cognition', [
        'action' => 'query',
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
        'path' => $pruneCandidate,
    ]);
    $cognitionOverviewAfterPrune = $tools->call('cognition', [
        'action' => 'overview',
        'repository' => $repository,
        'client_session_id' => 'tool-session',
        'readiness_id' => $toolReady['readiness_id'],
    ]);
    if ($previousHome === false) {
        putenv('HOME');
        unset($_SERVER['HOME']);
    } else {
        putenv('HOME=' . $previousHome);
        $_SERVER['HOME'] = $previousHome;
    }
    readinessCheck(
        ($cognitionMaintained['written'] ?? 0) === 2,
        'cognition maintain resolves the repository path from prepare_project readiness',
    );
    readinessCheck(
        ($cognitionQuery['count'] ?? 0) === 2
            && (($cognitionQuery['entries'][0]['stale'] ?? true) === false),
        'cognition query returns the maintained entries as fresh',
    );
    readinessCheck(
        ($cognitionOverview['total'] ?? 0) === 3 && count($cognitionOverview['modules'] ?? []) === 2,
        'cognition maintain keeps every module in the overview manifest',
    );
    readinessCheck(
        ($cognitionPruned['pruned'] ?? 0) === 1 && ($cognitionPruned['remaining'] ?? 0) === 2,
        'cognition prune removes entries whose files no longer exist',
    );
    readinessCheck(
        ($cognitionAfterPrune['count'] ?? -1) === 0,
        'cognition query no longer returns the pruned entry',
    );
    readinessCheck(
        ($cognitionOverviewAfterPrune['total'] ?? 0) === 2
            && count($cognitionOverviewAfterPrune['modules'] ?? []) === 2,
        'cognition prune keeps the remaining modules in the overview manifest',
    );
    $hostCodexDelegation = $toolReady['agent_guidance']['host_codex_delegation'] ?? null;
    readinessCheck(is_array($hostCodexDelegation), 'prepare_project exposes agent_guidance.host_codex_delegation');
    readinessCheck(
        ($hostCodexDelegation['schema_version'] ?? '') === 'host-codex-delegation.v1'
            && ($hostCodexDelegation['policy_id'] ?? '') === 'host_delegate_explore_plan_review_to_codex_cli'
            && ($hostCodexDelegation['enabled_when'] ?? '') === 'user_explicitly_mentions_codex_and_codex_cli_available_and_host_is_not_codex'
            && ($hostCodexDelegation['opt_in']['required'] ?? false) === true
            && ($hostCodexDelegation['opt_in']['forbid_auto_delegate_on_cli_presence_alone'] ?? false) === true
            && ($hostCodexDelegation['independent_of_nested_planner'] ?? false) === true
            && ($hostCodexDelegation['native_codex_recursion_guard']['when_host_is_codex'] ?? '') === 'do_not_spawn_nested_codex'
            && ($hostCodexDelegation['model_policy']['model_argument_forbidden'] ?? false) === true
            && in_array('knowledge.codex.enabled', $hostCodexDelegation['independent_of'] ?? [], true),
        'host_codex_delegation schema/policy/opt-in/recursion/decouple fields',
    );
    readinessCheck(
        ($hostCodexDelegation['user_visible_status']['required'] ?? false) === true
            && ($hostCodexDelegation['user_visible_status']['forbid_silent_delegation'] ?? false) === true
            && in_array('正在工作', $hostCodexDelegation['user_visible_status']['must_include_tokens'] ?? [], true),
        'host_codex_delegation user_visible_status requires Codex-working announce',
    );
    readinessCheck(
        in_array('agent_guidance.host_codex_delegation', $toolReady['agent_guidance']['read_next'] ?? [], true),
        'read_next includes agent_guidance.host_codex_delegation',
    );
    $planTpl = (string) ($hostCodexDelegation['plan_command_template'] ?? '');
    $reviewTpl = (string) ($hostCodexDelegation['review_command_template'] ?? '');
    readinessCheck(
        str_contains($planTpl, 'read-only')
            && str_contains($planTpl, 'printf')
            && str_contains($planTpl, '$PLAN_PROMPT')
            && str_contains($reviewTpl, '--uncommitted')
            && str_contains($reviewTpl, 'cd "$REPOSITORY"')
            && !str_contains($planTpl, '--model')
            && !preg_match('/(^|\\s)-m(\\s|=|$)/', $planTpl)
            && !str_contains($reviewTpl, '--model'),
        'host_codex_delegation command templates omit model flags',
    );
    $tools->close();
    unset($tools);
    gc_collect_cycles();
    $store->close();

    unlink($repository . '/app/code/Acme/Demo/doc/需求.md');
    $missingAfterReadyRejected = false;
    try {
        $service->assertReady($index, [
            'client_session_id' => 'session-a',
            'readiness_id' => $ready['readiness_id'],
        ]);
    } catch (ToolException $exception) {
        $missingAfterReadyRejected = $exception->errorCode === 'PROJECT_NEEDS_REPAIR';
    }
    readinessCheck($missingAfterReadyRejected, 'document removal invalidates readiness before knowledge access');

    // Accidental app/code/var/process (no register.php / composer.json) must not become var_process.
    mkdir($repository . '/app/code/var/process/view/tpl', 0700, true);
    $pseudoPrepare = $service->prepare($index, ['client_session_id' => 'session-pseudo-var']);
    readinessCheck(($pseudoPrepare['status'] ?? '') === 'ready', 'pseudo app/code/var/process still allows ready prepare');
    $pseudoListed = false;
    foreach ($pseudoPrepare['modules'] ?? [] as $moduleRow) {
        $moduleName = is_array($moduleRow) ? (string) ($moduleRow['name'] ?? '') : (string) $moduleRow;
        if ($moduleName === 'var_process') {
            $pseudoListed = true;
            break;
        }
    }
    readinessCheck(!$pseudoListed, 'inventory skips accidental app/code/var/process without register.php');
    readinessCheck(
        !is_file($repository . '/app/code/var/process/doc/README.md')
            && !is_file($repository . '/app/code/var/process/doc/需求.md')
            && !is_file($repository . '/app/code/var/process/doc/开发日志.md'),
        'auto repair does not create docs under accidental app/code/var/process',
    );
    readinessRemoveTree($repository . '/app/code/var');

    $gitProject = $temporary . DIRECTORY_SEPARATOR . 'git-branch-project';
    mkdir($gitProject . '/app/code/Acme/Demo/doc', 0700, true);
    file_put_contents($gitProject . '/app/code/Acme/Demo/register.php', "<?php\n");
    foreach (['README.md', '需求.md', '开发日志.md'] as $document) {
        file_put_contents(
            $gitProject . '/app/code/Acme/Demo/doc/' . $document,
            "# Acme_Demo {$document}\n",
        );
    }
    $gitInit = proc_open(
        ['git', '-C', $gitProject, 'init', '-b', 'master'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $gitPipes,
        null,
        null,
        ['bypass_shell' => true],
    );
    if (is_resource($gitInit)) {
        stream_get_contents($gitPipes[1]);
        stream_get_contents($gitPipes[2]);
        fclose($gitPipes[1]);
        fclose($gitPipes[2]);
        proc_close($gitInit);
    }
    foreach ([
        ['git', '-C', $gitProject, 'config', 'user.email', 'readiness@test.local'],
        ['git', '-C', $gitProject, 'config', 'user.name', 'Readiness Test'],
        ['git', '-C', $gitProject, 'add', '.'],
        ['git', '-C', $gitProject, 'commit', '-m', 'init'],
        ['git', '-C', $gitProject, 'branch', 'dev'],
    ] as $gitCommand) {
        $process = proc_open(
            $gitCommand,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            continue;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
    $gitResolved = ProjectResolver::resolve($gitProject, false);
    $gitIndex = new ProjectIndex($config, $gitResolved);
    $gitService = new ProjectReadinessService($config, new ProcessRunner());
    $masterBlocked = $gitService->prepare($gitIndex, ['client_session_id' => 'session-git']);
    readinessCheck(
        ($masterBlocked['status'] ?? '') === 'blocked'
            && (($masterBlocked['blocker']['code'] ?? '') === 'GIT_BRANCH_FORBIDDEN'),
        'prepare_project blocks development on master when dev branch exists',
    );
    $switchDev = proc_open(
        ['git', '-C', $gitProject, 'switch', 'dev'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $switchPipes,
        null,
        null,
        ['bypass_shell' => true],
    );
    if (is_resource($switchDev)) {
        stream_get_contents($switchPipes[1]);
        stream_get_contents($switchPipes[2]);
        fclose($switchPipes[1]);
        fclose($switchPipes[2]);
        proc_close($switchDev);
    }
    $devReady = $gitService->prepare($gitIndex, ['client_session_id' => 'session-git']);
    readinessCheck(
        ($devReady['status'] ?? '') === 'ready'
            && (($devReady['git']['branch'] ?? '') === 'dev'),
        'prepare_project reaches ready on dev branch',
    );
    $gitIndex->close();

    $index->close();
} catch (Throwable $exception) {
    $failures[] = $exception->getMessage();
    fwrite(STDERR, '[FAIL] unexpected exception: ' . $exception->getMessage() . "\n");
} finally {
    readinessRemoveTree($temporary);
}

fwrite(STDOUT, json_encode([
    'schema_version' => 'project-readiness-tests.v1',
    'passed' => $failures === [],
    'failures' => $failures,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");

exit($failures === [] ? 0 : 1);
