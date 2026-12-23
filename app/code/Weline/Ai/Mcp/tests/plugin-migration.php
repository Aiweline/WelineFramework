<?php

declare(strict_types=1);

$failed = false;
$check = static function (bool $passed, string $label) use (&$failed): void {
    fwrite($passed ? STDOUT : STDERR, sprintf("[%s] %s\n", $passed ? 'PASS' : 'FAIL', $label));
    $failed = $failed || !$passed;
};

$temporary = sys_get_temp_dir() . '/weline-plugin-migration-' . bin2hex(random_bytes(5));
mkdir($temporary . '/home/.learning-mcp/projects/abc', 0700, true);
file_put_contents($temporary . '/home/.learning-mcp/config.yaml', "data_dir: ~/.learning-mcp\n");
file_put_contents($temporary . '/home/.learning-mcp/projects/abc/index.sqlite', str_repeat('x', 128));

$run = static function (array $extra) use ($temporary): array {
    $command = array_merge([
        PHP_BINARY,
        dirname(__DIR__) . '/bin/weline-plugin',
        'plugin:data:migrate',
        '--home=' . $temporary . '/home',
        '--repo=' . $temporary . '/repo',
        '--json',
    ], $extra);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return ['code' => 1, 'data' => [], 'stderr' => 'proc_open failed'];
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return ['code' => $code, 'data' => json_decode($output, true), 'stderr' => $error];
};

try {
    $dry = $run([]);
    $check($dry['code'] === 0 && ($dry['data']['status'] ?? '') === 'planned', 'dry-run plans without migrating');
    $check(is_dir($temporary . '/home/.learning-mcp') && !is_link($temporary . '/home/.learning-mcp'), 'dry-run leaves the source untouched');
    $check(($dry['data']['files'] ?? 0) === 2, 'dry-run counts files');

    $apply = $run(['--yes']);
    $check($apply['code'] === 0 && ($apply['data']['status'] ?? '') === 'migrated', 'apply migrates the data directory');
    $check(is_link($temporary . '/home/.learning-mcp'), 'old path becomes a compatibility symlink');
    $check(is_file($temporary . '/home/.weline-plugin/data/config.yaml'), 'files are copied to the new path');
    $check(is_file($temporary . '/home/.weline-plugin/data/projects/abc/index.sqlite'), 'nested files are copied');
    $check(is_dir($apply['data']['backup'] ?? ''), 'the original directory is kept as a backup');

    $again = $run(['--yes']);
    $check(($again['data']['status'] ?? '') === 'already_linked', 'second migration is a no-op');
} finally {
    if (is_dir($temporary)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file->isLink() || $file->isFile()) {
                @unlink($file->getPathname());
            } elseif ($file->isDir()) {
                @rmdir($file->getPathname());
            }
        }
        @rmdir($temporary);
    }
}

exit($failed ? 1 : 0);
