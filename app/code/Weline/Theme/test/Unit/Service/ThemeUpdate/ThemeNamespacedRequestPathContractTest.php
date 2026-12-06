<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service\ThemeUpdate;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBuildService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpgradeCutoverService;

/**
 * D-FW-31 契约：模块默认主题的静态请求路径不再 doubling。
 *
 * 缺陷原貌：cutover 发布+验证抽样的拼路函数无条件追加 {vendor}/{module}/view/theme
 * 后缀，而运行时 URL 生成/请求解析对「命名空间已以模块后缀结尾」的模块默认主题有抑制
 * 规则——Default（Weline/Theme/view/theme）资产被发布/抽样到
 * Weline/Theme/view/theme/Weline/Theme/view/theme/... 双证死路径，
 * static_refs_resolvable 验证永红、fleet 永不收敛。
 *
 * 修复 A：buildNamespacedModuleThemeRequestPath 并入与 buildThemeModulePublicPath
 * 同语义的抑制规则；修复 B：resolveThemePrefix 委托 PublicThemeNamespace::tryResolve。
 * 本套件前三态是纯函数矩阵，后两态是接线契约（source assertion 防两处规则再漂移——
 * 本缺陷的根因正是 cutover 与 gateway 两处抑制规则各写一份）。
 */
final class ThemeNamespacedRequestPathContractTest extends TestCase
{
    /**
     * 纯函数矩阵：Default 抑制/设计主题不变/外模块追加/空 ptp/preview 前缀/尾斜杠归一。
     *
     * @dataProvider pathMatrixProvider
     */
    public function testNamespacedModuleThemeRequestPathMatrix(
        string $label,
        string $publicThemePath,
        string $vendor,
        string $module,
        string $area,
        string $relativePath,
        string $expected,
    ): void {
        self::assertSame(
            $expected,
            ThemeUpgradeCutoverService::buildNamespacedModuleThemeRequestPath(
                $publicThemePath,
                $vendor,
                $module,
                $area,
                $relativePath,
            ),
            $label
        );
    }

    public static function pathMatrixProvider(): array
    {
        return [
            'Default 模块默认主题抑制→单证形（核心修复）' => [
                'Default（Weline/Theme/view/theme）必须产出单证形，不再是 doubling',
                'Weline/Theme/view/theme', 'Weline', 'Theme', 'frontend', 'assets/css/theme.css',
                '/static/Weline/Theme/view/theme/frontend/assets/css/theme.css',
            ],
            'hanfu 设计主题行为零变化' => [
                '设计主题路径矩阵与修复前逐字节全等',
                'Weline/hanfu', 'Weline', 'Theme', 'frontend', 'assets/css/theme.css',
                '/static/Weline/hanfu/Weline/Theme/view/theme/frontend/assets/css/theme.css',
            ],
            '设计主题下外模块照常追加' => [
                'Weline/hanfu 不以 Weline/Cms/view/theme 结尾，追加不变',
                'Weline/hanfu', 'Weline', 'Cms', 'frontend', 'js/x.js',
                '/static/Weline/hanfu/Weline/Cms/view/theme/frontend/js/x.js',
            ],
            '其他模块默认主题同样抑制' => [
                '抑制是通用规则，非 Default 特判',
                'Weline/Cms/view/theme', 'Weline', 'Cms', 'backend', 'css/a.css',
                '/static/Weline/Cms/view/theme/backend/css/a.css',
            ],
            '空 publicThemePath 以模块后缀为基底' => [
                '与 buildThemeModulePublicPath 空值契约对齐（且不再产生双斜杠）',
                '', 'Weline', 'Theme', 'frontend', 'assets/css/theme.css',
                '/static/Weline/Theme/view/theme/frontend/assets/css/theme.css',
            ],
            '__preview/ 前缀不破坏 ends_with 抑制' => [
                'preview 前缀在前、模块后缀在尾，抑制照常生效',
                '__preview/abc123/Weline/Theme/view/theme', 'Weline', 'Theme', 'frontend', 't.css',
                '/static/__preview/abc123/Weline/Theme/view/theme/frontend/t.css',
            ],
            '尾斜杠与反斜杠归一' => [
                'windows 形输入归一后抑制判定一致',
                'Weline\\Theme\\view\\theme/', 'Weline', 'Theme', 'frontend', 't.css',
                '/static/Weline/Theme/view/theme/frontend/t.css',
            ],
            '非 backend 面积归一 frontend' => [
                'area 白名单契约不变',
                'Weline/hanfu', 'Weline', 'Theme', 'anything', 't.css',
                '/static/Weline/hanfu/Weline/Theme/view/theme/frontend/t.css',
            ],
        ];
    }

    /**
     * 接线契约：cutover 与 gateway 两处抑制规则必须同语义——source assertion
     * 防再次漂移（本缺陷根因正是两份规则各写一份，一份带抑制一份裸奔）。
     */
    public function testCutoverSuppressionRuleMirrorsGatewayContract(): void
    {
        $cutover = (string)file_get_contents(
            BP . 'app/code/Weline/Theme/Service/ThemeUpdate/ThemeUpgradeCutoverService.php'
        );
        $gateway = (string)file_get_contents(
            BP . 'app/code/Weline/Theme/Service/ThemeResourceGateway.php'
        );

        // gateway 侧契约持有方：抑制判定在场。
        self::assertStringContainsString(
            "str_ends_with(\$basePath, '/' . \$moduleThemePath)",
            $gateway,
            'gateway buildThemeModulePublicPath 抑制规则必须在场（契约持有方）'
        );
        // cutover 侧：同语义抑制判定在场，且不再是无条件拼接。
        self::assertStringContainsString(
            "str_ends_with(\$publicThemePath, '/' . \$moduleThemePath)",
            $cutover,
            'cutover 必须并入与 gateway 同语义的 ends_with 抑制（D-FW-31 修复 A）'
        );
        self::assertStringContainsString(
            '$publicThemePath === $moduleThemePath',
            $cutover,
            'cutover 必须含精确匹配抑制（模块默认主题命名空间本体）'
        );
    }

    /**
     * 接线契约：验证抽样对 Default 前缀必须产出单证形——staticVerificationSamples
     * 是 fleet 验证红灯的直读点。
     */
    public function testStaticVerificationSamplesForModuleDefaultThemeAreSingleProof(): void
    {
        $samples = ThemeUpdateBuildService::staticVerificationSamples('Weline/Theme/view/theme');

        self::assertContains(
            'Weline/Theme/view/theme/frontend/assets/css/theme.css',
            $samples,
            'Default 验证抽样必须是单证形'
        );
        foreach ($samples as $sample) {
            self::assertStringNotContainsString(
                'Weline/Theme/view/theme/Weline/Theme/view/theme',
                $sample,
                "抽样 {$sample} 不得含 doubling 双证段"
            );
        }

        // 设计主题抽样保持命名空间+模块后缀全链（对照组不变）。
        $designSamples = ThemeUpdateBuildService::staticVerificationSamples('Weline/hanfu');
        self::assertContains(
            'Weline/hanfu/Weline/Theme/view/theme/frontend/assets/css/theme.css',
            $designSamples,
            '设计主题抽样形态不得受修复影响'
        );
    }

    /**
     * 接线契约：resolveThemePrefix 必须委托 PublicThemeNamespace::tryResolve——
     * 单一权威防漂移（修复 B），不得再直连只认 design 根的 staticNamespaceFromThemePath。
     */
    public function testResolveThemePrefixDelegatesToPublicThemeNamespaceAuthority(): void
    {
        $source = (string)file_get_contents(
            BP . 'app/code/Weline/Theme/Service/ThemeUpdate/ThemeUpdateBuildService.php'
        );

        self::assertStringContainsString(
            'PublicThemeNamespace::tryResolve($path)',
            $source,
            'resolveThemePrefix 必须委托 tryResolve 单一权威（D-FW-31 修复 B）'
        );

        // resolveThemePrefix 函数体内不得再直连 staticNamespaceFromThemePath。
        $start = strpos($source, 'private function resolveThemePrefix');
        self::assertIsInt($start);
        $end = strpos($source, "\n    }", $start);
        self::assertIsInt($end);
        $body = substr($source, $start, $end - $start);
        self::assertStringNotContainsString(
            'staticNamespaceFromThemePath($path',
            $body,
            'resolveThemePrefix 函数体内不得再直连 staticNamespaceFromThemePath（双权威漂移源）'
        );
    }

    /**
     * tryResolve 统一后的三形态归一化（权威行为锚定——修复 B 的语义依赖）。
     */
    public function testTryResolveNormalizesThreePathForms(): void
    {
        // design 绝对路径 → 相对命名空间。
        $designDir = (string)\Weline\Framework\App\Env::path_THEME_DESIGN_DIR;
        $designAbsolute = rtrim(str_replace('\\', '/', $designDir), '/') . '/Weline/hanfu';
        self::assertSame(
            'Weline/hanfu',
            \Weline\Framework\View\PublicThemeNamespace::tryResolve($designAbsolute),
            'design 绝对路径归一'
        );

        // design 相对路径原样保持。
        self::assertSame(
            'Weline/hanfu',
            \Weline\Framework\View\PublicThemeNamespace::tryResolve('Weline/hanfu'),
            'design 相对路径保持'
        );

        // 模块 view/theme 绝对路径 → 模块命名空间（Default 生产形态，修复 B 的核心收益）。
        if (defined('APP_CODE_PATH')) {
            $moduleAbsolute = rtrim(str_replace('\\', '/', (string)APP_CODE_PATH), '/')
                . '/Weline/Theme/view/theme';
            self::assertSame(
                'Weline/Theme/view/theme',
                \Weline\Framework\View\PublicThemeNamespace::tryResolve($moduleAbsolute),
                '模块 view/theme 绝对路径归一（Default 前缀归正）'
            );
        }
    }
}
