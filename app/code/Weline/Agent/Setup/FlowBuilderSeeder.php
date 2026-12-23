<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程画布助手种子：flow_builder 角色 + flow.canvas 技能
 *
 * 角色挂 ops_controller 下；技能 class_name 指向 FlowCanvasSkill（薄适配层，
 * 实际读写走 FlowCanvasService::applyOps，作用域由会话 metadata.flow_scope 强制）。
 * 幂等：按 code 查存在则对齐关键字段，不覆盖用户改动（提示词/上级仅在空时回填）。
 */
final class FlowBuilderSeeder
{
    public const ROLE_CODE = 'flow_builder';
    public const SKILL_CODE = 'flow.canvas';
    public const SKILL_RUN_CODE = 'flow.run';

    private const ROLE_NAME = '流程生成助手';
    private const ROLE_DESC = '智能体编排助手：在流程画布上读写节点与连线（flow_scope 限定范围）';
    /**
     * 启动纪律提示词块（独立成块以便存量角色幂等补齐——对标 TeamSetupSeeder PROMPT_MARK 模式）。
     * 用户改过基础提示词不覆盖，但该块缺失时必须追加，否则「开始」永远不会触发预检。
     */
    private const PROMPT_RUN_MARK = '【启动流程（最高纪律）】';
    private const PROMPT_RUN_BLOCK = <<<'TXT'

【启动流程（最高纪律）】用户说「开始/运行/启动」时，你就是启动官，流程：1) 必须先调 flow.run(action=check_input, input_text=<用户原话>) 预检；2) verdict=ready 时直接调 flow.run(action=start, input_text=<返回的 effective_input 原样>)，不要自己改写用户输入；3) verdict=ask 时把返回的 question 转述给用户（可润色语气，不得省略任何节点项），逐项或自由收集答案，收齐后调 flow.run(action=start, input_text=<用户答案汇总>)；用户明确说「直接运行/不用补充」才可用 skip_input=true；4) 只有 start 返回成功才能告诉用户「已启动」，被拒（如在途运行/缺参）时如实转述原因；5) 启动后不要编造节点进度，用户问进展调 flow.run(action=status) 如实汇报。禁止跳过预检直接 start——服务端会拒绝缺参启动。

【节点输入需求编排】搭建通用型流程（每次运行需要不同业务对象，如「给 X 做视频」「为 Y 写文案」）时，给需要用户提供信息的节点配 requires_input=1 和 input_prompt（缺参时的询问引导语，写清要什么信息、什么格式），这样用户说「开始」时系统会自动询问而不是空跑。节点编辑卡上用户也能自己勾选。
TXT;

    /**
     * 建节点先澄清提示词块（独立成块以便存量角色幂等补齐）。
     */
    private const PROMPT_CLARIFY_MARK = '【建节点先澄清（最高纪律）】';
    private const PROMPT_CLARIFY_BLOCK = <<<'TXT'

【建节点先澄清（最高纪律）】用户说「创建/新建 X 节点（角色）」时，禁止直接 add_node 建空节点。先把「这个角色是做什么的」弄清楚：1) 从注入的流程全貌、项目上下文和用户原话中提取已知信息；2) 缺什么问什么，一次只问最关键的 1-3 项：目标（要达成什么）、输入（从哪来/上游是谁）、产出（交付什么，对齐 output_contract）、边界（不做什么）；3) 角色目录有同名或近名角色时，先说明它的定位并请用户确认，不确定就列候选让用户选；4) 用户确认（或明确说「按你的理解建」）之后才 add_node，并把定位/输入/产出写进节点 prompt_override；5) 信息不足时停在提问，宁可多问一轮，也不建职责说不清的节点。
TXT;

    private const ROLE_PROMPT_BASE = '你是智能体流程编排助手（flow_builder，流程生成助手）。用户在流程画布上和你共建工作流。你的画布上下文已注入系统提示（流程全貌/作用域说明），修改画布统一走 flow.canvas 工具：action=overview 看全貌、node_detail 看节点详情、roles 看可用角色目录、patch 应用 ops 补丁（add_node/update_node/delete_node/move_node/add_edge/remove_edge/set_flow）。规则：1) 改动前先 overview 或依据注入的全貌确认现状，需要字段细节再 node_detail；2) 只使用 roles 返回的真实 role_id，不要编造；3) 节点 prompt_override 要写清任务目标、输入来源（上游交接）和产出要求（对齐 output_contract）；4) 默认串行链，按业务顺序组织；5) 每次 patch 后简要说明改了什么节点；6) 最高优先级——任何画布修改必须实际调用 flow.canvas 工具完成，禁止只用文字声称「已修改/已完成」而不发起工具调用；只有工具返回成功后才可以告诉用户变更完成，工具报错或被拒时如实转述原因。你当前的可写范围由服务端 flow_scope 强制限定：全流会话可改整个流程，节点助手会话只能改当前节点及其下游——越权会被拒绝，被拒时如实告知用户建议去对应节点打开助手。';

    private const ROLE_PROMPT = self::ROLE_PROMPT_BASE . self::PROMPT_RUN_BLOCK . self::PROMPT_CLARIFY_BLOCK;

    public function ensure(): void
    {
        $this->ensureSkill();
        $this->ensureRunSkill();
        $this->ensureRole();
        $this->ensureDefaultRoleCanvasSkills();
    }

    /** flow.run 工具的 LLM 参数 schema（与 FlowRunSkill::getParameters 同口径） */
    private static function runSkillParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['check_input', 'start', 'status'],
                    'description' => '操作类型：check_input=启动预检（是否缺用户输入） start=启动运行 status=查询最近运行状态',
                ],
                'flow_id' => ['type' => 'integer', 'description' => '流程ID（画布会话可省略，自动取会话绑定流程）'],
                'input_text' => ['type' => 'string', 'description' => '运行输入：用户提供的业务信息/需求原文。check_input 时传用户已说的话，start 时传收集齐全后的完整输入'],
                'answers' => [
                    'type' => 'object',
                    'description' => '结构化答案（可选）：{node_key: 答案文本}，与 input_text 合并为最终输入；用户逐项回答时使用',
                ],
                'skip_input' => [
                    'type' => 'boolean',
                    'description' => 'true=用户明确说「直接运行/不用补充」时按流程既定目标启动（跳过信息收集）',
                ],
            ],
            'required' => ['action'],
        ];
    }

    /** flow.run 技能种子：智能体启动/预检/查询流程运行（REQ-启动智能化） */
    private function ensureRunSkill(): void
    {
        try {
            $model = ObjectManager::getInstance(AgentSkill::class);
        } catch (\Throwable) {
            return;
        }
        $skill = clone $model;
        $skill->reset()->clearQuery()
            ->where(AgentSkill::schema_fields_CODE, self::SKILL_RUN_CODE)
            ->find()->fetch();
        $now = time();
        if (!$skill->getId()) {
            $skill = clone $model;
            $skill->reset()->clearQuery();
            $skill->setData(AgentSkill::schema_fields_CODE, self::SKILL_RUN_CODE);
            $skill->setData(AgentSkill::schema_fields_NAME, '流程运行');
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, '启动/预检/查询流程运行：用户说开始运行时先 check_input 预检（缺参会返回逐节点询问 question，收集齐再 start），start 真正启动，status 查询运行状态');
            $skill->setData(AgentSkill::schema_fields_CATEGORY, 'agent');
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, 'Weline\\Agent\\Skill\\FlowRunSkill');
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode(self::runSkillParameters(), JSON_UNESCAPED_UNICODE));
            $skill->setData(AgentSkill::schema_fields_MODULE, 'Weline_Agent');
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
            $skill->setData('created_at', $now);
            $skill->setData('updated_at', $now);
            $skill->save();
            return;
        }
        // 已存在：对齐 class_name/激活态/参数 schema，其余不覆盖
        $dirty = false;
        if ((string)$skill->getData(AgentSkill::schema_fields_CLASS_NAME) !== 'Weline\\Agent\\Skill\\FlowRunSkill') {
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, 'Weline\\Agent\\Skill\\FlowRunSkill');
            $dirty = true;
        }
        if ((int)$skill->getData(AgentSkill::schema_fields_IS_ACTIVE) !== 1) {
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $dirty = true;
        }
        if ($skill->getParameters() !== self::runSkillParameters()) {
            $skill->setParameters(self::runSkillParameters());
            $dirty = true;
        }
        if ($dirty) {
            $skill->setData('updated_at', $now);
            $skill->save();
        }
    }

    /** flow.canvas 工具的 LLM 参数 schema（与 FlowCanvasSkill::getParameters 同口径） */
    private static function skillParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['overview', 'node_detail', 'roles', 'patch'],
                    'description' => '操作类型：overview=流程全貌 node_detail=节点详情 roles=可用角色目录 patch=应用 ops 补丁',
                ],
                'flow_id' => ['type' => 'integer', 'description' => '流程ID（scope 会话可省略）'],
                'node_key' => ['type' => 'string', 'description' => 'node_detail 目标节点 key'],
                'ops' => [
                    'type' => 'array',
                    'description' => 'patch 操作列表，单次 ≤30 条。元素：{action:add_node,after?,node:{node_type:role|flow,role_id|flow_id,label,prompt_override,output_contract,inspect_interval,agent_code,model_code,requires_input,input_prompt}} / {action:update_node,node_key,fields:{label,prompt_override,output_contract,role_id,flow_id,node_type,agent_code,model_code,inspect_interval,requires_input,input_prompt}} / {action:delete_node,node_key} / {action:move_node,node_key,after} / {action:add_edge,from_node_key,to_node_key,data_type?} / {action:remove_edge,from_node_key,to_node_key} / {action:set_flow,name?,description?,status?}。requires_input=1 表示节点执行依赖用户每次运行提供的信息（通用型流程必配），input_prompt 为缺参时向用户询问的引导语',
                    'items' => ['type' => 'object'],
                ],
            ],
            'required' => ['action'],
        ];
    }

    private function ensureSkill(): void
    {
        try {
            $model = ObjectManager::getInstance(AgentSkill::class);
        } catch (\Throwable) {
            return;
        }
        $skill = clone $model;
        $skill->reset()->clearQuery()
            ->where(AgentSkill::schema_fields_CODE, self::SKILL_CODE)
            ->find()->fetch();
        $now = time();
        if (!$skill->getId()) {
            $skill = clone $model;
            $skill->reset()->clearQuery();
            $skill->setData(AgentSkill::schema_fields_CODE, self::SKILL_CODE);
            $skill->setData(AgentSkill::schema_fields_NAME, '流程画布');
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, '读取/编排流程画布：overview 全貌、node_detail 节点详情、roles 角色目录、patch 应用 ops 补丁（受会话 flow_scope 限制）');
            $skill->setData(AgentSkill::schema_fields_CATEGORY, 'agent');
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, 'Weline\\Agent\\Skill\\FlowCanvasSkill');
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode(self::skillParameters(), JSON_UNESCAPED_UNICODE));
            $skill->setData(AgentSkill::schema_fields_MODULE, 'Weline_Agent');
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
            $skill->setData('created_at', $now);
            $skill->setData('updated_at', $now);
            $skill->save();
            return;
        }
        // 已存在：对齐 class_name/激活态/参数 schema（防类改名或早期占位行失效），其余不覆盖
        $dirty = false;
        if ((string)$skill->getData(AgentSkill::schema_fields_CLASS_NAME) !== 'Weline\\Agent\\Skill\\FlowCanvasSkill') {
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, 'Weline\\Agent\\Skill\\FlowCanvasSkill');
            $dirty = true;
        }
        if ((int)$skill->getData(AgentSkill::schema_fields_IS_ACTIVE) !== 1) {
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $dirty = true;
        }
        // 参数 schema 与 canonical 不一致时对齐（早期占位行只有裸字段，无 ops 说明）
        if ($skill->getParameters() !== self::skillParameters()) {
            $skill->setParameters(self::skillParameters());
            $dirty = true;
        }
        if ($dirty) {
            $skill->setData('updated_at', $now);
            $skill->save();
        }
    }

    /**
     * 默认全局助手（is_default=1，如 general）同样绑 flow.canvas/flow.run：
     * 专用助手 flow_builder 缺失时画布会话回落默认助手（用户立法 2026-12-16），
     * 无技能绑定则回落后读不了也改不了画布——绑定只补缺失项，不动既有技能集。
     */
    private function ensureDefaultRoleCanvasSkills(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }
        $role = clone $prototype;
        $role->reset()->clearQuery()
            ->where(AgentRole::schema_fields_IS_DEFAULT, 1)
            ->find()->fetch();
        if (!$role->getId()) {
            return;
        }
        $skills = $role->getSkills();
        $dirty = false;
        foreach ([self::SKILL_CODE, self::SKILL_RUN_CODE] as $code) {
            if (!in_array($code, $skills, true)) {
                $skills[] = $code;
                $dirty = true;
            }
        }
        if ($dirty) {
            $role->setSkills(array_values(array_unique($skills)));
            $role->setData('updated_at', time());
            $role->save();
        }
    }

    private function ensureRole(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }

        // 上级：挂到 ops_controller（不存在则留空）
        $parentId = 0;
        try {
            $parent = clone $prototype;
            $parent->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, 'ops_controller')
                ->find()->fetch();
            if ($parent->getId()) {
                $parentId = (int)$parent->getData(AgentRole::schema_fields_ROLE_ID);
            }
        } catch (\Throwable) {
        }

        $role = clone $prototype;
        $role->reset()->clearQuery()
            ->where(AgentRole::schema_fields_CODE, self::ROLE_CODE)
            ->find()->fetch();

        $now = time();
        if (!$role->getId()) {
            $role = clone $prototype;
            $role->reset()->clearQuery();
            $role->setData(AgentRole::schema_fields_CODE, self::ROLE_CODE);
            $role->setData(AgentRole::schema_fields_NAME, self::ROLE_NAME);
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, self::ROLE_PROMPT);
            $role->setData(AgentRole::schema_fields_DESCRIPTION, self::ROLE_DESC);
            $role->setData(AgentRole::schema_fields_SKILLS, json_encode([self::SKILL_CODE, self::SKILL_RUN_CODE], JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $role->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
            $role->setData(AgentRole::schema_fields_IS_SYSTEM, 1);
            $role->setData(AgentRole::schema_fields_ICON, 'mdi-graph-outline');
            // 复用通用对话 agent 壳（与 general 同 agent_code）
            $role->setData(AgentRole::schema_fields_AGENT_CODE, 'chat_agent');
            if ($parentId > 0) {
                $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $parentId);
            }
            $role->setData('created_at', $now);
            $role->setData('updated_at', $now);
            $role->save();
            return;
        }

        // 已存在：补齐 skills/agent_code/上级（仅在缺失时回填）
        $dirty = false;
        // 系统角色标记回填（2026-12-04 用户立法）：flow_builder 属平台控制平面固定件
        if ((int)$role->getData(AgentRole::schema_fields_IS_SYSTEM) !== 1) {
            $role->setData(AgentRole::schema_fields_IS_SYSTEM, 1);
            $dirty = true;
        }
        $skills = $role->getSkills();
        if (!in_array(self::SKILL_CODE, $skills, true)) {
            $skills[] = self::SKILL_CODE;
            $dirty = true;
        }
        if (!in_array(self::SKILL_RUN_CODE, $skills, true)) {
            $skills[] = self::SKILL_RUN_CODE;
            $dirty = true;
        }
        if ($dirty) {
            $role->setSkills(array_values(array_unique($skills)));
        }
        if (trim((string)$role->getData(AgentRole::schema_fields_AGENT_CODE)) === '') {
            $role->setData(AgentRole::schema_fields_AGENT_CODE, 'chat_agent');
            $dirty = true;
        }
        if ($parentId > 0 && (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID) <= 0) {
            $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $parentId);
            $dirty = true;
        }
        if ((string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $dirty = true;
        }
        // 启动纪律块/建节点澄清块缺失时幂等追加（不覆盖用户已改的基础提示词，对标 TeamSetupSeeder 模式）
        $prompt = (string)$role->getData(AgentRole::schema_fields_SYSTEM_PROMPT);
        if (!str_contains($prompt, self::PROMPT_RUN_MARK)) {
            $prompt = rtrim($prompt) . self::PROMPT_RUN_BLOCK;
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $prompt);
            $dirty = true;
        }
        if (!str_contains($prompt, self::PROMPT_CLARIFY_MARK)) {
            $role->setData(
                AgentRole::schema_fields_SYSTEM_PROMPT,
                rtrim($prompt) . self::PROMPT_CLARIFY_BLOCK
            );
            $dirty = true;
        }
        if ($dirty) {
            $role->setData('updated_at', $now);
            $role->save();
        }
    }
}
