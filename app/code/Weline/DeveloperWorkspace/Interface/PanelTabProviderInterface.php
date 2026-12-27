<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Interface;

/**
 * weline 面板一级/二级 Tab 元数据 Provider。
 *
 * 只产出可 JSON 序列化的 manifest，不返回 HTML 或 <script> 字符串；
 * 壳在前端按 manifest 异步水合 entry.js / entry.css 后调用 bundle 注册的 mount。
 */
interface PanelTabProviderInterface
{
    /**
     * @return array{
     *     id: string,
     *     parent?: string|null,
     *     module: string,
     *     title: string,
     *     icon?: string,
     *     order: int,
     *     areas?: list<string>,
     *     entry: array{js: string, css?: string},
     *     query_provider: string,
     *     allowed_operations: list<string>,
     *     contract_version?: string,
     *     command?: string,
     *     builtin_pane?: string,
     *     labels?: array<string, mixed>
     * }
     */
    public function getManifest(): array;

    /**
     * 轻量同步可用性判断（模块开关、area 匹配等），不做耗时探测。
     *
     * @param array{area: string, locale: string, is_backend: bool} $context
     */
    public function isAvailable(array $context): bool;
}
