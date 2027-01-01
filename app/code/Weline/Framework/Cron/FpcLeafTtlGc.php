<?php

declare(strict_types=1);

namespace Weline\Framework\Cron;

use Weline\Framework\App\Env;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Cron\CronTaskHostLoadExemptInterface;

/**
 * 整页缓存「过期叶」清理（按 URL 流式世代切换的时间闸）。
 *
 * 为什么需要它：Nginx 直出 `generated/html/live/{host}/pg/{token}/…/index.html.br`
 * 只判文件存在，不看内容 TTL。叶不消失，用户就永远看到同一份 HTML——
 * 「TTL 到期自动重新生成」在边缘层无法触发。本任务删掉过期叶 → Nginx miss →
 * 源站渲染 → 落新叶（sidecar v3 带新 TTL）。抖动与单轮上限见
 * {@see FpcHtmlDiskStore::evictExpiredLeaves()}。
 */
class FpcLeafTtlGc implements CronTaskInterface, CronTaskHostLoadExemptInterface
{
    public function name(): string
    {
        return __('整页缓存过期叶清理');
    }

    public function execute_name(): string
    {
        return 'fpc_leaf_ttl_gc';
    }

    public function tip(): string
    {
        $tip = __('删除 live 世代里内容 TTL 已过的整页缓存叶，让源站在下一次访问时重新渲染。') . PHP_EOL;
        $tip .= __('执行频率：每 5 分钟一次，单轮最多放走 %{1} 个叶。', $this->maxLeaves()) . PHP_EOL;
        $tip .= __('单叶 TTL 由发布时的 @Extra fpc 策略决定；sidecar 未写 TTL 的叶（预热导入/v2 旧叶）不驱逐，'
            . '除非显式配置 wls.performance.fpc_leaf_ttl_fallback_seconds。');

        return $tip;
    }

    public function cron_time(): string
    {
        return '*/5 * * * *';
    }

    public function execute(): string
    {
        if (!(bool)Env::get('wls.performance.fpc_leaf_ttl_gc', true)) {
            return __('整页缓存过期叶清理已关闭（wls.performance.fpc_leaf_ttl_gc=false）。');
        }
        // 负载闸：驱逐过期叶会把该 URL 赶回源站渲染。机器已经过载时渲染拿不到准入槽
        //（实测生产 load 20+ 时 /about 被驱逐后直接 503），此时宁可不驱逐——叶留在盘上
        // 只是「旧一点」，比让用户吃 503 好。下一轮负载回落继续。
        $gate = $this->loadGate();
        if (!$gate['ok']) {
            return __('整页缓存过期叶清理按负载跳过。')
                . ' ' . __('load=%{1} cores=%{2} 阈值=%{3}/核', $gate['load'], $gate['cores'], $gate['max']);
        }
        $stats = FpcHtmlDiskStore::evictExpiredLeaves($this->fallbackTtl(), $this->maxLeaves());
        $msg = __('整页缓存过期叶清理完成。');
        $msg .= ' ' . __('扫描: %{1}', $stats['scanned']);
        $msg .= '，' . __('删除: %{1}', $stats['evicted']);
        $msg .= '，' . __('保留: %{1}', $stats['kept']);

        return $msg;
    }

    /**
     * 单核负载闸（<=0 关闭闸门）。
     *
     * @return array{ok:bool,load:float,cores:int,max:float}
     */
    private function loadGate(): array
    {
        $max = (float)Env::get('wls.performance.fpc_leaf_ttl_gc_max_load_per_core', 4.0);
        $load = (float)(\sys_getloadavg()[0] ?? 0.0);
        $cores = $this->cpuCores();
        if ($max <= 0 || $cores <= 0) {
            return ['ok' => true, 'load' => $load, 'cores' => $cores, 'max' => $max];
        }

        return [
            'ok' => ($load / $cores) <= $max,
            'load' => $load,
            'cores' => $cores,
            'max' => $max,
        ];
    }

    private function cpuCores(): int
    {
        static $cores = null;
        if (\is_int($cores)) {
            return $cores;
        }
        $cores = 0;
        $cpuinfo = @\file('/proc/cpuinfo', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (\is_array($cpuinfo)) {
            foreach ($cpuinfo as $line) {
                if (\str_starts_with($line, 'processor')) {
                    $cores++;
                }
            }
        }

        return $cores;
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 5;
    }

    /**
     * 主机高负载 shed 豁免：只做 stat + unlink，不做渲染；被 shed 会让过期叶无限滞留。
     */
    public function isHostLoadExempt(): bool
    {
        return true;
    }

    /**
     * sidecar 没写 TTL 的叶用多长兜底。
     *
     * 默认 0=不兜底：预热导入的叶与 v2 旧叶没有策略 TTL，硬给一个值会在到期时
     * 把它们从边缘删掉，而共享 L2 仍认为内容新鲜——结果 URL 永远打到 PHP 却不回写叶。
     * 只驱逐「自己声明了 TTL 的叶」，时间闸才与读侧闸同源。
     */
    private function fallbackTtl(): int
    {
        return \max(0, (int)Env::get('wls.performance.fpc_leaf_ttl_fallback_seconds', 0));
    }

    private function maxLeaves(): int
    {
        return \max(1, (int)Env::get('wls.performance.fpc_leaf_ttl_gc_max_leaves', 500));
    }
}
