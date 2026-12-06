<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Agent\Service\AgentAdminService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Ai\Service\Agent\AgentCatalogService;
use Weline\Framework\Manager\ObjectManager;

/**
 * 角色管理技能（role.manage）—— 节点助手/流程助手创建与维护可复用角色
 *
 * 角色双轨归属：project_id=0 全局角色；>0 项目私有角色。
 * 画布会话（flow_scope）上下文：默认把新角色挂到当前流程所属项目
 * （项目私有），scope=global 时建全局角色；无流程上下文默认全局。
 * 写操作直接落库 w_weline_agent_role（复用 AgentAdminService::saveRole）。
 */
class RoleManageSkill implements SkillInterface
{
    public function getCode(): string
    {
        return 'role.manage';
    }

    public function getName(): string
    {
        return (string)__('角色管理');
    }

    public function getDescription(): string
    {
        return (string)__('创建/更新/启停可复用智能体角色：list 看角色目录、save 新建或更新、toggle 启停。'
            . '新角色默认归属当前流程项目（项目私有），scope=global 建全局角色');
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
                    'enum' => ['list', 'save', 'toggle'],
                    'description' => (string)__('操作：list=角色目录 save=新建/更新角色 toggle=启停角色'),
                ],
                'role_id' => ['type' => 'integer', 'description' => (string)__('save 更新/toggle 目标角色ID（list 可省略）')],
                'code' => ['type' => 'string', 'description' => (string)__('角色代码（小写字母/数字/下划线，创建必填；更新可省略）')],
                'name' => ['type' => 'string', 'description' => (string)__('角色名称（创建必填）')],
                'system_prompt' => ['type' => 'string', 'description' => (string)__('系统提示词（角色的人设/职责/输出规范）')],
                'description' => ['type' => 'string', 'description' => (string)__('角色描述（列表展示用，一句话）')],
                'parent_role_id' => ['type' => 'integer', 'description' => (string)__('直接上级角色ID（组织汇报链；0=顶层）')],
                'agent_code' => ['type' => 'string', 'description' => (string)__('绑定任务型智能体代码（Weline_Ai 目录；空=跟随引擎）')],
                'skills' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => (string)__('授予的技能代码列表（须为已存在的激活技能）')],
                'permissions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => (string)__('授权权限列表（技能=工具面，权限=放行闸，两者都要配）：格式 <type>.<action>[:<scope>]，如 http.request:* / fs.read:/path/* / fs.write:/path/* / shell.execute。执行岗无权限会连撞 Permission denied 无法实操')],
                'exec_tier' => ['type' => 'string', 'enum' => ['ask', 'plan', 'code'], 'description' => (string)__('默认执行档位')],
                'scope' => ['type' => 'string', 'enum' => ['project', 'global'], 'description' => (string)__('角色归属：project=当前流程项目（默认） global=全局复用')],
                'project_id' => ['type' => 'integer', 'description' => (string)__('显式指定项目ID（覆盖 scope；0=全局）')],
                'enabled' => ['type' => 'boolean', 'description' => (string)__('toggle 目标状态（缺省=切换）')],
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
        return match ($action) {
            'list' => $this->actionList($context),
            'save' => $this->actionSave($params, $context),
            'toggle' => $this->actionToggle($params),
            default => SkillResult::error('未知 action: ' . $action . '（合法值：' . implode('、', $this->getParameters()['properties']['action']['enum'] ?? []) . '）'),
        };
    }

    /* ================= 只读 ================= */

    private function actionList(SkillContext $context): SkillResult
    {
        $flowProjectId = $this->flowProjectId($context);
        try {
            $rows = ObjectManager::getInstance(AgentRole::class)->reset()
                ->order(AgentRole::schema_fields_PARENT_ROLE_ID, 'ASC')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(500)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return SkillResult::error('角色查询失败: ' . $e->getMessage());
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
                'parent_role_id' => (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0),
                'project_id' => (int)($row[AgentRole::schema_fields_PROJECT_ID] ?? 0),
                'agent_code' => (string)($row[AgentRole::schema_fields_AGENT_CODE] ?? ''),
                'status' => (string)($row[AgentRole::schema_fields_STATUS] ?? ''),
            ];
        }
        return SkillResult::success([
            'flow_project_id' => $flowProjectId,
            'default_scope_project_id' => $flowProjectId,
            'roles' => $roles,
        ]);
    }

    /* ================= 写 ================= */

    private function actionSave(array $params, SkillContext $context): SkillResult
    {
        $roleId = (int)($params['role_id'] ?? 0);
        $code = strtolower(trim((string)($params['code'] ?? '')));
        $name = trim((string)($params['name'] ?? ''));

        // code 规范化：容忍助手给的「SEO 专员」→ seo_zhiyuan？不做翻译，
        // 仅做字符规整；中文/空格转下划线，非法字符剔除
        $code = (string)preg_replace('/[^a-z0-9_]+/', '_', $code);
        $code = trim($code, '_');
        if ($code !== '' && !preg_match('/^[a-z]/', $code)) {
            $code = 'role_' . $code;
        }

        if ($roleId <= 0 && ($code === '' || $name === '')) {
            return SkillResult::error('创建角色需要 code 与 name');
        }
        if ($name === '' && $roleId > 0) {
            // 更新时 name 可省略——从库里取
            $name = '';
        }
        if ($code !== '' && !preg_match('/^[a-z][a-z0-9_]{0,62}$/', $code)) {
            return SkillResult::error('code 非法：仅允许小写字母/数字/下划线且字母开头');
        }

        // 归属裁决：显式 project_id > scope > 流程项目 > 全局；-1=显式指定但项目不存在
        $projectId = $this->resolveProjectId($params, $context);
        if ($projectId === -1) {
            return SkillResult::error('project_id 指定的项目不存在: ' . (int)$params['project_id']
                . '——修正 ID 或用 org.route action=projects 按名称查真实项目；明确要全局角色请传 project_id=0');
        }

        // 上级角色校验（存在 + 非自己 + 不成环）
        $parentId = (int)($params['parent_role_id'] ?? 0);
        if ($parentId > 0) {
            if ($parentId === $roleId) {
                return SkillResult::error('上级角色不能是自己');
            }
            if (!$this->roleExists($parentId)) {
                return SkillResult::error('上级角色不存在: ' . $parentId);
            }
            if ($roleId > 0 && $this->wouldCycle($roleId, $parentId)) {
                return SkillResult::error('上级角色会形成汇报环');
            }
        }

        // 技能白名单校验：只保留存在的激活技能，未知码回报
        $skills = $params['skills'] ?? [];
        $skills = is_array($skills) ? $skills : [];
        $skills = array_values(array_unique(array_filter(array_map(
            static fn($s) => strtolower(trim((string)$s)), $skills
        ))));
        $skippedSkills = [];
        if ($skills !== []) {
            try {
                $valid = [];
                foreach ($skills as $sc) {
                    $found = ObjectManager::getInstance(AgentSkill::class)->reset()
                        ->where(AgentSkill::schema_fields_CODE, $sc)
                        ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
                        ->find()->fetch();
                    if ($found->getId()) {
                        $valid[] = $sc;
                    } else {
                        $skippedSkills[] = $sc;
                    }
                }
                $skills = $valid;
            } catch (\Throwable) {
            }
        }

        // agent_code 校验：非空必须命中任务型 Agent 目录（active+present）
        $agentCode = trim((string)($params['agent_code'] ?? ''));
        if ($agentCode !== '') {
            try {
                $item = ObjectManager::getInstance(AgentCatalogService::class)->findByCode($agentCode);
                if (!is_array($item) || empty($item['is_active']) || empty($item['is_present'])) {
                    return SkillResult::error('agent_code 不在可用智能体目录: ' . $agentCode
                        . '（可用：' . $this->agentCatalogText() . '）');
                }
            } catch (\Throwable) {
            }
        }

        $execTier = strtolower(trim((string)($params['exec_tier'] ?? '')));
        if (!in_array($execTier, ['ask', 'plan', 'code'], true)) {
            $execTier = '';
        }

        // 权限列表规整：去空白/去重/只留 <type>.<action>[:<scope>] 形态
        $permissions = $params['permissions'] ?? [];
        $permissions = is_array($permissions) ? $permissions : [];
        $permissions = array_values(array_unique(array_filter(array_map(
            static fn($p) => trim((string)$p),
            $permissions
        ), static fn($p) => $p !== '' && preg_match('/^[a-z*][a-z0-9_*]*\\.[a-z*][a-z0-9_*]*(:.+)?$/i', $p))));

        $payload = [
            'id' => $roleId,
            'code' => $code,
            'name' => $name,
            'system_prompt' => (string)($params['system_prompt'] ?? ''),
            'description' => (string)($params['description'] ?? ''),
            'agent_code' => $agentCode,
            'skills' => $skills,
            'parent_role_id' => $parentId,
            'project_id' => $projectId,
            'exec_tier' => $execTier !== '' ? $execTier : 'code',
            'permissions' => $permissions,
        ];
        // 更新时未提供的字段不覆盖：saveRole 语义是全量写，
        // 故更新路径先读库合并缺省值
        if ($roleId > 0) {
            $merged = $this->mergeExisting($roleId, $payload, $params);
            if ($merged === null) {
                return SkillResult::error('角色不存在: ' . $roleId);
            }
            $payload = $merged;
        }

        try {
            $svc = ObjectManager::getInstance(AgentAdminService::class);
            $result = $svc->saveRole($payload);
        } catch (\Throwable $e) {
            return SkillResult::error('角色保存失败: ' . $e->getMessage());
        }
        if (empty($result['success'])) {
            return SkillResult::error((string)($result['msg'] ?? '保存失败'));
        }

        $newId = (int)($result['data']['id'] ?? 0);
        return SkillResult::success([
            'role_id' => $newId,
            'code' => $payload['code'],
            'name' => $payload['name'],
            // BUG-91：回显必须如实反映实际落库归属——更新路径 mergeExisting 会回填
            // 角色原归属，若回显用解析值 $projectId（画布会话流程项目），下游会误以为
            // 归属被改写（假归属误导，与 BUG-90 同类病灶）。
            'project_id' => (int)$payload['project_id'],
            'action' => $roleId > 0 ? 'updated' : 'created',
            'skipped_skills' => $skippedSkills,
        ], $roleId > 0 ? '角色已更新' : '角色已创建');
    }

    private function actionToggle(array $params): SkillResult
    {
        $roleId = (int)($params['role_id'] ?? 0);
        if ($roleId <= 0) {
            return SkillResult::error('缺少 role_id');
        }

        // enabled 参数兑现（BUG-91）：schema 早已声明但此前从未被读取——模型照文档
        // 传 enabled=true 期望启用，实际却是盲翻转（已启用角色反被停用）。
        $targetEnabled = null;
        if (array_key_exists('enabled', $params)) {
            $raw = $params['enabled'];
            if (is_bool($raw)) {
                $targetEnabled = $raw;
            } elseif (is_string($raw)) {
                $v = strtolower(trim($raw));
                if (in_array($v, ['true', '1', 'yes'], true)) {
                    $targetEnabled = true;
                } elseif (in_array($v, ['false', '0', 'no'], true)) {
                    $targetEnabled = false;
                }
            } elseif (is_int($raw)) {
                $targetEnabled = $raw !== 0;
            }
        }
        if ($targetEnabled !== null) {
            try {
                $role = ObjectManager::getInstance(AgentRole::class)->clearData()->load($roleId)->fetch();
            } catch (\Throwable $e) {
                return SkillResult::error('角色查询失败: ' . $e->getMessage());
            }
            if (!$role->getId()) {
                return SkillResult::error('角色不存在: ' . $roleId);
            }
            $currentlyEnabled = (string)$role->getData(AgentRole::schema_fields_STATUS) === AgentRole::STATUS_ENABLED;
            if ($currentlyEnabled === $targetEnabled) {
                return SkillResult::success([
                    'status' => $currentlyEnabled ? AgentRole::STATUS_ENABLED : AgentRole::STATUS_DISABLED,
                    'unchanged' => true,
                ], '角色已是目标状态，无需变更');
            }
        }

        try {
            $result = ObjectManager::getInstance(AgentAdminService::class)->toggleRole($roleId);
        } catch (\Throwable $e) {
            return SkillResult::error('操作失败: ' . $e->getMessage());
        }
        if (empty($result['success'])) {
            return SkillResult::error((string)($result['msg'] ?? '操作失败'));
        }
        return SkillResult::success($result['data'] ?? [], '状态已切换');
    }

    /* ================= 辅助 ================= */

    /** 画布会话 flow_scope → flow → project_id（无绑定=0） */
    private function flowProjectId(SkillContext $context): int
    {
        try {
            $meta = $context->getSession()->getMetadata();
            $fs = $meta['flow_scope'] ?? [];
            if (is_string($fs)) {
                $fs = json_decode($fs, true) ?: [];
            }
            $flowId = (int)($fs['flow_id'] ?? 0);
            if ($flowId <= 0) {
                return 0;
            }
            $flow = ObjectManager::getInstance(AgentFlow::class)->clearData()->load($flowId)->fetch();
            return $flow->getId() ? (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 归属裁决：显式 project_id > scope > 流程项目 > 全局。
     * BUG-91：显式传入不存在的 project_id 时此前静默返回 0（=全局），
     * 角色被建成全局而回执印着「项目角色」——误导与事实完全脱钩。
     * 返回 -1 表示显式指定但项目不存在，调用方必须报错拒绝。
     */
    private function resolveProjectId(array $params, SkillContext $context): int
    {
        if (array_key_exists('project_id', $params)) {
            $pid = max(0, (int)$params['project_id']);
            if ($pid > 0) {
                try {
                    $p = ObjectManager::getInstance(AgentProject::class)->clearData()->load($pid)->fetch();
                    return $p->getId() ? $pid : -1;
                } catch (\Throwable) {
                    return -1;
                }
            }
            return 0; // 显式传 0 = 用户明确要全局角色
        }
        $scope = strtolower(trim((string)($params['scope'] ?? 'project')));
        if ($scope === 'global') {
            return 0;
        }
        return $this->flowProjectId($context);
    }

    private function roleExists(int $roleId): bool
    {
        try {
            $r = ObjectManager::getInstance(AgentRole::class)->clearData()->load($roleId)->fetch();
            return (bool)$r->getId();
        } catch (\Throwable) {
            return false;
        }
    }

    /** parent 祖先链上溯，若能回到 roleId 则成环 */
    private function wouldCycle(int $roleId, int $parentId): bool
    {
        $cur = $parentId;
        for ($i = 0; $i < 20 && $cur > 0; $i++) {
            if ($cur === $roleId) {
                return true;
            }
            try {
                $r = ObjectManager::getInstance(AgentRole::class)->clearData()->load($cur)->fetch();
                $cur = (int)$r->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
            } catch (\Throwable) {
                return false;
            }
        }
        return false;
    }

    /**
     * 更新路径字段合并：saveRole 是全量写，未显式提供的字段回填库中原值，
     * 防止「只改名字」把 system_prompt/skills/agent_code 冲掉。
     * @return array<string,mixed>|null
     */
    private function mergeExisting(int $roleId, array $payload, array $params): ?array
    {
        try {
            $role = ObjectManager::getInstance(AgentRole::class)->clearData()->load($roleId)->fetch();
        } catch (\Throwable) {
            return null;
        }
        if (!$role->getId()) {
            return null;
        }
        $backfill = [
            'code' => AgentRole::schema_fields_CODE,
            'name' => AgentRole::schema_fields_NAME,
            'system_prompt' => AgentRole::schema_fields_SYSTEM_PROMPT,
            'description' => AgentRole::schema_fields_DESCRIPTION,
        ];
        foreach ($backfill as $key => $field) {
            if (!array_key_exists($key, $params) || trim((string)$payload[$key]) === '') {
                $payload[$key] = (string)$role->getData($field);
            }
        }
        if (!array_key_exists('agent_code', $params)) {
            $payload['agent_code'] = (string)$role->getData(AgentRole::schema_fields_AGENT_CODE);
        }
        if (!array_key_exists('skills', $params)) {
            $payload['skills'] = $role->getSkills();
        }
        if (!array_key_exists('parent_role_id', $params)) {
            $payload['parent_role_id'] = (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
        }
        if (!array_key_exists('project_id', $params) && !array_key_exists('scope', $params)) {
            $payload['project_id'] = (int)$role->getData(AgentRole::schema_fields_PROJECT_ID);
        }
        if (!array_key_exists('exec_tier', $params)) {
            $payload['exec_tier'] = (string)($role->getData(AgentRole::schema_fields_EXEC_TIER) ?: 'code');
        }
        if (!array_key_exists('permissions', $params)) {
            $payload['permissions'] = $role->getPermissions();
        }
        return $payload;
    }

    private function agentCatalogText(): string
    {
        try {
            $codes = [];
            foreach (ObjectManager::getInstance(AgentCatalogService::class)->listCatalog(false) as $item) {
                if (!empty($item['is_active']) && !empty($item['is_present'])) {
                    $codes[] = (string)($item['code'] ?? '');
                }
            }
            return implode(',', array_filter($codes));
        } catch (\Throwable) {
            return '';
        }
    }
}
