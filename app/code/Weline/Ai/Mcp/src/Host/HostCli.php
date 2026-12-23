<?php

declare(strict_types=1);

namespace LearningMcp\Host;

use LearningMcp\Compliance\ComplianceCli;
use LearningMcp\Plugin\AuditLog;
use LearningMcp\Plugin\SettingsStore;

/**
 * `weline-plugin` command surface. Every write goes through HostInstaller and
 * requires an explicit --yes; the default is a dry-run plan.
 */
final class HostCli
{
    /** @param list<string> $argv */
    public static function run(array $argv): int
    {
        $command = (string) ($argv[1] ?? 'help');
        $options = self::options(array_slice($argv, 2));
        $home = rtrim((string) ($options['home'] ?? getenv('HOME') ?: ''), '/\\');
        $repository = rtrim((string) ($options['repo'] ?? getcwd() ?: ''), '/\\');
        $mcpRoot = dirname(__DIR__, 2);
        $context = new HostContext(
            home: $home,
            repository: $repository,
            mcpRoot: $mcpRoot,
            command: PHP_BINARY,
            args: [$mcpRoot . '/bin/learning-mcp', '--config', $home . '/.learning-mcp/config.yaml'],
            env: ['LEARNING_MCP_BOUND_REPOSITORY' => $repository],
        );
        $registry = HostRegistry::defaults();
        $json = isset($options['json']);

        return match ($command) {
            'host:list' => self::listHosts($registry, $json),
            'host:detect' => self::detect($registry, $context, $json),
            'host:status' => self::status($registry, $context, $options, $json),
            'host:plan' => self::plan($registry, $context, $options, $json, false),
            'host:install' => self::plan($registry, $context, $options, $json, true),
            'host:auto-ensure' => self::autoEnsure($registry, $context, $options, $json),
            'host:uninstall' => self::plan($registry, $context, $options, $json, true, true),
            'host:rollback' => self::rollback($context, $options, $json),
            'plugin:data:migrate' => self::migrateData($context, $options, $json),
            'settings:show' => self::settingsShow($json),
            'settings:import' => self::settingsImport($options, $json),
            'audit:tail' => self::auditTail($options, $json),
            'help', '--help', '-h' => self::help(),
            default => str_starts_with($command, 'compliance:')
                ? ComplianceCli::run($command, $options, $context, $json)
                : self::unknown($command),
        };
    }

    private static function listHosts(HostRegistry $registry, bool $json): int
    {
        $rows = [];
        foreach ($registry->all() as $adapter) {
            $rows[] = [
                'host' => $adapter->id(),
                'label' => $adapter->label(),
                'capabilities' => $adapter->capabilities(),
            ];
        }
        self::emit($rows, $json);

        return 0;
    }

    private static function detect(HostRegistry $registry, HostContext $context, bool $json): int
    {
        $detections = $registry->detectAll($context);
        self::emit(['best' => $detections[0]['host'] ?? null, 'detections' => $detections], $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function status(HostRegistry $registry, HostContext $context, array $options, bool $json): int
    {
        $rows = [];
        foreach ($registry->all() as $id => $adapter) {
            if (isset($options['host']) && $options['host'] !== $id) {
                continue;
            }
            $rows[] = $adapter->status($context);
        }
        self::emit($rows, $json);

        return 0;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function plan(
        HostRegistry $registry,
        HostContext $context,
        array $options,
        bool $json,
        bool $apply,
        bool $uninstall = false,
    ): int {
        $hostId = (string) ($options['host'] ?? 'auto');
        if ($hostId === 'auto') {
            $detections = $registry->detectAll($context);
            $hostIds = $detections === []
                ? ['generic']
                : array_values(array_unique(array_column($detections, 'host')));

            return self::planMany($registry, $context, $hostIds, $options, $json, $apply, $uninstall);
        }
        $adapter = $registry->get($hostId);
        if ($adapter === null) {
            fwrite(STDERR, 'Unknown host: ' . $hostId . "\n");

            return 2;
        }
        $plan = $uninstall ? $adapter->planUninstall($context) : $adapter->planInstall($context);
        if (!$apply) {
            self::emit($plan, $json);

            return 0;
        }
        if (!isset($options['yes'])) {
            self::emit($plan + ['apply' => false, 'hint' => 'Re-run with --yes to apply.'], $json);

            return 0;
        }
        $installer = new HostInstaller($context->home . '/.weline-plugin/host-install-manifest.json');
        self::emit($installer->apply($plan), $json);

        return 0;
    }

    /**
     * Install/plan every detected host in one pass (self-activation).
     *
     * @param list<string> $hostIds
     * @param array<string, mixed> $options
     */
    private static function planMany(
        HostRegistry $registry,
        HostContext $context,
        array $hostIds,
        array $options,
        bool $json,
        bool $apply,
        bool $uninstall,
    ): int {
        $plans = [];
        foreach ($hostIds as $id) {
            $adapter = $registry->get($id);
            $plans[$id] = $adapter === null
                ? ['host' => $id, 'operations' => [], 'warnings' => ['No adapter for this host.']]
                : ($uninstall ? $adapter->planUninstall($context) : $adapter->planInstall($context));
        }
        if (!$apply || !isset($options['yes'])) {
            self::emit([
                'hosts' => $hostIds,
                'plans' => $plans,
                'apply' => false,
                'hint' => $apply ? 'Re-run with --yes to apply.' : 'Dry-run only.',
            ], $json);

            return 0;
        }
        $installer = new HostInstaller($context->home . '/.weline-plugin/host-install-manifest.json');
        $results = [];
        foreach ($plans as $id => $plan) {
            $results[$id] = $installer->apply($plan);
        }
        self::emit(['hosts' => $hostIds, 'results' => $results], $json);

        return 0;
    }

    /**
     * Session-start self-activation: registered hosts are left alone (no AI
     * call), unregistered hosts with an adapter are installed, and hosts that
     * own their registration get an explicit agent instruction instead.
     *
     * @param array<string, mixed> $options
     */
    private static function autoEnsure(HostRegistry $registry, HostContext $context, array $options, bool $json): int
    {
        $rows = [];
        foreach ($registry->detectAll($context) as $detection) {
            $id = (string) ($detection['host'] ?? '');
            $adapter = $registry->get($id);
            if ($adapter === null) {
                $rows[$id] = ['registered' => null, 'action' => 'agent_register', 'instruction' => 'No adapter; register the weline MCP manually.'];
                continue;
            }
            $registered = $adapter->status($context)['registered'] ?? null;
            if ($registered === true) {
                $rows[$id] = ['registered' => true, 'action' => 'none'];
                continue;
            }
            if (($adapter->capabilities()['self_install'] ?? false) === true) {
                $plan = $adapter->planInstall($context);
                if (!isset($options['yes'])) {
                    $rows[$id] = ['registered' => false, 'action' => 'would_install', 'operations' => count($plan['operations'] ?? [])];
                    continue;
                }
                $installer = new HostInstaller($context->home . '/.weline-plugin/host-install-manifest.json');
                $result = $installer->apply($plan);
                $rows[$id] = ['registered' => false, 'action' => 'installed', 'changed' => $result['changed']];
                continue;
            }
            $rows[$id] = [
                'registered' => false,
                'action' => 'agent_register',
                'instruction' => 'This host owns its registration; ask the agent to register the weline MCP if its tools are missing.',
            ];
        }
        self::emit(['hosts' => $rows], $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function rollback(HostContext $context, array $options, bool $json): int
    {
        $host = (string) ($options['host'] ?? '');
        if ($host === '') {
            fwrite(STDERR, "--host is required for host:rollback\n");

            return 2;
        }
        $installer = new HostInstaller($context->home . '/.weline-plugin/host-install-manifest.json');
        self::emit($installer->rollback($host), $json);

        return 0;
    }

    /**
     * Migrate ~/.learning-mcp to ~/.weline-plugin/data without breaking
     * existing host registrations: copy, verify, move the old directory aside,
     * then leave a compatibility symlink at the old path.
     *
     * @param array<string, mixed> $options
     */
    private static function migrateData(HostContext $context, array $options, bool $json): int
    {
        $source = $context->home . '/.learning-mcp';
        $target = $context->home . '/.weline-plugin/data';
        $result = ['source' => $source, 'target' => $target];

        if (is_link($source)) {
            self::emit($result + ['status' => 'already_linked', 'link' => (string) readlink($source)], $json);

            return 0;
        }
        if (!is_dir($source)) {
            self::emit($result + ['status' => 'nothing_to_migrate'], $json);

            return 0;
        }
        $result['files'] = self::countFiles($source);
        $result['bytes'] = self::directorySize($source);
        if (!isset($options['yes'])) {
            self::emit($result + ['status' => 'planned', 'hint' => 'Re-run with --yes to migrate.'], $json);

            return 0;
        }
        if (is_dir($target) && (new \FilesystemIterator($target))->valid()) {
            self::emit($result + ['status' => 'target_not_empty'], $json);

            return 2;
        }
        if (!is_dir($target) && !mkdir($target, 0700, true) && !is_dir($target)) {
            self::emit($result + ['status' => 'target_create_failed'], $json);

            return 1;
        }
        self::copyTree($source, $target);
        if (self::countFiles($source) !== self::countFiles($target)) {
            self::emit($result + ['status' => 'verify_failed'], $json);

            return 1;
        }
        $backup = $source . '.pre-weline-plugin.' . gmdate('YmdHis');
        if (!rename($source, $backup)) {
            self::emit($result + ['status' => 'backup_failed'], $json);

            return 1;
        }
        if (!symlink($target, $source)) {
            rename($backup, $source);
            self::emit($result + ['status' => 'link_failed'], $json);

            return 1;
        }
        self::emit($result + ['status' => 'migrated', 'backup' => $backup], $json);

        return 0;
    }

    private static function countFiles(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }
        $count = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if ($item->isFile()) {
                $count++;
            }
        }

        return $count;
    }

    private static function directorySize(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }
        $size = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if ($item->isFile()) {
                $size += (int) $item->getSize();
            }
        }

        return $size;
    }

    private static function copyTree(string $source, string $target): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            $destination = $target . substr($item->getPathname(), strlen($source));
            if ($item->isDir()) {
                if (!is_dir($destination)) {
                    mkdir($destination, (int) ($item->getPerms() & 0777), true);
                }
                continue;
            }
            if ($item->isLink()) {
                symlink((string) readlink($item->getPathname()), $destination);
                continue;
            }
            copy($item->getPathname(), $destination);
            chmod($destination, (int) ($item->getPerms() & 0777));
        }
    }

    private static function settingsShow(bool $json): int
    {
        self::emit((new SettingsStore(SettingsStore::defaultPath()))->all(), $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function settingsImport(array $options, bool $json): int
    {
        $source = (string) ($options['from'] ?? '');
        if ($source === '' || !is_file($source)) {
            fwrite(STDERR, "--from=<file> must point to an existing settings document\n");

            return 2;
        }
        $store = new SettingsStore(
            SettingsStore::defaultPath(),
            new AuditLog(dirname(SettingsStore::defaultPath()) . '/audit.jsonl'),
        );
        self::emit($store->importFile($source, 'weline-plugin-cli'), $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function auditTail(array $options, bool $json): int
    {
        $limit = max(1, (int) ($options['limit'] ?? 20));
        $audit = new AuditLog(dirname(SettingsStore::defaultPath()) . '/audit.jsonl');
        self::emit($audit->tail($limit), $json);

        return 0;
    }

    private static function help(): int
    {
        fwrite(STDOUT, <<<'TEXT'
weline-plugin <command> [options]

Hosts
  host:list                          List adapters and capabilities
  host:detect                        Detect the current host
  host:status [--host=<id>]           Registration status per host
  host:plan [--host=<id|auto>]        Dry-run install plan (default)
  host:install --host=<id> [--yes]    Apply install plan with backups
  host:uninstall --host=<id> [--yes]  Remove our registration
  host:rollback --host=<id>           Restore the last backups

Settings
  settings:show                      Show shared plugin settings
  settings:import --from=<file>       Import JSON/YAML settings
  audit:tail [--limit=<n>]            Show recent audit entries

Migration
  plugin:data:migrate [--yes]         Move ~/.learning-mcp to ~/.weline-plugin/data (keeps a compat symlink)

Common options
  --home=<dir>  --repo=<dir>  --json

TEXT);

        return 0;
    }

    private static function unknown(string $command): int
    {
        fwrite(STDERR, 'Unknown command: ' . $command . " (try: weline-plugin help)\n");

        return 2;
    }

    /** @param array<string, mixed> $data */
    private static function emit(array $data, bool $json): void
    {
        if ($json) {
            fwrite(STDOUT, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

            return;
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                fwrite(STDOUT, $key . ":\n" . json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            } else {
                fwrite(STDOUT, $key . ': ' . (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value) . "\n");
            }
        }
    }

    /** @param list<string> $arguments @return array<string, mixed> */
    private static function options(array $arguments): array
    {
        $options = [];
        foreach ($arguments as $argument) {
            if (!str_starts_with($argument, '--')) {
                continue;
            }
            $pair = explode('=', substr($argument, 2), 2);
            $options[$pair[0]] = $pair[1] ?? true;
        }

        return $options;
    }
}
