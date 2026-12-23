<?php

declare(strict_types=1);

use LearningMcp\Admin\AdminService;
use LearningMcp\ProcessRunner;

require_once dirname(__DIR__) . '/src/admin-bootstrap.php';

$failed = false;
$check = static function (bool $passed, string $label) use (&$failed): void {
    fwrite($passed ? STDOUT : STDERR, sprintf("[%s] %s\n", $passed ? 'PASS' : 'FAIL', $label));
    $failed = $failed || !$passed;
};

$temporary = sys_get_temp_dir() . '/weline-plugin-e2e-' . bin2hex(random_bytes(5));
$home = $temporary . '/home';
$repo = $temporary . '/repo';
mkdir($home . '/.learning-mcp', 0700, true);
mkdir($repo, 0700, true);
file_put_contents($home . '/.learning-mcp/config.yaml', implode("\n", [
    'data_dir: ' . $home . '/.learning-mcp',
    'analysis:',
    '  provider: none',
    'index:',
    '  bound_repository: ' . $repo,
    '',
]));

$cli = static function (array $arguments) use ($home, $repo): array {
    $command = array_merge([
        PHP_BINARY,
        dirname(__DIR__) . '/bin/weline-plugin',
    ], $arguments, [
        '--home=' . $home,
        '--repo=' . $repo,
        '--json',
    ]);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return ['code' => 1, 'data' => [], 'stderr' => 'proc_open failed'];
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'data' => json_decode($output, true), 'stderr' => $error];
};

try {
    $install = $cli(['host:install', '--host=cursor', '--yes']);
    $check($install['code'] === 0, 'host install exits cleanly');
    $mcpJson = json_decode((string) file_get_contents($home . '/.cursor/mcp.json'), true);
    $check(isset($mcpJson['mcpServers']['weline-project-intelligence']), 'host install registers the MCP server');

    $detect = $cli(['host:detect']);
    $detectedHosts = array_column((array) ($detect['data']['detections'] ?? []), 'host');
    $check(in_array('cursor', $detectedHosts, true), 'host detection recognizes the installed Cursor config');

    $import = $cli(['compliance:import', '--from=' . dirname(__DIR__) . '/compliance/rulesets']);
    $check($import['code'] === 0, 'compliance rulesets import');
    $scan = $cli(['compliance:scan', '--input=' . dirname(__DIR__) . '/compliance/fixtures/products.json']);
    $check($scan['code'] === 0, 'compliance scan runs');
    $findings = $cli(['compliance:findings']);
    $check(is_array($findings['data']) && count($findings['data']) > 10, 'compliance findings are queryable');

    $admin = new AdminService($repo, $home, $home . '/.learning-mcp');
    $overview = $admin->overview();
    $check(($overview['version'] ?? '') !== '', 'admin service reads the fresh install');
    $compliance = $admin->compliance();
    $check(($compliance['available'] ?? false) === true, 'admin reads the compliance database created by the CLI');
    $check(count($compliance['findings'] ?? []) > 10, 'admin shows the CLI scan findings');
    $check(($compliance['latest_scan']['summary']['total'] ?? 0) > 10, 'admin shows the latest scan summary');

    $protocolInput = implode("\n", [
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => [],
                'clientInfo' => ['name' => 'weline-plugin-e2e', 'version' => '1'],
            ],
        ], JSON_THROW_ON_ERROR),
        json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []], JSON_THROW_ON_ERROR),
    ]) . "\n";
    $protocol = (new ProcessRunner())->run(
        [PHP_BINARY, dirname(__DIR__) . '/bin/learning-mcp', '--config', $home . '/.learning-mcp/config.yaml'],
        $repo,
        $protocolInput,
        30,
        ['WELINE_MCP_TOOL_PROFILE' => 'compact'],
    );
    $responses = [];
    foreach (explode("\n", trim((string) $protocol['stdout'])) as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded) && isset($decoded['id'])) {
            $responses[(int) $decoded['id']] = $decoded;
        }
    }
    $check($protocol['exit_code'] === 0, 'MCP stdio process exits cleanly');
    $check(($responses[1]['result']['serverInfo']['name'] ?? '') !== '', 'MCP initialize returns server info');
    $check(count($responses[2]['result']['tools'] ?? []) >= 10, 'MCP tools/list returns the tool surface');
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
