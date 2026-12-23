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
#[Acl('Weline_Agent::monitor', '运行监控', '查看智能体消耗与调用监控', '', parent_source: 'Weline_Agent::agent')]
class Monitor extends BackendController
{
    #[Acl('Weline_Agent::monitor_index', '监控首页', '', '查看运行监控')]
    public function getIndex()
    {
        $service = ObjectManager::getInstance(AgentMonitorService::class);
        $days = max(1, min(365, (int)$this->request->getParam('days', 30)));

        // BUG-282：traces 钻取链接通——过滤参数透传服务层（SQL 下沉），
        // 项目/角色可选集供筛选控件渲染。
        $traceFilters = [
            'project_id' => max(0, (int)$this->request->getParam('project_id', 0)),
            'role_id' => max(0, (int)$this->request->getParam('role_id', 0)),
            'kind' => trim((string)$this->request->getParam('kind', '')),
        ];

        $this->assign('overview', $service->overview());
        $this->assign('by_project', $service->byProject($days));
        $this->assign('by_role', $service->byRole($days));
        $this->assign('by_model', $service->byModel($days));
        $this->assign('timeseries', $service->timeseries($days));
        $this->assign('traces', $service->traces($traceFilters, 50));
        $this->assign('trace_filters', $traceFilters);
        $this->assign('project_options', $service->projectOptions());
        $this->assign('role_options', $service->roleOptions());
        // BUG-280：监控腿失败透出——空腿静默空表=「假健康信号」，页面必须可见降级告示。
        $this->assign('leg_errors', $service->legErrors());
        $this->assign('days', $days);

        return $this->fetch();
    }
}
