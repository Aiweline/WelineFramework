<?php

declare(strict_types=1);

namespace Weline\Visitor\test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Visitor\Service\VisitorPanelBootstrapHtmlService;

final class VisitorPanelBootstrapHtmlServiceTest extends TestCase
{
    public function testRenderOutputsOnlyExplicitSandboxMonitorBootstrapWithoutPanelScripts(): void
    {
        $service = new class extends VisitorPanelBootstrapHtmlService {
            public function shouldInject(): bool
            {
                return true;
            }
        };

        $html = $service->render();

        self::assertStringContainsString('data-wesm-bootstrap="1"', $html);
        self::assertStringContainsString('weline_event_sandbox_monitor_v1', $html);
        self::assertStringContainsString('weline_lifecycle_assistant_v1', $html);
        self::assertStringContainsString('event-sandbox-monitor.js', $html);
        self::assertStringNotContainsString('<script src=', $html);

        // 面板 Tab 注册与懒加载队列引导必须彻底移除
        self::assertStringNotContainsString('data-weline-panel-visitor-bootstrap', $html);
        self::assertStringNotContainsString('__WELINE_PANEL_TAB_QUEUE__', $html);
        self::assertStringNotContainsString('__WELINE_PANEL_REPORT_PROVIDERS__', $html);
        self::assertStringNotContainsString('__WELINE_VISITOR_PANEL__', $html);
        self::assertStringNotContainsString('registerTab', $html);
        self::assertStringNotContainsString('weline-panel-visitor.js', $html);
    }

    public function testDeniedDeveloperAccessReturnsEmptyHtml(): void
    {
        $service = new class extends VisitorPanelBootstrapHtmlService {
            public function shouldInject(): bool
            {
                return false;
            }
        };

        self::assertSame('', $service->render());
    }
}
