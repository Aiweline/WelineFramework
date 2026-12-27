<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Observer;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Event\Event;
use Weline\Framework\Runtime\RequestContext;
use Weline\Theme\Observer\InjectLcpImagePreload;
use Weline\Theme\Service\Head\LcpImagePreloadRegistry;

final class InjectLcpImagePreloadTest extends TestCase
{
    protected function tearDown(): void
    {
        RequestContext::remove(LcpImagePreloadRegistry::REQUEST_KEY);
        RequestContext::sharedRemove(LcpImagePreloadRegistry::REQUEST_KEY);
        parent::tearDown();
    }

    public function testInjectsBeforeFirstStylesheetPreloadAndIsIdempotent(): void
    {
        LcpImagePreloadRegistry::publish('/static/Weline/hanfu/frontend/assets/images/changan/hero-scene-800.webp');
        $html = '<html><head><link rel="preload" as="style" href="/a.css"><style>.x{color:red}</style></head><body class="ca-hero">x</body></html>';
        $observer = new InjectLcpImagePreload();

        $event = new Event();
        $event->setData('content', $html);
        $observer->execute($event);
        $out = (string)$event->getData('content');

        $lcpPos = strpos($out, 'data-weline-lcp-preload="1"');
        $cssPos = strpos($out, 'href="/a.css"');
        self::assertIsInt($lcpPos);
        self::assertIsInt($cssPos);
        self::assertLessThan($cssPos, $lcpPos, 'LCP image preload must precede bulk CSS preloads');
        self::assertSame(1, substr_count($out, 'data-weline-lcp-preload'));

        $again = new Event();
        $again->setData('content', $out);
        $observer->execute($again);
        self::assertSame(1, substr_count((string)$again->getData('content'), 'data-weline-lcp-preload'));
    }

    public function testSkipsDocumentsWithoutHeadOrWithoutPublishedUrl(): void
    {
        $observer = new InjectLcpImagePreload();

        $fragment = new Event();
        $fragment->setData('content', '<section class="ca-hero">fragment</section>');
        $observer->execute($fragment);
        self::assertSame('<section class="ca-hero">fragment</section>', (string)$fragment->getData('content'));

        // Empty manifest in default test context + empty registry => unchanged.
        LcpImagePreloadRegistry::publish('javascript:alert(1)'); // rejected unsafe URL
        self::assertSame('', LcpImagePreloadRegistry::pull());
        $doc = new Event();
        $doc->setData('content', '<html><head></head><body>ok</body></html>');
        $observer->execute($doc);
        self::assertSame('<html><head></head><body>ok</body></html>', (string)$doc->getData('content'));
    }
}
