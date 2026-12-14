<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Router;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 6), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);

use PHPUnit\Framework\TestCase;
use Weline\Framework\Router\StorefrontRouteInvalidSignal;

/**
 * 路由权威门禁·信号组装（2026-12-14 用户架构裁决）：
 *
 *  - 形似货币/语言前缀段被白名单拒绝 = 确定的攻击信号；
 *  - 事件 payload 必须带齐 WLS 计数与审计所需字段（kind/segment/uri/host/ip/mode）；
 *  - backend/rest_backend 区域不产生信号（后台 URL 合法性另属）；
 *  - 货币与语言同时被拒时，kind 按路径段顺序报先出现的那个（货币在前）。
 */
final class StorefrontRouteInvalidSignalTest extends TestCase
{
    public function testCurrencyRejectionProducesBadCurrencyKind(): void
    {
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: 'ABC',
            rejectedLanguage: '',
            uri: '/ABC/blog/x',
            host: 'example.com',
            clientIp: '1.2.3.4',
            mode: 'enforce'
        );
        self::assertNotNull($signal);
        self::assertSame('bad_currency_prefix', $signal->kind());
        self::assertSame('ABC', $signal->segment());
    }

    public function testLanguageRejectionProducesBadLanguageKind(): void
    {
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: '',
            rejectedLanguage: 'xx_YY',
            uri: '/xx_YY/blog/x',
            host: 'example.com',
            clientIp: '1.2.3.4',
            mode: 'observe'
        );
        self::assertNotNull($signal);
        self::assertSame('bad_language_prefix', $signal->kind());
        self::assertSame('xx_YY', $signal->segment());
    }

    public function testBothRejectedReportsCurrencyFirst(): void
    {
        // 前缀顺序固定为货币在前、语言在后（resolveLocalizationFromPathSegments 契约），
        // 双拒绝时报首段（货币）——攻击画像以首段为准。
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: 'ABC',
            rejectedLanguage: 'xx_YY',
            uri: '/ABC/xx_YY/blog/x',
            host: 'example.com',
            clientIp: '1.2.3.4',
            mode: 'enforce'
        );
        self::assertNotNull($signal);
        self::assertSame('bad_currency_prefix', $signal->kind());
        self::assertSame('ABC', $signal->segment());
    }

    public function testNoRejectionProducesNull(): void
    {
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: '',
            rejectedLanguage: '',
            uri: '/blog/x',
            host: 'example.com',
            clientIp: '1.2.3.4',
            mode: 'enforce'
        );
        self::assertNull($signal);
    }

    public function testPayloadCarriesWlsCountingFields(): void
    {
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: 'ABC',
            rejectedLanguage: '',
            uri: '/ABC/blog/x?foo=1',
            host: 'example.com',
            clientIp: '1.2.3.4',
            mode: 'enforce'
        );
        $payload = $signal->payload();
        foreach (['kind', 'segment', 'uri', 'host', 'client_ip', 'mode', 'rejected_currency', 'rejected_language', 'ts'] as $key) {
            self::assertArrayHasKey($key, $payload, "payload 缺 {$key}");
        }
        self::assertSame('/ABC/blog/x?foo=1', $payload['uri']);
        self::assertSame('example.com', $payload['host']);
        self::assertSame('1.2.3.4', $payload['client_ip']);
        self::assertSame('enforce', $payload['mode']);
        self::assertSame('ABC', $payload['rejected_currency']);
        self::assertSame('', $payload['rejected_language']);
        self::assertGreaterThan(0, $payload['ts']);
    }

    public function testModeDefaultsToEnforce(): void
    {
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: 'ABC',
            rejectedLanguage: '',
            uri: '/ABC/x',
            host: 'h',
            clientIp: '1.2.3.4',
        );
        self::assertSame('enforce', $signal->payload()['mode']);
    }

    public function testObserveModePropagates(): void
    {
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: '',
            rejectedLanguage: 'xx_YY',
            uri: '/xx_YY/x',
            host: 'h',
            clientIp: '1.2.3.4',
            mode: 'observe'
        );
        self::assertSame('observe', $signal->payload()['mode']);
    }

    public function testUriIsTruncatedToBoundPayload(): void
    {
        $longUri = '/ABC/' . \str_repeat('a', 2000);
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: 'ABC',
            rejectedLanguage: '',
            uri: $longUri,
            host: 'h',
            clientIp: '1.2.3.4',
        );
        self::assertLessThanOrEqual(512, \strlen((string)$signal->payload()['uri']));
    }
}
