<?php
declare(strict_types=1);

namespace Weline\Agent\Service\Detached;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentDetachedTurn;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程节点 ↔ 脱壳回合执行器（2026-12-10）
 *
 * FlowRunner 在节点开始时调用 enqueue() 把「节点上下文 + 工具表」交给脱壳队列，
 * 节点进入等待；worker 经 work.request 认领、执行、回传 turn.done。
 * awaitAndWriteback() 轮询队列行并把结果回写 AgentFlowNodeRun。
 *
 * 设计约束：
 * - 只在 worker 执行体存在的部署启用（配置/调用方决定），默认不改变 FlowRunner 行为；
 * - 超时按失败收口（不假成功），失败原因写节点 error；
 * - 回合终态以队列行（服务端权威）为准，不信任 worker 自报。
 */
final class DetachedNodeExecutor
{
    public const DEFAULT_TIMEOUT = 900;
    public const POLL_INTERVAL = 2; // 秒
    public const TERMINAL = ['done', 'failed', 'cancelled'];
    /** 无 worker 认领的宽限期：超过即回退服务器执行（默认脱壳时的安全网）。 */
    public const NO_WORKER_GRACE = 90;

    public function __construct(
        private readonly ?DetachedTurnQueue $queue = null,
    ) {
    }

    private function queue(): DetachedTurnQueue
    {
        return $this->queue ?? ObjectManager::getInstance(DetachedTurnQueue::class);
    }

    /**
     * 入队一个节点回合。
     *
     * @param array{system_prompt?:string,messages?:array,tools?:array} $context
     * @param array{session_id?:int} $meta
     * @return array{turn_id:string,row_id:int}
     */
    public function enqueue(AgentFlowNodeRun $nodeRun, string $channel, array $context, array $meta = []): array
    {
        $sessionId = (int)($meta['session_id'] ?? 0);
        $turnId = 'fn-' . (int)$nodeRun->getId() . '-' . dechex(time());
        $turn = $this->queue()->enqueue($sessionId, $channel, $turnId, $context, $meta + [
            'flow_run_id' => (int)$nodeRun->getData(AgentFlowNodeRun::schema_fields_RUN_ID),
            'node_key' => (string)$nodeRun->getData(AgentFlowNodeRun::schema_fields_NODE_KEY),
            'node_run_id' => (int)$nodeRun->getId(),
        ]);
        return [
            'turn_id' => (string)$turn->getData(AgentDetachedTurn::schema_fields_TURN_ID),
            'row_id' => (int)$turn->getId(),
        ];
    }

    /**
     * 等待回合完成并回写节点行（服务端权威）。
     *
     * @return array{status:string,turn_id:string,output:string,error:string}
     */
    public function awaitAndWriteback(AgentFlowNodeRun $nodeRun, string $turnId, int $timeoutSeconds = self::DEFAULT_TIMEOUT, ?callable $heartbeat = null): array
    {
        $startedAt = time();
        $deadline = $startedAt + max(30, $timeoutSeconds);
        $row = [];
        $noWorker = false;
        while (time() < $deadline) {
            $row = $this->queue()->findByTurnId($turnId) ?? [];
            $status = (string)($row['status'] ?? '');
            if (in_array($status, self::TERMINAL, true)) {
                break;
            }
            // 无 worker 宽限期：回合一直 pending（没人认领）→ 作废回合并回退服务器执行，
            // 避免「默认脱壳但没开 worker」把整条流程拖到超时。
            if ($status === 'pending' && (time() - $startedAt) >= self::NO_WORKER_GRACE) {
                $this->queue()->markCancelled($turnId);
                $noWorker = true;
                break;
            }
            // 等待期保活 runner 租约：节点回合可能跑很久，心跳停了会被判 runner 死亡而双跑。
            // 停止请求经 heartbeat 以异常形式下发，必须原样穿透（吞掉会让停止永远不生效）。
            if ($heartbeat !== null) {
                try {
                    $heartbeat();
                } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $stopEx) {
                    throw $stopEx;
                } catch (\Throwable) {
                }
            }
            \Weline\Framework\Runtime\SchedulerSystem::sleep(self::POLL_INTERVAL);
        }
        if ($noWorker) {
            return ['status' => 'no_worker', 'turn_id' => $turnId, 'output' => '', 'error' => ''];
        }
        $status = (string)($row['status'] ?? '');
        $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
        $output = (string)($meta['output'] ?? ($meta['result'] ?? ''));
        $error = (string)($meta['error'] ?? '');
        if ($status === 'done') {
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_OUTPUT, $output);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, 'done');
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
        } elseif ($status === 'failed' || $status === 'cancelled') {
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, $status === 'cancelled' ? 'cancelled' : 'failed');
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, $error !== '' ? $error : ('脱壳回合' . $status));
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
        } else {
            $status = 'timeout';
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, 'failed');
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, '脱壳回合等待超时：' . $turnId);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
        }
        $nodeRun->save();
        return ['status' => $status, 'turn_id' => $turnId, 'output' => $output, 'error' => $error];
    }
}
