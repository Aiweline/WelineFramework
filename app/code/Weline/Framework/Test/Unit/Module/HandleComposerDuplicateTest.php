<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Module;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Module\Handle;

/**
 * P1：composer 同名模块不得覆盖本地模块（来源优先级：app/system/framework > composer）。
 */
final class HandleComposerDuplicateTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $modules
     * @return array<string, mixed>|null
     */
    private function decide(string $moduleName, string $position, array $modules): ?array
    {
        return Handle::localModuleShadowingComposer($moduleName, $position, $modules);
    }

    public function testComposerRegistrationIsSkippedWhenAppModuleHasSameName(): void
    {
        $modules = [
            'Weline_Example' => [
                'name' => 'Weline_Example',
                'position' => 'app',
                'base_path' => '/repo/app/code/Weline/Example',
                'path' => '/repo/app/code/Weline/Example/',
            ],
        ];

        $shadowed = $this->decide('Weline_Example', 'composer', $modules);

        self::assertNotNull($shadowed);
        self::assertSame('/repo/app/code/Weline/Example', $shadowed['base_path']);
    }

    public function testComposerRegistrationIsSkippedWhenSystemOrFrameworkModuleHasSameName(): void
    {
        foreach (['system', 'framework'] as $position) {
            $modules = [
                'Weline_Core' => [
                    'name' => 'Weline_Core',
                    'position' => $position,
                    'base_path' => '/repo/app/code/Weline/Core',
                ],
            ];

            $shadowed = $this->decide('Weline_Core', 'composer', $modules);

            self::assertNotNull($shadowed, $position);
            self::assertSame('/repo/app/code/Weline/Core', $shadowed['base_path'], $position);
        }
    }

    public function testComposerRegistrationUpgradesExistingComposerModuleNormally(): void
    {
        $modules = [
            'Weline_Vendor' => [
                'name' => 'Weline_Vendor',
                'position' => 'composer',
                'base_path' => '/repo/vendor/weline/vendor',
            ],
        ];

        self::assertNull($this->decide('Weline_Vendor', 'composer', $modules));
    }

    public function testAppRegistrationIsNeverTreatedAsComposerDuplicate(): void
    {
        $modules = [
            'Weline_Example' => [
                'name' => 'Weline_Example',
                'position' => 'app',
                'base_path' => '/repo/app/code/Weline/Example',
            ],
        ];

        self::assertNull($this->decide('Weline_Example', 'app', $modules));
        self::assertNull($this->decide('Weline_Example', 'system', $modules));
        self::assertNull($this->decide('Weline_Example', 'framework', $modules));
    }

    public function testUnknownModuleIsRegisteredNormally(): void
    {
        self::assertNull($this->decide('Weline_New', 'composer', []));
    }

    public function testShadowedEntryWithoutPositionIsTreatedAsLocal(): void
    {
        // 历史模块表可能没有 position 字段：无法证明来自 composer 时按本地处理，
        // 宁可跳过 vendor 覆盖也不静默换源。
        $modules = [
            'Weline_Legacy' => [
                'name' => 'Weline_Legacy',
                'base_path' => '/repo/app/code/Weline/Legacy',
            ],
        ];

        $shadowed = $this->decide('Weline_Legacy', 'composer', $modules);

        self::assertNotNull($shadowed);
    }
}
