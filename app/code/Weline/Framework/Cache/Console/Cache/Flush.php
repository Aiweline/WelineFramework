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
        foreach ($allDirs as $dirInfo) {
            $currentIndex++;
            $dirPath = $dirInfo['path'];
            $dirName = $dirInfo['name'];
            
            // 更新进度条
            $this->printing->progressBar($currentIndex, $totalDirs, __('过期缓存清理中...'), 30);
            
            if (!is_dir($dirPath)) {
                continue;
            }

            try {
                $result = $this->cleanupExpiredCache($dirPath);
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
            $dirs[] = ['name' => \basename($dirPath), 'path' => $dirPath];
        }

        return $dirs;
    }

    /**
     * 清理过期缓存
     * 
     * @param string $cacheDir 缓存目录路径
     * @return array 返回清理结果 ['count' => 文件数量, 'size' => 文件大小]
     */
    private function cleanupExpiredCache(string $cacheDir): array
    {
        $cleanedCount = 0;
        $totalSize = 0;
        $now = time();

        if (!is_dir($cacheDir)) {
            return ['count' => 0, 'size' => 0];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($cacheDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            // FileAdapter 信封 carries its own TTL: prefer it over mtime so
            // permanent (expires=0) pools are never touched and short-TTL
            // pools are reclaimed exactly at expiry instead of a flat 24h.
            $expires = $this->readEnvelopeExpires($path);
            $stale = $expires !== null
                ? ($expires > 0 && $expires < $now)
                : ($now - $file->getMTime() > 86400);
            if (!$stale) {
                continue;
            }
            $fileSize = $file->getSize();
            if (unlink($path)) {
                $cleanedCount++;
                $totalSize += $fileSize;
            }
        }

        return ['count' => $cleanedCount, 'size' => $totalSize];
    }

    /**
     * Reads the `expires` field from a FileAdapter envelope
     * (`a:3:{s:7:"expires";i:<unix>;...}`). Returns null for foreign formats.
     */
    private function readEnvelopeExpires(string $path): ?int
    {
        $head = @\file_get_contents($path, false, null, 0, 128);
        if (!\is_string($head)) {
            return null;
        }
        if (\preg_match('/^a:3:\{s:7:"expires";i:(\d+);/', $head, $m) !== 1) {
            return null;
        }

        return (int)$m[1];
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
