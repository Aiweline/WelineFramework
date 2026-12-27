<?php

declare(strict_types=1);

namespace Weline\Framework\Console\Console\Framework;

use Weline\Framework\Compilation\FrameworkCompiler;
use Weline\Framework\Compilation\GenerationRepairService;
use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandHelper;
use Weline\Framework\Output\Cli\Printing;

final class Compile extends CommandAbstract
{
    public function __construct(
        private readonly Printing $printing,
        private readonly FrameworkCompiler $compiler,
    ) {
    }

    public function execute(array $args = [], array $data = []): void
    {
        $output = BP . 'generated' . DS . 'framework';

        if (\in_array('--ensure', $GLOBALS['argv'] ?? [], true)) {
            $result = (new GenerationRepairService())->ensure(
                BP . 'app' . DS . 'code' . DS . 'Weline',
                $output,
            );
            $reason = (string)($result['reason'] ?? '');
            if ($reason === 'valid') {
                $this->printing->success(__('编译产物已是最新，无需重建。'));
                return;
            }
            if ($reason === 'repaired') {
                $this->printing->success(__('编译产物已失效，已重建并通过校验。'));
                return;
            }
            // 单飞合并/冷却跳过是健康收敛态（非错误）：exit 0，调用方不得因此重试加力。
            if ($reason === 'in_progress') {
                $this->printing->note(__('已有框架编译正在执行，本次 --ensure 已按单飞合并跳过。'));
                return;
            }
            if ($reason === 'cooldown') {
                $this->printing->note(__('框架编译处于冷却/退避窗口内，本次 --ensure 已跳过。'));
                return;
            }
            $this->printing->error(__('编译产物自愈失败：') . (string)($result['error'] ?? $reason));
            exit(1);
        }

        $result = $this->compiler->compile(BP . 'app' . DS . 'code' . DS . 'Weline', $output);

        // 编译期导航 manifest 随编译产物整体重建（模块/事件表变化即分辨率变化）。
        \Weline\Framework\View\ViewPathManifest::clearAll();

        $this->warnPendingModuleUpgrades();
        $this->warnStaleExtendsRegistry();

        $this->printing->success(__(
            '框架编译完成：%{1} 个模块，%{2} 个 QueryProvider，%{3} 个延迟 Provider。',
            [
                count($result['modules']['modules'] ?? []),
                count($result['query_providers']['providers'] ?? []),
                count($result['query_providers']['deferred'] ?? []),
            ],
        ));
    }

    /**
     * BUG-156（2026-11-30）：部署链版本待升级检测。
     *
     * BUG-155 的漂移告警在 setup:upgrade 内——但跳过 setup:upgrade 的部署链
     * （compile+reload 是文档化标准动作）永远看不到告警：告警在错误操作被跳过的
     * 地方等于没有。此处做轻量检测：etc/module.php 清单版本（升级触发权威源）
     * vs app/etc/modules.php 注册表版本，漂移即点名「请跑 setup:upgrade」。
     * 成本两个 php array include + 逐模块小文件 include（百模块毫秒级），
     * 不解析 register.php（token 级成本归 setup:upgrade 的 BUG-155 告警管）。
     * 注意：--ensure 自愈路径是热路径快速通道，不做此检测。
     */
    private function warnPendingModuleUpgrades(): void
    {
        $registryFile = BP . 'app' . DS . 'etc' . DS . 'modules.php';
        if (!is_file($registryFile)) {
            return;
        }
        try {
            $registry = (array)(include $registryFile);
        } catch (\Throwable) {
            return;
        }
        if ($registry === []) {
            return;
        }

        $pending = [];
        $reader = new \Weline\Framework\Module\Manifest\ModuleManifestReader();
        foreach ($registry as $moduleName => $module) {
            if (!is_array($module)) {
                continue;
            }
            $basePath = rtrim((string)($module['base_path'] ?? ''), '/\\');
            if ($basePath === '' || !is_file($basePath . DS . 'etc' . DS . 'module.php')) {
                continue;
            }
            try {
                $manifestVersion = (string)$reader->read($basePath)->version;
            } catch (\Throwable) {
                continue;
            }
            $registryVersion = (string)($module['version'] ?? '');
            if ($manifestVersion === '' || $registryVersion === '') {
                continue;
            }
            if (version_compare($manifestVersion, $registryVersion, '!=')) {
                $pending[] = sprintf('%s(注册表=%s 清单=%s)', (string)$moduleName, $registryVersion, $manifestVersion);
            }
        }

        if ($pending === []) {
            return;
        }
        $this->printing->warning(__(
            '以下模块清单版本与注册表不一致——升级脚本尚未执行，请运行：php bin/w setup:upgrade（%{1}）',
            [implode('、', $pending)]
        ));
    }

    /**
     * BUG-178（2026-12-01）：extends 注册表过期检测。
     *
     * generated/extends.php 不由本命令重建（架构分层：它属 setup:upgrade/
     * extends:rebuild 的产物），但 runtime 把它当编译产物信任消费——
     * compile+reload 全链绿灯而注册表静默落后磁盘，新增 extends 文件
     * 对扫描器（ai:adapter:scan 等）不可见，实测存活 4 小时才发现。
     * 此处做轻量过期检测：extends 目录最新文件 mtime 晚于注册表即点名
     * 「请跑 extends:rebuild」。成本一轮 extends 树下 php 文件 mtime 扫描
     * （百模块毫秒级），与 BUG-156 告警同构成对。
     */
    private function warnStaleExtendsRegistry(): void
    {
        $registryFile = BP . 'generated' . DS . 'extends.php';
        $registryMtime = is_file($registryFile) ? (int)filemtime($registryFile) : 0;
        $codeRoot = BP . 'app' . DS . 'code' . DS . 'Weline';
        if (!is_dir($codeRoot)) {
            return;
        }

        $stalestFile = '';
        $stalestMtime = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($codeRoot, \FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $file): bool {
                        $path = str_replace('\\', '/', $file->getPathname());
                        if (!str_contains($path, '/extends/')) {
                            return $file->isDir();
                        }
                        return $file->isDir() || str_ends_with($file->getFilename(), '.php');
                    }
                )
            );
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                if (!str_contains($path, '/extends/')) {
                    continue;
                }
                $mtime = (int)$file->getMTime();
                if ($mtime > $stalestMtime) {
                    $stalestMtime = $mtime;
                    $stalestFile = substr($path, strlen(rtrim(BP, '/\\')));
                }
            }
        } catch (\Throwable) {
            return;
        }

        if ($stalestMtime <= $registryMtime) {
            return;
        }
        $this->printing->warning(__(
            '扩展注册表落后于磁盘源（%{1} 晚于 generated/extends.php）——新增 extends 对扫描器不可见，请运行：php bin/w extends:rebuild',
            [$stalestFile]
        ));
    }

    public function tip(): string
    {
        return __('编译模块依赖图和 QueryProvider 运行时索引');
    }

    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            'framework:compile',
            $this->tip(),
            ['-h, --help' => __('显示帮助信息')],
            [],
            [__('编译运行时索引') => 'php bin/w framework:compile'],
        );
    }
}
