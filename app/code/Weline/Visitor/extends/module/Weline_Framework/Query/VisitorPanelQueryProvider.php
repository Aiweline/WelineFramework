<?php

declare(strict_types=1);

namespace Weline\Visitor\Extends\Module\Weline_Framework\Query;

use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;
use Weline\Visitor\Model\AbTest;
use Weline\Visitor\Model\Pixel;
use Weline\Visitor\Service\EventDictionaryService;
use Weline\Visitor\Service\PixelHotBufferService;
use Weline\Visitor\Service\PixelMarkerAuditService;
use Weline\Visitor\Service\VisitorAnalyticsWorkerService;
use Weline\Visitor\Service\VisitorTrackingConfig;

/**
 * weline 面板「访问事件」Tab 专用 BinQuery QueryProvider（provider = visitor_panel）。
 *
 * 鉴权由 AbstractPanelQueryProvider 穿章校验完成；内部直调 Visitor Service / Model，
 * 返回干净可 JSON 序列化的数据数组，不经过 HTTP REST 或内联脚本。
 */
class VisitorPanelQueryProvider extends AbstractPanelQueryProvider
{
    public function getProviderName(): string
    {
        return 'visitor_panel';
    }

    protected function getProviderTitle(): string
    {
        return 'Visitor 访问事件面板接口';
    }

    protected function getProviderModule(): string
    {
        return 'Weline_Visitor';
    }

    protected function panelOperations(): array
    {
        $filterParams = [
            ['name' => 'websiteId', 'type' => 'int', 'required' => false],
            ['name' => 'website_id', 'type' => 'int', 'required' => false],
            ['name' => 'startDate', 'type' => 'string', 'required' => false],
            ['name' => 'endDate', 'type' => 'string', 'required' => false],
            ['name' => 'pagePath', 'type' => 'string', 'required' => false],
            ['name' => 'period', 'type' => 'string', 'required' => false],
            ['name' => 'interval', 'type' => 'int', 'required' => false],
            ['name' => 'hours', 'type' => 'int', 'required' => false],
            ['name' => 'days', 'type' => 'int', 'required' => false],
            ['name' => 'status', 'type' => 'string', 'required' => false],
            ['name' => 'format', 'type' => 'string', 'required' => false],
        ];
        $websiteParams = [
            ['name' => 'websiteId', 'type' => 'int', 'required' => false],
            ['name' => 'website_id', 'type' => 'int', 'required' => false],
        ];

        return [
            'analyticsReport' => [
                'description' => '访问事件综合统计报告（支持 pagePath 页面范围收窄）',
                'mode' => 'read',
                'params' => $filterParams,
            ],
            'analyticsDashboard' => [
                'description' => '实时大屏窗口统计',
                'mode' => 'read',
                'params' => $filterParams,
            ],
            'analyticsBusinessValue' => [
                'description' => '商业价值按周期统计',
                'mode' => 'read',
                'params' => $filterParams,
            ],
            'analyticsChangePercentage' => [
                'description' => '数据变化百分比',
                'mode' => 'read',
                'params' => $filterParams,
            ],
            'analyticsDailyComparison' => [
                'description' => '每日对比分析',
                'mode' => 'read',
                'params' => $filterParams,
            ],
            'analyticsAbTest' => [
                'description' => 'A/B 测试对比数据',
                'mode' => 'read',
                'params' => array_merge($websiteParams, [
                    ['name' => 'testId', 'type' => 'string', 'required' => false],
                    ['name' => 'variant', 'type' => 'string', 'required' => false],
                ]),
            ],
            'analyticsAbTestList' => [
                'description' => 'A/B 测试配置列表',
                'mode' => 'read',
                'params' => array_merge($websiteParams, [
                    ['name' => 'status', 'type' => 'string', 'required' => false],
                ]),
            ],
            'analyticsExport' => [
                'description' => '导出访客分析数据（CSV 内容或元数据）',
                'mode' => 'read',
                'params' => $filterParams,
            ],
            'pixelBufferStats' => [
                'description' => 'Pixel 热缓冲状态',
                'mode' => 'read',
                'params' => $websiteParams,
            ],
            'pixelBufferFlush' => [
                'description' => '刷写 Pixel 热缓冲',
                'mode' => 'write',
                'params' => [
                    ['name' => 'force', 'type' => 'bool', 'required' => false],
                    ['name' => 'limit', 'type' => 'int', 'required' => false],
                ],
            ],
            'auditPixelMarkers' => [
                'description' => '一键巡检已发布页 Pixel 标记齐全度',
                'mode' => 'write',
                'params' => array_merge($websiteParams, [
                    ['name' => 'force', 'type' => 'bool', 'required' => false],
                ]),
            ],
            'getPixelAuditReport' => [
                'description' => '最近一次 Pixel 标记巡检报告',
                'mode' => 'read',
                'params' => $websiteParams,
            ],
            'getPixelChannelStatus' => [
                'description' => 'GTM / GA4 通道与最近巡检状态',
                'mode' => 'read',
                'params' => $websiteParams,
            ],
            'getEventDictionary' => [
                'description' => 'Weline 与 GA4 事件字典',
                'mode' => 'read',
                'params' => $websiteParams,
            ],
            'analyticsAbTestCreate' => [
                'description' => '创建 A/B 测试配置',
                'mode' => 'write',
                'params' => [
                    ['name' => 'testId', 'type' => 'string', 'required' => false],
                    ['name' => 'name', 'type' => 'string', 'required' => false],
                    ['name' => 'websiteId', 'type' => 'int', 'required' => false],
                    ['name' => 'description', 'type' => 'string', 'required' => false],
                    ['name' => 'status', 'type' => 'string', 'required' => false],
                    ['name' => 'startDate', 'type' => 'string', 'required' => false],
                    ['name' => 'endDate', 'type' => 'string', 'required' => false],
                    ['name' => 'variantA', 'type' => 'array', 'required' => false],
                    ['name' => 'variantB', 'type' => 'array', 'required' => false],
                    ['name' => 'trafficSplit', 'type' => 'string', 'required' => false],
                ],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        try {
            return match ($operation) {
                'analyticsReport' => $this->reportData($params),
                'analyticsDashboard' => Pixel::getDashboardData(
                    $this->resolveWebsiteId($params),
                    $this->resolveInterval($params),
                    $this->boundedInt($params['hours'] ?? null, 24, 1, 720)
                ),
                'analyticsBusinessValue' => $this->businessValueData($params),
                'analyticsChangePercentage' => Pixel::getChangePercentageData(
                    $this->resolveWebsiteId($params),
                    $this->resolveInterval($params),
                    $this->boundedInt($params['hours'] ?? null, 24, 1, 720)
                ),
                'analyticsDailyComparison' => Pixel::getDailyComparisonData(
                    $this->resolveWebsiteId($params),
                    $this->boundedInt($params['days'] ?? null, 7, 1, 365)
                ),
                'analyticsAbTest' => $this->abTestData($params),
                'analyticsAbTestList' => $this->abTestListData($params),
                'analyticsExport' => $this->unwrapWorkerResult(
                    ObjectManager::getInstance(VisitorAnalyticsWorkerService::class)->export($params)
                ),
                'pixelBufferStats' => ObjectManager::getInstance(PixelHotBufferService::class)->stats(),
                'pixelBufferFlush' => ObjectManager::getInstance(PixelHotBufferService::class)->flushDue(
                    (bool)($params['force'] ?? false),
                    (int)($params['limit'] ?? 0)
                ),
                'auditPixelMarkers' => ObjectManager::getInstance(PixelMarkerAuditService::class)->audit(
                    $this->resolveWebsiteId($params),
                    \array_key_exists('force', $params) ? (bool)$params['force'] : true
                ),
                'getPixelAuditReport' => (
                    ObjectManager::getInstance(PixelMarkerAuditService::class)
                        ->getLatestReport($this->resolveWebsiteId($params)) ?? []
                ),
                'getPixelChannelStatus' => $this->channelStatusData($params),
                'getEventDictionary' => ObjectManager::getInstance(EventDictionaryService::class)->listForPanel(),
                'analyticsAbTestCreate' => $this->unwrapWorkerResult(
                    ObjectManager::getInstance(VisitorAnalyticsWorkerService::class)->abTestCreate($params)
                ),
                default => ['success' => false, 'code' => 400, 'message' => 'Unsupported panel operation: ' . $operation],
            };
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'code' => 500,
                'message' => $e->getMessage(),
            ];
        }
    }

    private function resolveWebsiteId(array $params): int
    {
        foreach (['websiteId', 'website_id'] as $key) {
            if (isset($params[$key]) && $params[$key] !== '') {
                return (int)$params[$key];
            }
        }

        try {
            return (int)(WelineEnv::getWebsiteId() ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function resolveInterval(array $params): int
    {
        $interval = (int)($params['interval'] ?? 10);

        return \in_array($interval, [10, 30], true) ? $interval : 10;
    }

    private function boundedInt(mixed $value, int $default, int $min, int $max): int
    {
        $int = \is_numeric($value) ? (int)$value : $default;

        return \max($min, \min($max, $int));
    }

    /**
     * 与原 Analytics::getReport() 一致，支持 pagePath 页面范围收窄与 scope 标记。
     *
     * @return array<string, mixed>
     */
    private function reportData(array $params): array
    {
        $websiteId = $this->resolveWebsiteId($params);
        $pagePath = \trim((string)($params['pagePath'] ?? ''));
        if ($pagePath !== '' && ($pagePath[0] ?? '') !== '/') {
            $pagePath = '/' . \ltrim($pagePath, '/');
        }
        $pagePath = \str_replace(['%', '_'], '', $pagePath);
        if (\strlen($pagePath) > 512) {
            $pagePath = \substr($pagePath, 0, 512);
        }

        $startDate = \trim((string)($params['startDate'] ?? ''));
        $endDate = \trim((string)($params['endDate'] ?? ''));
        if ($startDate === '' || $endDate === '') {
            $endDate = \date('Y-m-d 23:59:59');
            $startDate = \date('Y-m-d 00:00:00', \strtotime('-30 days'));
        }

        $applyCommonFilters = static function ($model) use ($websiteId, $startDate, $endDate, $pagePath) {
            $model->where(Pixel::schema_fields_WEBSITE_ID, $websiteId);
            $model->where(Pixel::schema_fields_CREATED_AT, $startDate, '>=');
            $model->where(Pixel::schema_fields_CREATED_AT, $endDate, '<=');
            if ($pagePath !== '') {
                $model->where(Pixel::schema_fields_URL, '%' . $pagePath . '%', 'like');
            }

            return $model;
        };

        $summary = Pixel::getWebsiteSummary($websiteId);
        $dailyStats = Pixel::getBusinessValueByPeriod($websiteId, 'daily', $startDate, $endDate);
        $eventModel = $applyCommonFilters(
            w_obj(Pixel::class)->reset()
                ->fields(Pixel::schema_fields_EVENT)
                ->group(Pixel::schema_fields_EVENT)
        );
        $eventResult = $eventModel->select()->fetchArray();
        $eventList = \array_column($eventResult, Pixel::schema_fields_EVENT);

        $eventStats = [];
        foreach ($eventList as $event) {
            $eventModel = $applyCommonFilters(
                w_obj(Pixel::class)->reset()
                    ->where(Pixel::schema_fields_EVENT, $event)
            );
            $eventStats[$event] = (int)$eventModel->count();
        }
        \arsort($eventStats);
        $topEvents = \array_slice($eventStats, 0, 10, true);

        if ($pagePath !== '') {
            $rangeModel = $applyCommonFilters(w_obj(Pixel::class)->reset());
            $timeRangeStats = [
                'website_id' => $websiteId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'page_path' => $pagePath,
                'total_count' => (int)$rangeModel->count(),
                'events' => $eventStats,
                'event_list' => $eventList,
            ];
        } else {
            $timeRangeStats = Pixel::getWebsiteStatsByDateRange($websiteId, $startDate, $endDate);
        }

        return [
            'summary' => $summary,
            'daily_stats' => $dailyStats,
            'event_stats' => $eventStats,
            'top_events' => $topEvents,
            'time_range_stats' => $timeRangeStats,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'website_id' => $websiteId,
            'page_path' => $pagePath !== '' ? $pagePath : null,
            'scope' => $pagePath !== '' ? 'page' : 'website',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function businessValueData(array $params): array
    {
        $period = (string)($params['period'] ?? 'daily');
        $allowedPeriods = ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'];
        if (!\in_array($period, $allowedPeriods, true)) {
            return [
                'success' => false,
                'code' => 400,
                'message' => (string)__('时间维度参数错误，支持：%{1}', [\implode(', ', $allowedPeriods)]),
            ];
        }
        $startDate = isset($params['startDate']) && $params['startDate'] !== '' ? (string)$params['startDate'] : null;
        $endDate = isset($params['endDate']) && $params['endDate'] !== '' ? (string)$params['endDate'] : null;

        return Pixel::getBusinessValueByPeriod($this->resolveWebsiteId($params), $period, $startDate, $endDate);
    }

    /**
     * @return array<string, mixed>
     */
    private function abTestData(array $params): array
    {
        $testId = \trim((string)($params['testId'] ?? ''));
        if ($testId === '') {
            return ['success' => false, 'code' => 400, 'message' => '测试ID不能为空'];
        }
        $variant = isset($params['variant']) && $params['variant'] !== '' ? (string)$params['variant'] : null;

        return Pixel::getAbTestData($this->resolveWebsiteId($params), $testId, $variant);
    }

    /**
     * @return array<string, mixed>
     */
    private function abTestListData(array $params): array
    {
        $websiteId = $this->resolveWebsiteId($params);
        $status = \trim((string)($params['status'] ?? ''));
        $model = w_obj(AbTest::class)->reset();
        if ($websiteId > 0) {
            $model->where(AbTest::schema_fields_WEBSITE_ID, $websiteId);
        }
        if ($status !== '') {
            $model->where(AbTest::schema_fields_STATUS, $status);
        }
        $tests = $model->select()->fetchArray();

        return [
            'tests' => $tests,
            'count' => \count($tests),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function channelStatusData(array $params): array
    {
        $websiteId = $this->resolveWebsiteId($params);
        $trackingConfig = ObjectManager::getInstance(VisitorTrackingConfig::class);
        $config = $trackingConfig->getRuntimeConfig();
        $report = ObjectManager::getInstance(PixelMarkerAuditService::class)->getLatestReport($websiteId);

        return [
            'website_id' => $websiteId,
            'dict_version' => (string)($config['dictVersion'] ?? ''),
            'gtm' => $config['gtm'] ?? [],
            'ga4' => $config['ga4'] ?? [],
            'forwarding' => [
                'gtm' => !empty($config['forwarders']['gtm']['enabled']),
                'ga4' => !empty($config['forwarders']['ga4']['enabled']),
                'exclude_local' => !empty($config['trafficRules']['excludeLocalForwarding']),
                'consent' => !empty($config['consent']['enabled']),
            ],
            'last_audit' => $report ? [
                'generated_at' => $report['generated_at'] ?? null,
                'expired_at' => $report['expired_at'] ?? null,
                'stale' => !empty($report['stale']),
                'summary' => $report['summary'] ?? null,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrapWorkerResult(array $result): array
    {
        $code = (int)($result['code'] ?? 200);
        if ($code !== 200 || ($result['success'] ?? true) === false) {
            return [
                'success' => false,
                'code' => $code,
                'message' => (string)($result['message'] ?? $result['msg'] ?? 'Visitor operation failed'),
            ];
        }

        $data = $result['data'] ?? [];
        if (\is_array($data)) {
            return $data;
        }

        return ['data' => $data];
    }
}
