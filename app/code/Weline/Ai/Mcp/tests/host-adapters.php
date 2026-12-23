<?php

declare(strict_types=1);

use LearningMcp\Host\HostContext;
use LearningMcp\Host\HostInstaller;
use LearningMcp\Host\HostRegistry;

require_once dirname(__DIR__) . '/src/host-bootstrap.php';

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

$temporary = sys_get_temp_dir() . '/weline-host-adapters-' . bin2hex(random_bytes(5));
mkdir($temporary . '/home', 0700, true);
mkdir($temporary . '/repo', 0700, true);

try {
    $context = new HostContext(
        home: $temporary . '/home',
        repository: $temporary . '/repo',
        mcpRoot: dirname(__DIR__),
        command: 'php',
        args: ['/tmp/learning-mcp', '--config', $temporary . '/home/.learning-mcp/config.yaml'],
        env: ['LEARNING_MCP_BOUND_REPOSITORY' => $temporary . '/repo'],
    );
    $registry = HostRegistry::defaults();
    $ids = array_keys($registry->all());
    $check(count($ids) >= 6, 'registry ships at least six host adapters');
    foreach (['cursor', 'claude-code', 'vscode', 'codex', 'dsh', 'generic'] as $required) {
        $check(in_array($required, $ids, true), 'registry includes ' . $required);
    }

    $before = $snapshot($temporary);
    $plan = $registry->get('cursor')->planInstall($context);
    $detect = $registry->get('cursor')->detect($context);
    $check($detect === null, 'cursor is not detected before its config exists');
    $check($snapshot($temporary) === $before, 'planning and detection do not write');

    mkdir($temporary . '/home/.cursor', 0700, true);
    file_put_contents(
        $temporary . '/home/.cursor/mcp.json',
        json_encode([
            'mcpServers' => ['other-server' => ['command' => 'node']],
            'custom' => 42,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    );
    $detect = $registry->get('cursor')->detect($context);
    $check(is_array($detect) && $detect['confidence'] >= 80, 'cursor is detected from its config file');
    $check(($plan['operations'][0]['path'] ?? '') === $temporary . '/home/.cursor/mcp.json', 'cursor plan targets ~/.cursor/mcp.json');

    $installer = new HostInstaller($temporary . '/home/.weline-plugin/host-install-manifest.json');
    $result = $installer->apply($plan);
    $document = json_decode((string) file_get_contents($temporary . '/home/.cursor/mcp.json'), true);
    $check($result['changed'] === [$temporary . '/home/.cursor/mcp.json'], 'installer reports the changed file');
    $check(($document['mcpServers']['other-server']['command'] ?? '') === 'node', 'installer preserves other MCP servers');
    $check(($document['custom'] ?? null) === 42, 'installer preserves unrelated keys');
    $check(($document['mcpServers']['weline-project-intelligence']['command'] ?? '') === 'php', 'installer registers our server');
    $check(count($result['backups']) === 1 && is_file(array_values($result['backups'])[0]), 'installer keeps a backup');
    $check(is_file($temporary . '/home/.weline-plugin/host-install-manifest.json'), 'installer writes the rollback manifest');

    $second = $installer->apply($plan);
    $check($second['changed'] === [], 'second install is idempotent');

    $uninstall = $registry->get('cursor')->planUninstall($context);
    $installer->apply($uninstall);
    $document = json_decode((string) file_get_contents($temporary . '/home/.cursor/mcp.json'), true);
    $check(!isset($document['mcpServers']['weline-project-intelligence']), 'uninstall removes only our server');
    $check(($document['mcpServers']['other-server']['command'] ?? '') === 'node', 'uninstall keeps other servers');

    $rollback = $installer->rollback('cursor');
    $document = json_decode((string) file_get_contents($temporary . '/home/.cursor/mcp.json'), true);
    $check(count($rollback['restored']) === 2, 'rollback restores every backed-up generation');
    $check(
        !isset($document['mcpServers']['weline-project-intelligence'])
            && ($document['mcpServers']['other-server']['command'] ?? '') === 'node',
        'rollback returns the config to its original state',
    );

    file_put_contents($temporary . '/home/.cursor/mcp.json', '{broken');
    $threw = false;
    try {
        $installer->apply($plan);
    } catch (RuntimeException) {
        $threw = true;
    }
    $check($threw, 'installer refuses to rewrite invalid JSON');
    $check((string) file_get_contents($temporary . '/home/.cursor/mcp.json') === '{broken', 'installer leaves a corrupted config untouched');

    $claudePlan = $registry->get('claude-code')->planInstall($context);
    $check(($claudePlan['operations'][0]['path'] ?? '') === $temporary . '/repo/.mcp.json', 'claude-code targets the project .mcp.json');

    $codexPlan = $registry->get('codex')->planInstall($context);
    $codexInstaller = new HostInstaller($temporary . '/home/.weline-plugin/codex-manifest.json');
    $codexInstaller->apply($codexPlan);
    $codexInstaller->apply($codexPlan);
    $toml = (string) file_get_contents($temporary . '/home/.codex/config.toml');
    $check(substr_count($toml, '[mcp_servers.weline-project-intelligence]') === 1, 'codex block is appended exactly once');
    $check(str_contains($toml, 'args = ['), 'codex block carries args');
    $codexInstaller->apply($registry->get('codex')->planUninstall($context));
    $toml = (string) file_get_contents($temporary . '/home/.codex/config.toml');
    $check(!str_contains($toml, '[mcp_servers.weline-project-intelligence]'), 'codex uninstall removes the table');

    mkdir($temporary . '/home/.dsh', 0700, true);
    $dshDetect = $registry->get('dsh')->detect($context);
    $dshPlan = $registry->get('dsh')->planInstall($context);
    $check(is_array($dshDetect) && $dshDetect['host'] === 'dsh', 'dsh is detected from ~/.dsh');
    $check($dshPlan['operations'] === [] && $dshPlan['warnings'] !== [], 'dsh plan refuses to rewrite host config and explains why');
    $check($registry->get('dsh')->capabilities()['hooks_pre_tool'] === true, 'dsh advertises pre-tool hooks');
    $check($registry->get('dsh')->capabilities()['self_install'] === false, 'dsh does not claim self-install');
    $policyManifest = $temporary . '/home/.dsh/profiles/desktop/weline-better-dsh/packages/weline-policy/manifest.json';
    mkdir(dirname($policyManifest), 0700, true);
    file_put_contents($policyManifest, '{"schema":"weline-policy-package.v1"}');
    $dshStatus = $registry->get('dsh')->status($context);
    $check(($dshStatus['policy_manifest'] ?? null) === $policyManifest, 'dsh status exposes the shared policy manifest');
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
