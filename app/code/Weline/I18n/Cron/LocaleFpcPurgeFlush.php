<?php

declare(strict_types=1);

namespace Weline\I18n\Cron;

use Weline\Framework\Cron\CronTaskInterface;
use Weline\I18n\Extends\Module\Weline_Framework\Changed\Capability\LocaleFpcPurgeCapability;

/**
 * D-FW-C：i18n locale FPC purge 静默期尾随冲刷。
 *
 * 批量翻译战役中 publishLocale 每批一次，冷却窗内的发布记 pending 入
 * var/cache/i18n_locale_fpc_purge_state.json；本任务每分钟检查一次，某 locale
 * 安静满冷却后冲刷一次（trailing edge）——战役突发全程最多一次 purge，且最后
 * 一次发布的内容必然生效。
 *
 * 冲刷是顺手补刀而非唯一热源：StorefrontWarmup 相位循环本就会逐站重建被清的
 * locale 子树，无需在此精确预热 URL 集合。
 */
final class LocaleFpcPurgeFlush implements CronTaskInterface
{
    public function name(): string
    {
        return __('I18n 翻译发布 FPC 尾随冲刷');
    }

    public function execute_name(): string
    {
        return 'framework_i18n_locale_fpc_purge_flush';
    }

    public function tip(): string
    {
        return __('每分钟检查 i18n locale FPC purge 去抖状态：翻译战役期间冷却窗内被延迟的 locale，安静满冷却后对其 pg/{slot}/{locale}/ 子树做一次靶向冲刷（trailing edge 合并，绝不每批一次）。');
    }

    public function cron_time(): string
    {
        return '* * * * *';
    }

    public function locked(): bool
    {
        return true;
    }

    public function execute(): string
    {
        try {
            $flushed = (new LocaleFpcPurgeCapability())->flushPending();
        } catch (\Throwable $throwable) {
            return 'i18n_locale_fpc_purge_flush error: ' . $throwable->getMessage();
        }
        if ($flushed === []) {
            return 'i18n_locale_fpc_purge_flush idle';
        }
        $parts = [];
        foreach ($flushed as $row) {
            $stats = is_array($row['stats'] ?? null) ? $row['stats'] : [];
            $parts[] = (string)($row['locale'] ?? '?')
                . '(trees=' . (int)($stats['trees'] ?? 0) . ',files=' . (int)($stats['files'] ?? 0) . ')';
        }

        return 'i18n_locale_fpc_purge_flush flushed=' . count($flushed) . ' ' . implode(' ', $parts);
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 5;
    }
}
