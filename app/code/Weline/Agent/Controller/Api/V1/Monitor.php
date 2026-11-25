<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Service\AgentMonitorService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体监控 API（总览/项目/角色/模型/时间序列/轨迹/日报）
 *
 * 端点：
 *  GET /agent/api/v1/monitor/overview
 *  GET /agent/api/v1/monitor/projects?days=30
 *  GET /agent/api/v1/monitor/roles?days=30
 *  GET /agent/api/v1/monitor/models?days=30
 *  GET /agent/api/v1/monitor/timeseries?days=30
 *  GET /agent/api/v1/monitor/traces?limit=50&project_id=&role_id=&kind=
 *  GET /agent/api/v1/monitor/digest
 * @Extra type=fpc enabled=false
 */
class Monitor extends FrontendController
{
    private function service(): AgentMonitorService
    {
        return ObjectManager::getInstance(AgentMonitorService::class);
    }

    private function days(): int
    {
        return max(1, min(365, (int)$this->request->getParam('days', 30)));
    }

    public function getOverview()
    {
        return $this->fetchJson(['success' => true, 'data' => $this->service()->overview()]);
    }

    public function getProjects()
    {
        return $this->fetchJson(['success' => true, 'data' => ['rows' => $this->service()->byProject($this->days())]]);
    }

    public function getRoles()
    {
        return $this->fetchJson(['success' => true, 'data' => ['rows' => $this->service()->byRole($this->days())]]);
    }

    public function getModels()
    {
        return $this->fetchJson(['success' => true, 'data' => ['rows' => $this->service()->byModel($this->days())]]);
    }

    public function getTimeseries()
    {
        return $this->fetchJson(['success' => true, 'data' => ['rows' => $this->service()->timeseries($this->days())]]);
    }

    public function getTraces()
    {
        $filters = [
            'project_id' => (int)$this->request->getParam('project_id', 0),
            'role_id' => (int)$this->request->getParam('role_id', 0),
            'kind' => trim((string)$this->request->getParam('kind', '')),
        ];
        $limit = max(1, min(200, (int)$this->request->getParam('limit', 50)));
        return $this->fetchJson(['success' => true, 'data' => ['rows' => $this->service()->traces($filters, $limit)]]);
    }

    public function getDigest()
    {
        return $this->fetchJson(['success' => true, 'data' => $this->service()->dailyDigest()]);
    }
}
