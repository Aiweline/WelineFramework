<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Service\DeliverableService;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * Backend 交付物台账：项目级产出管理表单（流程节点产出自动登记于此）
 */
#[Acl('Weline_Agent::deliverable', '交付物台账', '管理项目交付物', '', parent_source: 'Weline_Agent::agent')]
class Deliverable extends BackendController
{
    use AgentHtmlSafeMutationTrait;

    #[Acl('Weline_Agent::deliverable_list', '交付物列表', '', '查看交付物列表')]
    public function getList()
    {
        $projectId = (int)$this->request->getParam('project_id', 0);
        $status = trim((string)$this->request->getParam('status', ''));
        $type = trim((string)$this->request->getParam('type', ''));
        $orphan = (int)$this->request->getParam('orphan', 0);

        $model = ObjectManager::getInstance(AgentDeliverable::class);
        $query = $model->reset();
        if ($projectId > 0) {
            $query->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId);
        }
        if ($status !== '') {
            $query->where(AgentDeliverable::schema_fields_STATUS, $status);
        }
        if ($type !== '') {
            $query->where(AgentDeliverable::schema_fields_TYPE, $type);
        }
        if ($orphan === 1) {
            // 孤儿产物：来源实体（会话/流程）已删除但用户选择保留的资产
            $query->where(AgentDeliverable::schema_fields_ORIGIN_DELETED_AT, 0, '>');
        }
        $rows = $query
            ->order(AgentDeliverable::schema_fields_UPDATED_TIME, 'DESC')
            ->pagination()
            ->select()
            ->fetchArray();

        // 项目名映射
        $projectNames = [];
        try {
            $pids = array_unique(array_filter(array_map(
                static fn($r) => (int)($r[AgentDeliverable::schema_fields_PROJECT_ID] ?? 0),
                (array)$rows
            )));
            if ($pids) {
                $projects = ObjectManager::getInstance(AgentProject::class)->reset()
                    ->where(AgentProject::schema_fields_PROJECT_ID, $pids, 'IN')
                    ->select()->fetchArray();
                foreach ((array)$projects as $p) {
                    if (is_array($p)) {
                        $projectNames[(int)($p[AgentProject::schema_fields_PROJECT_ID] ?? 0)]
                            = (string)($p[AgentProject::schema_fields_NAME] ?? '');
                    }
                }
            }
        } catch (\Throwable) {
        }

        // 项目下拉
        $projects = [];
        try {
            $projects = ObjectManager::getInstance(AgentProject::class)->reset()
                ->where(AgentProject::schema_fields_STATUS, '!=', 'deleted')
                ->order(AgentProject::schema_fields_PROJECT_ID, 'DESC')
                ->limit(200)
                ->select()->fetchArray();
        } catch (\Throwable) {
        }

        $this->assign('deliverables', $rows);
        $this->assign('project_names', $projectNames);
        $this->assign('projects', $projects);
        $this->assign('pagination', $model->getPagination());
        $this->assign('current_project_id', $projectId);
        $this->assign('current_status', $status);
        $this->assign('current_type', $type);
        $this->assign('current_orphan', $orphan);
        $this->assign('statuses', DeliverableService::statuses());
        $this->assign('types', DeliverableService::types());

        return $this->fetch();
    }

    #[Acl('Weline_Agent::deliverable_delete', '删除交付物', '', '删除交付物（含孤儿产物清理）')]
    public function postDelete()
    {
        $id = (int)$this->request->getParam('id', 0);
        try {
            $row = ObjectManager::getInstance(AgentDeliverable::class)->clearData()->load($id)->fetch();
            if (!$row->getId()) {
                $payload = ['success' => false, 'msg' => __('交付物不存在')];
            } else {
                $row->delete();
                $payload = ['success' => true, 'msg' => __('交付物已删除')];
            }
        } catch (\Throwable $e) {
            if ($e instanceof \Weline\Framework\Http\ResponseTerminateException) {
                throw $e;
            }
            $payload = ['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('交付物操作'))];
        }
        return $this->respondMutation($payload, '*/backend/deliverable/listing');
    }

    #[Acl('Weline_Agent::deliverable_listing', '交付物列表', '', '查看交付物列表')]
    public function listing()
    {
        return $this->getList();
    }
}
