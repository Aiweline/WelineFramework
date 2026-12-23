<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Service\CockpitService;
use Weline\Agent\Service\ExceptionHumanizer;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 驾驶舱聚合 API（只读）
 *
 * 路由（自动生成）：
 *   GET /agent/api/v1/cockpit/summary?project_id=&days=
 *
 * 审批写操作不在本控制器重复实现：任务批准/拒绝走 /agent/api/v1/task/*，
 * 产物复核走 /agent/api/v1/deliverable/status（驾驶舱前端直接复用）。
 *
 * @Extra type=fpc enabled=false
 */
class Cockpit extends FrontendController
{
    public function getSummary()
    {
        $projectId = max(0, (int)$this->request->getParam('project_id', 0));
        $days = (int)$this->request->getParam('days', 7);
        try {
            $data = ObjectManager::getInstance(CockpitService::class)->summary($projectId, $days);
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'msg' => ExceptionHumanizer::humanize($e, (string)__('加载驾驶舱数据')),
            ]);
        }

        return $this->fetchJson(['success' => true, 'data' => $data]);
    }
}
