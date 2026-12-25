<?php

declare(strict_types=1);

namespace Weline\Framework\Extends\Test\Unit;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Extends\CompletenessChecker;
use Weline\Framework\Extends\ExtendsRegistry;
use Weline\Framework\Extends\ExtendsScanner;

/**
 * 增量刷新（extends:rebuild -m / setup:upgrade dirty modules）不得清空目标模块下
 * 其它未参与扫描的 sourceModule 贡献。
 *
 * 回归场景：脏模块列表含 Weline_Framework 与 Weline_I18n 时，旧实现 clearModuleExtends
 * 直接 unset($registry['Weline_Framework'])，导致 SystemConfigQueryProvider 等未脏模块的
 * 查询器从 generated/extends.php 消失，随后 framework:compile 产出残缺 query_providers.php，
 * 线上报「未注册的查询器：system_config」。
 */
final class ExtendsRegistryIncrementalTargetPreserveTest extends TestCase
{
    public function testIncrementalRefreshPreservesForeignSourceContributionsToDirtyTarget(): void
    {
        $fixture = [
            'Weline_Framework' => [
                'extends' => ['stale_target_extends_cfg' => ['x' => 1]],
                'extended_by' => [
                    'Weline_SystemConfig' => [
                        $this->entry('Weline_SystemConfig', 'extends/module/Weline_Framework/Query/SystemConfigQueryProvider.php'),
                    ],
                    'Weline_Backend' => [
                        $this->entry('Weline_Backend', 'extends/module/Weline_Framework/Query/BackendQueryProvider.php'),
                    ],
                    'Weline_I18n' => [
                        $this->entry('Weline_I18n', 'extends/module/Weline_Framework/Query/OldStaleI18nProvider.php'),
                    ],
                ],
            ],
        ];

        $scanned = [
            'Weline_Framework' => [
                'extends' => [],
                'extended_by' => [
                    'Weline_I18n' => [
                        [
                            'type' => 'module',
                            'source_module' => 'Weline_I18n',
                            'source_file' => '/tmp/I18nQueryProvider.php',
                            'file_path' => 'Query/I18nQueryProvider.php',
                            'relative_path' => 'extends/module/Weline_Framework/Query/I18nQueryProvider.php',
                        ],
                    ],
                ],
            ],
        ];

        $saved = null;
        /** @var ExtendsScanner&\PHPUnit\Framework\MockObject\MockObject $scanner */
        $scanner = $this->createMock(ExtendsScanner::class);
        $scanner->method('scanModules')->willReturn($scanned);
        /** @var CompletenessChecker&\PHPUnit\Framework\MockObject\MockObject $checker */
        $checker = $this->createMock(CompletenessChecker::class);
        $checker->method('checkAll')->willReturn([]);

        $registry = $this->getMockBuilder(ExtendsRegistry::class)
            ->setConstructorArgs([$scanner, $checker])
            ->onlyMethods(['getRegistry', 'saveRegistry'])
            ->getMock();
        $registry->method('getRegistry')->willReturn($fixture);
        $registry->method('saveRegistry')->willReturnCallback(
            static function (array $data) use (&$saved): bool {
                $saved = $data;
                return true;
            }
        );

        self::assertTrue($registry->refreshForModules(['Weline_Framework', 'Weline_I18n']));
        self::assertIsArray($saved);

        $extendedBy = $saved['Weline_Framework']['extended_by'];
        self::assertArrayHasKey('Weline_SystemConfig', $extendedBy, '未脏源模块 SystemConfig 的 Query 贡献被误删');
        self::assertStringContainsString(
            'SystemConfigQueryProvider.php',
            (string)$extendedBy['Weline_SystemConfig'][0]['relative_path']
        );
        self::assertArrayHasKey('Weline_Backend', $extendedBy, '未脏源模块 Backend 的贡献被误删');

        self::assertArrayHasKey('Weline_I18n', $extendedBy);
        self::assertCount(1, $extendedBy['Weline_I18n'], '重扫源模块的旧条目必须先清再合并，不能叠加或残留');
        self::assertStringContainsString('I18nQueryProvider.php', (string)$extendedBy['Weline_I18n'][0]['relative_path']);
        self::assertSame([], $saved['Weline_Framework']['extends'], '目标模块自身过期 extends 配置应被清空');
    }

    /** @return array<string,mixed> */
    private function entry(string $sourceModule, string $relativePath): array
    {
        return [
            'type' => 'module',
            'source_module' => $sourceModule,
            'source_module_status' => true,
            'source_file' => '/tmp/' . \basename($relativePath),
            'file_path' => \basename($relativePath),
            'relative_path' => $relativePath,
        ];
    }
}
