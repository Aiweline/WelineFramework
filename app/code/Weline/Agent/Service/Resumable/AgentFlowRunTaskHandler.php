<?php

declare(strict_types=1);

namespace Weline\Agent\Service\Resumable;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Service\FlowRunner;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\Resumable\ResumableTaskAccessDeniedException;
use Weline\Framework\Runtime\Resumable\ResumableTaskContextInterface;
use Weline\Framework\Runtime\Resumable\ResumableTaskStartHandlerInterface;
use Weline\Framework\Runtime\Resumable\ResumableTaskStatus;
use Weline\Framework\Runtime\Resumable\TaskCheckpoint;
use Weline\Framework\Runtime\Resumable\TaskEffectState;
use Weline\Framework\Runtime\Resumable\TaskOwner;
use Weline\Framework\Runtime\Resumable\TaskPolicy;
use Weline\Framework\Runtime\Resumable\TaskResult;
use Weline\Framework\Runtime\Resumable\TaskStartRequest;

/**
 * 可视化角色流程运行（detached, replayable）
 *
 * 输入：flow_id + input_text + request_id；执行期把 FlowRunner 事件
 * 透传为 SSE 事件（node_start/node_chunk/node_done/node_error/flow_done）。
 */
final class AgentFlowRunTaskHandler implements ResumableTaskStartHandlerInterface
{
    private const TYPE_CODE = 'agent.flow_run';
    private const MAX_INPUT_BYTES = 32_768;
    private const EFFECT_KEY = 'agent_flow_run';

    public function typeCode(): string
    {
        return self::TYPE_CODE;
    }

    public function prepareStart(TaskOwner $owner, array $input): TaskStartRequest
    {
        $this->assertOwner($owner);

        $flowId = (int)($input['flow_id'] ?? 0);
        $inputText = trim((string)($input['input_text'] ?? ''));
        $requestId = trim((string)($input['request_id'] ?? ''));
        $resumeRunId = (int)($input['resume_run_id'] ?? 0);

        if ($flowId <= 0 || $inputText === '' || strlen($inputText) > self::MAX_INPUT_BYTES) {
            throw new \InvalidArgumentException('Invalid flow run input');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/', $requestId) !== 1) {
            throw new \InvalidArgumentException('Invalid request_id');
        }
        // 2026-12-05 流程韧性：resume_run_id>0 时发起方为 FlowResumeService（已做并发门禁
        // +限额+记账），此处不再重复门禁——且该 run 本身是 failed 非活跃态，门禁不拦截；
        // execute 端文件锁+门禁仍是最终防线
        if ($resumeRunId <= 0 && $this->findActiveRunId($flowId) > 0) {
            throw new \InvalidArgumentException('Flow already has an active run');
        }

        // 执行模式随运行输入冻结（2026-12-11）：流程页徽标 server/detached 决定本次运行
        // 节点执行位置；非法值丢弃，沿用进程环境变量默认。
        $execMode = strtolower(trim((string)($input['exec_mode'] ?? '')));
        $execMode = in_array($execMode, ['server', 'detached'], true) ? $execMode : '';

        return new TaskStartRequest(
            input: [
                'flow_id' => $flowId,
                'input_text' => $inputText,
                'project_id' => (int)($input['project_id'] ?? 0),
                'request_id' => $requestId,
                'resume_run_id' => $resumeRunId,
                'exec_mode' => $execMode,
            ],
            businessKey: 'agent.flow:' . hash('sha256', $owner->principal . "\0" . $requestId),
            policy: TaskPolicy::defaults(),
        );
    }

    private function assertOwner(TaskOwner $owner): void
    {
        $ok = ($owner->area === 'backend'
                && str_starts_with($owner->principal, 'backend:')
                && $owner->sessionId !== null && $owner->sessionId !== '')
            || ($owner->area === 'frontend'
                && (str_starts_with($owner->principal, 'frontend:')
                    || ($owner->sessionId !== null && $owner->sessionId !== ''
                        && hash_equals('session:' . $owner->sessionId, $owner->principal))));
        if (!$ok) {
            throw new ResumableTaskAccessDeniedException('Flow run requires a valid browser owner.');
        }
    }

    public function execute(
        ResumableTaskContextInterface $context,
        array $input,
        ?TaskCheckpoint $checkpoint,
    ): TaskResult {
        $flowId = (int)($input['flow_id'] ?? 0);
        $inputText = (string)($input['input_text'] ?? '');
        $projectId = (int)($input['project_id'] ?? 0);
        $execMode = strtolower(trim((string)($input['exec_mode'] ?? '')));

        $flow = clone ObjectManager::getInstance(AgentFlow::class);
        $flow->clearData()->load($flowId);
        $flowStatus = (string)$flow->getData(AgentFlow::schema_fields_STATUS);
        if (!$flow->getId() || $flowStatus === AgentFlow::STATUS_DISABLED) {
            return TaskResult::failed('flow_not_found', 'Flow not found or disabled');
        }
        // 暂停门禁：paused 只挡新运行，在途运行自然跑完（用户心智=暂缓而非杀戮）
        if ($flowStatus === AgentFlow::STATUS_PAUSED) {
            return TaskResult::failed('flow_paused', 'Flow is paused — resume it before running');
        }
        $flowProjectId = (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID);
        if ($projectId > 0 && $flowProjectId > 0 && $flowProjectId !== $projectId) {
            return TaskResult::failed('project_mismatch', 'Flow does not belong to the requested project');
        }
        // 全局流程（project_id=0）可在任意项目下运行，运行记录继承请求项目
        $effectiveProjectId = $flowProjectId > 0 ? $flowProjectId : $projectId;

        // BUG-81 resume-in-place：复活重试（attempt≥2）按 task_id+flow_id 找回本任务
        // 既有的 run 行——绝不新建（历史标本：attempt2 新建 run#112，run#111 孤儿 cancelled、
        // 已成交的 n1 节点重跑重复燃烧 LLM token）。注意子流程 child run 共享同一
        // task_id，查询必须带 flow_id 精确匹配本流程的运行行。
        $run = null;
        $resumeNodeRuns = [];
        // 2026-12-05 流程韧性：显式续跑入口（FlowResumeService 通道）——直接 load 目标
        // failed run 进 resume 路径，跳过 task_id 反查（本任务的 task_id 与原 run 不同）
        $resumeRunId = (int)($input['resume_run_id'] ?? 0);
        if ($resumeRunId > 0) {
            try {
                $candidate = clone ObjectManager::getInstance(AgentFlowRun::class);
                $candidate->clearData()->load($resumeRunId);
                // run#174-n5 复活自噬修复（2026-12-09）：续跑首轮成功后 run 已翻
                // RUNNING 且 task_id 换绑为本任务——worker 驱逐/重启触发 attempt≥2
                // 复活时原校验只认 FAILED 态，把「自己正在跑的 run」误判 resume_invalid
                // 当场掐死（实证：n5 发布中途 attempt2 复活自裁）。自证复活在语义上
                // 合法：task_id 精确匹配本任务即「这是我的 run」，直接放行 resume 路径。
                $selfRevival = $candidate->getId()
                    && (int)$candidate->getData(AgentFlowRun::schema_fields_FLOW_ID) === $flowId
                    && (string)$candidate->getData(AgentFlowRun::schema_fields_TASK_ID) === (string)$context->taskId();
                if ($candidate->getId()
                    && (int)$candidate->getData(AgentFlowRun::schema_fields_FLOW_ID) === $flowId
                    && ((string)$candidate->getData(AgentFlowRun::schema_fields_STATUS) === AgentFlowRun::STATUS_FAILED || $selfRevival)) {
                    $run = $candidate;
                    // 输入继承原 run（续跑语义=继续原任务，不是新需求）
                    $origInput = trim((string)$run->getData(AgentFlowRun::schema_fields_INPUT_TEXT));
                    if ($origInput !== '') {
                        $inputText = $origInput;
                    }
                } else {
                    return TaskResult::failed('resume_invalid', 'Resume target is missing, belongs to another flow, or is not in failed status', ['run_id' => $resumeRunId]);
                }
            } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
                throw $e;
            } catch (\Throwable $e) {
                return TaskResult::failed('resume_load_failed', $e->getMessage(), ['run_id' => $resumeRunId]);
            }
        } else {
        try {
            $ownRows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->where(AgentFlowRun::schema_fields_TASK_ID, (string)$context->taskId())
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $ownRow = is_array($ownRows[0] ?? null) ? $ownRows[0] : null;
            if ($ownRow !== null) {
                $candidate = clone ObjectManager::getInstance(AgentFlowRun::class);
                $candidate->clearData()->load((int)$ownRow[AgentFlowRun::schema_fields_RUN_ID]);
                if ($candidate->getId()) {
                    $run = $candidate;
                }
            }
        } catch (\Throwable) {
        }
        }

        if ($run !== null) {
            $existingStatus = (string)$run->getData(AgentFlowRun::schema_fields_STATUS);
            $runId = (int)$run->getId();
            // 终态行不复活：如实回报历史终态（cancelled 只在用户意图下产生——
            // 复活驱逐不再记账 cancelled，见 FlowRunner kind 分账）
            if ($existingStatus === AgentFlowRun::STATUS_DONE) {
                return TaskResult::completed(['run_id' => $runId, 'status' => $existingStatus, 'recovered' => true]);
            }
            if ($existingStatus === AgentFlowRun::STATUS_CANCELLED) {
                return TaskResult::cancelled('Flow run was cancelled', ['run_id' => $runId, 'recovered' => true]);
            }
            // failed 行：显式续跑入口（resume_run_id）放行进 resume 路径——done 节点零成本
            // 跳过、failed 节点原行重置重跑、会话按标题复用；非显式续跑（崩溃复活撞上 failed
            // 终态）维持原语义如实回报
            if ($existingStatus === AgentFlowRun::STATUS_FAILED && $resumeRunId <= 0) {
                return TaskResult::failed('flow_run_failed', 'Flow run ended with status: failed', ['run_id' => $runId, 'recovered' => true]);
            }
            if ($existingStatus === AgentFlowRun::STATUS_FAILED) {
                // 续跑门禁终验：同流程已有其他活跃 run 时拒跑（FlowResumeService 已查，
                // 此处防启动后时间差内又起新 run——与新建分支同口径文件锁保护）
                $lock = $this->acquireFlowRunLock($flowId);
                try {
                    $activeRunId = $this->findActiveRunId($flowId);
                    if ($activeRunId > 0 && $activeRunId !== $runId) {
                        return TaskResult::failed('flow_already_running', 'Flow already has an active run', [
                            'active_run_id' => $activeRunId,
                        ]);
                    }
                    // 原行复活：status/finished_time 重置，run() 入口会置 RUNNING；
                    // task_id 换绑为本续跑任务——此后崩溃复活按新 task_id 找回同一行
                    $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_QUEUED);
                    $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, null);
                    $run->setData(AgentFlowRun::schema_fields_TASK_ID, (string)$context->taskId());
                    $run->save();
                } finally {
                    $this->releaseFlowRunLock($lock);
                }
                $context->emit('flow_resume_manual', ['run_id' => $runId]);
            }
            // running/queued/awaiting：复活 resume——回收历史节点行进 resume 映射
            try {
                $nrRows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class))
                    ->reset()->clearQuery()
                    ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                    ->limit(200)
                    ->select()->fetchArray();
                foreach ((array)$nrRows as $nrRow) {
                    if (!is_array($nrRow)) {
                        continue;
                    }
                    $nrModel = clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class);
                    $nrModel->clearData()->load((int)$nrRow[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID]);
                    if ($nrModel->getId()) {
                        $resumeNodeRuns[(string)$nrRow[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY]] = $nrModel;
                    }
                }
            } catch (\Throwable) {
            }
            $context->emit('flow_resume', [
                'run_id' => $runId,
                'attempt' => $context->attempt(),
                'done_nodes' => count(array_filter($resumeNodeRuns, static fn($nr) => (string)$nr->getData(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS) === \Weline\Agent\Model\AgentFlowNodeRun::STATUS_DONE)),
            ]);
        } else {
            // 创建运行记录（queued → running）。并发门禁必须在执行端再做一次：
            // prepareStart 与真正执行之间可能存在时间差；检查+插入置于本机文件锁内，
            // 防止用户连点/多标签页同时创建多个 active run。
            $lock = $this->acquireFlowRunLock($flowId);
            try {
                $activeRunId = $this->findActiveRunId($flowId);
                if ($activeRunId > 0) {
                    return TaskResult::failed('flow_already_running', 'Flow already has an active run', [
                        'active_run_id' => $activeRunId,
                    ]);
                }
                $run = clone ObjectManager::getInstance(AgentFlowRun::class);
                $run->clearData();
                $run->setData(AgentFlowRun::schema_fields_FLOW_ID, $flowId);
                $run->setData(AgentFlowRun::schema_fields_FLOW_VERSION, (int)$flow->getData(AgentFlow::schema_fields_VERSION));
                $run->setData(AgentFlowRun::schema_fields_PROJECT_ID, $effectiveProjectId);
                $run->setData(AgentFlowRun::schema_fields_TASK_ID, (string)$context->taskId());
                $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_QUEUED);
                $run->setData(AgentFlowRun::schema_fields_INPUT_TEXT, $inputText);
                $run->save();
                $runId = (int)$run->getId();
            } finally {
                $this->releaseFlowRunLock($lock);
            }
        }

        $effect = $context->reserveEffect(self::EFFECT_KEY . ':' . $runId);
        if ($effect->alreadyExisted && $effect->state === TaskEffectState::APPLIED) {
            $context->emit('flow_done', ['run_id' => $runId, 'recovered' => true]);
            return TaskResult::completed(['run_id' => $runId, 'recovered_from_effect_ledger' => true]);
        }

        $context->emit('flow_start', [
            'run_id' => $runId,
            'flow_id' => $flowId,
            'attempt' => $context->attempt(),
        ]);

        $runner = ObjectManager::getInstance(FlowRunner::class);
        if (in_array($execMode, ['server', 'detached'], true)) {
            // UI 模式覆盖环境变量（本次运行有效；runner 按任务进程隔离无串扰）
            $runner->setExecModeOverride($execMode);
        }
        $onEvent = static function (string $type, array $data = []) use ($context): void {
            $context->throwIfStopRequested();
            $context->heartbeat();
            $context->emit($type, ['attempt' => $context->attempt()] + $data);
        };

        // 节点回合心跳：工具审批/文件锁等待等长耗时无事件区间需续约 runner 租约并响应停止
        $heartbeat = static function () use ($context): void {
            $context->throwIfStopRequested();
            $context->heartbeat();
        };

        try {
            $runner->run($run, $flow, $onEvent, [], $heartbeat, $resumeNodeRuns);
        } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $e) {
            // BUG-71：协作停止必须先捕、结算取消语义、原样上抛——让 RuntimeTaskRunner
            // 结算 stopped。此前落进万能 catch：run 记 failed + 任务记 failed，
            // 取消与失败彻底混账（53 个 failed run 里 14 个实为协作停止）。
            // FlowRunner 外层清算块通常已置 cancelled；这里兜底覆写防清算落空。
            // BUG-81：kind=recovery 的驱逐停止不是用户取消——run 行原样保留 running，
            // 复活 generation 会 resume-in-place 接管，绝不覆写 cancelled。
            $stopKind = $e instanceof \Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException
                ? $e->kind
                : 'cancel';
            if ($stopKind !== 'recovery') {
                try {
                    $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_CANCELLED);
                    $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
                    $run->save();
                } catch (\Throwable) {
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
            $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
            $run->save();
            // 失败翻牌（2026-12-05 流程韧性）：引擎异常兜底终败同样要叫醒牵头人巡检
            try {
                ObjectManager::getInstance(\Weline\Agent\Service\PatrolService::class)->expediteFlowPatrol($flowId);
            } catch (\Throwable) {
            }
            return TaskResult::failed('flow_run_failed', $e->getMessage(), ['run_id' => $runId]);
        }

        $context->throwIfStopRequested();
        $finalStatus = (string)$run->getData(AgentFlowRun::schema_fields_STATUS);
        $context->completeEffect(self::EFFECT_KEY . ':' . $runId, ['status' => $finalStatus]);

        // 无异常的取消终态（子流程收割等路径）：框架有 TaskResult::cancelled 专用终态，
        // 如实上报——前端可区分「用户取消」与「执行失败」，不再混进失败统计。
        if ($finalStatus === AgentFlowRun::STATUS_CANCELLED) {
            return TaskResult::cancelled('Flow run was cancelled', [
                'run_id' => $runId,
            ]);
        }

        if ($finalStatus !== AgentFlowRun::STATUS_DONE) {
            return TaskResult::failed('flow_run_' . $finalStatus, 'Flow run ended with status: ' . $finalStatus, [
                'run_id' => $runId,
            ]);
        }

        return TaskResult::completed(['run_id' => $runId, 'status' => $finalStatus]);
    }

    /** 当前是否已有 queued/running/awaiting_approval 的运行；0 表示无 */
    private function findActiveRunId(int $flowId): int
    {
        if ($flowId <= 0) {
            return 0;
        }
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->where(AgentFlowRun::schema_fields_STATUS, [
                    AgentFlowRun::STATUS_QUEUED,
                    AgentFlowRun::STATUS_RUNNING,
                    AgentFlowRun::STATUS_AWAITING_APPROVAL,
                ], 'IN')
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $row = is_array($rows[0] ?? null) ? $rows[0] : [];
            return (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return resource|null */
    private function acquireFlowRunLock(int $flowId)
    {
        $dir = BP . 'var/locks';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $handle = @fopen($dir . '/agent-flow-run-' . $flowId . '.lock', 'c');
        if (!is_resource($handle)) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /** @param resource|null $handle */
    private function releaseFlowRunLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
