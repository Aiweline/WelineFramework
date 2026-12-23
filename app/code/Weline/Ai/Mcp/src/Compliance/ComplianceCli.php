<?php

declare(strict_types=1);

namespace LearningMcp\Compliance;

use LearningMcp\Host\HostContext;

/**
 * `weline-plugin compliance:*` commands.
 */
final class ComplianceCli
{
    /** @param array<string, mixed> $options */
    public static function run(string $command, array $options, HostContext $context, bool $json): int
    {
        $database = (string) ($options['db'] ?? $context->home . '/.learning-mcp/compliance.db');
        $store = new ComplianceStore($database);
        $loader = new RulesetLoader($context->mcpRoot . '/compliance/rulesets');
        $scanner = new ComplianceScanner($store);

        return match ($command) {
            'compliance:rulesets' => self::rulesets($store, $json),
            'compliance:import' => self::import($store, $loader, $options, $json),
            'compliance:scan' => self::scan($store, $scanner, $options, $json),
            'compliance:findings' => self::findings($store, $options, $json),
            'compliance:waive' => self::waive($store, $options, $json),
            'compliance:explain' => self::explain($store, $options, $json),
            default => self::unknown($command),
        };
    }

    private static function rulesets(ComplianceStore $store, bool $json): int
    {
        $rows = array_map(
            static fn (array $row): array => [
                'id' => $row['id'],
                'version' => $row['version'],
                'name' => $row['document']['name'] ?? '',
                'market' => $row['market'],
                'category' => $row['category'],
                'hash' => $row['hash'],
                'imported_at' => $row['imported_at'],
            ],
            $store->rulesets(),
        );
        self::emit($rows, $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function import(ComplianceStore $store, RulesetLoader $loader, array $options, bool $json): int
    {
        $source = (string) ($options['from'] ?? '');
        if ($source === '') {
            fwrite(STDERR, "--from=<dir|file> is required\n");

            return 2;
        }
        $documents = is_dir($source) ? (new RulesetLoader($source))->loadDirectory() : [$loader->loadFile($source)];
        foreach ($documents as $document) {
            $store->upsertRuleset($document);
            $store->audit('weline-plugin-cli', 'compliance.ruleset.import', (string) $document['id'], [
                'version' => $document['version'],
                'hash' => $document['_hash'],
                'source' => $document['_source'],
            ]);
        }
        self::emit(array_map(
            static fn (array $document): array => [
                'id' => $document['id'],
                'version' => $document['version'],
                'requirements' => count((array) $document['requirements']),
                'source' => $document['_source'],
            ],
            $documents,
        ), $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function scan(ComplianceStore $store, ComplianceScanner $scanner, array $options, bool $json): int
    {
        $input = (string) ($options['input'] ?? '');
        if ($input === '' || !is_file($input)) {
            fwrite(STDERR, "--input=<products.json> must point to an existing file\n");

            return 2;
        }
        $decoded = json_decode((string) file_get_contents($input), true);
        if (!is_array($decoded)) {
            fwrite(STDERR, "Input is not valid JSON\n");

            return 2;
        }
        $products = isset($decoded['products']) && is_array($decoded['products']) ? $decoded['products'] : $decoded;
        $rulesets = array_values(array_filter(array_map('trim', explode(',', (string) ($options['ruleset'] ?? '')))));
        if ($rulesets === []) {
            $rulesets = array_map(static fn (array $row): string => (string) $row['id'], $store->rulesets());
        }
        if ($rulesets === []) {
            fwrite(STDERR, "No rulesets imported; run compliance:import first\n");

            return 2;
        }
        $result = $scanner->scan(
            array_values(array_filter($products, 'is_array')),
            $rulesets,
            (string) ($options['project'] ?? ''),
            'weline-plugin-cli',
        );
        if ($json) {
            self::emit($result, true);

            return 0;
        }
        fwrite(STDOUT, 'scan: ' . $result['scan'] . "\n");
        fwrite(STDOUT, 'summary: ' . json_encode($result['summary'], JSON_UNESCAPED_UNICODE) . "\n");
        foreach ($result['findings'] as $finding) {
            fwrite(STDOUT, sprintf(
                "  [%s] %s %s %s\n",
                strtoupper((string) $finding['severity']),
                $finding['product_ref'],
                $finding['rule_id'],
                $finding['message'],
            ));
        }

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function findings(ComplianceStore $store, array $options, bool $json): int
    {
        $rows = $store->findings(
            isset($options['scan']) ? (string) $options['scan'] : null,
            isset($options['severity']) ? (string) $options['severity'] : null,
            (int) ($options['limit'] ?? 200),
        );
        self::emit(array_map(
            static fn (array $row): array => [
                'id' => $row['id'],
                'scan' => $row['scan_id'],
                'rule' => $row['rule_id'],
                'product' => $row['product_ref'],
                'severity' => $row['severity'],
                'status' => $row['status'],
                'message' => $row['message'],
            ],
            $rows,
        ), $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function waive(ComplianceStore $store, array $options, bool $json): int
    {
        $finding = (string) ($options['finding'] ?? '');
        $reason = (string) ($options['reason'] ?? '');
        $owner = (string) ($options['owner'] ?? '');
        if ($finding === '' || $reason === '' || $owner === '') {
            fwrite(STDERR, "--finding, --reason and --owner are required\n");

            return 2;
        }
        self::emit($store->waive($finding, $reason, $owner, isset($options['expires']) ? (string) $options['expires'] : null), $json);

        return 0;
    }

    /** @param array<string, mixed> $options */
    private static function explain(ComplianceStore $store, array $options, bool $json): int
    {
        $finding = $store->finding((string) ($options['finding'] ?? ''));
        if ($finding === null) {
            fwrite(STDERR, "Unknown finding\n");

            return 2;
        }
        self::emit($finding, $json);

        return 0;
    }

    private static function unknown(string $command): int
    {
        fwrite(STDERR, 'Unknown compliance command: ' . $command . "\n");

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
                fwrite(STDOUT, $key . ': ' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            } else {
                fwrite(STDOUT, $key . ': ' . (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value) . "\n");
            }
        }
    }
}
