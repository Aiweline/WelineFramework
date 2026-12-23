<?php

declare(strict_types=1);

use LearningMcp\Plugin\AuditLog;
use LearningMcp\Plugin\SettingsStore;

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/Plugin/AuditLog.php';
require_once dirname(__DIR__) . '/src/Plugin/SettingsStore.php';

$failed = false;
$check = static function (bool $passed, string $label) use (&$failed): void {
    fwrite($passed ? STDOUT : STDERR, sprintf("[%s] %s\n", $passed ? 'PASS' : 'FAIL', $label));
    $failed = $failed || !$passed;
};

$temporary = sys_get_temp_dir() . '/weline-plugin-settings-' . bin2hex(random_bytes(5));
mkdir($temporary, 0700, true);

try {
    $audit = new AuditLog($temporary . '/audit.jsonl');
    $store = new SettingsStore($temporary . '/settings.json', $audit);
    $all = $store->all();
    $check(($all['debugFirst'] ?? null) === true, 'defaults expose debugFirst=true');
    $check(($all['planCarrySteps'] ?? null) === 4, 'defaults expose planCarrySteps=4');
    $check(($all['driftMinCoverage'] ?? null) === 0.1, 'defaults expose driftMinCoverage=0.1');

    $saved = $store->setMany([
        'debugFirst' => 'off',
        'planCarrySteps' => 99,
        'driftMinCoverage' => 2.5,
        'adminUrl' => ' https://example.test/admin ',
        'totallyUnknown' => 'ignored',
    ], 'tester');
    $check(($saved['debugFirst'] ?? null) === false, 'bool strings coerce to false');
    $check(($saved['planCarrySteps'] ?? null) === 20, 'integer settings clamp to the declared maximum');
    $check(($saved['driftMinCoverage'] ?? null) === 1.0, 'ratio clamps to 1.0');
    $check(!array_key_exists('totallyUnknown', $saved), 'unknown keys are ignored');
    $check(is_file($temporary . '/settings.json'), 'settings file is written atomically');

    $reloaded = new SettingsStore($temporary . '/settings.json', $audit);
    $check(($reloaded->get('planCarrySteps') ?? null) === 20, 'values persist across instances');
    $check(($reloaded->get('debugFirst') ?? null) === false, 'persisted bool stays false');
    $check(($saved['adminUrl'] ?? '') === 'https://example.test/admin', 'string settings are trimmed');
    $check(($reloaded->get('adminUrl') ?? '') === 'https://example.test/admin', 'string settings persist across instances');

    file_put_contents($temporary . '/legacy.yaml', "truthAudit: false\nplanCarrySteps: 6\n");
    $imported = $reloaded->importFile($temporary . '/legacy.yaml', 'importer');
    $check(($imported['truthAudit'] ?? null) === false && ($imported['planCarrySteps'] ?? null) === 6, 'yaml import applies known keys');

    $tail = $audit->tail(10);
    $check(count($tail) === 2, 'audit log records each settings write');
    $check(($tail[0]['actor'] ?? '') === 'importer' && ($tail[0]['action'] ?? '') === 'settings.import', 'audit log keeps actor and action');

    $raw = (string) file_get_contents($temporary . '/settings.json');
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $check(($decoded['schema'] ?? '') === SettingsStore::SCHEMA, 'settings document carries the schema marker');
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
