<?php
declare(strict_types=1);

namespace Weline\Server\Service\Telemetry;

use Weline\Server\Model\ServerTrafficMetric;

class MetricsFlushScheduler
{
    /** 24h 留存清理的触发间隔（秒）——时间门控，与进程内存无关（BUG-182） */
    private const RETENTION_CLEANUP_INTERVAL_SECONDS = 3600;

    /** @var int 上次留存清理时间（静态：实例无关的节流阀） */
    private static int $lastRetentionCleanupAt = 0;

    public function __construct(
        private readonly ServerTrafficMetric $metricModel
    ) {
    }

    public function upsertMetric(
        string $instance,
        string $host,
        int $bucketTs,
        string $metricType,
        array $payload
    ): bool {
        // BUG-182（2026-12-01）：24h 留存清理原是进程内存门控——master 常驻
        // 内存超阈值时每次 upsert 都全表扫 DELETE（热路径叠加），低内存环境
        // 又永不清理。留存是时间问题不是内存问题，改为每小时一次时间门控。
        $now = \time();
        if ($now - self::$lastRetentionCleanupAt >= self::RETENTION_CLEANUP_INTERVAL_SECONDS) {
            self::$lastRetentionCleanupAt = $now;
            $this->cleanupOldMetrics();
        }

        try {
            $requestCount = (int)($payload['request_count'] ?? 0);
            $errorCount = (int)($payload['error_count'] ?? 0);
            $bytesOut = (int)($payload['bytes_out'] ?? 0);
            $latencyTotal = (int)($payload['latency_total_ms'] ?? 0);
            $latencyMax = (int)($payload['latency_max_ms'] ?? 0);
            $timestamp = \date('Y-m-d H:i:s');
            $row = $this->findBucketRow($instance, $host, $bucketTs, $metricType);

            if (!empty($row[ServerTrafficMetric::schema_fields_ID])) {
                $this->updateExistingBucket($row, $requestCount, $errorCount, $bytesOut, $latencyTotal, $latencyMax, $timestamp);
                return true;
            }

            $model = $this->metricModel->clear();
            $model->setData(ServerTrafficMetric::schema_fields_INSTANCE, $instance);
            $model->setData(ServerTrafficMetric::schema_fields_HOST, $host);
            $model->setData(ServerTrafficMetric::schema_fields_BUCKET_TS, $bucketTs);
            $model->setData(ServerTrafficMetric::schema_fields_METRIC_TYPE, $metricType);
            $model->setData(ServerTrafficMetric::schema_fields_REQUEST_COUNT, $requestCount);
            $model->setData(ServerTrafficMetric::schema_fields_ERROR_COUNT, $errorCount);
            $model->setData(ServerTrafficMetric::schema_fields_BYTES_OUT, $bytesOut);
            $model->setData(ServerTrafficMetric::schema_fields_LATENCY_TOTAL_MS, $latencyTotal);
            $model->setData(ServerTrafficMetric::schema_fields_LATENCY_MAX_MS, $latencyMax);
            $model->setData(ServerTrafficMetric::schema_fields_CREATED_AT, $timestamp);
            $model->setData(ServerTrafficMetric::schema_fields_UPDATED_AT, $timestamp);
            $model->save();
            return true;
        } catch (\Throwable $throwable) {
            // 唯一键冲突场景下回退为查询后累加更新，避免并发/脏状态导致同桶写入失败。
            if (!$this->isDuplicateBucketException($throwable)) {
                // BUG-182：false 语义必须可观测——曾整链静默哑弹致监控表永空
                \error_log('[MetricsFlush] upsert 非冲突异常吞没：' . get_class($throwable) . ': ' . $throwable->getMessage()
                    . ' @ ' . $throwable->getFile() . ':' . $throwable->getLine());
                return false;
            }

            try {
                $row = $this->findBucketRow($instance, $host, $bucketTs, $metricType);
                if (empty($row[ServerTrafficMetric::schema_fields_ID])) {
                    return false;
                }

                $this->updateExistingBucket(
                    $row,
                    (int)($payload['request_count'] ?? 0),
                    (int)($payload['error_count'] ?? 0),
                    (int)($payload['bytes_out'] ?? 0),
                    (int)($payload['latency_total_ms'] ?? 0),
                    (int)($payload['latency_max_ms'] ?? 0),
                    \date('Y-m-d H:i:s')
                );
                return true;
            } catch (\Throwable $fallbackThrowable) {
                \error_log('[MetricsFlush] 冲突回退更新吞没：' . get_class($fallbackThrowable) . ': ' . $fallbackThrowable->getMessage());
                return false;
            }
        }
    }

    /**
     * BUG-182：必须用 fetchArray()。fetch() 对单行 find() 走对象化语义
     * （QueryDelegator::isSingleRowFetch——find 全仓 416 处依赖模型返回），
     * 返回 ServerTrafficMetric 模型实例；而本函数声明返回 array——
     * PHP 返回类型强校验必抛 TypeError，upsert 从写出第一行起 100% 哑弹，
     * 且异常被外层 catch 静默吞没，监控表永空。
     * 单测 Fake 的 fetch() 返回 array 掩盖了该分歧——Fake 必须保真。
     */
    private function findBucketRow(string $instance, string $host, int $bucketTs, string $metricType): array
    {
        $row = $this->metricModel->clear()
            ->where(ServerTrafficMetric::schema_fields_INSTANCE, $instance)
            ->where(ServerTrafficMetric::schema_fields_HOST, $host)
            ->where(ServerTrafficMetric::schema_fields_BUCKET_TS, $bucketTs)
            ->where(ServerTrafficMetric::schema_fields_METRIC_TYPE, $metricType)
            ->find()
            ->fetchArray();
        // find 单行 fetchArray 返回关联数组；无行时返回空数组
        return \is_array($row) ? $row : [];
    }

    private function updateExistingBucket(
        array $row,
        int $requestCount,
        int $errorCount,
        int $bytesOut,
        int $latencyTotal,
        int $latencyMax,
        string $timestamp
    ): void {
        $model = $this->metricModel->clear();
        $model->load((int)$row[ServerTrafficMetric::schema_fields_ID]);
        $model->setData(
            ServerTrafficMetric::schema_fields_REQUEST_COUNT,
            (int)($row[ServerTrafficMetric::schema_fields_REQUEST_COUNT] ?? 0) + $requestCount
        );
        $model->setData(
            ServerTrafficMetric::schema_fields_ERROR_COUNT,
            (int)($row[ServerTrafficMetric::schema_fields_ERROR_COUNT] ?? 0) + $errorCount
        );
        $model->setData(
            ServerTrafficMetric::schema_fields_BYTES_OUT,
            (int)($row[ServerTrafficMetric::schema_fields_BYTES_OUT] ?? 0) + $bytesOut
        );
        $model->setData(
            ServerTrafficMetric::schema_fields_LATENCY_TOTAL_MS,
            (int)($row[ServerTrafficMetric::schema_fields_LATENCY_TOTAL_MS] ?? 0) + $latencyTotal
        );
        $model->setData(
            ServerTrafficMetric::schema_fields_LATENCY_MAX_MS,
            \max((int)($row[ServerTrafficMetric::schema_fields_LATENCY_MAX_MS] ?? 0), $latencyMax)
        );
        $model->setData(ServerTrafficMetric::schema_fields_UPDATED_AT, $timestamp);
        $model->save();
    }

    private function isDuplicateBucketException(\Throwable $throwable): bool
    {
        $message = $throwable->getMessage();
        return \str_contains($message, 'SQLSTATE[23505]')
            || \str_contains($message, 'uk_bucket')
            || \str_contains($message, 'duplicate key value violates unique constraint');
    }

    /**
     * 内存压力时清理旧的 metrics 数据（SOLID: 单一职责）
     */
    private function cleanupOldMetrics(): void
    {
        try {
            $cutoffTs = \time() - 86400; // 保留 24 小时内的数据
            $deleted = $this->metricModel->clear()
                ->where(ServerTrafficMetric::schema_fields_BUCKET_TS, $cutoffTs, '<')
                ->delete()
                ->rowCount();

            if ($deleted > 0) {
                \error_log("[MetricsFlush] 留存清理：删除 {$deleted} 条超过 24h 的旧 metrics");
            }
        } catch (\Throwable $e) {
            // 忽略清理错误
        }
    }

    public function queryHistory(string $instance, int $fromTs, int $toTs, ?string $host = null, int $limit = 300): array
    {
        $query = $this->metricModel->clearQuery()
            ->where(ServerTrafficMetric::schema_fields_INSTANCE, $instance)
            ->where(ServerTrafficMetric::schema_fields_BUCKET_TS, $fromTs, '>=')
            ->where(ServerTrafficMetric::schema_fields_BUCKET_TS, $toTs, '<=')
            ->order(ServerTrafficMetric::schema_fields_BUCKET_TS, 'DESC')
            ->pagination(1, $limit);

        // BUG-188：聚合器每个事件双写 '*'（全局聚合）与具名 host 两行。无 host
        // 过滤时若把全部行交给消费侧按 bucket_ts 求和，每个请求被计两遍——
        // 面板总量恰为真实流量两倍。全局视图语义即 '*' 行（具名行之和），
        // 在数据侧收窄而非依赖每个消费方自己记得排除。
        $query->where(
            ServerTrafficMetric::schema_fields_HOST,
            ($host !== null && $host !== '') ? \strtolower($host) : '*'
        );

        return $query->select()->fetchArray();
    }
}
