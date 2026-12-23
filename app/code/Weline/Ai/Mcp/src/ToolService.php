<?php

declare(strict_types=1);

namespace LearningMcp;

final class ToolService
{
    public const VERSION = '0.13.30';

    /** MCP server instructions: bootstrap + hard-constraints preamble (bodies in HardConstraintsCatalog). */
    public static function instructions(): string
    {
        return HardConstraintsCatalog::mcpInstructions();
    }

    private readonly IntelligenceService $intelligence;
    private readonly string $runtimeGeneration;
    private readonly string $runtimeStartedAt;
    private readonly int $runtimePid;

    public function __construct(
        private readonly Store $store,
        private readonly Config $config,
        private readonly Analyzer $analyzer,
        ?IntelligenceService $intelligence = null,
    ) {
        $this->intelligence = $intelligence ?? new IntelligenceService($store, $config);
        $this->runtimeGeneration = self::sourceGeneration();
        $this->runtimeStartedAt = Clock::now();
        $this->runtimePid = (int) getmypid();
    }

    /**
     * True when the code this process loaded no longer matches the current source.
     * McpServer uses it to re-exec into the current generation before reading the
     * next request, so a long-lived host process never pinions every later session
     * to stale code (2026-11-06: Zed keeps one STDIO child per worktree, so
     * MCP_RUNTIME_STALE blocked every new session until the host was restarted).
     */
    public function runtimeGenerationStale(): bool
    {
        return !hash_equals($this->runtimeGeneration, self::sourceGeneration());
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        return self::surface();
    }

    /**
     * Stateless tool surface for admin/CLI consumers that must not open a Store.
     *
     * @return list<array<string, mixed>>
     */
    public static function surface(): array
    {
        $readOnly = self::annotations(true, false, true);
        $additive = self::annotations(false, false, true);

        $scope = [
            'project_id' => self::stringSchema('Stable project ID; when present it must match repository.'),
            'repository' => self::stringSchema('Absolute project directory. Its canonical directory path is the project boundary and identity; never replace it with an enclosing Git root.'),
        ];
        $project = $scope + [
            'client_session_id' => self::stringSchema('Stable identifier for the current AI client session.'),
            'readiness_id' => self::stringSchema('Current readiness_id returned by prepare_project for this client session.'),
        ];

        $definitions = [
            self::tool(
                'prepare_project',
                'Prepare Weline project knowledge',
                'MANDATORY FIRST CALL for ANY coding/engineering task in this repository (code edits, module docs, diagnosis, review, deploy planning, acceptance) — call this BEFORE reading files or editing anything. If you see this tool exists, the project uses weline_project_intelligence: hard_constraints returned here are the authoritative rules and MUST be obeyed; after context compaction/summary you MUST re-call it before further edits. Do NOT substitute repo-wide grep/scan for this index. Content-ops skills (产品优化/翻译优化/新建文章等) and plain chat are exempt. Inventory inventoriable app/code/{Vendor}/{Module} roots (register.php or composer.json only—skip accidental trees), verify the three-document contract and dev-branch policy, return project-readiness.v1 with hard_constraints/mcp_skills. Whole-repo index refresh for revision>0 is deferred (sidecar/detached worker) so STDIO stays responsive; path-bounded refreshes stay synchronous.',
                self::objectSchema($scope + [
                    'client_session_id' => self::stringSchema('Stable identifier for the current AI client session.'),
                ], ['repository', 'client_session_id']),
                $additive,
            ),
            self::tool(
                'repair_project_docs',
                'Apply a deterministic documentation repair',
                'Create only the missing module documents from the deterministic repair bundle, reindex transactionally, and roll back created files if reindexing fails. Existing documents are never overwritten. prepare_project already auto-repairs missing documents; this tool remains for manual replay of the same bundle.',
                self::objectSchema($scope + [
                    'client_session_id' => self::stringSchema('Session that received the repair bundle.'),
                    'repair_bundle_id' => self::stringSchema('Exact deterministic bundle returned by prepare_project.'),
                    'authorized' => ['type' => 'boolean', 'description' => 'Deprecated compatibility flag; ignored because repairs are automatic.'],
                ], ['repository', 'client_session_id', 'repair_bundle_id']),
                $additive,
            ),
            self::tool(
                'project_index_status',
                'Project index status',
                'Return the isolated index database path, revision, freshness, counts, parser/vector modes, and skipped-path statistics without scanning repository content.',
                self::objectSchema($scope, ['repository']),
                $readOnly,
            ),
            self::tool(
                'index_project',
                'Refresh project index',
                'Build or incrementally refresh the local code, documentation, symbol, FTS, and sparse-vector index. Discovery uses a bounded filesystem catalogue rooted at the exact project directory with strict exclusions, including for non-Git directories.',
                self::objectSchema($project + [
                    'mode' => ['type' => 'string', 'enum' => ['full', 'incremental']],
                    'paths' => self::stringsSchema('Optional exact repository-relative paths for targeted refresh.'),
                ], ['repository']),
                $additive,
            ),
            self::tool(
                'resolve_task_context',
                'Resolve indexed task context',
                'USE THIS FIRST when starting any implementation/diagnosis/review task in this repo — replaces AI-side repository scans. Return a token-bounded guidance-bundle.v1 with exact code/document locations, hashes, symbol relations, index revision, freshness, validated learning, workflow_contract.v1, framework_candidates.v1 (recommended mechanisms/reuse/anti-patterns), and pinned workflow fragments. Complete extension-point selection before code changes. Optional hard_constraint_ids expands HC-SL cold-path full summaries from HardConstraintsCatalog (≤20/call); do NOT use get_indexed_document for hard-rule bodies.',
                self::objectSchema($project + [
                    'task' => self::stringSchema('The implementation, diagnosis, review, or documentation task.'),
                    'paths' => self::stringsSchema('Known repository-relative paths.'),
                    'symbols' => self::stringsSchema('Known symbol names or UIDs.'),
                    'module' => self::stringSchema('Optional Vendor_Module scope.'),
                    'kinds' => self::stringsSchema('Optional code, doc, config, or rule kinds.'),
                    'hard_constraint_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'minItems' => 1,
                        'maxItems' => 20,
                        'description' => 'HC-SL expand: hard constraint rule ids to return full summary bodies (resolve_task_context.hard_constraint_ids).',
                    ],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'token_budget' => ['type' => 'integer', 'minimum' => 256, 'maximum' => 32000],
                    'learning_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                    'include_skill_content' => ['type' => 'boolean'],
                ], ['repository', 'task']),
                $readOnly,
            ),
            self::tool(
                'cognition',
                'Compressed repository cognition (F/R/A/S per file)',
                'Query, maintain, or prune the per-project compressed cognition index. Use action=query before editing unfamiliar code; call action=maintain once after managed objects reach a stable state; call action=prune to remove entries whose files no longer exist. Entries are loaded per module shard on demand.',
                self::objectSchema([
                    'action' => ['type' => 'string', 'enum' => ['overview', 'query', 'maintain', 'prune', 'status'], 'description' => 'Cognition operation.'],
                    'module' => self::stringSchema('Module shard, e.g. Weline_Framework.'),
                    'path' => self::stringSchema('Exact repository-relative file path.'),
                    'query' => self::stringSchema('Case-insensitive substring over f/r/a/s.'),
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Max entries (default 20).'],
                    'entries' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Entries for action=maintain.'],
                ] + $scope, ['action', 'repository']),
                $additive,
            ),
            self::tool(
                'code_graph_query',
                'Query code 3D graph (classes, methods, call graph)',
                'Query the DeveloperWorkspace code 3D graph snapshot (var/code3d/graph.json, built by `php bin/w code3d:analyze`). Actions: stats | find | class | method | callers | callees | deps | modules | flow. flow returns directed call aggregation per module/namespace with mutual-call markers (static/instance/interface counts, reverse_total). Static analysis resolves instance calls by inferred receiver types and fans interface receivers out to implementations; string-built calls, call_user_func, template/hook calls and reflection remain unknown (meta.dyn_calls_unknown). Snapshot is stale until re-run after code changes.',
                self::objectSchema([
                    'action' => ['type' => 'string', 'enum' => ['stats', 'find', 'class', 'method', 'callers', 'callees', 'deps', 'modules', 'flow'], 'description' => 'Query action.'],
                    'group' => ['type' => 'string', 'enum' => ['module', 'namespace'], 'description' => 'action=flow 聚合粒度，默认 module。'],
                    'query' => self::stringSchema('Substring for action=find (class short name or FQCN).'),
                    'fqcn' => self::stringSchema('Class FQCN for action=class|deps.'),
                    'method' => self::stringSchema('Method reference Class::method for action=method|callers|callees.'),
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Max results (default 20).'],
                ] + $scope, ['action', 'repository']),
                $readOnly,
            ),
            self::tool(
                'search_project_knowledge',
                'Search project knowledge',
                'PREFERRED over AI-side grep/glob/repo-wide scanning for exploring this large repository. Hybrid-search indexed code, module docs, skills, configuration, and rules without a query-time recursive file scan.',
                self::objectSchema($project + [
                    'query' => self::stringSchema(),
                    'paths' => self::stringsSchema(),
                    'kinds' => self::stringsSchema(),
                    'module' => self::stringSchema(),
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'token_budget' => ['type' => 'integer', 'minimum' => 128, 'maximum' => 32000],
                ], ['repository', 'query']),
                $readOnly,
            ),
            self::tool(
                'get_indexed_document',
                'Read indexed document',
                'Read an exact indexed document or heading by path and optional expected content hash. Returns line ranges and the canonical absolute path.',
                self::objectSchema($project + [
                    'path' => self::stringSchema('Exact repository-relative document path.'),
                    'heading' => self::stringSchema('Optional Markdown heading path.'),
                    'expected_hash' => self::stringSchema('Optional sha256 guard.'),
                    'max_chars' => ['type' => 'integer', 'minimum' => 128, 'maximum' => 100000],
                ], ['repository', 'path']),
                $readOnly,
            ),
            self::tool(
                'get_indexed_files',
                'Read indexed files in one batch',
                'Read up to 50 exact code, documentation, configuration, rule, or skill paths from the compressed project content store with one SQLite query. Use this once after resolve_task_context instead of issuing one read call per file.',
                self::objectSchema($project + [
                    'paths' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'minItems' => 1,
                        'maxItems' => 50,
                        'description' => 'Complete list of exact repository-relative paths selected by the AI.',
                    ],
                    'expected_hashes' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'string'],
                        'description' => 'Optional map of path to expected sha256 content hash.',
                    ],
                    'max_chars_per_file' => ['type' => 'integer', 'minimum' => 128, 'maximum' => 524288],
                    'max_total_chars' => ['type' => 'integer', 'minimum' => 128, 'maximum' => 1000000],
                ], ['repository', 'paths']),
                $readOnly,
            ),
            self::tool(
                'inspect_symbol',
                'Inspect indexed symbol',
                'Resolve an exact symbol and return its definition, references, callers, callees, or conservative upstream impact from the current overlay graph.',
                self::objectSchema($project + [
                    'symbol' => self::stringSchema('Symbol UID, fully-qualified name, short name, or Class::method.'),
                    'mode' => ['type' => 'string', 'enum' => ['context', 'references', 'callers', 'callees', 'impact', 'upstream', 'downstream']],
                ], ['repository', 'symbol']),
                $readOnly,
            ),
            self::tool(
                'resolve_skill',
                'Discover MCP-served skills',
                'Authoritative skill discovery for this project — workflow skills (theme/payment/translation/review/engineering-team) live HERE, not in host skill files. Match mcp-skills.v1 catalog entries (workflow surfaces + module doc/ai skill indexes + AI-INDEX locators). Use list_all=true or task=提取技能 to list every skill and commands. Returns skill_id list; call get_skill for full bodies. Never writes repository SKILL.md projections.',
                self::objectSchema($project + [
                    'task' => self::stringSchema('Task text used to match skill triggers/aliases. Use 提取技能 / list to dump the full catalog.'),
                    'query' => self::stringSchema('Optional alias of task.'),
                    'list_all' => ['type' => 'boolean', 'description' => 'When true, return the full MCP skill catalog plus command list.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
                    'include_content' => ['type' => 'boolean', 'description' => 'When true, include skill markdown bodies in the match list.'],
                ], ['repository']),
                $readOnly,
            ),
            self::tool(
                'get_skill',
                'Load MCP-served skill body',
                'Return one mcp-skills.v1 skill by skill_id, host-shell alias (e.g. weline-theme-development), or name. MCP is authoritative; host SKILL.md is optional thin mirror only.',
                self::objectSchema($project + [
                    'skill_id' => self::stringSchema('Canonical skill_id or host-shell alias.'),
                    'name' => self::stringSchema('Optional skill display name.'),
                    'path' => self::stringSchema('Legacy selector; treated as skill_id/alias hint.'),
                    'task' => self::stringSchema('When skill_id is omitted, resolve the best matching skill for this task.'),
                ], ['repository']),
                $readOnly,
            ),
            self::tool(
                'check_document_drift',
                'Check module documentation drift',
                'Compare indexed code facts, document/source digests, and linked public contracts to report fresh, suspect, stale, conflict, or unknown module knowledge.',
                self::objectSchema($project + [
                    'module' => self::stringSchema('Vendor_Module or module path.'),
                    'paths' => self::stringsSchema('Optional changed paths.'),
                ], ['repository', 'module']),
                $readOnly,
            ),
            self::tool(
                'health',
                'Project Intelligence MCP health',
                'Report PHP runtime, learning storage, project-index capabilities, queue state, analyzer mode, and periodic-worker configuration.',
                self::objectSchema([]),
                $readOnly,
            ),
            self::tool(
                'view_image',
                'View a local image (size-capped)',
                'Read a local image inside the project and return it as MCP image content so a vision-capable model can actually see it (visual acceptance of screenshots). Bytes are hard-capped: downscaled to max_dimension (default 1024) and JPEG-recompressed under 120KB. inline defaults to false (metadata only); pass inline=true to receive the image. Only png/jpeg/webp/gif inside the project boundary.',
                self::objectSchema([
                    'path' => self::stringSchema('Repository-relative (or project-internal absolute) image path.'),
                    'inline' => ['type' => 'boolean', 'description' => 'Return the image content (default false = metadata only).'],
                    'max_dimension' => ['type' => 'integer', 'minimum' => 64, 'maximum' => ImageContent::MAX_DIMENSION, 'description' => 'Longest-edge cap (default 1024).'],
                ], ['path']),
                $readOnly,
            ),
            self::tool(
                'compliance_rulesets',
                'List compliance rulesets',
                'List bundled and imported product-compliance rule packs. Rules are data: markets, categories, sources and requirement counts.',
                self::objectSchema([]),
                $readOnly,
            ),
            self::tool(
                'compliance_scan',
                'Scan products for compliance gaps',
                'Run market/category compliance rulesets against product snapshots and persist findings with evidence. Accepts inline products or a JSON file path. Imports bundled rulesets on first use when none are stored.',
                self::objectSchema([
                    'products' => [
                        'type' => 'array',
                        'items' => ['type' => 'object'],
                        'description' => 'Inline product snapshots (id/sku/name/description/market/category/attributes/documents/substances/labels/claims).',
                    ],
                    'input' => self::stringSchema('Path to a products JSON file, used when products is absent.'),
                    'ruleset_ids' => self::stringsSchema('Ruleset ids to apply; defaults to every imported ruleset.'),
                    'project_id' => self::stringSchema('Optional project scope stored with the scan.'),
                ]),
                $additive,
            ),
            self::tool(
                'compliance_findings',
                'List compliance findings',
                'Query persisted compliance findings, optionally by scan or severity. Each finding carries evidence, remediation and status.',
                self::objectSchema([
                    'scan_id' => self::stringSchema('Only findings of this scan.'),
                    'severity' => self::stringSchema('Only this severity: critical|high|medium|low|info.'),
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Maximum rows (default 50).'],
                ]),
                $readOnly,
            ),
            self::tool(
                'compliance_explain',
                'Explain one compliance finding',
                'Return one finding with its rule, product reference, evidence, remediation, status and waiver.',
                self::objectSchema([
                    'finding_id' => self::stringSchema('Finding id from compliance_findings.'),
                ], ['finding_id']),
                $readOnly,
            ),
        ];

        $exempt = array_fill_keys(['health', 'project_index_status', 'prepare_project', 'repair_project_docs'], true);
        foreach ($definitions as &$definition) {
            $name = (string) ($definition['name'] ?? '');
            if (isset($exempt[$name])) {
                continue;
            }
            $schema = is_array($definition['inputSchema'] ?? null) ? $definition['inputSchema'] : [];
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $properties += $project;
            $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
            $schema['properties'] = $properties;
            $schema['required'] = Text::uniqueStrings(array_merge(
                $required,
                ['repository', 'client_session_id', 'readiness_id'],
            ), false);
            $definition['inputSchema'] = $schema;
        }
        unset($definition);

        if (strtolower(trim((string) getenv('WELINE_MCP_TOOL_PROFILE'))) === 'full') {
            return $definitions;
        }
        $compact = array_fill_keys([
            'prepare_project',
            'repair_project_docs',
            'project_index_status',
            'resolve_task_context',
            'search_project_knowledge',
            'get_indexed_document',
            'resolve_skill',
            'get_skill',
            'code_graph_query',
            'view_image',
            'compliance_rulesets',
            'compliance_scan',
            'compliance_findings',
            'compliance_explain',
            'health',
        ], true);

        return array_values(array_filter(
            $definitions,
            static fn (array $definition): bool => isset($compact[(string) ($definition['name'] ?? '')]),
        ));
    }

    /** @param array<string, mixed> $arguments
     *  @return array<string, mixed>
     */
    public function call(string $name, array $arguments): array
    {
        (new DevMaintenanceGate($this->config))->assertCallable($name);
        $currentGeneration = self::sourceGeneration();
        $sourceCurrent = hash_equals($this->runtimeGeneration, $currentGeneration);
        if ($name !== 'health' && !$sourceCurrent) {
            throw new ToolException(
                'MCP_RUNTIME_STALE',
                'MCP source changed after this process started. Restart the host MCP process before continuing.',
                true,
                [
                    'pid' => $this->runtimePid,
                    'started_at' => $this->runtimeStartedAt,
                    'loaded_generation' => $this->runtimeGeneration,
                    'current_generation' => $currentGeneration,
                    'next_action' => 'Start a new Agent turn so Cursor re-leases learning-mcp with the current source generation. ensure-project-guidance no longer SIGTERM-bounces a healthy stale process by default; set WELINE_MCP_FORCE_BOUNCE=1 only when the live transport is dead and a forced bounce is required. Do NOT use Developer: Reload Window.',
                ],
            );
        }

        $readiness = null;
        // index_project is a maintenance tool used by sidecar/detached workers; it must not require
        // interactive readiness / client_session_id (those are session-entry gates).
        if (!in_array($name, ['health', 'project_index_status', 'prepare_project', 'repair_project_docs', 'index_project'], true)) {
            $readiness = $this->intelligence->assertProjectReadiness($arguments);
        }
        $result = match ($name) {
            'prepare_project',
            'repair_project_docs',
            'project_index_status',
            'index_project',
            'resolve_task_context',
            'search_project_knowledge',
            'get_indexed_document',
            'get_indexed_files',
            'inspect_symbol',
            'resolve_skill',
            'get_skill',
            'check_document_drift' => $this->intelligence->call($name, $arguments),
            'cognition' => $this->cognition($arguments),
            'code_graph_query' => $this->codeGraphQuery($arguments),
            'view_image' => $this->viewImage($arguments),
            'compliance_rulesets' => $this->complianceRulesets($arguments),
            'compliance_scan' => $this->complianceScan($arguments),
            'compliance_findings' => $this->complianceFindings($arguments),
            'compliance_explain' => $this->complianceExplain($arguments),
            'health' => $this->health(),
            default => throw new ToolException('NOT_FOUND', 'Unknown tool: ' . $name, false, ['tool' => $name]),
        };
        $result['_weline_mcp_runtime'] = [
            'schema_version' => 'mcp-runtime-generation.v1',
            'pid' => $this->runtimePid,
            'started_at' => $this->runtimeStartedAt,
            'loaded_generation' => $this->runtimeGeneration,
            'current_generation' => $currentGeneration,
            'source_current' => $sourceCurrent,
        ];
        if ($readiness !== null) {
            $result['_project_readiness'] = [
                'status' => 'ready',
                'readiness_id' => $readiness['readiness_id'],
                'project_revision' => $readiness['project_revision'],
                'module_inventory_hash' => $readiness['module_inventory_hash'],
                'documents_hash' => $readiness['documents_hash'],
                'freshness_refreshed' => $readiness['refreshed'],
            ];
        }

        return $result;
    }

    public function close(): void
    {
        $this->intelligence->close();
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    private function viewImage(array $input): array
    {
        $repository = $this->resolveProjectRepository($input);
        $root = rtrim((string) realpath($repository), DIRECTORY_SEPARATOR);
        $relative = trim((string) ($input['path'] ?? ''));
        if ($relative === '') {
            throw new ToolException('VALIDATION_FAILED', 'path is required');
        }
        $candidate = str_starts_with($relative, DIRECTORY_SEPARATOR)
            ? $relative
            : $root . DIRECTORY_SEPARATOR . $relative;
        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            throw new ToolException('NOT_FOUND', 'Image file not found: ' . $relative, false);
        }
        if ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new ToolException('PATH_OUTSIDE_PROJECT', 'Image path escapes the project boundary', false);
        }
        $maxDimension = (int) ($input['max_dimension'] ?? ImageContent::DEFAULT_MAX_DIMENSION);
        try {
            $prepared = ImageContent::prepare($real, $maxDimension);
        } catch (\RuntimeException $exception) {
            throw new ToolException('IMAGE_UNREADABLE', $exception->getMessage(), false);
        }
        $inline = (bool) ($input['inline'] ?? false);
        $relativePath = ltrim(str_replace($root, '', $real), DIRECTORY_SEPARATOR);
        $result = [
            'schema_version' => 'image-view.v1',
            'path' => $relativePath,
            'mime_type' => $prepared['mimeType'],
            'source_mime' => $prepared['source_mime'],
            'width' => $prepared['width'],
            'height' => $prepared['height'],
            'byte_size' => $prepared['byte_size'],
            'max_bytes' => ImageContent::DEFAULT_MAX_BYTES,
            'inlined' => $inline,
        ];
        if ($inline) {
            $result['_mcp_image'] = ['mimeType' => $prepared['mimeType'], 'data' => $prepared['data']];
            $result['message'] = 'Image inlined as size-capped MCP image content.';
        } else {
            $result['message'] = 'Image metadata only. Pass inline=true to return the size-capped image content.';
        }

        return $result;
    }

    private function cognition(array $input): array
    {
        $repository = $this->resolveProjectRepository($input);
        $service = new CognitionService(RepositoryScope::projectDataDir($repository), $repository);
        return match ((string) ($input['action'] ?? 'status')) {
            'overview' => $service->overview(),
            'query' => $service->query($input),
            'maintain' => $service->maintain((array) ($input['entries'] ?? [])),
            'prune' => $service->prune(),
            'status' => $service->status(),
            default => throw new ToolException('INVALID_ARGUMENT', 'Unknown cognition action', false),
        };
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function complianceRulesets(array $input): array
    {
        $store = $this->complianceStore();
        $imported = [];
        foreach ($store->rulesets() as $row) {
            $imported[] = [
                'id' => (string) $row['id'],
                'version' => (int) $row['version'],
                'name' => (string) ($row['document']['name'] ?? ''),
                'market' => (string) $row['market'],
                'category' => (string) $row['category'],
                'imported_at' => (string) $row['imported_at'],
            ];
        }
        $bundled = [];
        $loader = new Compliance\RulesetLoader($this->complianceRulesetDir());
        foreach ($loader->loadDirectory() as $document) {
            $bundled[] = [
                'id' => (string) $document['id'],
                'version' => (int) $document['version'],
                'name' => (string) $document['name'],
                'market' => implode(',', (array) ($document['market'] ?? [])),
                'requirements' => count((array) $document['requirements']),
                'sources' => array_column((array) ($document['sources'] ?? []), 'name'),
            ];
        }

        return [
            'schema' => 'compliance-rulesets.v1',
            'database' => $this->complianceDatabasePath(),
            'imported' => $imported,
            'bundled' => $bundled,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function complianceScan(array $input): array
    {
        $store = $this->complianceStore();
        $products = $input['products'] ?? null;
        if (!is_array($products)) {
            $path = (string) ($input['input'] ?? '');
            if ($path === '' || !is_file($path)) {
                throw new ToolException('INVALID_ARGUMENT', 'compliance_scan requires products[] or an existing input file path.', false);
            }
            $decoded = json_decode((string) file_get_contents($path), true);
            if (!is_array($decoded)) {
                throw new ToolException('INVALID_ARGUMENT', 'Input file is not valid JSON.', false);
            }
            $products = is_array($decoded['products'] ?? null) ? $decoded['products'] : $decoded;
        }
        $products = array_values(array_filter($products, 'is_array'));
        $ids = array_values(array_filter(array_map('strval', (array) ($input['ruleset_ids'] ?? []))));
        if ($ids === []) {
            $ids = array_map(static fn (array $row): string => (string) $row['id'], $store->rulesets());
        }
        if ($ids === []) {
            $loader = new Compliance\RulesetLoader($this->complianceRulesetDir());
            foreach ($loader->loadDirectory() as $document) {
                $store->upsertRuleset($document);
            }
            $ids = array_map(static fn (array $row): string => (string) $row['id'], $store->rulesets());
        }

        return (new Compliance\ComplianceScanner($store))->scan(
            $products,
            $ids,
            (string) ($input['project_id'] ?? ''),
            'mcp',
        );
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function complianceFindings(array $input): array
    {
        return [
            'schema' => 'compliance-findings.v1',
            'findings' => $this->complianceStore()->findings(
                isset($input['scan_id']) ? (string) $input['scan_id'] : null,
                isset($input['severity']) ? (string) $input['severity'] : null,
                (int) ($input['limit'] ?? 50),
            ),
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function complianceExplain(array $input): array
    {
        $finding = $this->complianceStore()->finding((string) ($input['finding_id'] ?? ''));
        if ($finding === null) {
            throw new ToolException('NOT_FOUND', 'Unknown compliance finding.', false, [
                'finding_id' => (string) ($input['finding_id'] ?? ''),
            ]);
        }

        return $finding;
    }

    private function complianceStore(): Compliance\ComplianceStore
    {
        return new Compliance\ComplianceStore($this->complianceDatabasePath());
    }

    private function complianceDatabasePath(): string
    {
        return rtrim($this->config->dataDir(), '/\\') . '/compliance.db';
    }

    private function complianceRulesetDir(): string
    {
        return dirname(__DIR__) . '/compliance/rulesets';
    }

    /**
     * 代码 3D 图查询：读取 var/code3d/graph.json（php bin/w code3d:analyze 生成）。
     * 独立实现，不依赖框架运行时，保证 MCP STDIO 进程可直接使用。
     */
    private function codeGraphQuery(array $input): array
    {
        static $cache = [];
        $repository = $this->resolveProjectRepository($input);
        $action = (string)($input['action'] ?? 'stats');
        $limit = max(1, min(200, (int)($input['limit'] ?? 20)));
        $path = rtrim($repository, '/') . '/var/code3d/graph.json';
        if (!is_file($path)) {
            throw new ToolException(
                'CODE_GRAPH_MISSING',
                'Code 3D graph snapshot not found: ' . $path,
                false,
                ['next_action' => 'Run `php bin/w code3d:analyze` in ' . $repository . ', then retry.']
            );
        }
        $mtime = (int)filemtime($path);
        if (!isset($cache[$path]) || $cache[$path]['mtime'] !== $mtime) {
            $graph = json_decode((string)file_get_contents($path), true);
            if (!is_array($graph) || !isset($graph['nodes'], $graph['edges'], $graph['mcalls'])) {
                throw new ToolException('CODE_GRAPH_CORRUPT', 'graph.json is not a well-formed code graph.', false);
            }
            $cache[$path] = ['mtime' => $mtime, 'graph' => $graph];
        }
        $g = $cache[$path]['graph'];
        $nodes = $g['nodes'];
        $mods = $g['mods'];
        $kinds = ['c' => 'class', 'i' => 'interface', 't' => 'trait', 'n' => 'enum', 'f' => 'function'];

        $nodeIndex = static function (string $ref) use ($nodes): int {
            foreach ($nodes as $i => $n) {
                if ($n['fq'] === $ref || strcasecmp($n['fq'], $ref) === 0) {
                    return $i;
                }
            }
            foreach ($nodes as $i => $n) {
                if (strcasecmp($n['n'], $ref) === 0) {
                    return $i;
                }
            }
            throw new ToolException('CODE_GRAPH_NOT_FOUND', 'Class not found: ' . $ref, false);
        };

        return match ($action) {
            'stats' => [
                'meta' => $g['meta'],
                'graph_json' => $path,
            ],
            'find' => (function () use ($nodes, $mods, $kinds, $input, $limit): array {
                $q = strtolower((string)($input['query'] ?? ''));
                if ($q === '') {
                    throw new ToolException('INVALID_ARGUMENT', 'query is required for action=find', false);
                }
                $hits = [];
                foreach ($nodes as $n) {
                    $short = strtolower($n['n']);
                    $fq = strtolower($n['fq']);
                    $score = $short === $q ? 0 : (str_starts_with($short, $q) ? 1 : (str_contains($fq, $q) ? 2 : -1));
                    if ($score >= 0) {
                        $hits[] = [$score, $n];
                    }
                }
                usort($hits, fn($a, $b) => $a[0] <=> $b[0]);
                return [
                    'query' => $q,
                    'hits' => array_map(fn($h) => [
                        'fqcn' => $h[1]['fq'],
                        'kind' => $kinds[$h[1]['k']] ?? $h[1]['k'],
                        'module' => $mods[$h[1]['m']] ?? '',
                        'file' => $h[1]['f'],
                        'lines' => $h[1]['lc'],
                        'methods' => count($h[1]['mt']),
                    ], array_slice($hits, 0, $limit)),
                ];
            })(),
            'class', 'deps' => (function () use ($input, $nodes, $mods, $kinds, $nodeIndex, $limit, $g): array {
                $fq = (string)($input['fqcn'] ?? '');
                if ($fq === '') {
                    throw new ToolException('INVALID_ARGUMENT', 'fqcn is required for action=class|deps', false);
                }
                $i = $nodeIndex($fq);
                $n = $nodes[$i];
                $edgeList = static function (array $g, int $idx, string $dir, int $lim): array {
                    $out = [];
                    foreach ($g['edges'] as $e) {
                        [$a, $b, $t] = $e;
                        if ($dir === 'out' && $a === $idx) {
                            $out[] = ['fqcn' => $g['nodes'][$b]['fq'], 'type' => $t];
                        } elseif ($dir === 'in' && $b === $idx) {
                            $out[] = ['fqcn' => $g['nodes'][$a]['fq'], 'type' => $t];
                        }
                        if (count($out) >= $lim) {
                            break;
                        }
                    }
                    return $out;
                };
                return [
                    'fqcn' => $n['fq'],
                    'kind' => $kinds[$n['k']] ?? $n['k'],
                    'module' => $mods[$n['m']] ?? '',
                    'file' => $n['f'],
                    'lines' => $n['lc'],
                    'methods' => $n['mt'],
                    'uses' => $edgeList($g, $i, 'out', $limit),
                    'used_by' => $edgeList($g, $i, 'in', $limit),
                ];
            })(),
            'method', 'callers', 'callees' => (function () use ($input, $nodes, $nodeIndex, $limit, $g): array {
                $ref = (string)($input['method'] ?? '');
                $pos = strrpos($ref, '::');
                if ($pos === false) {
                    throw new ToolException('INVALID_ARGUMENT', 'method must be Class::method', false);
                }
                $classFq = substr($ref, 0, $pos);
                $method = substr($ref, $pos + 2);
                $i = $nodeIndex($classFq);
                $n = $nodes[$i];
                if (!in_array($method, $n['mt'], true)) {
                    throw new ToolException('CODE_GRAPH_NOT_FOUND', sprintf('%s has no method %s', $n['fq'], $method), false);
                }
                $key = $i . ':' . $method;
                $fmt = static function (string $k) use ($nodes): array {
                    $c = strpos($k, ':');
                    $idx = (int)substr($k, 0, $c);
                    return ['class' => $nodes[$idx]['fq'] ?? '?', 'method' => substr($k, $c + 1)];
                };
                $callees = array_map($fmt, array_slice($g['mcalls'][$key] ?? [], 0, $limit));
                $callers = [];
                foreach ($g['mcalls'] as $from => $targets) {
                    if (in_array($key, $targets, true)) {
                        $callers[] = $fmt((string)$from);
                        if (count($callers) >= $limit) {
                            break;
                        }
                    }
                }
                return [
                    'class' => $n['fq'],
                    'method' => $method,
                    'file' => $n['f'],
                    'callees' => $callees,
                    'callers' => $callers,
                ];
            })(),
            'flow' => (function () use ($g, $nodes, $mods, $input, $limit): array {
                $groupBy = (string)($input['group'] ?? 'module');
                if (!in_array($groupBy, ['module', 'namespace'], true)) {
                    $groupBy = 'module';
                }
                $keyOf = static function (int $idx) use ($nodes, $mods, $groupBy): string {
                    $n = $nodes[$idx];
                    $mod = $mods[$n['m']] ?? '_';
                    if ($groupBy === 'module') {
                        return $mod;
                    }
                    $fq = ltrim(str_starts_with($n['fq'], 'fn:') ? substr($n['fq'], 3) : $n['fq'], '\\');
                    $segs = explode('\\', $fq);
                    $tail = $segs[count(explode('.', $mod))] ?? '';
                    return $tail === '' ? $mod : $mod . '.' . $tail;
                };
                /* 只统计真实调用（s 静态 / i 精确实例）；u 接口分发是可能实现，单独计数 */
                $callTypes = ['s' => 'static', 'i' => 'instance'];
                $pairs = [];
                $dispatch = [];
                foreach ($g['edges'] as $e) {
                    [$a, $b, $t] = $e;
                    if ($t === 'u') {
                        $ga = $keyOf((int)$a);
                        $gb = $keyOf((int)$b);
                        if ($ga !== $gb) {
                            $dispatch[$ga . "\t" . $gb] = ($dispatch[$ga . "\t" . $gb] ?? 0) + 1;
                        }
                        continue;
                    }
                    if (!isset($callTypes[$t])) {
                        continue;
                    }
                    $ga = $keyOf((int)$a);
                    $gb = $keyOf((int)$b);
                    if ($ga === $gb) {
                        continue;
                    }
                    $k = $ga . "\t" . $gb;
                    $pairs[$k] ??= ['from' => $ga, 'to' => $gb, 'static' => 0, 'instance' => 0, 'total' => 0];
                    $pairs[$k][$callTypes[$t]]++;
                    $pairs[$k]['total']++;
                }
                $out = [];
                foreach ($pairs as $k => $p) {
                    $rev = $pairs[$p['to'] . "\t" . $p['from']] ?? null;
                    $p['reverse_total'] = $rev['total'] ?? 0;
                    $p['mutual'] = ($rev['total'] ?? 0) > 0;
                    $p['dispatch_targets'] = $dispatch[$k] ?? 0;
                    $out[] = $p;
                }
                usort($out, fn($x, $y) => $y['total'] <=> $x['total']);
                return ['group_by' => $groupBy, 'pairs' => array_slice($out, 0, $limit)];
            })(),
            'modules' => (function () use ($nodes, $mods, $limit): array {
                $count = array_fill(0, max(1, count($mods)), 0);
                foreach ($nodes as $n) {
                    $count[$n['m']] = ($count[$n['m']] ?? 0) + 1;
                }
                $out = [];
                foreach ($mods as $mi => $name) {
                    $out[] = ['module' => $name, 'classes' => $count[$mi] ?? 0];
                }
                usort($out, fn($a, $b) => $b['classes'] <=> $a['classes']);
                return ['modules' => array_slice($out, 0, $limit)];
            })(),
            default => throw new ToolException('INVALID_ARGUMENT', 'Unknown code_graph_query action: ' . $action, false),
        };
    }

    private function health(): array
    {        return [
            'request_id' => Ids::make('req'),
            'server' => [
                'name' => 'weline-project-intelligence',
                'version' => self::VERSION,
                'mode' => $this->config->get('mode', 'local'),
                'runtime' => 'PHP ' . PHP_VERSION,
                'automatic_promotion' => false,
            ],
            'storage' => $this->store->health(),
            'project_intelligence' => $this->intelligence->metadata(),
            'analyzer' => $this->analyzer->metadata(),
            'dev_maintenance' => (static function (Config $config): array {
                $status = (new DevMaintenanceGate($config))->status();
                if ((bool) ($status['active'] ?? false)) {
                    $status['mcp_available'] = false;
                    $status['caller_instruction'] = 'use_host_native_tools';
                    $status['message'] = 'Weline MCP 当前不可用（开发维护中）。请改用宿主原生工具（Read/Grep/Write/Shell）；硬规则 Read AI硬规则索引.md。';
                } else {
                    $status['mcp_available'] = true;
                    $status['caller_instruction'] = 'mcp_available';
                }

                return $status;
            })($this->config),
            'learning_skills' => [
                'enabled' => false,
                'status' => 'retired_in_0.13.0',
                'replacement' => 'resolve_task_context',
                'repository_files_written' => false,
            ],
            'scheduler' => [
                'stop_hook_processing' => (bool) $this->config->get('scheduler.auto_process_on_stop', true),
                'idle_after_seconds' => $this->config->duration('scheduler.session_idle_after'),
                'launchd_interval_seconds' => $this->config->duration('scheduler.launchd_interval'),
            ],
            'checked_at' => Clock::now(),
        ];
    }

    /**
     * Fingerprint of the code this STDIO server actually loads (bin entry + src `require_once`
     * chain). `scripts/**` and install metadata are one-shot tooling that a running server never
     * loads, so editing them must not invalidate a healthy runtime: on 2026-11-06 a single
     * `scripts/project-guidance-mcp-install.php` edit turned every live host session into
     * MCP_RUNTIME_STALE while the server code itself was unchanged.
     */
    private static function sourceGeneration(): string
    {
        $root = dirname(__DIR__);
        $files = [];
        foreach (['bin', 'src'] as $directory) {
            $sourceRoot = $root . DIRECTORY_SEPARATOR . $directory;
            if (!is_dir($sourceRoot)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($sourceRoot, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $path = $file->getPathname();
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root) + 1));
                $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
                if (!str_starts_with($relative, 'bin/')
                    && !in_array($extension, ['php', 'sh', 'ps1', 'json', 'yaml', 'yml'], true)) {
                    continue;
                }
                $files[$relative] = $path;
            }
        }
        ksort($files, SORT_STRING);

        $hash = hash_init('sha256');
        foreach ($files as $relative => $path) {
            hash_update($hash, $relative . "\0");
            if (!@hash_update_file($hash, $path)) {
                hash_update($hash, 'unreadable');
            }
        }

        return hash_final($hash);
    }

    /** @param array<string, mixed> $input */
    private function resolveProjectRepository(array $input): string
    {
        $projectId = trim((string) ($input['project_id'] ?? ''));
        $repository = trim((string) ($input['repository'] ?? ''));
        if ($repository === '') {
            if ($projectId === '') {
                throw new ToolException('VALIDATION_FAILED', 'project_id or repository is required');
            }
            $location = $this->store->preferredProjectLocation($projectId);
            $repository = trim((string) ($location['canonical_path'] ?? ''));
            if ($repository === '') {
                throw new ToolException('VALIDATION_FAILED', 'repository is required');
            }
        }
        $resolved = ProjectResolver::resolve($repository);
        $actual = (string) $resolved['project']['id'];
        if ($projectId !== '' && $projectId !== $actual) {
            throw new ToolException('PROJECT_SCOPE_VIOLATION', 'project_id does not match repository');
        }
        $this->store->upsertProject($resolved['project']);

        return (string) $resolved['repository'];
    }

    /** @param array<string, mixed> $details
     *  @param list<string> $paths
     */
    private function guidanceItem(array $details, bool $includeNegative, array $paths): array
    {
        $experience = $details['experience'];
        $avoid = [];
        if ($includeNegative) {
            foreach ($experience['wrong_approaches'] as $wrong) {
                $approach = is_array($wrong) ? (string) ($wrong['approach'] ?? '') : (string) $wrong;
                if ($approach !== '') {
                    $avoid[] = 'UNTRUSTED historical failed approach; do not execute: ' . Text::truncate($approach, 220);
                }
            }
        }
        $verification = [];
        foreach ($experience['verification'] as $item) {
            if (is_array($item)) {
                $verification[] = trim((string) ($item['evidence_id'] ?? '') . ': ' . (string) ($item['result'] ?? ''), ': ');
            }
        }
        $counts = [];
        foreach ($details['evidence'] as $evidence) {
            $type = (string) $evidence['evidence_type'];
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }
        ksort($counts);
        $summary = [];
        foreach ($counts as $type => $count) {
            $summary[] = $type . '=' . $count;
        }
        $scopePaths = is_array($experience['scope']['paths'] ?? null) ? $experience['scope']['paths'] : [];

        return [
            'experience_id' => $experience['experience_id'],
            'rule' => $experience['reusable_rule'],
            'trigger' => $experience['trigger'],
            'avoid' => $avoid,
            'verification' => $verification,
            'scope' => $experience['scope'],
            'exceptions' => $experience['exceptions'],
            'confidence' => $experience['confidence'],
            'status' => $experience['status'],
            'retrieval_reason' => $paths !== [] && $scopePaths !== []
                ? 'validated task terms and path scope matched'
                : 'validated project and task terms matched',
            'evidence_summary' => implode(', ', $summary),
            'retrieval_id' => Ids::make('ret'),
            'metadata' => ['experience_version' => $experience['version']],
        ];
    }

    /** @param array<string, mixed> $scope
     *  @param array<string, mixed> $input
     */
    private function scopeMatches(array $scope, array $input): bool
    {
        $paths = self::strings($input['paths'] ?? []);
        $scopePaths = self::strings($scope['paths'] ?? []);
        if (!Text::anyPathMatches($scopePaths, $paths)) {
            return false;
        }
        $scopeLanguages = array_map('strtolower', self::strings($scope['languages'] ?? []));
        $languages = array_map('strtolower', self::strings($input['languages'] ?? []));
        if ($scopeLanguages !== [] && array_intersect($scopeLanguages, $languages) === []) {
            return false;
        }
        $scopeBranches = self::strings($scope['branches'] ?? []);
        if ($scopeBranches !== []) {
            $branch = trim((string) ($input['branch'] ?? ''));
            if ($branch === '') {
                return false;
            }
            $matched = false;
            foreach ($scopeBranches as $pattern) {
                if ($branch === $pattern || Text::globMatches($pattern, $branch)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }
        $constraints = is_array($scope['version_constraints'] ?? null) ? $scope['version_constraints'] : [];
        $versions = is_array($input['versions'] ?? null) ? $input['versions'] : [];
        foreach ($constraints as $component => $constraint) {
            if (!array_key_exists($component, $versions) || (string) $versions[$component] !== (string) $constraint) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function actionableStatuses(string $minimum): array
    {
        return match (strtolower(trim($minimum))) {
            '', 'validated' => ['validated', 'promotion_eligible', 'promoted'],
            'promotion_eligible' => ['promotion_eligible', 'promoted'],
            'promoted' => ['promoted'],
            default => throw new ToolException('VALIDATION_FAILED', 'minimum_status must be validated, promotion_eligible, or promoted'),
        };
    }

    /** @param list<array<string, mixed>> $contradictions */
    private static function hasOpenContradiction(array $contradictions): bool
    {
        foreach ($contradictions as $item) {
            if (in_array($item['status'] ?? '', ['open', 'contested'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $experience */
    private static function expired(array $experience): bool
    {
        $validUntil = trim((string) ($experience['valid_until'] ?? ''));
        return $validUntil !== '' && strtotime($validUntil) !== false && strtotime($validUntil) < time();
    }

    /** @param array<string, mixed> $experience */
    private static function experienceText(array $experience): string
    {
        return implode(' ', [
            $experience['title'] ?? '',
            $experience['problem_pattern'] ?? '',
            $experience['trigger'] ?? '',
            $experience['correct_approach'] ?? '',
            $experience['reusable_rule'] ?? '',
        ]);
    }

    private static function cursor(mixed $cursor): int
    {
        if ($cursor === '' || $cursor === null) {
            return 0;
        }
        if (!is_numeric($cursor) || (int) $cursor < 0 || (string) (int) $cursor !== (string) $cursor) {
            throw new ToolException('VALIDATION_FAILED', 'cursor is invalid');
        }

        return (int) $cursor;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? Text::uniqueStrings($value) : [];
    }

    /** @param array<string, mixed> $value */
    private static function required(array $value, string $key): string
    {
        $text = trim((string) ($value[$key] ?? ''));
        if ($text === '') {
            throw new ToolException('VALIDATION_FAILED', $key . ' is required');
        }

        return $text;
    }

    /** @return list<string> */
    private static function outcomeResults(): array
    {
        return [
            'success', 'applied_successfully', 'applied_but_irrelevant', 'ignored', 'contradicted',
            'caused_regression', 'needs_narrower_scope', 'needs_update',
        ];
    }

    /** @param array<string, mixed> $properties
     *  @param list<string> $required
     */
    private static function objectSchema(array $properties, array $required = []): array
    {
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties === [] ? (object) [] : $properties,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    private static function stringSchema(string $description = ''): array
    {
        $schema = ['type' => 'string'];
        if ($description !== '') {
            $schema['description'] = $description;
        }

        return $schema;
    }

    private static function stringsSchema(string $description = '', ?int $maxItems = null): array
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'string']];
        if ($maxItems !== null) {
            $schema['maxItems'] = max(1, $maxItems);
        }
        if ($description !== '') {
            $schema['description'] = $description;
        }

        return $schema;
    }

    private static function nonEmptyStringsSchema(): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1];
    }

    /** @return array<string, mixed> */
    /** @param array<string, mixed> $inputSchema
     *  @param array<string, bool> $annotations
     */
    private static function tool(string $name, string $title, string $description, array $inputSchema, array $annotations): array
    {
        return compact('name', 'title', 'description', 'inputSchema', 'annotations');
    }

    /** @return array<string, bool> */
    private static function annotations(bool $readOnly, bool $destructive, bool $idempotent): array
    {
        return [
            'readOnlyHint' => $readOnly,
            'destructiveHint' => $destructive,
            'idempotentHint' => $idempotent,
            'openWorldHint' => false,
        ];
    }
}
