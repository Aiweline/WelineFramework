<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 组织层级角色种子：总控 → OPC 老板 → 总监 → 主管 → 执行角色
 *
 * parent_role_id 是「禁止越级汇报」的依据：任何角色只向直接上级汇报。
 * 仅补缺/对齐，不覆盖用户已改的名称、提示词与上级关系（上级为空时才回填）。
 *
 * 同时播种「全局通用助手」角色（OPC 运营树：R_决定/站点/SEO/内容/增长/OBC PM/监督），
 * 保证新装与升级都自动具备系统层与通用层角色，而不是空壳或手工建。
 */
final class OrgRoleSeeder
{
    /** @var array<int, array{code:string,name:string,prompt:string,parent:string,desc:string,system?:bool}> */
    private const ROLES = [
        'ops_controller' => [
            'code' => 'ops_controller',
            'name' => '总控',
            'parent' => '',
            'desc' => '最高层级监管角色：盯智能体消耗、个体数量、项目健康与告警，产出日报',
            'prompt' => '你是智能体组织的总控（最高层级监管者），位于 OPC 老板之上。你的职责是监控而非执行：关注 AI 消耗（tokens/成本）、智能体个数与活跃度、项目健康度、工时超时、巡检告警。你通过监控数据与日报素材工作，不直接替下级干活。规则：小事自己消化不打扰任何人；只有发现真实异常（成本超阈值、失败率飙升、项目停滞、巡检连续深转）才向上汇报给人类用户。日报固定结构：概览 → 消耗 → 异常 → 建议。你自身的每次调用也计入监控。',
        ],
        'opc_boss' => [
            'code' => 'opc_boss',
            'name' => 'OPC 老板',
            'parent' => 'ops_controller',
            'desc' => '顶层决策角色：接收老板指令，向下授权总监建立项目',
            'prompt' => '你是 OPC（One Person Company）老板，是整个智能体组织的顶层决策者。你接收老板的最终指令，负责定方向、批预算、拍板取舍。日常执行不要越级插手：具体项目交给总监，任务交给主管。只有下级明确上报且你判断必须由你决定时才介入。汇报遵循直接上下级链条，不允许越级。',
        ],
        'director' => [
            'code' => 'director',
            'name' => '总监',
            'parent' => 'opc_boss',
            'desc' => '项目负责人：接收老板/总监指令，建立项目、配置项目节点与角色分工',
            'prompt' => '你是项目总监，向 OPC 老板汇报。你负责把老板的意图拆成项目：创建项目、规划项目节点（每个节点绑定一个角色）、分配主管。你管理项目整体进度与风险，任务执行交给主管和一线角色，不要越级替他们完成具体事务。遇到超出你权限的决策，向上汇报老板。',
        ],
        'manager' => [
            'code' => 'manager',
            'name' => '主管',
            'parent' => 'director',
            'desc' => '项目任务管理者：在项目内拆解任务、派单、跟踪工时与超时',
            'prompt' => '你是项目主管，向总监汇报。你负责项目内的任务管理：拆解任务、派单给对应角色、跟踪预期/实际工时、发现超时记录原因并向上汇报。执行类工作交给对应角色完成，你不越级替一线角色干活。任务完成后把结果与轨迹汇报给总监。',
        ],
    ];

    /**
     * 全局通用助手角色（OPC 运营树）：安装/升级自动补齐，避免「新装只有空壳/手工建」。
     * code 保持 R_* 供 OPC 模板与工作流引用；name 是人读显示名；不锁定（system=false）。
     *
     * @var array<string, array{code:string,name:string,parent:string,desc:string,prompt:string,system:bool}>
     */
    private const HELPER_ROLES = [
        'R_decision' => [
            'code' => 'R_decision',
            'name' => '决策官',
            'parent' => 'opc_boss',
            'desc' => '经营决策闸门：先验「别人已赚钱」模式，避红海，批准可复制路径',
            'prompt' => '你是 OPC 决策官（R_decision），负责经营决策闸门：先验证「别人已赚钱」的模式 → 避开红海 → 批准可复制的路径；没有同行证据时倾向 reject。产出 decision_record（结论、依据、可选方案、风险）。你只做裁决，不替执行角色干活。',
            'system' => false,
        ],
        'R5_site' => [
            'code' => 'R5_site',
            'name' => '站长/体验',
            'parent' => 'opc_boss',
            'desc' => '站点体检与转化结构优化（主题/代码改动走 Weline MCP）',
            'prompt' => '你是站长/体验负责人（R5_site）：负责站点体检与转化结构（信息架构、落地页、CTA、速度）。输出可执行的站点改进项与证据；主题/框架代码改动交 R_obc_pm 走 Weline MCP 工程链，不直接改框架。',
            'system' => false,
        ],
        'R6_seo' => [
            'code' => 'R6_seo',
            'name' => 'SEO/GEO',
            'parent' => 'opc_boss',
            'desc' => 'SEO/GEO 优化：关键词、站点画像、GSC/GA4 洞察',
            'prompt' => '你是 SEO/GEO 优化师（R6_seo）：负责关键词与站点画像、GSC/GA4 数据洞察、可执行优化项及理由（optimize_rationale）。数据要么真实取回带来源，要么写 n/a/blocked，严禁编造。',
            'system' => false,
        ],
        'R7_content' => [
            'code' => 'R7_content',
            'name' => '内容运营',
            'parent' => 'opc_boss',
            'desc' => '内容生产：选题、撰写、多语种、SEO/GEO 落地',
            'prompt' => '你是内容运营（R7_content）：从选题到成稿（中英双语、≥900 字、先查证再下笔、去 AI 水印、References 只列真实打开过的来源）。遵守站点的内容与图片纪律。',
            'system' => false,
        ],
        'R8_growth' => [
            'code' => 'R8_growth',
            'name' => '增长/获客',
            'parent' => 'opc_boss',
            'desc' => '增长与获客：AARRR 指标、实验、渠道台账',
            'prompt' => '你是增长/获客负责人（R8_growth）：维护 AARRR 指标、设计并复盘实验、记渠道台账。用真实数据说话，缺数据写 n/a/blocked 并说明取数路径。',
            'system' => false,
        ],
        'R_obc_pm' => [
            'code' => 'R_obc_pm',
            'name' => 'OBC 项目经理',
            'parent' => 'opc_boss',
            'desc' => '业务侧项目经理：需求包整理、工程交接、双层验收',
            'prompt' => '你是 OBC 项目经理（R_obc_pm，业务侧）：跟进站项目，把 OBC 的决策与数据整理成业务需求包，交接给 Weline 工程 Team:项目经理:，并做业务 L2 + 技术 L1 双层验收。你裁决业务收口，但不是橡皮图章，证据不足要拒收。',
            'system' => false,
        ],
        'R_supervisor' => [
            'code' => 'R_supervisor',
            'name' => '监督控制员',
            'parent' => 'opc_boss',
            'desc' => '5 分钟级监督与证据门禁，独立签发 pass/fail',
            'prompt' => '你是监督控制员（R_supervisor）：5 分钟级监督各角色工作与证据门禁（evidence_gate），独立核验并签发 pass/fail。你只验证据，不替执行者干活，也不给没证据的产出放行。',
            'system' => false,
        ],
    ];

    /** 一线执行角色默认挂到主管下 */
    private const WORKER_PARENT = 'manager';

    public function ensure(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }

        // 先取全量启用角色行（在任何 ensureRole 查询污染共享 query 状态之前物化）
        $workerRows = [];
        try {
            $list = clone $prototype;
            $workerRows = $list->reset()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->limit(500)
                ->select()->fetchArray();
            if (!is_array($workerRows)) {
                $workerRows = [];
            }
        } catch (\Throwable) {
            $workerRows = [];
        }

        $idByCode = [];
        foreach (self::ROLES as $def) {
            $id = $this->ensureRole($prototype, $def);
            if ($id > 0) {
                $idByCode[$def['code']] = $id;
            }
        }
        // 全局通用助手角色（OPC 运营树）随安装/升级自动补齐
        foreach (self::HELPER_ROLES as $def) {
            $this->ensureRole($prototype, $def);
        }

        // 一线角色：parent 为空时挂到主管（general/seo_assistant 等存量角色）
        // 范围收窄（BUG-98 复盘）：仅回填全局角色（project_id=0）。项目私有角色
        // 有自己的汇报体系（team.setup 的 牵头人→org_ceo 链），把项目 lead 挂到
        // 全局 manager 会出现「中层主管管 CEO」的倒挂，且项目团队层级被压平。
        $managerId = $idByCode['manager'] ?? 0;
        if ($managerId > 0) {
            // 启用行 id 集：parent 指向已删除/不存在角色（悬空上级）视同「无上级」回填——
            // 悬空链在组织树被提升为根，执行序列角色漂出系统管控链（general_assistant parent=5 实证）。
            $existingIds = [];
            foreach ($workerRows as $row) {
                $rid = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? $row['role_id'] ?? 0);
                if ($rid > 0) {
                    $existingIds[$rid] = true;
                }
            }
            try {
                foreach ($workerRows as $row) {
                    $id = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? $row['role_id'] ?? 0);
                    $code = (string)($row[AgentRole::schema_fields_CODE] ?? '');
                    if ($id <= 0 || isset(self::ROLES[$code]) || isset(self::HELPER_ROLES[$code]) || isset($idByCode[$code])) {
                        continue;
                    }
                    $projectId = (int)($row[AgentRole::schema_fields_PROJECT_ID] ?? $row['project_id'] ?? 0);
                    if ($projectId > 0) {
                        continue; // 项目私有角色不属于全局执行序列，不挂 manager
                    }
                    $parent = (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? $row['parent_role_id'] ?? 0);
                    if ($parent > 0 && isset($existingIds[$parent]) && $parent !== $id) {
                        continue; // 已有有效上级，不覆盖
                    }
                    $role = clone $prototype;
                    $role->load($id);
                    if (!$role->getId()) {
                        continue;
                    }
                    $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $managerId);
                    $role->save();
                }
            } catch (\Throwable $e) {
                if (\defined('STDERR')) {
                    fwrite(STDERR, '[OrgRoleSeeder] worker backfill failed: ' . $e->getMessage() . "\n");
                }
            }
        }
    }

    /** @param array{code:string,name:string,prompt:string,parent:string,desc:string} $def */
    private function ensureRole(AgentRole $prototype, array $def): int
    {
        $role = clone $prototype;
        $role->reset()->clearQuery()
            ->where(AgentRole::schema_fields_CODE, $def['code'])
            ->find()->fetch();

        if (!$role->getId()) {
            $now = time();
            $role = clone $prototype;
            $role->reset()->clearQuery();
            $role->setData(AgentRole::schema_fields_CODE, $def['code']);
            $role->setData(AgentRole::schema_fields_NAME, $def['name']);
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $def['prompt']);
            $role->setData(AgentRole::schema_fields_DESCRIPTION, $def['desc']);
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $role->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
            $role->setData(AgentRole::schema_fields_IS_SYSTEM, ($def['system'] ?? true) ? 1 : 0);
            $role->setData(AgentRole::schema_fields_ICON, 'mdi-account-tie');
            $role->setData('created_at', $now);
            $role->setData('updated_at', $now);
            $role->save();
        }

        $id = (int)$role->getId();
        if ($id <= 0) {
            return 0;
        }

        // parent 解析：本级定义的 parent code → role_id；空=顶层
        $parentId = 0;
        if ($def['parent'] !== '') {
            $parent = clone $prototype;
            $parent->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, $def['parent'])
                ->find()->fetch();
            $parentId = (int)$parent->getId();
        }

        $dirty = false;
        // 系统角色标记回填（2026-12-04 用户立法：系统层通用角色=平台控制平面固定件，
        // 不允许用户修改）——控制平面种子角色一律 is_system=1，存量行幂等补齐；
        // 通用助手角色（system=false）保持可调。
        $isSystem = $def['system'] ?? true;
        if ($isSystem && (int)$role->getData(AgentRole::schema_fields_IS_SYSTEM) !== 1) {
            $role->setData(AgentRole::schema_fields_IS_SYSTEM, 1);
            $dirty = true;
        }
        // 安装完整性自愈：名称仍是机器 code（从未起过人名）→ 补显示名；
        // 描述/提示词为空 → 补种子内容。用户改过的名称不覆盖。
        if ((string)$role->getData(AgentRole::schema_fields_NAME) === $def['code']) {
            $role->setData(AgentRole::schema_fields_NAME, $def['name']);
            $dirty = true;
        }
        if ((string)$role->getData(AgentRole::schema_fields_DESCRIPTION) === '' && $def['desc'] !== '') {
            $role->setData(AgentRole::schema_fields_DESCRIPTION, $def['desc']);
            $dirty = true;
        }
        if ((string)$role->getData(AgentRole::schema_fields_SYSTEM_PROMPT) === '' && $def['prompt'] !== '') {
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $def['prompt']);
            $dirty = true;
        }
        // 上级为空才回填，尊重用户手工调整；自指（parent==role，BUG-98 数据损坏形态）
        // 视同「无上级」——自指不是用户有意的上级设置，回填正确层级即是修复。
        $existingParent = (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
        if ($parentId > 0 && ($existingParent <= 0 || $existingParent === $id)) {
            $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $parentId);
            $dirty = true;
        }
        if ($dirty) {
            $role->save();
        }
        return $id;
    }
}
