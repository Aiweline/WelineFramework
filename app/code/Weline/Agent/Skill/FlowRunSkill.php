<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Service\FlowCanvasService;
use Weline\Agent\Service\FlowRunPreflightService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\Resumable\TaskOwner;
use Weline\Framework\Service\Runtime\ResumableTaskOwnerResolver;

/**
 * 流程运行技能（flow.run）—— 智能体启动/预检/查询流程运行
 *
 * 什么时候用：
 * - 用户说「开始/运行/启动流程」：必须先 action=check_input 预检——
 *   verdict=ask 时把 question 原样转述给用户收集信息，收齐后带 input_text 调 start；
 *   verdict=ready 时直接 start（用户没给业务信息时 effective_input 已是最终输入，直接透传）。
 * - action=start：真正启动（服务端幂等门禁：同流程同时只允许一个活跃运行）。
 * - action=status：查询最近一次/进行中运行状态。
 *
 * 纪律：禁止跳过预检直接 start；禁止只口头声称「已启动」——只有 start 返回
 * success 才能告知用户已启动；启动后流程在画布自动跑，无需轮询，
 * 用户问进度时调 status 如实汇报。
 */
class FlowRunSkill implements SkillInterface
{
    public function getCode(): string
    {
        return 'flow.run';
    }

    public function getName(): string
    {
        return (string)__('流程运行');
    }

    public function getDescription(): string
    {
        return (string)__('启动/预检/查询流程运行：用户说开始运行时先 check_input 预检（缺参会返回逐节点询问 question，收集齐再 start），start 真正启动，status 查询运行状态');
    }

    public function getCategory(): string
    {
        return 'agent';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['check_input', 'start', 'status', 'cancel'],
                    'description' => (string)__('操作类型：check_input=启动预检（是否缺用户输入） start=启动运行 status=查询最近运行状态 cancel=取消进行中的运行'),
                ],
                'flow_id' => ['type' => 'integer', 'description' => (string)__('流程ID（画布会话可省略，自动取会话绑定流程）')],
                'input_text' => ['type' => 'string', 'description' => (string)__('运行输入：用户提供的业务信息/需求原文。check_input 时传用户已说的话，start 时传收集齐全后的完整输入')],
                'answers' => [
                    'type' => 'object',
                    'description' => (string)__('结构化答案（可选）：{node_key: 答案文本}，与 input_text 合并为最终输入；用户逐项回答时使用'),
                ],
                'skip_input' => [
                    'type' => 'boolean',
                    'description' => (string)__('true=用户明确说「直接运行/不用补充」时按流程既定目标启动（跳过信息收集）'),
                ],
                'force_run' => [
                    'type' => 'boolean',
                    'description' => (string)__('true=跳过能力体检硬闸强制启动（仅限用户逐项看过 capability_blocked 修复清单后明确要求强跑的极端场景；滥用=流程必死零产出）'),
                ],
            ],
            'required' => ['action'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return [];
    }

    public function isDangerous(): bool
    {
        return false;
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $action = strtolower(trim((string)($params['action'] ?? '')));
        $svc = new FlowCanvasService();
        $preflight = new FlowRunPreflightService();

        $flowId = (int)($params['flow_id'] ?? 0);
        if ($flowId <= 0) {
            $flowId = $this->scopeFlowId($context);
        }
        if ($flowId <= 0) {
            // BUG-160：指明合法发现通道——「让用户去画布打开」对无人值守链路是死路
            return SkillResult::error('缺少 flow_id（会话未绑定流程）。先用 flow.canvas(action=list) 发现可用流程拿到 flow_id 再重试；用户在场时才可请其在画布打开目标流程');
        }
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return SkillResult::error($this->flowNotFoundMessage($flowId));
        }

        // 模板实例变量校验：has_unresolved_vars=1 时禁止启动
        if (!empty($flow['has_unresolved_vars'])) {
            return SkillResult::error(
                '流程存在未解析变量，禁止运行。请先用 flow.canvas(action=resolve_vars) 补全变量后再启动',
                ['unresolved_vars' => $flow['unresolved_vars'] ?? []]
            );
        }

        return match ($action) {
            'check_input' => $this->actionCheckInput($flow, $params, $preflight),
            'start' => $this->actionStart($flow, $params, $preflight),
            'status' => $this->actionStatus($flow),
            'cancel' => $this->actionCancel($flow),
            default => SkillResult::error('未知 action: ' . $action . '（合法值：' . implode('、', $this->getParameters()['properties']['action']['enum'] ?? []) . '）'),
        };
    }

    /** 会话 metadata.flow_scope.flow_id */
    private function scopeFlowId(SkillContext $context): int
    {
        try {
            $meta = $context->getSession()->getMetadata();
            $fs = $meta['flow_scope'] ?? [];
            if (is_string($fs)) {
                $decoded = json_decode($fs, true);
                $fs = is_array($decoded) ? $decoded : [];
            }
            return (int)((is_array($fs) ? $fs : [])['flow_id'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * BUG-271：run_id/flow_id 混淆矫正信号（sess2694 实证 hanfu_ops 拿 run#132
     * 当 flow_id 撞裸拒绝零教学）。BUG-294 起实现上提 FlowCanvasService 单一出处，
     * 画布技能/写路径共用同一矫正文案。
     */
    private function flowNotFoundMessage(int $flowId): string
    {
        return (new FlowCanvasService())->flowNotFoundMessage($flowId);
    }

    /* ================= check_input ================= */

    private function actionCheckInput(array $flow, array $params, FlowRunPreflightService $preflight): SkillResult
    {
        $status = (string)$flow['status'];
        if ($status === 'disabled') {
            return SkillResult::error('流程已停用，不能启动。请先在画布把状态改为「启用」。');
        }
        if ($status === 'paused') {
            return SkillResult::error('流程处于暂停状态，请先在画布恢复为「启用」再运行。');
        }
        // 能力体检优先于输入收集（2026-12-01 立法）：配置必死时收集输入是无效劳动
        $capabilityBlocked = $this->capabilityVerdict($flow);
        if ($capabilityBlocked !== null) {
            return SkillResult::error(
                '流程能力体检未通过（角色配置存在必死缺陷），收集输入前必须先逐项修复：' . "\n" . $capabilityBlocked['fix_list']
                    . "\n" . '修复路径：用 role.manage save 给角色补 skills/permissions 授权，或后台角色管理表单编辑；'
                    . '用户逐项看过清单仍要强跑时才可带 force_run=true 启动。',
                ['verdict' => 'capability_blocked', 'issues' => $capabilityBlocked['issues'], 'fix_list' => $capabilityBlocked['fix_list']]
            );
        }
        $inputText = trim((string)($params['input_text'] ?? ''));
        $result = $preflight->evaluate($flow, $inputText);
        if (($result['verdict'] ?? '') === 'ready') {
            return SkillResult::success([
                'verdict' => 'ready',
                'effective_input' => $result['effective_input'],
                'next' => '信息就绪：直接调 flow.run(action=start, input_text=<effective_input 原样>) 启动',
            ], '启动预检通过：信息就绪');
        }
        return SkillResult::success([
            'verdict' => 'ask',
            'nodes' => $result['nodes'],
            'question' => $result['question'],
            'next' => '缺用户输入：把 question 原样转述给用户（可润色语气但不得省略任何一项），'
                . '收集齐答案后调 flow.run(action=start, input_text=<用户答案汇总>) 启动；'
                . '用户明确说「直接运行」时用 skip_input=true 启动',
        ], '启动预检：缺少用户输入，需要询问');
    }

    /**
     * 能力体检裁决（check_input/start 共用）：error 级问题存在时返回
     * {issues, fix_list}，否则 null。体检基础设施异常放行（执行期 validate 兜底，
     * 门是防线不是单点）。
     *
     * @return array{issues:list<array>,fix_list:string}|null
     */
    private function capabilityVerdict(array $flow): ?array
    {
        try {
            $gate = new \Weline\Agent\Service\FlowCapabilityGate();
            $issues = $gate->check(
                is_array($flow['graph'] ?? null) ? $flow['graph'] : [],
                \Weline\Agent\Service\FlowCapabilityGate::workdirRootForProjectId((int)($flow['project_id'] ?? 0))
            );
            if (!$gate->hasErrors($issues)) {
                return null;
            }
            return ['issues' => $issues, 'fix_list' => $gate->renderFixList($issues)];
        } catch (\Throwable) {
            return null;
        }
    }

    /* ================= start ================= */

    private function actionStart(array $flow, array $params, FlowRunPreflightService $preflight): SkillResult
    {
        $status = (string)$flow['status'];
        if ($status === 'disabled') {
            return SkillResult::error('流程已停用，不能启动。');
        }
        if ($status === 'paused') {
            return SkillResult::error('流程处于暂停状态，请先恢复再运行。');
        }

        // 能力体检硬闸（2026-12-01 立法）：error 判据全是数学上必死（零可用
        // 技能/技能零授权/fs.write scope 不覆盖工作区）——不放行必死启动。
        // force_run=true 显式逃生门：用户逐项看过修复清单后明确要求强跑的场景。
        if (empty($params['force_run'])) {
            $capabilityBlocked = $this->capabilityVerdict($flow);
            if ($capabilityBlocked !== null) {
                return SkillResult::error(
                    '启动被拒绝：流程能力体检未通过（角色配置存在必死缺陷），强行启动必然烧完 token 零产出。请逐项修复：' . "\n" . $capabilityBlocked['fix_list']
                        . "\n" . '修复路径：用 role.manage save 给角色补 skills/permissions 授权（建议授权串见清单），或后台角色管理表单编辑；'
                        . '用户逐项看过清单仍明确要求强跑时，才可带 force_run=true 重试。',
                    ['verdict' => 'capability_blocked', 'issues' => $capabilityBlocked['issues'], 'fix_list' => $capabilityBlocked['fix_list']]
                );
            }
        }

        $inputText = trim((string)($params['input_text'] ?? ''));
        $skipInput = !empty($params['skip_input']);
        $result = $preflight->evaluate($flow, $inputText);

        // 服务端二次门禁：缺参且未明确跳过时拒绝启动（防智能体跳过预检）
        if (($result['verdict'] ?? '') === 'ask' && !$skipInput) {
            // 带结构化答案时尝试合并后再判
            $answers = $params['answers'] ?? null;
            if (is_array($answers)) {
                $inputText = $preflight->mergeInput($inputText, $result['nodes'], $answers);
                $result = $preflight->evaluate($flow, $inputText);
            }
            if (($result['verdict'] ?? '') === 'ask') {
                return SkillResult::error(
                    '启动被拒绝：流程节点需要用户输入信息。请先向用户收集：' . $result['question'],
                    ['verdict' => 'ask', 'nodes' => $result['nodes'], 'question' => $result['question']]
                );
            }
        }

        $effectiveInput = ($result['verdict'] ?? '') === 'ready'
            ? (string)$result['effective_input']
            : FlowRunPreflightService::DEFAULT_INPUT;
        if ($skipInput && trim($effectiveInput) === '') {
            $effectiveInput = FlowRunPreflightService::DEFAULT_INPUT;
        }

        // BUG-79：客户端租约通道（startForOwner）启动的运行在用户关页/切页 10 分钟后
        // 被 watchdog 以 client_lease_expired 整杀——智能体对用户的承诺「流程在画布自动跑，
        // 无需轮询」从未兑现。流程运行是无人值守自动化，正确生命周期是 system liveness：
        // 服务端系统身份起跑、归属冻结进 business key。这一改同时修掉调度触发链路的隐藏死症：
        // 定时触发时角色在 runner 进程内执行，owner 解析根本没有浏览器上下文（历史链全靠侥幸）。
        $attribution = 'agent';
        try {
            $owner = ObjectManager::getInstance(ResumableTaskOwnerResolver::class)->resolve();
            $attribution = $owner->area . ':' . $owner->principal;
        } catch (\Throwable) {
            // 非交互上下文（runner 内调度触发）：归属用会话/角色信息
            try {
                $roleName = (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);
                $attribution = 'agent:' . ($roleName !== '' ? $roleName : 'role') . ':' . $context->getSession()->getId();
            } catch (\Throwable) {
            }
        }

        $requestId = 'flow_skill_' . substr(md5((string)microtime(true) . random_int(0, 99999)), 0, 20);
        try {
            $runtime = ObjectManager::getInstance(\Weline\Framework\Runtime\Resumable\ResumableSystemTaskRuntimeInterface::class);
            $snapshot = $runtime->startSystem(
                'agent.flow_run',
                [
                    'flow_id' => (int)$flow['flow_id'],
                    'input_text' => $effectiveInput,
                    'project_id' => (int)$flow['project_id'],
                    'request_id' => $requestId,
                ],
                new \Weline\Framework\Runtime\Resumable\TaskOwner(
                    'system',
                    'system:skill:' . substr(preg_replace('/[^A-Za-z0-9._:-]/', '_', $attribution), 0, 90)
                ),
                \Weline\Framework\Runtime\Resumable\TaskPolicy::systemDefaults(),
                'agent.flow:' . hash('sha256', $attribution . "\0" . $requestId)
            );
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'active run')) {
                return SkillResult::error('启动被拒绝：该流程已有一个运行在进行中。可先用 action=status 查看进度，等它结束后再启动新运行。');
            }
            return SkillResult::error('启动失败：' . $msg);
        }

        return SkillResult::success([
            'task_id' => $snapshot->taskId,
            'flow_id' => (int)$flow['flow_id'],
            'input_text' => mb_substr($effectiveInput, 0, 200),
            'next' => '流程已启动，节点智能体正在依次干活。画布会自动显示运行进度；'
                . '如实告诉用户已启动，不要编造节点进度。用户问进展时调 flow.run(action=status)',
        ], '流程已启动');
    }

    /* ================= status ================= */

    private function actionStatus(array $flow): SkillResult
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, (int)$flow['flow_id'])
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return SkillResult::error('查询失败：' . $e->getMessage());
        }
        $row = is_array($rows[0] ?? null) ? $rows[0] : null;
        if ($row === null) {
            return SkillResult::success([
                'has_run' => false,
                'text' => '本流程还没有任何运行记录。',
            ], '无运行记录');
        }
        $runId = (int)$row[AgentFlowRun::schema_fields_RUN_ID];
        $runStatus = (string)$row[AgentFlowRun::schema_fields_STATUS];

        // 节点级状态
        $nodeLines = [];
        try {
            $nrRows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'ASC')
                ->select()->fetchArray();
            $byKey = [];
            foreach ((array)$nrRows as $nr) {
                if (is_array($nr)) {
                    $byKey[(string)($nr[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY] ?? '')] = $nr;
                }
            }
            foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                $key = (string)($n['node_key'] ?? '');
                $label = trim((string)($n['label'] ?? '')) !== '' ? trim((string)$n['label']) : $key;
                $nr = $byKey[$key] ?? null;
                $st = $nr === null ? '排队中' : (string)($nr[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS] ?? '排队中');
                $nodeLines[] = '  · ' . $label . '（' . $key . '）：' . $st;
            }
        } catch (\Throwable) {
        }

        $text = '运行 #' . $runId . ' 状态=' . $runStatus
            . '，输入：' . mb_substr((string)($row[AgentFlowRun::schema_fields_INPUT_TEXT] ?? ''), 0, 120);
        if ($nodeLines !== []) {
            $text .= "\n节点状态：\n" . implode("\n", $nodeLines);
        }

        return SkillResult::success([
            'has_run' => true,
            'run_id' => $runId,
            'run_status' => $runStatus,
            'active' => in_array($runStatus, ['queued', 'running', 'awaiting_approval'], true),
            'text' => $text,
        ], '运行 #' . $runId . '：' . $runStatus);
    }

    /* ================= cancel ================= */

    /**
     * 取消本流程最新的进行中运行（用户说「停掉/取消流程」时用）。
     * 与 UI 的 cancel-run 同一中介取消机制：按运行行冻结的 owner 重建身份——
     * system 起跑的任务过不了 ownerMatches 的伪造「系统」owner 无用，必须
     * 用行内冻结值原样重建（BUG-79 立法后全部运行都是 system 起跑）。
     */
    private function actionCancel(array $flow): SkillResult
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, (int)$flow['flow_id'])
                ->where(AgentFlowRun::schema_fields_STATUS, [
                    AgentFlowRun::STATUS_QUEUED,
                    AgentFlowRun::STATUS_RUNNING,
                    AgentFlowRun::STATUS_AWAITING_APPROVAL,
                ], 'IN')
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return SkillResult::error('查询失败：' . $e->getMessage());
        }
        $row = is_array($rows[0] ?? null) ? $rows[0] : null;
        if ($row === null) {
            return SkillResult::error('本流程当前没有进行中的运行。可先用 action=status 查看最近一次运行状态。');
        }
        $taskId = trim((string)($row[AgentFlowRun::schema_fields_TASK_ID] ?? ''));
        $runId = (int)$row[AgentFlowRun::schema_fields_RUN_ID];
        if ($taskId === '') {
            return SkillResult::error('运行 #' . $runId . ' 缺少任务标识，无法取消（历史遗留行）');
        }

        try {
            $taskModel = ObjectManager::getInstance(\Weline\Framework\Model\Runtime\ResumableTask::class);
            $taskRows = (clone $taskModel)->reset()->clearQuery()
                ->where(\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TASK_ID, $taskId)
                ->limit(1)->select()->fetchArray();
            $taskRow = is_array($taskRows[0] ?? null) ? $taskRows[0] : null;
            if ($taskRow === null) {
                return SkillResult::error('运行任务不存在：' . $taskId);
            }
            $st = (string)($taskRow[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_STATUS] ?? '');
            if (in_array($st, ['completed', 'failed', 'cancelled', 'expired', 'recovery_unsafe'], true)) {
                return SkillResult::success([
                    'cancelled' => false,
                    'already_finished' => true,
                    'task_status' => $st,
                    'run_id' => $runId,
                ], '运行已结束（' . $st . '），无需取消');
            }
            $frozenOwner = new \Weline\Framework\Runtime\Resumable\TaskOwner(
                'system',
                (string)$taskRow[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_PRINCIPAL],
                ((string)($taskRow[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_SESSION] ?? '')) ?: null,
                !empty($taskRow[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_WEBSITE_SCOPED])
                    ? (int)$taskRow[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_WEBSITE_ID] : null,
                !empty($taskRow[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_OWNER_TENANT_SCOPED])
                    ? (string)$taskRow[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TENANT_SCOPE] : null
            );
            $runtime = ObjectManager::getInstance(\Weline\Framework\Runtime\Resumable\ResumableTaskRuntimeInterface::class);
            $runtime->cancel(
                $taskId,
                $frozenOwner,
                'skill-cancel-' . substr(bin2hex(random_bytes(8)), 0, 12),
                'user_requested'
            );
        } catch (\Throwable $e) {
            return SkillResult::error('取消失败：' . $e->getMessage());
        }

        return SkillResult::success([
            'cancelled' => true,
            'run_id' => $runId,
            'task_id' => $taskId,
            'next' => '停止请求已发送：节点智能体会在下一个事件边界协作停止并结算为「已取消」。'
                . '如实告诉用户已发起取消；稍后可用 action=status 确认终态。',
        ], '已发起取消运行 #' . $runId);
    }
}
