<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Controller\SyncActions;
use Weline\FpcWarm\Model\FpcWarmAssist;
use Weline\FpcWarm\Model\FpcWarmGrant;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmAssistWatchService;
use Weline\FpcWarm\Service\FpcWarmGrantService;

/**
 * 授权删除：墓碑保留哈希，同步端点回 grant_deleted，协助方标记原站已删除并停止预热。
 */
final class GrantDeleteNotifyContractTest extends TestCase
{
    public function testGrantAndAssistDeclareDeletedStatuses(): void
    {
        self::assertSame('deleted', FpcWarmGrant::STATUS_DELETED);
        self::assertSame('origin_deleted', FpcWarmAssist::STATUS_ORIGIN_DELETED);
    }

    public function testDeleteKeepsHashTombstoneAndInspectRecognizesDeleted(): void
    {
        $delete = $this->methodSource(FpcWarmGrantService::class, 'delete');
        $inspect = $this->methodSource(FpcWarmGrantService::class, 'inspect');
        self::assertStringContainsString('STATUS_DELETED', $delete);
        self::assertStringContainsString('schema_fields_TOKEN_SECRET', $delete);
        self::assertStringContainsString('token_hash', $delete);
        self::assertStringContainsString('STATUS_DELETED', $inspect);
    }

    public function testSyncEndpointReturnsGrantDeletedForTombstone(): void
    {
        $src = (string)\file_get_contents((new \ReflectionClass(SyncActions::class))->getFileName());
        self::assertStringContainsString("inspect(\$token)", $src);
        self::assertStringContainsString("'grant_deleted'", $src);
        self::assertStringContainsString("'grant_exists' => false", $src);
        self::assertStringContainsString('410', $src);
        self::assertStringContainsString('fetchJsonStatus', $src);
        self::assertStringContainsString('Response::json($data, $status)', $src);
    }

    public function testAssistMarksOriginDeletedAndStopsWarmWatch(): void
    {
        $warm = $this->methodSource(FpcWarmAssistService::class, 'warm');
        $push = $this->methodSource(FpcWarmAssistService::class, 'push');
        $refresh = $this->methodSource(FpcWarmAssistService::class, 'refreshOriginGrantState');
        $watch = (string)\file_get_contents((new \ReflectionClass(FpcWarmAssistWatchService::class))->getFileName());
        $tpl = (string)\file_get_contents(\dirname(__DIR__, 3) . '/view/templates/backend/FpcWarm/index.phtml');

        self::assertStringContainsString('origin_deleted', $warm);
        self::assertStringContainsString('origin_deleted', $push);
        self::assertStringContainsString('grant_deleted', $refresh);
        self::assertStringContainsString('origin_deleted', $watch);
        self::assertStringContainsString("deletegrant", $tpl);
        self::assertStringContainsString("<?= __('删除') ?>", $tpl);
        self::assertStringContainsString('被协助方已删除', $tpl);
        self::assertStringContainsString('$domains !== [] && !$originDeleted', $tpl);
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
