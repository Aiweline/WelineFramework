<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Test\Unit\Query;

use PHPUnit\Framework\TestCase;
use Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query\DeveloperWorkspaceAdminQueryProvider;
use Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query\PanelCoreQueryProvider;

final class DeveloperWorkspaceAdminQueryProviderTest extends TestCase
{
    public function testPublicDocumentationOperationDoesNotRelaxAdminBridgeAuthorization(): void
    {
        $operations = [];
        foreach ((new DeveloperWorkspaceAdminQueryProvider())->getDescriptor()['operations'] as $operation) {
            $operations[(string)$operation['name']] = $operation;
        }

        self::assertSame('backend', $operations['adminRequest']['auth']);
        self::assertSame('write', $operations['adminRequest']['mode']);
        self::assertSame('any', $operations['docsRequest']['auth']);
        self::assertSame('read', $operations['docsRequest']['mode']);
        // 通用 URL 白名单桥 panelRequest 已退役，替换为 panel_core 显式命名操作
        self::assertArrayNotHasKey('panelRequest', $operations);
    }

    public function testPanelCoreProviderExposesExplicitOperationsWithPierceParam(): void
    {
        $ops = [];
        foreach ((new PanelCoreQueryProvider())->getDescriptor()['operations'] as $op) {
            $ops[$op['name']] = $op;
            self::assertTrue($op['frontend']);
            self::assertFalse($op['external']);
            self::assertContains('w_fpc_pierce', array_column($op['params'], 'name'));
        }
        foreach (['manifests', 'verifyPierce', 'panelShell', 'panelRoutes', 'panelDocSearch', 'panelTrace', 'panelDbExplain'] as $expected) {
            self::assertArrayHasKey($expected, $ops);
        }
    }

    public function testPanelCoreRejectsUnknownOperationBeforeDispatch(): void
    {
        $provider = new PanelCoreQueryProvider();
        $this->expectException(\InvalidArgumentException::class);
        $provider->execute('unknownArbitraryUrlForward', ['url' => '/dev/tool/rest/v1/unknown']);
    }

    public function testPublicDocumentationOperationRejectsWritesAndNonDocumentationPaths(): void
    {
        $provider = new DeveloperWorkspaceAdminQueryProvider();
        self::assertSame(
            ['success' => false, 'message' => 'Documentation bridge only accepts GET'],
            $provider->execute('docsRequest', ['url' => '/dev/tool/docs/tree', 'method' => 'POST'])
        );
        self::assertSame(
            ['success' => false, 'message' => 'Unsupported documentation path: /dev/tool/rest/v1/routes'],
            $provider->execute('docsRequest', ['url' => '/dev/tool/rest/v1/routes', 'method' => 'GET'])
        );
    }
}
