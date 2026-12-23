<?php

declare(strict_types=1);

namespace LearningMcp\Compliance;

/**
 * Write facade shared by the backend admin and future MCP admin tools.
 * Keeps controllers free of compliance business logic.
 */
final class ComplianceAdmin
{
    public function __construct(
        private readonly ComplianceStore $store,
        private readonly RulesetLoader $loader,
    ) {
    }

    /** @return list<array{id: string, version: int}> */
    public function importBundled(string $actor): array
    {
        $rows = [];
        foreach ($this->loader->loadDirectory() as $document) {
            $this->store->upsertRuleset($document);
            $this->store->audit($actor, 'compliance.ruleset.import', (string) $document['id'], [
                'version' => (int) $document['version'],
                'hash' => (string) ($document['_hash'] ?? ''),
                'source' => (string) ($document['_source'] ?? ''),
            ]);
            $rows[] = ['id' => (string) $document['id'], 'version' => (int) $document['version']];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function scanFile(string $path, string $actor, string $projectId = ''): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException('Input file not found: ' . $path);
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Input is not valid JSON: ' . $path);
        }
        $products = is_array($decoded['products'] ?? null) ? $decoded['products'] : $decoded;
        $products = array_values(array_filter($products, 'is_array'));
        $ids = array_map(static fn (array $row): string => (string) $row['id'], $this->store->rulesets());
        if ($ids === []) {
            $this->importBundled($actor);
            $ids = array_map(static fn (array $row): string => (string) $row['id'], $this->store->rulesets());
        }

        return (new ComplianceScanner($this->store))->scan($products, $ids, $projectId, $actor);
    }

    /** @return array<string, mixed> */
    public function waive(string $findingId, string $reason, string $owner, ?string $expiresAt = null): array
    {
        return $this->store->waive($findingId, $reason, $owner, $expiresAt);
    }
}
