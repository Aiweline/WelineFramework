<?php

declare(strict_types=1);

/**
 * Bootstrap for the host-adapter CLI and its tests. Kept separate from the
 * MCP server bootstrap: the plugin CLI must run without starting a server.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Plugin/AuditLog.php';
require_once __DIR__ . '/Plugin/SettingsStore.php';
require_once __DIR__ . '/Host/HostContext.php';
require_once __DIR__ . '/Host/HostAdapter.php';
require_once __DIR__ . '/Host/HostRegistry.php';
require_once __DIR__ . '/Host/Adapters/JsonMcpAdapter.php';
require_once __DIR__ . '/Host/Adapters/StandardJsonAdapters.php';
require_once __DIR__ . '/Host/Adapters/CodexAdapter.php';
require_once __DIR__ . '/Host/Adapters/DshAdapter.php';
require_once __DIR__ . '/Host/HostInstaller.php';
require_once __DIR__ . '/Compliance/RulesetLoader.php';
require_once __DIR__ . '/Compliance/ComplianceStore.php';
require_once __DIR__ . '/Compliance/ComplianceScanner.php';
require_once __DIR__ . '/Compliance/ComplianceCli.php';
