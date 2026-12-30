<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Service\ChatSessionManager;
use Weline\Agent\Service\FileLockService;
use Weline\Agent\Service\FlowCanvasService;
use Weline\Agent\Service\FlowLintService;
use Weline\Agent\Service\FlowStatsService;
use Weline\Agent\Service\FlowTemplateService;
use Weline\Ai\Model\AiModel;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 可视化角色流程 API（前台编辑器/运行页）
 *
 * 端点：
 *  GET  /agent/api/v1/flow/flows            流程列表
 *  GET  /agent/api/v1/flow/flow?id=         流程详情（含 graph_json）
 *  GET  /agent/api/v1/flow/roles            角色目录（节点选择器 + 提示词导入 + 默认技能）
 *  GET  /agent/api/v1/flow/skills           启用技能目录（节点技能覆盖勾选）
 *  POST /agent/api/v1/flow/save             新建/更新流程
 *  GET  /agent/api/v1/flow/runs?flow_id=    运行记录列表
 *  GET  /agent/api/v1/flow/run?id=          单条运行详情（含节点运行）
 *  GET  /agent/api/v1/flow/export?id=       导出流程 JSON（weline-flow/1）
 *  POST /agent/api/v1/flow/import           导入流程 JSON
 *  POST /agent/api/v1/flow/share            开启/关闭分享（share_token）
 *  GET  /agent/api/v1/flow/share?token=     按分享令牌取导出载荷
 *  POST /agent/api/v1/flow/import-url       从 URL 安装（分享链接或远程 JSON）
 * @Extra type=fpc enabled=false
 */
class Flow extends FrontendController
{
    public function __construct(
        private readonly AgentFlow $flowModel,
        private readonly AgentFlowRun $runModel,
        private readonly AgentRole $roleModel,
    ) {}

    /**
     * 服务端启动流程运行：POST /agent/api/v1/flow/run {flow_id, input_text, project_id?}
     *
     * BUG-79：浏览器 runtime_task.start 通道创建的是 CLIENT_LEASE 任务——用户关页/切页/休眠
     * 10 分钟（lease TTL）后 watchdog 以 client_lease_expired 协作停止整个运行。DB 实证最近
     * 14 个 expired 中 10 个是 flow_run，「已启动，可在面板查看」承诺与关页即死的实现矛盾。
     * 流程运行是无人值守自动化（durability 是产品本体），正确生命周期是 system liveness：
     * 服务端以系统身份起跑、归属信息冻结进 business key，前端经 task-events 旁观通道观察。
     */
    public function postRun()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        $inputText = trim((string)($data['input_text'] ?? ''));
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        if ($inputText === '' || strlen($inputText) > 32768) {
            return $this->fetchJson(['success' => false, 'msg' => __('请输入运行需求（32KB 内）')]);
        }
        $requestId = trim((string)($data['request_id'] ?? ''));
        if ($requestId === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/', $requestId) !== 1) {
            $requestId = 'flow_ui_' . substr(bin2hex(random_bytes(10)), 0, 18);
        }
        // 执行模式（2026-12-11）：流程页徽标 server/detached 随启动请求传入，
        // 冻结进运行任务输入；FlowRunner 以它覆盖进程环境变量。
        $execMode = strtolower(trim((string)($data['exec_mode'] ?? '')));
        $execMode = in_array($execMode, ['server', 'detached'], true) ? $execMode : '';

        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $flowStatus = (string)$flow->getData(AgentFlow::schema_fields_STATUS);
        if ($flowStatus === AgentFlow::STATUS_DISABLED) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程已禁用，启用后才能运行')]);
        }
        if ($flowStatus === AgentFlow::STATUS_PAUSED) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程已暂停，恢复后才能运行')]);
        }
        // 模板实例变量闸（2026-12-07 立法）：has_unresolved_vars=1 的流程是
        // 「骨架已生成但 {var} 未补全」状态——运行只会烧 token 撞占位符。
        // 补全入口：flow.canvas resolve_vars / flow-template/resolve-vars API。
        if ((int)$flow->getData(AgentFlow::schema_fields_HAS_UNRESOLVED_VARS) === 1) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('流程存在未解析变量，禁止运行。请先补全变量（画布助手或模板 API resolve-vars）'),
                'data' => ['unresolved_vars' => true],
            ]);
        }
        if ($flowStatus !== AgentFlow::STATUS_ACTIVE) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程尚未启用（草稿态不能运行）')]);
        }

        // 并发门禁（与 runner execute 端文件锁门禁双层）：同流程同时只允许一个活跃运行
        // BUG-194：门禁查询此前空吞 catch——DB 抖动时 activeRunId 恒 0 门禁静默失效，
        // 「双层」注释给人虚假安全感。降级策略：查询失败门禁无法自证时拒绝启动
        // （fail-closed——错杀一次用户重试即可，放进两个并发 run 是资损+状态错乱），
        // 并留可挖矿的证。
        $activeRunId = 0;
        $gateBroken = false;
        try {
            $rows = (clone $this->runModel)->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->where(AgentFlowRun::schema_fields_STATUS, [
                    AgentFlowRun::STATUS_QUEUED, AgentFlowRun::STATUS_RUNNING, AgentFlowRun::STATUS_AWAITING_APPROVAL,
                ], 'IN')
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)->select()->fetchArray();
            $activeRunId = (int)(is_array($rows[0] ?? null) ? ($rows[0][AgentFlowRun::schema_fields_RUN_ID] ?? 0) : 0);
        } catch (\Throwable $gateEx) {
            $gateBroken = true;
            error_log('[weline-agent] flow concurrency gate query failed: ' . mb_substr($gateEx->getMessage(), 0, 200));
        }
        if ($gateBroken) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('并发检查暂时不可用，请稍后重试（防止重复启动保护）'),
            ]);
        }
        if ($activeRunId > 0) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('该流程已有一个运行在进行中（#%{1}），等它结束或先停止', [$activeRunId]),
                'data' => ['active_run_id' => $activeRunId],
            ]);
        }

        // 归属冻结：system 起跑但 business key/输入里带浏览器归属——审计链可查是谁启动的
        try {
            $browserOwner = ObjectManager::getInstance(\Weline\Framework\Service\Runtime\ResumableTaskOwnerResolver::class)->resolve();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('解析操作者身份'))]);
        }
        $principal = $browserOwner->area . ':' . $browserOwner->principal;
        $projectId = (int)($data['project_id'] ?? 0) ?: (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID);

        // 能力体检硬闸（2026-12-01 立法）：角色配置病（零可用技能/技能零授权/
        // fs.write scope 不覆盖工作区）是数学上必死的启动——汉服爆款视频流程烧完
        // token 零产出就是这种死法。error 级判据全部「必死」不误伤（只读角色、
        // 无 fs 角色不产生覆盖 error）；force_run=true 显式逃生门（极端场景）。
        if (empty($data['force_run'])) {
            try {
                $graph = $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON));
                $gate = new \Weline\Agent\Service\FlowCapabilityGate();
                $capabilityIssues = $gate->check(
                    is_array($graph) ? $graph : [],
                    \Weline\Agent\Service\FlowCapabilityGate::workdirRootForProjectId($projectId)
                );
                if ($gate->hasErrors($capabilityIssues)) {
                    return $this->fetchJson([
                        'success' => false,
                        'msg' => __('流程能力体检未通过（角色配置存在必死缺陷），请逐项修复后再启动：') . "\n" . $gate->renderFixList($capabilityIssues),
                        'data' => [
                            'verdict' => 'capability_blocked',
                            'issues' => $capabilityIssues,
                            'fix_list' => $gate->renderFixList($capabilityIssues),
                        ],
                    ]);
                }
            } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
                throw $e;
            } catch (\Throwable) {
                // 体检基础设施异常不阻断启动——门是防线不是单点，执行期 validate 兜底
            }
        }

        try {
            $runtime = ObjectManager::getInstance(\Weline\Framework\Runtime\Resumable\ResumableSystemTaskRuntimeInterface::class);
            $snapshot = $runtime->startSystem(
                'agent.flow_run',
                [
                    'flow_id' => $flowId,
                    'input_text' => $inputText,
                    'project_id' => $projectId,
                    'request_id' => $requestId,
                    'exec_mode' => $execMode,
                ],
                new \Weline\Framework\Runtime\Resumable\TaskOwner('system', 'system:ui:' . substr(preg_replace('/[^A-Za-z0-9._:-]/', '_', $principal), 0, 100)),
                \Weline\Framework\Runtime\Resumable\TaskPolicy::systemDefaults(),
                'agent.flow:' . hash('sha256', $principal . "\0" . $requestId)
            );
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('启动运行'))]);
        }

        return $this->fetchJson([
            'success' => true,
            'msg' => __('流程已启动'),
            'data' => [
                'task_id' => $snapshot->taskId,
                'status' => $snapshot->status->value,
                'detached' => true, // 关页不死的明示标记：前端文案据此区分
            ],
        ]);
    }

    /**
     * 取消流程运行：POST /agent/api/v1/flow/cancel-run {task_id}
     * system 起跑的任务无法用浏览器 owner 取消（runtime cancel 严格 owner 匹配）——
     * 服务端中介取消，归属校验委托 BUG-11 立案的身份体系。
     */
    public function postCancelRun()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $taskId = trim((string)($data['task_id'] ?? ''));
        if ($taskId === '' || strlen($taskId) > 128) {
            return $this->fetchJson(['success' => false, 'msg' => __('task_id 无效')]);
        }
        try {
            $taskModel = ObjectManager::getInstance(\Weline\Framework\Model\Runtime\ResumableTask::class);
            $rows = (clone $taskModel)->reset()->clearQuery()
                ->where(\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TASK_ID, $taskId)
                ->limit(1)->select()->fetchArray();
            $row = is_array($rows[0] ?? null) ? $rows[0] : null;
            if ($row === null || (string)($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TYPE_CODE] ?? '') !== 'agent.flow_run') {
                return $this->fetchJson(['success' => false, 'msg' => __('运行任务不存在')]);
            }
            $st = (string)($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_STATUS] ?? '');
            if (in_array($st, ['completed', 'failed', 'cancelled', 'expired', 'recovery_unsafe'], true)) {
                return $this->fetchJson(['success' => true, 'msg' => __('运行已结束'), 'data' => ['status' => $st]]);
            }
            // owner 匹配是精确冻结值比对（area+principal+session+website/tenant 全字段）——
            // 起跑时冻结进 business key 的归属原样重建，伪造一个「看上去像系统」的
            // owner 永远过不了 ownerMatches（探针实证 system:ui-cancel ≠ 起跑 principal）
            $frozenOwner = new \Weline\Framework\Runtime\Resumable\TaskOwner(
                'system',
                (string)$row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_PRINCIPAL],
                ((string)($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_SESSION] ?? '')) ?: null,
                !empty($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_WEBSITE_SCOPED])
                    ? (int)$row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_WEBSITE_ID] : null,
                !empty($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_TENANT_SCOPED])
                    ? (string)$row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TENANT_SCOPE] : null
            );
            $runtime = ObjectManager::getInstance(\Weline\Framework\Runtime\Resumable\ResumableTaskRuntimeInterface::class);
            $runtime->cancel(
                $taskId,
                $frozenOwner,
                'ui-cancel-' . substr(bin2hex(random_bytes(8)), 0, 12),
                'user_requested'
            );
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('取消运行'))]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('停止请求已发送')]);
    }

    /**
     * 失败运行续跑：POST /agent/api/v1/flow/resume-run {run_id}
     * 2026-12-05 流程韧性：resume-in-place——done 节点零成本跳过复用输出，
     * 仅失败节点及下游重跑（对比「↻ 重跑」=整条流程从头再烧）。
     * 校验/限额/记账/启动收口在 FlowResumeService 单点，此处只做入口参数与体检闸。
     */
    public function postResumeRun()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $runId = (int)($data['run_id'] ?? 0);
        if ($runId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('run_id 无效')]);
        }

        // 能力体检硬闸（与 postRun 同口径）：失败常与角色配置病同源，
        // 带病 resume 是二次白烧——先修配置再续跑。force_run 逃生门同保留。
        if (empty($data['force_run'])) {
            try {
                $runModel = clone $this->runModel;
                $runModel->clearData()->load($runId)->fetch();
                if ($runModel->getId()) {
                    $flowId = (int)$runModel->getData(AgentFlowRun::schema_fields_FLOW_ID);
                    $flow = $this->flowModel->clearData()->load($flowId)->fetch();
                    if ($flow->getId()) {
                        $projectId = (int)$runModel->getData(AgentFlowRun::schema_fields_PROJECT_ID);
                        $graph = $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON));
                        $gate = new \Weline\Agent\Service\FlowCapabilityGate();
                        $capabilityIssues = $gate->check(
                            is_array($graph) ? $graph : [],
                            \Weline\Agent\Service\FlowCapabilityGate::workdirRootForProjectId($projectId)
                        );
                        if ($gate->hasErrors($capabilityIssues)) {
                            return $this->fetchJson([
                                'success' => false,
                                'msg' => __('流程能力体检未通过（角色配置存在必死缺陷），请逐项修复后再续跑：') . "\n" . $gate->renderFixList($capabilityIssues),
                                'data' => [
                                    'verdict' => 'capability_blocked',
                                    'issues' => $capabilityIssues,
                                    'fix_list' => $gate->renderFixList($capabilityIssues),
                                ],
                            ]);
                        }
                    }
                }
            } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
                throw $e;
            } catch (\Throwable) {
                // 体检基础设施异常不阻断续跑——门是防线不是单点
            }
        }

        try {
            $result = ObjectManager::getInstance(\Weline\Agent\Service\FlowResumeService::class)
                ->resume($runId, 'ui');
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('启动续跑'))]);
        }

        if (empty($result['success'])) {
            return $this->fetchJson(['success' => false, 'msg' => (string)($result['msg'] ?? __('续跑启动失败'))]);
        }
        return $this->fetchJson([
            'success' => true,
            'msg' => (string)$result['msg'],
            'data' => [
                'task_id' => (string)($result['task_id'] ?? ''),
                'run_id' => $runId,
                'detached' => true,
            ],
        ]);
    }

    public function getFlows()
    {
        $rows = $this->flowModel->reset()
            ->order(AgentFlow::schema_fields_UPDATED_TIME, 'DESC')
            ->limit(100)
            ->select()
            ->fetchArray();

        $list = [];
        $flowIds = [];
        foreach ($rows as $row) {
            $fid = (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0);
            $flowIds[] = $fid;
            $graph = $this->decodeGraph((string)($row[AgentFlow::schema_fields_GRAPH_JSON] ?? ''));
            $list[] = [
                'flow_id' => $fid,
                'project_id' => (int)($row[AgentFlow::schema_fields_PROJECT_ID] ?? 0),
                'name' => (string)($row[AgentFlow::schema_fields_NAME] ?? ''),
                'description' => (string)($row[AgentFlow::schema_fields_DESCRIPTION] ?? ''),
                'status' => (string)($row[AgentFlow::schema_fields_STATUS] ?? ''),
                'version' => (int)($row[AgentFlow::schema_fields_VERSION] ?? 0),
                'node_count' => count($graph['nodes'] ?? []),
                'lead_role_id' => (int)($row[AgentFlow::schema_fields_LEAD_ROLE_ID] ?? 0),
                // 模板继承标记：quickRunFlow 前置闸数据源（未补全变量禁止直启）
                'source_template_id' => (int)($row[AgentFlow::schema_fields_SOURCE_TEMPLATE_ID] ?? 0),
                'has_unresolved_vars' => (int)($row[AgentFlow::schema_fields_HAS_UNRESOLVED_VARS] ?? 0),
                'updated_time' => (int)($row[AgentFlow::schema_fields_UPDATED_TIME] ?? 0),
            ];
        }

        // 每流程统计：运行次数/进行中/token 合计/产物数/最近运行（点击数字跳详情）
        $statsMap = [];
        try {
            $statsMap = ObjectManager::getInstance(FlowStatsService::class)->statsForFlows($flowIds);
        } catch (\Throwable $e) {
            // BUG-197：统计服务失败原空吞=stats 全零与「从没跑过」不可区分
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'stats_for_flows');
            $statsBroken = true;
        }
        foreach ($list as &$item) {
            $item['stats'] = $statsMap[(int)$item['flow_id']] ?? [
                'run_count' => 0, 'running_count' => 0, 'last_run_at' => 0,
                'last_run_status' => '', 'total_tokens' => 0, 'deliverable_count' => 0,
                'active_agent_count' => 0, 'active_agents' => [],
                'total_cost' => 0.0,
                'recent_deliverables' => [],
                'latest_run_id' => 0, 'latest_deliverable_count' => 0,
            ];
        }
        unset($item);

        // 定时绑定：context.flow_id 指向该流程的调度任务（流程转定时触发）
        $scheduleByFlow = [];
        try {
            $schRows = (clone ObjectManager::getInstance(AgentSchedule::class))
                ->reset()->clearQuery()
                ->order(AgentSchedule::schema_fields_SCHEDULE_ID, 'DESC')
                ->limit(500)
                ->select()->fetchArray();
            foreach ((array)$schRows as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $ctxRaw = (string)($s[AgentSchedule::schema_fields_CONTEXT] ?? '');
                $ctx = json_decode($ctxRaw, true);
                $sidFlow = is_array($ctx) ? (int)($ctx['flow_id'] ?? 0) : 0;
                // 兼容历史调度：flow_id 只写在 prompt 里（如「flow_id=49」）
                if ($sidFlow <= 0) {
                    if (preg_match('/flow_id\s*=\s*(\d+)/', (string)($s[AgentSchedule::schema_fields_PROMPT] ?? ''), $m)) {
                        $sidFlow = (int)$m[1];
                    }
                }
                if ($sidFlow <= 0) {
                    continue;
                }
                // 同流程多条取最新（schedule_id DESC 首个）
                if (isset($scheduleByFlow[$sidFlow])) {
                    continue;
                }
                $scheduleByFlow[$sidFlow] = [
                    'schedule_id' => (int)($s[AgentSchedule::schema_fields_SCHEDULE_ID] ?? 0),
                    'name' => (string)($s[AgentSchedule::schema_fields_NAME] ?? ''),
                    'trigger_expr' => (string)($s[AgentSchedule::schema_fields_TRIGGER_EXPR] ?? ''),
                    'status' => (string)($s[AgentSchedule::schema_fields_STATUS] ?? ''),
                    'next_run_at' => (int)($s[AgentSchedule::schema_fields_NEXT_RUN_AT] ?? 0),
                    'last_run_at' => (int)($s[AgentSchedule::schema_fields_LAST_RUN_AT] ?? 0),
                    'run_count' => (int)($s[AgentSchedule::schema_fields_RUN_COUNT] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'schedule_by_flow_query');
        }
        foreach ($list as &$item) {
            $item['schedule'] = $scheduleByFlow[(int)$item['flow_id']] ?? null;
        }
        unset($item);

        return $this->fetchJson(['success' => true, 'data' => [
            'flows' => $list,
            'stats_error' => !empty($statsBroken) ? (string)__('运行统计加载失败，计数可能显示为零') : '',
        ]]);
    }

    public function getFlow()
    {
        $flowId = (int)$this->request->getParam('id', 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'flow' => [
                    'flow_id' => (int)$flow->getId(),
                    'project_id' => (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID),
                    'name' => (string)$flow->getData(AgentFlow::schema_fields_NAME),
                    'description' => (string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION),
                    'status' => (string)$flow->getData(AgentFlow::schema_fields_STATUS),
                    'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION),
                    'lead_role_id' => (int)$flow->getData(AgentFlow::schema_fields_LEAD_ROLE_ID),
                    // 模板继承字段（2026-12-07）：前端徽标/复制禁/运行闸数据源
                    'source_template_id' => (int)$flow->getData(AgentFlow::schema_fields_SOURCE_TEMPLATE_ID),
                    'has_unresolved_vars' => (int)$flow->getData(AgentFlow::schema_fields_HAS_UNRESOLVED_VARS),
                    'vars_json' => $flow->getVarsJson(),
                    // 未解析变量名单（与 resolve-vars 同口径）：OPC 模板 vars 不进
                    // graph 文本，前端 _scanUnresolvedVars 扫不到，必须由服务端下发
                    'unresolved_vars' => $this->unresolvedVarsOf($flow),
                    'graph' => $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON)),
                ],
                // 画布节点异常（文件锁 30min 双节点标记等）：前端节点卡 ⚠ 徽标 + 详情
                'anomalies' => FileLockService::openNodeAnomalies($flowId),
                // 本流程持锁中文件（holder_flow_id 匹配），画布可提示「节点 X 正在改文件」
                'locks' => array_values(array_filter(
                    FileLockService::heldLocks(),
                    static fn(array $l): bool => (int)($l['holder_flow_id'] ?? 0) === $flowId
                )),
            ],
        ]);
    }

    /**
     * 节点角色目录：project_id>0 时返回 全局角色 + 该项目私有角色
     * （项目私有角色不外泄到其他项目的画布选择器）。
     * GET /agent/api/v1/flow/roles?project_id=
     */
    public function getRoles()
    {
        $projectId = max(0, (int)$this->request->getParam('project_id', 0));
        $rows = $this->roleModel->reset()
            ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
            ->order(AgentRole::schema_fields_IS_DEFAULT, 'DESC')
            ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
            ->limit(200)
            ->select()
            ->fetchArray();

        $roles = [];
        foreach ($rows as $row) {
            $rid = (int)($row[AgentRole::schema_fields_PROJECT_ID] ?? 0);
            if ($projectId > 0 && $rid > 0 && $rid !== $projectId) {
                continue;
            }
            $skillsRaw = $row[AgentRole::schema_fields_SKILLS] ?? [];
            if (is_string($skillsRaw)) {
                $decoded = json_decode($skillsRaw, true);
                $skillsRaw = is_array($decoded) ? $decoded : [];
            }
            $skills = [];
            if (is_array($skillsRaw)) {
                foreach ($skillsRaw as $sc) {
                    $c = strtolower(trim((string)$sc));
                    if ($c !== '' && !in_array($c, $skills, true)) {
                        $skills[] = $c;
                    }
                }
            }
            $roles[] = [
                'role_id' => (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0),
                'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                'system_prompt' => (string)($row[AgentRole::schema_fields_SYSTEM_PROMPT] ?? ''),
                'is_default' => (int)($row[AgentRole::schema_fields_IS_DEFAULT] ?? 0),
                'parent_role_id' => (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0),
                'project_id' => $rid,
                'agent_code' => (string)($row[AgentRole::schema_fields_AGENT_CODE] ?? ''),
                'skills' => $skills,
            ];
        }

        return $this->fetchJson(['success' => true, 'data' => ['roles' => $roles]]);
    }

    /**
     * 启用技能目录：节点「技能覆盖」勾选器
     * GET /agent/api/v1/flow/skills
     */
    public function getSkills()
    {
        $skills = [];
        try {
            $rows = ObjectManager::getInstance(\Weline\Agent\Model\AgentSkill::class)->reset()
                ->where(\Weline\Agent\Model\AgentSkill::schema_fields_IS_ACTIVE, 1)
                ->order(\Weline\Agent\Model\AgentSkill::schema_fields_CATEGORY, 'ASC')
                ->order(\Weline\Agent\Model\AgentSkill::schema_fields_CODE, 'ASC')
                ->limit(500)
                ->select()
                ->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = trim((string)($row[\Weline\Agent\Model\AgentSkill::schema_fields_CODE] ?? ''));
                if ($code === '') {
                    continue;
                }
                $skills[] = [
                    'code' => $code,
                    'name' => (string)($row[\Weline\Agent\Model\AgentSkill::schema_fields_NAME] ?? $code),
                    'category' => (string)($row[\Weline\Agent\Model\AgentSkill::schema_fields_CATEGORY] ?? ''),
                    'description' => (string)($row[\Weline\Agent\Model\AgentSkill::schema_fields_DESCRIPTION] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'flow_skills_catalog');
        }

        return $this->fetchJson(['success' => true, 'data' => ['skills' => $skills]]);
    }

    /**
     * 任务型智能体目录（节点「智能体」选择器）：与聊天页同口径
     * GET /agent/api/v1/flow/agents
     */
    public function getAgents()
    {
        $agents = [];
        try {
            $catalog = ObjectManager::getInstance(\Weline\Ai\Service\Agent\AgentCatalogService::class);
            foreach ($catalog->listCatalog(false) as $item) {
                if (empty($item['is_active']) || empty($item['is_present'])) {
                    continue;
                }
                $code = trim((string)($item['code'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $agents[] = [
                    'code' => $code,
                    'name' => (string)($item['effective_name'] ?? $code),
                    'module' => (string)($item['module'] ?? ''),
                    'description' => (string)($item['effective_description'] ?? ''),
                ];
            }
        } catch (\Throwable) {
        }
        usort($agents, static fn(array $a, array $b): int => strcmp((string)$a['code'], (string)$b['code']));

        return $this->fetchJson(['success' => true, 'data' => ['agents' => $agents]]);
    }

    /**
     * 节点可对话智能体实例清单：角色牵头 + 插件声明实例（RoleAgentResolver 同口径）
     * GET /agent/api/v1/flow/node-agents?flow_id&node_key
     * 返回 {agents:[{code,label,is_leader}], node_agent_code, role_id, role_name}
     */
    public function getNodeAgents()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $nodeKey = trim((string)$this->request->getParam('node_key', ''));
        if ($flowId <= 0 || $nodeKey === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('参数缺失')]);
        }
        try {
            $svc = new FlowCanvasService();
            $flow = $svc->loadFlow($flowId);
            if ($flow === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
            }
            $node = null;
            foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                if ((string)($n['node_key'] ?? '') === $nodeKey) {
                    $node = $n;
                    break;
                }
            }
            if ($node === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
            }
            $rid = (int)($node['role_id'] ?? 0);
            if ($rid <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点未绑定角色')]);
            }
            $role = clone $this->roleModel;
            $role->clearData()->load($rid)->fetch();
            if (!$role->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('角色不存在')]);
            }
            $resolver = ObjectManager::getInstance(\Weline\Agent\Service\RoleAgentResolver::class);
            $agents = [];
            foreach ($resolver->agentsOfRole($role) as $a) {
                $agents[] = [
                    'code' => (string)$a['code'],
                    'label' => (string)$a['label'],
                    'is_leader' => !empty($a['is_leader']),
                ];
            }
            $data = [
                'agents' => $agents,
                'node_agent_code' => trim((string)($node['agent_code'] ?? '')),
                'role_id' => $rid,
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
            ];
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            // fetchJson 用 ResponseTerminateException(extends Error) 做控制流终止，
            // catch(\Throwable) 会连它一起吞掉并把「流程不存在」改写为「查询失败」——必须原样穿透
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询数据'))]);
        }
        // fetchJson 以 ResponseTerminateException 终止响应，成功返回必须放在 try 外
        return $this->fetchJson(['success' => true, 'data' => $data]);
    }

    /**
     * 节点会话观察：GET /agent/api/v1/flow/node-sessions?flow_id&node_key
     *
     * 返回该节点真实参与的会话清单（取代前端按 title 模糊匹配的凑数逻辑）：
     * - 节点任务会话：context_id = flow_canvas:task:{flowId}:{nodeKey}
     * - 流程运行会话：消息 meta_json 带 flow_run_id+node_key 的会话（一次 run 一个共享会话）
     * 前端拿 session_id 后可调 /agent/api/v1/chat/history 看完整对话。
     */
    public function getNodeSessions()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $nodeKey = trim((string)$this->request->getParam('node_key', ''));
        if ($flowId <= 0 || $nodeKey === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('参数缺失')]);
        }
        $sessionIds = [];
        $runMarks = []; // session_id => 最近命中的 flow_run_id
        try {
            // 1) 节点任务会话（画布节点派单/助手会话）
            $taskCtx = 'flow_canvas:task:' . $flowId . ':' . $nodeKey;
            $taskRows = (clone ObjectManager::getInstance(AgentChatSession::class))
                ->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_CONTEXT_ID, $taskCtx)
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
                ->limit(30)
                ->select()->fetchArray();
            foreach ((array)$taskRows as $r) {
                $sid = (int)($r[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                if ($sid > 0) $sessionIds[$sid] = true;
            }
            // 2) 运行会话：meta_json 精确片段匹配（meta_json 写入端格式固定 {"flow_run_id":N,"node_key":"K"}）
            //    LIKE 双片段各自独立，顺序无关、对空白宽松
            $msgModel = ObjectManager::getInstance(\Weline\Agent\Model\AgentChatMessage::class);
            $likeNode = '%"node_key":"' . addcslashes($nodeKey, '\\%_') . '"%';
            $likeRun = '%"flow_run_id":%';
            $msgRows = (clone $msgModel)->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_META_JSON, $likeNode, 'LIKE')
                ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_META_JSON, $likeRun, 'LIKE')
                ->order(\Weline\Agent\Model\AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(400)
                ->select()->fetchArray();
            foreach ((array)$msgRows as $r) {
                $sid = (int)($r[\Weline\Agent\Model\AgentChatMessage::schema_fields_SESSION_ID] ?? 0);
                if ($sid <= 0) continue;
                $sessionIds[$sid] = true;
                $meta = json_decode((string)($r[\Weline\Agent\Model\AgentChatMessage::schema_fields_META_JSON] ?? ''), true);
                $frid = (int)($meta['flow_run_id'] ?? 0);
                if ($frid > 0) {
                    $runMarks[$sid] = max((int)($runMarks[$sid] ?? 0), $frid);
                }
            }
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询数据'))]);
        }

        $sessions = [];
        if ($sessionIds !== []) {
            try {
                $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_SESSION_ID, array_keys($sessionIds), 'IN')
                    ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
                    ->limit(30)
                    ->select()->fetchArray();
                foreach ((array)$rows as $r) {
                    $sid = (int)($r[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                    $sessions[] = [
                        'session_id' => $sid,
                        'title' => (string)($r[AgentChatSession::schema_fields_TITLE] ?? ''),
                        'role_id' => (int)($r[AgentChatSession::schema_fields_ROLE_ID] ?? 0),
                        'context_id' => (string)($r[AgentChatSession::schema_fields_CONTEXT_ID] ?? ''),
                        'message_count' => (int)($r[AgentChatSession::schema_fields_MESSAGE_COUNT] ?? 0),
                        'updated_at' => (string)($r[AgentChatSession::schema_fields_UPDATED_AT] ?? ''),
                        'flow_run_id' => (int)($runMarks[$sid] ?? 0),
                        'kind' => str_starts_with((string)($r[AgentChatSession::schema_fields_CONTEXT_ID] ?? ''), 'flow_run_') ? 'run' : 'task',
                    ];
                }
            } catch (\Throwable) {
            }
        }
        return $this->fetchJson(['success' => true, 'data' => ['sessions' => $sessions, 'total' => count($sessions)]]);
    }

    /**
     * 节点实时会话面板数据：GET /agent/api/v1/flow/node-live?flow_id&node_key&agent_code
     *
     * 一次返回打开 live 面板所需的全部状态：
     * - agents：角色全部实例分体（多实例时前端渲染 chip 选择器）
     * - session_id：实例会话（agent_instance:{project}:{role}:{agentCode}，幂等复用）
     * - active_turn：该实例会话正在执行的 chat_turn 任务（有则前端轮询 task-events 实时渲染）
     * - active_flow：本节点正在跑的 flow run（节点级实时输出，事件带 node_key 过滤）
     */
    public function getNodeLive()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $nodeKey = trim((string)$this->request->getParam('node_key', ''));
        if ($flowId <= 0 || $nodeKey === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('参数缺失')]);
        }
        // BUG-200：node_key 直拼 LIKE 片段，通配符会跨节点误匹配。
        // 存量键带下划线为合法数据（如 N0_intake），拒绝 _ 会误伤存量流程：
        // 改为只拒 % 与反斜杠（永不出现在合法键），下划线放行并在 LIKE 处转义。
        if (strpbrk($nodeKey, '%\\') !== false) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点标识含非法字符')]);
        }
        try {
            $svc = new FlowCanvasService();
            $flow = $svc->loadFlow($flowId);
            if ($flow === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
            }
            $node = null;
            foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                if ((string)($n['node_key'] ?? '') === $nodeKey) {
                    $node = $n;
                    break;
                }
            }
            if ($node === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
            }
            $rid = (int)($node['role_id'] ?? 0);
            if ($rid <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点未绑定角色')]);
            }
            $role = clone $this->roleModel;
            $role->clearData()->load($rid)->fetch();
            if (!$role->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('角色不存在')]);
            }

            $resolver = ObjectManager::getInstance(\Weline\Agent\Service\RoleAgentResolver::class);
            $agents = [];
            $leaderCode = '';
            foreach ($resolver->agentsOfRole($role) as $a) {
                $agents[] = [
                    'code' => (string)$a['code'],
                    'label' => (string)$a['label'],
                    'is_leader' => !empty($a['is_leader']),
                ];
                if (!empty($a['is_leader'])) {
                    $leaderCode = (string)$a['code'];
                }
            }
            if ($agents === []) {
                return $this->fetchJson(['success' => false, 'msg' => __('角色无可用智能体实例')]);
            }

            // 实例选择：请求指定 > 节点 pin > leader > 首个
            $reqAgent = trim((string)$this->request->getParam('agent_code', ''));
            $nodePin = trim((string)($node['agent_code'] ?? ''));
            $validCodes = array_column($agents, 'code');
            $agentCode = '';
            foreach ([$reqAgent, $nodePin, $leaderCode, $validCodes[0]] as $cand) {
                if ($cand !== '' && in_array($cand, $validCodes, true)) {
                    $agentCode = $cand;
                    break;
                }
            }
            if ($agentCode === '') {
                $agentCode = $validCodes[0];
            }

            $projectId = (int)($flow['project_id'] ?? 0);
            $sm = ObjectManager::getInstance(ChatSessionManager::class);
            $session = $sm->getOrCreateInstanceSession($projectId, $role, $agentCode);
            $sessionId = (int)$session->getId();

            // active_turn：该实例会话正在执行的 chat_turn（活动任务量少，PHP 侧匹配 input_json）
            $activeTurn = null;
            $taskModel = ObjectManager::getInstance(\Weline\Framework\Model\Runtime\ResumableTask::class);
            $activeRows = (clone $taskModel)->reset()->clearQuery()
                ->where(\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TYPE_CODE, 'agent.chat_turn')
                ->where(\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_STATUS,
                    ['starting', 'running', 'recovering', 'cancel_requested'], 'IN')
                ->order(\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$activeRows as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $input = json_decode((string)($t[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_INPUT_JSON] ?? ''), true);
                // input 持久化结构是 {turn:{session_id...}, request_id}（AgentChatTurnTaskHandler::prepareStart）
                $turnArr = is_array($input['turn'] ?? null) ? $input['turn'] : (is_array($input) ? $input : []);
                if ((int)($turnArr['session_id'] ?? 0) === $sessionId) {
                    $activeTurn = [
                        'task_id' => (string)($t[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TASK_ID] ?? ''),
                        'status' => (string)($t[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_STATUS] ?? ''),
                        'latest_seq' => (int)($t[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_LATEST_EVENT_SEQUENCE] ?? 0),
                        'started_at' => (string)($t[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_STARTED_AT] ?? ''),
                    ];
                    break;
                }
            }

            // active_flow：本节点正在跑的 flow run（run 行带 task_id 可旁观事件流）
            $activeFlow = null;
            $nrModel = ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class);
            $nrRows = (clone $nrModel)->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_FLOW_ID, $flowId)
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey)
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS,
                    [\Weline\Agent\Model\AgentFlowNodeRun::STATUS_RUNNING, \Weline\Agent\Model\AgentFlowNodeRun::STATUS_PENDING], 'IN')
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $nrRow = is_array($nrRows) && isset($nrRows[0]) && is_array($nrRows[0]) ? $nrRows[0] : null;
            if ($nrRow !== null) {
                $runId = (int)($nrRow[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RUN_ID] ?? 0);
                $runRow = null;
                if ($runId > 0) {
                    $rrs = (clone $this->runModel)->reset()->clearQuery()
                        ->where(AgentFlowRun::schema_fields_RUN_ID, $runId)
                        ->limit(1)->select()->fetchArray();
                    $runRow = is_array($rrs) && isset($rrs[0]) && is_array($rrs[0]) ? $rrs[0] : null;
                }
                $activeFlow = [
                    'run_id' => $runId,
                    'node_run_id' => (int)($nrRow[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0),
                    'status' => (string)($nrRow[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS] ?? ''),
                    'task_id' => $runRow !== null ? (string)($runRow[AgentFlowRun::schema_fields_TASK_ID] ?? '') : '',
                ];
            }

            // 节点档案：最近一次 node run（任意状态）的输入/输出 + 运行会话中本节点
            // 标记的 user/assistant 消息。run 结束后实例会话没有节点工作痕迹（正文落在
            // 共享 flow_run 会话）——没有这份档案，事后点节点只能看到空白面板。
            $latestNodeRun = null;
            $conversation = [];
            $nrAnyRows = (clone $nrModel)->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_FLOW_ID, $flowId)
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey)
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $nrAny = is_array($nrAnyRows) && isset($nrAnyRows[0]) && is_array($nrAnyRows[0]) ? $nrAnyRows[0] : null;
            if ($nrAny !== null) {
                $nrRunId = (int)($nrAny[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RUN_ID] ?? 0);
                $latestNodeRun = [
                    'run_id' => $nrRunId,
                    'status' => (string)($nrAny[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS] ?? ''),
                    'input_summary' => mb_substr((string)($nrAny[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_INPUT_SUMMARY] ?? ''), 0, 4000),
                    'output' => mb_substr((string)($nrAny[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_OUTPUT] ?? ''), 0, 12000),
                    'error' => mb_substr((string)($nrAny[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_ERROR] ?? ''), 0, 1000),
                ];
                // R356 修复：中断/协作停止类失败（recovery 杀回合）常常不落 error 列——
                // 档案区错误卡因 run.error 为空整体消失，用户点失败节点只见档案头不见
                // 任何错误信息（R357 实证 run#160 n4）。失败态 error 为空时合成显式兜底，
                // 并尽力从 output 尾部/工具账本提取最后一处真实错误线索。
                if (in_array($latestNodeRun['status'], ['failed', 'error'], true)
                    && trim($latestNodeRun['error']) === '') {
                    $fallbackErr = '';
                    $outTail = trim((string)$latestNodeRun['output']);
                    if ($outTail !== '' && mb_strlen($outTail) <= 300) {
                        $fallbackErr = $outTail;
                    }
                    if ($fallbackErr === '') {
                        $fallbackErr = (string)__('节点被标记为失败，但错误列未落盘（常见于回合中断/协作停止 recovery 场景）。失败前的工具执行过程见下方账本，输出契约级线索见观察档案「异常」时间线。');
                    } else {
                        $fallbackErr = $fallbackErr . ' ' . (string)__('（错误列未落盘，以上为节点尾部输出）');
                    }
                    $latestNodeRun['error'] = $fallbackErr;
                }
                // R346：失败节点取证账本下发——迭代耗尽类失败 conv 只有要求没有过程，
                // 用户点失败节点必须能看到「30 轮工具究竟干了什么」。tool_calls_json
                // 是 FlowRunner on_event 采集的配对账本（args/result 各钳 400 字符）。
                $forensic = $nrAny[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_TOOL_CALLS_JSON] ?? null;
                if (is_string($forensic) && $forensic !== '') {
                    $decoded = json_decode($forensic, true);
                    if (is_array($decoded)) {
                        $latestNodeRun['tool_calls'] = array_slice($decoded, -40);
                        $latestNodeRun['tool_calls_total'] = count($decoded);
                    }
                } elseif (is_array($forensic)) {
                    $latestNodeRun['tool_calls'] = array_slice($forensic, -40);
                    $latestNodeRun['tool_calls_total'] = count($forensic);
                }
                // 运行会话中本节点 user/assistant 消息（meta_json 写入格式固定）
                $msgModel = ObjectManager::getInstance(\Weline\Agent\Model\AgentChatMessage::class);
                $sessModel = ObjectManager::getInstance(AgentChatSession::class);
                $sessRows = (clone $sessModel)->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CONTEXT_ID, 'flow_run_' . $nrRunId)
                    ->limit(1)->select()->fetchArray();
                $runSessId = 0;
                if (is_array($sessRows) && isset($sessRows[0]) && is_array($sessRows[0])) {
                    $runSessId = (int)($sessRows[0][AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                }
                if ($runSessId > 0) {
                    $likeNode = '%"node_key":"' . addcslashes($nodeKey, '\\%_') . '"%';
                    $convRows = (clone $msgModel)->reset()->clearQuery()
                        ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_SESSION_ID, $runSessId)
                        ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_META_JSON, $likeNode, 'LIKE')
                        ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_ROLE, ['user', 'assistant'], 'IN')
                        ->order(\Weline\Agent\Model\AgentChatMessage::schema_fields_MESSAGE_ID, 'ASC')
                        ->limit(30)
                        ->select()->fetchArray();
                    foreach ((array)$convRows as $cr) {
                        if (!is_array($cr)) continue;
                        $content = (string)($cr[\Weline\Agent\Model\AgentChatMessage::schema_fields_CONTENT] ?? '');
                        if ($content === '') continue;
                        $conversation[] = [
                            'role' => (string)($cr[\Weline\Agent\Model\AgentChatMessage::schema_fields_ROLE] ?? ''),
                            'content' => mb_substr($content, 0, 12000),
                        ];
                    }
                }
            }

            // R354：节点会话清单（手风琴列表数据）——点节点 = 看这个节点有几个
            // 会话、各自在干什么、什么状态。逐实例：会话存在性/消息数/最后输出摘要/
            // 最后活动时间/工作状态（执行中优先，其次空闲）/节点级失败归属。
            // 不创建会话（只读探测），与上方 getOrCreateInstanceSession 幂等互不干扰。
            $sessionsList = [];
            $msgModelS = ObjectManager::getInstance(\Weline\Agent\Model\AgentChatMessage::class);
            $sessModelS = ObjectManager::getInstance(AgentChatSession::class);
            $activeTurnBySid = [];
            foreach ((array)$activeRows as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $input = json_decode((string)($t[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_INPUT_JSON] ?? ''), true);
                $turnArr = is_array($input['turn'] ?? null) ? $input['turn'] : (is_array($input) ? $input : []);
                $tsid = (int)($turnArr['session_id'] ?? 0);
                if ($tsid > 0 && !isset($activeTurnBySid[$tsid])) {
                    $activeTurnBySid[$tsid] = (string)($t[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_STATUS] ?? 'running');
                }
            }
            // 节点级失败归属：最近一次 node run 失败时按 agent_code 归到具体会话行
            $failedAgentCode = '';
            $failedErr = '';
            $failedRunId = 0;
            if (is_array($latestNodeRun ?? null)
                && in_array((string)($latestNodeRun['status'] ?? ''), ['failed', 'error'], true)
                && (string)($latestNodeRun['error'] ?? '') !== '') {
                $failedAgentCode = (string)($nrAny[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_AGENT_CODE] ?? '');
                $failedErr = mb_substr((string)$latestNodeRun['error'], 0, 160);
                $failedRunId = (int)($latestNodeRun['run_id'] ?? 0);
            }
            foreach ($agents as $aRow) {
                $aCode = (string)$aRow['code'];
                $ctxId = 'agent_instance:' . $projectId . ':' . $rid . ':' . ($aCode !== '' ? $aCode : 'default');
                $sRows = (clone $sessModelS)->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CONTEXT_ID, $ctxId)
                    ->limit(1)->select()->fetchArray();
                $sRow = is_array($sRows) && isset($sRows[0]) && is_array($sRows[0]) ? $sRows[0] : null;
                $entry = [
                    'agent_code' => $aCode,
                    'label' => (string)$aRow['label'],
                    'is_leader' => !empty($aRow['is_leader']),
                    'session_id' => 0,
                    'msg_count' => 0,
                    'last_text' => '',
                    'last_role' => '',
                    'last_at' => '',
                    'work_status' => 'empty',   // empty|idle|working|failed
                    'run_failed' => false,
                    'fail_error' => '',
                    'fail_run_id' => 0,
                ];
                if ($sRow !== null) {
                    $sid = (int)($sRow[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                    $entry['session_id'] = $sid;
                    $cntRows = (clone $msgModelS)->reset()->clearQuery()
                        ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_SESSION_ID, $sid)
                        ->select()->fetchArray();
                    // count 走行数（消息量不大，避免再写 count 查询适配层）
                    $msgRows = is_array($cntRows) ? $cntRows : [];
                    $entry['msg_count'] = count($msgRows);
                    $lastM = null;
                    foreach ($msgRows as $mr) {
                        if (!is_array($mr)) continue;
                        if ((string)($mr[\Weline\Agent\Model\AgentChatMessage::schema_fields_ROLE] ?? '') === 'system') continue;
                        $lastM = $mr; // rows 按插入序，末位即最新
                    }
                    if ($lastM !== null) {
                        $entry['last_text'] = mb_substr(preg_replace('/\s+/u', ' ', (string)($lastM[\Weline\Agent\Model\AgentChatMessage::schema_fields_CONTENT] ?? '')), 0, 120);
                        $entry['last_role'] = (string)($lastM[\Weline\Agent\Model\AgentChatMessage::schema_fields_ROLE] ?? '');
                        $entry['last_at'] = (string)($lastM[\Weline\Agent\Model\AgentChatMessage::schema_fields_CREATED_AT] ?? '');
                    }
                    if (isset($activeTurnBySid[$sid])) {
                        $entry['work_status'] = 'working';
                    } elseif ($entry['msg_count'] > 0) {
                        $entry['work_status'] = 'idle';
                    }
                }
                // 节点流程失败归属：agent_code 命中则标 failed；无 agent_code 档案（老 run）归 leader
                if ($failedRunId > 0 && $failedErr !== '') {
                    $owns = $failedAgentCode !== ''
                        ? ($failedAgentCode === $aCode)
                        : !empty($aRow['is_leader']);
                    if ($owns) {
                        $entry['run_failed'] = true;
                        $entry['fail_error'] = $failedErr;
                        $entry['fail_run_id'] = $failedRunId;
                        if ($entry['work_status'] !== 'working') {
                            $entry['work_status'] = 'failed';
                        }
                    }
                }
                $sessionsList[] = $entry;
            }

            $data = [
                'agents' => $agents,
                'sessions_list' => $sessionsList,
                'agent_code' => $agentCode,
                'role_id' => $rid,
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
                'project_id' => $projectId,
                'session_id' => $sessionId,
                'node_key' => $nodeKey,
                'active_turn' => $activeTurn,
                'active_flow' => $activeFlow,
                'latest_node_run' => $latestNodeRun,
                'conversation' => $conversation,
            ];
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            // fetchJson 终止控制流原样穿透（ResponseTerminateException extends Error，catch(\Throwable) 会误吞）
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询数据'))]);
        }
        return $this->fetchJson(['success' => true, 'data' => $data]);
    }

    /**
     * runtime task 事件旁观读取：GET /agent/api/v1/flow/task-events?task_id&after_seq&limit
     *
     * SSE 订阅严格 owner 匹配——cron/后台 worker 启动的任务画布页用户无法订阅。
     * 本端点是受控旁观通道：仅放行智能体对话/流程两类任务，游标增量轮询，
     * 事件语义与 SSE 完全一致（event+data），前端共用同一渲染机。
     */
    public function getTaskEvents()
    {
        $taskId = trim((string)$this->request->getParam('task_id', ''));
        $afterSeq = (int)$this->request->getParam('after_seq', 0);
        $limit = min(500, max(1, (int)$this->request->getParam('limit', 200)));
        $nodeKeyFilter = trim((string)$this->request->getParam('node_key', ''));
        if ($taskId === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('参数缺失')]);
        }
        try {
            $taskModel = ObjectManager::getInstance(\Weline\Framework\Model\Runtime\ResumableTask::class);
            $rows = (clone $taskModel)->reset()->clearQuery()
                ->where(\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TASK_ID, $taskId)
                ->limit(1)->select()->fetchArray();
            $row = is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
            if ($row === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('任务不存在')]);
            }
            $typeCode = (string)($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TYPE_CODE] ?? '');
            // 授权闸：只放行智能体对话/流程运行两类——其他任务类型可能携带敏感载荷
            if (!in_array($typeCode, ['agent.chat_turn', 'agent.flow_run'], true)) {
                return $this->fetchJson(['success' => false, 'msg' => __('该任务类型不允许旁观')]);
            }
            $store = ObjectManager::getInstance(\Weline\Framework\Service\Runtime\ResumableTaskStore::class);
            $events = [];
            foreach ($store->eventsAfter($taskId, $afterSeq, $limit, $nodeKeyFilter) as $ev) {
                $events[] = [
                    'seq' => (int)($ev['sequence'] ?? 0),
                    'event' => (string)($ev['event'] ?? ''),
                    'data' => $ev['data'] ?? [],
                ];
            }
            $data = [
                'task_id' => $taskId,
                'status' => (string)($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_STATUS] ?? ''),
                'latest_seq' => (int)($row[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_LATEST_EVENT_SEQUENCE] ?? 0),
                'events' => $events,
            ];
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            // fetchJson 终止控制流原样穿透（ResponseTerminateException extends Error，catch(\Throwable) 会误吞）
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询数据'))]);
        }
        return $this->fetchJson(['success' => true, 'data' => $data]);
    }

    /**
     * 可用文本模型目录：节点执行模型 + 画布会话助手模型选择器共用
     * GET /agent/api/v1/flow/models
     */
    public function getModels()
    {
        try {
            $rows = ObjectManager::getInstance(AiModel::class)->reset()
                ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                ->where(AiModel::schema_fields_PRIMARY_MODALITY, AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)
                ->order(AiModel::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AiModel::schema_fields_ID, 'ASC')
                ->limit(1000)
                ->select()
                ->fetchArray();
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'model_catalog_query');
            $rows = [];
        }

        $modelCtx = null;
        try {
            $modelCtx = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'model_context_service');
        }
        $models = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = trim((string)($row[AiModel::schema_fields_MODEL_CODE] ?? ''));
            if ($code === '') {
                continue;
            }
            $mName = (string)($row[AiModel::schema_fields_NAME] ?? $code);
            $ctxTokens = $modelCtx ? $modelCtx->contextTokens($code, $mName) : 0;
            $models[] = [
                'id' => (int)($row['id'] ?? 0),
                'code' => $code,
                'name' => $mName,
                'supplier' => (string)($row[AiModel::schema_fields_SUPPLIER] ?? ''),
                'is_default' => (int)($row[AiModel::schema_fields_IS_DEFAULT] ?? 0),
                'ctx' => $ctxTokens,
                'ctx_label' => $ctxTokens > 0 && $modelCtx ? $modelCtx->fmtCtx($ctxTokens) : '',
            ];
        }

        return $this->fetchJson(['success' => true, 'data' => ['models' => $models]]);
    }

    /**
     * 启动预检（REQ-启动智能化）：判定本次启动是否信息就绪
     * POST /agent/api/v1/flow/run-preflight {flow_id, input_text?}
     *
     * 返回 verdict：
     *  - ready：可直接启动（effective_input 为最终输入——无输入需求且用户没填时给默认值）
     *  - ask：有 requires_input 节点且输入不足，返回 nodes 逐节点询问清单 + 拟人化 question。
     *    前端渲染收集表单，答案经 answers 回填（node_key=>答案 或 _free=自由文本），
     *    服务端 mergeInput 合并为最终 input_text。
     *  - blocked：流程停用/暂停，不可启动
     */
    public function postRunPreflight()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $inputText = trim((string)($data['input_text'] ?? ''));
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('flow_id 必填')]);
        }
        $svc = new FlowCanvasService();
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        $preflight = new \Weline\Agent\Service\FlowRunPreflightService();
        $status = (string)$flow['status'];
        if ($status === AgentFlow::STATUS_DISABLED) {
            return $this->fetchJson(['success' => true, 'data' => [
                'verdict' => 'blocked', 'reason' => 'disabled',
                'question' => (string)__('流程已停用，请先恢复为启用状态再运行。'),
            ]]);
        }
        if ($status === AgentFlow::STATUS_PAUSED) {
            return $this->fetchJson(['success' => true, 'data' => [
                'verdict' => 'blocked', 'reason' => 'paused',
                'question' => (string)__('流程处于暂停状态，请先恢复再运行。'),
            ]]);
        }

        // 能力体检优先于输入收集（2026-12-01 立法）：角色配置必死时收集输入是
        // 无效劳动——用户答完一堆问题流程照样烧完 token 零产出。capability_blocked
        // 优先级高于 ask，附逐项修复清单（点名角色/技能/建议授权串）。
        try {
            $gate = new \Weline\Agent\Service\FlowCapabilityGate();
            $capabilityIssues = $gate->check(
                is_array($flow['graph'] ?? null) ? $flow['graph'] : [],
                \Weline\Agent\Service\FlowCapabilityGate::workdirRootForProjectId((int)($flow['project_id'] ?? 0))
            );
            if ($gate->hasErrors($capabilityIssues)) {
                return $this->fetchJson(['success' => true, 'data' => [
                    'verdict' => 'capability_blocked',
                    'question' => (string)__('流程能力体检未通过（角色配置存在必死缺陷），请逐项修复后再启动：') . "\n" . $gate->renderFixList($capabilityIssues),
                    'issues' => $capabilityIssues,
                    'fix_list' => $gate->renderFixList($capabilityIssues),
                ]]);
            }
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable) {
            // 体检基础设施异常不阻断预检主流程
        }

        $result = $preflight->evaluate($flow, $inputText);

        // 已附带答案（前端表单回填/用户选择直接运行）：合并为最终输入。
        // 答案为空时 mergeInput 落默认输入，即「按既定目标执行」语义。
        $answers = $data['answers'] ?? null;
        if (is_array($answers) && $result['verdict'] === 'ask') {
            $result['verdict'] = 'ready';
            $result['effective_input'] = $preflight->mergeInput($inputText, $result['nodes'], $answers);
        }

        return $this->fetchJson(['success' => true, 'data' => $result]);
    }

    public function postSave()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $projectId = (int)($data['project_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $status = (string)($data['status'] ?? AgentFlow::STATUS_DRAFT);
        $graph = $data['graph'] ?? null;

        if ($name === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('流程名称不能为空')]);
        }
        if (!is_array($graph) || !isset($graph['nodes']) || !is_array($graph['nodes'])) {
            return $this->fetchJson(['success' => false, 'msg' => __('graph.nodes 必须为数组')]);
        }
        if (!in_array($status, [AgentFlow::STATUS_DRAFT, AgentFlow::STATUS_ACTIVE, AgentFlow::STATUS_DISABLED], true)) {
            $status = AgentFlow::STATUS_DRAFT;
        }

        // 规范化节点：node_key 唯一、role_id 必填、prompt_override 可空
        $nodes = [];
        $seen = [];
        foreach ($graph['nodes'] as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $key = trim((string)($node['node_key'] ?? ''));
            if ($key === '') {
                $key = 'node_' . ($i + 1);
            }
            if (isset($seen[$key])) {
                $key .= '_' . ($i + 1);
            }
            $seen[$key] = true;
            // 节点类型：role=角色节点（默认）；flow=子流程节点（接入其他流程当小流程）
            $nodeType = (string)($node['node_type'] ?? 'role');
            $nodeType = in_array($nodeType, ['role', 'flow'], true) ? $nodeType : 'role';
            $subFlowId = $nodeType === 'flow' ? (int)($node['flow_id'] ?? 0) : 0;
            $roleId = (int)($node['role_id'] ?? 0);
            if ($nodeType === 'role' && $roleId <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 未选择角色'), $key)]);
            }
            if ($nodeType === 'flow' && $subFlowId <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 未选择子流程'), $key)]);
            }
            $nodes[] = [
                'node_key' => $key,
                'node_type' => $nodeType,
                'role_id' => $roleId,
                'flow_id' => $subFlowId,
                'agent_code' => trim((string)($node['agent_code'] ?? '')),
                'model_code' => trim((string)($node['model_code'] ?? '')),
                'prompt_override' => trim((string)($node['prompt_override'] ?? '')),
                'label' => trim((string)($node['label'] ?? '')),
                // 节点输出契约：规定默认输出信息（文字描述），作为下游节点输入上下文
                'output_contract' => trim((string)($node['output_contract'] ?? '')) !== ''
                    ? trim((string)$node['output_contract'])
                    : FlowLintService::DEFAULT_OUTPUT_CONTRACT,
                // 节点巡检间隔三态（2026-12-05 流程韧性）：null=自动（系统默认节奏）、
                // 显式 0=不巡检、>0=自定义秒数；上限 30 天
                'inspect_interval' => isset($node['inspect_interval']) && is_numeric($node['inspect_interval'])
                    ? max(0, min(2592000, (int)$node['inspect_interval'])) : null,
                // 节点迭代预算（轮，null/0=默认 30，上限 50）
                'max_iterations' => isset($node['max_iterations']) && is_numeric($node['max_iterations'])
                    ? max(0, min(50, (int)$node['max_iterations'])) : null,
                // 输入需求（REQ-启动智能化）：标记节点执行依赖本次运行的用户输入；
                // input_prompt 为缺参时智能体向用户询问的引导语
                'requires_input' => !empty($node['requires_input']) ? 1 : 0,
                'input_prompt' => mb_substr(trim((string)($node['input_prompt'] ?? '')), 0, 500),
                // 画布坐标（可选）：收起/展开布局由前端持久化
                'x' => isset($node['x']) && is_numeric($node['x']) ? (float)$node['x'] : null,
                'y' => isset($node['y']) && is_numeric($node['y']) ? (float)$node['y'] : null,
            ];
        }
        if ($nodes === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程至少需要一个节点')]);
        }

        // 子流程引用校验：目标必须存在、不能是自身（间接循环由运行时深度栈兜底）
        $subFlowIds = [];
        foreach ($nodes as $node) {
            if ($node['node_type'] === 'flow' && $node['flow_id'] > 0) {
                $subFlowIds[$node['flow_id']] = $node['node_key'];
            }
        }
        foreach ($subFlowIds as $subId => $nodeKey) {
            if ($flowId > 0 && $subId === $flowId) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 的子流程不能引用自身'), $nodeKey)]);
            }
            $probe = clone $this->flowModel;
            $probe->clearData()->load($subId)->fetch();
            if (!$probe->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 引用的子流程不存在'), $nodeKey)]);
            }
            if (($probe->getData(AgentFlow::schema_fields_STATUS) ?? '') === AgentFlow::STATUS_DISABLED) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 引用的子流程已停用'), $nodeKey)]);
            }
        }

        // 边：仅保留指向已存在节点的边；缺省按节点顺序串成链
        $validKeys = array_column($nodes, 'node_key');
        $edges = [];
        if (isset($graph['edges']) && is_array($graph['edges'])) {
            foreach ($graph['edges'] as $edge) {
                if (!is_array($edge)) {
                    continue;
                }
                $from = (string)($edge['from_node_key'] ?? '');
                $to = (string)($edge['to_node_key'] ?? '');
                if (in_array($from, $validKeys, true) && in_array($to, $validKeys, true) && $from !== $to) {
                    $dataType = strtolower(trim((string)($edge['data_type'] ?? 'text')));
                    $edges[] = [
                        'from_node_key' => $from,
                        'to_node_key' => $to,
                        'data_type' => in_array($dataType, ['text', 'json', 'file', 'link', 'any'], true) ? $dataType : 'text',
                    ];
                }
            }
        }
        if ($edges === [] && count($nodes) > 1) {
            for ($i = 0; $i < count($nodes) - 1; $i++) {
                $edges[] = ['from_node_key' => $nodes[$i]['node_key'], 'to_node_key' => $nodes[$i + 1]['node_key']];
            }
        }

        $graphJson = json_encode(['nodes' => $nodes, 'edges' => $edges], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($flowId > 0) {
            $flow = $this->flowModel->clearData()->load($flowId)->fetch();
            if (!$flow->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
            }
            $prevStatus = (string)$flow->getData(AgentFlow::schema_fields_STATUS);
            // 项目绑定可更新（请求显式带 project_id 时）：派单/节点任务依赖 project_id
            if (array_key_exists('project_id', $data)) {
                $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, $projectId));
            }
        } else {
            $prevStatus = '';
            // clearData 清掉共享实例上可能残留的上一个流程主键，保证走 INSERT
            $flow = $this->flowModel->clearData();
            $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, $projectId));
        }

        $flow->setData(AgentFlow::schema_fields_NAME, $name);
        $flow->setData(AgentFlow::schema_fields_DESCRIPTION, $description);
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, $graphJson);
        // 牵头角色（2026-12-05 流程韧性）：scope=flow 巡检的执行者。0=未指定
        // （运行时回退拓扑末节点角色）；显式给出时校验角色存在
        if (array_key_exists('lead_role_id', $data)) {
            $leadRoleId = (int)$data['lead_role_id'];
            if ($leadRoleId > 0) {
                try {
                    $leadRole = clone $this->roleModel;
                    $leadRole->clearData()->load($leadRoleId)->fetch();
                    if (!$leadRole->getId()) {
                        $leadRoleId = 0;
                    }
                } catch (\Throwable) {
                    $leadRoleId = 0;
                }
            }
            $flow->setData(AgentFlow::schema_fields_LEAD_ROLE_ID, $leadRoleId > 0 ? $leadRoleId : null);
        }
        $flow->setData(AgentFlow::schema_fields_STATUS, $status);
        if (!$flowId) {
            $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        } else {
            $flow->setData(AgentFlow::schema_fields_VERSION, (int)$flow->getData(AgentFlow::schema_fields_VERSION) + 1);
        }
        $flow->save();

        // 状态降级为 disabled：立即级联收敛（在途 run 取消 + 节点巡检停用），不等 cron；
        // 恢复 active 时由 PatrolRunner::syncNodePatrols 自动重建巡检
        if ($status === AgentFlow::STATUS_DISABLED && $prevStatus !== AgentFlow::STATUS_DISABLED) {
            try {
                $health = ObjectManager::getInstance(\Weline\Agent\Service\AgentHealthService::class);
                $health->sweepDisabledFlowRuns((int)$flow->getId());
                $health->sweepDisabledFlowPatrols((int)$flow->getId());
            } catch (\Throwable) {
            }
        }

        return $this->fetchJson([
            'success' => true,
            'msg' => __('已保存'),
            'data' => ['flow_id' => (int)$flow->getId(), 'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION)],
        ]);
    }

    /**
     * 画布自动同步：宽松持久化（允许未配置节点 role_id=0/flow_id=0、允许空 graph），
     * 供前端画布变更后防抖/即时落库——保证节点助手/派单/优化等按 node_key
     * 引用服务端 graph 时一定命中（「新加节点立即成为空节点」）。
     * POST /agent/api/v1/flow/canvas-sync
     *   {flow_id?, name?, description?, project_id?, graph, base_version?}
     * 与 postSave 差异：不强制角色/子流程/名称/最少节点；status 不改（新建=draft）；
     * base_version 乐观锁——服务端版本已前进时拒绝覆盖（防助手补丁被静默冲掉），
     * 返回 conflict+version 由前端提示刷新。
     */
    public function postCanvasSync()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $graph = $data['graph'] ?? null;
        if (!is_array($graph)) {
            return $this->fetchJson(['success' => false, 'msg' => __('graph 必须为对象')]);
        }

        // node_key 预去重（normalizeGraphShape 之前），保证 edges 归一化引用一致
        $rawNodes = (array)($graph['nodes'] ?? []);
        $seen = [];
        foreach ($rawNodes as $i => &$rn) {
            if (!is_array($rn)) {
                continue;
            }
            $key = trim((string)($rn['node_key'] ?? ''));
            if ($key === '') {
                $key = 'node_' . ($i + 1);
            }
            if (isset($seen[$key])) {
                $key .= '_' . ($i + 1);
            }
            $seen[$key] = true;
            $rn['node_key'] = $key;
        }
        unset($rn);
        $graph['nodes'] = $rawNodes;

        $normalized = (new FlowCanvasService())->normalizeGraphShape($graph);
        $nodes = (array)$normalized['nodes'];
        $edges = (array)$normalized['edges'];
        if (count($nodes) > 100) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点数超过上限')]);
        }

        $oldGraphJson = '';
        $oldName = '';
        $oldDesc = '';
        $oldProjectId = -1;
        if ($flowId > 0) {
            $flow = $this->flowModel->clearData()->load($flowId)->fetch();
            if (!$flow->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
            }
            // BUG-163：净态比对用旧值快照——setData 会覆写内存值，
            // 比对必须在写入前定格（否则自比恒真，零变化检测永不命中）
            $oldGraphJson = (string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON);
            $oldName = (string)$flow->getData(AgentFlow::schema_fields_NAME);
            $oldDesc = (string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION);
            $oldProjectId = (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID);
            // 乐观锁：画布版本已被他人（助手 patch 等）推进 → 拒绝静默覆盖
            $baseVersion = isset($data['base_version']) ? (int)$data['base_version'] : null;
            $curVersion = (int)$flow->getData(AgentFlow::schema_fields_VERSION);
            if ($baseVersion !== null && $baseVersion !== $curVersion) {
                return $this->fetchJson([
                    'success' => false,
                    'conflict' => true,
                    'msg' => __('画布已被更新，请刷新后再改'),
                    'data' => ['version' => $curVersion],
                ]);
            }
        } else {
            // clearData 清掉共享实例上可能残留的上一个流程主键，保证走 INSERT
            $flow = $this->flowModel->clearData();
            $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, (int)($data['project_id'] ?? 0)));
            $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
            $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        }

        $name = trim((string)($data['name'] ?? ''));
        if ($name !== '') {
            $flow->setData(AgentFlow::schema_fields_NAME, mb_substr($name, 0, 120));
        } elseif ($flowId <= 0) {
            $flow->setData(AgentFlow::schema_fields_NAME, '未命名流程');
        }
        if (isset($data['description'])) {
            $flow->setData(AgentFlow::schema_fields_DESCRIPTION, mb_substr((string)$data['description'], 0, 500));
        }
        if ($flowId > 0 && array_key_exists('project_id', $data)) {
            $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, (int)$data['project_id']));
        }
        // 牵头角色（2026-12-05 流程韧性）：0/null=未指定（运行时回退末节点角色）
        if (array_key_exists('lead_role_id', $data)) {
            $leadRoleId = max(0, (int)$data['lead_role_id']);
            if ($leadRoleId > 0) {
                try {
                    $leadRole = clone $this->roleModel;
                    $leadRole->clearData()->load($leadRoleId)->fetch();
                    if (!$leadRole->getId()) {
                        $leadRoleId = 0;
                    }
                } catch (\Throwable) {
                    $leadRoleId = 0;
                }
            }
            $flow->setData(AgentFlow::schema_fields_LEAD_ROLE_ID, $leadRoleId > 0 ? $leadRoleId : null);
        }
        // BUG-163（2026-11-30）：净态零变化 autosave 也推进版本——undo/redo 链
        // 6 次探针操作净态不变却 6 个版本号，历史可读性劣化可预期。框架模型
        // 无脏跟踪，按值比对四大可变字段（图归一化后 JSON 串/名称/描述/项目），
        // 全同则不写库不推进版本直接返回当前版本——幂等 autosave 语义。
        $newGraphJson = json_encode(['nodes' => $nodes, 'edges' => $edges], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($flowId > 0) {
            $newName = $name !== '' ? mb_substr($name, 0, 120) : $oldName;
            $unchanged = $oldGraphJson === (string)$newGraphJson
                && $oldName === $newName
                && (!isset($data['description']) || $oldDesc === mb_substr((string)$data['description'], 0, 500))
                && (!array_key_exists('project_id', $data) || $oldProjectId === max(0, (int)$data['project_id']));
            if ($unchanged) {
                return $this->fetchJson([
                    'success' => true,
                    'data' => [
                        'flow_id' => (int)$flow->getId(),
                        'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION),
                        'unchanged' => true,
                    ],
                ]);
            }
        }
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, $newGraphJson);
        if ($flowId > 0) {
            $flow->setData(AgentFlow::schema_fields_VERSION, (int)$flow->getData(AgentFlow::schema_fields_VERSION) + 1);
        }
        $flow->save();

        return $this->fetchJson([
            'success' => true,
            'data' => ['flow_id' => (int)$flow->getId(), 'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION)],
        ]);
    }

    public function getRuns()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $query = $this->runModel->reset()
            ->order(AgentFlowRun::schema_fields_CREATED_TIME, 'DESC')
            ->limit(50);
        if ($flowId > 0) {
            $query->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId);
        }
        $rows = $query->select()->fetchArray();

        $runs = [];
        $runStatInput = [];
        foreach ($rows as $row) {
            $rid = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
            $pid = (int)($row[AgentFlowRun::schema_fields_PROJECT_ID] ?? 0);
            $runs[] = [
                'run_id' => $rid,
                'flow_id' => (int)($row[AgentFlowRun::schema_fields_FLOW_ID] ?? 0),
                'status' => (string)($row[AgentFlowRun::schema_fields_STATUS] ?? ''),
                // BUG-79：运行面板重开/跨窗口旁观需要 task_id 接 task-events 游标轮询
                'task_id' => (string)($row[AgentFlowRun::schema_fields_TASK_ID] ?? ''),
                'input_text' => mb_substr((string)($row[AgentFlowRun::schema_fields_INPUT_TEXT] ?? ''), 0, 200),
                'created_time' => (int)($row[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0),
                'finished_time' => (int)($row[AgentFlowRun::schema_fields_FINISHED_TIME] ?? 0),
            ];
            $runStatInput[] = ['run_id' => $rid, 'flow_id' => (int)($row[AgentFlowRun::schema_fields_FLOW_ID] ?? 0), 'project_id' => $pid];
        }

        // 每 run 统计：tokens/产物数/牵头人会话（异步展开详情用）
        $runStats = [];
        try {
            $runStats = ObjectManager::getInstance(FlowStatsService::class)->statsForRuns($runStatInput);
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'stats_for_runs');
        }
        foreach ($runs as &$run) {
            $st = $runStats[(int)$run['run_id']] ?? null;
            $run['tokens'] = (int)($st['tokens'] ?? 0);
            $run['deliverable_count'] = (int)($st['deliverable_count'] ?? 0);
            $run['session_id'] = (int)($st['session_id'] ?? 0);
        }
        unset($run);

        return $this->fetchJson(['success' => true, 'data' => ['runs' => $runs]]);
    }

    public function getRun()
    {
        $runId = (int)$this->request->getParam('id', 0);
        if ($runId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('运行 ID 无效')]);
        }
        $run = $this->runModel->clearData()->load($runId)->fetch();
        if (!$run->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('运行不存在')]);
        }

        $nodeRuns = [];
        try {
            $nodeRunModel = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class);
            $rows = $nodeRunModel->reset()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'ASC')
                ->select()
                ->fetchArray();
            foreach ($rows as $row) {
                $nodeRuns[] = [
                    'node_run_id' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0),
                    'node_key' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY] ?? ''),
                    'status' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS] ?? ''),
                    'output' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_OUTPUT] ?? ''),
                    'duration_ms' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_DURATION_MS] ?? 0),
                    'input_summary' => mb_substr((string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_INPUT_SUMMARY] ?? ''), 0, 500),
                    'started_time' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STARTED_TIME] ?? 0),
                    'finished_time' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_FINISHED_TIME] ?? 0),
                    'agent_code' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_AGENT_CODE] ?? ''),
                    'role_id' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_ROLE_ID] ?? 0),
                    'error' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_ERROR] ?? ''),
                    'retry_count' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RETRY_COUNT] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'node_runs_query');
        }

        $result = json_decode((string)$run->getData(AgentFlowRun::schema_fields_RESULT_JSON), true);

        // 单 run 统计：tokens/产物数/牵头人会话
        $runStat = ['tokens' => 0, 'deliverable_count' => 0, 'session_id' => 0];
        try {
            $st = ObjectManager::getInstance(FlowStatsService::class)->statsForRuns([[
                'run_id' => $runId,
                'flow_id' => (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID),
                'project_id' => (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
            ]]);
            $runStat = $st[$runId] ?? $runStat;
        } catch (\Throwable) {
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'run' => [
                    'run_id' => $runId,
                    'flow_id' => (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID),
                    'status' => (string)$run->getData(AgentFlowRun::schema_fields_STATUS),
                    'task_id' => (string)$run->getData(AgentFlowRun::schema_fields_TASK_ID),
                    'input_text' => (string)$run->getData(AgentFlowRun::schema_fields_INPUT_TEXT),
                    'result' => is_array($result) ? $result : null,
                    'node_runs' => $nodeRuns,
                    'tokens' => (int)$runStat['tokens'],
                    'deliverable_count' => (int)$runStat['deliverable_count'],
                    'session_id' => (int)$runStat['session_id'],
                    'created_time' => (int)$run->getData(AgentFlowRun::schema_fields_CREATED_TIME),
                    'finished_time' => (int)$run->getData(AgentFlowRun::schema_fields_FINISHED_TIME),
                ],
            ],
        ]);
    }

    /**
     * 节点执行清单：该节点在历次 run 中的全部执行记录（观察抽屉「执行」tab 数据源）
     * GET /agent/api/v1/flow/node-runs?flow_id&node_key
     *
     * 取代前端逐 run 懒加载的 N+1：一次返回 join run 状态/时间的倒序清单，
     * 含 agent_code/model/error/retry_count/duration/输入摘要/输出截断。
     */
    public function getNodeRuns()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $nodeKey = trim((string)$this->request->getParam('node_key', ''));
        if ($flowId <= 0 || $nodeKey === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('参数缺失')]);
        }
        $nodeRuns = [];
        $runIds = [];
        try {
            $rows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_FLOW_ID, $flowId)
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey)
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $nr = \Weline\Agent\Model\AgentFlowNodeRun::class;
                $nodeRuns[] = [
                    'node_run_id' => (int)($row[$nr::schema_fields_NODE_RUN_ID] ?? 0),
                    'run_id' => (int)($row[$nr::schema_fields_RUN_ID] ?? 0),
                    'status' => (string)($row[$nr::schema_fields_STATUS] ?? ''),
                    'agent_code' => (string)($row[$nr::schema_fields_AGENT_CODE] ?? ''),
                    'model_code' => (string)($row[$nr::schema_fields_MODEL_CODE] ?? ''),
                    'role_id' => (int)($row[$nr::schema_fields_ROLE_ID] ?? 0),
                    'error' => (string)($row[$nr::schema_fields_ERROR] ?? ''),
                    'retry_count' => (int)($row[$nr::schema_fields_RETRY_COUNT] ?? 0),
                    'duration_ms' => (int)($row[$nr::schema_fields_DURATION_MS] ?? 0),
                    'input_summary' => mb_substr((string)($row[$nr::schema_fields_INPUT_SUMMARY] ?? ''), 0, 500),
                    'output' => mb_substr((string)($row[$nr::schema_fields_OUTPUT] ?? ''), 0, 2000),
                    'started_time' => (int)($row[$nr::schema_fields_STARTED_TIME] ?? 0),
                    'finished_time' => (int)($row[$nr::schema_fields_FINISHED_TIME] ?? 0),
                ];
                $rid = (int)($row[$nr::schema_fields_RUN_ID] ?? 0);
                if ($rid > 0) {
                    $runIds[$rid] = true;
                }
            }
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询数据'))]);
        }

        // join run 状态/创建时间（组头展示 run#N · 状态 · 时长）
        $runMap = [];
        if ($runIds !== []) {
            try {
                $rrows = (clone $this->runModel)->reset()->clearQuery()
                    ->where(AgentFlowRun::schema_fields_RUN_ID, array_keys($runIds), 'IN')
                    ->select()->fetchArray();
                foreach ((array)$rrows as $rr) {
                    if (!is_array($rr)) {
                        continue;
                    }
                    $rid = (int)($rr[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                    $runMap[$rid] = [
                        'status' => (string)($rr[AgentFlowRun::schema_fields_STATUS] ?? ''),
                        'created_time' => (int)($rr[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0),
                        'finished_time' => (int)($rr[AgentFlowRun::schema_fields_FINISHED_TIME] ?? 0),
                    ];
                }
            } catch (\Throwable $e) {
                \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'run_map_query');
            }
        }
        foreach ($nodeRuns as &$nr) {
            $rm = $runMap[(int)$nr['run_id']] ?? null;
            $nr['run_status'] = (string)($rm['status'] ?? '');
            $nr['run_created_time'] = (int)($rm['created_time'] ?? 0);
        }
        unset($nr);

        return $this->fetchJson(['success' => true, 'data' => ['node_runs' => $nodeRuns, 'total' => count($nodeRuns)]]);
    }

    /**
     * 节点异常统一时间线（观察抽屉「异常」tab 数据源）
     * GET /agent/api/v1/flow/node-errors?flow_id&node_key
     *
     * 聚合四类成因 [{time,kind,title,detail,ref}] 按时间倒序：
     *  ① node_failed：node_run.error（失败完整错误）
     *  ② node_retry：trajectory kind=flow_node_retry（节点级重试每次一条）
     *  ③ llm_retry/llm_failover：trajectory kind=event_llm_retry/event_llm_failover
     *     （bus_ctx_extra 归因后 payload 带 node_key/flow_run_id）
     *  ④ filelock：node_anomaly 文件锁标记（含 resolved 历史）
     */
    public function getNodeErrors()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $nodeKey = trim((string)$this->request->getParam('node_key', ''));
        if ($flowId <= 0 || $nodeKey === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('参数缺失')]);
        }

        // 该节点全部 run_id / node_run_id（归因过滤用）
        $runIds = [];
        $nodeRunIds = [];
        $items = [];
        try {
            $nrRows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_FLOW_ID, $flowId)
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey)
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'DESC')
                ->limit(100)
                ->select()->fetchArray();
            $nrClass = \Weline\Agent\Model\AgentFlowNodeRun::class;
            foreach ((array)$nrRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $nrid = (int)($row[$nrClass::schema_fields_NODE_RUN_ID] ?? 0);
                $rid = (int)($row[$nrClass::schema_fields_RUN_ID] ?? 0);
                if ($nrid > 0) {
                    $nodeRunIds[$nrid] = true;
                }
                if ($rid > 0) {
                    $runIds[$rid] = true;
                }
                // ① 失败错误
                $err = (string)($row[$nrClass::schema_fields_ERROR] ?? '');
                if ($err !== '') {
                    $items[] = [
                        'time' => (int)($row[$nrClass::schema_fields_FINISHED_TIME] ?? 0) ?: (int)($row[$nrClass::schema_fields_STARTED_TIME] ?? 0),
                        'kind' => 'node_failed',
                        'title' => __('节点执行失败'),
                        'detail' => $err,
                        'ref' => ['node_run_id' => $nrid, 'run_id' => $rid],
                    ];
                }
            }
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询数据'))]);
        }

        // ②③ 轨迹类：payload LIKE node_key 粗筛，再按 flow_run_id ∈ 本流程 run 精确过滤
        try {
            $likeNode = '%"node_key":"' . addcslashes($nodeKey, '\\%_') . '"%';
            $tjRows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentTrajectory::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentTrajectory::schema_fields_PAYLOAD_JSON, $likeNode, 'LIKE')
                ->order(\Weline\Agent\Model\AgentTrajectory::schema_fields_TRAJECTORY_ID, 'DESC')
                ->limit(400)
                ->select()->fetchArray();
            $tjClass = \Weline\Agent\Model\AgentTrajectory::class;
            foreach ((array)$tjRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $kind = (string)($row[$tjClass::schema_fields_KIND] ?? '');
                if (!in_array($kind, ['flow_node_retry', 'event_llm_retry', 'event_llm_failover'], true)) {
                    continue;
                }
                $payload = json_decode((string)($row[$tjClass::schema_fields_PAYLOAD_JSON] ?? ''), true);
                if (!is_array($payload)) {
                    continue;
                }
                $frid = (int)($payload['flow_run_id'] ?? 0);
                $nrid = (int)($payload['node_run_id'] ?? 0);
                // 归因过滤：flow_run_id 命中本流程 run，或 node_run_id 命中本节点 node_run
                $hit = ($frid > 0 && isset($runIds[$frid])) || ($nrid > 0 && isset($nodeRunIds[$nrid]));
                if (!$hit) {
                    continue;
                }
                if ((string)($payload['node_key'] ?? '') !== $nodeKey) {
                    continue;
                }
                $kindOut = match ($kind) {
                    'flow_node_retry' => 'node_retry',
                    'event_llm_retry' => 'llm_retry',
                    default => 'llm_failover',
                };
                $detailArr = $payload;
                unset($detailArr['session_id'], $detailArr['role_code']);
                $items[] = [
                    'time' => (int)($row[$tjClass::schema_fields_CREATED_TIME] ?? 0),
                    'kind' => $kindOut,
                    'title' => (string)($row[$tjClass::schema_fields_SUMMARY] ?? ''),
                    'detail' => json_encode($detailArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                    'ref' => ['node_run_id' => $nrid, 'run_id' => $frid, 'trajectory_id' => (int)($row[$tjClass::schema_fields_TRAJECTORY_ID] ?? 0)],
                ];
            }
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'trajectory_query');
        }

        // ④ 文件锁异常（含已了结历史）
        try {
            $anRows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentNodeAnomaly::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentNodeAnomaly::schema_fields_FLOW_ID, $flowId)
                ->where(\Weline\Agent\Model\AgentNodeAnomaly::schema_fields_NODE_KEY, $nodeKey)
                ->order(\Weline\Agent\Model\AgentNodeAnomaly::schema_fields_ANOMALY_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            $anClass = \Weline\Agent\Model\AgentNodeAnomaly::class;
            foreach ((array)$anRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $st = (string)($row[$anClass::schema_fields_STATUS] ?? '');
                $detailRaw = (string)($row[$anClass::schema_fields_DETAIL] ?? '');
                $detailArr = json_decode($detailRaw, true);
                $items[] = [
                    'time' => (int)($row[$anClass::schema_fields_CREATED_AT] ?? 0),
                    'kind' => 'filelock',
                    'title' => $st === \Weline\Agent\Model\AgentNodeAnomaly::STATUS_RESOLVED
                        ? __('文件锁等待异常（已了结）')
                        : __('文件锁等待异常'),
                    'detail' => is_array($detailArr)
                        ? json_encode($detailArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                        : $detailRaw,
                    'ref' => ['anomaly_id' => (int)($row[$anClass::schema_fields_ANOMALY_ID] ?? 0), 'resolved' => $st === \Weline\Agent\Model\AgentNodeAnomaly::STATUS_RESOLVED ? 1 : 0],
                ];
            }
        } catch (\Throwable) {
        }

        usort($items, static fn(array $a, array $b): int => (int)$b['time'] <=> (int)$a['time']);
        return $this->fetchJson(['success' => true, 'data' => ['items' => array_values($items), 'total' => count($items)]]);
    }

    /**
     * 流程产物列表（时间倒序）：该流程全部 run 的节点产出
     * GET /agent/api/v1/flow/deliverables?flow_id=&limit=
     */
    public function getDeliverables()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $limit = max(1, min(200, (int)$this->request->getParam('limit', 100)));
        $runId = (int)$this->request->getParam('run_id', 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $items = [];
        $batches = [];
        $warnings = [];
        try {
            $svc = ObjectManager::getInstance(FlowStatsService::class);
            $items = $svc->deliverablesForFlow($flowId, $limit);
            $batches = $svc->batchesForFlow($flowId, 50);
        } catch (\Throwable $e) {
            // BUG-76：产物服务死掉时空吞 = 产物面板空壳与「还没产出」不可区分
            $warnings[] = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                ? __('产物清单加载失败：') . $_detail
                : __('产物清单加载失败，请稍后重试');
        }
        // 按批次（run_id）过滤：指定 run_id 时只返回该批产物
        if ($runId > 0) {
            $items = array_values(array_filter($items, static fn(array $it): bool => (int)($it['run_id'] ?? 0) === $runId));
        }
        return $this->fetchJson(['success' => true, 'data' => [
            'deliverables' => $items,
            'batches' => $batches,
            'active_run_id' => $runId,
            'warnings' => $warnings,
        ]]);
    }

    /**
     * 流程体检：结构规则 + AI 连线语义校验（扭头不对马嘴检测）
     * POST /agent/api/v1/flow/lint  {graph:{nodes,edges}} 或 {flow_id}，可选 model_code
     */
    public function postLint()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $graph = null;
        $flowId = (int)($data['flow_id'] ?? 0);
        if ($flowId > 0) {
            $flow = $this->flowModel->clearData()->load($flowId)->fetch();
            if ($flow->getId()) {
                $graph = $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON));
            }
        }
        if ($graph === null && isset($data['graph']) && is_array($data['graph'])) {
            $graph = $data['graph'];
        }
        if ($graph === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('graph 或 flow_id 必填')]);
        }

        // 两阶段体检（UX 验收修复 2026-11-27）：结构性检查秒回；AI 深度体检
        // 走独立 mode 异步调用——合并同步时 LLM 30s+ 直接把请求拖死，前端无声失败
        $mode = trim((string)($data['mode'] ?? 'full'));
        $lint = new FlowLintService();
        $issues = [];
        $aiError = '';
        if ($mode !== 'ai') {
            $issues = array_merge($issues, $lint->structuralLint($graph));
            // 能力体检合并输出（2026-12-01 立法）：角色技能×权限×工作区覆盖的
            // 必死配置病随体检按钮立即可见——不等启动/运行时才暴露。
            try {
                $gate = new \Weline\Agent\Service\FlowCapabilityGate();
                $lintProjectId = (int)($data['project_id'] ?? 0);
                if ($lintProjectId <= 0 && $flowId > 0 && isset($flow) && $flow->getId()) {
                    $lintProjectId = (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID);
                }
                $issues = array_merge($issues, $gate->check(
                    $graph,
                    \Weline\Agent\Service\FlowCapabilityGate::workdirRootForProjectId($lintProjectId)
                ));
            } catch (\Throwable) {
                // 能力体检异常不拖死结构/AI 结果
            }
        }
        if ($mode !== 'structural') {
            try {
                $issues = array_merge($issues, $lint->aiLint($graph, trim((string)($data['model_code'] ?? ''))));
            } catch (\Throwable $e) {
                // AI 体检失败不拖死结构结果：降级为提示行返回
                $aiError = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                    ? __('AI 深度体检失败：') . $_detail
                    : __('AI 深度体检暂时不可用，结构性检查结果不受影响');
            }
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'issues' => $issues,
                'ai_error' => $aiError,
                'mode' => $mode,
                'error_count' => count(array_filter($issues, static fn($i) => ($i['level'] ?? '') === 'error')),
                'warning_count' => count(array_filter($issues, static fn($i) => ($i['level'] ?? '') === 'warning')),
            ],
        ]);
    }

    /**
     * AI 创建流程：自然语言 → graph 草稿（不落库，前端载入编辑器后由用户保存）
     * POST /agent/api/v1/flow/generate  {prompt, project_id?, model_code?}
     */
    public function postGenerate()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $prompt = trim((string)($data['prompt'] ?? ''));
        if ($prompt === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('请描述要创建的流程')]);
        }

        // 角色目录注入：让 AI 用真实角色
        $roles = [];
        try {
            $rows = $this->roleModel->reset()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(100)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $roles[] = [
                        'role_id' => (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0),
                        'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                        'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                    ];
                }
            }
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'role_list_query');
        }
        // 可引用的已有流程（子流程节点候选）
        $flows = [];
        try {
            $frows = $this->flowModel->reset()
                ->where(AgentFlow::schema_fields_STATUS, '!=', AgentFlow::STATUS_DISABLED)
                ->order(AgentFlow::schema_fields_FLOW_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$frows as $row) {
                if (is_array($row)) {
                    $flows[] = [
                        'flow_id' => (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0),
                        'name' => (string)($row[AgentFlow::schema_fields_NAME] ?? ''),
                    ];
                }
            }
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'flow_list_query');
        }

        $roleText = implode('、', array_map(
            static fn($r) => $r['name'] . '(role_id=' . $r['role_id'] . ')',
            $roles
        ));
        $flowText = $flows === [] ? '无' : implode('、', array_map(
            static fn($f) => $f['name'] . '(flow_id=' . $f['flow_id'] . ')',
            $flows
        ));

        $aiPrompt = "你是多智能体流程编排器。根据用户需求生成一个流程图 JSON。\n"
            . "可用角色：{$roleText}\n可引用的已有流程（可作子流程节点 flow_id）：{$flowText}\n\n"
            . "用户需求：{$prompt}\n\n"
            . "只输出 JSON，不要其他文字。格式：\n"
            . "{\"name\":\"流程名\",\"description\":\"一句话描述\",\"nodes\":[{\"node_key\":\"英文key\",\"label\":\"中文名\",\"node_type\":\"role|flow\",\"role_id\":数字,\"flow_id\":数字或null,\"prompt_override\":\"可选提示词\",\"output_contract\":\"该节点产出什么\"}],\"edges\":[{\"from_node_key\":\"key\",\"to_node_key\":\"key\",\"data_type\":\"text|json|file|link|any\"}]}\n"
            . "规则：node_key 唯一小写；role 节点必须给 role_id；flow 节点必须给 flow_id 且 node_type=flow；edges 只允许指向已存在节点；默认串行链。";

        try {
            $params = ['prompt' => $aiPrompt];
            $modelCode = trim((string)($data['model_code'] ?? ''));
            if ($modelCode !== '') {
                $params['model_code'] = $modelCode;
            }
            $raw = w_query('ai', 'generateText', $params);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('AI 生成'))]);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 未返回内容')]);
        }
        // 提取 JSON（容忍代码块包裹）
        $jsonText = $raw;
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/', $raw, $m)) {
            $jsonText = $m[1];
        } elseif (preg_match('/\{[\s\S]*\}/', $raw, $m)) {
            $jsonText = $m[0];
        }
        $draft = json_decode($jsonText, true);
        if (!is_array($draft) || !isset($draft['nodes']) || !is_array($draft['nodes']) || $draft['nodes'] === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 返回无法解析为流程图'), 'data' => ['raw' => mb_substr($raw, 0, 2000)]]);
        }

        // 校验：role 节点 role_id 必须在角色目录内；flow 节点 flow_id 必须存在
        $validRoleIds = array_column($roles, 'role_id');
        $validFlowIds = array_column($flows, 'flow_id');
        $problems = [];
        foreach ($draft['nodes'] as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = (string)($node['node_type'] ?? 'role');
            if ($type === 'flow') {
                $fid = (int)($node['flow_id'] ?? 0);
                if (!in_array($fid, $validFlowIds, true)) {
                    $problems[] = '节点' . ($i + 1) . ' 引用了不存在的子流程';
                }
            } else {
                $rid = (int)($node['role_id'] ?? 0);
                if (!in_array($rid, $validRoleIds, true)) {
                    $problems[] = '节点' . ($i + 1) . ' 的 role_id=' . $rid . ' 不存在';
                }
            }
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'draft' => $draft,
                'problems' => $problems,
            ],
        ]);
    }

    /**
     * 画布会话：为流程编排助手/节点助手/节点任务建（或复用）绑定会话
     * POST /agent/api/v1/flow/canvas-session
     *   {flow_id, mode: build|assist|task, node_key?, name?, description?, project_id?}
     *
     * - build：flow_builder 角色，全流 scope（无 node_key）
     * - assist：flow_builder 角色，scope=当前节点+下游
     * - task：节点绑定角色本人，scope 同 assist（仅作上下文注入）
     * flow_id=0 且 mode=build 时自动建草稿流程，返回新 flow_id 供前端载入。
     */
    public function postCanvasSession()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $mode = (string)($data['mode'] ?? 'build');
        if (!in_array($mode, ['build', 'assist', 'task'], true)) {
            $mode = 'build';
        }
        $nodeKey = trim((string)($data['node_key'] ?? ''));

        $svc = new FlowCanvasService();

        // 未保存流程：build 模式自动落草稿，其余模式必须先有流程
        if ($flowId <= 0) {
            if ($mode !== 'build') {
                return $this->fetchJson(['success' => false, 'msg' => __('请先保存流程再使用该模式')]);
            }
            $flowId = $svc->createDraftFlow(
                trim((string)($data['name'] ?? '')),
                (int)($data['project_id'] ?? 0)
            );
        }
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        // 解析目标角色
        $role = null;
        if ($mode === 'task') {
            if ($nodeKey === '') {
                return $this->fetchJson(['success' => false, 'msg' => __('task 模式需要 node_key')]);
            }
            $node = null;
            foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                if ((string)($n['node_key'] ?? '') === $nodeKey) {
                    $node = $n;
                    break;
                }
            }
            if ($node === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
            }
            if ((string)($node['node_type'] ?? 'role') === 'flow') {
                return $this->fetchJson(['success' => false, 'msg' => __('子流程节点不支持节点会话')]);
            }
            $rid = (int)($node['role_id'] ?? 0);
            if ($rid <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点未绑定角色')]);
            }
            $role = clone $this->roleModel;
            $role->clearData()->load($rid)->fetch();
            if (!$role->getId()
                || (string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点角色不存在或已停用')]);
            }
        } else {
            if ($mode === 'assist' && $nodeKey === '') {
                return $this->fetchJson(['success' => false, 'msg' => __('assist 模式需要 node_key')]);
            }
            if ($mode === 'assist') {
                // 校验节点存在
                $found = false;
                foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                    if ((string)($n['node_key'] ?? '') === $nodeKey) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
                }
            }
            $role = clone $this->roleModel;
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, 'flow_builder')
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->find()->fetch();
            if (!$role->getId()) {
                // 专用助手缺失时回落系统默认全局助手（general，is_default=1）：
                // 默认助手即协助用户建流程的缺省角色，画布上下文按会话 flow_scope
                // 注入，与角色无关——在范围内直接能读，不硬报错阻断。
                $role = clone $this->roleModel;
                $role->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_IS_DEFAULT, 1)
                    ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                    ->find()->fetch();
            }
            if (!$role->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程生成助手角色未就绪，请先运行模块升级')]);
            }
        }

        $scope = [
            'flow_id' => $flowId,
            'node_key' => $mode === 'build' ? '' : $nodeKey,
        ];
        $contextId = 'flow_canvas:' . $mode . ':' . $flowId . ':' . $nodeKey;

        try {
            $sm = ObjectManager::getInstance(ChatSessionManager::class);
            // 复用：同角色+web 渠道+确定性 context_id 的活跃会话
            $existing = clone ObjectManager::getInstance(AgentChatSession::class);
            $existing->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_ROLE_ID, $role->getId())
                ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_WEB)
                ->where(AgentChatSession::schema_fields_CONTEXT_ID, $contextId)
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->find()->fetch();

            if ($existing->getId()) {
                // 对齐最新 scope（节点可能被重命名/移动）
                $meta = $existing->getMetadata();
                $meta['flow_scope'] = $scope;
                $meta['flow_mode'] = $mode;
                $existing->setMetadata($meta);
                $existing->save();
                $sessionId = (int)$existing->getId();
            } else {
                $session = $sm->createSession(
                    $role,
                    AgentChatSession::CHANNEL_WEB,
                    $contextId,
                    ['flow_scope' => $scope, 'flow_mode' => $mode],
                    [
                        'project_id' => (int)$flow['project_id'],
                        'default_model_code' => $this->pickCanvasModelCode(),
                    ]
                );
                $sessionId = (int)$session->getId();
            }
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('创建会话'))]);
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'session_id' => $sessionId,
                'flow_id' => $flowId,
                'mode' => $mode,
                'node_key' => $nodeKey,
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
                'flow_name' => (string)$flow['name'],
                'model_code' => $this->pickCanvasModelCode(),
            ],
        ]);
    }

    /**
     * 画布会话默认模型：优先本地/网关供应商（magpie/ollama 等），
     * 避免落到密钥失效的云端默认模型；无可用则返回 ''（走全局默认）。
     */
    private function pickCanvasModelCode(): string
    {
        try {
            $model = ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class);
            $rows = $model->reset()
                ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                ->limit(300)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return '';
        }
        $localSuppliers = ['magpie', 'ollama', 'lmstudio', 'vllm', 'workbuddy', 'pollinations', 'ai_work', 'local'];
        $fallback = '';
        $default = '';
        $preferred = '';
        // BUG-333（2026-12-03 R208，初稿误标 BUG-331 与定价残值案撞号后改正）：
        // 本地供应商行先过回环活性门——connection_status
        // 是年代快照谎言（账户 connection_test_time 全空实证），workbuddy（8788）
        // 服务死后其 glm-5.3-flash 行仍满足 preferred 条件命中画布默认，导致每次
        // 新会话先烧一跳 connect refused。死供应商行整体跳过（与 AgentEngine
        // supplierHasViableAccount 同语义）；探针故障保守放行。
        $supplierAlive = [];
        $supplierAliveCheck = function (string $supplier) use (&$supplierAlive): bool {
            if (!array_key_exists($supplier, $supplierAlive)) {
                $alive = true;
                try {
                    $baseUrl = '';
                    try {
                        $accountService = ObjectManager::getInstance(\Weline\Ai\Service\AccountService::class);
                        $account = $accountService->getAvailableAccount($supplier, true);
                        if ($account && $account->getId()) {
                            $baseUrl = trim((string)$account->getData('base_url'));
                        }
                    } catch (\Throwable) {
                    }
                    if ($baseUrl === '') {
                        $vendorBase = \Weline\Ai\Service\Provider\VendorConfigManager::getBaseUrl($supplier);
                        $baseUrl = trim((string)($vendorBase ?? ''));
                    }
                    if ($baseUrl !== '') {
                        $alive = ObjectManager::getInstance(\Weline\Ai\Service\ProviderLivenessProbe::class)->isAlive($baseUrl, $supplier);
                    }
                } catch (\Throwable) {
                    $alive = true; // 探针自身故障绝不锁活口
                }
                $supplierAlive[$supplier] = $alive;
            }
            return $supplierAlive[$supplier];
        };
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = trim((string)($row[\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE] ?? ''));
            if ($code === '') {
                continue;
            }
            $supplier = strtolower((string)($row[\Weline\Ai\Model\AiModel::schema_fields_SUPPLIER] ?? ''));
            if (in_array($supplier, $localSuppliers, true)) {
                if (!$supplierAliveCheck($supplier)) {
                    continue;
                }
                // 已验证可对话的本地模型优先，其次 magpie auto/* 网关模型
                if ($code === 'auto/glm-5.3-flash' || $code === 'glm-5.3-flash') {
                    $preferred = $code;
                    continue;
                }
                if (str_starts_with($code, 'auto/') && $fallback === '') {
                    $fallback = $code;
                }
                continue;
            }
            if ((int)($row[\Weline\Ai\Model\AiModel::schema_fields_IS_DEFAULT] ?? 0) === 1 && $default === '') {
                $default = $code;
            }
        }
        if ($preferred !== '') {
            return $preferred;
        }
        return $fallback !== '' ? $fallback : $default;
    }

    /**
     * 节点提示词 AI 优化：prompt-engineer 改写节点 prompt_override（不落库，前端回填编辑）
     * POST /agent/api/v1/flow/node-optimize {flow_id,node_key,instruction?,model_code?}
     */
    public function postNodeOptimize()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $nodeKey = trim((string)($data['node_key'] ?? ''));
        if ($flowId <= 0 || $nodeKey === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('flow_id/node_key 必填')]);
        }

        $svc = new \Weline\Agent\Service\FlowCanvasService();
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $node = null;
        foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
            if ((string)($n['node_key'] ?? '') === $nodeKey) {
                $node = $n;
                break;
            }
        }
        if ($node === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
        }

        // 角色默认提示词作为优化基线
        $rolePrompt = '';
        $rid = (int)($node['role_id'] ?? 0);
        if ($rid > 0) {
            $role = clone $this->roleModel;
            $role->clearData()->load($rid)->fetch();
            if ($role->getId()) {
                $rolePrompt = (string)$role->getData(AgentRole::schema_fields_SYSTEM_PROMPT);
            }
        }
        $current = trim((string)($node['prompt_override'] ?? ''));
        $base = $current !== '' ? $current : $rolePrompt;
        $instruction = trim((string)($data['instruction'] ?? ''));
        $nodeDesc = '节点「' . ($node['label'] ?? $nodeKey) . '」'
            . ' 类型=' . (string)($node['node_type'] ?? 'role')
            . ' 输出契约=' . mb_substr((string)($node['output_contract'] ?? ''), 0, 300);

        $aiPrompt = "你是提示词工程专家。请把下面的智能体节点提示词优化为高质量系统提示词。\n"
            . "要求：明确角色职责、输入来源（上游交接/总背景）、产出要求（对齐输出契约）、边界与禁止事项；"
            . "保留原意与专有名词；中文输出；只输出优化后的提示词正文，不要解释。\n\n"
            . "节点信息：{$nodeDesc}\n流程：{$flow['name']}\n"
            . ($instruction !== '' ? "用户额外要求：{$instruction}\n" : '')
            . "\n当前提示词：\n" . ($base !== '' ? $base : '（空，使用角色默认）') . "\n";

        try {
            $params = ['prompt' => $aiPrompt];
            $modelCode = trim((string)($data['model_code'] ?? ''));
            if ($modelCode === '') {
                $modelCode = $this->pickCanvasModelCode();
            }
            if ($modelCode !== '') {
                $params['model_code'] = $modelCode;
            }
            $raw = w_query('ai', 'generateText', $params);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('AI 优化'))]);
        }
        $optimized = is_string($raw) ? trim($raw) : '';
        if ($optimized === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 未返回内容')]);
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'node_key' => $nodeKey,
                'optimized_prompt' => $optimized,
                'base_was_role_default' => $current === '',
            ],
        ]);
    }

    /**
     * 节点下达任务：把指令派给节点绑定的角色（AgentTask + 审计）
     * POST /agent/api/v1/flow/node-task {flow_id,node_key,prompt,require_approval?,session_id?}
     */
    public function postNodeTask()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $nodeKey = trim((string)($data['node_key'] ?? ''));
        $prompt = trim((string)($data['prompt'] ?? ''));
        if ($flowId <= 0 || $nodeKey === '' || $prompt === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('flow_id/node_key/prompt 必填')]);
        }

        $svc = new \Weline\Agent\Service\FlowCanvasService();
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $node = null;
        foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
            if ((string)($n['node_key'] ?? '') === $nodeKey) {
                $node = $n;
                break;
            }
        }
        if ($node === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
        }
        if ((string)($node['node_type'] ?? 'role') === 'flow') {
            return $this->fetchJson(['success' => false, 'msg' => __('子流程节点不支持直接下达任务，请进入子流程操作')]);
        }
        $rid = (int)($node['role_id'] ?? 0);
        if ($rid <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点未绑定角色')]);
        }
        $role = clone $this->roleModel;
        $role->clearData()->load($rid)->fetch();
        if (!$role->getId()
            || (string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点角色不存在或已停用')]);
        }

        $projectId = (int)$flow['project_id'];
        if ($projectId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程未绑定项目，无法派单')]);
        }

        // 任务上下文前缀：节点身份 + 流程背景，保证角色知道自己在链路中的位置
        $nodeLabel = trim((string)($node['label'] ?? '')) !== ''
            ? (string)$node['label'] : $nodeKey;
        $taskPrompt = "【流程节点任务】流程「{$flow['name']}」节点「{$nodeLabel}」(key={$nodeKey}) 下达任务：\n"
            . $prompt;

        $dispatcher = \Weline\Framework\Manager\ObjectManager::getInstance(
            \Weline\Agent\Service\TeamDispatchService::class
        );
        $result = $dispatcher->dispatchForProject(
            $projectId,
            (string)$role->getData(AgentRole::schema_fields_CODE),
            $taskPrompt,
            !empty($data['require_approval']),
            'node',
            'flow:' . $flowId . ':' . $nodeKey,
            trim((string)($node['agent_code'] ?? ''))
        );

        return $this->fetchJson([
            'success' => (bool)($result['success'] ?? false),
            'msg' => $result['success'] ? __('任务已下达') : (string)($result['error'] ?? __('派单失败')),
            'data' => $result,
        ]);
    }

    /**
     * 删除流程：POST /agent/api/v1/flow/delete {flow_id, with_assets?}
     * 级联：节点产物按 with_assets 双路径（级联删除 / 保留+孤儿快照），
     * 执行日志（run/node_run）一律随流程删除。
     */
    /**
     * 流程生命周期管理：POST /agent/api/v1/flow/status {flow_id, status}
     *
     * 迁移规则（产品经理定稿）：
     *   →active   启用/恢复：draft/paused/disabled 均可
     *   →paused   暂停：仅 active（暂停是"暂缓"，语义上只能暂缓一个活着的流程）
     *   →disabled 禁用：draft/active/paused 均可
     *   draft 不可作为目标（草稿是出生态，不可逆）
     * 在途运行不受影响——暂停/禁用只挡新运行（用户心智=暂缓而非杀戮）。
     */
    public function postStatus()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        $target = trim((string)($data['status'] ?? ''));
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $allowed = [AgentFlow::STATUS_ACTIVE, AgentFlow::STATUS_PAUSED, AgentFlow::STATUS_DISABLED];
        if (!in_array($target, $allowed, true)) {
            return $this->fetchJson(['success' => false, 'msg' => __('非法目标状态（仅支持 active/paused/disabled）')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $current = (string)$flow->getData(AgentFlow::schema_fields_STATUS);
        if ($current === $target) {
            return $this->fetchJson(['success' => true, 'msg' => __('状态未变化'), 'data' => ['status' => $current]]);
        }
        if ($target === AgentFlow::STATUS_PAUSED && $current !== AgentFlow::STATUS_ACTIVE) {
            return $this->fetchJson(['success' => false, 'msg' => __('只有启用中的流程可以暂停；当前状态：%{1}', [$current])]);
        }
        $flow->setData(AgentFlow::schema_fields_STATUS, $target);
        $flow->save();
        $labels = [
            AgentFlow::STATUS_ACTIVE => (string)__('已启用'),
            AgentFlow::STATUS_PAUSED => (string)__('已暂停'),
            AgentFlow::STATUS_DISABLED => (string)__('已禁用'),
        ];
        return $this->fetchJson([
            'success' => true,
            'msg' => ($labels[$target] ?? $target) . (string)__('（在途运行不受影响）'),
            'data' => ['status' => $target, 'from' => $current],
        ]);
    }

    /**
     * 流程转定时触发：新建/更新绑定的调度任务（context.flow_id=flow_id）。
     * POST /agent/api/v1/flow/schedule  {flow_id, cron_expr, enabled?, action?}
     *   action=disable → 停用该流程的定时任务
     * 到期后 ScheduleRunner 以首个节点角色执行「flow.run start flow_id=N」提示词。
     */
    public function postSchedule()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $flowName = (string)$flow->getData(AgentFlow::schema_fields_NAME);
        $projectId = (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID);
        $act = trim((string)($data['action'] ?? 'save'));

        // 查找已绑定的该流程调度任务
        $existing = null;
        try {
            $rows = (clone ObjectManager::getInstance(AgentSchedule::class))
                ->reset()->clearQuery()
                ->order(AgentSchedule::schema_fields_SCHEDULE_ID, 'DESC')
                ->limit(500)
                ->select()->fetchArray();
            foreach ((array)$rows as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $ctx = json_decode((string)($s[AgentSchedule::schema_fields_CONTEXT] ?? ''), true);
                $bindFlow = is_array($ctx) ? (int)($ctx['flow_id'] ?? 0) : 0;
                if ($bindFlow <= 0) {
                    if (preg_match('/flow_id\s*=\s*(\d+)/', (string)($s[AgentSchedule::schema_fields_PROMPT] ?? ''), $m)) {
                        $bindFlow = (int)$m[1];
                    }
                }
                if ($bindFlow === $flowId) {
                    $existing = $s;
                    break;
                }
            }
        } catch (\Throwable) {
        }

        if ($act === 'disable' || $act === 'delete') {
            if ($existing === null) {
                return $this->fetchJson(['success' => true, 'msg' => __('该流程未绑定定时任务')]);
            }
            $schId = (int)($existing[AgentSchedule::schema_fields_SCHEDULE_ID] ?? 0);
            $model = ObjectManager::getInstance(AgentSchedule::class);
            if ($act === 'delete') {
                $model->clearData()->load($schId)->delete();
                return $this->fetchJson(['success' => true, 'msg' => __('定时任务已删除'), 'data' => ['schedule_id' => $schId]]);
            }
            $model->clearData()->load($schId)
                ->setData(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_DISABLED)
                ->save();
            return $this->fetchJson(['success' => true, 'msg' => __('定时任务已停用'), 'data' => ['schedule_id' => $schId, 'status' => AgentSchedule::STATUS_DISABLED]]);
        }

        // BUG-193：cron 缺省静默覆盖——此前 `$data['cron_expr'] ?? '0 8 * * *'`：
        // 用户只想改 enabled/其他字段不传 cron 时，既有调度的原触发时间被静默
        // 改写为每天 8 点（BUG-77 修了 enabled 同病灶，cron 这半边残留）。
        // 三分支语义：显式传参用显式值；未传且已有绑定调度 → 保留原 cron；仅新建时用默认。
        if (array_key_exists('cron_expr', $data) && trim((string)$data['cron_expr']) !== '') {
            $cronExpr = trim((string)$data['cron_expr']);
        } elseif ($existing !== null && trim((string)($existing[AgentSchedule::schema_fields_TRIGGER_EXPR] ?? '')) !== '') {
            $cronExpr = trim((string)$existing[AgentSchedule::schema_fields_TRIGGER_EXPR]);
        } else {
            $cronExpr = '0 8 * * *';
        }
        // BUG-92：BUG-49 旁路残余——此前只数 5 段不校验字段边界，
        // 「99 99 99 99 99」可落库（saveSchedule 通道有 validateCronExpr，
        // 本通道直写模型绕过了它）。垃圾 cron 落库后 calculateNextRun 兜底
        // time()+3600 静默变「每小时执行」，与 BUG-49 同病灶同后果。
        if ($cronExpr === '' || !AgentSchedule::validateCronExpr($cronExpr)) {
            return $this->fetchJson(['success' => false, 'msg' => __('触发时间格式不正确，请使用标准 Cron 表达式（分 时 日 月 周），如 0 9 * * * 表示每天 9 点')]);
        }
        // 牵头角色 = 首个节点 role_id（到期由它执行 flow.run 启动）
        $graph = $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON));
        $firstRoleId = 0;
        foreach (($graph['nodes'] ?? []) as $n) {
            $rid = (int)($n['role_id'] ?? 0);
            if ($rid > 0) {
                $firstRoleId = $rid;
                break;
            }
        }
        if ($firstRoleId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程没有可用角色节点，无法定时执行')]);
        }

        // BUG-92 第二病灶：调度提示词要求角色调 flow.run，但角色若没配 flow.run
        // 技能，调度从出生第一天起每次执行必然失败（生产实证：schedule#13 的
        // hanfu_analyst 技能清单无 flow.run）。定时一个流程 = 执行者必须有启动
        // 它的工具——缺失时自动补齐（与 TeamSetupSkill CEO 技能补齐同立法，
        // 纯增量不动存量），并在回执中如实告知。
        $skillGranted = false;
        try {
            $executorRole = clone $this->roleModel;
            $executorRole->clearData()->load($firstRoleId)->fetch();
            if ($executorRole->getId()) {
                $skills = $executorRole->getSkills();
                if (!in_array('flow.run', $skills, true)) {
                    $skills[] = 'flow.run';
                    $executorRole->setSkills($skills);
                    $executorRole->save();
                    $skillGranted = true;
                }
            }
        } catch (\Throwable $e) {
            // BUG-197：技能授予失败原空吞=调度触发的流程执行必失败且根因不可挖
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'schedule_skill_grant');
        }
        $prompt = '定时触发流程「' . $flowName . '」（flow_id=' . $flowId . '）：'
            . '调用 flow.run action=start flow_id=' . $flowId . ' skip_input=true 启动该流程。'
            . '流程失败就如实记录失败原因，禁止谎报。';
        $name = '流程定时·' . ($flowName !== '' ? $flowName : ('#' . $flowId));
        $context = [
            'flow_id' => $flowId,
            'project_id' => $projectId,
            'seed' => 'flow_schedule',
        ];

        $model = ObjectManager::getInstance(AgentSchedule::class);
        $model = $existing !== null
            ? $model->clearData()->load((int)($existing[AgentSchedule::schema_fields_SCHEDULE_ID] ?? 0))
            : clone $model;
        $model->setData(AgentSchedule::schema_fields_ROLE_ID, $firstRoleId);
        $model->setData(AgentSchedule::schema_fields_NAME, $name);
        $model->setData(AgentSchedule::schema_fields_DESCRIPTION, '由流程「' . $flowName . '」转成的定时触发');
        $model->setData(AgentSchedule::schema_fields_TRIGGER_TYPE, AgentSchedule::TRIGGER_CRON);
        $model->setData(AgentSchedule::schema_fields_TRIGGER_EXPR, $cronExpr);
        $model->setData(AgentSchedule::schema_fields_PROMPT, $prompt);
        // BUG-77：enabled 是可选参数——只改 cron 不传 enabled 时 !empty() 恒 false，
        // 会把运行中的调度静默停用还返回「已保存」。正确语义：
        //   显式传值 → 听用户的；更新缺省 → 沿用现有状态；新建缺省 → 启用（创建调度的心智就是让它跑）
        if (array_key_exists('enabled', $data)) {
            $targetStatus = !empty($data['enabled']) ? AgentSchedule::STATUS_ENABLED : AgentSchedule::STATUS_DISABLED;
        } elseif ($existing !== null) {
            $targetStatus = (string)($existing[AgentSchedule::schema_fields_STATUS] ?? AgentSchedule::STATUS_ENABLED);
        } else {
            $targetStatus = AgentSchedule::STATUS_ENABLED;
        }
        $model->setData(AgentSchedule::schema_fields_STATUS, $targetStatus);
        $model->setContext($context);
        $model->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, $model->calculateNextRun());
        $model->save();

        return $this->fetchJson([
            'success' => true,
            'msg' => $skillGranted
                ? __('定时触发已保存（已自动为执行角色补齐 flow.run 技能，否则调度无法启动流程）')
                : __('定时触发已保存'),
            'data' => [
                'schedule_id' => (int)$model->getId(),
                'cron_expr' => $cronExpr,
                'status' => (string)$model->getData(AgentSchedule::schema_fields_STATUS),
                'next_run_at' => (int)$model->getData(AgentSchedule::schema_fields_NEXT_RUN_AT),
                'role_id' => $firstRoleId,
                'skill_granted' => $skillGranted,
            ],
        ]);
    }

    public function postDelete()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        $withAssets = !empty($data['with_assets']);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $flowName = (string)$flow->getData(AgentFlow::schema_fields_NAME);
        $lifecycle = ObjectManager::getInstance(\Weline\Agent\Service\AssetLifecycleService::class);
        // 顺序硬约束：先按 run 清单处理产物（依赖 ref_id='{run_id}:{node_key}' 解析），再删 run，最后删流程行
        $assets = $lifecycle->handleFlowDeleted($flowId, $withAssets, $flowName !== '' ? $flowName : ('#' . $flowId));
        $runs = $lifecycle->cascadeFlowRuns($flowId);
        $flow->delete();

        return $this->fetchJson([
            'success' => true,
            'msg' => __('流程已删除'),
            'data' => ['assets' => $assets, 'runs' => $runs],
        ]);
    }

    /**
     * 复制流程：POST /agent/api/v1/flow/duplicate {flow_id}
     * 同项目内克隆 graph_json，名称加「（副本）」，状态回到 draft。
     */
    public function postDuplicate()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $src = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$src->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        // 先把源字段读进局部变量：flowModel->clearData() 会清空共享数据存储，
        // 若 $src 与模型共用存储，后建 $copy 会把 $src 的 name/graph 一并抹掉
        $srcProjectId = (int)$src->getData(AgentFlow::schema_fields_PROJECT_ID);
        $srcName = (string)$src->getData(AgentFlow::schema_fields_NAME);
        $srcDesc = (string)$src->getData(AgentFlow::schema_fields_DESCRIPTION);
        $srcGraph = (string)$src->getData(AgentFlow::schema_fields_GRAPH_JSON);
        // 模板实例禁止手动复制（2026-12-07 立法）：模板继承流程的唯一合法
        // 复制路径是「再继承一次模板」——绕过变量补全与版本追踪的复制会
        // 产生脱离模板治理的野生流程
        if ((int)$src->getData(AgentFlow::schema_fields_SOURCE_TEMPLATE_ID) > 0) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('该流程由系统模板继承生成，禁止手动复制。请通过模板继承创建新实例'),
            ]);
        }

        $copy = $this->flowModel->clearData();
        $copy->setData(AgentFlow::schema_fields_PROJECT_ID, $srcProjectId);
        $copy->setData(AgentFlow::schema_fields_NAME, mb_substr($srcName . '（副本）', 0, 255));
        $copy->setData(AgentFlow::schema_fields_DESCRIPTION, $srcDesc);
        $copy->setData(AgentFlow::schema_fields_GRAPH_JSON, $srcGraph);
        $copy->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
        $copy->setData(AgentFlow::schema_fields_VERSION, 1);
        $copy->save();

        return $this->fetchJson([
            'success' => true,
            'msg' => __('已复制'),
            'data' => ['flow_id' => (int)$copy->getId(), 'version' => 1],
        ]);
    }

    /**
     * 导出流程：GET /agent/api/v1/flow/export?id=
     * 返回可分享的 JSON 文本（weline-flow/1），含 name/description/graph。
     */
    public function getExport()
    {
        $flowId = (int)$this->request->getParam('id', 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        return $this->fetchJson(['success' => true, 'data' => $this->exportPayload($flow)]);
    }

    /** 导出载荷（getExport / getShare 共用）：format=weline-flow/1 */
    private function exportPayload(AgentFlow $flow): array
    {
        $graph = $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON));

        return [
            'format' => 'weline-flow/1',
            'exported_at' => time(),
            'name' => (string)$flow->getData(AgentFlow::schema_fields_NAME),
            'description' => (string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION),
            'graph' => $graph,
        ];
    }

    /**
     * 导入流程：POST /agent/api/v1/flow/import
     * body = 导出 JSON（或 {name,description,graph}）。节点 role_id/flow_id 按本机环境原样保留；
     * 导入后为 draft 状态，需在画布复核角色/子流程引用后启用。
     */
    public function postImport()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        // 兼容直接粘贴导出文本：body 可能是 {"format":"weline-flow/1",...} 或内嵌 data
        $graph = $data['graph'] ?? null;
        if (!is_array($graph) && isset($data['data']['graph']) && is_array($data['data']['graph'])) {
            $graph = $data['data']['graph'];
            $data = $data['data'];
        }

        return $this->fetchJson($this->createFlowFromPayload($data));
    }

    /**
     * 校验导出载荷并落库为 draft 流程（postImport / postImportUrl / 分享安装共用）。
     * @return array{success:bool,msg?:string,data?:array}
     */
    private function createFlowFromPayload(array $data): array
    {
        $graph = $data['graph'] ?? null;
        $format = (string)($data['format'] ?? '');
        if ($format !== '' && $format !== 'weline-flow/1') {
            return ['success' => false, 'msg' => __('不支持的流程格式：%{1}', [$format])];
        }
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            $name = __('导入的流程');
        }
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        if ($nodes === []) {
            return ['success' => false, 'msg' => __('流程至少需要一个节点')];
        }

        // 归一化校验（BUG-74）：node_key 必须非空且唯一——重复 key 穿透会让画布
        // 连线/运行归属错乱；json_encode 遇非法 UTF-8 返回 false，(string)false=''
        // 会落库空图还报「已导入」。
        $seenKeys = [];
        $roleIds = [];
        foreach ($nodes as $idx => $n) {
            if (!is_array($n)) {
                return ['success' => false, 'msg' => __('第 %{1} 个节点结构非法', [$idx + 1])];
            }
            $key = trim((string)($n['node_key'] ?? ''));
            if ($key === '') {
                return ['success' => false, 'msg' => __('第 %{1} 个节点缺少 node_key', [$idx + 1])];
            }
            if (isset($seenKeys[$key])) {
                return ['success' => false, 'msg' => __('节点 node_key 重复：%{1}', [$key])];
            }
            $seenKeys[$key] = true;
            $rid = (int)($n['role_id'] ?? 0);
            if ($rid > 0) {
                $roleIds[$rid] = true;
            }
        }
        $edges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        foreach ($edges as $e) {
            if (!is_array($e)) {
                continue;
            }
            // 悬空边（指向不存在的节点）提前拒绝：落库后 lint 才报会让用户以为导入成功
            $from = (string)($e['from_node_key'] ?? '');
            $to = (string)($e['to_node_key'] ?? '');
            if ($from !== '' && !isset($seenKeys[$from])) {
                return ['success' => false, 'msg' => __('存在指向未知节点的连线：%{1}', [$from])];
            }
            if ($to !== '' && !isset($seenKeys[$to])) {
                return ['success' => false, 'msg' => __('存在指向未知节点的连线：%{1}', [$to])];
            }
        }

        $graphJson = json_encode([
            'nodes' => $nodes,
            'edges' => $edges,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($graphJson === false || $graphJson === '') {
            return ['success' => false, 'msg' => __('流程内容编码失败（可能含非法字符）：%{1}', [json_last_error_msg()])];
        }

        // 角色存在性警告（不拒绝）：跨站导入的角色 ID 本机可能不存在，落库 draft 后画布复核
        $warnings = [];
        if ($roleIds !== []) {
            $missingRoles = [];
            foreach (array_keys($roleIds) as $rid) {
                $r = clone $this->roleModel;
                $r->clearData()->load((int)$rid)->fetch();
                if (!$r->getId()) {
                    $missingRoles[] = (int)$rid;
                }
            }
            if ($missingRoles !== []) {
                $warnings[] = __('以下角色在本机不存在，相关节点需在画布重新绑定：%{1}', [implode(', ', $missingRoles)]);
            }
        }

        $flow = $this->flowModel->clearData();
        $flow->setData(AgentFlow::schema_fields_PROJECT_ID, 0); // 导入默认全局流程，画布内可改项目
        $flow->setData(AgentFlow::schema_fields_NAME, mb_substr($name, 0, 255));
        $flow->setData(AgentFlow::schema_fields_DESCRIPTION, trim((string)($data['description'] ?? '')));
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, $graphJson);
        $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
        $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        $flow->save();

        return [
            'success' => true,
            'msg' => __('已导入'),
            'data' => ['flow_id' => (int)$flow->getId(), 'version' => 1, 'warnings' => $warnings],
        ];
    }

    /**
     * 开启/关闭流程分享：POST /agent/api/v1/flow/share
     * body = {flow_id, revoke?}。返回 share_token 与可复制的安装链接。
     */
    public function postShare()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        if (!empty($data['revoke'])) {
            (clone $this->flowModel)
                ->reset()->clearQuery()
                ->where(AgentFlow::schema_fields_FLOW_ID, (int)$flow->getId())
                ->update([AgentFlow::schema_fields_SHARE_TOKEN => null])
                ->fetch();
            $flow->setData(AgentFlow::schema_fields_SHARE_TOKEN, null);
            return $this->fetchJson(['success' => true, 'msg' => __('已关闭分享'), 'data' => ['shared' => false]]);
        }

        // 幂等：已开启则复用原令牌，分享链接不漂移
        $token = trim((string)$flow->getData(AgentFlow::schema_fields_SHARE_TOKEN));
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            $flow->setData(AgentFlow::schema_fields_SHARE_TOKEN, $token);
            $flow->save();
        }

        return $this->fetchJson([
            'success' => true,
            'msg' => __('已开启分享'),
            'data' => [
                'shared' => true,
                'share_token' => $token,
                'install_url' => '/agent/frontend/flow?share=' . $token,
            ],
        ]);
    }

    /**
     * 按分享令牌取流程导出载荷：GET /agent/api/v1/flow/share?token=
     */
    public function getShare()
    {
        $token = trim((string)$this->request->getParam('token', ''));
        if ($token === '' || strlen($token) > 64) {
            return $this->fetchJson(['success' => false, 'msg' => __('分享令牌无效')]);
        }
        $flow = clone $this->flowModel;
        $flow->reset()->clearQuery()
            ->where(AgentFlow::schema_fields_SHARE_TOKEN, $token)
            ->find()->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('分享不存在或已关闭')]);
        }

        return $this->fetchJson(['success' => true, 'data' => $this->exportPayload($flow)]);
    }

    /**
     * 从 URL 安装流程：POST /agent/api/v1/flow/import-url
     * body = {url}。支持两类：
     *  1) 站内分享链接 /agent/frontend/flow?share=<token>（直接解析令牌，不走 HTTP）
     *  2) 任意 http(s) URL 指向的流程 JSON（weline-flow/1 或 {name,description,graph}）
     */
    public function postImportUrl()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $url = trim((string)($data['url'] ?? ''));
        if ($url === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('请提供流程 URL')]);
        }

        // 站内分享链接：?share= / ?share_token= 参数直接命中令牌
        $shareToken = $this->extractShareToken($url);
        if ($shareToken !== null) {
            $flow = clone $this->flowModel;
            $flow->reset()->clearQuery()
                ->where(AgentFlow::schema_fields_SHARE_TOKEN, $shareToken)
                ->find()->fetch();
            if (!$flow->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('分享不存在或已关闭')]);
            }
            return $this->fetchJson($this->createFlowFromPayload($this->exportPayload($flow)));
        }

        $remote = $this->fetchRemoteFlowJson($url);
        if (!$remote['ok']) {
            return $this->fetchJson(['success' => false, 'msg' => $remote['msg']]);
        }
        $payload = json_decode($remote['body'], true);
        if (!is_array($payload)) {
            return $this->fetchJson(['success' => false, 'msg' => __('URL 内容不是合法 JSON')]);
        }
        // 兼容 API 信封 {success,data:{...}}（如本站 /flow/export 输出）
        if (isset($payload['data']) && is_array($payload['data'])
            && (isset($payload['data']['graph']) || isset($payload['data']['format']))) {
            $payload = $payload['data'];
        }

        return $this->fetchJson($this->createFlowFromPayload($payload));
    }

    /** 从分享链接中提取令牌；非分享链接返回 null。 */
    private function extractShareToken(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['query'])) {
            return null;
        }
        parse_str((string)$parts['query'], $query);
        $token = trim((string)($query['share'] ?? $query['share_token'] ?? ''));
        return $token !== '' && strlen($token) <= 64 ? $token : null;
    }

    /**
     * 服务端拉取远程流程 JSON（绕开浏览器 CORS）。仅 http/https，限大小与超时。
     *
     * SSRF 护栏（BUG-75）：裸 fetch 任意 URL + 自动跟随重定向 = 攻击者可借本站
     * 探测内网/云元数据（169.254.169.254）/loopback 服务。实现：
     *  - 禁用自动重定向，逐跳手工跟随，每一跳都重新过 SSRF 校验
     *  - 每一跳校验：scheme 白名单、host 非裸私网 IP、DNS 解析结果全部非公网才拒
     */
    private function fetchRemoteFlowJson(string $url): array
    {
        $maxBytes = 2 * 1024 * 1024;
        $maxHops = 3;
        $current = $url;

        for ($hop = 0; $hop <= $maxHops; $hop++) {
            $guard = $this->ssrfGuard($current);
            if (!$guard['ok']) {
                return ['ok' => false, 'msg' => $guard['msg']];
            }

            $received = 0;
            $buf = '';
            $headerBuf = '';
            $ch = curl_init($current);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false, // 手工逐跳：每跳重新过 SSRF 校验
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_USERAGENT => 'WelineAgent/1.0 flow-import',
                CURLOPT_HTTPHEADER => ['Accept: application/json, text/plain, */*'],
                CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headerBuf) {
                    $headerBuf .= $line;
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$received, &$buf, $maxBytes) {
                    $received += strlen($chunk);
                    if ($received > $maxBytes) {
                        return 0;
                    }
                    $buf .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $execOk = curl_exec($ch);
            $errno = curl_errno($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            if ($execOk === false || $errno !== 0) {
                return ['ok' => false, 'msg' => __('URL 拉取失败：%{1}', [curl_strerror($errno)])];
            }

            // 重定向：提取 Location 并解析相对路径，下一跳重新走 SSRF 校验
            if ($httpCode >= 300 && $httpCode < 400) {
                if ($hop >= $maxHops) {
                    return ['ok' => false, 'msg' => __('重定向次数超过上限')];
                }
                $location = '';
                foreach (preg_split('/\r?\n/', $headerBuf) ?: [] as $hl) {
                    if (stripos($hl, 'location:') === 0) {
                        $location = trim(substr($hl, 9));
                        break;
                    }
                }
                if ($location === '') {
                    return ['ok' => false, 'msg' => __('URL 返回 HTTP ') . $httpCode];
                }
                $current = $this->resolveRedirectUrl($current, $location);
                continue;
            }

            if ($httpCode < 200 || $httpCode >= 300) {
                return ['ok' => false, 'msg' => __('URL 返回 HTTP ') . $httpCode];
            }
            if ($received > $maxBytes) {
                return ['ok' => false, 'msg' => __('URL 内容超过 2MB 上限')];
            }

            return ['ok' => true, 'body' => $buf];
        }

        return ['ok' => false, 'msg' => __('重定向次数超过上限')];
    }

    /**
     * SSRF 校验：host 为裸 IP 时直接判定；为域名时解析全部 A/AAAA 记录，
     * 任一落入 loopback/私网/保留段即拒绝（DNS rebinding 多记录防御）。
     * @return array{ok:bool,msg?:string}
     */
    private function ssrfGuard(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'msg' => __('仅支持 http/https 链接')];
        }
        $host = trim((string)($parts['host'] ?? ''), '[]');
        if ($host === '') {
            return ['ok' => false, 'msg' => __('URL 缺少主机名')];
        }
        // 常见 loopback 主机名
        if (in_array(strtolower($host), ['localhost', 'localhost.localdomain', 'ip6-localhost'], true)) {
            return ['ok' => false, 'msg' => __('不允许访问本机地址')];
        }

        $isPublicIp = static function (string $ip): bool {
            // FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE：私网+保留段（含 169.254.x 云元数据）均判非公网
            return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        };

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!$isPublicIp($host)) {
                return ['ok' => false, 'msg' => __('不允许访问内网/本机地址')];
            }
            return ['ok' => true];
        }

        // 域名：解析全部记录，任一非公网即拒
        $ips = [];
        $v4 = @dns_get_record($host, DNS_A);
        foreach ((array)$v4 as $rec) {
            if (is_array($rec) && isset($rec['ip'])) {
                $ips[] = (string)$rec['ip'];
            }
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        foreach ((array)$v6 as $rec) {
            if (is_array($rec) && isset($rec['ipv6'])) {
                $ips[] = (string)$rec['ipv6'];
            }
        }
        if ($ips === []) {
            return ['ok' => false, 'msg' => __('主机名无法解析')];
        }
        foreach ($ips as $ip) {
            if (!$isPublicIp($ip)) {
                return ['ok' => false, 'msg' => __('目标主机解析到内网/保留地址，已拒绝')];
            }
        }
        return ['ok' => true];
    }

    /** 重定向 Location 相对地址解析（仅处理常见 ./ ../ /path 与协议相对） */
    private function resolveRedirectUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        if (str_starts_with($location, '//')) {
            $scheme = (string)(parse_url($base, PHP_URL_SCHEME) ?? 'https');
            return $scheme . ':' . $location;
        }
        $parts = parse_url($base);
        if (!is_array($parts)) {
            return $location;
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        // 相对路径：基于 base 目录解析
        $dir = preg_replace('#/[^/]*$#', '/', (string)($parts['path'] ?? '/')) ?: '/';
        return $origin . $dir . $location;
    }

    /** @return array{nodes?:array,edges?:array} */
    private function decodeGraph(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : ['nodes' => [], 'edges' => []];
    }

    /**
     * 取某 flow 的未解析变量名单（委托 FlowTemplateService，返回 [] 兜底）。
     *
     * @return string[]
     */
    private function unresolvedVarsOf(AgentFlow $flow): array
    {
        try {
            return ObjectManager::getInstance(FlowTemplateService::class)->unresolvedVarsForFlow($flow);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * POST merge {flow_ids:[...], lead_role_id?, name?, analyze_only?} —— R274 流程合并（手动入口）
     *
     * analyze_only=1：只返回重叠分析+牵头人候选（前端弹窗点选）；
     * 正式调用带 lead_role_id 直接执行（用户在弹窗里已做选择=已询问，
     * 与聊天入口共用同一 FlowMergeService::merge 确定性执行器）。
     */
    public function postMerge()
    {
        $body = $this->request->getBodyParams();
        $flowIds = array_values(array_filter(array_map('intval', (array)($body['flow_ids'] ?? []))));
        $svc = ObjectManager::getInstance(\Weline\Agent\Service\FlowMergeService::class);
        [$ok, $flowsOrErr] = $svc->loadFlows($flowIds);
        if (!$ok) {
            return $this->fetchJson(['success' => false, 'msg' => (string)$flowsOrErr]);
        }
        $flows = $flowsOrErr;
        $analysis = $svc->analyzeOverlap($flows);
        if (!empty($body['analyze_only'])) {
            return $this->fetchJson(['success' => true, 'data' => [
                'flows' => array_map(static fn($f) => [
                    'flow_id' => (int)$f['flow_id'],
                    'name' => (string)$f['name'],
                    'node_count' => count((array)$f['graph']['nodes']),
                ], $flows),
                'overlap_roles' => $analysis['overlap_roles'],
                'candidates' => $analysis['candidates'],
                'optimal_lead_role_id' => $svc->optimalLeadRoleId($flows, $analysis),
                'timeout_seconds' => \Weline\Agent\Service\FlowMergeService::TIMEOUT_SECONDS,
            ]]);
        }
        $leadRoleId = (int)($body['lead_role_id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        $result = $svc->merge($flowIds, $leadRoleId, $name);
        if (empty($result['success'])) {
            return $this->fetchJson(['success' => false, 'msg' => (string)($result['error'] ?? __('合并失败'))]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('合并完成'), 'data' => $result]);
    }

    /**
     * POST split {flow_id, node_keys:[...], lead_role_id?, schedule_cron?, name?, analyze_only?}
     * R274 流程拆解（手动入口）——与聊天入口共用 FlowMergeService::split。
     */
    public function postSplit()
    {
        $body = $this->request->getBodyParams();
        $flowId = (int)($body['flow_id'] ?? 0);
        $nodeKeys = array_values(array_filter(array_map('strval', (array)($body['node_keys'] ?? []))));
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('缺少 flow_id')]);
        }
        $svc = ObjectManager::getInstance(\Weline\Agent\Service\FlowMergeService::class);
        if (!empty($body['analyze_only'])) {
            $flow = ObjectManager::getInstance(FlowCanvasService::class)->loadFlow($flowId);
            if ($flow === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
            }
            $nodes = [];
            foreach ((array)$flow['graph']['nodes'] as $n) {
                $nodes[] = [
                    'node_key' => (string)($n['node_key'] ?? ''),
                    'role_id' => (int)($n['role_id'] ?? 0),
                    'label' => (string)($n['label'] ?? ''),
                ];
            }
            return $this->fetchJson(['success' => true, 'data' => [
                'flow_id' => $flowId,
                'name' => (string)$flow['name'],
                'nodes' => $nodes,
                'timeout_seconds' => \Weline\Agent\Service\FlowMergeService::TIMEOUT_SECONDS,
            ]]);
        }
        if ($nodeKeys === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('缺少 node_keys')]);
        }
        $result = $svc->split($flowId, $nodeKeys, [
            'lead_role_id' => (int)($body['lead_role_id'] ?? 0),
            'schedule_cron' => trim((string)($body['schedule_cron'] ?? '')),
            'name' => trim((string)($body['name'] ?? '')),
        ]);
        if (empty($result['success'])) {
            return $this->fetchJson(['success' => false, 'msg' => (string)($result['error'] ?? __('拆解失败')), 'data' => $result]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('拆解完成'), 'data' => $result]);
    }
}
