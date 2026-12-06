<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Service\AgentAdminService;
use Weline\Agent\Service\NaturalTimeParser;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Agent\Service\AgentRuntimeService;
use Weline\Framework\Manager\ObjectManager;

/**
 * 定时任务管理技能（schedule.manage）
 *
 * 供团队牵头人/管理层把「要不要定时、多久一次」落成 AgentSchedule：
 * list 查看、save 创建/更新（when 支持 cron 表达式或中文自然语言，
 * 经 NaturalTimeParser 转 cron）、delete 删除。
 * ScheduleRunner cron 每 5 分钟消费到期任务，以角色身份跑回合。
 */
class ScheduleManageSkill implements SkillInterface
{
    public function __construct(
        private ?AgentAdminService $admin = null,
        private ?NaturalTimeParser $timeParser = null,
        private ?AgentRuntimeService $runtime = null,
    ) {
    }

    public function getCode(): string
    {
        return 'schedule.manage';
    }

    public function getName(): string
    {
        return (string)__('定时任务管理');
    }

    public function getDescription(): string
    {
        return (string)__('定时任务管理：list 查看、save 创建/更新（when 支持 cron 或「每天早上9点」「每30分钟」等自然语言）、delete 删除');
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
                    'enum' => ['list', 'save', 'delete'],
                    'description' => (string)__('操作类型'),
                ],
                'id' => ['type' => 'integer', 'description' => (string)__('save 更新/delete 目标 schedule_id（list 返回值）')],
                'role_id' => ['type' => 'integer', 'description' => (string)__('save 目标角色ID（与 role_code 二选一）')],
                'role_code' => ['type' => 'string', 'description' => (string)__('save 目标角色 code（与 role_id 二选一）')],
                'project_id' => ['type' => 'integer', 'description' => (string)__('项目ID（可选，缺省用会话绑定项目）')],
                'name' => ['type' => 'string', 'description' => (string)__('save 任务名称（必填）')],
                'description' => ['type' => 'string', 'description' => (string)__('save 任务描述（可选）')],
                'prompt' => ['type' => 'string', 'description' => (string)__('save 到点执行的提示词（必填）')],
                'when' => ['type' => 'string', 'description' => (string)__('save 触发时间：cron 表达式（如 0 9 * * *）或自然语言（每天早上9点/每30分钟/每小时）')],
                'status' => ['type' => 'string', 'description' => (string)__('save 状态：enabled/disabled（缺省 enabled）')],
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
            'list' => $this->actionList($params),
            'save' => $this->actionSave($params, $context),
            'delete' => $this->actionDelete($params),
            default => SkillResult::error('未知 action: ' . $action . '（合法值：' . implode('、', $this->getParameters()['properties']['action']['enum'] ?? []) . '）'),
        };
    }

    /* ================= list ================= */

    private function actionList(array $params): SkillResult
    {
        $roleId = $this->resolveRoleId($params);
        $projectId = (int)($params['project_id'] ?? 0);
        try {
            $q = (clone ObjectManager::getInstance(AgentSchedule::class))->reset()->clearQuery()
                ->order(AgentSchedule::schema_fields_SCHEDULE_ID, 'DESC')
                ->limit(200);
            if ($roleId > 0) {
                $q->where(AgentSchedule::schema_fields_ROLE_ID, $roleId);
            }
            $rows = $q->select()->fetchArray();
        } catch (\Throwable $e) {
            return SkillResult::error('查询失败: ' . $e->getMessage());
        }
        $items = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rid = (int)($row[AgentSchedule::schema_fields_ROLE_ID] ?? 0);
            // BUG-90：project 归属如实解析自 context JSON——此前直接回显入参 project_id
            // 到每一行，模型读列表会误以为所有调度都属于该项目（假归属误导）。
            // 未传 project_id 时更糟：每行都印着 0（全局），与事实完全脱钩。
            $rowProjectId = 0;
            $ctxRaw = $row[AgentSchedule::schema_fields_CONTEXT] ?? '';
            if (is_string($ctxRaw) && $ctxRaw !== '') {
                $ctxArr = json_decode($ctxRaw, true);
                if (is_array($ctxArr)) {
                    $rowProjectId = (int)($ctxArr['project_id'] ?? 0);
                }
            } elseif (is_array($ctxRaw)) {
                $rowProjectId = (int)($ctxRaw['project_id'] ?? 0);
            }
            if ($projectId > 0 && $rowProjectId !== $projectId) {
                continue; // 显式按项目过滤时如实过滤（此前忽略 project_id 参数）
            }
            $items[] = [
                'id' => (int)($row[AgentSchedule::schema_fields_SCHEDULE_ID] ?? 0),
                'role_id' => $rid,
                'name' => (string)($row[AgentSchedule::schema_fields_NAME] ?? ''),
                'description' => (string)($row[AgentSchedule::schema_fields_DESCRIPTION] ?? ''),
                'trigger_expr' => (string)($row[AgentSchedule::schema_fields_TRIGGER_EXPR] ?? ''),
                'prompt' => mb_substr((string)($row[AgentSchedule::schema_fields_PROMPT] ?? ''), 0, 200),
                'status' => (string)($row[AgentSchedule::schema_fields_STATUS] ?? ''),
                'next_run_at' => (int)($row[AgentSchedule::schema_fields_NEXT_RUN_AT] ?? 0),
                'project_id' => $rowProjectId,
            ];
        }
        return SkillResult::success(['schedules' => $items, 'count' => count($items)]);
    }

    /* ================= save ================= */

    private function actionSave(array $params, SkillContext $context): SkillResult
    {
        $name = trim((string)($params['name'] ?? ''));
        $prompt = trim((string)($params['prompt'] ?? ''));
        if ($name === '' || $prompt === '') {
            return SkillResult::error('save 需要 name 与 prompt');
        }
        $roleId = $this->resolveRoleId($params);
        if ($roleId <= 0) {
            // 缺省：当前会话角色
            try {
                $roleId = (int)$context->getRole()->getData(AgentRole::schema_fields_ROLE_ID);
                if ($roleId <= 0) {
                    $roleId = (int)$context->getRole()->getId();
                }
            } catch (\Throwable) {
                $roleId = 0;
            }
        }
        if ($roleId <= 0) {
            return SkillResult::error('无法确定目标角色：请提供 role_id 或 role_code');
        }

        $when = trim((string)($params['when'] ?? ''));
        $cron = '';
        if ($when !== '') {
            $parser = $this->timeParser ?? new NaturalTimeParser();
            $cron = (string)$parser->parse($when);
            if ($cron === '') {
                // 非自然语言 → 直接当 cron 校验
                if ($parser->validate($when)) {
                    $cron = $when;
                }
            }
            if ($cron === '' || !$parser->validate($cron)) {
                return SkillResult::error('when 无法解析为有效时间：' . $when . '（支持 cron 或「每天早上9点」「每30分钟」等）');
            }
        } else {
            return SkillResult::error('save 需要 when（cron 表达式或自然语言时间）');
        }

        $status = strtolower(trim((string)($params['status'] ?? AgentSchedule::STATUS_ENABLED)));
        if (!in_array($status, [AgentSchedule::STATUS_ENABLED, AgentSchedule::STATUS_DISABLED], true)) {
            $status = AgentSchedule::STATUS_ENABLED;
        }

        try {
            $svc = $this->admin ?? ObjectManager::getInstance(AgentAdminService::class);
            $result = $svc->saveSchedule([
                'id' => (int)($params['id'] ?? 0),
                'role_id' => $roleId,
                'name' => $name,
                'description' => (string)($params['description'] ?? ''),
                'trigger_expr' => $cron,
                'prompt' => $prompt,
                'status' => $status,
                'context' => ['project_id' => (int)($params['project_id'] ?? 0)],
            ]);
        } catch (\Throwable $e) {
            return SkillResult::error('保存失败: ' . $e->getMessage());
        }
        if (empty($result['success'])) {
            return SkillResult::error((string)($result['msg'] ?? '保存失败'));
        }
        $human = '';
        try {
            $human = (new NaturalTimeParser())->toHumanReadable($cron);
        } catch (\Throwable) {
        }
        return SkillResult::success([
            'id' => (int)($result['data']['id'] ?? 0),
            'role_id' => $roleId,
            'cron' => $cron,
            'human' => $human,
            'status' => $status,
            'action' => (int)($params['id'] ?? 0) > 0 ? 'updated' : 'created',
        ], '定时任务已保存');
    }

    /* ================= delete ================= */

    private function actionDelete(array $params): SkillResult
    {
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            return SkillResult::error('delete 需要 id');
        }
        try {
            $svc = $this->admin ?? ObjectManager::getInstance(AgentAdminService::class);
            $result = $svc->deleteSchedule($id);
        } catch (\Throwable $e) {
            return SkillResult::error('删除失败: ' . $e->getMessage());
        }
        if (empty($result['success'])) {
            return SkillResult::error((string)($result['msg'] ?? '删除失败'));
        }
        return SkillResult::success(['id' => $id], '定时任务已删除');
    }

    /* ================= helpers ================= */

    private function resolveRoleId(array $params): int
    {
        $roleId = (int)($params['role_id'] ?? 0);
        if ($roleId > 0) {
            return $roleId;
        }
        $code = strtolower(trim((string)($params['role_code'] ?? '')));
        if ($code === '') {
            return 0;
        }
        try {
            $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
            $role = $runtime->resolveRole(['role_code' => $code]);
            if ((string)$role->getData(AgentRole::schema_fields_CODE) === $code) {
                $rid = (int)$role->getData(AgentRole::schema_fields_ROLE_ID);
                return $rid > 0 ? $rid : (int)$role->getId();
            }
        } catch (\Throwable) {
        }
        return 0;
    }
}
