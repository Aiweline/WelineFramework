<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Http\Response;

/**
 * 驾驶舱总览页（前台）
 *
 * 「一屏看清各项目流程状态 + 待办审批 + 今日待办」的主管界面。
 * 独立全屏应用文档（与 chat/flow/team 同族）：不走 theme layout，
 * 数据经 /agent/api/v1/cockpit/summary 只读聚合，审批复用既有 task/deliverable API。
 *
 * @Extra type=fpc enabled=false
 */
class Cockpit extends FrontendController
{
    public function index(): Response
    {
        $is_logged_in = $this->isLoggedIn();

        \ob_start();
        include BP . 'app/code/Weline/Agent/view/templates/frontend/cockpit/index.phtml';

        $response = Response::text((string)\ob_get_clean(), 200, 'text/html; charset=utf-8');
        $response->setHeader('Cache-Control', 'no-store, max-age=0');
        $response->setHeader('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
