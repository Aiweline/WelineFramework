<?php

declare(strict_types=1);
namespace Weline\Theme\Test\Unit\LayoutEntity;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ThemeApplicationContext;
use Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface;
use Weline\Theme\Api\Layout\LayoutIdentity;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Model\ThemeScopeVersion;
use Weline\Theme\Service\LayoutEntity\SolidifiedControllerTemplateResolver;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\ThemeScopeVersionService;

/**
 * #90（2026-12-01，team-lead 规格）：storefront 身份解析 keyspace 必须镜像闸门 keyspace。
 *
 * 生产实证（changanhanfu）：SSR null-intent 评估键是
 *   1|frontend|default.default.default|normal|promotion|default|1|2
 * 而正确键空间（闸门/复学链/三僵尸 stamp 居住地）是
 *   2|frontend|default.__store__.__channel__|normal|promotion|default|16|1
 * 根因二段：
 *  1) resolver 非 preview 分支用 $application->versionOwnerScope（stale 绑定期引用
 *     default.default.default），而闸门走请求叶 scope（default.__store__.__channel__）；
 *  2) resolvePublishedVersionAlongThemeChain 在子主题无 layout override 时先返父主题
 *     published（theme1/v1）——读侧主题链走查把固化读键指向错误主题+错误 keyspace，
 *     产物写入处与读取处数学上永不相交 → bake 永动机（每冷渲染 30-46s）+ P1-B
 *     null-intent 抑制永不 engage（readPayload 的键根本不在正确 keyspace）。
 *
 * 修复设计（继承处理在 bake 侧，不在读侧）：
 *  - scope = ThemeContentScope::fromApplication($application)->storageScope（请求叶）；
 *  - storeMode = $application->storeMode；
 *  - version = 直接 getPublished(themeId, scope, storeMode, area)，无主题链走查。
 *
 * 测试单元化手法：ThemeScopeVersionService::getPublished 的 RequestContext 备忘
 * （resolved key=versionId int + row key=snapshot array）是确定性种子面——
 * 命中即绕开 selection/flagged/DB 全链。null 种子=该 owner 无 published 的负备忘
 * （hydrateResolvedVersion 对 null 返回 null 且绝不落库）。
 */
final class StorefrontIdentityKeyspaceContractTest extends TestCase
{
    private const CHILD_THEME = 201;
    private const CHANNEL_SCOPE = 'default.__store__.__channel__';
    private const OWNER_SCOPE = 'default.default.default';
    /** child@channel sealed published（生产 v16/r1 形状） */
    private const CHILD_CHANNEL_V = 116;
    private const CHILD_CHANNEL_R = 1;
    /** child@owner-scope stale published（生产 v3/r2 形状） */
    private const CHILD_OWNER_V = 103;
    private const CHILD_OWNER_R = 2;

    private array $previousInstances = [];
    /** @var list<string> */
    private array $memoKeys = [];
    private ThemeLayoutEntityPaths $paths;
    private ThemeScopeVersionService $versions;

    protected function setUp(): void
    {
        RequestContext::resetWelineVars();
        RequestContext::set(LayoutIdentity::REQUEST_CONTEXT_KEY, null);
        $this->paths = new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-keyspace-' . \bin2hex(\random_bytes(6)) . '/theme-layout-entities');
        $version = (new \ReflectionClass(ThemeScopeVersion::class))->newInstanceWithoutConstructor();
        $this->versions = new ThemeScopeVersionService($version);
        $preview = new class {
            public function hasAuthoritativePreviewContext(): bool { return false; }
            public function getCurrentContext(): array { return []; }
        };
        $this->replaceInstance(PreviewContextService::class, $preview);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousInstances as $class => $previous) {
            if ($previous === null) { ObjectManager::removeInstance($class); }
            else { ObjectManager::setInstance($class, $previous); }
        }
        foreach ($this->memoKeys as $key) {
            RequestContext::remove($key);
        }
        $this->memoKeys = [];
        RequestContext::remove(ThemeApplicationContext::REQUEST_KEY_PREFIX . 'frontend.runtime');
        RequestContext::set(LayoutIdentity::REQUEST_CONTEXT_KEY, null);
    }

    // ---------- 钉 a：application 在案 + owner≠请求叶 → 必须解析叶 scope 的 child 自身 published ----------

    public function testApplicationChannelScopeWinsOverStaleOwnerReference(): void
    {
        // 生产事实形状：child 在两 keyspace 各有 sealed published——
        // 请求叶 v116/r1（新，复学链居住地）+ owner-scope v103/r2（stale 绑定期遗留）。
        $this->seedPublished(self::CHILD_THEME, self::CHANNEL_SCOPE, self::CHILD_CHANNEL_V, self::CHILD_CHANNEL_R);
        $this->seedPublished(self::CHILD_THEME, self::OWNER_SCOPE, self::CHILD_OWNER_V, self::CHILD_OWNER_R);
        $this->installApplication();

        [$identity, $layoutIdentity, $authorizedPreview] = $this->invokeResolveRequestIdentity(self::CHILD_THEME);

        self::assertFalse($authorizedPreview, '非 preview 店面请求');
        self::assertSame(self::CHILD_THEME, $identity->themeId, '主题必须是 application 绑定的 child 而非父链任何成员');
        self::assertSame(
            self::CHANNEL_SCOPE,
            $identity->canonicalScope,
            'keyspace=请求叶 scope——versionOwnerScope（default.default.default）是绑定期 stale 引用，绝不进读键'
        );
        self::assertSame(self::CHILD_CHANNEL_V, $identity->themeVersionId, '必须命中叶 scope 的 published（v116 形状）而非 owner-scope stale v103——错配=产物写入处与读取处永不相交');
        self::assertSame(self::CHILD_CHANNEL_R, $identity->contentRevision);
        self::assertSame(ThemeVersionIdentity::MODE_FORMAL, $identity->mode, 'sealed published 恒 formal');
        self::assertSame('normal', $identity->storeMode);
        self::assertSame('frontend', $identity->area);
        self::assertSame(
            self::CHANNEL_SCOPE,
            $layoutIdentity->scope,
            'LayoutIdentity scope 同样必须叶 keyspace——stamp 串行键/layout 产物路径都从这里派生'
        );
    }

    // ---------- 钉 b：无 application 回退分支行为不变 ----------

    public function testNoApplicationFallbackKeepsIdentityDerivedScope(): void
    {
        // 不安装 application。测试环境无 ScopeIdentity，分支落默认值
        // default.default.default|normal——行为面不变量：解析成立、键空间=该分支 scope。
        $this->seedPublished(self::CHILD_THEME, self::OWNER_SCOPE, self::CHILD_OWNER_V, self::CHILD_OWNER_R);

        [$identity] = $this->invokeResolveRequestIdentity(self::CHILD_THEME);

        self::assertSame(self::CHILD_THEME, $identity->themeId);
        self::assertSame(self::OWNER_SCOPE, $identity->canonicalScope, '无 application 时 scope 来自 ScopeIdentity 回退链（测试环境=default.default.default）——本分支不修');
        self::assertSame(self::CHILD_OWNER_V, $identity->themeVersionId);
    }

    // ---------- 钉 c：形状钉——读路径镜像闸门，主题链走查整体移除 ----------

    public function testResolverSourceMirrorsGateKeyspaceShape(): void
    {
        $src = (string)\file_get_contents(
            '/Users/weline/Project/Official/框架/app/code/Weline/Theme/Service/LayoutEntity/SolidifiedControllerTemplateResolver.php'
        );

        // 移除面：主题链走查与 override 探针在读路径无任何位置（继承是 bake 侧责任）。
        self::assertStringNotContainsString('resolvePublishedVersionAlongThemeChain', $src, '读侧主题链走查整体移除——它把读键指向父主题 keyspace，产物数学上不可见');
        self::assertStringNotContainsString('themeProvidesLayoutOverride', $src, 'override 探针只服务链走查，随走查一并移除');
        self::assertStringNotContainsString('ThemeLayoutDesignOverride::provides', $src);
        // owner 引用绝不再进读键。
        self::assertStringNotContainsString('$application->versionOwnerScope', $src, 'versionOwnerScope 是绑定期 stale 引用（生产实证 default.default.default/v3），读键必须用请求叶 scope');
        // 镜像面：scope 取自 application 内容叶，version 直接 getPublished——与闸门 evaluate 同数学。
        self::assertStringContainsString('ThemeContentScope::fromApplication($application)', $src, '读键 scope=ThemeContentScope::fromApplication 叶——闸门走同一叶（ControllerFetchFileBefore pipeline scope）');
        self::assertStringContainsString('$application->storeMode', $src);
        self::assertStringContainsString('$this->scopeVersions->getPublished($themeId, $scope, $storeMode, $area)', $src, 'version=直接 getPublished——闸门同款调用形状');
    }

    // ---------- 钉 d：child 叶 keyspace 无 published → null，绝不以 owner-scope/父版本替代 ----------

    public function testMissingOwnPublishedNeverSubstitutesOwnerScopeOrParent(): void
    {
        // 生产 zombie 形状复刻：child 叶 keyspace 无 published（负备忘），
        // owner-scope 却有 stale published v103/r2。
        $this->seedNoPublished(self::CHILD_THEME, self::CHANNEL_SCOPE);
        $this->seedPublished(self::CHILD_THEME, self::OWNER_SCOPE, self::CHILD_OWNER_V, self::CHILD_OWNER_R);
        $this->installApplication();

        $result = $this->invokeResolveRequestIdentity(self::CHILD_THEME);

        self::assertNull($result, '叶 keyspace 无 published 必须 null（回落源模板渲染，继承由源模板/bake 侧处理）——owner-scope stale 版本绝不替代出场，否则读键再次错配');
    }

    // ---------- harness ----------

    /**
     * 种子：getPublished($themeId,$scope,'normal','frontend') 命中 resolved+row 双备忘，
     * 返回 (versionId,contentRevision) 的 sealed published 版本。
     */
    private function seedPublished(int $themeId, string $scope, int $versionId, int $contentRevision): void
    {
        $resolvedKey = 'theme.scope_version.resolved.v1.published|' . $themeId . '|' . $scope . '|normal|frontend';
        $rowKey = ThemeScopeVersionService::ROW_CACHE_PREFIX . $versionId;
        RequestContext::set($resolvedKey, $versionId);
        RequestContext::set($rowKey, $this->rowSnapshot($themeId, $scope, $versionId, $contentRevision));
        $this->memoKeys[] = $resolvedKey;
        $this->memoKeys[] = $rowKey;
    }

    /**
     * 负备忘：该 owner 无 published。null 值经 hydrateResolvedVersion 得 null
     * 且永不落库（array_key_exists 语义下 has() 为 true）。
     */
    private function seedNoPublished(int $themeId, string $scope): void
    {
        $resolvedKey = 'theme.scope_version.resolved.v1.published|' . $themeId . '|' . $scope . '|normal|frontend';
        RequestContext::set($resolvedKey, null);
        $this->memoKeys[] = $resolvedKey;
    }

    /** @return array<string,mixed> */
    private function rowSnapshot(int $themeId, string $scope, int $versionId, int $contentRevision): array
    {
        return [
            'version_id' => $versionId,
            'theme_id' => $themeId,
            'scope' => $scope,
            'scope_kind' => '',
            'website_id' => 0,
            'store_mode' => 'normal',
            'area' => 'frontend',
            'version_number' => 1,
            'version_name' => 'fixture',
            'version_type' => 'release',
            'lifecycle' => ThemeScopeVersion::LIFECYCLE_SEALED,
            'content_revision' => $contentRevision,
            'structure_key' => '',
            'is_current' => 0,
            'is_published' => 1,
        ];
    }

    /**
     * 生产形状 application：绑定引用 stale（themeVersionId=3/r2，owner=default.default.default），
     * 但内容叶 scopeKey=default.__store__.__channel__（websites provider 直存）。
     */
    private function installApplication(): void
    {
        $application = new ThemeApplicationContext(
            provider: 'websites',
            scopeKey: self::CHANNEL_SCOPE,
            storeMode: 'normal',
            area: 'frontend',
            themeId: self::CHILD_THEME,
            versionOwnerScope: self::OWNER_SCOPE,
            versionOwnerStoreMode: 'normal',
            themeVersionId: 3,
            contentRevision: 2,
            defaultLocale: 'zh_Hans_CN',
            displayName: 'fixture channel',
            contentScopes: [[
                'provider' => 'websites',
                'scope_key' => self::CHANNEL_SCOPE,
                'store_mode' => 'normal',
                'display_name' => 'fixture channel',
                'default_locale' => 'zh_Hans_CN',
            ]],
            purpose: 'runtime',
        );
        RequestContext::set(ThemeApplicationContext::REQUEST_KEY_PREFIX . 'frontend.runtime', $application);
        $this->memoKeys[] = ThemeApplicationContext::REQUEST_KEY_PREFIX . 'frontend.runtime';
    }

    /** @return array{ThemeVersionIdentity,LayoutIdentity,bool}|null */
    private function invokeResolveRequestIdentity(int $themeId): ?array
    {
        $resolver = new SolidifiedControllerTemplateResolver(
            $this->paths,
            $this->versions,
            $this->createMock(ScopeHierarchyInterface::class),
        );
        $method = new \ReflectionMethod(SolidifiedControllerTemplateResolver::class, 'resolveRequestIdentity');
        $method->setAccessible(true);

        return $method->invoke($resolver, $themeId, 'promotion', 'default', 'frontend', 'global', 0);
    }

    private function replaceInstance(string $class, object $instance): void
    {
        $this->previousInstances[$class] = ObjectManager::_getInstance($class);
        ObjectManager::setInstance($class, $instance);
    }
}
