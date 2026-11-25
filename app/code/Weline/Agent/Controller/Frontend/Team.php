<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Http\Response;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;

/**
 * 团队平台页（前台）
 *
 * 参照 OPS /team：组织（角色层级）/ 项目 / 任务 / 监控 / 流程 五视图。
 * 数据走 /agent/api/v1/team/* + 复用 task/monitor/flow 既有 API。
 * 独立全屏应用文档，不走 theme layout。
 * @Extra type=fpc enabled=false
 */
class Team extends FrontendController
{
    public function index(): Response
    {
        $is_logged_in = $this->isLoggedIn();

        // 后台管理入口（角色/会话/流程/监控），URL 服务端动态生成（含后台前缀与语言段）
        $backendUrls = [];
        try {
            $url = ObjectManager::getInstance(Url::class);
            $backendUrls = [
                'role' => $url->getBackendUrl('*/backend/role/listing'),
                'session' => $url->getBackendUrl('*/backend/session/listing'),
                'flow' => $url->getBackendUrl('*/backend/flow/listing'),
                'monitor' => $url->getBackendUrl('*/backend/monitor/index'),
            ];
        } catch (\Throwable) {
            $backendUrls = [];
        }

        // 模板经 raw include 取用本作用域变量（同 Chat/Flow 契约）
        \ob_start();
        include BP . 'app/code/Weline/Agent/view/templates/frontend/team/index.phtml';

        $response = Response::text((string)\ob_get_clean(), 200, 'text/html; charset=utf-8');
        $response->setHeader('Cache-Control', 'no-store, max-age=0');
        $response->setHeader('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
