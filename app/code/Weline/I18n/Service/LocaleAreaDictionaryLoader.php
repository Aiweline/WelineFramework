<?php
declare(strict_types=1);

namespace Weline\I18n\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Http\Request;
use Weline\Framework\Runtime\RequestContext;

/**
 * 按请求区加载 shared ∪ area 两袋（互斥分区后的运行时合并）。
 */
final class LocaleAreaDictionaryLoader
{
    /**
     * Process-local bag fingerprint: path => "mtime:size:inode".
     *
     * WLS runs with opcache.validate_timestamps=0, so a compiled bag in SHM
     * never auto-revalidates; a regenerated bag would stay stale until restart.
     * The invalidation therefore has to be driven by an explicit change check
     * rather than unconditionally on every include.
     */
    private static array $bagFingerprints = [];

    /**
     * Upper bound for the fingerprint map (long-running Workers load one bag per
     * locale/area; 40 locales x 3 areas is well under this, the cap only guards
     * pathological locale churn).
     */
    private const BAG_FINGERPRINT_BUDGET = 512;

    /**
     * SHM 余量地板（BUG-252 立法）：opcache 无驱逐语义——袋脚本一旦编译进 SHM
     * 终身不占不出，locale 风暴可把整段填满。余量地板是给「框架/模板后续编译」
     * 预留的席位：只有 admit 后 free 仍不低于此地板才放行重编译，否则牺牲该冷
     * locale 的译文（__() 原样返回源串）保进程不死。env `i18n.bag_shm_reserve_bytes` 可调。
     */
    private const SHM_RESERVE_BYTES = 24 * 1024 * 1024;

    /**
     * 袋编译 SHM 成本估算系数（对文件体积）。实测 78 袋填 191.9MB ≈ 文件体积 ×1.1；
     * 取 1.5 留出键长/interned 未命中余量——高估只是提前拒载冷袋，方向安全。
     */
    private const SHM_COST_FACTOR = 1.5;

    /**
     * @return array<string, string>
     */
    public static function loadMerged(
        string $localeCode,
        ?string $requestArea = null,
    ): array {
        $localeCode = trim(str_replace('-', '_', $localeCode));
        if ($localeCode === '') {
            return [];
        }
        $area = DictionaryAreaPolicy::normalize(
            $requestArea ?? self::detectRequestArea()
        );
        if ($area === DictionaryAreaPolicy::AREA_SHARED) {
            $area = DictionaryAreaPolicy::AREA_FRONTEND;
        }

        $dir = Env::path_TRANSLATE_FILES_PATH;
        $sharedPath = $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, DictionaryAreaPolicy::AREA_SHARED);
        $areaPath = $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, $area);
        $sharedWords = self::includeBag($sharedPath);
        $areaWords = self::includeBag($areaPath);
        // 空袋短路：`$a + []` 也会全量复制左袋——空袋直接返回非空袋本体零拷贝。
        if ($sharedWords === []) {
            return $areaWords;
        }
        if ($areaWords === []) {
            return $sharedWords;
        }

        // 两袋按互斥分区设计不相交；+ 保留左袋优先（与旧行为一致）。
        // BUG-253：legacy union 整袋回退全退役——原子发布下 union 与 shared 恒共存
        // （回退数学不可达），且退役后 {locale}.php 不再生成，回退是死代码化石。
        return $sharedWords + $areaWords;
    }

    /**
     * 全区合并装载（BUG-253 union 退役后的语义继任者）：shared∪frontend∪backend
     * 三区袋按序合并，左袋优先——与旧 union 并集袋 `$union += $words` 的同序语义
     * 完全等价。供导出/静态生成/部件翻译等「需要整语种全词」的冷路径消费者使用；
     * 运行时热路径（__()）请用 loadMerged 按区装载。
     *
     * @return array<string, string>
     */
    public static function loadAllAreas(string $localeCode): array
    {
        $localeCode = trim(str_replace('-', '_', $localeCode));
        if ($localeCode === '') {
            return [];
        }
        $dir = Env::path_TRANSLATE_FILES_PATH;
        $merged = [];
        foreach ([
            DictionaryAreaPolicy::AREA_SHARED,
            DictionaryAreaPolicy::AREA_FRONTEND,
            DictionaryAreaPolicy::AREA_BACKEND,
        ] as $area) {
            $words = self::includeBag($dir . DictionaryAreaPolicy::localeBagBasename($localeCode, $area));
            if ($words !== []) {
                $merged += $words;
            }
        }

        return $merged;
    }

    /**
     * Worker/HTTP：优先 RequestContext 区（Persistent Worker 可靠）；其次 Request::isBackend()。
     */
    public static function detectRequestArea(): string
    {
        try {
            if (RequestContext::isInitialized() && RequestContext::isBackendArea()) {
                return DictionaryAreaPolicy::AREA_BACKEND;
            }
        } catch (\Throwable) {
        }
        try {
            $request = \Weline\Framework\Manager\ObjectManager::getInstance(Request::class);
            if (method_exists($request, 'isBackend') && $request->isBackend()) {
                return DictionaryAreaPolicy::AREA_BACKEND;
            }
        } catch (\Throwable) {
        }

        return DictionaryAreaPolicy::AREA_FRONTEND;
    }

    /**
     * @return array<string, string>
     */
    private static function includeBag(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        try {
            self::revalidateBagIfChanged($path);
            // BUG-252：SHM 饱和后未缓存袋脚本的每次 include 都是「编译+全量堆物化」
            // （29k 词袋单次 ~20MB 瞬时堆、未缓存即弃），是 worker OOM 病根。防线前移：
            // 未缓存且 SHM 余量不足时跳过 include——__() 原样返回源串（降级译文），
            // 换进程不 OOM。已缓存袋零成本直通，永不拦截。
            if (!self::shmCanAdmit($path)) {
                return [];
            }
            $raw = (array)include $path;
        } catch (\Throwable) {
            return [];
        }
        // copy-on-dirty：generated 袋由 Publisher var_export 机器产出，元素天然合规——
        // 旧实现对 28k 词条大袋无差别全量重建过滤，每次加载凭空多一份 20-30MB 拷贝
        // （BUG-208 12-01 04:35 fatal 坐实的复制放大器）。先扫后建：全净零拷贝返回
        // include 本体；首个脏词才复制一次干净前缀并跳过其后所有脏词，语义完全等价。
        $dirtyKey = null;
        $dirty = false;
        foreach ($raw as $word => $translate) {
            if (!is_string($word) || !is_string($translate) || $word === '' || $translate === '') {
                $dirtyKey = $word;
                $dirty = true;
                break;
            }
        }
        if (!$dirty) {
            return $raw;
        }
        $words = [];
        foreach ($raw as $word => $translate) {
            if (is_string($word) && is_string($translate) && $word !== '' && $translate !== '') {
                $words[$word] = $translate;
            }
        }

        return $words;
    }

    /**
     * Invalidate the SHM entry for $path only when the bag file changed on disk.
     *
     * Before: every include invalidated unconditionally. Under
     * opcache.validate_timestamps=0 that forced a full recompile of a 3.5MB bag
     * (28k strings) on each load, and the old SHM block became unreclaimable
     * `wasted_memory`. Saturating the segment dropped `free_memory` to <1MB and
     * compiled opcodes started landing on the PHP heap in ~7.9MB bursts.
     * After: stat() the file (one syscall, cached by the OS) and revalidate only
     * when mtime/size/inode actually moved, which is when a regenerated bag must
     * not be served stale.
     */
    private static function revalidateBagIfChanged(string $path): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        // Long-running Workers never cross a request boundary, so PHP's stat
        // cache would keep serving the pre-regeneration mtime and the fingerprint
        // would look unchanged — that must not silence a real bag update.
        \clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false) {
            @opcache_invalidate($path, true);
            return;
        }
        $fingerprint = ($stat['mtime'] ?? 0) . ':' . ($stat['size'] ?? 0) . ':' . ($stat['ino'] ?? 0);
        $known = self::$bagFingerprints[$path] ?? null;
        if (count(self::$bagFingerprints) >= self::BAG_FINGERPRINT_BUDGET) {
            self::$bagFingerprints = [];
        }
        self::$bagFingerprints[$path] = $fingerprint;
        if ($known === $fingerprint) {
            return;
        }
        if ($known === null) {
            // FIRST sight of this bag in this process: per-process opcache means
            // nothing this Worker compiled before can be damaged here, and the
            // freshly compiled opcode IS the same file content — the stat fingerprint
            // matches, so invalidating now would only force a byte-identical recompile
            // whose retired block becomes permanent wasted_memory (BUG-254b 实证：
            // 预热漏录指纹时每次 boot 白造 ~97MB 棘轮）。first-sight 直通代价的唯一
            // 理论场景是「指纹预算清空后撞上真更新」——预算 512 远超 locale×area
            // 实际数量，且 2026-12-10 起预热路径已同步录指纹，该场景在数学上不可达。
            return;
        }
        @opcache_invalidate($path, true);
    }

    /**
     * 准入判定（BUG-252 立法 + BUG-254d 黑名单适配）：
     *
     * 黑名单时代（袋逐出 opcache）：include 不再消耗 SHM，唯一风险是解析期瞬时堆
     * 物化（29k 词袋 ~20-30MB 瞬时）——门槛因此改按「PHP 堆余量」判：memory_limit
     * 减去当前真实占用后，仍须容得下两份物化成本（解析+retain 峰叠）才放行。
     * 冷袋被拒的代价仍是译文降级为源串；方向不变：宁可少译，不可死进程。
     *
     * 非黑名单时代（兼容路径）：维持 SHM free 余量地板旧语义。
     */
    private static function shmCanAdmit(string $path): bool
    {
        $size = @filesize($path);
        $estimated = (int)(($size === false ? 8 * 1024 * 1024 : $size) * self::SHM_COST_FACTOR);
        if (self::isBagBlacklisted($path)) {
            // 黑名单袋：include 成本全在堆上且是瞬时的（lazyLoadRegion retain 后
            // 驻留部分走 LRU/字节账治理，不在此处重复计）。瞬时峰值按 2×估算判。
            $limit = self::phpMemoryLimitBytes();
            if ($limit <= 0) {
                return true;
            }
            $usage = \memory_get_usage(true);

            return ($limit - $usage) >= $estimated * 2;
        }
        if (!function_exists('opcache_get_status')) {
            return true;
        }
        if (function_exists('opcache_is_script_cached') && @\opcache_is_script_cached($path)) {
            return true;
        }
        $status = @\opcache_get_status(false);
        if (!is_array($status)) {
            return true;
        }
        $free = (int)($status['memory_usage']['free_memory'] ?? 0);
        // 空余在段尾按块对齐，wasted 也算可用上限的一部分近似——保守起见只按 free 判。
        $reserve = self::shmReserveBytes();

        return $free >= ($estimated + $reserve);
    }

    /**
     * 袋路径是否命中 opcache 黑名单（BUG-254d）。命中意味着 include 不消耗 SHM，
     * 准入语义必须切换到堆余量——否则 SHM 饱和后黑名单袋照样被拒，黑名单白做。
     */
    private static function isBagBlacklisted(string $path): bool
    {
        static $blacklistPrefixes = null;
        if ($blacklistPrefixes === null) {
            $blacklistPrefixes = [];
            try {
                $file = (string)@\ini_get('opcache.blacklist_filename');
                if ($file !== '' && \is_file($file)) {
                    foreach ((array)@\file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                        $line = \trim((string)$line);
                        // 黑名单行格式：; 开头注释跳过；路径前缀（可含 glob，袋场景
                        // 只用目录前缀——glob 语义与 opcache 对齐代价高，前缀足够）。
                        if ($line === '' || \str_starts_with($line, ';') || \str_contains($line, '*')) {
                            continue;
                        }
                        $blacklistPrefixes[] = $line;
                    }
                }
            } catch (\Throwable) {
                $blacklistPrefixes = [];
            }
        }
        foreach ($blacklistPrefixes as $prefix) {
            if ($prefix !== '' && \str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function phpMemoryLimitBytes(): int
    {
        $raw = \trim((string)@\ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $unit = \strtolower(\substr($raw, -1));
        $value = (float)$raw;

        return match ($unit) {
            'g' => (int)($value * 1073741824),
            'm' => (int)($value * 1048576),
            'k' => (int)($value * 1024),
            default => (int)$value,
        };
    }

    private static function shmReserveBytes(): int
    {
        try {
            $configured = \Weline\Framework\App\Env::get('i18n.bag_shm_reserve_bytes', self::SHM_RESERVE_BYTES);
            if (\is_numeric($configured) && (int)$configured >= 0) {
                return (int)$configured;
            }
        } catch (\Throwable) {
        }

        return self::SHM_RESERVE_BYTES;
    }

    /**
     * Worker boot 预热（BUG-252 立法）：热 locale 袋脚本抢占 SHM 优先权。
     *
     * SHM 先入终身占，worker boot 早期段全空——先编译的袋永久享受「include 零堆
     * 成本」（probe5 实证：SHM 命中后 29k 词袋 include+retain 堆增量 0.00MB）。
     * 冷 locale 后到，受 shmCanAdmit 余量地板拦截，永无机会挤掉热袋席位。
     *
     * 只 include 不驻留：数组引用即弃，SHM 侧 immutable 副本已钉住，运行时区词典
     * 仍由 Parser::lazyLoadRegion 按需驻留（LRU/字节账不变）。预热本身也走准入
     * 判定——热集超出物理容量时尾部 locale 自动跳过，绝不重演「预热即烧穿」。
     *
     * @param list<string> $localeCodes 已按热度排序（最热在前）
     * @return array{admitted: list<string>, skipped: list<string>}
     */
    public static function prewarmHotLocaleBags(array $localeCodes): array
    {
        $admitted = [];
        $skipped = [];
        if (!function_exists('opcache_get_status')) {
            return ['admitted' => $admitted, 'skipped' => $skipped];
        }
        // BUG-254d：黑名单时代预热无对象——include 不再编译进 SHM，预热既不能
        // 抢占席位也不能降低首请求成本（区词典驻留后热路径零触盘），只剩 47×3
        // 袋全量解析的 boot 税（实测秒级）。整段跳过。
        $probeDir = Env::path_TRANSLATE_FILES_PATH;
        $probeBag = $probeDir . DictionaryAreaPolicy::localeBagBasename('en_US', DictionaryAreaPolicy::AREA_SHARED);
        if (self::isBagBlacklisted($probeBag)) {
            return ['admitted' => $admitted, 'skipped' => \array_values($localeCodes)];
        }
        $dir = Env::path_TRANSLATE_FILES_PATH;
        // BUG-254c：编译优先级与 LRU 驻留序相反——discoverWorkerGlobalDictionaryLocales
        // 的数组语义是「队尾最热」（LRU 逐出从头开始），而 SHM 是先到先得终身占，
        // 按原序编译等于让冷 locale 先抢座、热 locale 后排被准入地板拦截（实测 47
        // locale 总量 173MB，256MB 段装不下，尾部 en_US/zh_Hans_CN 全部 skipped）。
        // 此处反转 purely 为编译次序服务，不改变驻留语义——驻留仍由调用方按原数组走。
        $compileOrder = array_reverse(array_values(array_unique(array_filter(array_map('strval', $localeCodes)))));
        foreach ($compileOrder as $localeCode) {
            $localeCode = trim(str_replace('-', '_', $localeCode));
            if ($localeCode === '') {
                continue;
            }
            $localeAdmitted = false;
            foreach ([
                DictionaryAreaPolicy::AREA_SHARED,
                DictionaryAreaPolicy::AREA_FRONTEND,
                DictionaryAreaPolicy::AREA_BACKEND,
            ] as $area) {
                $path = $dir . DictionaryAreaPolicy::localeBagBasename($localeCode, $area);
                if (!is_file($path)) {
                    continue;
                }
                if (!self::shmCanAdmit($path)) {
                    continue;
                }
                try {
                    // 引用即弃：目的纯粹是编译进 SHM。immutable SHM 数组零拷贝，
                    // 丢弃引用零成本；未命中时堆物化一份瞬时副本也在 boot 期即刻释放。
                    $bag = include $path;
                    unset($bag);
                    // BUG-254b：预热必须同步录指纹——否则 boot 期首个 includeBag 把
                    // 「首次发现（指纹表无记录）且已缓存」误判为变更，无意义 invalidate
                    // 刚编译的袋并重编译一次，每次 worker boot 白造一倍 wasted_memory；
                    // 40+ locale 预热场景单次 boot 即产出 ~97MB 棘轮 wasted，换代还没
                    // 服务一个请求就被 SHM 压力闸判死，构成换代死循环实证（2026-12-10
                    // shm_pressure_restart requests=0 死亡环）。
                    \clearstatcache(true, $path);
                    $stat = @\stat($path);
                    if (\is_array($stat) && \count(self::$bagFingerprints) < self::BAG_FINGERPRINT_BUDGET) {
                        self::$bagFingerprints[$path] = ($stat['mtime'] ?? 0) . ':' . ($stat['size'] ?? 0) . ':' . ($stat['ino'] ?? 0);
                    }
                    $localeAdmitted = true;
                } catch (\Throwable) {
                }
            }
            if ($localeAdmitted) {
                $admitted[] = $localeCode;
            } else {
                $skipped[] = $localeCode;
            }
        }

        return ['admitted' => $admitted, 'skipped' => $skipped];
    }
}
