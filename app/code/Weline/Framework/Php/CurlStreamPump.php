<?php

declare(strict_types=1);

namespace Weline\Framework\Php;

use Weline\Framework\Runtime\SchedulerSystem;

/**
 * 多路 cURL 流式调度器（CLI / 系统调用场景）。
 *
 * 职责单一：
 * - 持有一个 `\CurlMultiHandle`，把多个 `\CurlHandle` 注册进去；
 * - 通过 `WRITEFUNCTION` 把每个 handle 的字节切片塞入对应的 `\SplQueue`；
 * - `tick()` 推进一次 `curl_multi_select` + `curl_multi_exec`，并消费 `curl_multi_info_read`；
 * - `awaitChunk()` 给业务/Fiber 用：取下一段 chunk；为空则在 Fiber 里 yield，否则自驱 `tick()`。
 *
 * 与 {@see FiberTaskRunner} 配合使用：
 * - FiberTaskRunner 在 idle 段调 `tick()`，让多个 Fiber 真正并行 I/O；
 * - 业务（如 Weline\Ai\Service\Provider\OpenAiProvider 的流式分支）只关心
 *   `register / awaitChunk / finalize` 三个方法。
 *
 * 进程内线程安全：PHP 单线程 + Fiber 协作，任何时刻仅一个执行流推进 `tick()`，
 * `WRITEFUNCTION` 也仅在 `tick()` 内被调用，故 `\SplQueue` 写入无需加锁。
 */
final class CurlStreamPump
{
    private const DEFAULT_SELECT_TIMEOUT_SECONDS = 0.2;
    private const STANDALONE_TICK_TIMEOUT_SECONDS = 0.05;

    private ?\CurlMultiHandle $multi = null;

    /** @var array<int, \CurlHandle> */
    private array $handles = [];

    /** @var array<int, \SplQueue<string>> */
    private array $queues = [];

    /** @var array<int, bool> */
    private array $finished = [];

    /** @var array<int, array{ok:bool, errno:int, error:string}> */
    private array $results = [];

    /** @var array<int, bool> */
    private array $finalized = [];

    /** @var array<int, float> */
    private array $deadlines = [];

    /*
     * BUG-359 僵尸流早夭立法：HTTP 200 连接活性≠内容活性——上游保活但零字节
     * 空烧（grok-4.7 实证 40.9s 零字节空关闭）。总 timeout/deadline 对此类
     * 早夭流无约束力，需要字节级静默计时器。
     * 两阶段阈值不对称：首字节前冷启动期（长 prompt/排队合法慢）宽容，
     * 首字节后稳态期（SSE 持续流，长静音即死）收紧；grok 系 reasoning
     * think 40-60s 健康行为计入「首字节后」侧稳态阈值，避免误杀。
     */

    /** @var array<int, float> 每 handle 最近一次字节到达时刻 */
    private array $lastByteAt = [];

    /** @var array<int, bool> 是否已有过任何字节到达 */
    private array $everBytes = [];

    /** @var array<int, float> 首字节前允许的最大静默秒数（注册时刻起算） */
    private array $firstByteIdleSeconds = [];

    /** @var array<int, float> 首字节后相邻字节间允许的最大静默秒数 */
    private array $byteIdleSeconds = [];

    /** 字节静默死刑的错误码标记（对齐 failover 分类器可识别的 empty_stream_idle 语义） */
    public const STREAM_IDLE_ERROR = 'empty_stream_idle: upstream connection alive but byte stream silent beyond threshold';

    /**
     * 把一个 cURL 句柄注册进多路调度器。
     * 句柄的 `WRITEFUNCTION` 会被覆盖为内部分发器；调用方设置的其它选项保持不变。
     *
     * @param float|null $timeoutSeconds 总超时（硬死线，与字节静默死刑独立）
     * @param float|null $firstByteIdleSeconds BUG-359：首字节前允许的最大静默秒数（null 不启用）
     * @param float|null $byteIdleSeconds BUG-359：首字节后相邻字节间允许的最大静默秒数（null 不启用）
     * @return int handleId（基于 spl_object_id），同一 pump 内唯一
     * @throws \InvalidArgumentException 重复注册
     */
    public function register(
        \CurlHandle $ch,
        ?float $timeoutSeconds = null,
        ?float $firstByteIdleSeconds = null,
        ?float $byteIdleSeconds = null
    ): int
    {
        $id = \spl_object_id($ch);
        if (isset($this->handles[$id])) {
            throw new \InvalidArgumentException('CurlHandle is already registered with this pump.');
        }

        $this->ensureMultiHandle();

        $queue = new \SplQueue();
        $this->queues[$id] = $queue;
        $this->finished[$id] = false;
        $this->results[$id] = ['ok' => false, 'errno' => 0, 'error' => ''];
        $this->finalized[$id] = false;
        $this->handles[$id] = $ch;
        if ($timeoutSeconds !== null && $timeoutSeconds > 0.0) {
            $this->deadlines[$id] = \microtime(true) + $timeoutSeconds;
        }
        // BUG-359：字节静默追踪初始化——注册时刻即首字节计时起点
        if (($firstByteIdleSeconds !== null && $firstByteIdleSeconds > 0.0)
            || ($byteIdleSeconds !== null && $byteIdleSeconds > 0.0)) {
            $this->lastByteAt[$id] = \microtime(true);
            $this->everBytes[$id] = false;
            if ($firstByteIdleSeconds !== null && $firstByteIdleSeconds > 0.0) {
                $this->firstByteIdleSeconds[$id] = $firstByteIdleSeconds;
            }
            if ($byteIdleSeconds !== null && $byteIdleSeconds > 0.0) {
                $this->byteIdleSeconds[$id] = $byteIdleSeconds;
            }
        }

        \curl_setopt($ch, \CURLOPT_RETURNTRANSFER, true);
        \curl_setopt($ch, \CURLOPT_HEADER, false);
        $trackBytes = isset($this->lastByteAt[$id]);
        \curl_setopt($ch, \CURLOPT_WRITEFUNCTION, function ($curl, string $data) use ($queue, $trackBytes, $id): int {
            if ($data === '') {
                return 0;
            }
            $queue->enqueue($data);
            // BUG-359：字节到达打点——update lastByteAt/everBytes，供 tick() 死刑判定
            if ($trackBytes) {
                $this->lastByteAt[$id] = \microtime(true);
                $this->everBytes[$id] = true;
            }

            return \strlen($data);
        });

        \curl_multi_add_handle($this->multi, $ch);

        return $id;
    }

    /**
     * 取下一段 chunk；EOF 返回 null。
     *
     * - 若 chunk 队列非空：立即返回。
     * - 若已 EOF 且队列空：返回 null。
     * - 若处于活跃 Fiber 且 SchedulerSystem 已激活：调 `SchedulerSystem::yield()` 让外层
     *   {@see FiberTaskRunner} 调度其它 Fiber，下次 resume 时再检查。
     * - 否则（CLI 直跑、单测）：自驱 `tick()` 直到产出或 EOF。
     *
     * @throws \InvalidArgumentException 未知 handleId
     */
    public function awaitChunk(int $handleId): ?string
    {
        $this->assertKnownHandle($handleId);

        while (true) {
            if (isset($this->queues[$handleId]) && !$this->queues[$handleId]->isEmpty()) {
                return $this->queues[$handleId]->dequeue();
            }
            if ($this->finished[$handleId]) {
                return null;
            }

            if (\class_exists(\Fiber::class)
                && \Fiber::getCurrent() !== null
                && SchedulerSystem::isSchedulerActive()
            ) {
                SchedulerSystem::yield();
                continue;
            }

            $this->tick(self::STANDALONE_TICK_TIMEOUT_SECONDS);
        }
    }

    /**
     * 推进一次 `curl_multi`：等待最多 $timeoutSeconds 秒，然后 exec + 读 info。
     *
     * @return bool 是否产生了任何进展（新 chunk 入队 / 任意 handle 完成）
     */
    public function tick(float $timeoutSeconds = self::DEFAULT_SELECT_TIMEOUT_SECONDS): bool
    {
        if ($this->multi === null || $this->handles === []) {
            return false;
        }

        $running = 0;
        $hadProgress = false;
        $beforeQueueLen = $this->totalQueuedChunks();

        if ($timeoutSeconds > 0) {
            $timeoutSeconds = $this->clampSelectTimeoutToNearestDeadline($timeoutSeconds);
            $select = @\curl_multi_select($this->multi, \max(0.0, $timeoutSeconds));
            // -1 表示无 fd 可等（windows 偶发），不阻断；继续 exec 一次。
            if ($select === -1) {
                \usleep(1_000);
            }
        }

        do {
            $status = \curl_multi_exec($this->multi, $running);
        } while ($status === \CURLM_CALL_MULTI_PERFORM);

        while ($info = \curl_multi_info_read($this->multi)) {
            $handle = $info['handle'] ?? null;
            if (!$handle instanceof \CurlHandle) {
                continue;
            }
            $id = \spl_object_id($handle);
            if (!isset($this->handles[$id])) {
                continue;
            }
            $errno = (int)($info['result'] ?? \CURLE_OK);
            $this->finished[$id] = true;
            unset($this->deadlines[$id]);
            $this->results[$id] = [
                'ok' => $errno === \CURLE_OK,
                'errno' => $errno,
                'error' => $errno === \CURLE_OK ? '' : (string)\curl_strerror($errno),
            ];
            $hadProgress = true;
        }

        if ($this->expireOverdueHandles()) {
            $hadProgress = true;
        }

        // BUG-359：字节静默死刑——僵尸流（连接活性保持但字节流死亡）早夭，
        // 不等总 timeout/deadline，把 40-70s 空烧压到阈值量级即 failover。
        if ($this->expireByteIdleHandles()) {
            $hadProgress = true;
        }

        if ($this->totalQueuedChunks() > $beforeQueueLen) {
            $hadProgress = true;
        }

        return $hadProgress;
    }

    /**
     * cURL 下载是否已结束（成功 / 失败均算）。
     * 注意：返回 true 时队列里仍可能有未消费的 chunk；要判断"完全消费完"请配合 {@see awaitChunk} 的 null 返回值。
     */
    public function isComplete(int $handleId): bool
    {
        $this->assertKnownHandle($handleId);

        return $this->finished[$handleId];
    }

    /**
     * 完全消费完毕（cURL 已结束 且 队列已空 / 已 finalize）。
     */
    public function isDrained(int $handleId): bool
    {
        $this->assertKnownHandle($handleId);

        if (!$this->finished[$handleId]) {
            return false;
        }

        return !isset($this->queues[$handleId]) || $this->queues[$handleId]->isEmpty();
    }

    /**
     * 释放与 handle 相关的资源，返回最终结果。
     * 多次 finalize 同一 handle 是幂等的。
     *
     * @return array{ok:bool, errno:int, error:string}
     */
    public function finalize(int $handleId): array
    {
        $this->assertKnownHandle($handleId);

        $result = $this->results[$handleId];
        if ($this->finalized[$handleId]) {
            return $result;
        }

        if (isset($this->handles[$handleId])) {
            $ch = $this->handles[$handleId];
            if ($this->multi !== null) {
                @\curl_multi_remove_handle($this->multi, $ch);
            }
        }
        unset(
            $this->handles[$handleId],
            $this->queues[$handleId],
            $this->deadlines[$handleId],
            // BUG-359：字节静默追踪状态随 handle 生命周期一并释放
            $this->lastByteAt[$handleId],
            $this->everBytes[$handleId],
            $this->firstByteIdleSeconds[$handleId],
            $this->byteIdleSeconds[$handleId]
        );
        $this->finalized[$handleId] = true;

        $this->releaseMultiIfEmpty();

        return $result;
    }

    /**
     * 是否还有未完成 / 未 finalize 的 handle。
     */
    public function hasActiveHandles(): bool
    {
        return $this->handles !== [];
    }

    /**
     * 取消并强制移除某个 handle（业务侧 abort 信号）。
     */
    public function abort(int $handleId): void
    {
        if (!isset($this->handles[$handleId])) {
            return;
        }
        $this->finished[$handleId] = true;
        $this->results[$handleId] = [
            'ok' => false,
            'errno' => \CURLE_ABORTED_BY_CALLBACK,
            'error' => 'Aborted by caller',
        ];
        $this->finalize($handleId);
    }

    private function ensureMultiHandle(): void
    {
        if ($this->multi instanceof \CurlMultiHandle) {
            return;
        }

        $this->multi = \curl_multi_init();
    }

    private function releaseMultiIfEmpty(): void
    {
        if ($this->multi !== null && $this->handles === []) {
            @\curl_multi_close($this->multi);
            $this->multi = null;
        }
    }

    private function totalQueuedChunks(): int
    {
        $total = 0;
        foreach ($this->queues as $queue) {
            $total += $queue->count();
        }

        return $total;
    }

    private function clampSelectTimeoutToNearestDeadline(float $timeoutSeconds): float
    {
        $now = \microtime(true);
        $earliest = null;
        if ($this->deadlines !== []) {
            $earliest = \min($this->deadlines);
        }
        // BUG-359：字节静默死线也纳入 select 唤醒钳制——否则僵尸流静默期
        // select 会一直睡到 DEFAULT_SELECT_TIMEOUT 之外的事件才醒（多路并发下
        // 靠其它 handle 流量顺带唤醒还行，单 handle 场景会迟判死刑）。
        foreach ($this->lastByteAt as $id => $lastByteAt) {
            if (($this->finished[$id] ?? true)) {
                continue;
            }
            $hasBytes = $this->everBytes[$id] ?? false;
            $threshold = $hasBytes
                ? ($this->byteIdleSeconds[$id] ?? null)
                : ($this->firstByteIdleSeconds[$id] ?? null);
            if ($threshold === null || $threshold <= 0.0) {
                continue;
            }
            $expiry = $lastByteAt + $threshold;
            if ($earliest === null || $expiry < $earliest) {
                $earliest = $expiry;
            }
        }
        if ($earliest === null) {
            return $timeoutSeconds;
        }

        $remaining = $earliest - $now;

        return \max(0.0, \min($timeoutSeconds, $remaining));
    }

    private function expireOverdueHandles(): bool
    {
        if ($this->deadlines === []) {
            return false;
        }

        $now = \microtime(true);
        $expired = false;
        foreach ($this->deadlines as $id => $deadline) {
            if ($deadline > $now || ($this->finished[$id] ?? true)) {
                continue;
            }

            $handle = $this->handles[$id] ?? null;
            if ($handle instanceof \CurlHandle && $this->multi !== null) {
                @\curl_multi_remove_handle($this->multi, $handle);
            }
            $this->finished[$id] = true;
            $this->results[$id] = [
                'ok' => false,
                'errno' => \CURLE_OPERATION_TIMEDOUT,
                'error' => 'Operation timed out at the cooperative cURL deadline',
            ];
            unset($this->deadlines[$id]);
            $expired = true;
        }

        return $expired;
    }

    /**
     * BUG-359 字节静默死刑判定：僵尸流（HTTP 200 保活但字节流死亡）早夭。
     * 两阶段不对称阈值：首字节前用 firstByteIdleSeconds（冷启动宽容），
     * 首字节后用 byteIdleSeconds（稳态收紧，须覆盖 grok reasoning 长静音窗口）。
     * 死刑错误以 STREAM_IDLE_ERROR 前缀落账，failover 分类器据此识别为
     * empty_success 同族——重试/切换上游是正确响应，用户不再正面空等 40-70s。
     */
    private function expireByteIdleHandles(): bool
    {
        if ($this->lastByteAt === []) {
            return false;
        }

        $now = \microtime(true);
        $expired = false;
        foreach ($this->lastByteAt as $id => $lastByteAt) {
            if (($this->finished[$id] ?? true)) {
                continue;
            }
            $hasBytes = $this->everBytes[$id] ?? false;
            $threshold = $hasBytes
                ? ($this->byteIdleSeconds[$id] ?? null)
                : ($this->firstByteIdleSeconds[$id] ?? null);
            if ($threshold === null || $threshold <= 0.0) {
                continue;
            }
            if (($now - $lastByteAt) < $threshold) {
                continue;
            }

            $handle = $this->handles[$id] ?? null;
            if ($handle instanceof \CurlHandle && $this->multi !== null) {
                @\curl_multi_remove_handle($this->multi, $handle);
            }
            $this->finished[$id] = true;
            unset($this->deadlines[$id]);
            $phase = $hasBytes ? 'steady' : 'first-byte';
            $silentSeconds = (int)\round($now - $lastByteAt);
            $this->results[$id] = [
                'ok' => false,
                'errno' => \CURLE_ABORTED_BY_CALLBACK,
                'error' => self::STREAM_IDLE_ERROR . " (phase={$phase}, silent={$silentSeconds}s, threshold={$threshold}s)",
            ];
            $expired = true;
        }

        return $expired;
    }

    private function assertKnownHandle(int $handleId): void
    {
        if (!isset($this->results[$handleId])) {
            throw new \InvalidArgumentException("Unknown handleId {$handleId} on this pump.");
        }
    }
}
