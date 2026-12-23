<?php

declare(strict_types=1);

use LearningMcp\Admin\AdminService;
use LearningMcp\ToolService;

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/Admin/AdminService.php';

$failed = false;
$check = static function (bool $passed, string $label) use (&$failed): void {
    fwrite($passed ? STDOUT : STDERR, sprintf("[%s] %s\n", $passed ? 'PASS' : 'FAIL', $label));
    $failed = $failed || !$passed;
};

$snapshot = static function (string $path) use (&$snapshot): array {
    if (!is_dir($path)) {
        return [];
    }
    $rows = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $item) {
        $rows[] = $item->getPathname();
    }
    sort($rows);

    return $rows;
};

$temporary = sys_get_temp_dir() . '/weline-admin-service-' . bin2hex(random_bytes(5));
mkdir($temporary . '/data/projects/abc123', 0700, true);
$projectDatabase = new PDO('sqlite:' . $temporary . '/data/projects/abc123/learning.db');
$projectDatabase->exec('CREATE TABLE project_locations (project_id TEXT, canonical_path TEXT, is_primary INTEGER, last_confirmed_at TEXT)');
$projectDatabase->exec("INSERT INTO project_locations VALUES ('abc123', '/Users/example/work', 1, '2026-12-21')");
$projectDatabase = null;
mkdir($temporary . '/home/.cursor', 0700, true);
file_put_contents(
    $temporary . '/home/.cursor/mcp.json',
    json_encode(['mcpServers' => ['weline-project-intelligence' => ['command' => 'php']]], JSON_PRETTY_PRINT),
);
mkdir($temporary . '/home/.config/opencode', 0700, true);
file_put_contents(
    $temporary . '/home/.config/opencode/opencode.json',
    json_encode(['mcp' => ['magpie' => ['type' => 'remote', 'url' => 'http://127.0.0.1:3425/mcp']]]),
);

try {
    $admin = new AdminService(dirname(__DIR__, 4), $temporary . '/home', $temporary . '/data');
    $overview = $admin->overview();
    $check(($overview['schema'] ?? '') === AdminService::SCHEMA, 'overview carries the admin schema');
    $check(($overview['version'] ?? '') === ToolService::VERSION, 'overview reports the runtime MCP version');
    $check(($overview['data_dir'] ?? '') === $temporary . '/data', 'overview honors the injected data dir');
    $check(($overview['project_count'] ?? -1) === 1, 'overview counts project directories when no database exists');
    $check(($overview['rule_count'] ?? 0) > 20, 'overview counts hard rules from the catalog');
    $check(($overview['skill_count'] ?? 0) > 0, 'overview counts skills');
    $check(($overview['host_count'] ?? 0) >= 1, 'overview counts detected hosts');

    $hosts = $admin->hosts();
    $cursor = null;
    foreach ($hosts as $host) {
        if (($host['id'] ?? '') === 'cursor') {
            $cursor = $host;
            break;
        }
    }
    $check(is_array($cursor) && ($cursor['detected'] ?? false) === true, 'cursor host detected from ~/.cursor/mcp.json');
    $check(($cursor['mcp_registered'] ?? null) === true, 'cursor registration detected by server name');
    $opencode = null;
    foreach ($hosts as $host) {
        if (($host['id'] ?? '') === 'opencode') {
            $opencode = $host;
            break;
        }
    }
    $check(
        is_array($opencode)
            && ($opencode['detected'] ?? false) === true
            && ($opencode['mcp_registered'] ?? null) === true,
        'opencode registration is recognized through the magpie gateway',
    );

    $projects = $admin->projects();
    $check(
        count($projects) === 1
            && ($projects[0]['source'] ?? '') === 'directory'
            && ($projects[0]['path'] ?? '') === '/Users/example/work'
            && ($projects[0]['directory'] ?? '') === 'work',
        'projects map to their working directory from the project database',
    );
    $check(count($admin->rules(3)) === 3, 'rules limit is honored');
    $check(
        count($admin->tools()) >= 10 && in_array('prepare_project', array_column($admin->tools(), 'name'), true),
        'tool surface exposes prepare_project and the stateless MCP tools',
    );
    $health = $admin->health();
    $check(count($health) === 5 && ($health[0]['status'] ?? '') === 'ok', 'health reports five checks with PHP ok');

    $noGit = new AdminService($temporary . '/repo', $temporary . '/home', $temporary . '/data');
    $check(($noGit->updateStatus()['available'] ?? true) === false, 'update status reports unavailable outside a git repository');
    $check(($admin->compliance()['available'] ?? true) === false, 'compliance snapshot is unavailable without a database');

    $before = $snapshot($temporary);
    $admin->overview();
    $admin->hosts();
    $admin->projects();
    $after = $snapshot($temporary);
    $check($before === $after, 'admin reads do not write to the data or home directories');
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
