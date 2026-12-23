<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Service\WorkModeService;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Setup\Data\Context;
use Weline\Framework\Setup\Data\Setup;
use Weline\Framework\Setup\UpgradeInterface;

/**
 * Weline_Agent 升级：Bot → Agent 数据迁移。
 */
class Upgrade implements UpgradeInterface
{
    public const VERSION = '1.1.0';
    public const GENERAL_ROLE_VERSION = '1.2.0';
    public const PLUGIN_VERSION = '1.3.0';
    public const ORG_VERSION = '1.4.0';
    public const MONITOR_VERSION = '1.6.0';
    public const CHATUX_VERSION = '1.7.0';
    public const PARITY_VERSION = '1.9.0';
    public const FLOWBUILDER_VERSION = '2.0.0';
    public const ORG_ROUTE_VERSION = '2.1.0';
    public const ROLE_MANAGE_VERSION = '2.2.0';
    public const TODO_VERSION = '2.3.0';
    public const ORCHESTRATOR_VERSION = '2.4.0';
    public const CHAT_ASK_VERSION = '2.5.0';
    public const LIFECYCLE_VERSION = '2.6.0';
    public const MATERIAL_LEARNING_VERSION = '2.7.0';
    public const FLOW_RUN_VERSION = '2.8.0';
    public const NODE_ERROR_VERSION = '2.9.0';
    public const HIERARCHY_REPAIR_VERSION = '2.10.0';
    public const USAGE_REAL_VERSION = '2.11.0';
    public const FILESYSTEM_OPS_VERSION = '2.12.0';
    public const ORG_ROUTE_HEAL_VERSION = '2.13.0';
    public const PERMISSION_BASELINE_VERSION = '2.14.0';
    public const FCDC_MOTOR_VERSION = '2.15.0';
    public const SYSTEM_ROLE_LOCK_VERSION = '2.16.0';
    public const FLOW_RESILIENCE_VERSION = '2.17.0';
    public const FLOW_TEMPLATE_VERSION = '2.19.0';
    public const DETACHED_TURN_VERSION = '2.20.0';
    public const GLOBAL_ROLE_SEED_VERSION = '2.21.0';

    public function setup(Setup $setup, Context $context): void
    {
        $from = (string) $context->getFromSetupVersion();

        if ($from === '' || \version_compare($from, self::VERSION, '<')) {
            (new BotToAgentMigrator())->migrate($setup);
        }

        if ($from === '' || \version_compare($from, self::GENERAL_ROLE_VERSION, '<')) {
            (new GeneralRoleSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::PLUGIN_VERSION, '<')) {
            (new PluginSeeder())->seed();
        }

        if ($from === '' || \version_compare($from, self::ORG_VERSION, '<')) {
            (new OrgRoleSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::MONITOR_VERSION, '<')) {
            // OrgRoleSeeder 幂等：补 ops_controller 总控角色与层级；MonitorSeeder 播总控日报调度
            (new OrgRoleSeeder())->ensure();
            (new MonitorSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::CHATUX_VERSION, '<')) {
            // P-OPS 对齐：内置工作模式（专家科学模式/轻量研究闭环）幂等补种
            ObjectManager::getInstance(WorkModeService::class)->ensureBuiltins();
        }

        if ($from === '' || \version_compare($from, self::PARITY_VERSION, '<')) {
            // 1.9.0：OPS↔框架差异功能——ego 浏览器技能等内置技能幂等补种
            (new PluginSeeder())->seed();
        }

        if ($from === '' || \version_compare($from, self::FLOWBUILDER_VERSION, '<')) {
            // 2.0.0：流程生成助手——flow_builder 角色 + flow.canvas 技能幂等补种
            (new FlowBuilderSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::ORG_ROUTE_VERSION, '<')) {
            // 2.1.0：组织路由——org.route 技能 + 全启用角色绑定（各司其职/层级协作/交付物）
            (new OrgRouteSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::ROLE_MANAGE_VERSION, '<')) {
            // 2.2.0：角色双轨归属（project_id）+ role.manage 技能授给 flow_builder
            (new RoleManageSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::TODO_VERSION, '<')) {
            // 2.3.0：任务清单（OPS todo 对齐）——todo.write/todo.read 技能 + 全启用角色绑定
            (new TodoSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::ORCHESTRATOR_VERSION, '<')) {
            // 2.4.0：团队编排器——team.setup/schedule.manage 技能 + general 绑定与访谈指引；
            // role 级巡检（PatrolService::syncRolePatrols）与 REPORT 汇报路由为运行时机制，无需播种
            (new TeamSetupSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::CHAT_ASK_VERSION, '<')) {
            // 2.5.0：聊天选择问题——chat.ask 技能 + 全启用角色绑定；
            // TeamSetupSeeder 重跑以刷新访谈提示词块 v2（chat.ask 选项卡访谈）
            (new ChatAskSeeder())->ensure();
            (new TeamSetupSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::LIFECYCLE_VERSION, '<')) {
            // 2.6.0：会话/流程资产生命周期——deliverable origin 三列由 schema diff 自动同步，
            // agent_session_gc cron 由 cron:task:collect 自动登记，无播种需求
        }

        if ($from === '' || \version_compare($from, self::FLOW_RUN_VERSION, '<')) {
            // 2.8.0：启动智能化——flow.run 技能（check_input/start/status）+
            // flow_builder 启动纪律提示词块幂等补齐（FlowBuilderSeeder 幂等重跑安全）
            (new FlowBuilderSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::NODE_ERROR_VERSION, '<')) {
            // 2.9.0：异常可视化——node_run 的 error/retry_count 两列由 schema diff 自动同步，无播种需求
        }

        if ($from === '' || \version_compare($from, self::HIERARCHY_REPAIR_VERSION, '<')) {
            // 2.10.0：BUG-98 自指父角色环修复——OrgRoleSeeder 重跑（自指视同无上级回填
            // 正确层级：manager→director→opc_boss→ops_controller 种子链自动恢复）
            (new OrgRoleSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::USAGE_REAL_VERSION, '<')) {
            // 2.11.0：BUG-145 用量记账真实化——usage_record 的 cached_tokens/usage_source
            // 两列由 schema diff 自动同步，无播种需求
        }

        if ($from === '' || \version_compare($from, self::FILESYSTEM_OPS_VERSION, '<')) {
            // 2.12.0：BUG-150 filesystem.list/exists/delete 注册补齐——执行层一直
            // 支持但注册表从未播种，模型语义推导调用撞 Skill not found（7 天 6 例）
            (new FilesystemOpsSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::PERMISSION_BASELINE_VERSION, '<')) {
            // 2.14.0：权限基线换血（@workspace 符号授权立法）——GeneralRoleSeeder 重跑：
            // 新建分支补 permissions；healing 只修「空权限」或「与旧种子 /app/*、/var/*
            // 精确同构」的 general（零人工意志的债务），用户手工改过的跳过防覆盖资损。
            // 存量项目角色不批量迁移——capability_blocked 修复清单现场指引修（闭环设计）。
            // agent_tool_approval 的 kind/missing_grants 两列由 schema diff 自动同步。
            (new GeneralRoleSeeder())->ensure();
        }

        // org.route DB 快照 schema 自愈——BUG-191：技能类 schema 是事实源且持续演化，
        // 但 2.1.0 一次性门后 ensure() 从未重跑，DB 展示快照冻结；
        // schema 自愈幂等（仅差异时写一行）故无条件跑，角色绑定保持一次性门（尊重用户手动摘除）。
        (new OrgRouteSeeder())->ensureSkill();

        // BUG-223（2026-12-01 R113）：filesystem 技能旗标自愈无条件跑——
        // write 审批闸拆除的矫正块若留在 2.12.0 一次性门内，在已越过该门的
        // 安装上永不执行。ensure() 全程幂等（技能行差异写/角色绑定追加去重），
        // 与 OrgRouteSeeder::ensureSkill 同构。
        (new FilesystemOpsSeeder())->ensure();

        // BUG-339（2026-12-03 R212）：web.search 技能自愈无条件跑——
        // 技能面无搜索通道迫使研究型任务 http.request 裸抓搜索引擎超时连烧
        // （sess2700 三连 cURL 28 实证）。ensure() 全程幂等同上构。
        (new WebSearchSeeder())->ensure();

        if ($from === '' || \version_compare($from, self::FCDC_MOTOR_VERSION, '<')) {
            // 2.15.0：FCDC Motor（风驰电掣）摩托车外贸站自动运营项目——
            // 项目行+7 角色+12 节点流程+30 分钟 tick 调度。ensure 全程幂等
            // （存在即不覆盖），但一次性门语义与既有种子保持一致。
            (new FcdcMotorProjectSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::SYSTEM_ROLE_LOCK_VERSION, '<')) {
            // 2.16.0：系统角色锁定（用户立法 2026-12-04）——系统层通用角色是提供给
            // 用户控制系统的平台固定件，is_system=1 后管理面/API/智能体技能一律拒写。
            // is_system 列由 schema diff 自动同步；种子重跑幂等落标 + 悬空上级回填。
            (new OrgRoleSeeder())->ensure();
            (new GeneralRoleSeeder())->ensure();
            (new FlowBuilderSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::FLOW_RESILIENCE_VERSION, '<')) {
            // 2.17.0：流程韧性（2026-12-05）——inspect_interval 语义迁移：
            // 旧默认 0 实为「从未配置」而非用户意志，新三态语义下 0=显式不巡检。
            // 一次性把存量 graph_json 里 inspect_interval:0 删键（→自动巡检节奏），
            // 用户事后显式设 0 仍可关闭。同时 AgentFlowNodeRun.continue_count 列
            // 由 schema diff 自动同步，无需播种。
            (new FlowResilienceMigrator())->migrate();
        }

        if ($from === '' || \version_compare($from, self::FLOW_TEMPLATE_VERSION, '<')) {
            // 2.18.0：流程模板继承——OPC flow-templates 导入为系统模板
            // 2.19.0：种子改用零依赖 YAML 解析器忠实导入（修根路径 + 参数/角色/applies_when 结构），
            //         并对存量 system 模板按源内容 hash 刷新（OPC 模板改版后自动跟上）。
            (new FlowTemplateSeeder())->ensure();
        }

        if ($from === '' || \version_compare($from, self::DETACHED_TURN_VERSION, '<')) {
            // 2.20.0：脱壳回合队列表兜底——#[Table] 声明驱动不自动建时按声明补建（幂等）
            $this->ensureDetachedTurnTable();
        }

        if ($from === '' || \version_compare($from, self::GLOBAL_ROLE_SEED_VERSION, '<')) {
            // 2.21.0：系统层 + 全局通用助手角色安装完整性（2026-12-23 用户指定）——
            // OrgRoleSeeder 幂等补齐 总控→OPC 老板→总监→主管 链与 R_* 通用角色
            // （显示名/描述/提示词，空壳自愈）；FlowBuilderSeeder 补齐流程生成助手。
            (new OrgRoleSeeder())->ensure();
            (new FlowBuilderSeeder())->ensure();
        }
    }

    /**
     * weline_agent_detached_turn 表兜底（Model 声明驱动不自动建时补建）。
     */
    private function ensureDetachedTurnTable(): void
    {
        /** @var \Weline\Agent\Model\AgentDetachedTurn $turn */
        $turn = ObjectManager::getInstance(\Weline\Agent\Model\AgentDetachedTurn::class);
        $connection = \Weline\Framework\Database\ConnectionFactory::getInstance();
        $dbSetup = (new \Weline\Framework\Setup\Db\Setup())->setConnection($connection);
        if ($dbSetup->tableExist($turn->getTable())) {
            return;
        }

        $modelSetup = ObjectManager::make(\Weline\Framework\Setup\Db\ModelSetup::class);
        $modelSetup->putModel($turn);
        $dbSetup->createTable($turn->getTable(), '脱壳回合队列表')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_TURN_ROW_ID, 'int', null, 'auto_increment primary key', '行ID')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_TURN_ID, 'varchar', 64, "NOT NULL DEFAULT ''", '回合标识')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_SESSION_ID, 'int', null, 'NOT NULL DEFAULT 0', '会话ID')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_CHANNEL, 'varchar', 32, "NOT NULL DEFAULT ''", '认领通道')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_STATUS, 'varchar', 16, "NOT NULL DEFAULT 'pending'", '状态')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_CONTEXT_JSON, 'text', null, 'NULL', 'worker 上下文')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_META_JSON, 'mediumtext', null, 'NULL', '业务元数据')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_CLAIMED_AT, 'int', null, 'NOT NULL DEFAULT 0', '认领时间')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_FINISHED_AT, 'int', null, 'NOT NULL DEFAULT 0', '完成时间')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_CREATED_AT, 'int', null, 'NOT NULL DEFAULT 0', '创建时间')
            ->addColumn(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_UPDATED_AT, 'int', null, 'NOT NULL DEFAULT 0', '更新时间')
            ->addIndex('INDEX', 'idx_detached_turn_channel', [\Weline\Agent\Model\AgentDetachedTurn::schema_fields_CHANNEL, \Weline\Agent\Model\AgentDetachedTurn::schema_fields_STATUS], '通道认领')
            ->addIndex('INDEX', 'idx_detached_turn_session', \Weline\Agent\Model\AgentDetachedTurn::schema_fields_SESSION_ID, '会话')
            ->create(false);
    }
}
