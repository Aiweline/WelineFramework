<?php

declare(strict_types=1);

namespace Weline\SiteSetupAssistant\Api;

/**
 * 建站任务 Provider：业务模块自声明任务条目并自检。
 * 建站助手只收集 Extends 实现并调用本接口，不拥有业务完成条件。
 */
interface SetupTaskProviderInterface
{
    /** 建站任务分组（默认）：上线/迁站检查项 */
    public const GROUP_SETUP = 'setup';

    /** 性能优化分组：影响缓存命中等的可关闭提示（达标则不展示） */
    public const GROUP_PERFORMANCE = 'performance';

    /**
     * @param array{website_id?:int,website_code?:string,storage_scope?:string} $context
     * @return list<array{
     *   code: string,
     *   title: string,
     *   tip: string,
     *   status: 'todo'|'doing'|'done',
     *   href?: string,
     *   category?: string,
     *   group?: 'setup'|'performance',
     *   module?: string,
     *   scenarios?: list<'new'|'migrate'>,
     *   parent_code?: string,
     *   sort?: int,
     *   meta?: array<string, mixed>
     * }>
     *
     * `meta.automation`（可选，AI 建站助手的执行边界）：
     * - `kind`: `auto_cli` = 可由 AI 执行声明的命令；`manual`（缺省）= 必须由人完成。
     * - `command`: `auto_cli` 必填的完整命令（如 `php bin/w cdn:rules:push:defaults --domain=example.com`）；缺命令按 manual 处理。
     * - `note`: 给人看的一句原因/入口说明。
     * 未声明或非法一律按 manual：AI 不得自造命令或把任务标成自动。
     */
    public function provideTasks(array $context = []): array;
}
