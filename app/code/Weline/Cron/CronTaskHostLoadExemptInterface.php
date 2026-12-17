<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Cron;

/**
 * 主机负载闸门豁免声明（可选实现）。
 *
 * 自动调度在主机负载超过阈值时进入 shed 模式：只放行「不跑就站死」的哨兵/GC
 * 任务，其余批量任务本轮跳过。豁免身份由任务类自己声明，而不是只靠
 * CronHostLoadGate::EXEMPT_EXECUTE_NAMES 名单——名单按 execute_name 字符串
 * 匹配，新增清理任务漏登记就会被静默饿死（2026-12-17 实证：cache_cleanup
 * 连续多日 02:00 被 shed，var/cache 过期文件无人回收）。
 *
 * 约定：
 * - 不实现本接口 = 不豁免，完全向后兼容。
 * - 只允许声明「轻量且必须执行」的任务（GC/清理/哨兵类）；批量任务
 *   （SEO、i18n、feed、翻译等）禁止实现本接口换取放行。
 * - 返回 false 等价于不实现；名单豁免仍然生效（遗留中文 execute_name
 *   快照等历史行继续由名单兜底）。
 */
interface CronTaskHostLoadExemptInterface
{
    /**
     * 主机高负载 shed 模式下本任务是否必须执行。
     */
    public function isHostLoadExempt(): bool;
}
