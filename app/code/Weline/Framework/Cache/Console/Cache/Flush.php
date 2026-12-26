<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Cache\Console\Cache;

use Weline\Framework\Console\CommandInterface;

use Weline\Framework\Cache\Scanner;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;

class Flush implements \Weline\Framework\Console\CommandInterface
{
    /**
     * @var Scanner
     */
    private Scanner $scanner;

    /**
     * @var Printing
     */
    private Printing $printing;

    public function __construct(
        Scanner  $scanner,
        Printing $printing
    )
    {
        $this->scanner  = $scanner;
        $this->printing = $printing;
    }

    /**
     * @inheritDoc
     */
    public function execute(array $args = [], array $data = [])
    {
        $cleanedCount = 0;
        $totalSize = 0;
        $errors = [];

        // 获取缓存目录
        $cacheDir = VAR_DIR . 'cache';
        
        if (!is_dir($cacheDir)) {
            $this->printing->errorIcon(__('缓存目录不存在: %{1}', [$cacheDir]));
            return;
        }

        // 收集所有需要清理的目录
        $allDirs = $this->getAllCacheDirectories($cacheDir);
        $totalDirs = count($allDirs);
        
        if ($totalDirs === 0) {
            $this->printing->infoIcon(__('没有找到需要清理的缓存目录'));
            return;
        }

        // 显示进度条
        $this->printing->progressBar(0, $totalDirs, __('过期缓存清理中...'), 30);
        
        $currentIndex = 0;
        $globalDeadline = \microtime(true) + 180.0; // 整轮全局预算上限 180s，超时本轮收工
        foreach ($allDirs as $dirInfo) {
            if (\microtime(true) > $globalDeadline) {
                break;
            }
            $currentIndex++;
            $dirPath = $dirInfo['path'];
            $dirName = $dirInfo['name'];
            
            // 更新进度条
            $this->printing->progressBar($currentIndex, $totalDirs, __('过期缓存清理中...'), 30);
            
            if (!is_dir($dirPath)) {
                continue;
            }

            try {
                $result = $this->cleanupExpiredCache($dirPath, 20.0, $dirName);
                $cleanedCount += $result['count'];
                $totalSize += $result['size'];
            } catch (\Exception $e) {
                $errors[] = __('清理 %{1} 缓存失败: %{2}', [$dirName, $e->getMessage()]);
            }
        }

        // 输出结果
        if ($cleanedCount > 0) {
            $sizeFormatted = $this->formatBytes($totalSize);
            $this->printing->successIcon(__('过期缓存清理完成！'));
            $this->printing->coloredText(__('   📁 清理文件: %{1} 个', [$cleanedCount]), $this->printing::NOTE);
            $this->printing->coloredText(__('   🗂️  释放空间: %{1}', [$sizeFormatted]), $this->printing::NOTE);
            $this->printing->coloredText(__('   📊 处理目录: %{1} 个', [$totalDirs]), $this->printing::NOTE);
        } else {
            $this->printing->infoIcon(__('没有发现过期的缓存文件'));
        }
        
        if (!empty($errors)) {
            $this->printing->separator('─', 50, $this->printing::WARNING);
            $this->printing->warningIcon(__('清理过程中出现 %{1} 个错误:', [count($errors)]));
            foreach ($errors as $error) {
                $this->printing->coloredText("   • {$error}", $this->printing::ERROR);
            }
        }
    }
    
    /**
     * 获取所有缓存目录
     * 
     * @param string $cacheDir 缓存根目录
     * @return array 目录信息数组
     */
    private function getAllCacheDirectories(string $cacheDir): array
    {
        $dirs = [];

        // 动态枚举 var/cache 第一层目录：缓存池名由 CacheManager 预定义/模块注册，
        // 硬编码清单会漏掉新增池（曾导致 weline_theme_*/eav 等真实池长期不清理）。
        foreach ((array)\glob($cacheDir . \DIRECTORY_SEPARATOR . '*', \GLOB_ONLYDIR) as $dirPath) {
            if (!\is_string($dirPath) || !\is_dir($dirPath)) {
                continue;
            }
            $dirName = \basename($dirPath);
            // 排除 core:update 常驻 git 缓存仓等非缓存池目录：
            // 全树扫 git 工作区既极慢（数万源码文件），又会把 mtime>24h 的源码按非信封文件误删，
            // 造成后续 core:update 报「补缺：同步本地缺失的核心文件」。
            if ($dirName === 'core-update' || \file_exists($dirPath . \DIRECTORY_SEPARATOR . '.git')) {
                continue;
            }
            $dirs[] = ['name' => $dirName, 'path' => $dirPath];
        }

        return $dirs;
    }

    /**
     * 清理过期缓存
     * 
     * @param string $cacheDir 缓存目录路径
     * @return array 返回清理结果 ['count' => 文件数量, 'size' => 文件大小]
     */
    private function cleanupExpiredCache(string $cacheDir, float $maxSeconds = 20.0, string $poolName = ''): array
    {
        $cleanedCount = 0;
        $totalSize = 0;
        $now = time();
        // router 池承载 FPC 全页 HTML（permanent/expires=0，键随爬虫参数/多语言组合膨胀）。
        // 只按 mtime 判冷条目：超过 router_max_age（默认 12h，兼顾详情页长 TTL 保温与控容）未重写的条目按缓存淘汰删除，
        // 下次访问正常回源。仍零文件内容读取，单池时间预算封顶；起始分片按小时轮转，避免预算截断只清前几个分片。
        $maxAgeSeconds = 86400;
        if ($poolName === 'router') {
            $configuredAge = \Weline\Framework\App\Env::get('cache.gc.router_max_age_seconds', 12 * 3600);
            $maxAgeSeconds = \is_numeric($configuredAge) && (int) $configuredAge >= 600 ? (int) $configuredAge : 12 * 3600;
        }
        $cutoff = $now - $maxAgeSeconds;
        $deadline = \microtime(true) + $maxSeconds;
        $maxDepth = 4;

        if (!\is_dir($cacheDir)) {
            return ['count' => 0, 'size' => 0];
        }

        $root = \rtrim($cacheDir, '/\\');
        $topEntries = @\scandir($root, \SCANDIR_SORT_NONE);
        if (!\is_array($topEntries)) {
            return ['count' => 0, 'size' => 0];
        }
        $topNames = [];
        foreach ($topEntries as $name) {
            if ($name !== '.' && $name !== '..') {
                $topNames[] = $name;
            }
        }
        if ($topNames !== []) {
            $shift = (int) (\floor($now / 3600) % \count($topNames));
            $topNames = \array_merge(\array_slice($topNames, $shift), \array_slice($topNames, 0, $shift));
        }

        foreach ($topNames as $topName) {
            if (\microtime(true) > $deadline) {
                break;
            }
            $topPath = $root . \DIRECTORY_SEPARATOR . $topName;
            $topStat = @\lstat($topPath);
            if (!\is_array($topStat)) {
                continue;
            }
            $topType = (int)$topStat['mode'] & 0170000;
            if ($topType === 0100000) {
                if ((int)$topStat['mtime'] < $cutoff && @\unlink($topPath)) {
                    $cleanedCount++;
                    $totalSize += (int)$topStat['size'];
                }
                continue;
            }
            if ($topType !== 0040000) {
                continue;
            }

            $stack = [[$topPath, 1]];
            while ($stack !== []) {
                if (\microtime(true) > $deadline) {
                    break 2;
                }
                [$dir, $depth] = \array_pop($stack);
                $entries = @\scandir($dir, \SCANDIR_SORT_NONE);
                if (!\is_array($entries)) {
                    continue;
                }
                foreach ($entries as $name) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    $path = $dir . \DIRECTORY_SEPARATOR . $name;
                    $stat = @\lstat($path);
                    if (!\is_array($stat)) {
                        continue;
                    }
                    $type = (int)$stat['mode'] & 0170000;
                    if ($type === 0100000) {
                        if ((int)$stat['mtime'] < $cutoff && @\unlink($path)) {
                            $cleanedCount++;
                            $totalSize += (int)$stat['size'];
                        }
                    } elseif ($type === 0040000 && $depth < $maxDepth) {
                        $stack[] = [$path, $depth + 1];
                    }
                }
                if (\count($stack) > 2000) {
                    $stack = \array_slice($stack, 0, 2000);
                }
            }
        }

        return ['count' => $cleanedCount, 'size' => $totalSize];
    }
    
    /**
     * 格式化字节大小
     * 
     * @param int $bytes 字节数
     * @return string 格式化后的大小
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        
        $bytes /= pow(1024, $pow);
        
        return round($bytes, 2) . ' ' . $units[$pow];
    }

    /**
     * @inheritDoc
     */
    public function tip(): string
    {
        return __('缓存刷新。清理掉过期的缓存文件。');
    }

    public function help(): array|string
    {
        // 基于tip的默认help实现
        return \Weline\Framework\Console\CommandHelper::formatHelp(
            '',
            $this->tip(),
            [
                '-h, --help' => '显示帮助信息',
            ],
            [],
            []
        );
    }
}
