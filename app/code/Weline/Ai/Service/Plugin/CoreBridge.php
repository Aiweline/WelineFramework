<?php

declare(strict_types=1);

namespace Weline\Ai\Service\Plugin;

use LearningMcp\Admin\AdminService;
use LearningMcp\Compliance\ComplianceAdmin;
use LearningMcp\Compliance\ComplianceStore;
use LearningMcp\Compliance\RulesetLoader;
use LearningMcp\Plugin\AuditLog;
use LearningMcp\Plugin\SettingsStore;

/**
 * Bridges the Weline framework backend to the dependency-free weline-mcp core.
 *
 * The MCP keeps its own manual bootstrap because it must also run inside hosts
 * that have no Weline framework. This bridge is the only place the framework
 * loads it, so the dependency direction stays one-way: Weline_Ai -> MCP.
 */
final class CoreBridge
{
    private ?AdminService $admin = null;

    private bool $loaded = false;

    public function admin(): AdminService
    {
        $this->load();
        $repository = defined('BP') ? rtrim(BP, '/\\') : (string) getcwd();

        return $this->admin ??= new AdminService($repository);
    }

    public function settings(): SettingsStore
    {
        $this->load();

        return new SettingsStore(SettingsStore::defaultPath(), $this->audit());
    }

    public function audit(): AuditLog
    {
        $this->load();

        return new AuditLog(dirname(SettingsStore::defaultPath()) . '/audit.jsonl');
    }

    public function complianceStore(): ComplianceStore
    {
        $this->load();

        return new ComplianceStore($this->mcpDataDir() . '/compliance.db');
    }

    public function rulesetLoader(): RulesetLoader
    {
        $this->load();

        return new RulesetLoader(BP . 'app/code/Weline/Ai/Mcp/compliance/rulesets');
    }

    public function complianceAdmin(): ComplianceAdmin
    {
        return new ComplianceAdmin($this->complianceStore(), $this->rulesetLoader());
    }

    private function mcpDataDir(): string
    {
        $configured = getenv('LEARNING_MCP_DATA_DIR');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim($configured, '/\\');
        }

        return rtrim((string) getenv('HOME'), '/\\') . '/.learning-mcp';
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $bootstrap = BP . 'app/code/Weline/Ai/Mcp/src/admin-bootstrap.php';
        if (!is_file($bootstrap)) {
            throw new \RuntimeException('weline-mcp admin bootstrap not found: ' . $bootstrap);
        }
        require_once $bootstrap;
        $this->loaded = true;
    }
}
