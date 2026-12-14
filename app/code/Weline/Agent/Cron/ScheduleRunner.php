<?php
declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Cron\CronTaskInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentDetachedTurn;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Model\AgentScheduleLog;
use Weline\Agent\Service\AgentEngine;
use Weline\Agent\Service\AgentLedgerService;
use Weline\Agent\Service\AgentMonitorService;
use Weline\Agent\Service\ChatSessionManager;
use Weline\Agent\Service\Detached\DetachedTurnQueue;
use Weline\Agent\Service\PermissionValidator;
use Weline\Agent\Service\SkillPackageManager;
use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 调度任务执行器
 *
 * 定时检查并执行到期的 智能体调度任务
 */
class ScheduleRunner implements CronTaskInterface
{
    public function __construct(
        private readonly AgentSchedule $scheduleModel,
        private readonly AgentScheduleLog $logModel,
        private readonly AgentRole $roleModel,
        private readonly AgentEngine $agentEngine,
        private readonly ?ChatSessionManager $sessionManager = null,
    ) {}

    public function name(): string
    {
        return '智能体调度任务执行器';
    }

    public function execute_name(): string
    {
        return 'agent_schedule_runner';
    }

    public function tip(): string
    {
        return '检查并执行到期的 智能体调度任务';
    }

    public function cron_time(): string
    {
        return '*/5 * * * *'; // 5 分钟检查一次，避免每分钟付一次框架冷启动
    }

    public function execute(): string
    {
        $this->reapStaleLogs();

        $now = time();
        $executed = 0;
        $failed = 0;

        // 查找到期的任务
        // 逐条调用 getId()/getContext()，必须对象化。
        $schedules = $this->scheduleModel->reset()
            ->where(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED)
            ->where(AgentSchedule::schema_fields_NEXT_RUN_AT, $now, '<=')
            ->limit(10) // 每次最多执行 10 个任务
            ->select()
            ->fetch()
            ->toModels();

        foreach ($schedules as $schedule) {
            $logId = null;
            // BUG-289：finally 引用必须循环头预初始化——角色不存在等早抛路径
            // 在赋值点之前出 try，未定义变量读取在 PHP8 是 warning
            $machineSession = null;
            $scheduleId = (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID);

            // BUG-65 并发护栏：同一调度存在未僵死的 running 日志时跳过——
            // 上轮还在跑（LLM 挂起/长任务），绝不允许并发叠加（2026-11-28 实证
            // 单调度 10+ 并发执行，成本炸弹）。僵死行由 reapStaleLogs 归一后解锁。
            if ($this->hasLiveRun($scheduleId)) {
                continue;
            }

            try {
                // 创建执行日志（clone：$this->logModel 被 reapStaleLogs 逐行 load 过，
                // 直接复用其主键残留会把 INSERT 污染成 UPDATE）
                $log = clone $this->logModel;
                $log->setData(AgentScheduleLog::schema_fields_SCHEDULE_ID, $scheduleId);
                $log->setData(AgentScheduleLog::schema_fields_STATUS, AgentScheduleLog::STATUS_RUNNING);
                $log->setData(AgentScheduleLog::schema_fields_STARTED_AT, time());
                $log->setContextSnapshot($schedule->getContext());
                $log->save();
                $logId = $log->getId();

                // BUG-65 核心修复：拿到任务立即推进 next_run_at。
                // 原语义是执行完成后 recordRun 才推进——runner 进程中途被杀（fpm 超时/崩溃）
                // next_run_at 永留过去，cron 每 tick 判定到期再次拉起，构成无界复活风暴
                // （2026-11-28 实证 schedule#6 每 5 分钟叠加一个并发执行）。占位语义：
                // 本轮已领取，下一轮排期从领取时刻起算——失败/崩溃都等下一周期，不在同 tick 复活。
                $schedule->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, $schedule->calculateNextRun());
                $schedule->save();

                // 获取角色
                $role = $this->roleModel->load($schedule->getData(AgentSchedule::schema_fields_ROLE_ID));
                if (!$role->getId()) {
                    throw new \RuntimeException('角色不存在');
                }

                $context = $schedule->getContext();
                $prompt = (string)$schedule->getData(AgentSchedule::schema_fields_PROMPT);

                // BUG-289 会话生命周期闭环：调度执行前显式建「机器会话」并持有引用——
                // 原实现 execute(null) 引擎内部创建随机 context 会话后引用即丢，
                // 每跑一次造一个永驻 active 的孤儿会话（实证 e2e-schedule#3 一个
                // 调度 1290 个会话、全表 2600+ 活跃会话 98% 是机器产垃圾）。
                // 闭环语义：每轮新会话（不复用——复用会把无关轮次历史灌进 prompt
                // 烧费且无界膨胀），回合结束（成败均计）即归档入生命周期管道
                // （归档可见可查，90 天后 GC 物理清理），active 池保持「活物」语义。
                $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
                try {
                    $machineSession = $sm->createSession(
                        $role,
                        AgentChatSession::CHANNEL_WEB,
                        '',
                        ['machine' => true, 'schedule_id' => $scheduleId],
                        ['project_id' => (int)($context['project_id'] ?? 0)]
                    );
                } catch (\Throwable) {
                    // 建会话失败不阻断调度本体——引擎内部会自建（退化为旧行为）
                }

                // 监控类调度：注入 AgentMonitorService 真实统计摘要（总控日报素材）
                $monitorDigest = null;
                if (!empty($context['monitor_digest'])) {
                    try {
                        $monitorDigest = ObjectManager::getInstance(AgentMonitorService::class)->dailyDigest();
                        $prompt .= "\n\n【监控数据（真实统计，直接引用）】\n"
                            . json_encode($monitorDigest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                            // BUG-315（2026-12-03 R194）：alerts 数组内每条告警已被监控系统自动落账为
                            // monitor_alert 轨迹（[监控告警]），总控复读同一事实收割出的 [总控告警]
                            // 是纯重复噪声（12-03 实证：09:00 失败率告警 09:07 被原样复读第二遍）。
                            // 总控的价值在判断与升级，不在复述——此处纪律前置钉死。
                            . "\n\n【告警纪律（硬）】alerts 数组中的每条告警已被系统自动记录为监控告警轨迹，不要重复播报——"
                            . "仅为以下两种情况输出 ALERT 标记：①数据中发现的全新异常（alerts 之外的趋势恶化、异常模式、隐蔽风险）"
                            . "②已有告警的严重度升级判断（须附新证据或处置建议，不得原样复述数字）。"
                            // BUG-322（2026-12-03 R197）：日报双账+归属错配——日报全文已由调度器
                            // 自动落账组织轨迹（monitor_report，团队页轨迹可见），总控未被教学
                            // 而自行 deliverable_register，project 维度 schema 逼迫组织级日报
                            // 错挂到随手猜的项目（sess2722 实证：错挂 project_id=5 并自述
                            // 「日报属于组织级监控，登记到框架智能体·自改进项目」——双账+污染
                            // 该项目交付物台账）。产物归属纪律与告警纪律同族：机器已做的账，
                            // 角色不要重复做。
                            . "\n\n【产物纪律（硬）】日报全文已由调度器自动落账组织监控轨迹（monitor_report），"
                            . "禁止调用 deliverable_register 重复登记——deliverable 台账是项目维度的，"
                            . "组织级日报不属于任何项目。你的唯一产出是日报文本本身。";
                    } catch (\Throwable) {
                    }
                }

                // 执行任务（schedule/monitor 归属记账）
                // BUG-232（2026-12-01 R122 立法）：调度回合必须显式 unattended=true——
                // ScheduleRunner 是 AgentEngine::execute 直调路径中唯一漏传无人值守
                // 标记的入口（FlowRunner 节点已传、AgentRuntimeService 按 CHANNEL_AGENT
                // 推断、AdminService 后台控制台真有人值守正确地不传）。漏传的连锁恶果：
                // ①BUG-228 记忆提取语义闸（unattended 硬豁免）对本路径从未生效——
                // sess2688 实证机器调度会话照常烧提取 LLM 调用再返回空集，纯浪费；
                // ②引擎层 unattended→auto_approve_tools 联动同样落空，调度会话内
                // 危险工具审批对端无人必超时（BUG-100 同族病灶另一入口）。
                // 脱壳调度（2026-12-11）：到点回合优先入队交给在线 worker；宽限期无 worker
                // 认领则作废回合并回退服务器执行（默认脱壳但不破坏无人值守的调度）。
                $detached = null;
                if ($this->detachedScheduleEnabled()) {
                    $detached = $this->tryDetachedTurn($schedule, $role, $machineSession, $prompt);
                }
                if ($detached !== null && ($detached['status'] ?? '') === 'done') {
                    $result = new \Weline\Ai\Agent\AgentResult(
                        content: (string)($detached['output'] ?? ''),
                        success: true,
                        agentCode: (string)$role->getData(AgentRole::schema_fields_CODE)
                    );
                } elseif ($detached !== null) {
                    throw new \RuntimeException('脱壳调度回合失败：' . ((string)($detached['error'] ?? '') !== '' ? (string)$detached['error'] : (string)$detached['status']));
                } else {
                    $result = $this->agentEngine->execute(
                        $prompt,
                        $role,
                        $machineSession,
                        null,
                        [
                            'unattended' => true,
                            'usage_ref' => ['type' => 'schedule', 'id' => (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID)],
                        ]
                    );
                }

                // 引擎返回失败结果（AgentResult::failure）时按失败记账，错误原因落日志
                if (empty($result->success)) {
                    throw new \RuntimeException('智能体执行失败：' . (string)($result->error ?: '未知错误'));
                }

                // 监控类调度：产出落 monitor_report 轨迹 + <!--ALERT:...--> 收割为 monitor_alert
                if ($monitorDigest !== null) {
                    try {
                        $ledger = ObjectManager::getInstance(AgentLedgerService::class);
                        $ledger->track('monitor_report', [
                            'project_id' => 0,
                            'ref_type' => 'schedule',
                            'ref_id' => (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID),
                            'actor_role_id' => (int)$role->getId(),
                            'actor_agent_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                            'summary' => '总控日报：' . (string)$schedule->getData(AgentSchedule::schema_fields_NAME),
                            'payload' => [
                                'schedule_id' => (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID),
                                'content' => mb_substr((string)$result->content, 0, 4000),
                            ],
                        ]);
                        $this->harvestMonitorAlerts((string)$result->content, $ledger);
                    } catch (\Throwable) {
                    }
                }

                // 更新日志
                $log->markSuccess($result->content);
                $log->save();

                // 更新任务状态
                $schedule->recordRun(true);
                $schedule->save();

                $executed++;

            } catch (\Throwable $e) {
                $failed++;

                // 更新日志（clone：共享实例主键污染风险同 reap）
                if ($logId) {
                    $log = (clone $this->logModel)->load($logId);
                    if ($log->getId()) {
                        $log->markFailed($e->getMessage());
                        $log->save();
                    }
                }

                // 更新任务失败计数
                $schedule->recordRun(false);
                $schedule->save();
            } finally {
                // BUG-289 生命周期闭环：成败均归档——归档≠丢弃（归档视图可查，
                // 历史/产物全保留，90 天后 GC 才物理清理）。本轮日志 schedule_log
                // 已落盘，会话本体是过程工件非用户资产。归档失败不阻断后续调度。
                if ($machineSession !== null) {
                    try {
                        // 新鲜重载再归档——回合内引擎多次 save() 过该对象，
                        // 直接归档内存快照可能携带过时字段回写
                        $fresh = $sm->getSession((int)$machineSession->getId());
                        if ($fresh !== null) {
                            $sm->archiveSession($fresh);
                        }
                    } catch (\Throwable) {
                    }
                }
            }
        }

        return "执行完成: {$executed} 成功, {$failed} 失败";
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 30;
    }

    /**
     * 收割孤儿执行日志：进程在 markSuccess/markFailed 前死亡（fatal/超时杀）
     * 会留下永久 running 行。started_at 超过 2 小时视为僵死（单次执行含
     * LLM 调用远短于此），归一为 failed，与正常失败同路径。
     */
    private function reapStaleLogs(): void
    {
        try {
            $staleBefore = time() - 7200;
            $rows = $this->logModel->reset()
                ->where(AgentScheduleLog::schema_fields_STATUS, AgentScheduleLog::STATUS_RUNNING)
                ->where(AgentScheduleLog::schema_fields_STARTED_AT, $staleBefore, '<')
                ->limit(200)
                ->select()
                ->fetch()
                ->toArray();
            foreach ((array)$rows as $row) {
                $logId = (int)($row[AgentScheduleLog::schema_fields_LOG_ID] ?? 0);
                if ($logId <= 0) {
                    continue;
                }
                // clone 逐条独立：共享 $this->logModel 逐行 load 会把主键残留
                // 带给其后新建日志的 INSERT（UPDATE 顶替污染）
                $log = (clone $this->logModel)->load($logId);
                if (!$log->getId() || $log->getData(AgentScheduleLog::schema_fields_STATUS) !== AgentScheduleLog::STATUS_RUNNING) {
                    continue;
                }
                $log->markFailed('stale schedule run reaped: worker lost');
                $log->save();
            }
        } catch (\Throwable $e) {
            error_log('[ScheduleRunner::reapStaleLogs] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        }
    }

    /**
     * 脱壳调度开关（2026-12-11 用户指定：定时任务也要在脱壳模式下工作）：
     * 默认开启；AGENT_DETACHED_SCHEDULE=0 关闭。无 worker 认领时自动回退服务器执行。
     */
    private function detachedScheduleEnabled(): bool
    {
        return !in_array(strtolower(trim((string)getenv('AGENT_DETACHED_SCHEDULE'))), ['0', 'false', 'off', 'no'], true);
    }

    /**
     * 入队一个调度脱壳回合并等待 worker 执行。
     *
     * @return array{status:string,output:string,error:string}|null null = 宽限期内无 worker，调用方回退服务器执行
     */
    private function tryDetachedTurn(AgentSchedule $schedule, AgentRole $role, ?AgentChatSession $session, string $prompt): ?array
    {
        $scheduleId = (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID);
        try {
            $queue = ObjectManager::getInstance(DetachedTurnQueue::class);
            $skillManager = ObjectManager::getInstance(SkillPackageManager::class);
            $validator = ObjectManager::getInstance(PermissionValidator::class);
            $tools = \array_values(\array_filter(
                $skillManager->getToolsForRole($role, []),
                static fn (array $t): bool => $validator->canEverUse((string)($t['name'] ?? ''), $role)
            ));
            $sessionId = $session !== null ? (int)$session->getId() : 0;
            $turnId = 'sch-' . $scheduleId . '-' . dechex(time());
            $turn = $queue->enqueue(
                $sessionId,
                $this->scheduleChannel($scheduleId),
                $turnId,
                [
                    'system_prompt' => '',
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                    'tools' => $tools,
                ],
                [
                    'session_id' => $sessionId,
                    'role_id' => (int)$role->getId(),
                    'schedule_id' => $scheduleId,
                    'kind' => 'schedule',
                ]
            );
            $realTurnId = (string)$turn->getData(AgentDetachedTurn::schema_fields_TURN_ID);
            $startedAt = time();
            $graceSeconds = max(10, (int)(getenv('AGENT_DETACHED_SCHEDULE_GRACE') ?: 90));
            $deadline = $startedAt + max(60, (int)(getenv('AGENT_DETACHED_SCHEDULE_TIMEOUT') ?: 3600));
            while (time() < $deadline) {
                $row = $queue->findByTurnId($realTurnId) ?? [];
                $status = (string)($row['status'] ?? '');
                if (\in_array($status, ['done', 'failed', 'cancelled'], true)) {
                    $meta = \is_array($row['meta'] ?? null) ? $row['meta'] : [];
                    return [
                        'status' => $status,
                        'output' => (string)($meta['output'] ?? ''),
                        'error' => (string)($meta['error'] ?? ''),
                    ];
                }
                if ($status === 'pending' && (time() - $startedAt) >= $graceSeconds) {
                    $queue->markCancelled($realTurnId);
                    return null; // 无 worker：回退服务器执行
                }
                \sleep(2);
            }
            $queue->markCancelled($realTurnId);
            return ['status' => 'timeout', 'output' => '', 'error' => '脱壳调度回合等待超时：' . $realTurnId];
        } catch (\Throwable) {
            return null; // 基础设施异常：回退服务器执行，不拖垮调度
        }
    }

    /** 调度渠道：常驻 worker 按 channel 认领（AGENT_SCHEDULE_CHANNEL_PREFIX 用于并行验收隔离）。 */
    private function scheduleChannel(int $scheduleId): string
    {
        $prefix = trim((string)getenv('AGENT_SCHEDULE_CHANNEL_PREFIX'));
        return ($prefix !== '' ? $prefix : '') . 'schedule-' . $scheduleId;
    }

    /**
     * BUG-65 并发护栏：同一调度存在未僵死（2h 内）的 running 日志视为活执行。
     * 与 reapStaleLogs 的僵死窗口同口径——超过 2h 的 running 行不再阻断
     * （收割器会归一并解锁），2h 内的视为真实在跑，跳过重入。
     */
    private function hasLiveRun(int $scheduleId): bool
    {
        if ($scheduleId <= 0) {
            return false;
        }
        try {
            $liveSince = time() - 7200;
            $row = $this->logModel->reset()
                ->where(AgentScheduleLog::schema_fields_SCHEDULE_ID, $scheduleId)
                ->where(AgentScheduleLog::schema_fields_STATUS, AgentScheduleLog::STATUS_RUNNING)
                ->where(AgentScheduleLog::schema_fields_STARTED_AT, $liveSince, '>=')
                ->limit(1)
                ->select()
                ->fetch()
                ->toArray();
            return !empty($row);
        } catch (\Throwable) {
            // 护栏查询失败宁可放行（原语义），不误杀正常调度
            return false;
        }
    }

    /**
     * 收割 <!--ALERT:类型-->|告警摘要<!--/ALERT--> 标记为 monitor_alert 轨迹
     */
    private function harvestMonitorAlerts(string $content, AgentLedgerService $ledger): void
    {
        if (!preg_match_all('/<!--ALERT:([^>\-]+)-->(.*?)<!--\/ALERT-->/s', $content, $matches, PREG_SET_ORDER)) {
            return;
        }
        foreach ($matches as $m) {
            $type = trim((string)$m[1]);
            $summary = trim((string)$m[2]);
            if ($type === '' || $summary === '') {
                continue;
            }
            $ledger->track('monitor_alert', [
                'project_id' => 0,
                'ref_type' => 'monitor',
                'actor_role_id' => 0,
                'actor_agent_code' => 'ops_controller',
                'summary' => '[总控告警] ' . mb_substr($summary, 0, 300),
                'payload' => ['alert_type' => 'controller_' . $type, 'source' => 'schedule_output'],
            ]);
        }
    }
}
