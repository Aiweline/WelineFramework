<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\SystemConfig\Api\Scope\ScopeContext;
use Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Service\ThemeRuntimeCacheCleaner;

/**
 * D-FW-28（= 2026-12-01 凌晨本仓 commit a11feae2db 内的旧编号 "D-FW-27"——
 * team-lead ledger v26 之后规范编号 D-FW-27=server:start READY 超时缺陷，
 * 复学链 invalidate 缺陷统一为 D-FW-28；本文件两处标签并存保留追溯链）
 * 契约钉：invalidateAfterVersionPublish 的 ScopeIdentity→ScopeContext 包装链。
 *
 * 缺陷（2026-12-01 生产实证）：`fromStorageScope` 返回 `?ScopeIdentity` 而非
 * `ScopeContext`——直喂 `clearScopedCaches(ScopeContext)` 必 TypeError。
 * 复学链 invalidate 每次必败（layout_solidity_queue.log
 * `circuit_recovery_invalidate_failed`，faq/payment_guide 槽位 11-30 实证），
 * 代际推进静默丢失：复学 bake 成功后源模板 FPC 叶不被逐出。
 * 同族 BUG-169 在 ThemeRuntimeCapability/ThemeEditor 已先行修复，本路径漏网。
 *
 * 修复钉（与 BUG-169 修法同构）：identity 还原→contextFromIdentity 包装；
 * null identity（非法 scope）时跳过 scoped 清理并落 failures 证据，绝不清全站。
 *
 * 行为钉（2026-12-01 team-lead 派单验收钉②）：合法输入下真实调用端到端——
 * 无 TypeError 逃逸 + scope generation 以正确命名空间形状被推进。
 * 生产存储 scope 的 `__store__`/`__channel__` sentinel 是存储层序列化标记，
 * 解码后 identity 携带合法业务码（default/default）——替身直接给出解码后形态。
 * clearScopedCaches 后续步骤在替身环境下自行吞败（runStep 纪律），
 * 本测试只钉首步 generation 推进这一复学链语义核心。
 */
final class InvalidateAfterPublishScopeContextContractTest extends TestCase
{
    /** @var array<string, object|null> */
    private array $omBackup = [];

    protected function tearDown(): void
    {
        foreach ($this->omBackup as $class => $previous) {
            if ($previous === null) {
                ObjectManager::removeInstance($class);
            } else {
                ObjectManager::setInstance($class, $previous);
            }
        }
        $this->omBackup = [];
    }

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

    // ---------- 行为钉（team-lead 派单钉②）：合法输入端到端不抛 TypeError + generation 真实推进 ----------

    public function testValidInputReachesScopedGenerationAdvanceWithoutTypeError(): void
    {
        // 修复前形态复现：fromStorageScope 返回 ScopeIdentity，直喂必 TypeError 且整体逃逸——
        // clearScopedCaches 任何一步都不执行。修复后：方法正常返回结果数组，
        // storefront_scoped_theme_generation=true 且 bump 命名空间=该 scope 的 theme 代际键。
        $identity = ScopeIdentity::channel(0, 'default', 'default', 'default', ScopeIdentity::MODE_NORMAL);
        $storageScope = 'default.__store__.__channel__';
        $context = new ScopeContext($identity, $storageScope, ScopeIdentity::MODE_NORMAL, [$storageScope]);

        $hierarchy = $this->createMock(ScopeHierarchyInterface::class);
        $hierarchy->method('fromStorageScope')->willReturn($identity);
        $hierarchy->method('contextFromIdentity')->willReturn($context);
        $this->swapOm(ScopeHierarchyInterface::class, $hierarchy);

        $paths = new NamespacePath();
        $this->swapOm(NamespacePath::class, $paths);

        $expectedNamespace = $paths->website('default', ['theme', 'store', 'default', ScopeIdentity::MODE_NORMAL, 'channel', 'default']);
        $generations = new class implements NamespaceGenerationInterface {
            /** @var list<string> */
            public array $bumpedNamespaces = [];

            public function fingerprint(array $namespaces): string
            {
                return 'test-fingerprint';
            }

            public function bumpMany(array $namespaces): array
            {
                foreach ($namespaces as $ns) {
                    $this->bumpedNamespaces[] = (string)$ns;
                }

                return ['authority_clock' => 1, 'changes' => []];
            }

            public function bump(string $namespace): array
            {
                $this->bumpedNamespaces[] = $namespace;

                return ['authority_clock' => 1, 'changes' => [$namespace => 1]];
            }
        };
        $this->swapOm(NamespaceGenerationInterface::class, $generations);

        $versionIdentity = new ThemeVersionIdentity(2, $storageScope, ScopeIdentity::MODE_NORMAL, 'frontend', 16, ThemeVersionIdentity::MODE_FORMAL, 1);
        $result = (new ThemeRuntimeCacheCleaner())->invalidateAfterVersionPublish($versionIdentity, 'test_circuit_recovered');

        // TypeError 逃逸即此处根本不可达——能断言结果本身已是第一行为钉。
        self::assertIsArray($result, '方法必须正常返回结果数组——TypeError 逃逸=修复回潮');
        self::assertSame($storageScope, (string)($result['scope'] ?? ''), 'scoped 清理必须以原 storage scope 执行');
        self::assertArrayNotHasKey('scope_context', (array)($result['failures'] ?? []), '合法输入不得落 unresolvable 证据');
        self::assertTrue(
            (bool)($result['steps']['storefront_scoped_theme_generation'] ?? false),
            '复学链语义核心：scope theme generation 步必须成功——失败即代际推进丢失（缺陷原状）。failures='
            . \json_encode($result['failures'] ?? [], JSON_UNESCAPED_SLASHES)
        );
        self::assertContains(
            $expectedNamespace,
            $generations->bumpedNamespaces,
            'bump 命名空间形状必须是 website/{w}/theme/store/{s}/{mode}/channel/{c}——错形=代际推进打到错误键空间'
        );
    }

    public function testUnresolvableScopeSkipsClearingBehaviorally(): void
    {
        // 非法 scope：fromStorageScope 返回 null——跳过 scoped 清理+落证据，
        // bump 绝不可发生（绝不清全站纪律的行为面）。
        $hierarchy = $this->createMock(ScopeHierarchyInterface::class);
        $hierarchy->method('fromStorageScope')->willReturn(null);
        $this->swapOm(ScopeHierarchyInterface::class, $hierarchy);

        $generations = $this->createMock(NamespaceGenerationInterface::class);
        $generations->expects(self::never())->method('bump');
        $generations->expects(self::never())->method('bumpMany');
        $this->swapOm(NamespaceGenerationInterface::class, $generations);
        $this->swapOm(NamespacePath::class, new NamespacePath());

        $versionIdentity = new ThemeVersionIdentity(2, 'bogus-scope', ScopeIdentity::MODE_NORMAL, 'frontend', 16, ThemeVersionIdentity::MODE_FORMAL, 1);
        $result = (new ThemeRuntimeCacheCleaner())->invalidateAfterVersionPublish($versionIdentity, 'test_circuit_recovered');

        self::assertSame('unresolvable_scope_identity', (string)($result['failures']['scope_context'] ?? ''), '非法 scope 必须落证据');
        $steps = (array)($result['steps'] ?? []);
        self::assertArrayNotHasKey(
            'storefront_scoped_theme_generation',
            $steps,
            'clearScopedCaches 必须整体跳过——scope 级代际推进绝不可对非法 scope 发生'
        );
        // layout_entity_owner_projection_purge 属 publish 主体语义（版本自身投影，非 scope 代际），合法保留；
        // 除它之外不得出现任何 clearScopedCaches 内部步骤名。
        $unexpected = \array_diff(\array_keys($steps), ['layout_entity_owner_projection_purge']);
        self::assertSame([], \array_values($unexpected), 'clearScopedCaches 内部步骤绝不可在 scope 非法时执行');
    }

    /**
     * ObjectManager 实例置换 + tearDown 恢复（备份 null=原无实例，恢复走 removeInstance）。
     */
    private function swapOm(string $class, object $instance): void
    {
        if (!\array_key_exists($class, $this->omBackup)) {
            try {
                $previous = ObjectManager::_getInstance($class);
                $this->omBackup[$class] = \is_object($previous) ? $previous : null;
            } catch (\Throwable) {
                $this->omBackup[$class] = null;
            }
        }
        ObjectManager::setInstance($class, $instance);
    }
}
