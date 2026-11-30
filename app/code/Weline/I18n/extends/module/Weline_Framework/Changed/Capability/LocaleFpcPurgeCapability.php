<?php

declare(strict_types=1);

namespace Weline\I18n\Extends\Module\Weline_Framework\Changed\Capability;

use Weline\Framework\App\Env;
use Weline\Framework\Event\Changed\ChangedCapabilityInterface;
use Weline\Framework\Event\Changed\InvalidationEffect;
use Weline\Framework\Event\ResourceChange\ResourceChange;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\I18n\Service\LocaleFpcPurgeStateStore;

/**
 * D-FW-C：i18n 发布 → locale 子树靶向 purge html-disk FPC。
 *
 * 设计约束（team-lead 立项条款 + D-FW-C 评估）：
 * 1. 绝不每批全清——批量翻译战役中 publishLocale 每批一次。冷却去抖：
 *    冷却窗外立即 purge（后台人工编辑的交互语义），冷却窗内记 pending，
 *    由 cron framework_i18n_locale_fpc_purge_flush 静默期尾随冲刷。
 * 2. 只扫前缀子树（{slot}/{locale}/ 与 {slot}/{CCY}/{locale}/）。默认语言
 *    （无 locale 前缀）页面结构上不可达——其刷新仍需手工 host 级 purge，
 *    该限制已文档化，绝不用 host 级 purge 代偿（代价≈全站 rotation）。
 * 3. best-effort：purge 失败只留遥测，绝不向 afterCommit 链路抛错（回调异常
 *    会被协调器吞掉，但语义上失效动作不该让发布方误以为出错）。
 */
final class LocaleFpcPurgeCapability implements ChangedCapabilityInterface
{
    /** @var (\Closure(): int) */
    private readonly \Closure $clock;

    /** @var (\Closure(string): array<string,int>) */
    private readonly \Closure $purger;

    /**
     * @param (callable(): int)|null $clock
     * @param (callable(string): array<string,int>)|null $purger 测试注入；默认 FpcHtmlDiskStore::purgeLocaleSubtrees
     */
    public function __construct(
        private readonly ?LocaleFpcPurgeStateStore $stateStore = null,
        ?callable $clock = null,
        ?callable $purger = null,
    ) {
        $this->clock = $clock === null
            ? static fn(): int => \time()
            : \Closure::fromCallable($clock);
        $this->purger = $purger === null
            ? static fn(string $locale): array => FpcHtmlDiskStore::purgeLocaleSubtrees($locale)
            : \Closure::fromCallable($purger);
    }

    public function code(): string
    {
        return 'locale_fpc_purge';
    }

    public function description(): string
    {
        return 'i18n 发布 locale 子树靶向 purge FPC（冷却去抖 + cron 尾随冲刷）';
    }

    public function supportedEffects(): array
    {
        return [InvalidationEffect::CODE_PURGE_FPC_LOCALE];
    }

    public function execute(InvalidationEffect $effect, ResourceChange $change): void
    {
        if ($effect->code !== InvalidationEffect::CODE_PURGE_FPC_LOCALE) {
            return;
        }
        $locale = LocaleFpcPurgeStateStore::normalizeLocale(
            (string)($effect->payload['locale'] ?? ''),
        );
        if ($locale === '') {
            return;
        }
        try {
            $this->executePurging($locale);
        } catch (\Throwable $throwable) {
            \w_log_warning('[I18n] locale FPC purge failed: {locale} {error}', [
                'locale' => $locale,
                'error' => $throwable->getMessage(),
            ], 'i18n');
        }
    }

    /**
     * 决策 + 可选立即 purge。独立成方法供 cron 之外的 direct 调用方复用。
     *
     * @return array{action:string,locale:string,stats:array<string,int>}
     */
    public function executePurging(string $locale): array
    {
        $now = (int)($this->clock)();
        $store = $this->store();
        $cooldown = $this->cooldownSeconds();
        $decision = $store->recordPublishAndDecide($locale, $now, $cooldown);
        $stats = ['hosts' => 0, 'slots' => 0, 'trees' => 0, 'files' => 0, 'skipped_symlink_slots' => 0];

        if ($decision['action'] === 'purged_now') {
            $purgeStartedAt = (int)($this->clock)();
            $stats = $this->purgeNow($locale);
            $store->markPurged($locale, $purgeStartedAt, (int)($this->clock)());
        }

        \w_log_info('[I18n] locale FPC purge decision: {action} locale={locale} trees={trees} files={files} cooldown_remaining={cooldown}', [
            'action' => $decision['action'],
            'locale' => $locale,
            'trees' => $stats['trees'],
            'files' => $stats['files'],
            'cooldown' => $decision['cooldown_remaining'],
        ], 'i18n');

        return [
            'action' => $decision['action'],
            'locale' => $locale,
            'stats' => $stats,
        ];
    }

    /**
     * cron 尾随冲刷入口：静默期满的 pending locale 逐一出清。
     *
     * @return list<array{locale:string,stats:array<string,int>}>
     */
    public function flushPending(): array
    {
        $now = (int)($this->clock)();
        $store = $this->store();
        $flushed = [];
        foreach ($store->claimFlushable($now, $this->cooldownSeconds()) as $row) {
            $locale = (string)$row['locale'];
            try {
                $purgeStartedAt = (int)($this->clock)();
                $stats = $this->purgeNow($locale);
                $store->markPurged($locale, $purgeStartedAt, (int)($this->clock)());
                $flushed[] = ['locale' => $locale, 'stats' => $stats];
                \w_log_info('[I18n] locale FPC pending flush: locale={locale} trees={trees} files={files}', [
                    'locale' => $locale,
                    'trees' => $stats['trees'],
                    'files' => $stats['files'],
                ], 'i18n');
            } catch (\Throwable $throwable) {
                \w_log_warning('[I18n] locale FPC pending flush failed: {locale} {error}', [
                    'locale' => $locale,
                    'error' => $throwable->getMessage(),
                ], 'i18n');
            }
        }

        return $flushed;
    }

    /**
     * 运维手工冲刷（翻译战役收尾 runbook / CLI）：绕过冷却直接 purge 并收尾状态。
     *
     * @return array<string, int>
     */
    public function purgeImmediately(string $locale): array
    {
        $locale = LocaleFpcPurgeStateStore::normalizeLocale($locale);
        if ($locale === '') {
            return ['hosts' => 0, 'slots' => 0, 'trees' => 0, 'files' => 0, 'skipped_symlink_slots' => 0];
        }
        $now = (int)($this->clock)();
        $stats = $this->purgeNow($locale);
        $this->store()->markPurgedImmediately($locale, $now);

        return $stats;
    }

    /**
     * @return array{hosts:int,slots:int,trees:int,files:int,skipped_symlink_slots:int}
     */
    private function purgeNow(string $locale): array
    {
        $stats = ($this->purger)($locale);
        return \array_merge(
            ['hosts' => 0, 'slots' => 0, 'trees' => 0, 'files' => 0, 'skipped_symlink_slots' => 0],
            \is_array($stats) ? $stats : [],
        );
    }

    private function store(): LocaleFpcPurgeStateStore
    {
        return $this->stateStore ?? new LocaleFpcPurgeStateStore();
    }

    private function cooldownSeconds(): int
    {
        try {
            $configured = (int)Env::get('i18n.locale_fpc_purge_cooldown', LocaleFpcPurgeStateStore::COOLDOWN_SECONDS);
        } catch (\Throwable) {
            $configured = LocaleFpcPurgeStateStore::COOLDOWN_SECONDS;
        }

        return max(30, $configured);
    }
}
