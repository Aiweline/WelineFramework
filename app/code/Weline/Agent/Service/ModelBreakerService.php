<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * 模型配额熔断器（2026-11-28 run#80 立法）。
 *
 * 事故根因：grok 免费池 rolling-24h 配额烧穿（602k/600k，上游 429 被网关转成
 * 空 200），但框架对每个回合照烧 143 秒「死亡彩票」——重试退避×3 再 failover，
 * 同一 worker 后续所有迭代、所有节点重复同一仪式。配额错误是粘性故障：滚动窗口
 * 内重试一万次也不会自愈，唯一正确的行为是记住并跳过。
 *
 * 机制：failover-eligible 失败的模型记一炷香（300s × 2^(n-1)，上限 3600s），
 * 熔断期内 resolveFallbackModelCode/主调用一律跳过该模型。半开探针自然形成：
 * 熔断到期后下一次调用即探针——成功立刻 recordSuccess 清零，失败续命加倍。
 *
 * 存储：var/agent_model_breaker.json 文件共享（跨 web worker/CLI 进程），
 * flock 原子写（tmp+rename）。读失败/文件损坏一律视为无熔断（宁可用不可用
 * 的模型，不可用错误的熔断状态锁死全链）。
 */
class ModelBreakerService
{
    private const FILE = 'var/agent_model_breaker.json';
    private const BASE_TTL = 300;
    private const MAX_TTL = 3600;
    private const MAX_FAILURES_EXP = 4;
    /** 条目陈旧清理视界：48h 无任何失败记账的条目视为化石删除（对齐 rolling-24h 配额窗口的两倍） */
    private const STALE_ENTRY_TTL = 172800;

    /**
     * @param null|string $fileOverride 测试注入：替代 var/agent_model_breaker.json 路径
     * @param null|callable():int $clock 测试注入：替代 time() 的时钟
     */
    public function __construct(
        private readonly ?string $fileOverride = null,
        private readonly mixed $clock = null,
    ) {
    }

    private function now(): int
    {
        return is_callable($this->clock) ? (int)($this->clock)() : time();
    }

    /** 熔断期内返回 true（应跳过该模型） */
    public function isBroken(string $modelCode): bool
    {
        $state = $this->read();
        $entry = $state[$modelCode] ?? null;
        if (!is_array($entry)) {
            return false;
        }
        $until = (int)($entry['until'] ?? 0);
        if ($until <= $this->now()) {
            return false;
        }
        return ((int)($entry['failures'] ?? 0)) > 0;
    }

    /** 熔断剩余秒数（未熔断返回 0），供错误信息/观测用 */
    public function brokenRemainSeconds(string $modelCode): int
    {
        $state = $this->read();
        $entry = $state[$modelCode] ?? null;
        if (!is_array($entry)) {
            return 0;
        }
        return max(0, (int)($entry['until'] ?? 0) - $this->now());
    }

    /** failover-eligible 失败记账：连败数+1，熔断期加倍 */
    public function recordFailure(string $modelCode, string $error = ''): void
    {
        $modelCode = trim($modelCode);
        if ($modelCode === '') {
            return;
        }
        $now = $this->now();
        $this->mutate(static function (array $state) use ($modelCode, $error, $now): array {
            $entry = $state[$modelCode] ?? null;
            $failures = is_array($entry) ? (int)($entry['failures'] ?? 0) : 0;
            // BUG-233（2026-12-01 R123 立法）：连败跨熔断窗口累计，此处绝不清零——
            // 原实现「窗口过期即重置连败」与熔断预检互斥，构成数学不可达的升级阶梯：
            // recordFailure 只在模型未被熔断（熔断期内探针根本不会发出）时触发，
            // 而「未被熔断」恰恰蕴含 until<=now 或条目不存在——归零分支恒真，
            // 连败恒重置为 1、TTL 恒 300s 底价。生产实证：grok/grok-4.7 连续四天
            // 27% empty_success 失败率，breaker 条目恒 failures:1/ttl:300——每回合
            // 间隙（5-7 分钟回合周期）超过 300s 即重探全链，empty_success 风暴期
            // 每回合烧 3 重试+5 跳共 8 次全尺寸调用（sess2667 一小时 50 万 prompt）。
            // 恢复语义由 recordSuccess 全权承担：探针一旦成功即 unset 清零，
            // 「成功率 0% 的粘性故障」连败只增不减正是指数退避的设计意图。
            $failures++;
            $ttl = self::BASE_TTL * (1 << min($failures - 1, self::MAX_FAILURES_EXP));
            $ttl = min($ttl, self::MAX_TTL);
            $state[$modelCode] = [
                'failures' => $failures,
                'until' => $now + $ttl,
                'ttl' => $ttl,
                'error' => AgentEventBus::clip($error, 200),
                'at' => $now,
            ];
            return $state;
        });
    }

    /** 调用成功即刻平反（半开探针通过） */
    public function recordSuccess(string $modelCode): void
    {
        $modelCode = trim($modelCode);
        if ($modelCode === '') {
            return;
        }
        $this->mutate(static function (array $state) use ($modelCode): array {
            unset($state[$modelCode]);
            return $state;
        });
    }

    /** @return array<string,array> 当前全量熔断状态（观测用） */
    public function snapshot(): array
    {
        return $this->read();
    }

    private function path(): string
    {
        if (is_string($this->fileOverride) && $this->fileOverride !== '') {
            return $this->fileOverride;
        }
        return BP . '/' . self::FILE;
    }

    /** @return array<string,array> */
    private function read(): array
    {
        try {
            $file = $this->path();
            if (!is_file($file)) {
                return [];
            }
            $raw = @file_get_contents($file);
            if (!is_string($raw) || $raw === '') {
                return [];
            }
            $data = json_decode($raw, true);
            return is_array($data) ? $data : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** flock 保护读改写 + tmp rename 原子落盘；任何异常静默（熔断器自身不许炸主链路） */
    private function mutate(callable $fn): void
    {
        // BUG-239 同族（2026-12-01 R128 立法）：ENV_TEST 门禁——引擎单测的失败/成功路径
        // 经静态服务定位器穿透 mock 边界直写生产熔断文件（与 usage 账污染同根：
        // ObjectManager::getInstance 在单测进程内返回真单例）。测试合成的 quota/conn
        // 错误若携真实 model_code 落熔断状态，生产链路将被测试假信号误熔断。
        // 读路径（isBroken/brokenRemainSeconds/snapshot）不设门禁——纯读无害。
        // 显式 fileOverride 注入（测试接缝）优先于门禁：注入者自带文件隔离意图。
        if (!is_string($this->fileOverride) && defined('ENV_TEST') && ENV_TEST) {
            return;
        }
        try {
            $file = $this->path();
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $fh = @fopen($file, 'c+');
            if ($fh === false) {
                return;
            }
            try {
                if (!flock($fh, LOCK_EX)) {
                    return;
                }
                $raw = stream_get_contents($fh);
                $state = [];
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $state = $decoded;
                    }
                }
                $state = $fn($state);
                // BUG-233（2026-12-01 R123）：清扫口径从「until 过期」改为「陈旧化石」——
                // 原清扫在每次 mutate（含 recordSuccess/其他模型 recordFailure）时删除
                // until 过期条目，连败计数记忆与归零逻辑同归于尽；即便 recordFailure 不重置，
                // 条目也活不到下一次失败记账。连败记忆必须跨熔断窗口存活（恢复清零由
                // recordSuccess 承担），清扫只删 48h 无任何失败记账的真化石（对齐
                // rolling-24h 配额窗口两倍视界），防文件无限膨胀的原始目的不丢。
                $now = $this->now();
                foreach ($state as $code => $entry) {
                    if (!is_array($entry)) {
                        unset($state[$code]);
                        continue;
                    }
                    $lastFailureAt = (int)($entry['at'] ?? $entry['until'] ?? 0);
                    if ($lastFailureAt > 0 && ($now - $lastFailureAt) > self::STALE_ENTRY_TTL) {
                        unset($state[$code]);
                    }
                }
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, (string)json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                fflush($fh);
                flock($fh, LOCK_UN);
            } finally {
                fclose($fh);
            }
        } catch (\Throwable) {
        }
    }
}
