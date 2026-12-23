<?php

declare(strict_types=1);

namespace LearningMcp\Admin;

use LearningMcp\Compliance\ComplianceStore;
use LearningMcp\HardConstraintsCatalog;
use LearningMcp\McpSkillCatalog;
use LearningMcp\ToolService;
use PDO;

/**
 * Read-only projection of weline-mcp state for the Weline backend admin and
 * the `weline-plugin` CLI. Never writes to the data directory or host config.
 *
 * The Weline framework controller loads this through src/admin-bootstrap.php;
 * the MCP itself does not depend on Weline.
 */
final class AdminService
{
    public const SCHEMA = 'weline-plugin-admin.v1';

    public const SERVER_NAME = 'weline-project-intelligence';

    private const HOST_SPECS = [
        'dsh' => ['label' => 'DSH', 'home' => ['.dsh'], 'project' => []],
        'cursor' => ['label' => 'Cursor', 'home' => ['.cursor/mcp.json', '.cursor/hooks.json'], 'project' => ['.cursor/mcp.json']],
        'claude' => ['label' => 'Claude Code', 'home' => ['.claude.json', '.claude/settings.json'], 'project' => ['.mcp.json']],
        'codex' => ['label' => 'Codex', 'home' => ['.codex/config.toml', '.learning-mcp/codex-marketplace'], 'project' => []],
        'vscode' => ['label' => 'VS Code / Copilot', 'home' => [], 'project' => ['.vscode/mcp.json']],
        'zed' => ['label' => 'Zed', 'home' => ['.config/zed/settings.json'], 'project' => []],
        // OpenCode reaches Weline through the magpie MCP gateway, so the gateway entry counts as registered.
        'opencode' => ['label' => 'OpenCode', 'home' => ['.config/opencode/opencode.json', '.config/opencode/AGENTS.md'], 'project' => ['opencode.json'], 'markers' => ['magpie', 'weline']],
        'workbuddy' => ['label' => 'WorkBuddy', 'home' => ['.workbuddy-ai/mcp.json'], 'project' => []],
        'qoder' => ['label' => 'Qoder', 'home' => ['.qoder/settings.json'], 'project' => ['.qoder/settings.local.json']],
    ];

    public function __construct(
        private readonly string $repository,
        private readonly ?string $home = null,
        private readonly ?string $dataDir = null,
    ) {
    }

    public function repository(): string
    {
        return rtrim($this->repository, '/\\');
    }

    public function home(): string
    {
        $home = $this->home ?? getenv('HOME');

        return rtrim(is_string($home) ? $home : '', '/\\');
    }

    public function dataDir(): string
    {
        if ($this->dataDir !== null) {
            return rtrim($this->dataDir, '/\\');
        }
        $env = getenv('LEARNING_MCP_DATA_DIR');
        if (is_string($env) && trim($env) !== '') {
            return rtrim($env, '/\\');
        }

        return $this->home() . '/.learning-mcp';
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $hosts = $this->hosts();
        $dataDir = $this->dataDir();
        $database = $dataDir . '/learning.db';
        $config = $dataDir . '/config.yaml';

        return [
            'schema' => self::SCHEMA,
            'version' => ToolService::VERSION,
            'repository' => $this->repository(),
            'data_dir' => $dataDir,
            'config_path' => is_file($config) ? $config : null,
            'database_path' => is_file($database) ? $database : null,
            'project_count' => count($this->projects()),
            'rule_count' => count(HardConstraintsCatalog::rules()),
            'skill_count' => count(McpSkillCatalog::summary($this->repository())),
            'tool_count' => count($this->tools()),
            'health' => $this->health(),
            'host_count' => count(array_filter($hosts, static fn (array $host): bool => (bool) ($host['detected'] ?? false))),
            'hosts' => $hosts,
            'generated_at' => gmdate('c'),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function projects(): array
    {
        $database = $this->dataDir() . '/learning.db';
        if (is_file($database)) {
            $rows = $this->readProjectsFromDatabase($database);
            if ($rows !== []) {
                return $rows;
            }
        }

        return $this->projectDirectories();
    }

    /** @return list<array{id: string, summary: string, doc: string}> */
    public function rules(int $limit = 100): array
    {
        $rows = [];
        foreach (array_slice(HardConstraintsCatalog::rules(), 0, max(0, $limit)) as $rule) {
            $rows[] = [
                'id' => (string) ($rule['id'] ?? ''),
                'summary' => (string) ($rule['summary'] ?? ''),
                'doc' => (string) ($rule['doc'] ?? ''),
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function skills(int $limit = 100): array
    {
        return array_slice(McpSkillCatalog::summary($this->repository()), 0, max(0, $limit));
    }

    /** @return list<array{name: string, title: string, description: string}> */
    public function tools(): array
    {
        $rows = [];
        foreach (ToolService::surface() as $tool) {
            $rows[] = [
                'name' => (string) ($tool['name'] ?? ''),
                'title' => (string) ($tool['title'] ?? ''),
                'description' => (string) ($tool['description'] ?? ''),
            ];
        }

        return $rows;
    }

    /** @return list<array{id: string, label: string, status: string, detail: string}> */
    public function health(): array
    {
        $dataDir = $this->dataDir();
        $config = $dataDir . '/config.yaml';
        $database = $dataDir . '/learning.db';
        $branch = $this->git(['rev-parse', '--abbrev-ref', 'HEAD']);

        return [
            [
                'id' => 'php',
                'label' => 'PHP',
                'status' => PHP_VERSION_ID >= 80200 ? 'ok' : 'fail',
                'detail' => PHP_VERSION,
            ],
            [
                'id' => 'config',
                'label' => 'MCP 配置',
                'status' => is_file($config) ? 'ok' : 'warn',
                'detail' => is_file($config) ? $config : '未创建，使用默认值',
            ],
            [
                'id' => 'data_dir',
                'label' => '数据目录',
                'status' => is_dir($dataDir) ? 'ok' : 'warn',
                'detail' => is_dir($dataDir) ? $dataDir : '不存在',
            ],
            [
                'id' => 'database',
                'label' => '学习数据库',
                'status' => is_file($database) ? 'ok' : 'warn',
                'detail' => is_file($database) ? $database : '未创建',
            ],
            [
                'id' => 'git_branch',
                'label' => 'Git 分支',
                'status' => $branch === 'dev' ? 'ok' : 'warn',
                'detail' => $branch ?? '不可用',
            ],
        ];
    }

    /**
     * Read-only compliance snapshot for the backend page. Never creates the
     * database: an absent file means the feature has not been used yet.
     *
     * @return array<string, mixed>
     */
    public function compliance(int $limit = 50, string $severity = '', string $findingId = ''): array
    {
        $database = $this->dataDir() . '/compliance.db';
        if (!is_file($database)) {
            return [
                'available' => false,
                'database' => $database,
                'rulesets' => [],
                'latest_scan' => null,
                'findings' => [],
                'selected' => null,
                'audit' => [],
            ];
        }
        $store = new ComplianceStore($database, true);
        $rulesets = [];
        foreach ($store->rulesets() as $row) {
            $rulesets[] = [
                'id' => (string) $row['id'],
                'version' => (int) $row['version'],
                'name' => (string) ($row['document']['name'] ?? ''),
                'market' => (string) $row['market'],
                'imported_at' => (string) $row['imported_at'],
            ];
        }

        return [
            'available' => true,
            'database' => $database,
            'rulesets' => $rulesets,
            'latest_scan' => $store->latestScan(),
            'findings' => $store->findings(null, $severity !== '' ? $severity : null, $limit),
            'selected' => $findingId !== '' ? $store->finding($findingId) : null,
            'audit' => $store->auditTail($limit),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function hosts(): array
    {
        return self::detectHosts($this->home(), $this->repository());
    }

    /**
     * Local-only update status: reads git refs already on disk. Never fetches.
     *
     * @return array<string, mixed>
     */
    public function updateStatus(): array
    {
        $repository = $this->repository();
        $status = [
            'available' => false,
            'repository' => $repository,
            'branch' => null,
            'head' => null,
            'upstream' => null,
            'behind' => null,
            'remote' => null,
            'checked_at' => gmdate('c'),
            'reason' => 'not_a_git_repository',
        ];
        if (!is_dir($repository . '/.git') || !function_exists('proc_open')) {
            return $status;
        }
        $status['available'] = true;
        $status['reason'] = 'local_refs_only';
        $status['branch'] = $this->git(['rev-parse', '--abbrev-ref', 'HEAD']);
        $status['head'] = $this->git(['rev-parse', '--short', 'HEAD']);
        $status['upstream'] = $this->git(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
        $status['remote'] = $this->git(['remote', 'get-url', 'origin']);
        if (is_string($status['upstream'])) {
            $behind = $this->git(['rev-list', '--count', 'HEAD..' . $status['upstream']]);
            $status['behind'] = is_string($behind) && ctype_digit($behind) ? (int) $behind : null;
        }

        return $status;
    }

    /**
     * Pure, read-only host detection shared by the admin page and the CLI.
     *
     * @return list<array{id: string, label: string, detected: bool, mcp_registered: ?bool, config_paths: list<string>}>
     */
    public static function detectHosts(string $home, string $repository = ''): array
    {
        $home = rtrim($home, '/\\');
        $repository = rtrim($repository, '/\\');
        $rows = [];
        foreach (self::HOST_SPECS as $id => $spec) {
            $paths = [];
            foreach ($spec['home'] as $relative) {
                $candidate = $home . '/' . $relative;
                if (file_exists($candidate)) {
                    $paths[] = $candidate;
                }
            }
            if ($repository !== '') {
                foreach ($spec['project'] as $relative) {
                    $candidate = $repository . '/' . $relative;
                    if (file_exists($candidate)) {
                        $paths[] = $candidate;
                    }
                }
            }
            $rows[] = [
                'id' => $id,
                'label' => $spec['label'],
                'detected' => $paths !== [],
                'mcp_registered' => self::registrationState($paths, (array) ($spec['markers'] ?? [])),
                'config_paths' => $paths,
            ];
        }
        usort($rows, static fn (array $left, array $right): int => [$right['detected'], $left['label']] <=> [$left['detected'], $right['label']]);

        return $rows;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $markers host-specific proof strings (defaults to our server names)
     */
    private static function registrationState(array $paths, array $markers = []): ?bool
    {
        $files = array_values(array_filter($paths, static fn (string $path): bool => is_file($path) && is_readable($path)));
        if ($files === []) {
            return null;
        }
        $needles = $markers !== [] ? $markers : [self::SERVER_NAME, 'weline_project_intelligence'];
        foreach ($files as $path) {
            if (filesize($path) > 1_048_576) {
                continue;
            }
            $content = (string) file_get_contents($path);
            foreach ($needles as $needle) {
                if ($needle !== '' && str_contains($content, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): ?string
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(array_merge(['git', '-C', $this->repository()], $arguments), $descriptors, $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $value = trim((string) $stdout);

        return $code === 0 && $value !== '' ? $value : null;
    }

    /** @return list<array<string, mixed>> */
    private function readProjectsFromDatabase(string $database): array
    {
        try {
            $pdo = new PDO('sqlite:' . $database, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 1,
            ]);
            $exists = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'projects'")->fetchColumn();
            if ($exists === false) {
                return [];
            }
            $statement = $pdo->query(
                'SELECT p.id, p.name, p.root_fingerprint, p.updated_at,
                        (SELECT l.canonical_path FROM project_locations l
                          WHERE l.project_id = p.id
                          ORDER BY l.is_primary DESC, l.last_confirmed_at DESC LIMIT 1) AS path
                   FROM projects p
                  ORDER BY p.updated_at DESC
                  LIMIT 200',
            );
            $rows = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $path = (string) ($row['path'] ?? '');
                $rows[] = [
                    'id' => (string) ($row['id'] ?? ''),
                    'name' => (string) ($row['name'] ?? ''),
                    'path' => $path,
                    'directory' => $path !== '' ? basename($path) : '',
                    'root_fingerprint' => (string) ($row['root_fingerprint'] ?? ''),
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                    'source' => 'database',
                ];
            }

            return $rows;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private function projectDirectories(): array
    {
        $root = $this->dataDir() . '/projects';
        if (!is_dir($root)) {
            return [];
        }
        $rows = [];
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $root . '/' . $entry;
            if (!is_dir($path)) {
                continue;
            }
            $locations = $this->projectLocations($path . '/learning.db');
            $primary = self::primaryLocation($locations);
            $rows[] = [
                'id' => $entry,
                'name' => $primary !== '' ? basename($primary) : (strlen($entry) > 12 ? substr($entry, 0, 12) : $entry),
                'path' => $primary !== '' ? $primary : $path,
                'directory' => $primary !== '' ? basename($primary) : $entry,
                'index_path' => $path,
                'locations' => $locations,
                'root_fingerprint' => (string) $entry,
                'updated_at' => gmdate('c', (int) filemtime($path)),
                'source' => 'directory',
            ];
        }
        usort($rows, static fn (array $left, array $right): int => strcmp((string) $right['updated_at'], (string) $left['updated_at']));

        return $rows;
    }

    /**
     * Working-directory mappings stored in a project's own learning database.
     *
     * @return list<string>
     */
    private function projectLocations(string $database): array
    {
        if (!is_file($database)) {
            return [];
        }
        try {
            $pdo = new PDO('sqlite:' . $database, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 1,
            ]);
            $exists = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'project_locations'")->fetchColumn();
            if ($exists === false) {
                return [];
            }
            $rows = $pdo->query(
                'SELECT canonical_path FROM project_locations ORDER BY is_primary DESC, last_confirmed_at DESC',
            )->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_unique(array_filter(array_map('strval', $rows))));
        } catch (\Throwable) {
            // Optional project database: unreadable means "no mapping known".
            return [];
        }
    }

    /** @param list<string> $locations */
    private static function primaryLocation(array $locations): string
    {
        $temporary = rtrim((string) (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()), '/\\');
        foreach ($locations as $location) {
            if (is_dir($location) && !str_starts_with(rtrim($location, '/\\'), $temporary)) {
                return $location;
            }
        }
        foreach ($locations as $location) {
            if (is_dir($location)) {
                return $location;
            }
        }

        return $locations[0] ?? '';
    }
}
