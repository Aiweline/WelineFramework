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

    public function testActivateNeverRecompilesThemeEpochAfterPromote(): void
    {
        foreach (['activate', 'activateDeploy'] as $methodName) {
            $method = $this->methodSource(FpcWarmReceiverService::class, $methodName);
            $promote = \strpos($method, 'FpcHtmlDiskStore::promoteStagingGeneration()');
            $purge = \strpos($method, '$this->purgeCdnForUrls(');
            self::assertNotFalse($promote, $methodName . ' 必须 promote');
            self::assertNotFalse($purge, $methodName . ' 必须清 CDN');
            self::assertLessThan($purge, $promote, $methodName . ' 必须先 promote 再清 CDN');
            self::assertStringNotContainsString('compileThemeBeforeCdnPurge(', $method, $methodName . ' promote 后不得重新编译主题推高 epoch');
            self::assertStringNotContainsString('activate_theme_compile_failed:', $method);
        }
    }

    public function testStageAlignsThemeBeforeImportAndDeployKeepsAssertions(): void
    {
        $stage = $this->methodSource(FpcWarmReceiverService::class, 'stage');
        $adopt = \strpos($stage, '$this->adoptThemeBatches(');
        $import = \strpos($stage, '->import($packageDir');
        self::assertNotFalse($adopt);
        self::assertNotFalse($import);
        self::assertLessThan($import, $adopt, '代次对齐必须先于叶子导入');

        $method = $this->methodSource(FpcWarmReceiverService::class, 'activateDeploy');
        self::assertStringContainsString("'version_mismatch:code_commit'", $method);
        self::assertStringContainsString("'version_mismatch:theme_build_id'", $method);
        self::assertStringContainsString("'incomplete:'", $method);
        self::assertStringContainsString("'cdn_purge' => \$cdn", $method);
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
