<?php
declare(strict_types=1);

namespace Weline\Server\Service;

use Weline\Framework\App\Env;

/**
 * opcache SHM 棘轮饱和检测（BUG-254）。
 *
 * 实证定罪（2026-12-10，PHP 8.4 CLI 实测）：opcache_reset() 在 CLI 持久 worker
 * 里只入队 schedule——restart 需等「无脚本在用」时刻，而持久 worker 主循环永远有
 * 栈帧在用，schedule 永不完成。wasted_memory 因此是终身棘轮：locale 袋发布原子
 * 换 inode（新块编译+旧块废弃），批次重写 40+ locale 即可把 256MB 段填死。
 * SHM 不计入 memory_get_usage()，堆水位退役闸全程无感；段满后 i18n 准入地板
 * （LocaleAreaDictionaryLoader::shmCanAdmit）合法拒载，全语种译文静默降级为源串
 * ——mro-demo/grocery/airsolar en_US 全站裸中文即此标本。
 *
 * 唯一回收通道 = worker 换代（proc_open 子进程各自持有独立 SHM 段，见
 * LongRunningPhpRuntime）。本 guard 在主循环内存 tick 供压信号：free 跌破预留
 * 地板且 wasted 越过棘轮地板时判死——free 低但 wasted 低说明段内都是活脚本
 * （换代必再填满，转动无意义且白付编译成本），必须两者同时成立才触发。
 *
 * 环境变量（均可调）：
 *   wls.shm_guard.enabled          0 关停（默认开）
 *   wls.shm_guard.free_floor_bytes   free 地板，默认 16MiB
 *   wls.shm_guard.wasted_floor_bytes wasted 地板，默认 48MiB
 */
final class WorkerOpcacheShmGuard
{
    private const FREE_FLOOR_BYTES = 16 * 1024 * 1024;
    private const WASTED_FLOOR_BYTES = 48 * 1024 * 1024;

    /**
     * 探针结果缓存秒数：主循环 tick 本身按 interval 走，同一 tick 内多处调用
     * （评估+日志）不得重复付 opcache_get_status 成本；跨 tick 必须新鲜。
     */
    private const PROBE_CACHE_SEC = 4.0;

    /** @var array{free:int,used:int,wasted:int,available:bool}|null */
    private static ?array $probeCache = null;
    private static float $probeCachedAt = 0.0;

    /**
     * @return array{pressure:bool,free:int,used:int,wasted:int,available:bool}
     *   available=false 表示无 opcache 或读不到状态——该环境此 guard 无意义。
     */
    public static function evaluate(): array
    {
        $probe = self::probe();
        if (!$probe['available']) {
            return ['pressure' => false, 'free' => 0, 'used' => 0, 'wasted' => 0, 'available' => false];
        }
        if (!self::enabled()) {
            return ['pressure' => false] + $probe;
        }
        $pressure = $probe['free'] < self::freeFloorBytes()
            && $probe['wasted'] >= self::wastedFloorBytes();

        return ['pressure' => $pressure] + $probe;
    }

    public static function enabled(): bool
    {
        try {
            $raw = Env::get('wls.shm_guard.enabled', '1');
            if (\is_string($raw)) {
                return !\in_array(\strtolower(\trim($raw)), ['0', 'false', 'off', 'no'], true);
            }

            return (bool)$raw;
        } catch (\Throwable) {
            return true;
        }
    }

    public static function freeFloorBytes(): int
    {
        try {
            $configured = Env::get('wls.shm_guard.free_floor_bytes', self::FREE_FLOOR_BYTES);
            if (\is_numeric($configured) && (int)$configured >= 0) {
                return (int)$configured;
            }
        } catch (\Throwable) {
        }

        return self::FREE_FLOOR_BYTES;
    }

    public static function wastedFloorBytes(): int
    {
        try {
            $configured = Env::get('wls.shm_guard.wasted_floor_bytes', self::WASTED_FLOOR_BYTES);
            if (\is_numeric($configured) && (int)$configured >= 0) {
                return (int)$configured;
            }
        } catch (\Throwable) {
        }

        return self::WASTED_FLOOR_BYTES;
    }

    /**
     * @return array{free:int,used:int,wasted:int,available:bool}
     */
    private static function probe(): array
    {
        $now = \hrtime(true) / 1_000_000_000;
        if (self::$probeCache !== null && ($now - self::$probeCachedAt) < self::PROBE_CACHE_SEC) {
            return self::$probeCache;
        }
        $result = ['free' => 0, 'used' => 0, 'wasted' => 0, 'available' => false];
        if (\function_exists('opcache_get_status')) {
            $status = @\opcache_get_status(false);
            if (\is_array($status) && \is_array($status['memory_usage'] ?? null)) {
                $usage = $status['memory_usage'];
                $result = [
                    'free' => (int)($usage['free_memory'] ?? 0),
                    'used' => (int)($usage['used_memory'] ?? 0),
                    'wasted' => (int)($usage['wasted_memory'] ?? 0),
                    'available' => true,
                ];
            }
        }
        self::$probeCache = $result;
        self::$probeCachedAt = $now;

        return $result;
    }
}
