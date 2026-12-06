<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Agent\Service\AgentAdminService;
use Weline\Agent\Service\WorkModeService;
use Weline\Ai\Model\AiModel;
use Weline\Ai\Service\Agent\AgentCatalogService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 前台角色管理 API（团队平台「角色」视图 + 节点/会话选择器共用）
 *
 * 角色双轨归属：project_id=0 全局角色（各项目/流程复用）；
 * project_id>0 项目私有角色（仅该项目上下文可选）。
 *
 * 端点（自动生成）：
 *   GET  /agent/api/v1/role/list                  全量角色（含停用，管理视图）
 *   GET  /agent/api/v1/role/options?project_id=   启用角色选项（全局+指定项目）
 *   GET  /agent/api/v1/role/agents                任务型智能体目录（节点智能体选择）
 *   GET  /agent/api/v1/role/form-meta             编辑表单元数据（技能/模型/项目/工作模式/上级候选）
 *   POST /agent/api/v1/role/save                  新建/更新角色
 *   POST /agent/api/v1/role/toggle                启用/停用
 *   POST /agent/api/v1/role/delete                删除（默认角色拒绝）
 * @Extra type=fpc enabled=false
 */
class Role extends FrontendController
{
    public function __construct(
        private readonly AgentRole $roleModel,
        private readonly AgentAdminService $adminService,
    ) {}

    /** 全量角色（含停用）：管理视图用，字段比 options 全 */
    public function getList()
    {
        try {
            $rows = $this->roleModel->reset()
                ->order(AgentRole::schema_fields_PARENT_ROLE_ID, 'ASC')
                ->order(AgentRole::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(500)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询角色'))]);
        }

        $roles = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $roles[] = $this->roleRow($row, true);
        }

        return $this->fetchJson(['success' => true, 'data' => ['roles' => $roles]]);
    }

    /**
     * 启用角色选项：project_id=0 返回全部启用角色（管理/兼容）；
     * project_id>0 返回 全局角色 + 该项目私有角色。
     */
    public function getOptions()
    {
        $projectId = max(0, (int)$this->request->getParam('project_id', 0));
        try {
            $rows = $this->roleModel->reset()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->order(AgentRole::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(500)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询角色'))]);
        }

        $roles = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rid = (int)($row[AgentRole::schema_fields_PROJECT_ID] ?? 0);
            if ($projectId > 0 && $rid > 0 && $rid !== $projectId) {
                continue; // 其他项目的私有角色不外泄
            }
            $roles[] = $this->roleRow($row, false);
        }

        return $this->fetchJson(['success' => true, 'data' => ['roles' => $roles]]);
    }

    /**
     * GET /agent/api/v1/role/detail?id=N
     * 单角色全量行（BUG-303）：编辑器打开必须以此为唯一数据源——
     * org 树/list 之外的瘦身载荷（无 skills/permissions/plugins/system_prompt）
     * 直接喂编辑器会产生「镜像全空→盲存清空四字段」的数据破坏链。
     */
    public function getDetail()
    {
        $id = (int)$this->request->getQuery('id', 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('角色 ID 无效')]);
        }
        try {
            $rows = $this->roleModel->reset()
                ->where(AgentRole::schema_fields_ROLE_ID, $id)
                ->limit(1)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('查询角色'))]);
        }
        $row = is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
        if ($row === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('角色不存在或已被删除')]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['role' => $this->roleRow($row, true)]]);
    }

    /** 任务型智能体目录（节点「智能体」选择器数据源） */
    public function getAgents()
    {
        // BUG-76：目录服务死掉时 catch 空吞 = 选择器渲染空壳与「未安装任何智能体」不可区分
        $warnings = [];
        $agents = [];
        try {
            $catalog = ObjectManager::getInstance(AgentCatalogService::class);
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
        } catch (\Throwable $e) {
            $warnings[] = __('智能体目录加载失败') . '：' . \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('加载智能体目录'));
        }
        usort($agents, static fn(array $a, array $b): int => strcmp((string)$a['code'], (string)$b['code']));

        return $this->fetchJson(['success' => true, 'data' => ['agents' => $agents, 'warnings' => $warnings]]);
    }

    /** 角色编辑表单元数据：技能/模型/项目/工作模式/上级候选 */
    public function getFormMeta()
    {
        // BUG-76：静默空 catch 会让「数据表死掉」与「未配置」不可区分——
        // 全部降级为 warnings 通道随 success 下发，前端可展示「部分元数据加载失败」。
        $warnings = [];
        $skills = [];
        try {
            $rows = ObjectManager::getInstance(AgentSkill::class)->reset()
                ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
                ->order(AgentSkill::schema_fields_CATEGORY, 'ASC')
                ->order(AgentSkill::schema_fields_CODE, 'ASC')
                ->limit(300)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $skills[] = [
                    'code' => (string)($row[AgentSkill::schema_fields_CODE] ?? ''),
                    'name' => (string)($row[AgentSkill::schema_fields_NAME] ?? ''),
                    'category' => (string)($row[AgentSkill::schema_fields_CATEGORY] ?? ''),
                    'description' => mb_substr((string)($row[AgentSkill::schema_fields_DESCRIPTION] ?? ''), 0, 120),
                ];
            }
        } catch (\Throwable $e) {
            $warnings[] = __('技能清单加载失败') . '：' . \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('加载技能清单'));
        }

        $models = [];
        try {
            $rows = ObjectManager::getInstance(AiModel::class)->reset()
                ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                ->where(AiModel::schema_fields_PRIMARY_MODALITY, AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)
                ->order(AiModel::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AiModel::schema_fields_ID, 'ASC')
                ->limit(500)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = trim((string)($row[AiModel::schema_fields_MODEL_CODE] ?? ''));
                if ($code === '') {
                    continue;
                }
                $models[] = [
                    'id' => (int)($row['id'] ?? 0),
                    'code' => $code,
                    'name' => (string)($row[AiModel::schema_fields_NAME] ?? $code),
                    'supplier' => (string)($row[AiModel::schema_fields_SUPPLIER] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            $warnings[] = __('模型清单加载失败') . '：' . \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('加载模型清单'));
        }

        $projects = [];
        try {
            $rows = ObjectManager::getInstance(AgentProject::class)->reset()
                ->where(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE)
                ->order(AgentProject::schema_fields_PROJECT_ID, 'ASC')
                ->limit(200)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $projects[] = [
                    'project_id' => (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0),
                    'name' => (string)($row[AgentProject::schema_fields_NAME] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            $warnings[] = __('项目清单加载失败') . '：' . \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('加载项目清单'));
        }

        $workModes = [];
        try {
            $wm = ObjectManager::getInstance(WorkModeService::class);
            foreach ($wm->listAll() as $m) {
                $a = $wm->toArray($m);
                if (!is_array($a)) {
                    continue;
                }
                $workModes[] = [
                    'id' => (string)($a['code'] ?? ''),
                    'code' => (string)($a['code'] ?? ''),
                    'name' => (string)($a['name'] ?? ''),
                    'enabled' => (int)($a['enabled'] ?? 1),
                ];
            }
        } catch (\Throwable $e) {
            $warnings[] = __('工作模式清单加载失败') . '：' . \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('加载工作模式清单'));
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'skills' => $skills,
                'models' => $models,
                'projects' => $projects,
                'work_modes' => $workModes,
                'warnings' => $warnings,
            ],
        ]);
    }

    /** 新建/更新角色（复用 AgentAdminService::saveRole + 组织字段） */
    public function postSave()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $result = $this->adminService->saveRole([
            'id' => (int)($data['role_id'] ?? $data['id'] ?? 0),
            'code' => trim((string)($data['code'] ?? '')),
            'name' => trim((string)($data['name'] ?? '')),
            'system_prompt' => (string)($data['system_prompt'] ?? ''),
            'model_id' => (int)($data['model_id'] ?? 0),
            'scenario_adapter_code' => trim((string)($data['scenario_adapter_code'] ?? '')),
            'status' => (string)($data['status'] ?? AgentRole::STATUS_ENABLED),
            'description' => (string)($data['description'] ?? ''),
            'icon' => (string)($data['icon'] ?? 'mdi-robot'),
            'permissions' => $data['permissions'] ?? [],
            'skills' => $data['skills'] ?? [],
            'plugins' => $data['plugins'] ?? [],
            'agent_code' => trim((string)($data['agent_code'] ?? '')),
            'model_config' => $data['model_config'] ?? null,
            'parent_role_id' => (int)($data['parent_role_id'] ?? 0),
            'project_id' => max(0, (int)($data['project_id'] ?? 0)),
            'work_mode' => trim((string)($data['work_mode'] ?? '')),
            'exec_tier' => strtolower(trim((string)($data['exec_tier'] ?? 'code'))),
            'self_optimize_enabled' => array_key_exists('self_optimize_enabled', $data) ? (!empty($data['self_optimize_enabled']) ? 1 : 0) : 1,
            'is_default' => !empty($data['is_default']) ? 1 : 0,
        ]);

        return $this->fetchJson($result);
    }

    public function postToggle()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $id = (int)($data['role_id'] ?? $data['id'] ?? 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('角色 ID 无效')]);
        }
        return $this->fetchJson($this->adminService->toggleRole($id));
    }

    public function postDelete()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $id = (int)($data['role_id'] ?? $data['id'] ?? 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('角色 ID 无效')]);
        }
        return $this->fetchJson($this->adminService->deleteRole($id));
    }

    /** @param array<string,mixed> $row */
    private function roleRow(array $row, bool $full): array
    {
        $out = [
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
            'self_optimize_enabled' => (int)($row[AgentRole::schema_fields_SELF_OPTIMIZE_ENABLED] ?? 1),
            'learning_notes' => $this->jsonArrayList($row[AgentRole::schema_fields_LEARNING_NOTES] ?? null),
            'updated_at' => (int)($row[AgentRole::schema_fields_UPDATED_AT] ?? 0),
        ];
        if ($full) {
            $out['system_prompt'] = (string)($row[AgentRole::schema_fields_SYSTEM_PROMPT] ?? '');
            $out['skills'] = $this->jsonList($row[AgentRole::schema_fields_SKILLS] ?? null);
            $out['permissions'] = $this->jsonList($row[AgentRole::schema_fields_PERMISSIONS] ?? null);
            $out['plugins'] = $this->jsonList($row[AgentRole::schema_fields_PLUGINS] ?? null);
            $out['model_id'] = (int)($row[AgentRole::schema_fields_MODEL_ID] ?? 0);
            $out['scenario_adapter_code'] = (string)($row[AgentRole::schema_fields_SCENARIO_ADAPTER_CODE] ?? '');
            $modelConfig = $row[AgentRole::schema_fields_MODEL_CONFIG] ?? null;
            $out['model_config'] = is_string($modelConfig) ? $modelConfig : json_encode($modelConfig, JSON_UNESCAPED_UNICODE);
        } else {
            $out['system_prompt'] = mb_substr((string)($row[AgentRole::schema_fields_SYSTEM_PROMPT] ?? ''), 0, 200);
        }
        return $out;
    }

    /** JSON 字符串/数组统一成 list<array>（角色经验教训等结构对象） */
    private function jsonArrayList($raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter($raw, 'is_array'));
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    /** JSON 字符串/数组统一成 list<string> */
    private function jsonList($raw): array
    {
        if (is_array($raw)) {
            return array_values(array_map('strval', $raw));
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }
}
