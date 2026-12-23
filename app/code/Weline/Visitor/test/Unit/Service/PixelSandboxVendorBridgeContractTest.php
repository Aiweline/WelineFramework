<?php

declare(strict_types=1);

namespace Weline\Visitor\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Manager\ObjectManager;
use Weline\Visitor\Service\PixelEventVendorManager;

/**
 * 沙盒供应商桥契约：
 * - 沙盒帧只做 event_map 映射并回传父页（隔离试发，绝不在帧内调用第三方 SDK）；
 * - 父页只接受自己 vendor 帧的消息，有界记录；
 * - pixel.js 与内联下发的 taglib/js/pixel.phtml 两份实现保持一致。
 */
final class PixelSandboxVendorBridgeContractTest extends TestCase
{
    /** @return list<string> */
    private function jsSources(): array
    {
        return [
            \BP . 'app/code/Weline/Visitor/view/statics/js/pixel.js',
            \BP . 'app/code/Weline/Visitor/view/taglib/js/pixel.phtml',
        ];
    }

    private function defaultSandboxJs(string $code): string
    {
        $manager = ObjectManager::getInstance(PixelEventVendorManager::class);
        $method = new \ReflectionMethod($manager, 'defaultSandboxJs');
        $method->setAccessible(true);

        return (string)$method->invoke($manager, $code);
    }

    public function testSandboxBridgeMapsEnvelopeAndReportsToParentOnly(): void
    {
        foreach (['ga4', 'gtm'] as $code) {
            $js = $this->defaultSandboxJs($code);
            self::assertStringContainsString('weline-pixel-sandbox/v1', $js, $code . ': 必须只监听沙盒信封通道');
            self::assertStringContainsString('weline-pixel-sandbox-report/v1', $js, $code . ': 必须回传父页');
            self::assertStringContainsString('env.third_party_event', $js, $code . ': 必须按 event_map 映射');
            self::assertStringContainsString('env.ga4_event', $js, $code . ': 必须保留 ga4_event 映射');
            self::assertStringContainsString('window.parent.postMessage', $js, $code . ': 只能回传父页');
            foreach (['gtag(', 'googletagmanager', 'script.src', 'dataLayer.push'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $js, $code . ': 沙盒帧内禁止直连第三方（' . $forbidden . '）');
            }
        }
    }

    public function testParentListenerOnlyTrustsOwnVendorFramesAndKeepsBoundedRecords(): void
    {
        $blocks = [];
        foreach ($this->jsSources() as $file) {
            $source = (string)\file_get_contents($file);
            self::assertStringContainsString('weline-pixel-sandbox-report/v1', $source, $file . ': 缺回传通道监听');
            self::assertStringContainsString('frame.contentWindow === event.source', $source, $file . ': 必须校验消息来源');
            self::assertStringContainsString('slice(-100)', $source, $file . ': 记录必须有界');
            self::assertStringContainsString('weline:pixel-sandbox:vendor-report', $source, $file . ': 必须广播给监视面板');
            $start = \strpos($source, '// 沙盒供应商回传');
            self::assertNotFalse($start, $file . ': 缺回传监听块');
            $blocks[$file] = \substr($source, $start, 1500);
        }
        self::assertSame(
            \array_values($blocks)[0],
            \array_values($blocks)[1],
            'pixel.js 与 pixel.phtml 的回传监听块必须逐字一致（同源双份防漂移）',
        );
    }
}
