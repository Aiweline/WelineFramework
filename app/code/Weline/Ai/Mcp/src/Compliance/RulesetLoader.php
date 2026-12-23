<?php

declare(strict_types=1);

namespace LearningMcp\Compliance;

/**
 * Loads, validates and fingerprints compliance rulesets. Rules are data:
 * adding a regulation must not require touching the scanner.
 */
final class RulesetLoader
{
    public const SCHEMA = 'weline-compliance-ruleset.v1';

    public const KINDS = [
        'required_field',
        'forbidden_claim',
        'substance_limit',
        'required_document',
        'label_element',
        'attribute_consistency',
        'battery_transport',
        'packaging_epr',
    ];

    public const SEVERITIES = ['critical', 'high', 'medium', 'low', 'info'];

    public function __construct(private readonly string $directory)
    {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /** @return list<array<string, mixed>> */
    public function loadDirectory(): array
    {
        $rows = [];
        foreach (glob($this->directory . '/*.json') ?: [] as $path) {
            $rows[] = $this->loadFile($path);
        }
        usort($rows, static fn (array $left, array $right): int => strcmp((string) $left['id'], (string) $right['id']));

        return $rows;
    }

    /** @return array<string, mixed> */
    public function loadFile(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Ruleset is not a JSON object: ' . $path);
        }

        return self::validate($decoded, $path);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function validate(array $document, string $source = ''): array
    {
        if (($document['schema'] ?? '') !== self::SCHEMA) {
            throw new \RuntimeException('Invalid ruleset schema: ' . $source);
        }
        $id = trim((string) ($document['id'] ?? ''));
        if ($id === '' || preg_match('/^[a-z0-9][a-z0-9._-]*$/', $id) !== 1) {
            throw new \RuntimeException('Ruleset id must be a lowercase slug: ' . $source);
        }
        $requirements = $document['requirements'] ?? null;
        if (!is_array($requirements) || $requirements === []) {
            throw new \RuntimeException('Ruleset has no requirements: ' . $id);
        }
        $seen = [];
        foreach ($requirements as $requirement) {
            if (!is_array($requirement)) {
                throw new \RuntimeException('Ruleset requirement must be an object: ' . $id);
            }
            $ruleId = trim((string) ($requirement['id'] ?? ''));
            if ($ruleId === '' || isset($seen[$ruleId])) {
                throw new \RuntimeException('Ruleset requirement id is empty or duplicated: ' . $id . ' / ' . $ruleId);
            }
            $seen[$ruleId] = true;
            if (!in_array((string) ($requirement['kind'] ?? ''), self::KINDS, true)) {
                throw new \RuntimeException('Unknown requirement kind: ' . $id . ' / ' . $ruleId);
            }
            if (!in_array((string) ($requirement['severity'] ?? ''), self::SEVERITIES, true)) {
                throw new \RuntimeException('Unknown requirement severity: ' . $id . ' / ' . $ruleId);
            }
        }
        foreach (['market', 'category'] as $listKey) {
            if (isset($document[$listKey]) && !is_array($document[$listKey])) {
                throw new \RuntimeException('Ruleset ' . $listKey . ' must be a list: ' . $id);
            }
        }
        $document['version'] = max(1, (int) ($document['version'] ?? 1));
        $document['name'] = (string) ($document['name'] ?? $id);
        $document['_source'] = $source;
        $document['_hash'] = hash('sha256', json_encode([
            $document['id'],
            $document['version'],
            $document['requirements'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');

        return $document;
    }
}
