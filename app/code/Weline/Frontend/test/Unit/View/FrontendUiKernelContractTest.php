<?php

declare(strict_types=1);

namespace Weline\Frontend\Test\Unit\View;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Deploy\WelineCoreBundle;

/**
 * Weline.ui 微内核与 weline-core 打包契约（防死循环、异步非阻塞、CSS 水合抽象）。
 */
final class FrontendUiKernelContractTest extends TestCase
{
    private string $jsFile = BP . 'app/code/Weline/Frontend/view/statics/js/ui-kernel.js';

    public function testUiKernelBundledAfterRuntimeAndBeforeWelineLoader(): void
    {
        $sources = WelineCoreBundle::SOURCES;
        self::assertContains('Weline/Frontend/js/ui-kernel.js', $sources);
        self::assertContains('Weline/Frontend/js/runtime.js', $sources);
        self::assertLessThan(
            array_search('Weline/Frontend/js/ui-kernel.js', $sources, true),
            array_search('Weline/Frontend/js/runtime.js', $sources, true)
        );
    }

    public function testHeaderDevFallbackIncludesUiKernelWithoutRemovingCoreFiles(): void
    {
        $phtml = (string)file_get_contents(BP . 'app/code/Weline/Frontend/view/blocks/header/base.phtml');
        self::assertStringContainsString('<js defer>Weline_Frontend::js/ui-kernel.js</js>', $phtml);
        foreach (['runtime.js', 'dom-observer.js', 'weline-api-business.js', 'url-frontend.js'] as $core) {
            self::assertStringContainsString($core, $phtml);
        }
    }

    public function testUiKernelHasLoopGuardsLifecycleAndAsyncCssHydration(): void
    {
        self::assertFileExists($this->jsFile);
        $js = (string)file_get_contents($this->jsFile);
        foreach ([
            '__isUiKernel', 'WeakMap', 'AbortController', 'reentryBudget',
            'requestIdleCallback', 'IntersectionObserver', 'loadCss', "media = 'print'",
            'batchReads', 'batchWrites', 'override', 'define:', 'mount:', 'unmountTree:', 'scan:',
        ] as $needle) {
            self::assertStringContainsString($needle, $js, 'ui-kernel missing contract feature: ' . $needle);
        }
        self::assertStringNotContainsString('eval(', $js);
        self::assertStringNotContainsString('document.write', $js);
    }

    public function testUiKernelSyntaxValidWhenNodeAvailable(): void
    {
        $node = trim((string)@shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node binary not available on this host');
        }
        $out = (string)shell_exec(escapeshellarg($node) . ' --check ' . escapeshellarg($this->jsFile) . ' 2>&1');
        self::assertSame('', trim($out), 'ui-kernel.js syntax check failed: ' . $out);
    }
}
