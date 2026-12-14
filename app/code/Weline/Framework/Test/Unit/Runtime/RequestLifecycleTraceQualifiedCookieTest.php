<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Weline\Framework\Context;
use Weline\Framework\Http\CookieScope;
use Weline\Framework\Runtime\RequestLifecycleTrace;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeInterface;

final class RequestLifecycleTraceQualifiedCookieTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTraceCanArmAfterTheRequestCookieScopeIsResolved(): void
    {
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        CookieScope::setPolicyResolverOverride(static fn(): array => ['active' => false]);
        $panelValue = RequestLifecycleTrace::buildPanelTraceCookieValue();
        // A real request exposes parsed cookies as superglobals too (emulated);
        // PanelTraceCookie::read() prefers $_COOKIE before the Cookie helper.
        $_COOKIE = ['w_weline_trace_panel_w0' => $panelValue];
        Context::enter(new Context([
            'input' => ['uri' => '/api/framework/query-bin', 'cookie' => [
                'w_weline_trace_panel_w0' => $panelValue,
            ]],
            'runtime' => ['request_context' => ['initialized' => true]],
        ]));
        try {
            self::assertTrue(\Weline\Framework\Runtime\RequestContext::isInitialized());
            // 终裁：不要求预解析阶段早武装；CookieScope 解析完成后可武装（late arming）。
            CookieScope::setPolicyResolverOverride(static fn(): array => ['active' => true, 'name_suffix' => '_w0', 'mount_path' => '/']);
            self::assertTrue(RequestLifecycleTrace::isPanelTraceArmed());
            self::assertTrue(RequestLifecycleTrace::isEnabled());
        } finally {
            $_COOKIE = [];
            CookieScope::setPolicyResolverOverride(null);
            Context::leave();
            Runtime::resetModeCache();
            RequestLifecycleTrace::reset();
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testColdQueryRequestReadsOnlyItsOwnSignedTraceCookies(): void
    {
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        CookieScope::setPolicyResolverOverride(static fn(): array => ['active' => true, 'name_suffix' => '_w0', 'mount_path' => '/']);
        $panelValue = RequestLifecycleTrace::buildPanelTraceCookieValue();
        $tplPerfValue = RequestLifecycleTrace::buildPanelTplPerfCookieValue();
        $_COOKIE = [
            'w_weline_trace_panel_w0' => $panelValue,
            'w_weline_tpl_perf_w0' => $tplPerfValue,
        ];
        Context::enter(new Context([
            'input' => ['uri' => '/api/framework/query-bin', 'cookie' => [
                'w_weline_trace_panel_w0' => $panelValue,
                'w_weline_tpl_perf_w0' => $tplPerfValue,
            ]],
            'runtime' => ['request_context' => ['initialized' => true]],
        ]));
        try {
            self::assertTrue(\Weline\Framework\Runtime\RequestContext::isInitialized());
            self::assertTrue(RequestLifecycleTrace::isPanelTraceArmed());
            self::assertTrue(RequestLifecycleTrace::isPanelTplPerfArmed());
            self::assertTrue(RequestLifecycleTrace::isEnabled());
            CookieScope::setPolicyResolverOverride(static fn(): array => ['active' => true, 'name_suffix' => '_w1', 'mount_path' => '/']);
            self::assertFalse(RequestLifecycleTrace::isPanelTraceArmed());
            self::assertFalse(RequestLifecycleTrace::isPanelTplPerfArmed());
        } finally {
            $_COOKIE = [];
            CookieScope::setPolicyResolverOverride(null);
            Context::leave();
            Runtime::resetModeCache();
            RequestLifecycleTrace::reset();
        }
    }
}
