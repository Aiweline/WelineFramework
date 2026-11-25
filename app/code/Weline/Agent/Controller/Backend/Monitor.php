<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Agent\Service\AgentMonitorService;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体运行监控页：总览 / 项目 / 角色 / 模型 / 时间序列 / 调用轨迹
 */
#[Acl('Weline_Agent::monitor', '运行监控', '查看智能体消耗与调用监控', '')]
class Monitor extends BackendController
{
    #[Acl('Weline_Agent::monitor_index', '监控首页', '', '查看运行监控')]
    public function getIndex()
    {
        $service = ObjectManager::getInstance(AgentMonitorService::class);
        $days = max(1, min(365, (int)$this->request->getParam('days', 30)));

        $this->assign('overview', $service->overview());
        $this->assign('by_project', $service->byProject($days));
        $this->assign('by_role', $service->byRole($days));
        $this->assign('by_model', $service->byModel($days));
        $this->assign('timeseries', $service->timeseries($days));
        $this->assign('traces', $service->traces([], 50));
        $this->assign('days', $days);

        return $this->fetch();
    }
}
