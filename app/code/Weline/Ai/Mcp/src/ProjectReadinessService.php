<?php

declare(strict_types=1);

namespace LearningMcp;

use RuntimeException;
use Throwable;

/**
 * Session-bound readiness gate for Weline module knowledge.
 *
 * Readiness lives only in this MCP process. The durable project index remains
 * SQLite-backed; no session decision is written to the repository or learning DB.
 */
final class ProjectReadinessService
{
    private const REQUIRED_DOCUMENTS = ['README.md', '需求.md', '开发日志.md'];
    private const MAX_SESSIONS = 128;
    /**
     * prepare_project 热路径预算（token）。Host 的 MAX_MCP_OUTPUT_TOKENS 默认量级为 25k，
     * 超出即被截断成磁盘文件导致 Agent 读不到硬约束；留约 2k 余量定 23k。
     */
    private const PREPARE_HOT_PATH_TOKEN_BUDGET = 23000;
    /** @var array<string,array<string,mixed>> */
    private array $readiness = [];

    /** @var array<string,array<string,mixed>> */
    private array $repairBundles = [];

    public function __construct(
        private readonly Config $config,
        private readonly ProcessRunner $runner,
    ) {
    }

    /** @param array<string,mixed> $input
     *  @return array<string,mixed>
     */
    public function prepare(ProjectIndex $index, array $input): array
    {
        $sessionId = $this->sessionId($input);
        $branchBlocker = FrameworkBranchGuard::developmentBlocker($index->root());
        if ($branchBlocker !== null) {
            return $this->blocked(
                $index,
                $branchBlocker['code'],
                $branchBlocker['message'],
                $branchBlocker['details'],
            );
        }

        try {
            $snapshot = $this->snapshot($index);
        } catch (Throwable $exception) {
            return $this->blocked($index, 'PROJECT_SCAN_FAILED', $exception->getMessage());
        }

        $indexResult = $this->refreshIndex($index, [], false);
        if ($indexResult['errors'] !== []) {
            return $this->blocked(
                $index,
                'PROJECT_INDEX_FAILED',
                'The project index contains errors and development is blocked.',
                ['index_errors' => $indexResult['errors']],
            );
        }

        if ($snapshot['conflicts'] !== []) {
            return $this->blocked(
                $index,
                'KNOWLEDGE_CONFLICT',
                'Module knowledge contains unresolved conflict markers or credential-shaped content.',
                ['conflicts' => $snapshot['conflicts']],
            );
        }

        if ($snapshot['missing_documents'] !== []) {
            $repair = $this->createRepairBundle($index, $sessionId, $snapshot);

            try {
                return $this->repair($index, [
                    'client_session_id' => $sessionId,
                    'repair_bundle_id' => $repair['bundle_id'],
                ]);
            } catch (ToolException $exception) {
                return $this->blocked(
                    $index,
                    (string) ($exception->errorCode ?? 'PROJECT_REPAIR_FAILED'),
                    $exception->getMessage(),
                    \is_array($exception->details ?? null) ? $exception->details : [
                        'missing_documents' => $snapshot['missing_documents'],
                        'repair_bundle' => $repair,
                    ],
                );
            } catch (Throwable $exception) {
                return $this->blocked(
                    $index,
                    'PROJECT_REPAIR_FAILED',
                    'Automatic documentation repair failed: ' . $exception->getMessage(),
                    [
                        'missing_documents' => $snapshot['missing_documents'],
                        'repair_bundle' => $repair,
                    ],
                );
            }
        }

        return $this->recordReady($index, $sessionId, $snapshot, $indexResult, null);
    }

    /** @param array<string,mixed> $input
     *  @return array<string,mixed>
     */
    public function repair(ProjectIndex $index, array $input): array
    {
        $sessionId = $this->sessionId($input);
        $bundleId = trim((string) ($input['repair_bundle_id'] ?? ''));
        if ($bundleId === '' || !isset($this->repairBundles[$bundleId])) {
            throw new ToolException('REPAIR_BUNDLE_NOT_FOUND', 'The repair bundle is missing or expired. Run prepare_project again.');
        }
        $bundle = $this->repairBundles[$bundleId];
        if (!hash_equals((string) $bundle['project_id'], $index->projectId())) {
            throw new ToolException('PROJECT_SCOPE_VIOLATION', 'The repair bundle belongs to another project.');
        }
        if (!hash_equals((string) $bundle['client_session_id'], $sessionId)) {
            throw new ToolException('READINESS_SESSION_MISMATCH', 'The repair bundle belongs to another client session.');
        }

        $snapshot = $this->snapshot($index);
        if (!hash_equals((string) $bundle['snapshot_hash'], (string) $snapshot['snapshot_hash'])) {
            unset($this->repairBundles[$bundleId]);
            throw new ToolException(
                'REPAIR_BUNDLE_STALE',
                'Project documents changed after the repair bundle was created. Run prepare_project again.',
                true,
            );
        }

        $createdFiles = [];
        $createdDirectories = [];
        try {
            foreach ($bundle['operations'] as $operation) {
                $relative = (string) ($operation['path'] ?? '');
                $absolute = $index->absolutePath($relative);
                if (file_exists($absolute) || is_link($absolute)) {
                    throw new RuntimeException('Repair target now exists: ' . $relative);
                }
                $directory = dirname($absolute);
                if (!is_dir($directory)) {
                    if (!mkdir($directory, 0755, true) && !is_dir($directory)) {
                        throw new RuntimeException('Unable to create documentation directory: ' . $relative);
                    }
                    $createdDirectories[] = $directory;
                }
                $handle = fopen($absolute, 'x');
                if ($handle === false) {
                    throw new RuntimeException('Unable to create repair target: ' . $relative);
                }
                try {
                    $content = (string) ($operation['content'] ?? '');
                    $written = fwrite($handle, $content);
                    if ($written !== strlen($content) || !fflush($handle)) {
                        throw new RuntimeException('Unable to write complete repair target: ' . $relative);
                    }
                } finally {
                    fclose($handle);
                }
                $createdFiles[] = $relative;
            }

            $indexResult = (new ProjectIndexer($index, $this->config, $this->runner))->indexPaths($createdFiles);
            if (($indexResult['errors'] ?? []) !== []) {
                throw new RuntimeException('Targeted repair reindex failed: ' . implode('; ', $indexResult['errors']));
            }
        } catch (Throwable $exception) {
            foreach (array_reverse($createdFiles) as $relative) {
                $absolute = $index->absolutePath($relative);
                if (is_file($absolute) && !is_link($absolute)) {
                    @unlink($absolute);
                }
            }
            foreach (array_reverse($createdDirectories) as $directory) {
                @rmdir($directory);
            }
            if ($createdFiles !== []) {
                try {
                    (new ProjectIndexer($index, $this->config, $this->runner))->indexPaths($createdFiles);
                } catch (Throwable) {
                    // The original exception is more useful; the next prepare performs a full freshness pass.
                }
            }
            throw new ToolException(
                'PROJECT_REPAIR_FAILED',
                'Documentation repair was rolled back: ' . $exception->getMessage(),
                true,
                ['rolled_back_paths' => $createdFiles],
            );
        }

        unset($this->repairBundles[$bundleId]);
        $result = $this->prepare($index, ['client_session_id' => $sessionId]);
        $result['repair'] = [
            'bundle_id' => $bundleId,
            'created_paths' => $createdFiles,
            'transactional_reindex' => true,
            'rolled_back' => false,
        ];

        return $result;
    }

    /** @param array<string,mixed> $input
     *  @return array<string,mixed>
     */
    public function assertReady(ProjectIndex $index, array $input): array
    {
        $sessionId = $this->sessionId($input);
        $readinessId = trim((string) ($input['readiness_id'] ?? ''));
        if ($readinessId === '' || !isset($this->readiness[$readinessId])) {
            throw new ToolException(
                'PROJECT_NOT_PREPARED',
                'A valid readiness_id is required. Call prepare_project before knowledge/index tools.',
                false,
            );
        }
        $record = $this->readiness[$readinessId];
        if (!hash_equals((string) $record['project_id'], $index->projectId())) {
            throw new ToolException('PROJECT_SCOPE_VIOLATION', 'readiness_id belongs to another project.');
        }
        if (!hash_equals((string) $record['client_session_id'], $sessionId)) {
            throw new ToolException('READINESS_SESSION_MISMATCH', 'readiness_id belongs to another client session.');
        }

        $branchBlocker = FrameworkBranchGuard::developmentBlocker($index->root());
        if ($branchBlocker !== null) {
            unset($this->readiness[$readinessId]);
            throw new ToolException(
                'PROJECT_BLOCKED',
                $branchBlocker['message'],
                false,
                array_merge($branchBlocker['details'], [
                    'blocker_code' => $branchBlocker['code'],
                    'development_allowed' => false,
                ]),
            );
        }

        clearstatcache();
        $snapshot = $this->snapshot($index);
        if ($snapshot['conflicts'] !== []) {
            unset($this->readiness[$readinessId]);
            throw new ToolException(
                'PROJECT_BLOCKED',
                'Knowledge conflicts were detected before the tool call.',
                false,
                ['conflicts' => $snapshot['conflicts'], 'development_allowed' => false],
            );
        }
        if ($snapshot['missing_documents'] !== []) {
            unset($this->readiness[$readinessId]);
            $repair = $this->createRepairBundle($index, $sessionId, $snapshot);
            throw new ToolException(
                'PROJECT_NEEDS_REPAIR',
                'Required module documents changed or disappeared. Call prepare_project again to auto-repair.',
                false,
                [
                    'missing_documents' => $snapshot['missing_documents'],
                    'repair_bundle' => $repair,
                    'development_allowed' => false,
                ],
            );
        }

        $paths = is_array($input['paths'] ?? null) ? $input['paths'] : [];
        if (is_string($input['path'] ?? null)) {
            $paths[] = $input['path'];
        }
        foreach ($snapshot['documents'] as $path => $hash) {
            if (($record['documents'][$path] ?? null) !== $hash) {
                $paths[] = $path;
            }
        }
        $paths = Text::uniqueStrings(array_values(array_filter($paths, 'is_string')));
        $inventoryChanged = !hash_equals((string) $record['module_inventory_hash'], (string) $snapshot['module_inventory_hash']);
        $indexResult = $this->refreshIndex($index, $paths, $inventoryChanged);
        if ($indexResult['errors'] !== []) {
            unset($this->readiness[$readinessId]);
            throw new ToolException(
                'PROJECT_BLOCKED',
                'The freshness reindex failed before the tool call.',
                true,
                ['index_errors' => $indexResult['errors'], 'development_allowed' => false],
            );
        }
        $refreshed = !hash_equals((string) $record['snapshot_hash'], (string) $snapshot['snapshot_hash'])
            || (int) $record['project_revision'] !== $index->revision()
            || ($indexResult['changed_paths'] ?? []) !== [];
        $record = [
            'readiness_id' => $readinessId,
            'project_id' => $index->projectId(),
            'repository' => $index->root(),
            'client_session_id' => $sessionId,
            'project_revision' => $index->revision(),
            'module_inventory_hash' => $snapshot['module_inventory_hash'],
            'documents_hash' => $snapshot['documents_hash'],
            'snapshot_hash' => $snapshot['snapshot_hash'],
            'documents' => $snapshot['documents'],
            'module_count' => count($snapshot['modules']),
            'validated_at' => Clock::now(),
        ];
        $this->readiness[$readinessId] = $record;

        return [
            'schema_version' => 'readiness-validation.v1',
            'status' => 'ready',
            'ready' => true,
            'readiness_id' => $readinessId,
            'project_id' => $index->projectId(),
            'project_revision' => $index->revision(),
            'client_session_id' => $sessionId,
            'module_inventory_hash' => $snapshot['module_inventory_hash'],
            'documents_hash' => $snapshot['documents_hash'],
            'documents' => $snapshot['documents'],
            'refreshed' => $refreshed,
            'changed_paths' => $indexResult['changed_paths'] ?? [],
            'deferred_refresh' => (bool) ($indexResult['deferred_refresh'] ?? false),
            'index_refresh' => is_array($indexResult['index_refresh'] ?? null)
                ? $indexResult['index_refresh']
                : ['mode' => 'unknown'],
            'validated_at' => $record['validated_at'],
        ];
    }

    /** @param array<string,mixed> $input
     *  @return array<string,mixed>
     */
    /** @param array<string,mixed> $snapshot
     *  @param array<string,mixed> $indexResult
     *  @return array<string,mixed>
     */
    private function recordReady(
        ProjectIndex $index,
        string $sessionId,
        array $snapshot,
        array $indexResult,
        ?string $existingId,
    ): array {
        $readinessId = $existingId ?? Ids::make('ready');
        $record = [
            'readiness_id' => $readinessId,
            'project_id' => $index->projectId(),
            'repository' => $index->root(),
            'client_session_id' => $sessionId,
            'project_revision' => $index->revision(),
            'module_inventory_hash' => $snapshot['module_inventory_hash'],
            'documents_hash' => $snapshot['documents_hash'],
            'snapshot_hash' => $snapshot['snapshot_hash'],
            'documents' => $snapshot['documents'],
            'module_count' => count($snapshot['modules']),
            'validated_at' => Clock::now(),
        ];
        $this->readiness[$readinessId] = $record;
        $this->boundSessions();

        return $this->fitPreparePayload([
            'schema_version' => 'project-readiness.v1',
            'status' => 'ready',
            'ready' => true,
            'readiness_id' => $readinessId,
            'project_id' => $index->projectId(),
            'repository' => $index->root(),
            'project_revision' => $index->revision(),
            'client_session_id' => $sessionId,
            'module_count' => count($snapshot['modules']),
            'knowledge_unit_count' => count($snapshot['modules']),
            'modules' => $this->compactModulesHotPath($snapshot['modules']),
            'modules_path_template' => 'app/code/{Vendor}/{Module}',
            'module_inventory_hash' => $snapshot['module_inventory_hash'],
            'documents_hash' => $snapshot['documents_hash'],
            'document_count' => count($snapshot['documents']),
            'freshness' => $indexResult['freshness'] ?? 'unknown',
            'deferred_refresh' => (bool) ($indexResult['deferred_refresh'] ?? false),
            'index' => [
                'refresh' => is_array($indexResult['index_refresh'] ?? null)
                    ? $indexResult['index_refresh']
                    : ['mode' => 'unknown'],
            ],
            'gate' => [
                'development_allowed' => true,
                'required_on_every_tool' => ['readiness_id', 'client_session_id'],
                'development_branch' => FrameworkBranchGuard::DEVELOPMENT_BRANCH,
                'release_branch' => FrameworkBranchGuard::RELEASE_BRANCH,
            ],
            'git' => [
                'branch' => FrameworkBranchGuard::DEVELOPMENT_BRANCH,
                'development_branch' => FrameworkBranchGuard::DEVELOPMENT_BRANCH,
                'release_branch' => FrameworkBranchGuard::RELEASE_BRANCH,
            ],
            'validated_at' => $record['validated_at'],
            'agent_guidance' => $this->compactGuidanceHotPath([
                'session_startup_notices' => GuidanceWorkflowCatalog::sessionStartupNotices(),
                'hard_constraints' => HardConstraintsCatalog::package(),
                'host_codex_delegation' => HardConstraintsCatalog::hostCodexDelegation(),
                'learning_conflicts' => $this->learningConflicts($index->projectId()),
                'feature_delivery_urls' => GuidanceWorkflowCatalog::featureDeliveryUrls(),
                'closeout_delivery_reminder' => GuidanceWorkflowCatalog::closeoutDeliveryReminder(),
                'mcp_skills' => $this->compactSkillPolicy(McpSkillCatalog::policy($index->root())),
                'workflow_doc' => HardConstraintsCatalog::AUTHORITATIVE_WORKFLOW_DOC,
                'hard_rules_index' => HardConstraintsCatalog::AUTHORITATIVE_DOC,
                'read_next' => [
                    'agent_guidance.hard_constraints',
                    'agent_guidance.host_codex_delegation',
                    'agent_guidance.learning_conflicts',
                    'agent_guidance.mcp_skills',
                    'resolve_task_context',
                    'resolve_skill',
                    'agent_guidance.feature_delivery_urls',
                    'agent_guidance.closeout_delivery_reminder',
                ],
            ]),
        ], self::PREPARE_HOT_PATH_TOKEN_BUDGET);
    }

    /** @param array<string,mixed> $policy @return array<string,mixed> */
    private function compactSkillPolicy(array $policy): array
    {
        unset($policy['engineering_team_bundle']);
        $policy['task_detail_via'] = ['resolve_task_context', 'resolve_skill', 'get_skill'];

        return $policy;
    }

    /**
     * 热路径投影：prepare_project 是会话第一调用，载荷必须能内联进宿主上下文。
     *
     * 全量 mcp-skills.v1 + HC-SL 包体 + 模块清单约 160KB（≈40k tokens），Host 会按
     * MAX_MCP_OUTPUT_TOKENS（~25k）截断成文件，Agent 反而读不到规则。这里只压缩
     * **重复与可从工具再取**的字段，任何规范文本（instructions / formula / gloss_zh /
     * bundle 规则 id 与触发词）都原样保留；正文仍由 policy()/package() 提供。
     *
     * - catalog：只留 workflow 索引行（skill_id+name）；module_doc 索引走 resolve_skill(list_all=true)
     * - commands：去 description/triggers 长文，保留 title/path
     * - greeting：不再内嵌 workflow_preview/commands 副本，改为指针
     * - bundles：只留路由所需字段，required_actions/forbid 正文走 get_skill
     * - legend：{gloss_zh,rule_ids} → gloss 字符串（rule_ids 可由 resolve_task_context 取）
     * - rules/operational：去 cluster（集群可由 rule id 推得）
     * - feature_delivery_urls / closeout_delivery_reminder：长文归指针，闭环标记保留
     * - host_codex_delegation：HC-SL 包内那份是重复指针，guidance 层全文保留
     *
     * @param array<string,mixed> $guidance
     * @return array<string,mixed>
     */
    private function compactGuidanceHotPath(array $guidance): array
    {
        $guidance['mcp_skills'] = $this->compactSkillPolicyHotPath(
            is_array($guidance['mcp_skills'] ?? null) ? $guidance['mcp_skills'] : []
        );

        $hardConstraints = is_array($guidance['hard_constraints'] ?? null) ? $guidance['hard_constraints'] : [];
        if ($hardConstraints !== []) {
            if (is_array($hardConstraints['legend'] ?? null)) {
                // formula 已指针化，legend 仅作符号释义参考；紧凑为单串。
                $pairs = [];
                foreach ($hardConstraints['legend'] as $atom => $row) {
                    $gloss = is_array($row) ? (string) ($row['gloss_zh'] ?? '') : (string) $row;
                    if ($gloss !== '') {
                        $pairs[] = $atom . '=' . $gloss;
                    }
                }
                $hardConstraints['legend'] = implode('; ', $pairs);
            }
            foreach (['rules', 'mcp_operational'] as $slot) {
                if (!is_array($hardConstraints[$slot] ?? null)) {
                    continue;
                }
                // formula 指针化（用户裁决 2026-12-12）：热路径只发 id + gloss_zh。
                // gloss_zh 已是该规则的中文完整语义；formula 精确逻辑式按需经
                // resolve_task_context.hard_constraint_ids / expand 取。
                $hardConstraints[$slot] = array_values(array_map(
                    static fn (array $rule): array => [
                        'id' => (string) ($rule['id'] ?? ''),
                        'gloss_zh' => (string) ($rule['gloss_zh'] ?? ''),
                    ],
                    array_filter($hardConstraints[$slot], 'is_array'),
                ));
            }
            $hardConstraints['formula_via'] = 'resolve_task_context.hard_constraint_ids（formula 精确逻辑式按需展开）';
            unset($hardConstraints['host_codex_delegation']);
            $guidance['hard_constraints'] = $hardConstraints;
        }

        $deliveryUrls = is_array($guidance['feature_delivery_urls'] ?? null) ? $guidance['feature_delivery_urls'] : [];
        if ($deliveryUrls !== []) {
            $guidance['feature_delivery_urls'] = [
                'schema' => 'feature-delivery-urls.pointer.v1',
                'rule_id' => 'feature_delivery_urls',
                'expand_via' => 'resolve_task_context',
                'authoritative_doc' => $deliveryUrls['authoritative_doc'] ?? null,
                'authoritative_index' => $deliveryUrls['authoritative_index'] ?? null,
                'default_local_host' => $deliveryUrls['default_local_host'] ?? null,
                'note' => 'link_format / examples / forbidden patterns 全文走 resolve_task_context 或权威文档',
            ];
        }

        $closeout = is_array($guidance['closeout_delivery_reminder'] ?? null) ? $guidance['closeout_delivery_reminder'] : [];
        if ($closeout !== []) {
            $guidance['closeout_delivery_reminder'] = [
                'schema' => 'closeout-delivery-reminder.pointer.v1',
                'expand_via' => 'resolve_task_context',
                'section_title' => $closeout['section_title'] ?? null,
                'required_flags' => array_filter($closeout, 'is_bool'),
                'note' => 'summary_zh/en、forbidden、browser 顺序全文走 resolve_task_context / closeout_requires_huishen',
            ];
        }

        return $guidance;
    }

    /**
     * @param array<string,mixed> $policy
     * @return array<string,mixed>
     */
    private function compactSkillPolicyHotPath(array $policy): array
    {
        if ($policy === []) {
            return $policy;
        }

        $workflow = [];
        $moduleDocCount = 0;
        foreach ((array) ($policy['catalog'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (($row['kind'] ?? '') === 'workflow') {
                // surface_id 与 skill_id 在本仓 100% 相同，只留 skill_id；
                // name 由 resolve_skill/get_skill 返回，热路径只做可发现性索引。
                $workflow[] = (string) ($row['skill_id'] ?? '');
                continue;
            }
            ++$moduleDocCount;
        }
        $policy['catalog'] = $workflow;
        $policy['catalog_counts'] = [
            'total' => count($workflow) + $moduleDocCount,
            'workflow' => count($workflow),
            'module_doc' => $moduleDocCount,
            'module_doc_index_via' => 'resolve_skill(list_all=true) or task=提取技能',
        ];

        $commands = [];
        foreach ((array) ($policy['commands'] ?? []) as $command) {
            if (!is_array($command)) {
                continue;
            }
            $title = (string) ($command['title'] ?? '');
            if ($title !== '') {
                $commands[$title] = (string) ($command['path'] ?? '');
            }
        }
        $policy['commands'] = $commands;
        $policy['commands_note'] = 'title=>path 映射；triggers/description/command_id 全文走 resolve_skill(list_all=true)';

        $greeting = is_array($policy['greeting'] ?? null) ? $policy['greeting'] : [];
        $policy['greeting'] = [
            'schema_version' => $greeting['schema_version'] ?? 'mcp-greeting-catalog.v1',
            'when' => $greeting['when'] ?? ['hi', '你好', 'hello', '提取技能', 'list skills'],
            'workflow_preview_from' => 'agent_guidance.mcp_skills.catalog',
            'commands_from' => 'agent_guidance.mcp_skills.commands',
            'module_doc_count' => $greeting['module_doc_count'] ?? $moduleDocCount,
            'how_to_load_from' => 'agent_guidance.mcp_skills.fetch',
            'note' => $greeting['note'] ?? 'Greeting: print catalog + commands + module_doc_count; bodies via get_skill.',
        ];

        $bundleKeys = [
            'rule_id', 'hard_trigger', 'mcp', 'required_when', 'triggers',
            'command_path', 'child_command_path', 'i18n_command_path',
            'methodology_path', 'review_checklist_path',
            'host_skill', 'child_host_skill', 'image_host_skill', 'i18n_host_skill',
            'skill_id', 'host_alias', 'clarify_rule_id', 'clarify_skill_id',
            'acceptance_rule_id', 'closeout_rule_id', 'loop',
        ];
        $hasCompactBundle = false;
        foreach (['feature_skill_bundle', 'css_or_theme_skill_bundle', 'image_attachment_shentu_bundle',
                  'ui_driven_development_bundle', 'product_optimize_detail_suite_bundle',
                  'blog_article_methodology_bundle'] as $bundleKey) {
            $bundle = $policy[$bundleKey] ?? null;
            if (!is_array($bundle)) {
                continue;
            }
            $compact = [];
            foreach ($bundleKeys as $field) {
                if (array_key_exists($field, $bundle)) {
                    $compact[$field] = $bundle[$field];
                }
            }
            if (is_array($bundle['required'] ?? null)) {
                $compact['required_skills'] = array_values(array_filter(array_map(
                    static fn (array $requirement): string => (string) ($requirement['mcp_skill_id'] ?? $requirement['host_skill'] ?? ''),
                    array_filter($bundle['required'], 'is_array'),
                )));
            }
            $policy[$bundleKey] = $compact;
            $hasCompactBundle = true;
        }
        if ($hasCompactBundle) {
            $policy['bundle_bodies_via'] = 'get_skill / resolve_task_context（required_actions / forbid 全文不在热路径）';
        }

        $extract = is_array($policy['extract_skills_command'] ?? null) ? $policy['extract_skills_command'] : [];
        if ($extract !== []) {
            $policy['extract_skills_command'] = array_intersect_key(
                $extract,
                array_flip(['triggers', 'path'])
            );
        }

        return $policy;
    }

    /**
     * 模块清单热路径投影：只留模块名（Vendor_Module）。
     *
     * 实测本仓 131 个模块的 path 100% 等于 app/code/{Vendor}/{Module}，可由 name 无损推出；
     * type（runtime_module / composer_package）不参与任何 MCP 后续调用。清单条数与顺序不变。
     *
     * @param list<array<string,mixed>> $modules
     * @return list<string>
     */
    private function compactModulesHotPath(array $modules): array
    {
        return array_values(array_map(
            static fn (array $module): string => (string) ($module['name'] ?? ''),
            array_filter($modules, 'is_array'),
        ));
    }

    /**
     * prepare_project 热路径体积守卫：超预算时逐级降级（只降可再取的内容，
     * 规范文本最后才动），并在 payload 中如实报告 token_usage。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function fitPreparePayload(array $payload, int $budget): array
    {
        // 宿主 MAX_MCP_OUTPUT_TOKENS 按 token 计：CJK 最坏可到 1.5 token/字，拉丁约 1/3.5 token/字符。
        // 取最坏口径估算，宁可在守卫里多降一级，也不让宿主直接截断成磁盘文件。
        $estimate = static function (array $body): int {
            $encoded = Json::encode($body);
            $cjk = preg_match_all('/[\x{3000}-\x{9fff}\x{ff00}-\x{ffef}]/u', $encoded) ?: 0;
            $latin = mb_strlen($encoded, 'UTF-8') - $cjk;

            return (int) ceil($cjk * 1.5 + $latin / 3.5);
        };
        $steps = [
            'skill_bundles' => static function (array &$body): void {
                $skills = $body['agent_guidance']['mcp_skills'] ?? null;
                if (!is_array($skills)) {
                    return;
                }
                foreach ($skills as $key => $value) {
                    if (is_string($key) && str_ends_with($key, '_bundle') && is_array($value)) {
                        $skills[$key] = array_intersect_key(
                            $value,
                            array_flip(['rule_id', 'hard_trigger', 'mcp', 'command_path', 'skill_id', 'host_alias'])
                        );
                    }
                }
                $body['agent_guidance']['mcp_skills'] = $skills;
            },
            'skill_commands' => static function (array &$body): void {
                $skills = $body['agent_guidance']['mcp_skills'] ?? null;
                if (!is_array($skills) || !is_array($skills['commands'] ?? null)) {
                    return;
                }
                $skills['commands'] = array_values(array_map(
                    static fn (array $command): array => ['title' => (string) ($command['title'] ?? '')],
                    array_filter($skills['commands'], 'is_array'),
                ));
                $skills['commands_note'] = 'title + path/triggers 全文走 resolve_skill(list_all=true)';
                $body['agent_guidance']['mcp_skills'] = $skills;
            },
            'hard_constraints_preamble' => static function (array &$body): void {
                $hardConstraints = $body['agent_guidance']['hard_constraints'] ?? null;
                if (is_array($hardConstraints) && isset($hardConstraints['preamble'])) {
                    $hardConstraints['preamble_note'] = 'P0 排序与权威指针见 mcpInstructions 与 AI硬规则索引.md';
                    unset($hardConstraints['preamble']);
                    $body['agent_guidance']['hard_constraints'] = $hardConstraints;
                }
            },
            'skill_instructions' => static function (array &$body): void {
                $skills = $body['agent_guidance']['mcp_skills'] ?? null;
                if (is_array($skills) && is_array($skills['instructions'] ?? null)) {
                    $skills['instructions'] = array_values(array_filter(
                        $skills['instructions'],
                        static fn (mixed $line): bool => is_string($line) && mb_strlen($line, 'UTF-8') <= 260
                    ));
                    $skills['instructions_note'] = 'HARD 调用纪律全文：get_skill / resolve_task_context';
                    $body['agent_guidance']['mcp_skills'] = $skills;
                }
            },
        ];

        $payload['token_usage'] = [
            'budget' => $budget,
            'estimated' => $estimate($payload),
            'estimate_method' => 'cjk_chars*1.5 + latin_chars/3.5',
            'scope' => 'prepare_project_hot_path',
            'downgrades' => [],
            'budget_exceeded' => false,
        ];
        foreach ($steps as $name => $step) {
            if ($estimate($payload) <= $budget) {
                break;
            }
            $step($payload);
            $payload['token_usage']['downgrades'][] = $name;
        }
        $payload['token_usage']['estimated'] = $estimate($payload);
        $payload['token_usage']['budget_exceeded'] = $payload['token_usage']['estimated'] > $budget;

        return $payload;
    }

    /** @return array<string, mixed> */
    private function learningConflicts(string $projectId): array
    {
        $store = null;
        try {
            $store = new Store($this->config);
            $report = $store->learningConflictReport($projectId);
            $report['schema_version'] = 'learning-conflicts.v1';
            $report['policy'] = 'session_learning_knowledge_conflict_gate';
            $report['agent_action'] = $report['user_decision_required']
                ? 'STOP_AND_REPORT_FOR_USER_DECISION'
                : 'none';
            // HARD: user must be able to adjudicate from the chat text alone (not IDs/counts).
            $report['user_facing_report_required'] = (bool) ($report['user_decision_required'] ?? false);
            $report['user_facing_report_schema'] = [
                'per_conflict' => [
                    'topic' => '争议主题（一句白话）',
                    'side_a' => '甲方主张：标题 + reusable_rule 白话（可附 experience_id）',
                    'side_b' => '乙方主张：同上',
                    'why_flagged' => '为何冲突：真对立 / 近重复误配 / 与当前任务相撞',
                    'impact' => '选 A 或 B 的影响',
                    'options_and_recommendation' => '≥2 可执行选项 + 推荐',
                ],
                'forbid' => [
                    'only_ids',
                    'only_counts',
                    'bare_有冲突请裁决',
                ],
            ];
            $report['agent_report_instruction'] = $report['user_decision_required']
                ? '向用户汇报学习冲突时必须按 user_facing_report_schema 逐条说清楚主张与选项；禁止只丢 contradiction_id / experience_id 或 contested 计数。'
                : 'none';

            return $report;
        } catch (Throwable) {
            return [
                'schema_version' => 'learning-conflicts.v1',
                'project_id' => $projectId,
                'contested_count' => 0,
                'open_conflict_count' => 0,
                'contested' => [],
                'contradictions' => [],
                'user_decision_required' => false,
                'policy' => 'session_learning_knowledge_conflict_gate',
                'agent_action' => 'none',
                'unavailable' => true,
            ];
        } finally {
            if ($store instanceof Store) {
                $store->close();
            }
        }
    }

    /** @return array<string,mixed> */
    private function refreshIndex(ProjectIndex $index, array $paths = [], bool $force = true): array
    {
        try {
            $this->healAbandonedIndexing($index);
            $interval = $this->config->duration('index.refresh_interval');
            $state = $index->state();
            $lastCompletedAt = strtotime((string) ($state['last_completed_at'] ?? '')) ?: 0;
            $persistedCurrent = (string) ($state['phase'] ?? '') === 'idle'
                && (string) ($state['freshness'] ?? '') === 'current'
                && $lastCompletedAt > 0
                && $interval > 0
                && time() - $lastCompletedAt < $interval;
            $fullRefresh = $force || $index->revision() === 0 || !$persistedCurrent;
            $targetPaths = [];
            foreach ($paths as $path) {
                try {
                    $index->absolutePath($path);
                } catch (Throwable) {
                    // The requested tool reports invalid selectors without invalidating readiness.
                    continue;
                }
                $targetPaths[] = $path;
            }
            $paths = $targetPaths;
            $indexer = new ProjectIndexer($index, $this->config, $this->runner);
            if ($fullRefresh && $index->revision() > 0) {
                // Interactive STDIO must not block on whole-repo incremental refresh.
                // Do NOT setState() here: committing metadata on multi-GB indexes can fsync for tens of seconds.
                $schedule = IndexRefreshScheduler::scheduleFromStdio($this->config, $index->root());
                $changedPaths = [];
                $errors = [];
                if ($paths !== []) {
                    // Keep path-bounded sync for readiness document edits; whole-repo stays deferred.
                    $targetResult = $indexer->indexPaths($paths);
                    $changedPaths = is_array($targetResult['changed_paths'] ?? null)
                        ? Text::uniqueStrings($targetResult['changed_paths'])
                        : [];
                    $errors = is_array($targetResult['errors'] ?? null)
                        ? Text::uniqueStrings($targetResult['errors'], false)
                        : [];
                }

                return [
                    'freshness' => $errors === [] ? 'stale' : 'partial',
                    'changed_paths' => $changedPaths,
                    'errors' => $errors,
                    'deferred_refresh' => true,
                    'index_refresh' => [
                        'mode' => $paths === [] ? 'deferred' : 'deferred_plus_sync_paths',
                        'schedule' => $schedule,
                    ],
                ];
            }
            if ($fullRefresh) {
                $result = $indexer->index(['mode' => 'full']);
                if ($paths !== []) {
                    // Periodic discovery uses stat shortcuts; explicit targets still need hashes.
                    $targetResult = $indexer->indexPaths($paths);
                    $result['changed_paths'] = array_merge($result['changed_paths'] ?? [], $targetResult['changed_paths'] ?? []);
                    $result['errors'] = array_merge($result['errors'] ?? [], $targetResult['errors'] ?? []);
                    // index.enabled=false may omit top-level freshness; each ?? left operand must be isset-safe.
                    $result['freshness'] = ($targetResult['freshness'] ?? null)
                        ?? ($result['freshness'] ?? null)
                        ?? ($targetResult['status']['freshness'] ?? null)
                        ?? ($result['status']['freshness'] ?? null)
                        ?? 'unknown';
                }
                $result['index_refresh'] = ['mode' => 'sync'];
            } elseif ($paths !== []) {
                // Explicit paths are content-hashed even for same-size/same-mtime edits.
                $result = $indexer->indexPaths($paths);
                $result['index_refresh'] = ['mode' => 'sync_paths'];
            } else {
                return [
                    'freshness' => $index->state()['freshness'] ?? 'current',
                    'changed_paths' => [],
                    'errors' => [],
                    'deferred_refresh' => false,
                    'index_refresh' => ['mode' => 'reuse'],
                ];
            }
        } catch (Throwable $exception) {
            return [
                'freshness' => 'stale',
                'changed_paths' => [],
                'errors' => [Text::truncate($exception->getMessage(), 1_000)],
                'deferred_refresh' => false,
                'index_refresh' => ['mode' => 'error'],
            ];
        }
        $errors = is_array($result['errors'] ?? null) ? Text::uniqueStrings($result['errors'], false) : [];

        return [
            'freshness' => (string) ($result['freshness'] ?? 'unknown'),
            'changed_paths' => is_array($result['changed_paths'] ?? null)
                ? Text::uniqueStrings($result['changed_paths'])
                : [],
            'errors' => $errors,
            'deferred_refresh' => false,
            'index_refresh' => is_array($result['index_refresh'] ?? null)
                ? $result['index_refresh']
                : ['mode' => 'sync'],
        ];
    }

    private function healAbandonedIndexing(ProjectIndex $index): void
    {
        // Intentionally no-op on the interactive path. Writing project.sqlite metadata on multi-GB
        // indexes can block STDIO for tens of seconds in commit/fsync. ProjectIndexer heals
        // abandoned phase=indexing after it acquires the exclusive index lock.
    }

    /** @return array<string,mixed> */
    private function snapshot(ProjectIndex $index): array
    {
        $codeRoot = $index->root() . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'code';
        if (!is_dir($codeRoot) || is_link($codeRoot)) {
            throw new RuntimeException('Expected project module directory app/code is missing or unsafe.');
        }
        $modules = [];
        $documents = [];
        $missing = [];
        $conflicts = [];
        foreach (scandir($codeRoot) ?: [] as $vendor) {
            if ($vendor === '.' || $vendor === '..') {
                continue;
            }
            $vendorRoot = $codeRoot . DIRECTORY_SEPARATOR . $vendor;
            if (!is_dir($vendorRoot) || is_link($vendorRoot)) {
                continue;
            }
            foreach (scandir($vendorRoot) ?: [] as $module) {
                if ($module === '.' || $module === '..') {
                    continue;
                }
                $moduleRoot = $vendorRoot . DIRECTORY_SEPARATOR . $module;
                if (!is_dir($moduleRoot) || is_link($moduleRoot)) {
                    continue;
                }
                // Inventory only real modules: register.php runtime modules, or
                // composer packages. Accidental trees (e.g. app/code/var/process from
                // bad path joins) must not trigger three-doc auto-repair.
                if (!$this->isInventoriableModuleRoot($moduleRoot)) {
                    continue;
                }
                $relativeRoot = 'app/code/' . $vendor . '/' . $module;
                $moduleName = $vendor . '_' . $module;
                $hasRegister = is_file($moduleRoot . DIRECTORY_SEPARATOR . 'register.php');
                $type = is_file($moduleRoot . DIRECTORY_SEPARATOR . 'composer.json') && !$hasRegister
                    ? 'composer_package'
                    : 'runtime_module';
                $modules[] = [
                    'name' => $moduleName,
                    'path' => $relativeRoot,
                    'type' => $type,
                ];
                foreach (self::REQUIRED_DOCUMENTS as $filename) {
                    $relative = $relativeRoot . '/doc/' . $filename;
                    $absolute = $moduleRoot . DIRECTORY_SEPARATOR . 'doc' . DIRECTORY_SEPARATOR . $filename;
                    if (!is_file($absolute) || is_link($absolute)) {
                        $missing[] = [
                            'module' => $moduleName,
                            'path' => $relative,
                            'document' => $filename,
                        ];
                        continue;
                    }
                    $content = file_get_contents($absolute);
                    if ($content === false) {
                        throw new RuntimeException('Unable to read module document: ' . $relative);
                    }
                    $documents[$relative] = 'sha256:' . hash('sha256', $content);
                    if (preg_match('/^(?:<{7}|={7}|>{7})(?:\s|$)/m', $content) === 1) {
                        $conflicts[] = ['path' => $relative, 'reason' => 'merge_conflict_marker'];
                    }
                    [, $secretCount] = Redactor::string($content);
                    if ($secretCount > 0) {
                        $conflicts[] = ['path' => $relative, 'reason' => 'credential_shaped_content'];
                    }
                }
            }
        }
        usort($modules, static fn (array $left, array $right): int => $left['path'] <=> $right['path']);
        ksort($documents, SORT_STRING);
        usort($missing, static fn (array $left, array $right): int => $left['path'] <=> $right['path']);
        usort($conflicts, static fn (array $left, array $right): int => ($left['path'] <=> $right['path']) ?: ($left['reason'] <=> $right['reason']));
        $moduleHash = Ids::hash(Json::canonical($modules));
        $documentsHash = Ids::hash(Json::canonical($documents));

        return [
            'modules' => $modules,
            'documents' => $documents,
            'missing_documents' => $missing,
            'conflicts' => $conflicts,
            'module_inventory_hash' => $moduleHash,
            'documents_hash' => $documentsHash,
            'snapshot_hash' => Ids::hash(Json::canonical([
                'modules' => $moduleHash,
                'documents' => $documentsHash,
                'missing' => $missing,
                'conflicts' => $conflicts,
            ])),
        ];
    }

    /**
     * True when a directory under app/code/{Vendor}/{Module} is a real module root.
     *
     * Runtime modules carry register.php; composer packages may carry only composer.json.
     * Bare directories (runtime leftovers, mistaken path joins) are ignored.
     */
    private function isInventoriableModuleRoot(string $moduleRoot): bool
    {
        return is_file($moduleRoot . DIRECTORY_SEPARATOR . 'register.php')
            || is_file($moduleRoot . DIRECTORY_SEPARATOR . 'composer.json');
    }

    /** @param array<string,mixed> $snapshot
     *  @return array<string,mixed>
     */
    private function createRepairBundle(ProjectIndex $index, string $sessionId, array $snapshot): array
    {
        $operations = [];
        foreach ($snapshot['missing_documents'] as $missing) {
            $operations[] = [
                'kind' => 'create_file',
                'path' => (string) $missing['path'],
                'expected_state' => 'missing',
                'content' => $this->documentTemplate(
                    (string) $missing['module'],
                    (string) $missing['document'],
                ),
            ];
        }
        $bundleId = Ids::deterministic('repair', Json::canonical([
            'project_id' => $index->projectId(),
            'client_session_id' => $sessionId,
            'snapshot_hash' => $snapshot['snapshot_hash'],
            'operations' => $operations,
        ]));
        $stored = [
            'schema_version' => 'project-repair-bundle.v1',
            'bundle_id' => $bundleId,
            'project_id' => $index->projectId(),
            'client_session_id' => $sessionId,
            'snapshot_hash' => $snapshot['snapshot_hash'],
            'operations' => $operations,
            'write_authorized' => true,
            'modifies_existing_files' => false,
        ];
        $this->repairBundles[$bundleId] = $stored;
        $this->boundSessions();

        return $stored;
    }

    private function documentTemplate(string $module, string $document): string
    {
        return match ($document) {
            'README.md' => "# {$module}\n\n## 模块定位\n\n本文件由 `prepare_project` 的自动修复流程创建。模块能力以当前源码、测试和后续人工维护的专题文档为准。\n\n## 知识维护约定\n\n- 长期事实写入本模块 `doc/`。\n- 不在本文复制全局规则或客户端规则。\n- 无法由当前证据确认的行为必须标记待确认。\n",
            '需求.md' => "# {$module} 需求\n\n## 当前需求\n\n- 保持模块现有公开行为；新增或变更需求须在实现前记录于此。\n\n## 待确认\n\n- 当前未从缺失文档中恢复出可证明的历史需求。\n",
            '开发日志.md' => "# {$module} 开发日志\n\n## 文档初始化\n\n- 由 MCP 自动修复流程补齐文档契约。\n- 本记录不推断或补造模块历史；后续变更应记录版本、范围与验证证据。\n",
            default => throw new RuntimeException('Unsupported required document: ' . $document),
        };
    }

    /** @param array<string,mixed> $input */
    private function sessionId(array $input): string
    {
        $sessionId = trim((string) ($input['client_session_id'] ?? ''));
        if ($sessionId === '' || strlen($sessionId) > 160 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D', $sessionId) !== 1) {
            throw new ToolException(
                'CLIENT_SESSION_REQUIRED',
                'client_session_id is required and must be a stable 1-160 character session identifier.',
            );
        }

        return $sessionId;
    }

    private function boundSessions(): void
    {
        while (count($this->readiness) > self::MAX_SESSIONS) {
            $key = array_key_first($this->readiness);
            if (!is_string($key)) {
                break;
            }
            unset($this->readiness[$key]);
        }
        while (count($this->repairBundles) > self::MAX_SESSIONS) {
            $key = array_key_first($this->repairBundles);
            if (!is_string($key)) {
                break;
            }
            unset($this->repairBundles[$key]);
        }
    }

    /** @param array<string,mixed> $details
     *  @return array<string,mixed>
     */
    private function blocked(ProjectIndex $index, string $code, string $message, array $details = []): array
    {
        return [
            'schema_version' => 'project-readiness.v1',
            'status' => 'blocked',
            'ready' => false,
            'project_id' => $index->projectId(),
            'repository' => $index->root(),
            'project_revision' => $index->revision(),
            'blocker' => [
                'code' => $code,
                'message' => Text::truncate($message, 1_000),
                'details' => $details,
            ],
            'gate' => [
                'development_allowed' => false,
                'next_action' => 'Resolve the reported blocker, then call prepare_project again.',
            ],
            'checked_at' => Clock::now(),
        ];
    }
}
