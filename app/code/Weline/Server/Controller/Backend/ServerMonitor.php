<?php
declare(strict_types=1);

/**
 * Weline Server - 服务器监控控制器
 * 
 * 提供服务器监控首页、状态查看、攻击日志等功能
 * 
 * @author Aiweline
 * @email aiweline@qq.com
 */

namespace Weline\Server\Controller\Backend;

use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Security\AttackDetector;
use Weline\Server\Model\AttackLog;
use Weline\Server\Model\ServerStatusLog;
use Weline\Server\Service\Benchmark\ServerBenchmarkService;
use Weline\Server\Service\Control\BackendStatusService;
use Weline\Server\Service\Control\IpcControlGateway;
use Weline\Server\Service\HealthAllowCookieService;
use Weline\Server\Service\ServerInstanceManager;
use Weline\Server\Service\Security\AttackScanWarningAnalyzer;
use Weline\Server\Service\Telemetry\MetricsFlushScheduler;
use Weline\Server\Service\OptimizationGuideService;

/**
 * ServerMonitor - 服务器监控
 * 
 * 监控 Weline Server 运行状态、攻击日志等
 */
class ServerMonitor extends BackendController
{
    /**
     * 服务器状态日志模型
     */
    private ServerStatusLog $statusLog;
    
    /**
     * 攻击日志模型
     */
    private AttackLog $attackLog;
    
    /**
     * 优化指南服务
     */
    private OptimizationGuideService $guideService;
    private BackendStatusService $backendStatusService;
    private IpcControlGateway $ipcGateway;
    private ServerBenchmarkService $benchmarkService;
    private MetricsFlushScheduler $metricsFlushScheduler;
    private HealthAllowCookieService $healthAllowCookieService;
    private ServerInstanceManager $instanceManager;

    /**
     * 构造函数
     */
    public function __construct(
        ServerStatusLog $statusLog,
        AttackLog $attackLog,
        OptimizationGuideService $guideService,
        BackendStatusService $backendStatusService,
        IpcControlGateway $ipcGateway,
        ServerBenchmarkService $benchmarkService,
        MetricsFlushScheduler $metricsFlushScheduler,
        HealthAllowCookieService $healthAllowCookieService,
        ServerInstanceManager $instanceManager
    ) {
        $this->statusLog = $statusLog;
        $this->attackLog = $attackLog;
        $this->guideService = $guideService;
        $this->backendStatusService = $backendStatusService;
        $this->ipcGateway = $ipcGateway;
        $this->benchmarkService = $benchmarkService;
        $this->metricsFlushScheduler = $metricsFlushScheduler;
        $this->healthAllowCookieService = $healthAllowCookieService;
        $this->instanceManager = $instanceManager;
    }

    /**
     * BUG-184：监控页实例解析——请求实例无活体 Master 且全机恰有唯一活体实例时
     * 自动落到该实例。否则「server:start test」后用户打开监控页只会看到
     * instance=default 的全空面板，无任何线索（整机流量/历史全哑弹）。
     */
    private function resolveEffectiveInstance(string $requested): string
    {
        $requested = \trim($requested) !== '' ? \trim($requested) : 'default';
        try {
            $liveNames = $this->instanceManager->listInstanceNames();
        } catch (\Throwable) {
            return $requested;
        }
        if (\in_array($requested, $liveNames, true)) {
            return $requested;
        }
        if (\count($liveNames) === 1) {
            return (string)$liveNames[0];
        }
        return $requested;
    }
    
    /**
     * 设置“健康检查放行”Cookie，使当前浏览器在开发模式下可访问 /_wls/health?detail=1
     * 仅当已登录后台且 deploy=dev、env 中配置了 wls.health_cookie_secret 时生效。
     */
    public function getSetHealthAllowCookie(): array
    {
        return $this->healthAllowCookieService->issue();
    }

    /**
     * 监控首页
     */
    public function getIndex(): string
    {
        $instance = $this->resolveEffectiveInstance((string)$this->request->getGet('instance', 'default'));

        // 获取服务器实时状态
        $serverStatus = $this->guideService->getServerStatus();
        
        // 获取攻击统计
        $attackStats = $this->attackStatsWithWarnings((string)$instance, 7);
        
        // 获取最新状态日志
        $statusLogs = $this->statusLog->getLatestStatus($instance);
        
        // 获取服务器统计
        $serverStats = $this->statusLog->getStatistics($instance);
        
        $this->assign('instance', $instance);
        $this->assign('serverStatus', $serverStatus);
        $this->assign('attackStats', $attackStats);
        $this->assign('statusLogs', $statusLogs);
        $this->assign('serverStats', $serverStats);
        $this->assign('title', __('服务器监控'));
        
        // Master API 文档
        $this->assign('masterApiDocs', $this->getMasterApiDocs());
        $this->assign('benchmarkList', $this->benchmarkService->list(1, 10));
        
        return $this->fetch('index');
    }
    
    /**
     * API: 获取实时状态
     */
    public function getStatus(): array
    {
        $instance = $this->resolveEffectiveInstance((string)$this->request->getGet('instance', 'default'));
        $statusDto = $this->backendStatusService->getStatusDto((string)$instance, true);
        $traffic = $this->ipcGateway->command(
            (string)$instance,
            ControlMessage::ACTION_TELEMETRY_QUERY,
            '',
            ['instance' => (string)$instance, 'window_sec' => 300],
            4.0
        );
        
        return [
            'success' => true,
            'data' => [
                'server_status' => $this->guideService->getServerStatus(),
                'status_logs' => $this->statusLog->getLatestStatus($instance),
                'server_stats' => $this->statusLog->getStatistics($instance),
                'status_dto' => $statusDto['data'] ?? [],
                'traffic' => $traffic['data'] ?? [],
                'timestamp' => \time(),
            ],
        ];
    }

    public function postBenchmark(): array
    {
        $instance = (string)$this->request->getPost('instance', 'default');
        $target = (string)$this->request->getPost('target', '');
        $concurrency = (int)$this->request->getPost('concurrency', 100);
        $requests = (int)$this->request->getPost('requests', 5000);
        if ($target === '') {
            return [
                'success' => false,
                'message' => __('请先输入压测目标 URL，例如 http://127.0.0.1:9981/_wls/health。'),
            ];
        }
        $result = $this->benchmarkService->runAndStore($instance, $target, $concurrency, $requests);
        return [
            'success' => (bool)($result['success'] ?? false),
            'message' => (bool)($result['success'] ?? false) ? __('压测完成') : (string)($result['message'] ?? __('压测失败')),
            'data' => $result,
        ];
    }

    public function getBenchmarks(): array
    {
        $page = (int)$this->request->getGet('page', 1);
        $limit = (int)$this->request->getGet('limit', 20);
        return [
            'success' => true,
            'data' => $this->benchmarkService->list($page, $limit),
        ];
    }

    public function getBenchmarkDetail(): array
    {
        $id = (int)$this->request->getGet('id', 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => __('请传入有效的压测记录 ID。')];
        }
        $detail = $this->benchmarkService->detail($id);
        if ($detail === null) {
            return ['success' => false, 'message' => __('未找到对应的压测记录。')];
        }
        return ['success' => true, 'data' => $detail];
    }

    public function getTraffic(): array
    {
        $instance = $this->resolveEffectiveInstance((string)$this->request->getGet('instance', 'default'));
        $window = (int)$this->request->getGet('window_sec', 300);
        $host = (string)$this->request->getGet('host', '');
        $result = $this->ipcGateway->command(
            $instance,
            ControlMessage::ACTION_TELEMETRY_QUERY,
            '',
            ['instance' => $instance, 'window_sec' => $window, 'host' => $host],
            4.0
        );
        return [
            'success' => (bool)($result['success'] ?? false),
            'message' => (string)($result['message'] ?? ''),
            'data' => $result['data'] ?? [],
        ];
    }

    public function getTrafficHistory(): array
    {
        $instance = $this->resolveEffectiveInstance((string)$this->request->getGet('instance', 'default'));
        $host = (string)$this->request->getGet('host', '');
        $fromTs = (int)$this->request->getGet('from_ts', \time() - 3600);
        $toTs = (int)$this->request->getGet('to_ts', \time());
        return [
            'success' => true,
            'data' => $this->metricsFlushScheduler->queryHistory($instance, $fromTs, $toTs, $host ?: null),
        ];
    }
    
    /**
     * API: 获取攻击日志
     */
    public function getAttacks(): array
    {
        $instance = $this->request->getGet('instance', '');
        $limit = (int) $this->request->getGet('limit', 50);
        $page = (int) $this->request->getGet('page', 1);
        
        $attacks = $this->attackLog->getRecentAttacks($limit, $instance);
        $stats = $this->attackStatsWithWarnings((string)$instance, 7, $attacks);
        
        return [
            'success' => true,
            'data' => [
                'attacks' => $attacks,
                'statistics' => $stats,
                'page' => $page,
                'limit' => $limit,
                'total' => $stats['total_attacks'],
            ],
        ];
    }
    
    /**
     * API: 获取攻击统计
     */
    public function getAttackStats(): array
    {
        $instance = $this->request->getGet('instance', '');
        $days = (int) $this->request->getGet('days', 7);
        
        return [
            'success' => true,
            'data' => $this->attackStatsWithWarnings((string)$instance, $days),
        ];
    }
    
    /**
     * API: 获取 Worker 状态历史
     */
    public function getWorkerHistory(): array
    {
        $instance = $this->request->getGet('instance', 'default');
        $limit = (int) $this->request->getGet('limit', 100);
        
        return [
            'success' => true,
            'data' => $this->statusLog->getStatusHistory(
                $instance,
                ServerStatusLog::PROCESS_TYPE_WORKER,
                $limit
            ),
        ];
    }
    
    /**
     * 攻击日志页面
     */
    public function getAttackLog(): string
    {
        $instance = $this->request->getGet('instance', '');
        $page = (int) $this->request->getGet('page', 1);
        $limit = (int) $this->request->getGet('limit', 50);
        
        $attacks = $this->attackLog->clearQuery();
        
        if ($instance) {
            $attacks->where(AttackLog::schema_fields_INSTANCE, $instance);
        }
        
        $total = $attacks->count();
        
        $attacks = $attacks->clearQuery();
        if ($instance) {
            $attacks->where(AttackLog::schema_fields_INSTANCE, $instance);
        }
        
        $list = $attacks
            ->order(AttackLog::schema_fields_CREATED_AT, 'DESC')
            ->pagination($page, $limit)
            ->select()
            ->fetchArray();
        
        $this->assign('attacks', $list);
        $this->assign('instance', $instance);
        $this->assign('page', $page);
        $this->assign('limit', $limit);
        $this->assign('total', $total);
        $this->assign('totalPages', \ceil($total / $limit));
        $this->assign('attackStats', $this->attackStatsWithWarnings((string)$instance, 7, \is_array($list) ? $list : []));
        $this->assign('title', __('攻击日志'));
        
        return $this->fetch('attack-log');
    }
    
    /**
     * API 文档页面
     */
    public function getApiDoc(): string
    {
        $this->assign('apiDocs', $this->getMasterApiDocs());
        $this->assign('title', __('WLS API 文档'));
        return $this->fetch('api-doc');
    }
    
    /**
     * 获取 Master API 文档
     */
    private function getMasterApiDocs(): array
    {
        return [
            [
                'category' => __('健康检查'),
                'apis' => [
                    [
                        'name' => __('基础健康检查'),
                        'method' => 'GET',
                        'path' => '/_wls/health',
                        'description' => __('返回 Worker 基础健康状态'),
                        'response' => '{"status":"healthy","worker_id":0}',
                    ],
                    [
                        'name' => __('详细健康检查'),
                        'method' => 'GET',
                        'path' => '/_wls/health?detail=1',
                        'description' => __('返回 Worker 详细状态信息，包括内存、请求数、连接数等'),
                        'response' => '{"status":"healthy","instance":"default","worker_id":0,"port":9981,"connections":5,"active_requests":1,"total_requests":1234,"memory_usage":12345678,"memory_peak":23456789,"uptime":3600,"php_version":"8.4.0","ssl":false,"timestamp":1234567890}',
                    ],
                ],
            ],
            [
                'category' => __('进程管理'),
                'apis' => [
                    [
                        'name' => __('优雅停止'),
                        'method' => 'POST',
                        'path' => '/_wls/shutdown',
                        'description' => __('优雅停止当前 Worker 进程（仅本地访问）'),
                        'response' => '{"status":"shutdown"}',
                    ],
                    [
                        'name' => __('热重载'),
                        'method' => 'POST',
                        'path' => '/_wls/reload',
                        'description' => __('触发代码热重载（仅本地访问）'),
                        'response' => '{"status":"reloading"}',
                    ],
                ],
            ],
            [
                'category' => __('状态查询'),
                'apis' => [
                    [
                        'name' => __('Dispatcher 状态'),
                        'method' => 'GET',
                        'path' => '/_wls/dispatcher/status',
                        'description' => __('获取 Dispatcher 分流器状态（仅显式兼容/诊断拓扑）'),
                        'response' => '{"status":"running","workers":[...],"connections":10}',
                    ],
                    [
                        'name' => __('Workers 列表'),
                        'method' => 'GET',
                        'path' => '/_wls/workers',
                        'description' => __('获取所有 Worker 进程列表'),
                        'response' => '{"workers":[{"id":0,"port":9981,"pid":1234,"status":"running"},...]}',
                    ],
                ],
            ],
            [
                'category' => __('调试工具'),
                'apis' => [
                    [
                        'name' => __('请求回显'),
                        'method' => 'GET/POST',
                        'path' => '/_wls/echo',
                        'description' => __('回显请求信息，用于调试'),
                        'response' => '{"method":"GET","uri":"/","headers":{...},"body":"..."}',
                    ],
                    [
                        'name' => __('内存缓存状态'),
                        'method' => 'GET',
                        'path' => '/_wls/cache/status',
                        'description' => __('获取 WLS 内存缓存状态'),
                        'response' => '{"enabled":true,"entries":100,"memory":"10MB"}',
                    ],
                ],
            ],
        ];
    }
    
    /**
     * API: 清理过期日志
     */
    public function postCleanupLogs(): array
    {
        $statusDays = (int) $this->request->getPost('status_days', 7);
        $attackDays = (int) $this->request->getPost('attack_days', 30);
        
        $statusCleaned = $this->statusLog->cleanupOldLogs($statusDays);
        $attackCleaned = $this->attackLog->cleanupOldLogs($attackDays);
        
        return [
            'success' => true,
            'message' => __('日志清理完成'),
            'data' => [
                'status_logs_cleaned' => $statusCleaned,
                'attack_logs_cleaned' => $attackCleaned,
            ],
        ];
    }

    #[Acl(
        'Weline_Server::wls_panel_security_advanced_rules',
        'WLS 高级安全规则',
        'settings',
        '查看 WLS 高级安全规则',
        'Weline_Backend::system_service_group',
        accessMode: Acl::ACCESS_MODE_READ
    )]
    public function getSecurityRules(): string
    {
        $state = AttackDetector::getInstance()->getRulesState();
        $this->assign('rulesJson', \json_encode($state['rules'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->assign('rulesGeneration', $state['generation']);
        $this->assign('rulesDigest', $state['digest']);
        $this->assign('title', __('安全规则'));
        return $this->fetch('security-rules');
    }

    #[Acl(
        'Weline_Server::wls_panel_security_advanced_rules_save',
        '保存 WLS 高级安全规则',
        'check',
        '保存 WLS 高级安全规则',
        'Weline_Backend::system_service_group',
        accessMode: Acl::ACCESS_MODE_EDIT
    )]
    public function postSaveSecurityRules(): array
    {
        try {
            $body = $this->request->getBodyParams(true);
            if (!\is_array($body)) {
                $body = [];
            }
            $rulesRaw = $body['rules'] ?? $this->request->getPost('rules', '');
            if (\is_string($rulesRaw)) {
                $decoded = \json_decode($rulesRaw, true);
                if (!\is_array($decoded)) {
                    throw new \InvalidArgumentException((string)__('规则 JSON 格式不正确'));
                }
                $rules = $decoded;
            } elseif (\is_array($rulesRaw)) {
                $rules = $rulesRaw;
            } else {
                throw new \InvalidArgumentException((string)__('规则数据不能为空'));
            }
            $expectedGenerationRaw = $body['expected_generation']
                ?? $this->request->getPost('expected_generation', null);
            $expectedDigest = \trim((string)($body['expected_digest']
                ?? $this->request->getPost('expected_digest', '')));
            if (\is_int($expectedGenerationRaw)) {
                $expectedGeneration = $expectedGenerationRaw;
            } elseif (\is_string($expectedGenerationRaw) && \ctype_digit($expectedGenerationRaw)) {
                $expectedGeneration = (int)$expectedGenerationRaw;
            } else {
                throw new \InvalidArgumentException((string)__('规则版本已缺失，请刷新页面后重试。'));
            }
            $commit = AttackDetector::getInstance()->updateRules(
                $rules,
                $expectedGeneration,
                $expectedDigest,
            );
            return [
                'success' => true,
                'message' => !empty($commit['notification_pending'])
                    ? __('安全规则已提交，但外部同步通知仍待重试。')
                    : __('安全规则已保存'),
                'data' => [
                    'generation' => $commit['generation'],
                    'digest' => $commit['digest'],
                    'notification_pending' => (bool)($commit['notification_pending'] ?? false),
                ],
            ];
        } catch (\Throwable $throwable) {
            return [
                'success' => false,
                'message' => __('保存失败：%{1}', $throwable->getMessage()),
            ];
        }
    }

    /**
     * @param list<array<string, mixed>> $recentRows
     * @return array<string, mixed>
     */
    private function attackStatsWithWarnings(string $instance, int $days, array $recentRows = []): array
    {
        $stats = $this->attackLog->getStatistics($instance, $days);
        if ($recentRows === []) {
            $recentRows = $this->attackLog->getRecentAttacks(80, $instance);
        }

        return ObjectManager::getInstance(AttackScanWarningAnalyzer::class)
            ->enrichStatistics($stats, $recentRows);
    }
}
