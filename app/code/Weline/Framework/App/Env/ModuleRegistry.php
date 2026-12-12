<?php

declare(strict_types=1);

namespace Weline\Framework\App\Env;

use Weline\Framework\Compilation\CompiledPhpArrayWriter;
use Weline\Framework\Compilation\CompiledPhpRegistry;

/**
 * 模块元数据（模块列表/启用模块/依赖/模块 env）。
 *
 * 单一职责：只负责模块元数据；文件路径与框架模块名由构造参数传入，不反向引用 Env。
 * Env::getModuleList() 等方法保留为门面委托，调用方签名不变。
 */
final class ModuleRegistry
{
    private array $moduleList = [];

    private array $activeModules = [];

    private array $dependencies = [];

    private static array $moduleConfigs = [];

    public function __construct(
        private readonly string $modulesFile,
        private readonly string $dependenciesFile,
        private readonly string $frameworkModule = 'Weline_Framework',
    ) {
    }

    /** 清空派生缓存（Env::reload 时调用）。 */
    public function clear(): void
    {
        $this->moduleList = [];
        $this->activeModules = [];
        $this->dependencies = [];
        self::$moduleConfigs = [];
    }

    public function modules(bool $reget = false): array
    {
        if (!$reget && $this->moduleList) {
            return $this->moduleList;
        }
        if (!\is_file($this->modulesFile)) {
            return [];
        }

        // 检查文件是否可读
        if (!\is_readable($this->modulesFile)) {
            $error = \error_get_last();
            throw new \Weline\Framework\Exception\Core(
                __('模块列表文件不可读：%{1}，系统错误：%{2}', [
                    $this->modulesFile,
                    $error['message'] ?? 'Permission denied (errno=13)',
                ])
            );
        }
        try {
            $this->moduleList = (array)(CompiledPhpRegistry::load($this->modulesFile) ?? []);
            foreach ($this->moduleList as &$module) {
                if (!\is_array($module)) {
                    continue;
                }
                $module['base_path'] = self::resolveBasePath(
                    (string)($module['base_path'] ?? ''),
                    (string)($module['path'] ?? '')
                );
            }
            unset($module);
            $this->moduleList = $this->ensureFrameworkFirst($this->moduleList);
        } catch (\Throwable $e) {
            // 如果是权限错误，提供更友好的提示
            if (\strpos($e->getMessage(), 'Permission denied') !== false
                || \strpos($e->getMessage(), 'errno=13') !== false
            ) {
                throw new \Weline\Framework\Exception\Core(
                    __('读取模块列表失败：%{1}。请检查文件权限，并确认 Web 与 CLI 运行用户一致。', [
                        $this->modulesFile,
                    ])
                );
            }
            throw $e;
        }

        // 重载模块列表时一并清理依赖模块的缓存，避免新模块/卸载模块在 Env 侧仍为旧状态
        $this->activeModules = [];
        self::$moduleConfigs = [];

        return $this->moduleList;
    }

    /**
     * Rebase generated in-project module paths when metadata is consumed on a
     * different operating system or from a different project root.
     *
     * External module paths remain untouched unless the stable module path has
     * a real counterpart below the current BP/app/code directory.
     */
    public static function resolveBasePath(string $basePath, string $modulePath = ''): string
    {
        $basePath = \trim($basePath);
        $modulePath = \trim(\str_replace('\\', '/', $modulePath), '/');
        $normalizedBasePath = $basePath === ''
            ? ''
            : \rtrim(\str_replace(['/', '\\'], DS, $basePath), DS) . DS;

        if ($modulePath === ''
            || \str_contains($modulePath, "\0")
            || \preg_match('#(?:^|/)\.\.(?:/|$)#', $modulePath)
        ) {
            return $normalizedBasePath;
        }

        $candidate = \rtrim((string)BP, '/\\')
            . DS . 'app' . DS . 'code' . DS
            . \str_replace('/', DS, $modulePath) . DS;

        $isForeignPlatformPath = PHP_OS_FAMILY === 'Windows'
            ? (\str_starts_with($basePath, '/') && !\str_starts_with($basePath, '//'))
            : (\preg_match('#^[A-Za-z]:[\\\\/]#', $basePath) === 1
                || \str_starts_with($basePath, '\\\\'));

        if ($basePath !== '' && !$isForeignPlatformPath && \is_dir($basePath)) {
            return $normalizedBasePath;
        }

        return \is_dir($candidate) ? $candidate : $normalizedBasePath;
    }

    /**
     * 保证 Weline_Framework 在模块列表中始终排第一，便于先注册、先执行 Model/建表等。
     *
     * @param array<string, array> $list 模块列表 [ module_name => module_data ]
     * @return array<string, array>
     */
    private function ensureFrameworkFirst(array $list): array
    {
        if ($list === [] || !isset($list[$this->frameworkModule])) {
            return $list;
        }
        $framework = $list[$this->frameworkModule];
        unset($list[$this->frameworkModule]);

        return [$this->frameworkModule => $framework] + $list;
    }

    public function dependencies(bool $reget = false): array
    {
        if (!$reget && $this->dependencies) {
            return $this->dependencies;
        }
        if (!\is_file($this->dependenciesFile)) {
            $this->dependencies = [];

            return $this->dependencies;
        }
        $this->dependencies = (array)(CompiledPhpRegistry::load(
            $this->dependenciesFile
        ) ?? []);

        return $this->dependencies;
    }

    public function saveDependencies(array $dependencies): bool
    {
        (new CompiledPhpArrayWriter())->write(
            $this->dependenciesFile,
            $dependencies
        );
        $this->dependencies = $dependencies;

        return true;
    }

    public function activeModules(bool $reget = false): array
    {
        if (!$reget && $this->activeModules) {
            return $this->activeModules;
        }
        $modules = $this->modules($reget);
        $activeModules = [];
        foreach ($modules as $module) {
            if ($module['status']) {
                $activeModules[$module['name']] = $module;
            }
        }
        $this->activeModules = $activeModules;

        return $activeModules;
    }

    public function byName(string $name): array
    {
        $modules = $this->modules();

        return $modules[$name] ?? [];
    }

    public function status(string $module)
    {
        $module = $this->byName($module);

        return $module['status'] ?? false;
    }

    public function info(string $moduleName): mixed
    {
        if ($modules = $this->modules()) {
            if (isset($modules[$moduleName])) {
                return $modules[$moduleName];
            }
        }

        return null;
    }

    public function moduleEnv(string $module, string $name = ''): mixed
    {
        if (isset(self::$moduleConfigs[$module]) and $moduleEnv = self::$moduleConfigs[$module]) {
            if (empty($name)) {
                return $moduleEnv;
            }

            return $moduleEnv[$name] ?? null;
        }
        $moduleInfo = $this->info($module);
        if (!\is_array($moduleInfo)) {
            return empty($name) ? [] : null;
        }
        $moduleBasePath = $moduleInfo['base_path'] ?? null;
        $moduleName = $moduleInfo['name'] ?? $module;
        if (!\is_string($moduleBasePath) || '' === $moduleBasePath) {
            self::$moduleConfigs[$moduleName] = [];

            return empty($name) ? [] : null;
        }
        $localEnv = [];
        if (\is_file($moduleBasePath . 'etc' . DS . 'env.php')) {
            $localEnv = include $moduleBasePath . 'etc' . DS . 'env.php';
            if (!\is_array($localEnv)) {
                return [];
            }
        }
        self::$moduleConfigs[$moduleName] = $localEnv;
        if (empty($name)) {
            return $localEnv;
        }

        return $localEnv[$name] ?? null;
    }
}
