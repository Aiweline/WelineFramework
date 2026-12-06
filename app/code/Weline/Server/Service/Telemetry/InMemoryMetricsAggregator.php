<?php
declare(strict_types=1);

namespace Weline\Server\Service\Telemetry;

class InMemoryMetricsAggregator implements MetricsAggregatorInterface, MetricsQueryInterface
{
    private const BUCKET_SECONDS = 60;
    private const FLUSH_INTERVAL_SECONDS = 30;
    /**
     * bucket 结构基数硬顶（BUG-182）：单 bucket 约百字节，2000 个仅数百 KB。
     * 洪泛场景（随机 Host 头高基数攻击）到顶即逐最老回收——有界是结构性质，
     * 不再用进程内存丈量（进程内存非本聚合器资产，丈量它既唤不醒 eviction
     * 又放不掉内存，实证 master 常驻 400MB+ 致 2 天 740 次空转清理）。
     */
    private const MAX_BUCKETS = 2000;
    /** 最大保留时间（秒），超过则清理 */
    private const MAX_BUCKET_AGE_SECONDS = 600;
    /** 重试队列硬顶：DB 故障期队列无限增长同样是内存债，到顶弃最老 */
    private const MAX_RETRY_QUEUE = 500;
    /** 内存检查间隔（次） */
    private const MEMORY_CHECK_INTERVAL = 50;

    /** @var array<string,array<string,int|string>> */
    private static array $buckets = [];
    /** @var array<int,array{instance:string,host:string,bucket_ts:int,metric_type:string,payload:array}> */
    private static array $retryQueue = [];
    private static int $lastFlushAt = 0;
    /** @var int 记录计数，用于定期内存检查 */
    private static int $recordCount = 0;

    public function __construct(
        private readonly MetricsFlushScheduler $flushScheduler
    ) {
    }

    public function record(array $event): void
    {
        $instance = (string)($event['instance'] ?? 'default');
        $hostRaw = (string)($event['host'] ?? '');
        $host = $hostRaw !== '' ? \strtolower($hostRaw) : 'unknown';
        $bucketTs = $this->bucketTs((int)($event['bucket_ts'] ?? $event['ts'] ?? \time()));
        $requestCount = \max(0, \min(4096, (int)($event['request_count'] ?? 0)));
        if ($requestCount > 0) {
            $errorCount = \max(0, \min($requestCount, (int)($event['error_count'] ?? 0)));
            $latencyTotal = \max(0, (int)($event['latency_total_ms'] ?? 0));
            $latencyMax = \max(0, \min(600_000, (int)($event['latency_max_ms'] ?? 0)));
            $bytesOut = \max(0, (int)($event['bytes_out'] ?? 0));
            $this->recordAggregateBucket(
                $instance,
                '*',
                $bucketTs,
                $requestCount,
                $errorCount,
                $latencyTotal,
                $latencyMax,
                $bytesOut,
            );
            $this->recordAggregateBucket(
                $instance,
                $host,
                $bucketTs,
                $requestCount,
                $errorCount,
                $latencyTotal,
                $latencyMax,
                $bytesOut,
            );
            self::$recordCount += $requestCount;
            if (self::$recordCount % self::MEMORY_CHECK_INTERVAL < $requestCount) {
                $this->enforceCardinalityCaps();
            }
            return;
        }
        $status = (int)($event['status'] ?? 200);
        $latency = (int)\max(0, (int)($event['latency_ms'] ?? 0));
        $bytesOut = (int)\max(0, (int)($event['bytes_out'] ?? 0));

        $this->recordBucket($instance, '*', $bucketTs, $status, $latency, $bytesOut);
        $this->recordBucket($instance, $host, $bucketTs, $status, $latency, $bytesOut);

        // 定期结构基数检查：bucket/retryQueue 超硬顶则逐最老回收（BUG-182：
        // 原实现丈量进程内存——非本聚合器资产、eviction 也放不掉，纯空转）
        self::$recordCount++;
        if (self::$recordCount % self::MEMORY_CHECK_INTERVAL === 0) {
            $this->enforceCardinalityCaps();
        }

        // Do not flush to the database from the Master IPC hot path. A synchronous
        // metrics write can block status/reload control commands under load.
    }

    private function recordAggregateBucket(
        string $instance,
        string $host,
        int $bucketTs,
        int $requestCount,
        int $errorCount,
        int $latencyTotalMs,
        int $latencyMaxMs,
        int $bytesOut,
    ): void {
        $key = $this->buildKey($instance, $host, $bucketTs);
        if (!isset(self::$buckets[$key])) {
            self::$buckets[$key] = [
                'instance' => $instance,
                'host' => $host,
                'bucket_ts' => $bucketTs,
                'request_count' => 0,
                'error_count' => 0,
                'bytes_out' => 0,
                'latency_total_ms' => 0,
                'latency_max_ms' => 0,
            ];
        }
        self::$buckets[$key]['request_count'] = (int)self::$buckets[$key]['request_count'] + $requestCount;
        self::$buckets[$key]['error_count'] = (int)self::$buckets[$key]['error_count'] + $errorCount;
        self::$buckets[$key]['bytes_out'] = (int)self::$buckets[$key]['bytes_out'] + $bytesOut;
        self::$buckets[$key]['latency_total_ms'] = (int)self::$buckets[$key]['latency_total_ms'] + $latencyTotalMs;
        self::$buckets[$key]['latency_max_ms'] = \max(
            (int)self::$buckets[$key]['latency_max_ms'],
            $latencyMaxMs,
        );
    }

    /**
     * 结构基数护栏（BUG-182 重写）。
     *
     * 原实现丈量进程内存（memory_get_usage(true)）做 evict 触发——三重错误：
     * ①进程内存不是本聚合器的资产（master 常驻数百 MB 框架/连接/运行时开销）；
     * ②evict 丢弃的 bucket 仅数百 KB，对进程内存毫无影响——触发即空转，
     *   内存不涨不跌，于是每 50 次 record 必再触发，2 天 740 次「紧急清理」
     *   全部是无效噪声+有效数据静默丢弃；
     * ③真正需要防的是结构无界（随机 Host 头洪泛高基数、DB 故障期 retryQueue
     *   无限增长）——这该用基数本身丈量，与进程内存无关。
     *
     * 新口径：bucket 数 > MAX_BUCKETS 或存在超龄 bucket 时逐最老回收；
     * retryQueue 超 MAX_RETRY_QUEUE 弃最老。每次回收留一条审计账（丢弃即
     * 数据损失，必须可观测——但仅在真实发生时记，不再空转刷日志）。
     */
    private function enforceCardinalityCaps(): void
    {
        $now = \time();
        $maxAge = $now - self::MAX_BUCKET_AGE_SECONDS;
        $evicted = 0;

        // 超龄 bucket 先清（flush 正常时它们早已被持久化并移除，走到这说明
        // flush 失败积压——保留最新样本丢弃最老，与 retry 语义一致）
        $keysByTs = [];
        foreach (self::$buckets as $key => $bucket) {
            $bucketTs = (int)($bucket['bucket_ts'] ?? 0);
            if (!isset($keysByTs[$bucketTs])) {
                $keysByTs[$bucketTs] = [];
            }
            $keysByTs[$bucketTs][] = $key;
        }

        \ksort($keysByTs);
        foreach ($keysByTs as $bucketTs => $keys) {
            if ($bucketTs >= $maxAge && \count(self::$buckets) <= self::MAX_BUCKETS) {
                break;
            }
            foreach ($keys as $key) {
                unset(self::$buckets[$key]);
                $evicted++;
            }
        }

        if ($evicted > 0) {
            \error_log("[Metrics] 基数护栏回收：丢弃 {$evicted} 个超龄/超限 buckets，剩余 " . \count(self::$buckets) . " 个");
        }

        // 重试队列硬顶：DB 故障恢复后只需最新样本重放，最老 backlog 弃
        $retryCount = \count(self::$retryQueue);
        if ($retryCount > self::MAX_RETRY_QUEUE) {
            $dropped = $retryCount - self::MAX_RETRY_QUEUE;
            self::$retryQueue = \array_slice(self::$retryQueue, -self::MAX_RETRY_QUEUE);
            \error_log("[Metrics] 重试队列硬顶：丢弃最老 {$dropped} 条（积压 {$retryCount} 条超过 " . self::MAX_RETRY_QUEUE . "）");
        }
    }

    public function snapshotGlobal(string $instanceName, int $sinceTs): array
    {
        return $this->aggregateBuckets($instanceName, '*', $sinceTs);
    }

    public function snapshotByHost(string $instanceName, int $sinceTs): array
    {
        $hostGroups = [];
        foreach (self::$buckets as $bucket) {
            if (($bucket['instance'] ?? '') !== $instanceName) {
                continue;
            }
            $host = (string)($bucket['host'] ?? '');
            if ($host === '' || $host === '*') {
                continue;
            }
            $bucketTs = (int)($bucket['bucket_ts'] ?? 0);
            if ($bucketTs < $sinceTs) {
                continue;
            }
            if (!isset($hostGroups[$host])) {
                $hostGroups[$host] = $this->emptyAggregate($instanceName, $host, $sinceTs);
            }
            $this->mergeAggregate($hostGroups[$host], $bucket);
        }

        \uasort($hostGroups, static fn(array $a, array $b): int => ($b['request_count'] ?? 0) <=> ($a['request_count'] ?? 0));
        return \array_values($hostGroups);
    }

    public function snapshotHostDetail(string $instanceName, string $host, int $sinceTs): array
    {
        return $this->aggregateBuckets($instanceName, \strtolower($host), $sinceTs);
    }

    public function getBufferedBucketCount(): int
    {
        return \count(self::$buckets);
    }

    public function getRetryQueueCount(): int
    {
        return \count(self::$retryQueue);
    }

    public function query(string $instanceName, int $windowSec = 300, ?string $host = null): array
    {
        $windowSec = \max(60, $windowSec);
        $sinceTs = \time() - $windowSec;
        return $host === null || $host === ''
            ? $this->snapshotGlobal($instanceName, $sinceTs)
            : $this->snapshotHostDetail($instanceName, $host, $sinceTs);
    }

    public function flushDueBuckets(bool $force = false): array
    {
        $now = \time();
        if (!$force && ($now - self::$lastFlushAt) < self::FLUSH_INTERVAL_SECONDS) {
            return ['flushed' => 0, 'retry_queued' => \count(self::$retryQueue)];
        }
        self::$lastFlushAt = $now;

        $flushed = 0;
        $closedBefore = $force ? PHP_INT_MAX : ($this->bucketTs($now) - self::BUCKET_SECONDS);

        foreach (self::$buckets as $key => $bucket) {
            $bucketTs = (int)($bucket['bucket_ts'] ?? 0);
            if ($bucketTs > $closedBefore) {
                continue;
            }
            $ok = $this->flushScheduler->upsertMetric(
                (string)($bucket['instance'] ?? 'default'),
                (string)($bucket['host'] ?? '*'),
                $bucketTs,
                'traffic',
                $bucket
            );
            if ($ok) {
                unset(self::$buckets[$key]);
                $flushed++;
            } else {
                self::$retryQueue[] = [
                    'instance' => (string)($bucket['instance'] ?? 'default'),
                    'host' => (string)($bucket['host'] ?? '*'),
                    'bucket_ts' => $bucketTs,
                    'metric_type' => 'traffic',
                    'payload' => $bucket,
                ];
            }
        }

        if (!empty(self::$retryQueue)) {
            $remaining = [];
            foreach (self::$retryQueue as $item) {
                $ok = $this->flushScheduler->upsertMetric(
                    $item['instance'],
                    $item['host'],
                    (int)$item['bucket_ts'],
                    $item['metric_type'],
                    $item['payload']
                );
                if ($ok) {
                    $flushed++;
                    continue;
                }
                $remaining[] = $item;
            }
            self::$retryQueue = $remaining;
        }

        return ['flushed' => $flushed, 'retry_queued' => \count(self::$retryQueue)];
    }

    private function recordBucket(
        string $instance,
        string $host,
        int $bucketTs,
        int $status,
        int $latencyMs,
        int $bytesOut
    ): void {
        $key = $this->buildKey($instance, $host, $bucketTs);
        if (!isset(self::$buckets[$key])) {
            self::$buckets[$key] = [
                'instance' => $instance,
                'host' => $host,
                'bucket_ts' => $bucketTs,
                'request_count' => 0,
                'error_count' => 0,
                'bytes_out' => 0,
                'latency_total_ms' => 0,
                'latency_max_ms' => 0,
            ];
        }
        self::$buckets[$key]['request_count'] = (int)self::$buckets[$key]['request_count'] + 1;
        if ($status >= 500) {
            self::$buckets[$key]['error_count'] = (int)self::$buckets[$key]['error_count'] + 1;
        }
        self::$buckets[$key]['bytes_out'] = (int)self::$buckets[$key]['bytes_out'] + $bytesOut;
        self::$buckets[$key]['latency_total_ms'] = (int)self::$buckets[$key]['latency_total_ms'] + $latencyMs;
        self::$buckets[$key]['latency_max_ms'] = \max((int)self::$buckets[$key]['latency_max_ms'], $latencyMs);
    }

    private function aggregateBuckets(string $instanceName, string $host, int $sinceTs): array
    {
        $aggregate = $this->emptyAggregate($instanceName, $host, $sinceTs);
        foreach (self::$buckets as $bucket) {
            if (($bucket['instance'] ?? '') !== $instanceName || ($bucket['host'] ?? '') !== $host) {
                continue;
            }
            if ((int)($bucket['bucket_ts'] ?? 0) < $sinceTs) {
                continue;
            }
            $this->mergeAggregate($aggregate, $bucket);
        }
        $req = (int)($aggregate['request_count'] ?? 0);
        $aggregate['latency_avg_ms'] = $req > 0
            ? \round((int)($aggregate['latency_total_ms'] ?? 0) / $req, 2)
            : 0.0;
        return $aggregate;
    }

    private function emptyAggregate(string $instanceName, string $host, int $sinceTs): array
    {
        return [
            'instance' => $instanceName,
            'host' => $host,
            'since_ts' => $sinceTs,
            'request_count' => 0,
            'error_count' => 0,
            'bytes_out' => 0,
            'latency_total_ms' => 0,
            'latency_max_ms' => 0,
            'latency_avg_ms' => 0.0,
        ];
    }

    private function mergeAggregate(array &$to, array $from): void
    {
        $to['request_count'] = (int)$to['request_count'] + (int)($from['request_count'] ?? 0);
        $to['error_count'] = (int)$to['error_count'] + (int)($from['error_count'] ?? 0);
        $to['bytes_out'] = (int)$to['bytes_out'] + (int)($from['bytes_out'] ?? 0);
        $to['latency_total_ms'] = (int)$to['latency_total_ms'] + (int)($from['latency_total_ms'] ?? 0);
        $to['latency_max_ms'] = \max((int)$to['latency_max_ms'], (int)($from['latency_max_ms'] ?? 0));
    }

    private function buildKey(string $instance, string $host, int $bucketTs): string
    {
        return $instance . '|' . $host . '|' . $bucketTs;
    }

    private function bucketTs(int $ts): int
    {
        return (int)(\floor($ts / self::BUCKET_SECONDS) * self::BUCKET_SECONDS);
    }
}
