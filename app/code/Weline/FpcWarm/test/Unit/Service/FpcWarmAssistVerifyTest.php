<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistVerifyService;

final class FpcWarmAssistVerifyTest extends TestCase
{
    public function testExtractGenerationUidFromHtml(): void
    {
        $html = '<html data-weline-generation="b268a2d4c8ca~hanfu/v3~tu-20261229-141440-03052b">';
        self::assertSame(
            'b268a2d4c8ca~hanfu/v3~tu-20261229-141440-03052b',
            FpcWarmAssistVerifyService::extractGenerationUid($html)
        );
        $json = '{"generationUid":"abc~x/v1~tu-1"}';
        self::assertSame('abc~x/v1~tu-1', FpcWarmAssistVerifyService::extractGenerationUid($json));
    }

    public function testSplitHttpMessageParsesFpcHeader(): void
    {
        $raw = "HTTP/2 200\r\nx-weline-fpc: HIT\r\nx-weline-fpc-source: html-disk\r\n\r\n<body>";
        [$headers, $body] = FpcWarmAssistVerifyService::splitHttpMessage($raw);
        self::assertSame('<body>', $body);
        self::assertTrue(FpcWarmAssistVerifyService::headerContains($headers, 'x-weline-fpc', 'HIT'));
    }
}