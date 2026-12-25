<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmReceiverService;

/**
 * 协助预热主题编译时序契约：
 *  1) 本机渲染（warm）前先编译本机该站主题；
 *  2) push 上线（activate / activateDeploy）promote 完成后，先编译线上该站主题，成功后才清理 CDN。
 * 反序（先清 CDN 后编主题）会让边缘回源拉到引用未就位 theme-head/widget-assets 包的 HTML。
 */
final class ActivateThemeCompileOrderContractTest extends TestCase
{
    public function testLocalWarmCompilesThemeBeforeRender(): void
    {
        // warm() 解析目标/临时库后委托 warmWithRenderEnv()；编译必须发生在其 $sender->run() 渲染之前。
        $method = $this->methodSource(FpcWarmAssistService::class, 'warmWithRenderEnv');
        $compile = \strpos($method, 'compileSiteThemesInEnv(');
        $render = \strpos($method, '$sender->run(');
        self::assertNotFalse($compile, 'warmWithRenderEnv 必须调用 compileSiteThemesInEnv()');
        self::assertNotFalse($render);
        self::assertLessThan($render, $compile, '本地 warm 必须先编译本机主题再渲染');
    }

    public function testActivateCompilesThemeAfterPromoteBeforeCdnPurge(): void
    {
        $method = $this->methodSource(FpcWarmReceiverService::class, 'activate');
        $promote = \strpos($method, 'FpcHtmlDiskStore::promoteStagingGeneration()');
        $compile = \strpos($method, '$this->compileThemeBeforeCdnPurge(');
        $purge = \strpos($method, '$this->purgeCdnForUrls(');
        self::assertNotFalse($promote);
        self::assertNotFalse($compile);
        self::assertNotFalse($purge);
        self::assertLessThan($compile, $promote, '必须先 promote 再编译线上主题');
        self::assertLessThan($purge, $compile, '必须先编译线上主题再清 CDN');
        self::assertStringContainsString('activate_theme_compile_failed:', $method, '主题编译失败必须失败关闭（返回 ok=false）');
        self::assertStringContainsString("'theme_compile' => \$themeCompile", $method);
        self::assertStringContainsString("'cdn_purge' => \$cdn", $method);
    }

    public function testActivateDeployCompilesThemeAfterPromoteBeforeCdnPurge(): void
    {
        $method = $this->methodSource(FpcWarmReceiverService::class, 'activateDeploy');
        $promote = \strpos($method, 'FpcHtmlDiskStore::promoteStagingGeneration()');
        $compile = \strpos($method, '$this->compileThemeBeforeCdnPurge(');
        $purge = \strpos($method, '$this->purgeCdnForUrls(');
        self::assertNotFalse($promote);
        self::assertNotFalse($compile);
        self::assertNotFalse($purge);
        self::assertLessThan($compile, $promote, 'activateDeploy 必须先 promote 再编译线上主题');
        self::assertLessThan($purge, $compile, 'activateDeploy 必须先编译线上主题再清 CDN');
        self::assertStringContainsString('activate_theme_compile_failed:', $method);
        self::assertStringContainsString("'theme_compile' => \$themeCompile", $method);
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $file = (string)$ref->getFileName();
        $lines = \file($file) ?: [];
        $start = (int)$ref->getStartLine() - 1;
        $len = (int)$ref->getEndLine() - $start;

        return \implode('', \array_slice($lines, $start, $len));
    }
}
