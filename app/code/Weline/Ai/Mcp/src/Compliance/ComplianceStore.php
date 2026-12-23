<?php

declare(strict_types=1);

namespace LearningMcp\Compliance;

use PDO;

/**
 * Project-local SQLite store for compliance rulesets, scans, findings,
 * waivers and the audit trail. Uses its own database file so the MCP learning
 * store and its garbage collector are never touched.
 */
final class ComplianceStore
{
    public const SCHEMA_VERSION = 1;

    private PDO $db;

    public function __construct(string $path, bool $readOnly = false)
    {
        if ($readOnly) {
            if (!is_file($path)) {
                throw new \RuntimeException('Compliance database not found: ' . $path);
            }
        } else {
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new \RuntimeException('Unable to create compliance directory: ' . $directory);
            }
        }
        $this->db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        if ($readOnly) {
            $this->db->exec('PRAGMA query_only=ON');

            return;
        }
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->migrate();
    }

    public function database(): PDO
    {
        return $this->db;
    }

    /** @param array<string, mixed> $ruleset */
    public function upsertRuleset(array $ruleset): void
    {
        $statement = $this->db->prepare(
            'INSERT OR REPLACE INTO compliance_rulesets
             (id, version, market, category, source, hash, json, imported_at)
             VALUES (:id, :version, :market, :category, :source, :hash, :json, :imported_at)',
        );
        $statement->execute([
            'id' => (string) $ruleset['id'],
            'version' => (int) ($ruleset['version'] ?? 1),
            'market' => implode(',', (array) ($ruleset['market'] ?? [])),
            'category' => implode(',', (array) ($ruleset['category'] ?? [])),
            'source' => (string) ($ruleset['_source'] ?? ''),
            'hash' => (string) ($ruleset['_hash'] ?? ''),
            'json' => json_encode($ruleset, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'imported_at' => gmdate('c'),
        ]);
    }

    /** @return list<array<string, mixed>> latest version per ruleset id */
    public function rulesets(): array
    {
        $rows = $this->db->query(
            'SELECT r.* FROM compliance_rulesets r
             JOIN (SELECT id, MAX(version) AS version FROM compliance_rulesets GROUP BY id) latest
               ON latest.id = r.id AND latest.version = r.version
             ORDER BY r.id',
        )->fetchAll();
        foreach ($rows as &$row) {
            $row['document'] = json_decode((string) $row['json'], true);
            unset($row['json']);
        }
        unset($row);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function ruleset(string $id, ?int $version = null): ?array
    {
        if ($version === null) {
            $statement = $this->db->prepare('SELECT * FROM compliance_rulesets WHERE id = :id ORDER BY version DESC LIMIT 1');
            $statement->execute(['id' => $id]);
        } else {
            $statement = $this->db->prepare('SELECT * FROM compliance_rulesets WHERE id = :id AND version = :version LIMIT 1');
            $statement->execute(['id' => $id, 'version' => $version]);
        }
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $row['document'] = json_decode((string) $row['json'], true);
        unset($row['json']);

        return $row;
    }

    /** @param array<string, mixed> $meta @return array<string, mixed> */
    public function startScan(array $meta): array
    {
        $scan = [
            'id' => 'scan_' . bin2hex(random_bytes(8)),
            'project_id' => (string) ($meta['project_id'] ?? ''),
            'ruleset_ids' => implode(',', (array) ($meta['ruleset_ids'] ?? [])),
            'input_hash' => (string) ($meta['input_hash'] ?? ''),
            'status' => 'running',
            'started_at' => gmdate('c'),
        ];
        $statement = $this->db->prepare(
            'INSERT INTO compliance_scans (id, project_id, ruleset_ids, input_hash, status, started_at, summary_json)
             VALUES (:id, :project_id, :ruleset_ids, :input_hash, :status, :started_at, :summary_json)',
        );
        $statement->execute($scan + ['summary_json' => '{}']);

        return $scan;
    }

    /** @param array<string, mixed> $summary */
    public function finishScan(string $id, array $summary): void
    {
        $statement = $this->db->prepare(
            'UPDATE compliance_scans SET status = :status, finished_at = :finished_at, summary_json = :summary_json WHERE id = :id',
        );
        $statement->execute([
            'id' => $id,
            'status' => 'completed',
            'finished_at' => gmdate('c'),
            'summary_json' => json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @param array<string, mixed> $finding @return array<string, mixed> */
    public function addFinding(array $finding): array
    {
        $row = [
            'id' => 'find_' . bin2hex(random_bytes(8)),
            'scan_id' => (string) $finding['scan_id'],
            'rule_id' => (string) $finding['rule_id'],
            'product_ref' => (string) ($finding['product_ref'] ?? ''),
            'severity' => (string) ($finding['severity'] ?? 'medium'),
            'message' => (string) ($finding['message'] ?? ''),
            'evidence_json' => json_encode($finding['evidence'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'remediation' => (string) ($finding['remediation'] ?? ''),
            'status' => 'open',
            'created_at' => gmdate('c'),
        ];
        $statement = $this->db->prepare(
            'INSERT INTO compliance_findings
             (id, scan_id, rule_id, product_ref, severity, message, evidence_json, remediation, status, created_at)
             VALUES (:id, :scan_id, :rule_id, :product_ref, :severity, :message, :evidence_json, :remediation, :status, :created_at)',
        );
        $statement->execute($row);
        $row['evidence'] = json_decode($row['evidence_json'], true);
        unset($row['evidence_json']);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function findings(?string $scanId = null, ?string $severity = null, int $limit = 200): array
    {
        $sql = 'SELECT * FROM compliance_findings WHERE 1 = 1';
        $parameters = [];
        if ($scanId !== null && $scanId !== '') {
            $sql .= ' AND scan_id = :scan_id';
            $parameters['scan_id'] = $scanId;
        }
        if ($severity !== null && $severity !== '') {
            $sql .= ' AND severity = :severity';
            $parameters['severity'] = $severity;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . max(1, $limit);
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        $rows = $statement->fetchAll();
        foreach ($rows as &$row) {
            $row['evidence'] = json_decode((string) $row['evidence_json'], true);
            unset($row['evidence_json']);
        }
        unset($row);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function finding(string $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM compliance_findings WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $row['evidence'] = json_decode((string) $row['evidence_json'], true);
        unset($row['evidence_json']);
        $waiver = $this->db->prepare('SELECT * FROM compliance_waivers WHERE finding_id = :id ORDER BY created_at DESC LIMIT 1');
        $waiver->execute(['id' => $id]);
        $row['waiver'] = $waiver->fetch() ?: null;

        return $row;
    }

    public function setFindingStatus(string $id, string $status): void
    {
        $statement = $this->db->prepare('UPDATE compliance_findings SET status = :status WHERE id = :id');
        $statement->execute(['id' => $id, 'status' => $status]);
    }

    /** @return array<string, mixed> */
    public function waive(string $findingId, string $reason, string $owner, ?string $expiresAt = null): array
    {
        if ($this->finding($findingId) === null) {
            throw new \RuntimeException('Unknown finding: ' . $findingId);
        }
        $waiver = [
            'id' => 'waive_' . bin2hex(random_bytes(8)),
            'finding_id' => $findingId,
            'reason' => $reason,
            'owner' => $owner,
            'expires_at' => $expiresAt,
            'created_at' => gmdate('c'),
        ];
        $statement = $this->db->prepare(
            'INSERT INTO compliance_waivers (id, finding_id, reason, owner, expires_at, created_at)
             VALUES (:id, :finding_id, :reason, :owner, :expires_at, :created_at)',
        );
        $statement->execute($waiver);
        $this->setFindingStatus($findingId, 'waived');
        $this->audit($owner, 'compliance.waive', $findingId, ['reason' => $reason, 'expires_at' => $expiresAt]);

        return $waiver;
    }

    /** @param array<string, mixed> $detail */
    public function audit(string $actor, string $action, string $target = '', array $detail = []): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO compliance_audit (at, actor, action, target, detail_json)
             VALUES (:at, :actor, :action, :target, :detail_json)',
        );
        $statement->execute([
            'at' => gmdate('c'),
            'actor' => $actor,
            'action' => $action,
            'target' => $target,
            'detail_json' => json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function auditTail(int $limit = 50): array
    {
        $statement = $this->db->query('SELECT * FROM compliance_audit ORDER BY id DESC LIMIT ' . max(1, $limit));
        $rows = $statement->fetchAll();
        foreach ($rows as &$row) {
            $row['detail'] = json_decode((string) $row['detail_json'], true);
            unset($row['detail_json']);
        }
        unset($row);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function latestScan(): ?array
    {
        $row = $this->db->query('SELECT * FROM compliance_scans ORDER BY started_at DESC LIMIT 1')->fetch();
        if (!is_array($row)) {
            return null;
        }
        $row['summary'] = json_decode((string) $row['summary_json'], true);
        unset($row['summary_json']);

        return $row;
    }

    private function migrate(): void
    {
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS compliance_rulesets (
    id TEXT NOT NULL,
    version INTEGER NOT NULL,
    market TEXT NOT NULL DEFAULT '',
    category TEXT NOT NULL DEFAULT '',
    source TEXT NOT NULL DEFAULT '',
    hash TEXT NOT NULL,
    json TEXT NOT NULL,
    imported_at TEXT NOT NULL,
    PRIMARY KEY (id, version)
);
CREATE TABLE IF NOT EXISTS compliance_scans (
    id TEXT PRIMARY KEY,
    project_id TEXT NOT NULL DEFAULT '',
    ruleset_ids TEXT NOT NULL DEFAULT '',
    input_hash TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'running',
    started_at TEXT NOT NULL,
    finished_at TEXT,
    summary_json TEXT NOT NULL DEFAULT '{}'
);
CREATE TABLE IF NOT EXISTS compliance_findings (
    id TEXT PRIMARY KEY,
    scan_id TEXT NOT NULL,
    rule_id TEXT NOT NULL,
    product_ref TEXT NOT NULL DEFAULT '',
    severity TEXT NOT NULL,
    message TEXT NOT NULL DEFAULT '',
    evidence_json TEXT NOT NULL DEFAULT '{}',
    remediation TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'open',
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_compliance_findings_scan ON compliance_findings(scan_id);
CREATE TABLE IF NOT EXISTS compliance_waivers (
    id TEXT PRIMARY KEY,
    finding_id TEXT NOT NULL,
    reason TEXT NOT NULL,
    owner TEXT NOT NULL,
    expires_at TEXT,
    created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS compliance_audit (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    at TEXT NOT NULL,
    actor TEXT NOT NULL,
    action TEXT NOT NULL,
    target TEXT NOT NULL DEFAULT '',
    detail_json TEXT NOT NULL DEFAULT '{}'
);
SQL);
    }
}
