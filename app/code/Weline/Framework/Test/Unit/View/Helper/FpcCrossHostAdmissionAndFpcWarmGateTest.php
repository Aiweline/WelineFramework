<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\View\Helper;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmReceiverService;
use Weline\FpcWarm\Service\FpcWarmSenderService;
use Weline\Framework\View\Helper\HtmlCacheAdmission;
use Weline\Server\Service\ServiceOrchestrator;
use Weline\Server\Service\WorkerFullPageCacheFastPath;

final class FpcCrossHostAdmissionAndFpcWarmGateTest extends TestCase
{
    public function testAdmitHostRejectsDemoCanonicalOnPublicShopUri(): void
    {
        $motorHtml = '<html><head><link rel="canonical" href="https://www.fcdcmotor.com/"></head><body>motor</body></html>';
        $demoHtml = '<html><head><link rel="canonical" href="https://pd7dc5e08.weline.localhost/"></head><body>demo</body></html>';
        $localhostDemo = '<html><head><link href="http://localhost/" rel="canonical"></head><body>demo</body></html>';

        self::assertTrue(HtmlCacheAdmission::admitHost($motorHtml, 'https://www.fcdcmotor.com/'));
        self::assertFalse(HtmlCacheAdmission::admitHost($demoHtml, 'https://www.fcdcmotor.com/'));
        self::assertFalse(HtmlCacheAdmission::admitHost($localhostDemo, 'https://www.fcdcmotor.com/'));
        // No canonical tag: do not false-reject, host guard only blocks proven mismatch.
        self::assertTrue(HtmlCacheAdmission::admitHost('<html><body>x</body></html>', 'https://www.fcdcmotor.com/'));
        // www alias equivalence
        self::assertTrue(HtmlCacheAdmission::admitHost($motorHtml, 'https://fcdcmotor.com/'));
    }

    public function testLocalOrLoopbackHostDetection(): void
    {
        self::assertTrue(HtmlCacheAdmission::isLocalOrLoopbackHost('localhost'));
        self::assertTrue(HtmlCacheAdmission::isLocalOrLoopbackHost('pd7dc5e08.weline.localhost'));
        self::assertTrue(HtmlCacheAdmission::isLocalOrLoopbackHost('127.0.0.1:8088'));
        self::assertTrue(HtmlCacheAdmission::isLocalOrLoopbackHost('::1'));
        self::assertFalse(HtmlCacheAdmission::isLocalOrLoopbackHost('www.fcdcmotor.com'));
        self::assertFalse(HtmlCacheAdmission::isLocalOrLoopbackHost('www.fcdcmotor.com:443'));
    }

    public function testFastPathBypassesInternalHostHealthProbeAndRejectsCrossHostWire(): void
    {
        $fp = (new \ReflectionClass(WorkerFullPageCacheFastPath::class))->newInstanceWithoutConstructor();

        $strip = new \ReflectionMethod(WorkerFullPageCacheFastPath::class, 'stripCachedRouteHint');
        $wireWithOldHint = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nX-Weline-Route-Hint: h=1&sni=pd7dc5e08.weline.localhost\r\n\r\n<html></html>";
        $stripped = $strip->invoke($fp, $wireWithOldHint);
        self::assertStringNotContainsString('pd7dc5e08', $stripped);
        self::assertStringContainsString("Content-Type: text/html\r\n", $stripped);

        $check = new \ReflectionMethod(WorkerFullPageCacheFastPath::class, 'cachedWireResponseMatchesHost');
        $demoWire = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n"
            . '<html><head><link rel="canonical" href="https://pd7dc5e08.weline.localhost/"></head><body>x</body></html>';
        self::assertFalse($check->invoke($fp, $demoWire, 'https://www.fcdcmotor.com/'));

        $motorWire = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n"
            . '<html><head><link rel="canonical" href="https://www.fcdcmotor.com/"></head><body>x</body></html>';
        self::assertTrue($check->invoke($fp, $motorWire, 'https://www.fcdcmotor.com/'));
    }

    public function testReceiverPackageValidatorRejectsLocalOriginAndWrongHostLeaf(): void
    {
        $receiver = (new \ReflectionClass(FpcWarmReceiverService::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(FpcWarmReceiverService::class, 'validatePackageForOnlineTarget');

        self::assertSame(
            'origin_host_not_online_domain',
            $m->invoke($receiver, '/tmp/nonexistent-pkg', 'http://127.0.0.1:8088')
        );

        $tmp = sys_get_temp_dir() . '/fpc_gate_test_' . bin2hex(random_bytes(4));
        mkdir($tmp . '/payloads', 0777, true);
        try {
            $html = '<html><head><link rel="canonical" href="https://pd7dc5e08.weline.localhost/"></head><body>demo</body></html>';
            file_put_contents($tmp . '/payloads/a.html', $html);
            file_put_contents(
                $tmp . '/entries.jsonl',
                json_encode([
                    'body_relpath' => 'payloads/a.html',
                    'encoding' => 'identity',
                    'full_uri' => 'https://www.fcdcmotor.com/',
                ]) . "\n"
            );
            self::assertSame(
                'package_leaf_host_mismatch',
                $m->invoke($receiver, $tmp, 'https://www.fcdcmotor.com')
            );
        } finally {
            @unlink($tmp . '/payloads/a.html');
            @unlink($tmp . '/entries.jsonl');
            @rmdir($tmp . '/payloads');
            @rmdir($tmp);
        }
    }

    public function testOrchestratorAndSenderAndRenderGuardsPresent(): void
    {
        $orch = (string)file_get_contents((string)(new \ReflectionClass(ServiceOrchestrator::class))->getFileName());
        $posSkip = strpos($orch, 'worker OS processes still alive');
        $posKill = strpos($orch, '$releasedWorkers = $this->killKnownWorkerProcessesForEmergencyRestart();');
        self::assertNotFalse($posSkip);
        self::assertNotFalse($posKill);
        self::assertLessThan($posKill, $posSkip, 'live OS process guard must run before emergency mass-kill');
        self::assertStringContainsString('canGrantDrainFirstRecycleSafely', $orch);

        $senderSrc = (string)file_get_contents((string)(new \ReflectionClass(FpcWarmSenderService::class))->getFileName());
        self::assertStringContainsString("'host_mismatch'", $senderSrc);

        $renderPath = dirname(__DIR__, 5) . '/FpcWarm/Console/Fpc/Render.php';
        $renderSrc = (string)file_get_contents($renderPath);
        self::assertStringContainsString('isLocalOrLoopbackHost', $renderSrc, 'fpc:render must reject local domain host');
    }


    public function testRenderServeResetsRequestBoundaryStateBetweenPages(): void
    {
        $path = dirname(__DIR__, 5) . '/FpcWarm/Console/Fpc/Render.php';
        $src = (string)file_get_contents($path);
        self::assertStringContainsString('StateManager::reset()', $src);
        self::assertStringContainsString('RequestContext::cleanup()', $src);
        self::assertStringContainsString('Url::resetParserRequestCaches()', $src);
        self::assertStringContainsString('ObjectManager::removeInstance(\\Weline\\Framework\\Http\\Request::class)', $src);
    }
}
