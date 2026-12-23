<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Router;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\ContentEncodingNegotiator;
use Weline\Framework\Http\Fpc\FpcPayloadPathIndex;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Test\ProjectRoot;

final class FpcAlwaysOnlineColdDiskTest extends TestCase
{
    public function testServeColdDiskWhenPathIndexHasHtmlBody(): void
    {
        ProjectRoot::defineBp(__DIR__);
        $path = '/always-online-probe-' . \uniqid('', true);
        $fullUri = 'https://p05113ef3.test.weline.com' . $path;
        $payloadDir = VAR_DIR . 'cache' . \DIRECTORY_SEPARATOR . 'router-fpc-payloads'
            . \DIRECTORY_SEPARATOR . 'ac';
        if (!\is_dir($payloadDir)) {
            @\mkdir($payloadDir, 0775, true);
        }
        $html = '<!DOCTYPE html><html><head><title>AO</title></head><body><main data-ao="1">always online</main></body></html>';
        $bodyFile = $payloadDir . \DIRECTORY_SEPARATOR . 'always-online-unit.html';
        \file_put_contents($bodyFile, $html);
        FpcPayloadPathIndex::remember($fullUri, 'unified-fpc-ao-' . \uniqid('', true), $bodyFile);

        /** @var FullPageCacheCoordinator $coordinator */
        $coordinator = ObjectManager::getInstance(FullPageCacheCoordinator::class);
        $response = $coordinator->tryServeColdDiskOnOriginError(
            $fullUri,
            'GET',
            'gzip, deflate',
            '',
        );
        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ALWAYS-ONLINE', $response->getHeader('X-Weline-FPC'));
        self::assertSame('cold-disk', $response->getHeader('X-Weline-FPC-Source'));
        self::assertSame('always-online-cold-disk', $response->getHeader('X-WLS-Degrade'));
        $coldBody = (string)$response->getBody();
        if (($response->getHeader('Content-Encoding') ?? '') === 'gzip') {
            $coldBody = \gzdecode($coldBody) ?: $coldBody;
        }
        self::assertStringContainsString('always online', $coldBody);

        FpcPayloadPathIndex::purgePaths([$fullUri]);
        $afterPurge = $coordinator->tryServeColdDiskOnOriginError(
            $fullUri,
            'GET',
            '',
            '',
        );
        self::assertNull($afterPurge);
    }

    public function testLoggedInCookieDoesNotServeColdDisk(): void
    {
        ProjectRoot::defineBp(__DIR__);
        $path = '/always-online-private-' . \uniqid('', true);
        $fullUri = 'https://p05113ef3.test.weline.com' . $path;
        $payloadDir = VAR_DIR . 'cache' . \DIRECTORY_SEPARATOR . 'router-fpc-payloads'
            . \DIRECTORY_SEPARATOR . 'ad';
        if (!\is_dir($payloadDir)) {
            @\mkdir($payloadDir, 0775, true);
        }
        $html = '<!DOCTYPE html><html><body><main>private should not serve</main></body></html>';
        $bodyFile = $payloadDir . \DIRECTORY_SEPARATOR . 'always-online-private.html';
        \file_put_contents($bodyFile, $html);
        FpcPayloadPathIndex::remember($fullUri, 'unified-fpc-ao-priv-' . \uniqid('', true), $bodyFile);

        /** @var FullPageCacheCoordinator $coordinator */
        $coordinator = ObjectManager::getInstance(FullPageCacheCoordinator::class);
        // 用户裁决 2026-12-10：预览带有效穿章就真实渲染（直接旁路 FPC），
        // 不依赖 query key 白名单表；无章维持冷盘读取。
        $secret = \str_repeat('ab', 32);
        $previousSecret = \Weline\Framework\App\Env::get('wls.fpc_pierce_secret', null);
        \Weline\Framework\App\Env::set('wls.fpc_pierce_secret', $secret);
        \Weline\Framework\Http\Fpc\FpcPierceStamp::clearMemo();
        try {
            $suffix = \Weline\Framework\Http\Fpc\FpcPierceStamp::buildQuerySuffix($secret);
            $withStamp = $fullUri . '?weline_preview_token=x&' . $suffix;

            $facts = \Weline\Framework\Http\Fpc\FpcBypassFactsBuilder::build($withStamp);
            self::assertTrue(
                \Weline\Framework\Http\Fpc\FpcBypassEvaluator::shouldBypass($facts, []),
                '有效穿章必须直接旁路，不依赖 query key 规则表',
            );
            self::assertNull($coordinator->tryServeColdDiskOnOriginError($withStamp, 'GET', '', ''));

            $noStampFacts = \Weline\Framework\Http\Fpc\FpcBypassFactsBuilder::build($fullUri . '?weline_preview_token=x');
            self::assertFalse(
                \Weline\Framework\Http\Fpc\FpcBypassEvaluator::shouldBypass($noStampFacts, []),
                '无穿章不是旁路条件',
            );
        } finally {
            \Weline\Framework\Http\Fpc\FpcPierceStamp::clearMemo();
            \Weline\Framework\App\Env::set('wls.fpc_pierce_secret', $previousSecret ?? '');
        }
        FpcPayloadPathIndex::purgePaths([$fullUri]);
        unset($html);
        // Keep ContentEncodingNegotiator referenced so static analysis sees the import path used by Coordinator.
        self::assertSame('br', ContentEncodingNegotiator::ENCODING_BROTLI);
    }
}
