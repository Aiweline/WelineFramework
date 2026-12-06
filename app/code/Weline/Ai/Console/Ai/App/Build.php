<?php
declare(strict_types=1);

namespace Weline\Ai\Console\Ai\App;

use Weline\Ai\Service\AppPackager;
use Weline\Framework\Console\CommandInterface;

/**
 * AI Agent 桌面 APP 打包命令
 *
 * 将框架 + AI 模块依赖闭包打包为 macOS / Windows / Linux 三端运行包，
 * 并生成 pub/downloads/agent-app/latest.json 更新清单。
 *
 * 用法：
 *   php bin/w ai:app:build                       # 三端全量打包
 *   php bin/w ai:app:build --os=mac              # 仅 macOS
 *   php bin/w ai:app:build --version=1.2.0 --out=/tmp/dist
 *   php bin/w ai:app:build --update-url=https://example.com/ai/frontend/download/latest.json
 *   php bin/w ai:app:build --php-mac=/path/to/php-runtime --php-download
 */
class Build implements CommandInterface
{
    private AppPackager $packager;

    public function __construct(AppPackager $packager)
    {
        $this->packager = $packager;
    }

    public function tip(): string
    {
        return __('ai:app:build 打包 AI Agent 桌面 APP（mac/win/linux）');
    }

    public function help(): array|string
    {
        return \Weline\Framework\Console\CommandHelper::formatHelp(
            'ai:app:build',
            $this->tip(),
            [
                '--os=mac|win|linux|all' => __('目标平台，默认 all'),
                '--version=x.y.z' => __('版本号，默认取 Weline_Ai 模块版本'),
                '--out=dir' => __('输出目录，默认 var/app_dist'),
                '--update-url=url' => __('更新清单绝对 URL，写入包内启动器'),
                '--port=18923' => __('桌面端默认服务端口'),
                '--php-mac=dir' => __('macOS PHP runtime 目录（含 bin/php）'),
                '--php-win=dir' => __('Windows PHP runtime 目录（含 php.exe）'),
                '--php-linux=dir' => __('Linux PHP runtime 目录'),
                '--php-download' => __('runtime 缺失时从 dl.static-php.dev 下载'),
                '--arch=aarch64|x86_64' => __('目标架构，默认 auto'),
                '--notes=text' => __('写入 latest.json 的更新说明'),
                '-h, --help' => __('显示帮助信息'),
            ],
            [
                'php bin/w ai:app:build' => __('三端全量打包'),
                'php bin/w ai:app:build --os=mac --php-download' => __('仅 macOS，自动下载 PHP runtime'),
            ],
            [
                __('产物输出到 var/app_dist/，更新清单同步到 pub/downloads/agent-app/latest.json'),
                __('桌面端数据库使用 SQLite（var/agent_app.sqlite），免外部 DB'),
            ]
        );
    }

    public function execute(array $args = [], array $data = [])
    {
        $opts = $this->parseArgs($args);
        $os = $opts['os'] ?? 'all';
        echo __('开始打包 AI Agent 桌面 APP …') . "\n";
        echo sprintf('  平台: %s | 版本: %s | 输出: %s', $os, $opts['version'] ?? __('自动'), $opts['out'] ?? 'var/app_dist') . "\n\n";

        try {
            $report = $this->packager->build($opts);
        } catch (\Throwable $e) {
            echo '✗ ' . __('打包失败') . '：' . $e->getMessage() . "\n";
            return 1;
        }

        foreach ($report['packages'] as $osName => $pkg) {
            echo sprintf("✓ %s → %s (%.1f MB)\n", strtoupper($osName), $pkg['name'], $pkg['size'] / 1048576);
        }
        foreach ($report['warnings'] as $w) {
            echo "  ⚠ {$w}\n";
        }
        echo "\n" . __('更新清单: ') . $report['out'] . '/latest.json' . "\n";
        echo __('前端下载目录: ') . 'pub/downloads/agent-app/' . "\n";
        return 0;
    }

    private function parseArgs(array $args): array
    {
        $opts = [];
        foreach ($args as $k => $v) {
            if (is_string($k) && str_starts_with($k, '--')) {
                $key = substr($k, 2);
            } elseif (is_int($k) && str_starts_with((string)$v, '--')) {
                $kv = explode('=', substr($v, 2), 2);
                $key = $kv[0];
                $v = $kv[1] ?? true;
            } else {
                continue;
            }
            $opts[str_replace('-', '_', $key)] = $v;
        }
        return $opts;
    }
}
