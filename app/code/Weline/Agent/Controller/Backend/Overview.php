<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Agent\Service\AgentMonitorService;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体统计概览
 *
 * 后台只做统计与台账：团队、角色、项目、流程等用户级配置在前台管理。
 */
#[Acl('Weline_Agent::overview', '智能体概览', '智能体运行统计概览', '')]
class Overview extends BackendController
{
    #[Acl('Weline_Agent::overview_index', '概览页', '', '查看智能体统计概览')]
    public function getIndex()
    {
        $monitor = ObjectManager::getInstance(AgentMonitorService::class);
        $days = max(1, min(365, (int)$this->request->getParam('days', 30)));

        $this->assign('overview', $monitor->overview());
        $this->assign('by_project', $monitor->byProject($days));
        $this->assign('by_role', $monitor->byRole($days));
        $this->assign('by_model', $monitor->byModel($days));
        $this->assign('days', $days);

        return $this->fetch();
    }
}
