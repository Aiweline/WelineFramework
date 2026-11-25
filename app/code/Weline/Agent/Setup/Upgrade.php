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
    }
}
