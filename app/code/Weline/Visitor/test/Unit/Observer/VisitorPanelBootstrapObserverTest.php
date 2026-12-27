<?php

declare(strict_types=1);

namespace Weline\Visitor\test\Unit\Observer;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Event\Event;
use Weline\Visitor\Observer\VisitorPanelBootstrapObserver;

final class VisitorPanelBootstrapObserverTest extends TestCase
{
    public function testExecuteNeverInjectsPanelBootstrapIntoHtmlResponses(): void
    {
        $observer = new VisitorPanelBootstrapObserver();
        $html = '<!DOCTYPE html><html><body><main>ok</main></body></html>';

        foreach (['Weline_Framework::telemetry::request_collected', 'Weline_Framework::App::run_after'] as $eventName) {
            $event = new Event(['result' => $html, 'data' => ['result' => $html]]);
            $event->setName($eventName);
            $observer->execute($event);

            self::assertSame($html, $event->getData('result'), $eventName);
            $data = $event->getData('data');
            self::assertIsArray($data);
            self::assertSame($html, $data['result'] ?? null, $eventName);
            self::assertStringNotContainsString('data-weline-panel-visitor-bootstrap', (string)$event->getData('result'));
            self::assertStringNotContainsString('__WELINE_PANEL_TAB_QUEUE__', (string)$event->getData('result'));
        }
    }

    public function testEventXmlNoLongerRegistersPanelBootstrapObserver(): void
    {
        $eventXmlPath = \dirname(__DIR__, 3) . '/etc/event.xml';
        self::assertFileExists($eventXmlPath);
        $xml = (string)\file_get_contents($eventXmlPath);

        self::assertStringNotContainsString('VisitorPanelBootstrapObserver', $xml);
        self::assertStringNotContainsString('visitor_panel_bootstrap', $xml);
    }
}
