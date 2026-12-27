<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Service\Query;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Http\Request;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;

final class AbstractPanelQueryProviderTest extends TestCase
{
    public function testDescriptorDeclaresPierceParamAndSecureFlags(): void
    {
        $provider = $this->newProvider(false);
        $descriptor = $provider->getDescriptor();

        self::assertArrayNotHasKey('external', $descriptor);
        self::assertSame('Weline_Framework', $descriptor['module']);
        foreach ($descriptor['operations'] as $operation) {
            self::assertTrue($operation['frontend']);
            self::assertFalse($operation['external']);
            self::assertSame('any', $operation['auth']);
            $names = array_column($operation['params'], 'name');
            self::assertContains('w_fpc_pierce', $names);
            self::assertSame(1, count(array_keys($names, 'w_fpc_pierce', true)));
            self::assertContains('keyword', $names);
        }
    }

    public function testProductionAccessChecksExplicitThenQueryAndCookie(): void
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            self::markTestSkipped('install pierce secret unavailable');
        }
        $provider = $this->newProvider(false);
        $method = new \ReflectionMethod(AbstractPanelQueryProvider::class, 'checkPanelAccess');
        $method->setAccessible(true);

        $empty = $this->requestWith([], '');
        self::assertFalse($method->invoke($provider, $empty, null));
        self::assertTrue($method->invoke($provider, $empty, $secret));
        self::assertFalse($method->invoke($provider, $empty, 'bad-pierce'));
        self::assertFalse($method->invoke($provider, $empty, 'legacy-token'));

        // 显式传了错误穿章时，不偷偷回落到 Cookie 放行，避免用错身份。
        $withCookie = $this->requestWith([], 'w_weline_fpc_pierce=' . $secret);
        self::assertFalse($method->invoke($provider, $withCookie, 'bad-pierce'));
        self::assertTrue($method->invoke($provider, $withCookie, null));

        $withQuery = $this->requestWith(['w_fpc_pierce' => $secret], '');
        self::assertTrue($method->invoke($provider, $withQuery, null));
    }

    public function testDevModeBypassesAccess(): void
    {
        $provider = $this->newProvider(true);
        $method = new \ReflectionMethod(AbstractPanelQueryProvider::class, 'checkPanelAccess');
        $method->setAccessible(true);

        self::assertTrue($method->invoke($provider, $this->requestWith([], ''), null));
    }

    public function testExecuteStripsPierceBeforeBusinessAndRejectsBadPierce(): void
    {
        $secret = FpcPierceStamp::readSecret();
        if ($secret === '') {
            self::markTestSkipped('install pierce secret unavailable');
        }
        // DEV 环境下基类放行，专注验证参数剥离；生产拒绝路径用纯内存 checkPanelAccess 已覆盖。
        $provider = $this->newProvider(true);
        $result = $provider->execute('ping', ['keyword' => 'abc', 'w_fpc_pierce' => 'secret-value']);
        self::assertTrue($result['success']);
        self::assertSame(['keyword' => 'abc'], $result['received']);
        self::assertArrayNotHasKey('w_fpc_pierce', $result['received']);
    }

    private function requestWith(array $query, string $cookie): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getQuery')->willReturn($query);
        $request->method('getServer')->willReturnCallback(
            static fn(string $key) => $key === 'HTTP_COOKIE' ? $cookie : ''
        );

        return $request;
    }

    private function newProvider(bool $dev): AbstractPanelQueryProvider
    {
        return new class($dev) extends AbstractPanelQueryProvider {
            public function __construct(private readonly bool $devFlag)
            {
            }

            public function getProviderName(): string
            {
                return 'test_panel_base';
            }

            public function getProviderModule(): string
            {
                return 'Weline_Framework';
            }

            protected function isDevMode(): bool
            {
                return $this->devFlag;
            }

            protected function panelOperations(): array
            {
                return [
                    'ping' => [
                        'mode' => 'read',
                        'params' => [
                            'keyword' => ['type' => 'string', 'required' => false],
                            'w_fpc_pierce' => ['type' => 'string', 'required' => true], // 基类须覆盖为可选且去重
                        ],
                    ],
                ];
            }

            protected function handlePanelOperation(string $operation, array $params): mixed
            {
                return ['success' => true, 'received' => $params];
            }
        };
    }
}
