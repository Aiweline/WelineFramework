<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Console\Console\Resource;

use Weline\Framework\Cache\Console\Cache\Clear;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandHelper;
use Weline\Framework\Http\Fpc\FpcStaticDiskStore;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Resource\CompilerInterface;

/**
 * 静态资源编译命令
 * 
 * 编译所有模块的静态资源，包括：
 * - weline.modules.js：合并所有模块的模块配置文件
 * - less：编译 Less 样式文件
 * - 其他自定义资源类型
 */
class Compile extends CommandAbstract
{
    private Printing $printing;

    public function __construct(
        Printing $printing,
        private readonly ServiceProviderRegistry $providerRegistry,
    ) {
        $this->printing = $printing;
    }

    /**
     * @inheritDoc
     */
    public function execute(array $args = [], array $data = []): int
    {
        $source_types = [];
        
        // 移除命令名（第一个参数）
        array_shift($args);
        
        // 提取资源类型参数
        $valid_types = array_keys($this->getTypes());
        foreach ($args as $key => $arg) {
            // 跳过非数字键（如 'command', 'h', 'help' 等）
            if (!is_numeric($key)) {
                continue;
            }
            // 检查是否是有效的资源类型
            if (in_array($arg, $valid_types)) {
                $source_types[] = $arg;
            } else {
                $this->printing->error(__('不存在的编译资源类型：%{1}，支持的资源类型：%{2}', [$arg, $this->getTypes(true)]));
                return 1;
            }
        }
        
        $this->printing->note(__('开始编译静态资源...'));

        // BUG-307（2026-12-03 R185）：编译前快照模块 statics——完成后差分定向失效
        // nginx FPC 静态镜像叶（write-once try_files 命中永不回源），否则重编译产物
        // 被旧叶 immutable 永生，浏览器/CDN 永远吃旧字节。
        $staticsBefore = $this->snapshotModuleStatics();

        try {
            if (empty($source_types)) {
                // 如果没有指定类型，编译所有类型
                foreach ($this->getTypes() as $key => $type) {
                    $this->printing->warning($key . ': ' . $type . __('编译中...'));
                    $this->compileResourceType($key);
                }
            } else {
                // 编译指定的类型
                foreach ($source_types as $source_type) {
                    $this->printing->warning($source_type . ': ' . ($this->getTypes()[$source_type] ?? '') . __('编译中...'));
                    $this->compileResourceType($source_type);
                }
            }
        } catch (\Throwable $exception) {
            $this->printing->error(__('静态资源编译失败：%{1}', [$exception->getMessage()]));
            return 1;
        }

        $this->printing->success(__('静态资源编译完成！'));

        $this->purgeChangedStaticMirrorLeaves($staticsBefore);

        // 清理缓存
        ObjectManager::getInstance(Clear::class)->execute();
        return 0;
    }

    /**
     * 快照 app/code 全模块 view/statics 文件指纹（mtime+size）。
     * 成本量级 ~数百文件 stat，相对编译本身可忽略。
     *
     * @return array<string,array{mtime:int,size:int}>
     */
    private function snapshotModuleStatics(): array
    {
        $snapshot = [];
        $base = BP . 'app' . DIRECTORY_SEPARATOR . 'code';
        if (!is_dir($base)) {
            return $snapshot;
        }
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                $path = str_replace('\\', '/', $file->getPathname());
                if (!str_contains($path, '/view/statics/')) {
                    continue;
                }
                if (!$file->isFile()) {
                    continue;
                }
                $snapshot[$path] = [
                    'mtime' => (int)$file->getMTime(),
                    'size' => (int)$file->getSize(),
                ];
            }
        } catch (\Throwable) {
            // 快照失败宁可不失效（保守：不阻断编译）
        }
        return $snapshot;
    }

    /**
     * BUG-307：差分快照 → 新增/变更/删除的静态文件逐个失效 nginx FPC 镜像叶。
     * 镜像是 cold-fill（purge 后下一命中回源重镜像），失效代价一轮冷填充，正确性优先。
     *
     * @param array<string,array{mtime:int,size:int}> $before
     */
    private function purgeChangedStaticMirrorLeaves(array $before): void
    {
        try {
            $after = $this->snapshotModuleStatics();
            $changed = [];
            foreach ($after as $path => $meta) {
                $prior = $before[$path] ?? null;
                if ($prior === null || $prior['mtime'] !== $meta['mtime'] || $prior['size'] !== $meta['size']) {
                    $changed[] = $path;
                }
            }
            foreach ($before as $path => $_meta) {
                if (!isset($after[$path])) {
                    // 已删除的文件磁盘上不存在，uriFromAppCodeAbsolute 的 is_file 会跳过——手工拼 URI
                    $uri = $this->uriFromAppCodePath($path);
                    if ($uri !== '') {
                        FpcStaticDiskStore::purgeUriOnAllHosts([$uri]);
                    }
                }
            }
            if ($changed !== []) {
                $uris = [];
                foreach ($changed as $path) {
                    $uri = FpcStaticDiskStore::uriFromAppCodeAbsolute($path);
                    if ($uri !== '') {
                        $uris[] = $uri;
                    }
                }
                if ($uris !== []) {
                    $purged = FpcStaticDiskStore::purgeUriOnAllHosts($uris);
                    if ($purged > 0) {
                        $this->printing->note(__('已失效 %{1} 个静态 FPC 镜像叶（变更 %{2} 个文件）', [$purged, count($uris)]));
                    }
                }
            }
        } catch (\Throwable) {
            // 失效失败不阻断编译结果
        }
    }

    /**
     * uriFromAppCodeAbsolute 的存在性无关变体（用于已删除文件的路径推导）。
     */
    private function uriFromAppCodePath(string $absolutePath): string
    {
        $path = str_replace('\\', '/', $absolutePath);
        $base = rtrim(str_replace('\\', '/', (string)BP), '/');
        $prefix = $base . '/app/code/';
        if (!str_starts_with($path, $prefix)) {
            return '';
        }
        $rel = substr($path, strlen($prefix));
        if ($rel === '' || str_contains($rel, '..')) {
            return '';
        }
        $segments = explode('/', $rel);
        $safe = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/^[A-Za-z0-9._~%-]+$/D', $segment) !== 1) {
                return '';
            }
            $safe[] = $segment;
        }
        if (count($safe) < 4) {
            return '';
        }
        return '/' . implode('/', $safe);
    }

    /**
     * 编译指定类型的资源
     * 
     * @param string $type 资源类型
     */
    private function compileResourceType(string $type): void
    {
        $capability = 'resource_compiler.' . $type;
        $compilerClass = $this->providerRegistry->implementationFor($capability);

        // 将键名转换为类名：welineModules -> WelineModules, less -> Less
        $displayType = preg_replace('/([a-z])([A-Z])/', '$1 $2', $type);
        $className = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $displayType)));

        if ($compilerClass === null) {
            $frameworkCompiler = "Weline\\Framework\\Resource\\Compiler\\{$className}";
            $compilerClass = class_exists($frameworkCompiler) ? $frameworkCompiler : null;
        }

        if ($compilerClass !== null && class_exists($compilerClass)) {
            /**@var CompilerInterface $compiler */
            $compiler = ObjectManager::getInstance($compilerClass);
            if (!$compiler instanceof CompilerInterface) {
                throw new \RuntimeException(__('%{1} 资源编译器必须实现 CompilerInterface', [$type]));
            }
            $compiler->compile();
            $this->printing->success(__('%{1} 编译完成', [$displayType]));
            return;
        }

        throw new \RuntimeException(__('未找到资源类型 %{1} 的编译器', [$type]));
    }

    /**
     * 获取支持的资源类型
     * 
     * @param bool $to_string 是否返回字符串格式（用逗号分隔）
     * @return array|string
     */
    public function getTypes(bool $to_string = false)
    {
        $data = [
            'welineModules' => __('编译 weline.modules.js 模块配置文件'),
            'less' => __('编译 Less 样式文件'),
        ];
        foreach ($this->providerRegistry->implementationsWithPrefix('resource_compiler.') as $capability => $_implementation) {
            $type = \substr($capability, \strlen('resource_compiler.'));
            if ($type !== '' && !isset($data[$type])) {
                $data[$type] = __('编译 %{1} 资源', [$type]);
            }
        }
        \ksort($data);
        
        if ($to_string) {
            return implode(', ', array_keys($data));
        }
        
        return $data;
    }

    /**
     * @inheritDoc
     */
    public function tip(): string
    {
        return __('编译静态资源（weline.modules.js、less 等）');
    }
    
    /**
     * 命令别名
     */
    public const ALIASES = ['static:compile', 's:compile', 'resource:compile', 'r:compile'];

    /**
     * @inheritDoc
     */
    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            'resource:compile',
            $this->tip(),
            [
                '-h, --help' => __('显示帮助信息'),
            ],
            [
                '[资源类型]' => __('可选，指定要编译的资源类型（welineModules、less）。如果不指定，将编译所有资源类型。'),
            ],
            [
                __('编译所有资源') => 'php bin/w resource:compile',
                __('只编译 weline.modules.js') => 'php bin/w resource:compile welineModules',
                __('只编译 less') => 'php bin/w resource:compile less',
                __('使用别名') => 'php bin/w static:compile welineModules',
            ]
        );
    }
}
