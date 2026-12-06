<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\Resumable\ResumableSystemTaskRuntimeInterface;
use Weline\Framework\Runtime\Resumable\TaskOwner;
use Weline\Framework\Runtime\Resumable\TaskPolicy;

/**
 * 失败流程运行续跑通道（2026-12-05 流程韧性立法）
 *
 * 收口单点：手动（UI/API）与自动（牵头人巡检 FLOW_RESUME）共用同一入口——
 * 校验、限额计数、并发门禁、detached 任务启动全部在此，避免双通道语义漂移。
 *
 * resume-in-place 语义：done 节点零成本跳过（输出预载为下游上下文）、
 * failed/pending 节点行原行重置重跑（不重建行，工时/轨迹引用一致）、
 * 运行会话按标题 flow_run_{run_id} 复用（BUG-81 基建，此前只服务崩溃复活）。
 *
 * 限额（防自动续跑死循环烧 token）：
 * - 同一 run 自动续跑（origin=patrol）终身最多 1 次——再败必须人来；
 * - 同一流程 24h 内自动续跑最多 2 次——连败是病灶信号不是重试理由；
 * - 手动续跑（origin=manual/ui）不限次数（用户意志优先）但仍过并发门禁。
 */
final class FlowResumeService
{
    /** 单 run 自动续跑终身上限 */
    public const AUTO_RESUME_PER_RUN_MAX = 1;
    /** 单流程 24h 自动续跑上限 */
    public const AUTO_RESUME_PER_FLOW_DAILY_MAX = 2;

    /**
     * 续跑一个 failed run。
     *
     * @param int $runId 目标 run（必须 failed 终态）
     * @param string $origin manual|patrol —— 记账与限额分流
     * @return array{success:bool, msg:string, task_id?:string, run_id?:int, limited?:bool}
     */
    public function resume(int $runId, string $origin = 'manual'): array
    {
        if ($runId <= 0) {
            return ['success' => false, 'msg' => (string)__('run_id 无效')];
        }
        $auto = $origin !== 'manual' && $origin !== 'ui';

        $run = clone ObjectManager::getInstance(AgentFlowRun::class);
        $run->clearData()->load($runId);
        if (!$run->getId()) {
            return ['success' => false, 'msg' => (string)__('运行记录不存在')];
        }
        $status = (string)$run->getData(AgentFlowRun::schema_fields_STATUS);
        if ($status !== AgentFlowRun::STATUS_FAILED) {
            return ['success' => false, 'msg' => (string)__('只有失败的运行可以续跑（当前状态：%{1}）', [$status])];
        }
        $flowId = (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID);
        $flow = clone ObjectManager::getInstance(AgentFlow::class);
        $flow->clearData()->load($flowId);
        if (!$flow->getId() || (string)$flow->getData(AgentFlow::schema_fields_STATUS) !== AgentFlow::STATUS_ACTIVE) {
            return ['success' => false, 'msg' => (string)__('流程不存在或未启用，无法续跑')];
        }

        // 并发门禁：同流程有活跃 run 时拒绝（fail-closed 查询失败同样拒绝，
        // 与 postRun 同口径——错杀一次可重试，放进两个并发是资损）
        try {
            $activeRows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->where(AgentFlowRun::schema_fields_STATUS, [
                    AgentFlowRun::STATUS_QUEUED,
                    AgentFlowRun::STATUS_RUNNING,
                    AgentFlowRun::STATUS_AWAITING_APPROVAL,
                ], 'IN')
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)->select()->fetchArray();
        } catch (\Throwable $gateEx) {
            error_log('[weline-agent] resume concurrency gate query failed: ' . mb_substr($gateEx->getMessage(), 0, 200));
            return ['success' => false, 'msg' => (string)__('并发检查暂时不可用，请稍后重试')];
        }
        $activeRunId = (int)(is_array($activeRows[0] ?? null) ? ($activeRows[0][AgentFlowRun::schema_fields_RUN_ID] ?? 0) : 0);
        if ($activeRunId > 0) {
            return ['success' => false, 'msg' => (string)__('该流程已有一个运行在进行中（#%{1}），等它结束或先停止', [$activeRunId])];
        }

        // 限额：自动续跑计数读 result_json（run() 成功路径已做合并保全，见 FlowRunner）
        $resultRaw = (string)$run->getData(AgentFlowRun::schema_fields_RESULT_JSON);
        $resultArr = is_string($resultRaw) && $resultRaw !== '' ? (json_decode($resultRaw, true) ?: []) : [];
        if (!is_array($resultArr)) {
            $resultArr = [];
        }
        if ($auto) {
            $autoCount = (int)($resultArr['auto_resume_count'] ?? 0);
            if ($autoCount >= self::AUTO_RESUME_PER_RUN_MAX) {
                return ['success' => false, 'limited' => true, 'msg' => (string)__('该运行已自动续跑过 %{1} 次（达上限），需人工介入', [self::AUTO_RESUME_PER_RUN_MAX])];
            }
            // 24h 同流程自动续跑限额：扫该流程近期 run 的 auto 计数总量
            $dailyAuto = $this->countFlowAutoResumes24h($flowId);
            if ($dailyAuto >= self::AUTO_RESUME_PER_FLOW_DAILY_MAX) {
                return ['success' => false, 'limited' => true, 'msg' => (string)__('该流程 24 小时内已自动续跑 %{1} 次（达上限），连败需人工诊断病灶', [self::AUTO_RESUME_PER_FLOW_DAILY_MAX])];
            }
        }

        // 记账：先写计数再启动——启动失败计数已消耗是可接受代价（防重试风暴绕限）；
        // 手动/自动分账，限额闸与审计链都要求分清来源
        $countKey = $auto ? 'auto_resume_count' : 'manual_resume_count';
        $resultArr[$countKey] = (int)($resultArr[$countKey] ?? 0) + 1;
        $resultArr['last_resume_origin'] = $origin;
        $resultArr['last_resume_time'] = time();
        $run->setData(AgentFlowRun::schema_fields_RESULT_JSON, json_encode($resultArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $run->save();

        try {
            $runtime = ObjectManager::getInstance(ResumableSystemTaskRuntimeInterface::class);
            $requestId = 'resume_' . $runId . '_' . substr(bin2hex(random_bytes(6)), 0, 11);
            $snapshot = $runtime->startSystem(
                'agent.flow_run',
                [
                    'flow_id' => $flowId,
                    // input_text 由 handler 从原 run 行继承（此处占位过 prepareStart 校验）
                    'input_text' => '__resume__',
                    'project_id' => (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
                    'request_id' => $requestId,
                    'resume_run_id' => $runId,
                ],
                new TaskOwner('system', 'system:resume:' . $origin . ':' . substr(bin2hex(random_bytes(4)), 0, 8)),
                TaskPolicy::systemDefaults(),
                // business key 带随机段：同 run 多次续跑（手动）不互相吞并；
                // 竞态防重复由 execute 端文件锁+并发门禁兜底（prepareStart 门禁对 failed run 不生效）
                'agent.flow:resume:' . $runId . ':' . $requestId
            );
        } catch (\Throwable $e) {
            return ['success' => false, 'msg' => ExceptionHumanizer::humanize($e, (string)__('启动续跑'))];
        }

        return [
            'success' => true,
            'msg' => (string)__('续跑已启动：保留已完成节点成果，从失败节点继续'),
            'task_id' => $snapshot->taskId,
            'run_id' => $runId,
        ];
    }

    /** 同流程 24h 内自动续跑总次数（跨 run 合计） */
    private function countFlowAutoResumes24h(int $flowId): int
    {
        $total = 0;
        try {
            $since = time() - 86400;
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->where(AgentFlowRun::schema_fields_CREATED_TIME, $since, '>')
                ->limit(100)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $raw = (string)($row[AgentFlowRun::schema_fields_RESULT_JSON] ?? '');
                if ($raw === '') {
                    continue;
                }
                $arr = json_decode($raw, true);
                if (!is_array($arr)) {
                    continue;
                }
                // 只计 24h 窗口内的自动续跑：last_resume_time 在窗口内且 origin 非手动。
                // 单 run 自动续跑上限 1（AUTO_RESUME_PER_RUN_MAX），故一行=一次
                $lastTime = (int)($arr['last_resume_time'] ?? 0);
                $lastOrigin = (string)($arr['last_resume_origin'] ?? '');
                if ($lastTime >= $since && $lastOrigin !== '' && $lastOrigin !== 'manual' && $lastOrigin !== 'ui') {
                    $total += 1;
                }
            }
        } catch (\Throwable) {
        }
        return $total;
    }
}
