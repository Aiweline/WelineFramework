<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeRuntimeCacheCleaner;

/**
 * D-FW-27 契约钉：invalidateAfterVersionPublish 的 ScopeIdentity→ScopeContext 包装链。
 *
 * 缺陷（2026-12-01 生产实证）：`fromStorageScope` 返回 `?ScopeIdentity` 而非
 * `ScopeContext`——直喂 `clearScopedCaches(ScopeContext)` 必 TypeError。
 * 复学链 invalidate 每次必败（layout_solidify_queue.log
 * `circuit_recovery_invalidate_failed`，faq/payment_guide 槽位 11-30 实证），
 * 代际推进静默丢失：复学 bake 成功后源模板 FPC 叶不被逐出。
 * 同族 BUG-169 在 ThemeRuntimeCapability/ThemeEditor 已先行修复，本路径漏网。
 *
 * 修复钉（与 BUG-169 修法同构）：identity 还原→contextFromIdentity 包装；
 * null identity（非法 scope）时跳过 scoped 清理并落 failures 证据，绝不清全站。
 */
final class InvalidateAfterPublishScopeContextContractTest extends TestCase
{
    private static function src(): string
    {
        return (string)file_get_contents(
            (new \ReflectionClass(ThemeRuntimeCacheCleaner::class))->getFileName() ?: ''
        );
    }

    private static function methodBody(): string
    {
        $src = self::src();
        $start = strpos($src, 'function invalidateAfterVersionPublish');
        self::assertNotFalse($start);
        // runStep 调用点之前即 clearScopedCaches 段——取方法前 2400 字符足够覆盖。
        return substr($src, (int)$start, 2400);
    }

    public function testFromStorageScopeResultNeverFedDirectly(): void
    {
        $body = self::methodBody();
        // 灭绝钉：fromStorageScope 返回值不得直喂 clearScopedCaches。
        self::assertStringNotContainsString(
            "->fromStorageScope(\$identity->canonicalScope, true);\n        \$result = \$this->clearScopedCaches(\$scopeContext",
            $body,
            'fromStorageScope 直喂 clearScopedCaches 的 TypeError 形态必须灭绝'
        );
    }

    public function testContextFromIdentityWrapChainPresent(): void
    {
        $body = self::methodBody();
        // 正典链：identity 还原→instanceof 守卫→contextFromIdentity 包装。
        self::assertStringContainsString('contextFromIdentity($scopeIdentity)', $body);
        self::assertStringContainsString('instanceof \Weline\Framework\Runtime\ScopeIdentity', $body);
        self::assertStringContainsString('if ($scopeContext instanceof ScopeContext)', $body);
    }

    public function testUnresolvableScopeSkipsClearingWithEvidenceNotClearAll(): void
    {
        $body = self::methodBody();
        // null identity 时：跳过 scoped 清理+落 failures 证据；
        // 绝不允许 clearAll 兜底（ThemeRuntimeCapability BUG-169 同纪律——清全站=吹全站 FPC）。
        self::assertStringContainsString('unresolvable_scope_identity', $body);
        self::assertStringNotContainsString('clearAll(', $body);
    }

    public function testContractPinCommentPresent(): void
    {
        // 缺陷认知钉入码（防回潮时读注释即知为什么）。
        self::assertStringContainsString('D-FW-27', self::methodBody());
    }
}
