<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\ModuleRegistry;

/**
 * P11 第八批：ModuleRegistry 只负责模块元数据；路径由构造参数传入。
 */
final class ModuleRegistryTest extends TestCase
{
    private array $files = [];
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @\unlink($file);
        }
        foreach (\array_reverse($this->dirs) as $dir) {
            @\rmdir($dir);
        }
    }

    public function testModulesKeepFrameworkFirstAndDriveActiveLookups(): void
    {
        $file = $this->modulesFile([
            'Other_Module' => ['name' => 'Other_Module', 'status' => false],
            'Weline_Framework' => ['name' => 'Weline_Framework', 'status' => true],
        ]);
        $registry = new ModuleRegistry($file, $this->tempFile());

        $modules = $registry->modules();
        self::assertSame('Weline_Framework', \array_key_first($modules));
        self::assertSame(['Weline_Framework' => $modules['Weline_Framework']], $registry->activeModules());
        self::assertSame($modules['Weline_Framework'], $registry->info('Weline_Framework'));
        self::assertTrue($registry->status('Weline_Framework'));
        self::assertFalse($registry->status('Other_Module'));
        self::assertSame([], $registry->byName('Missing_Module'));
    }

    public function testDependenciesLoadAndSave(): void
    {
        $dependencies = $this->tempFile("<?php return ['A' => ['B']];\n");
        $registry = new ModuleRegistry($this->tempFile(), $dependencies);
        self::assertSame(['A' => ['B']], $registry->dependencies());
        self::assertTrue($registry->saveDependencies(['C' => ['D']]));
        self::assertSame(['C' => ['D']], $registry->dependencies());
    }

    public function testResolveBasePathRebasesOnlyKnownModulePaths(): void
    {
        $existing = \rtrim(ModuleRegistry::resolveBasePath('', 'Weline/Framework'), \DIRECTORY_SEPARATOR);
        self::assertStringEndsWith('app' . \DIRECTORY_SEPARATOR . 'code' . \DIRECTORY_SEPARATOR . 'Weline' . \DIRECTORY_SEPARATOR . 'Framework', $existing);
        self::assertSame('', ModuleRegistry::resolveBasePath('', 'Weline/../etc'));
        $real = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'module-registry-' . \bin2hex(\random_bytes(5));
        \mkdir($real);
        $this->dirs[] = $real;
        self::assertSame($real . \DIRECTORY_SEPARATOR, ModuleRegistry::resolveBasePath($real, 'Weline/Framework'));
    }

    public function testModuleEnvReadsLocalEnvFile(): void
    {
        $base = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'module-env-' . \bin2hex(\random_bytes(5));
        \mkdir($base . '/etc', 0777, true);
        \file_put_contents($base . '/etc/env.php', "<?php return ['flag' => 'on'];\n");
        $this->dirs[] = $base . '/etc';
        $this->dirs[] = $base;
        $file = $this->modulesFile([
            'Fixture_Module' => ['name' => 'Fixture_Module', 'status' => true, 'base_path' => $base . '/'],
        ]);
        $registry = new ModuleRegistry($file, $this->tempFile());

        self::assertSame(['flag' => 'on'], $registry->moduleEnv('Fixture_Module'));
        self::assertSame('on', $registry->moduleEnv('Fixture_Module', 'flag'));
        self::assertNull($registry->moduleEnv('Missing_Module', 'flag'));
    }

    /** @param array<string, array<string, mixed>> $modules */
    private function modulesFile(array $modules): string
    {
        return $this->tempFile('<?php return ' . \var_export($modules, true) . ";\n");
    }

    private function tempFile(string $content = ''): string
    {
        $file = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'module-registry-' . \bin2hex(\random_bytes(6)) . '.php';
        if ($content === '') {
            \touch($file);
        } else {
            \file_put_contents($file, $content);
        }
        $this->files[] = $file;

        return $file;
    }
}
