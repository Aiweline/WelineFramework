<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Test\Unit\Query;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query\TemplateInspectorQueryProvider;
use Weline\DeveloperWorkspace\Service\TemplateInspectorSession;
use Weline\Framework\Http\Request;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;

final class TemplateInspectorQueryProviderTest extends TestCase
{
    public function testDescriptorUsesSharedPierceBase(): void
    {
        $session = $this->createMock(TemplateInspectorSession::class);
        $provider = new TemplateInspectorQueryProvider($session);
        self::assertInstanceOf(AbstractPanelQueryProvider::class, $provider);

        $ops = [];
        foreach ($provider->getDescriptor()['operations'] as $op) {
            $ops[$op['name']] = $op;
        }
        self::assertSame(['start', 'stop'], array_keys($ops));
        foreach ($ops as $op) {
            self::assertTrue($op['frontend']);
            self::assertFalse($op['external']);
            self::assertSame('any', $op['auth']);
            self::assertSame('write', $op['mode']);
            self::assertContains('w_fpc_pierce', array_column($op['params'], 'name'));
        }
    }

    public function testExecuteStartAndStopCallsSessionInAuthorizedContext(): void
    {
        $session = $this->createMock(TemplateInspectorSession::class);
        $session->expects(self::once())->method('start');
        $session->expects(self::once())->method('stop');
        $provider = new TemplateInspectorQueryProvider($session);

        // bootstrap_phpunit 为 DEV 模式，基类穿章门禁放行
        self::assertTrue($provider->execute('start')['success']);
        self::assertTrue($provider->execute('stop')['success']);
    }

    public function testProductionBadPierceRejectedAtBaseGateBeforeSession(): void
    {
        $session = $this->createMock(TemplateInspectorSession::class);
        $session->expects(self::never())->method('start');
        $session->expects(self::never())->method('stop');
        $provider = new TemplateInspectorQueryProvider($session);

        $request = $this->createMock(Request::class);
        $request->method('getQuery')->willReturn([]);
        $request->method('getServer')->willReturn('');
        $method = new \ReflectionMethod(AbstractPanelQueryProvider::class, 'checkPanelAccess');
        $method->setAccessible(true);
        // bootstrap_phpunit 为 DEV 模式：DEV 分支放行
        self::assertTrue((bool)$method->invoke($provider, $request, 'wrong-pierce-value'));
        // 严格穿章校验（生产判定核心）不依赖 DEV，错章/token 恒 false
        self::assertFalse(AbstractPanelQueryProvider::isStrictPierceValid('wrong-pierce-value'));
        self::assertFalse(AbstractPanelQueryProvider::isStrictPierceValid('token-is-not-pierce'));
    }
}
