<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Interface;

/**
 * 速度/规范体检规则 Provider：各模块声明本模块负责的体检规则元数据。
 */
interface PageAuditRuleProviderInterface
{
    /**
     * @return list<array{
     *     id: string,
     *     group: string,
     *     title: string,
     *     description?: string,
     *     level_when_hit?: string,
     *     modes: list<string>,
     *     entry: array{js: string},
     *     labels?: array<string, mixed>
     * }>
     */
    public function getRuleManifests(): array;

    public function isAvailable(array $context): bool;
}
