<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\View;

use Weline\Framework\App\Env;
use Weline\Framework\Test\TestCore;

class TemplateSourcePathTest extends TestCore
{
    public function testGetFile()
    {
        /**@var Template $template */
        $template = Template::getInstance();
        $content = $template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            trim("Weline_Admin::/css/index.css"));
        // 版本号（DEV 内容指纹 dev_xxx / 配置全局戳）与路径解析无关，断言只看路径。
        $pathOnly = preg_replace('#\?v=.*$#', '', $content);
        if (DEV) {
            self::assertEquals('/Weline/Admin/view/statics/css/index.css', $pathOnly, '解析静态资源');
        } else {
            $theme = (Env::getInstance()->getTheme()['path'] ?? 'Weline/Theme/view/theme');
            $theme = str_replace('\\', '/', $theme);
            self::assertEquals('/static/' . $theme . '/Weline/Admin/view/statics/css/index.css', $pathOnly, '解析静态资源');
        }
    }

    /**
     * 视图目录大小写：Weline_Framework 自身模板在大写 View/ 下，
     * 解析器按规范小写 view/ 查找时必须在 Linux 上也能落到真实文件。
     */
    public function testViewDirCaseFallbackResolvesFrameworkBackendTemplate(): void
    {
        $template = Template::getInstance();
        $module = \Weline\Framework\App\Env::getInstance()->getModuleList()['Weline_Framework'] ?? null;
        self::assertIsArray($module);
        $modulePath = rtrim((string)$module['base_path'], '/\\');
        $canonical = $modulePath . DS . 'view' . DS . 'templates' . DS . 'backend' . DS . 'EventDelivery' . DS . 'index.phtml';
        $resolved = $template->preferExistingViewDirCase($canonical);
        self::assertTrue(\is_file($resolved), '大小写回退后必须是真实文件：' . $resolved);
        self::assertStringContainsString('EventDelivery', $resolved);
    }

    /** <css> 标签的模块级 UI 资源必须输出无重复 statics 的正确路径。 */
    public function testFetchTagSourceCssStylePath(): void
    {
        $template = Template::getInstance();
        $path = 'Weline_Theme::ui/weline-foundation.css';
        $content = $template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            $path
        );
        $pathOnly = preg_replace('#\?v=.*$#', '', $content);
        if (DEV) {
            self::assertEquals(
                '/Weline/Theme/view/statics/ui/weline-foundation.css',
                $pathOnly,
                '开发环境：UI 资源应使用模块 statics 路径'
            );
        } else {
            $theme = (Env::getInstance()->getTheme()['path'] ?? 'Weline/Theme/view/theme');
            $theme = str_replace('\\', '/', $theme);
            self::assertEquals(
                '/static/' . $theme . '/Weline/Theme/view/statics/ui/weline-foundation.css',
                $pathOnly,
                '生产环境：statics 路径应使用 /static/{theme}/Weline/{Module}/view/statics/...'
            );
        }
    }
}
