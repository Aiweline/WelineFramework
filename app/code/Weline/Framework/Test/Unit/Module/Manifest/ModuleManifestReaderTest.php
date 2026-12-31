<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Module\Manifest;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Module\Manifest\ModuleManifestReader;

final class ModuleManifestReaderTest extends TestCase
{
    private string $temporaryDirectory;

    protected function setUp(): void
    {
        $this->temporaryDirectory = sys_get_temp_dir() . '/weline-module-manifest-' . bin2hex(random_bytes(6));
        mkdir($this->temporaryDirectory . '/etc', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->temporaryDirectory);
    }

    public function testAuthoritativeManifestNormalizesDependencyShapes(): void
    {
        file_put_contents($this->temporaryDirectory . '/etc/module.php', <<<'PHP'
<?php
return [
    'name' => 'Weline_Example',
    'version' => '2.0.0',
    'requires' => ['Weline_Framework' => '^2.0', 'Weline_Api'],
    'optional' => ['Weline_Server' => '^2.0'],
    'provides' => ['example.runtime'],
];
PHP);

        $manifest = (new ModuleManifestReader())->read($this->temporaryDirectory);

        self::assertSame('Weline_Example', $manifest->name);
        self::assertSame('2.0.0', $manifest->version);
        self::assertSame([
            'Weline_Api' => '*',
            'Weline_Framework' => '^2.0',
        ], $manifest->requires);
        self::assertSame(['Weline_Server' => '^2.0'], $manifest->optional);
        self::assertTrue($manifest->authoritative);
    }

    public function testMissingManifestIsRejectedWithoutExplicitLegacyMode(): void
    {
        file_put_contents($this->temporaryDirectory . '/register.php', <<<'PHP'
<?php
Register::register(Register::MODULE, 'Weline_Legacy', __DIR__, '1.2.3', 'Legacy', ['Weline_Framework']);
PHP);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authoritative module manifest is missing');

        (new ModuleManifestReader())->read($this->temporaryDirectory);
    }

    public function testSiblingBusinessNamespaceModulesJoinCompiledRegistryOnlyWhenRequested(): void
    {
        $appCode = $this->temporaryDirectory . '/code';
        $welineModule = $appCode . '/Weline/Demo';
        $businessModule = $appCode . '/Aiweline/SiteModule';
        mkdir($welineModule . '/etc', 0777, true);
        mkdir($businessModule . '/etc', 0777, true);
        file_put_contents($welineModule . '/etc/module.php', <<<'PHP'
<?php
return [
    'name' => 'Weline_Demo',
    'version' => '1.0.0',
    'requires' => ['Weline_Framework' => '*'],
];
PHP);
        file_put_contents($businessModule . '/etc/module.php', <<<'PHP'
<?php
return [
    'name' => 'Aiweline_SiteModule',
    'version' => '1.0.0',
    'requires' => ['Weline_Framework' => '*'],
    'provides' => ['theme.public_route.site' => 'Aiweline\\SiteModule\\Controller\\Router'],
];
PHP);

        $legacyBusinessModule = $appCode . '/Aiweline/LegacyOnly';
        mkdir($legacyBusinessModule, 0777, true);
        file_put_contents($legacyBusinessModule . '/register.php', <<<'PHP'
<?php
Register::register(Register::MODULE, 'Aiweline_LegacyOnly', __DIR__, '1.0.0', 'Legacy only', ['Weline_Framework']);
PHP);

        $reader = new ModuleManifestReader();
        $coreOnly = $reader->readAll($appCode . '/Weline');
        self::assertArrayHasKey('Weline_Demo', $coreOnly);
        self::assertArrayNotHasKey('Aiweline_SiteModule', $coreOnly);

        $withBusiness = $reader->readAll($appCode . '/Weline', false, true);
        self::assertArrayHasKey('Weline_Demo', $withBusiness);
        self::assertArrayHasKey('Aiweline_SiteModule', $withBusiness);
        self::assertSame(
            ['theme.public_route.site' => 'Aiweline\\SiteModule\\Controller\\Router'],
            $withBusiness['Aiweline_SiteModule']->provides,
        );
        self::assertArrayNotHasKey('Aiweline_LegacyOnly', $withBusiness);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
