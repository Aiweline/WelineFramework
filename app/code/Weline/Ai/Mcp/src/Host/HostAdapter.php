<?php

declare(strict_types=1);

namespace LearningMcp\Host;

/**
 * One host editor integration.
 *
 * Shapes:
 * - detect():    array{host: string, confidence: int, evidence: list<string>}|null
 * - plan*():     array{host: string, operations: list<array{
 *                    path: string, format: string, action: string,
 *                    payload: mixed, description: string
 *                }>, warnings: list<string>}
 * - status():    array<string, mixed>
 * - capabilities(): array<string, bool>
 *
 * Operations are pure data: adapters never write. HostInstaller applies them
 * with backups, idempotency and a rollback manifest.
 */
interface HostAdapter
{
    public function id(): string;

    public function label(): string;

    /** @return array{host: string, confidence: int, evidence: list<string>}|null */
    public function detect(HostContext $context): ?array;

    /** @return array<string, bool> */
    public function capabilities(): array;

    /** @return array{host: string, operations: list<array<string, mixed>>, warnings: list<string>} */
    public function planInstall(HostContext $context): array;

    /** @return array<string, mixed> */
    public function status(HostContext $context): array;

    /** @return array{host: string, operations: list<array<string, mixed>>, warnings: list<string>} */
    public function planUninstall(HostContext $context): array;
}
