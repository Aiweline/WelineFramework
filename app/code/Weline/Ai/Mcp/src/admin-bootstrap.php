<?php

declare(strict_types=1);

/**
 * Minimal bootstrap for framework-side admin consumers (Weline_Ai backend).
 * Loads the portable MCP classes needed by AdminService without starting the
 * MCP server, the scheduler, or any index worker.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Plugin/AuditLog.php';
require_once __DIR__ . '/Plugin/SettingsStore.php';
require_once __DIR__ . '/Admin/AdminService.php';
