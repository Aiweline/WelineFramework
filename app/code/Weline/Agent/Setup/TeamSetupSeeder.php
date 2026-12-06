<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 团队编排种子：team.setup / schedule.manage 技能 + 通用助手绑定
 *
 * - team.setup：用户对通用助手说「建立一个团队」时的编排入口
 *   （访谈参数 → bootstrap 建项目/常设 CEO/流程草稿 → 队列异步派单给 CEO）；
 * - schedule.manage：CEO/牵头人/管理层把定时需求落成 AgentSchedule；
 * - general 角色 skills 追加 team.setup（幂等），system_prompt 追加
 *   【团队编排】指引块（标记包裹防重复）。
 */
final class TeamSetupSeeder
{
    public const SKILL_CODE = 'team.setup';
    public const SCHEDULE_SKILL_CODE = 'schedule.manage';
    private const SKILL_CLASS = 'Weline\\Agent\\Skill\\TeamSetupSkill';
    private const SCHEDULE_SKILL_CLASS = 'Weline\\Agent\\Skill\\ScheduleManageSkill';
    private const GENERAL_CODE = 'general';
    private const PROMPT_MARK = '【团队编排】';

    /** v1 旧块（精确匹配用于替换升级） */
    private const PROMPT_BLOCK_V1 = <<<'TXT'

【团队编排】当用户要「建立一个团队/项目组/AI 团队」时：
1. 先访谈问清楚：要建立什么组织、做什么项目、牵头人叫什么名字、是否需要定时任务（什么时候跑什么）；
2. 信息齐了调用 team.setup（action=bootstrap）一次性落地，不要自己逐步手搓；
3. bootstrap 返回后如实转述：牵头人是谁、任务已异步派出、进度可用 team.setup status 查询；
4. 禁止编造团队已建好——任务是队列异步执行，完成前只能说「已派单正在搭建」。
TXT;

    /** v2 旧块（精确匹配用于替换升级） */
    private const PROMPT_BLOCK_V2 = <<<'TXT'

【团队编排】当用户要「建立一个团队/项目组/AI 团队」时：
1. 用 chat.ask 一次性抛出全部访谈问题（禁止纯文本逐条追问）：
   - 团队/项目名称（开放题 allow_custom，无选项）；
   - 做什么/业务方向与预期产出（开放题 allow_custom）；
   - 牵头人叫什么名字（开放题 allow_custom）；
   - 团队规模（选项：1-3 人 / 4-6 人 / 7-10 人 / 10 人以上）；
   - 是否需要定时任务（选项：需要——请在自定义里说明跑什么+什么时候跑 / 不需要）。
2. 用户提交答案后：项目名与牵头人齐备即调 team.setup（action=bootstrap，含 team_scale）一次性落地，
   不要自己逐步手搓；缺关键信息就再用 chat.ask 补问缺失项；
3. bootstrap 返回后如实转述：牵头人是谁、任务已异步派出、进度可用 team.setup status 查询；
4. 禁止编造团队已建好——任务是队列异步执行，完成前只能说「已派单正在搭建」。
TXT;

    private const PROMPT_BLOCK = <<<'TXT'

【团队编排】当用户要「建立一个团队/项目组/AI 团队」时：
1. 用 chat.ask 一次性抛出全部访谈问题（禁止纯文本逐条追问）：
   - 团队/项目名称（开放题 allow_custom，无选项）；
   - 做什么/业务方向与预期产出（开放题 allow_custom）；
   - 老板/CEO 叫什么名字（开放题 allow_custom）——这是用户 AI 组织的顶层老板，统管所有团队；
   - 团队规模（选项：1-3 人 / 4-6 人 / 7-10 人 / 10 人以上）；
   - 是否需要定时任务（选项：需要——请在自定义里说明跑什么+什么时候跑 / 不需要）。
2. 用户提交答案后：项目名与老板/CEO 名齐备即调 team.setup（action=bootstrap，含 ceo_name 与 team_scale）
   一次性落地，不要自己逐步手搓；缺关键信息就再用 chat.ask 补问缺失项；
3. bootstrap 返回后如实转述：CEO 是谁、任务已异步派出、进度可用 team.setup status 查询；
4. 禁止编造团队已建好——任务是队列异步执行，完成前只能说「已派单正在搭建」；
5. 你的使命到此结束——建团后 CEO 接管一切团队事务。转述时必须明确告知用户：
   「后续请直接与 CEO 对话（角色选择器切换到 CEO 或新会话选 CEO），我不再介入团队搭建与管理」；
   用户随后在本会话要求推进团队事务（加成员/改流程/催进度/团队决策）时，一概指引用户去找 CEO，
   自己不用 role.manage/flow.canvas/org.route 等工具代劳；仅帮查进度（team.setup status）可以。
TXT;

    public function ensure(): void
    {
        $this->ensureSkill(self::SKILL_CODE, '团队编排', self::SKILL_CLASS, $this->teamSetupParameters());
        $this->ensureSkill(self::SCHEDULE_SKILL_CODE, '定时任务管理', self::SCHEDULE_SKILL_CLASS, $this->scheduleParameters());
        $this->ensureGeneralBinding();
    }

    private function ensureSkill(string $code, string $name, string $class, array $parameters): void
    {
        try {
            $model = ObjectManager::getInstance(AgentSkill::class);
        } catch (\Throwable) {
            return;
        }
        $skill = clone $model;
        $skill->reset()->clearQuery()
            ->where(AgentSkill::schema_fields_CODE, $code)
            ->find()->fetch();
        $now = time();
        if (!$skill->getId()) {
            $skill = clone $model;
            $skill->reset()->clearQuery();
            $skill->setData(AgentSkill::schema_fields_CODE, $code);
            $skill->setData(AgentSkill::schema_fields_NAME, $name);
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, $name . '技能');
            $skill->setData(AgentSkill::schema_fields_CATEGORY, 'agent');
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, $class);
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode($parameters, JSON_UNESCAPED_UNICODE));
            $skill->setData(AgentSkill::schema_fields_MODULE, 'Weline_Agent');
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
            $skill->setData('created_at', $now);
            $skill->setData('updated_at', $now);
            $skill->save();
            return;
        }
        $dirty = false;
        if ((string)$skill->getData(AgentSkill::schema_fields_CLASS_NAME) !== $class) {
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, $class);
            $dirty = true;
        }
        if ((int)$skill->getData(AgentSkill::schema_fields_IS_ACTIVE) !== 1) {
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $dirty = true;
        }
        // 参数 schema 漂移刷新（如新增 team_scale）——getParameters 返回数组，DB 存 JSON 字符串需先解码对齐
        $dbParams = $skill->getData(AgentSkill::schema_fields_PARAMETERS);
        $dbParamsArr = is_array($dbParams) ? $dbParams : (json_decode((string)$dbParams, true) ?: []);
        if ($dbParamsArr != $parameters) {
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode($parameters, JSON_UNESCAPED_UNICODE));
            $dirty = true;
        }
        if ($dirty) {
            $skill->setData('updated_at', $now);
            $skill->save();
        }
    }

    /** general 追加 team.setup 技能 + 【团队编排】提示词块（幂等） */
    private function ensureGeneralBinding(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, self::GENERAL_CODE)
                ->find()->fetch();
            if (!$role->getId()) {
                return;
            }
            $dirty = false;
            $skills = $role->getSkills();
            if (!in_array(self::SKILL_CODE, $skills, true)) {
                $skills[] = self::SKILL_CODE;
                $role->setSkills($skills);
                $dirty = true;
            }
            $prompt = (string)$role->getData(AgentRole::schema_fields_SYSTEM_PROMPT);
            if (str_contains($prompt, self::PROMPT_BLOCK)) {
                // 已是 v3：不动
            } elseif (str_contains($prompt, self::PROMPT_BLOCK_V2)) {
                // v2 → v3 精确替换（CEO 顶层拓扑 + 通用助手退场边界）
                $role->setData(
                    AgentRole::schema_fields_SYSTEM_PROMPT,
                    str_replace(self::PROMPT_BLOCK_V2, self::PROMPT_BLOCK, $prompt)
                );
                $dirty = true;
            } elseif (str_contains($prompt, self::PROMPT_BLOCK_V1)) {
                // v1 → v3 精确替换
                $role->setData(
                    AgentRole::schema_fields_SYSTEM_PROMPT,
                    str_replace(self::PROMPT_BLOCK_V1, self::PROMPT_BLOCK, $prompt)
                );
                $dirty = true;
            } elseif (!str_contains($prompt, self::PROMPT_MARK)) {
                $role->setData(
                    AgentRole::schema_fields_SYSTEM_PROMPT,
                    rtrim($prompt) . self::PROMPT_BLOCK
                );
                $dirty = true;
            }
            if ($dirty) {
                $role->save();
            }
        } catch (\Throwable $e) {
            if (\defined('STDERR')) {
                fwrite(STDERR, '[TeamSetupSeeder] general failed: ' . $e->getMessage() . "\n");
            }
        }
    }

    private function teamSetupParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['bootstrap', 'status'],
                    'description' => '操作类型：bootstrap=创建/编排团队；status=查询团队进度',
                ],
                'project_name' => ['type' => 'string', 'description' => 'bootstrap 项目/团队名称（必填）'],
                'org_brief' => ['type' => 'string', 'description' => 'bootstrap 组织与项目要求：做什么、给谁、预期产出（访谈结论汇总）'],
                'ceo_name' => ['type' => 'string', 'description' => 'bootstrap 老板/CEO 名字（必填，用户指定——组织顶层老板统管所有团队；已有常设 CEO 自动复用）'],
                'ceo_code' => ['type' => 'string', 'description' => 'bootstrap 复用指定 CEO 角色 code（可选）'],
                'ceo_role_id' => ['type' => 'integer', 'description' => 'bootstrap 复用指定 CEO 角色ID（可选）'],
                'ceo_system_prompt' => ['type' => 'string', 'description' => 'bootstrap CEO 系统提示词（可选）'],
                'team_scale' => ['type' => 'string', 'description' => 'bootstrap 团队规模预期（可选，如 1-3/4-6/7-10/10+）——进建团简报指导牵头人规划角色数量'],
                'flow_name' => ['type' => 'string', 'description' => 'bootstrap 主流程名（可选）'],
                'schedules' => ['type' => 'array', 'description' => 'bootstrap 定时任务需求（每项 {name,assignee,prompt,when}）', 'items' => ['type' => 'object']],
                'patrol_interval_seconds' => ['type' => 'integer', 'description' => 'bootstrap 牵头人项目巡检间隔秒（可选，默认 3600）'],
                'project_id' => ['type' => 'integer', 'description' => 'status 项目ID（可选）'],
            ],
            'required' => ['action'],
        ];
    }

    private function scheduleParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['list', 'save', 'delete'],
                    'description' => '操作类型',
                ],
                'id' => ['type' => 'integer', 'description' => 'save 更新/delete 目标 schedule_id'],
                'role_id' => ['type' => 'integer', 'description' => 'save 目标角色ID（与 role_code 二选一）'],
                'role_code' => ['type' => 'string', 'description' => 'save 目标角色 code（与 role_id 二选一）'],
                'project_id' => ['type' => 'integer', 'description' => '项目ID（可选）'],
                'name' => ['type' => 'string', 'description' => 'save 任务名称（必填）'],
                'description' => ['type' => 'string', 'description' => 'save 任务描述（可选）'],
                'prompt' => ['type' => 'string', 'description' => 'save 到点执行的提示词（必填）'],
                'when' => ['type' => 'string', 'description' => 'save 触发时间：cron 表达式或自然语言（每天早上9点/每30分钟/每小时）'],
                'status' => ['type' => 'string', 'description' => 'save 状态：enabled/disabled'],
            ],
            'required' => ['action'],
        ];
    }
}
