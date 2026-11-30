<?php

declare(strict_types=1);

namespace Weline\I18n\Extends\Module\Weline_Framework\Changed\Type;

use Weline\Framework\Event\Changed\ChangedTypeInterface;
use Weline\Framework\Event\Changed\InvalidationEffect;
use Weline\Framework\Event\ResourceChange\ResourceChange;

/**
 * D-FW-C：i18n_pack 变更类型（词典袋发布/导入/清 locale）。
 *
 * 注册前该资源走 runOrphanEffects 仅 bump namespaces——PHP 进程/共享缓存键正确
 * 失效，但 html-disk FPC 叶路径不含任何内容维度（叶=纯文件、nginx 直出），批量
 * 翻译发布后 SSR 长期呈旧译文（D-FW-C 事故）。本类型补上 locale 子树靶向 purge。
 *
 * 行为守恒钉样（防回归）：
 * - namespaces 由 I18nResourceChangePublisher 在信封 impact 显式携带，enrich 不
 *   另行推导——注册后与 orphan 路径的 bump 集合逐字节一致；
 * - 只有改变运行时可见译文的 action 才触发 locale purge：dictionary-file-publish
 *   （袋发布）/ dictionary-import（直接改行）/ dictionary-clear-locale（清行）；
 * - dictionary-collect / ai-export-modules / dictionary-clear-all 仅 bump：
 *   collect 只收源词不改变可见译文，clear-all 语义是全量重建（locale 子树清除
 *   对它无意义，运维自己负责 host 级 purge）。
 */
final class I18nPackChangedType implements ChangedTypeInterface
{
    /** 运行时可见译文发生变化的 action（触发 locale 子树 purge）。 */
    private const VISIBLE_TRANSLATION_ACTIONS = [
        'dictionary-file-publish',
        'dictionary-import',
        'dictionary-clear-locale',
    ];

    public function code(): string
    {
        return 'i18n_pack';
    }

    public function description(): string
    {
        return 'I18n 词典袋变更（发布/导入/清理）';
    }

    public function allowedActions(): array
    {
        return ['upsert'];
    }

    public function enrich(ResourceChange $change): array
    {
        // namespaces 由发布方在信封显式携带（含 locale 级 namespace 路径），
        // 推导为空即保留原样——与注册前 orphan 路径的 bump 集合完全一致。
        return [];
    }

    public function recipe(ResourceChange $change): array
    {
        $effects = [
            new InvalidationEffect(InvalidationEffect::CODE_BUMP_NAMESPACES, InvalidationEffect::PHASE_SYNC),
        ];

        $after = $change->toArray()['after'] ?? [];
        $action = is_array($after) ? trim((string)($after['action'] ?? '')) : '';
        if (!in_array($action, self::VISIBLE_TRANSLATION_ACTIONS, true)) {
            return $effects;
        }

        $locale = trim((string)($change->resourceId() ?: (is_array($after) ? ($after['locale'] ?? '') : '')));
        if ($locale === '' || $locale === 'default') {
            return $effects;
        }

        $effects[] = new InvalidationEffect(
            InvalidationEffect::CODE_PURGE_FPC_LOCALE,
            InvalidationEffect::PHASE_AFTER_COMMIT,
            ['locale' => $locale],
        );

        return $effects;
    }
}
