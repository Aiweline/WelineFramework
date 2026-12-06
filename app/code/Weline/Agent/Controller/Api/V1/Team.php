<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTask;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 团队平台 API：组织（角色清单，前端按 parent_role_id 自建树）/
 * 项目（含会话·任务·流程统计）/ 项目明细。
 *
 * 任务审批复用 /agent/api/v1/task/*，监控复用 /agent/api/v1/monitor/*，
 * 流程列表复用 /agent/api/v1/flow/flows，本控制器只补团队视图缺口。
 *
 * 路由（自动生成）：
 *   GET /agent/api/v1/team/org
 *   GET /agent/api/v1/team/projects
 *   GET /agent/api/v1/team/project?id=
 * @Extra type=fpc enabled=false
 */
class Team extends FrontendController
{
    /** 扫描行数上限（与 AgentMonitorService::MAX_SCAN_ROWS 同量级） */
    private const MAX_SCAN_ROWS = 20000;

    /** 角色清单（含停用，前端自行分层与标灰） */
    public function getOrg()
    {
        try {
            $rows = ObjectManager::getInstance(AgentRole::class)->reset()
                ->order(AgentRole::schema_fields_PARENT_ROLE_ID, 'ASC')
                ->order(AgentRole::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(500)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询角色清单'))]);
        }

        $roles = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $roles[] = [
                'role_id' => (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0),
                'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                'agent_code' => (string)($row[AgentRole::schema_fields_AGENT_CODE] ?? ''),
                'description' => (string)($row[AgentRole::schema_fields_DESCRIPTION] ?? ''),
                'icon' => (string)($row[AgentRole::schema_fields_ICON] ?? ''),
                'status' => (string)($row[AgentRole::schema_fields_STATUS] ?? ''),
                'is_default' => (int)($row[AgentRole::schema_fields_IS_DEFAULT] ?? 0),
                'is_system' => (int)($row[AgentRole::schema_fields_IS_SYSTEM] ?? 0),
                'parent_role_id' => (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0),
                'project_id' => (int)($row[AgentRole::schema_fields_PROJECT_ID] ?? 0),
                'work_mode' => (string)($row[AgentRole::schema_fields_WORK_MODE] ?? ''),
                'exec_tier' => (string)($row[AgentRole::schema_fields_EXEC_TIER] ?? ''),
                'updated_at' => (int)($row[AgentRole::schema_fields_UPDATED_AT] ?? 0),
            ];
        }

        return $this->fetchJson(['success' => true, 'data' => ['roles' => $roles]]);
    }

    /** 项目列表 + 每项目会话/任务/流程统计（PHP 侧分桶，避免裸 SQL） */
    public function getProjects()
    {
        try {
            $projectRows = ObjectManager::getInstance(AgentProject::class)->reset()
                ->order(AgentProject::schema_fields_PROJECT_ID, 'ASC')
                ->limit(200)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询项目清单'))]);
        }

        $statsWarnings = [];
        $stats = $this->collectStats($statsWarnings);

        $projects = [];
        foreach ((array)$projectRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pid = (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0);
            $s = $stats[$pid] ?? ['sessions' => 0, 'tasks_total' => 0, 'tasks' => [], 'flows' => 0, 'last_activity' => 0];
            $projects[] = [
                'project_id' => $pid,
                'project_key' => (string)($row[AgentProject::schema_fields_PROJECT_KEY] ?? ''),
                'name' => (string)($row[AgentProject::schema_fields_NAME] ?? ''),
                'website_id' => (int)($row[AgentProject::schema_fields_WEBSITE_ID] ?? 0),
                'owner_type' => (string)($row[AgentProject::schema_fields_OWNER_TYPE] ?? ''),
                'owner_id' => (int)($row[AgentProject::schema_fields_OWNER_ID] ?? 0),
                'status' => (string)($row[AgentProject::schema_fields_STATUS] ?? ''),
                'work_mode_code' => (string)($row[AgentProject::schema_fields_WORK_MODE_CODE] ?? ''),
                'workdir' => (string)($row[AgentProject::schema_fields_WORKDIR] ?? ''),
                'sandbox' => (int)($row[AgentProject::schema_fields_SANDBOX] ?? 1),
                'created_time' => (int)($row[AgentProject::schema_fields_CREATED_TIME] ?? 0),
                'updated_time' => (int)($row[AgentProject::schema_fields_UPDATED_TIME] ?? 0),
                'sessions_count' => $s['sessions'],
                'tasks_total' => $s['tasks_total'],
                'tasks_awaiting_approval' => (int)($s['tasks'][AgentTask::STATUS_AWAITING_APPROVAL] ?? 0),
                'tasks_running' => (int)($s['tasks'][AgentTask::STATUS_RUNNING] ?? 0),
                'flows_count' => $s['flows'],
                'last_activity' => $s['last_activity'],
            ];
        }

        return $this->fetchJson(['success' => true, 'data' => ['projects' => $projects, 'warnings' => $statsWarnings]]);
    }

    /** 项目明细：项目信息 + 会话/任务/流程列表 */
    public function getProject()
    {
        $id = (int)$this->request->getParam('id', 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('项目 ID 无效')]);
        }

        try {
            $project = ObjectManager::getInstance(AgentProject::class)->clearData()->load($id);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询项目明细'))]);
        }
        if (!$project->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('项目不存在')]);
        }

        $info = [
            'project_id' => (int)$project->getData(AgentProject::schema_fields_PROJECT_ID),
            'project_key' => (string)$project->getData(AgentProject::schema_fields_PROJECT_KEY),
            'name' => (string)$project->getData(AgentProject::schema_fields_NAME),
            'website_id' => (int)$project->getData(AgentProject::schema_fields_WEBSITE_ID),
            'owner_type' => (string)$project->getData(AgentProject::schema_fields_OWNER_TYPE),
            'owner_id' => (int)$project->getData(AgentProject::schema_fields_OWNER_ID),
            'status' => (string)$project->getData(AgentProject::schema_fields_STATUS),
            'work_mode_code' => (string)$project->getData(AgentProject::schema_fields_WORK_MODE_CODE),
            'workdir' => (string)$project->getData(AgentProject::schema_fields_WORKDIR),
            'sandbox' => (int)$project->getData(AgentProject::schema_fields_SANDBOX),
            'created_time' => (int)$project->getData(AgentProject::schema_fields_CREATED_TIME),
            'updated_time' => (int)$project->getData(AgentProject::schema_fields_UPDATED_TIME),
        ];

        // BUG-76：静默空 catch 让「子表死掉」与「项目确实没数据」不可区分，降级为 warnings
        $warnings = [];
        $sessions = [];
        try {
            $rows = ObjectManager::getInstance(AgentChatSession::class)->reset()
                ->where(AgentChatSession::schema_fields_PROJECT_ID, $id)
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $sessions[] = [
                    'session_id' => (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0),
                    'title' => (string)($row[AgentChatSession::schema_fields_TITLE] ?? ''),
                    'role_id' => (int)($row[AgentChatSession::schema_fields_ROLE_ID] ?? 0),
                    'message_count' => (int)($row[AgentChatSession::schema_fields_MESSAGE_COUNT] ?? 0),
                    'total_tokens' => (int)($row[AgentChatSession::schema_fields_TOTAL_TOKENS] ?? 0),
                    'updated_at' => (int)($row[AgentChatSession::schema_fields_UPDATED_AT] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $warnings[] = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                ? __('会话清单加载失败：') . $_detail
                : __('会话清单加载失败，请稍后重试');
        }

        $tasks = [];
        try {
            $rows = ObjectManager::getInstance(AgentTask::class)->reset()
                ->where(AgentTask::schema_fields_PROJECT_ID, $id)
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $tasks[] = $this->taskRow($row);
            }
        } catch (\Throwable $e) {
            $warnings[] = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                ? __('任务清单加载失败：') . $_detail
                : __('任务清单加载失败，请稍后重试');
        }

        $flows = [];
        try {
            $rows = ObjectManager::getInstance(AgentFlow::class)->reset()
                ->where(AgentFlow::schema_fields_PROJECT_ID, $id)
                ->order(AgentFlow::schema_fields_UPDATED_TIME, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $flows[] = [
                    'flow_id' => (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0),
                    'name' => (string)($row[AgentFlow::schema_fields_NAME] ?? ''),
                    'status' => (string)($row[AgentFlow::schema_fields_STATUS] ?? ''),
                    'version' => (int)($row[AgentFlow::schema_fields_VERSION] ?? 0),
                    'updated_time' => (int)($row[AgentFlow::schema_fields_UPDATED_TIME] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $warnings[] = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                ? __('流程清单加载失败：') . $_detail
                : __('流程清单加载失败，请稍后重试');
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'project' => $info,
                'sessions' => $sessions,
                'tasks' => $tasks,
                'flows' => $flows,
                'warnings' => $warnings,
            ],
        ]);
    }

    /**
     * 按项目分桶统计：会话数 / 任务状态分布 / 流程数 / 最近活跃时间
     *
     * @param-out array<int,string> $warnings BUG-76：子表查询失败不再空吞
     * @return array<int,array{sessions:int,tasks_total:int,tasks:array<string,int>,flows:int,last_activity:int}>
     */
    private function collectStats(array &$warnings = []): array
    {
        $warnings = [];
        $stats = [];
        $bucket = static function &(int $pid) use (&$stats): array {
            if (!isset($stats[$pid])) {
                $stats[$pid] = ['sessions' => 0, 'tasks_total' => 0, 'tasks' => [], 'flows' => 0, 'last_activity' => 0];
            }
            return $stats[$pid];
        };

        try {
            $rows = ObjectManager::getInstance(AgentChatSession::class)->reset()
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->order(AgentChatSession::schema_fields_SESSION_ID, 'DESC')
                ->limit(self::MAX_SCAN_ROWS)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[AgentChatSession::schema_fields_PROJECT_ID] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $bucket($pid)['sessions']++;
                $t = (int)($row[AgentChatSession::schema_fields_UPDATED_AT] ?? 0);
                if ($t > $stats[$pid]['last_activity']) {
                    $stats[$pid]['last_activity'] = $t;
                }
            }
        } catch (\Throwable $e) {
            $warnings[] = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                ? __('会话统计加载失败：') . $_detail
                : __('会话统计加载失败，请稍后重试');
        }

        try {
            $rows = ObjectManager::getInstance(AgentTask::class)->reset()
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(self::MAX_SCAN_ROWS)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[AgentTask::schema_fields_PROJECT_ID] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $status = (string)($row[AgentTask::schema_fields_STATUS] ?? '');
                $bucket($pid)['tasks_total']++;
                $bucket($pid)['tasks'][$status] = ($bucket($pid)['tasks'][$status] ?? 0) + 1;
                $t = (int)($row[AgentTask::schema_fields_CREATED_TIME] ?? 0);
                if ($t > $stats[$pid]['last_activity']) {
                    $stats[$pid]['last_activity'] = $t;
                }
            }
        } catch (\Throwable $e) {
            $warnings[] = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                ? __('任务统计加载失败：') . $_detail
                : __('任务统计加载失败，请稍后重试');
        }

        try {
            $rows = ObjectManager::getInstance(AgentFlow::class)->reset()
                ->limit(self::MAX_SCAN_ROWS)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[AgentFlow::schema_fields_PROJECT_ID] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $bucket($pid)['flows']++;
            }
        } catch (\Throwable $e) {
            $warnings[] = ($_detail = \Weline\Agent\Service\ExceptionHumanizer::detail($e)) !== ''
                ? __('流程统计加载失败：') . $_detail
                : __('流程统计加载失败，请稍后重试');
        }

        return $stats;
    }

    /** @param array<string,mixed> $row */
    private function taskRow(array $row): array
    {
        return [
            'task_id' => (int)($row[AgentTask::schema_fields_TASK_ID] ?? 0),
            'project_id' => (int)($row[AgentTask::schema_fields_PROJECT_ID] ?? 0),
            'session_id' => (int)($row[AgentTask::schema_fields_SESSION_ID] ?? 0),
            'assignee_role_id' => (int)($row[AgentTask::schema_fields_ASSIGNEE_ROLE_ID] ?? 0),
            'assignee_agent_code' => (string)($row[AgentTask::schema_fields_ASSIGNEE_AGENT_CODE] ?? ''),
            'prompt' => mb_substr((string)($row[AgentTask::schema_fields_PROMPT] ?? ''), 0, 200),
            'require_approval' => (int)($row[AgentTask::schema_fields_REQUIRE_APPROVAL] ?? 0),
            'status' => (string)($row[AgentTask::schema_fields_STATUS] ?? ''),
            'error' => (string)($row[AgentTask::schema_fields_ERROR] ?? ''),
            'created_by_type' => (string)($row[AgentTask::schema_fields_CREATED_BY_TYPE] ?? ''),
            'created_time' => (int)($row[AgentTask::schema_fields_CREATED_TIME] ?? 0),
            'finished_time' => (int)($row[AgentTask::schema_fields_FINISHED_TIME] ?? 0),
        ];
    }
}
