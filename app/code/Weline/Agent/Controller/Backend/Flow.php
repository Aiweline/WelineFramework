<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * Backend flow management（列表/删除；编排编辑在前台 /agent/frontend/flow）
 */
#[Acl('Weline_Agent::flow', '流程编排', '管理可视化角色流程', '', parent_source: 'Weline_Agent::agent')]
class Flow extends BackendController
{
    use AgentHtmlSafeMutationTrait;

    public function __construct(
        private readonly AgentFlow $flowModel,
    ) {}

    #[Acl('Weline_Agent::flow_list', '流程列表', '', '查看流程列表')]
    public function getList()
    {
        $flows = $this->flowModel->reset()
            ->order(AgentFlow::schema_fields_UPDATED_TIME, 'DESC')
            ->pagination()
            ->select()
            ->fetchArray();

        // 每个流程最近一次运行状态
        $lastRuns = [];
        try {
            $runModel = ObjectManager::getInstance(AgentFlowRun::class);
            foreach ($flows as $flow) {
                $fid = (int)($flow[AgentFlow::schema_fields_FLOW_ID] ?? 0);
                if ($fid <= 0) {
                    continue;
                }
                $row = $runModel->reset()->clearQuery()
                    ->where(AgentFlowRun::schema_fields_FLOW_ID, $fid)
                    ->order(AgentFlowRun::schema_fields_CREATED_TIME, 'DESC')
                    ->limit(1)
                    ->select()
                    ->fetch();
                if ($row && $row->getId()) {
                    $lastRuns[$fid] = [
                        'status' => (string)$row->getData(AgentFlowRun::schema_fields_STATUS),
                        'time' => (int)$row->getData(AgentFlowRun::schema_fields_CREATED_TIME),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        $this->assign('flows', $flows);
        $this->assign('pagination', $this->flowModel->getPagination());
        $this->assign('last_runs', $lastRuns);
        $this->assign('editor_url', '/agent/frontend/flow');
        return $this->fetch();
    }

    #[Acl('Weline_Agent::flow_list', '流程列表', '', '查看流程列表')]
    public function listing()
    {
        return $this->getList();
    }

    #[Acl('Weline_Agent::flow_delete', '删除流程', '', '删除流程定义')]
    public function postDelete()
    {
        $id = (int)$this->request->getParam('id', 0);
        $withAssets = !empty($this->request->getParam('with_assets'));
        try {
            $flow = $this->flowModel->clearData()->load($id)->fetch();
            if (!$flow->getId()) {
                $payload = ['success' => false, 'msg' => __('流程不存在')];
            } else {
                $flowName = (string)$flow->getData(\Weline\Agent\Model\AgentFlow::schema_fields_NAME);
                $lifecycle = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Service\AssetLifecycleService::class);
                // 顺序硬约束：先按 run 清单处理产物（级联删除/孤儿快照），再删 run 日志，最后删流程行
                $assets = $lifecycle->handleFlowDeleted($id, $withAssets, $flowName !== '' ? $flowName : ('#' . $id));
                $runs = $lifecycle->cascadeFlowRuns($id);
                $flow->delete();
                $payload = [
                    'success' => true,
                    'msg' => __('流程已删除') . sprintf(
                        '（产物删%d/留%d，运行日志清%d）',
                        $assets['deleted'],
                        $assets['orphaned'],
                        $runs['flow_runs']
                    ),
                ];
            }
        } catch (\Throwable $e) {
            if ($e instanceof \Weline\Framework\Http\ResponseTerminateException) {
                throw $e;
            }
            $payload = ['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('流程操作'))];
        }
        return $this->respondMutation($payload, '*/backend/flow/listing');
    }
}
