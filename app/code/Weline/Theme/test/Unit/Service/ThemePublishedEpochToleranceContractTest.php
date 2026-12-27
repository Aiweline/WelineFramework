<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Weline\Theme\Service\ThemePublishedVersionRuntimeResolver;

/**
 * TU epoch 后缀容忍契约（2026-12-27 specpartssupply CF 边缘旧 .e86 页死循环收口）：
 *  - 同 base code（同一当前已发布版本行）、仅 `.e{epoch}` 不同 → 可接受，握手不再 409；
 *  - 无 `.e` 后缀的 id 不走本容忍分支；不同版本号只比对当前 published 行（不查 recent 旧密封版本）。
 */
final class ThemePublishedEpochToleranceContractTest extends TestCase
{
    public function testAcceptableMethodInvokesEpochToleranceBeforeReturningFalse(): void
    {
        $ref = new ReflectionMethod(ThemePublishedVersionRuntimeResolver::class, 'isAcceptableStorefrontGenerationId');
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);
        $src = \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
        $callPos = \strpos($src, '$this->isSameCurrentPublishedBaseCode($clientVersionId)');
        self::assertNotFalse($callPos);

        $helperRef = new ReflectionMethod(ThemePublishedVersionRuntimeResolver::class, 'isSameCurrentPublishedBaseCode');
        $hLines = \file((string)$helperRef->getFileName());
        self::assertIsArray($hLines);
        $hSrc = \implode('', \array_slice($hLines, $helperRef->getStartLine() - 1, $helperRef->getEndLine() - $helperRef->getStartLine() + 1));
        self::assertStringContainsString("preg_replace('/\\.e\\d+$/', '', \$clientVersionId)", $hSrc);
        self::assertStringContainsString('$versions->getPublished(', $hSrc);
        self::assertStringNotContainsString('listRecentSealedVersions', $hSrc, 'epoch 容忍不得接受旧版本号');
    }

    public function testIdsWithoutEpochSuffixShortCircuitBeforeDbLookup(): void
    {
        $resolver = (new \ReflectionClass(ThemePublishedVersionRuntimeResolver::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod(ThemePublishedVersionRuntimeResolver::class, 'isSameCurrentPublishedBaseCode');
        // 无 .e 后缀或 .e 剥离后为空：必须在查库前直接返回 false（纯计算，可在无 DB 单测下调用）。
        self::assertFalse($m->invoke($resolver, 't17.frontend.normal.bd325f5332bc.v1'));
        self::assertFalse($m->invoke($resolver, ''));
        self::assertFalse($m->invoke($resolver, 't0.frontend.x.y.v1'));
    }
}
