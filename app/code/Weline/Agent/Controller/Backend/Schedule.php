<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Acl\Acl;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Model\AgentScheduleLog;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\AgentAdminService;

/**
 * 调度任务管理控制器
 */
#[Acl('Weline_Agent::schedule', '调度任务', '管理 AI 智能体调度任务', '', parent_source: 'Weline_Agent::agent')]
class Schedule extends BackendController
{
    use AgentHtmlSafeMutationTrait;

    public function __construct(
        private readonly AgentSchedule $scheduleModel,
        private readonly AgentRole $roleModel,
        private readonly AgentScheduleLog $scheduleLogModel,
        private readonly AgentAdminService $adminService,
    ) {}

    #[Acl('Weline_Agent::schedule_list', '任务列表', '', '查看调度任务列表')]
    public function getList()
    {
        $status = $this->request->getParam('status', '');

        $schedules = $this->scheduleModel->reset();

        if ($status) {
            $schedules->where(AgentSchedule::schema_fields_STATUS, $status);
        }

        // 模板 is_array 判别行集，必须取数组行；分页仍在 $schedules 上（与 Skill/Session 同口径）。
        $rows = $schedules->order(AgentSchedule::schema_fields_SCHEDULE_ID, 'DESC')
            ->pagination()
            ->select()
            ->fetchArray();

        // BUG-66：角色名解析（#id 裸数字对管理员无意义，BUG-60 详情页同族病灶）
        $roleIds = array_values(array_unique(array_filter(array_map(
            static fn($row) => is_array($row) ? (int)($row['role_id'] ?? 0) : 0,
            $rows
        ))));
        $roleNames = [];
        if ($roleIds !== []) {
            $roleRows = $this->roleModel->reset()
                ->where(AgentRole::schema_fields_ROLE_ID, $roleIds, 'in')
                ->select()
                ->fetchArray();
            foreach ((array)$roleRows as $roleRow) {
                if (is_array($roleRow)) {
                    $roleNames[(int)($roleRow['role_id'] ?? 0)] = (string)($roleRow['name'] ?? '');
                }
            }
        }

        // BUG-66：每行最近一次执行日志（状态/时间/错误摘要）——失败全链不可见的补齐。
        // 调度连续失败 10+ 次曾在界面零感知（2026-11-28 复活风暴实证）。
        $scheduleIds = array_values(array_filter(array_map(
            static fn($row) => is_array($row) ? (int)($row['schedule_id'] ?? 0) : 0,
            $rows
        )));
        $lastLogs = [];
        foreach ($scheduleIds as $sid) {
            $logRows = $this->scheduleLogModel->reset()
                ->where(AgentScheduleLog::schema_fields_SCHEDULE_ID, $sid)
                ->order(AgentScheduleLog::schema_fields_LOG_ID, 'DESC')
                ->limit(1)
                ->select()
                ->fetchArray();
            $logRow = is_array($logRows) && isset($logRows[0]) && is_array($logRows[0]) ? $logRows[0] : null;
            if ($logRow !== null) {
                $lastLogs[$sid] = [
                    'status' => (string)($logRow['status'] ?? ''),
                    'finished_at' => (string)($logRow['finished_at'] ?? ''),
                    'error' => mb_substr((string)($logRow['error'] ?? ''), 0, 120),
                ];
            }
        }

        // 停用调度的 next_run_at 是启用期残留的历史时间，展示出来纯属误导，清空为「—」。
        foreach ($rows as &$row) {
            if (is_array($row) && ($row['status'] ?? '') !== AgentSchedule::STATUS_ENABLED) {
                $row['next_run_at'] = '';
            }
        }
        unset($row);

        $this->assign('schedules', $rows);
        $this->assign('role_names', $roleNames);
        $this->assign('last_logs', $lastLogs);
        $this->assign('pagination', $schedules->getPagination());
        return $this->fetch();
    }

    #[Acl('Weline_Agent::schedule_listing', '任务列表', '', '查看调度任务列表')]
    public function listing()
    {
        return $this->getList();
    }

    #[Acl('Weline_Agent::schedule_add', '添加任务', '', '添加调度任务')]
    public function getAdd()
    {
        // 模板 $roles 分支兼容数组，取数组行。
        $roles = $this->roleModel->reset()
            ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
            ->select()
            ->fetchArray();

        $this->assign('roles', $roles);
        $this->assign('schedule', null);
        return $this->fetch('form');
    }

    #[Acl('Weline_Agent::schedule_edit', '编辑任务', '', '编辑调度任务')]
    public function getEdit()
    {
        $id = (int) $this->request->getParam('id', 0);
        $schedule = $this->scheduleModel->load($id);

        if (!$schedule->getId()) {
            $this->getMessageManager()->addError(__('任务不存在'));
            return $this->redirect('*/backend/schedule/listing');
        }

        // 同 getAdd()：模板兼容数组，取数组行。
        $roles = $this->roleModel->reset()
            ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
            ->select()
            ->fetchArray();

        $this->assign('schedule', $schedule);
        $this->assign('roles', $roles);
        return $this->fetch('form');
    }

    #[Acl('Weline_Agent::schedule_save', '保存任务', '', '保存调度任务')]
    public function postSave()
    {
        $result = $this->adminService->saveSchedule([
            'id' => (int) $this->request->getParam('id', 0),
            'role_id' => (int) $this->request->getParam('role_id', 0),
            'name' => (string) $this->request->getParam('name', ''),
            'description' => (string) $this->request->getParam('description', ''),
            'trigger_expr' => (string) $this->request->getParam('trigger_expr', ''),
            'prompt' => (string) $this->request->getParam('prompt', ''),
            'context' => $this->request->getParam('context', []),
            'status' => (string) $this->request->getParam('status', AgentSchedule::STATUS_ENABLED),
        ]);
        return $this->respondMutation($result, '*/backend/schedule/listing');
    }

    #[Acl('Weline_Agent::schedule_delete', '删除任务', '', '删除调度任务')]
    public function postDelete()
    {
        $result = $this->adminService->deleteSchedule((int) $this->request->getParam('id', 0));
        return $this->respondMutation($result, '*/backend/schedule/listing');
    }

    #[Acl('Weline_Agent::schedule_toggle', '切换状态', '', '切换任务状态')]
    public function postToggle()
    {
        $result = $this->adminService->toggleSchedule((int) $this->request->getParam('id', 0));
        return $this->respondMutation($result, '*/backend/schedule/listing');
    }

    #[Acl('Weline_Agent::schedule_run', '立即执行', '', '立即执行任务')]
    public function postRun()
    {
        $result = $this->adminService->runSchedule((int) $this->request->getParam('id', 0));
        return $this->respondMutation($result, '*/backend/schedule/listing');
    }

    /**
     * BUG-69：执行日志查看页——此前失败详情只有列表行 120 字截断摘要，
     * 管理员想看全须直连数据库，诊断闭环断在最后一米。
     */
    #[Acl('Weline_Agent::schedule_logs', '执行日志', '', '查看调度执行日志')]
    public function getLogs()
    {
        $id = (int) $this->request->getParam('id', 0);
        $schedule = $this->scheduleModel->load($id);
        if (!$schedule->getId()) {
            $this->getMessageManager()->addError(__('任务不存在'));
            return $this->redirect('*/backend/schedule/listing');
        }

        $logs = $this->scheduleLogModel->reset()
            ->where(AgentScheduleLog::schema_fields_SCHEDULE_ID, $id)
            ->order(AgentScheduleLog::schema_fields_LOG_ID, 'DESC')
            ->pagination()
            ->select()
            ->fetchArray();

        $roleName = '';
        $roleId = (int)$schedule->getData(AgentSchedule::schema_fields_ROLE_ID);
        if ($roleId > 0) {
            $role = clone $this->roleModel;
            $role->clearData()->load($roleId);
            $roleName = (string)$role->getData(AgentRole::schema_fields_NAME);
        }

        $this->assign('schedule', $schedule);
        $this->assign('logs', is_array($logs) ? $logs : []);
        $this->assign('role_name', $roleName);
        $this->assign('pagination', $this->scheduleLogModel->getPagination());
        return $this->fetch('logs');
    }

}
