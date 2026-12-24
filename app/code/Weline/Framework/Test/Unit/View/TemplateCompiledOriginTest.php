<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\View;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Context;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\View\Template;

/**
 * 已编译产物再次经 getFetchFile()（例如全局区部件调用 fetchHtml(已编译路径)）时，
 * 新产物的源文件必须仍指向真实模板，模板来源标记与相对路径解析都依赖它。
 */
final class TemplateCompiledOriginTest extends TestCase
{
    private string $sourceFile = '';

    protected function setUp(): void
    {
        Context::enter(new Context());
        RequestContext::setId('template-compiled-origin-' . getmypid() . '-' . $this->name());
        $this->sourceFile = \sys_get_temp_dir() . '/w_origin_' . \bin2hex(\random_bytes(6)) . '.phtml';
        \file_put_contents($this->sourceFile, '<b>origin</b>');
        \touch($this->sourceFile, \time() - 60);
        \clearstatcache(true, $this->sourceFile);
    }

    protected function tearDown(): void
    {
        if ($this->sourceFile !== '' && \is_file($this->sourceFile)) {
            @\unlink($this->sourceFile);
        }
        RequestContext::cleanup();
        Context::leave();
    }

    public function testRecompiledArtifactKeepsOriginalSource(): void
    {
        $template = Template::getInstance();
        $compiled = $template->getFetchFileFromSource('origin-source.phtml', '<b>origin</b>', $this->sourceFile, 'origin-ctx');
        $recompiled = (new \ReflectionMethod(Template::class, 'getFetchFile'))->invoke($template, $compiled);
        $origins = (new \ReflectionProperty(Template::class, 'compiledSourceOrigins'))->getValue($template);

        self::assertSame($this->sourceFile, $origins[$compiled] ?? null);
        self::assertSame($this->sourceFile, $origins[$recompiled] ?? null);
    }
}
