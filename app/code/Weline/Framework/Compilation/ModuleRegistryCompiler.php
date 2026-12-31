<?php

declare(strict_types=1);

namespace Weline\Framework\Compilation;

use Weline\Framework\Architecture\Module\ModuleGraphValidator;
use Weline\Framework\Module\Manifest\ModuleManifest;
use Weline\Framework\Module\Manifest\ModuleManifestReader;

final class ModuleRegistryCompiler
{
    public const FORMAT_VERSION = 1;
    private readonly ModuleManifestReader $manifestReader;
    private readonly ModuleGraphValidator $graphValidator;
    private readonly CompiledPhpArrayWriter $writer;

    public function __construct(
        ?ModuleManifestReader $manifestReader = null,
        ?ModuleGraphValidator $graphValidator = null,
        ?CompiledPhpArrayWriter $writer = null,
    ) {
        $this->manifestReader = $manifestReader ?? new ModuleManifestReader();
        $this->graphValidator = $graphValidator ?? new ModuleGraphValidator();
        $this->writer = $writer ?? new CompiledPhpArrayWriter();
    }

    /**
     * @return array{format: int, modules: array<string, array<string, mixed>>, order: list<string>}
     */
    public function compile(string $modulesRoot, string $target): array
    {
        // 业务命名空间（app/code/Aiweline 等）模块的 provides 与 Weline 内核同表编译，
        // 系统更新后模块公开路由（theme.public_route.*）才会生成。
        $manifests = $this->manifestReader->readAll($modulesRoot, false, true);
        $errors = array_merge(
            $this->graphValidator->validate($manifests),
            $this->validateProviderImplementations($manifests),
        );
        if ($errors !== []) {
            throw new \RuntimeException("Module registry compilation failed:\n- " . implode("\n- ", $errors));
        }

        $modules = [];
        foreach ($manifests as $name => $manifest) {
            $modules[$name] = $manifest->toArray() + [
                'path' => $manifest->path,
            ];
        }

        $registry = [
            'format' => self::FORMAT_VERSION,
            'modules' => $modules,
            'order' => $this->topologicalOrder($manifests),
        ];
        $this->writer->write($target, $registry);

        return $registry;
    }

    /**
     * @param array<string, ModuleManifest> $manifests
     * @return list<string>
     */
    private function validateProviderImplementations(array $manifests): array
    {
        $errors = [];
        foreach ($manifests as $moduleName => $manifest) {
            foreach ($manifest->provides as $contract => $implementation) {
                // 可选集成：contract 归属的模块未安装时，其接口不存在，跳过校验
                // （桌面 APP / 精简模块集场景；全集安装时行为不变）
                $contractModule = $this->contractOwnerModule($contract, array_keys($manifests));
                if ($contractModule !== null && $contractModule !== $moduleName && !isset($manifests[$contractModule])) {
                    continue;
                }
                try {
                    if (!class_exists($implementation)) {
                        $errors[] = sprintf(
                            '%s provider %s => %s is not loadable.',
                            $moduleName,
                            $contract,
                            $implementation,
                        );
                        continue;
                    }

                    if (!(new \ReflectionClass($implementation))->isInstantiable()) {
                        $errors[] = sprintf(
                            '%s provider %s => %s is not instantiable.',
                            $moduleName,
                            $contract,
                            $implementation,
                        );
                    }
                } catch (\Throwable $exception) {
                    $errors[] = sprintf(
                        '%s provider %s => %s cannot be loaded: %s',
                        $moduleName,
                        $contract,
                        $implementation,
                        $exception->getMessage(),
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * 推断 contract 类名归属的模块名（Weline\\Cart\\Api\\X → Weline_Cart）。
     * 仅对 Weline\\ 命名空间生效；无法判定时返回 null（保持严格校验）。
     *
     * @param list<string> $moduleNames
     */
    private function contractOwnerModule(string $contract, array $moduleNames): ?string
    {
        if (!str_starts_with($contract, 'Weline\\')) {
            return null;
        }
        $parts = explode('\\', substr($contract, 7));
        // 自长到短尝试 Weline_A_B_C 组合（最多取前 3 段）
        for ($n = min(3, count($parts)); $n >= 1; $n--) {
            $candidate = 'Weline_' . implode('_', array_slice($parts, 0, $n));
            if (in_array($candidate, $moduleNames, true)) {
                return $candidate;
            }
        }
        // 都不在册：返回最可能的归属（第一段），由调用方判断是否缺席
        return 'Weline_' . $parts[0];
    }

    /**
     * @param array<string, ModuleManifest> $manifests
     * @return list<string>
     */
    private function topologicalOrder(array $manifests): array
    {
        $visited = [];
        $order = [];
        $visit = function (string $module) use (&$visit, &$visited, &$order, $manifests): void {
            if (isset($visited[$module])) {
                return;
            }
            $visited[$module] = true;
            foreach (array_keys($manifests[$module]->requires) as $dependency) {
                if (isset($manifests[$dependency])) {
                    $visit($dependency);
                }
            }
            $order[] = $module;
        };
        foreach (array_keys($manifests) as $module) {
            $visit($module);
        }

        return $order;
    }
}
