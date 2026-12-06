<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Service\EgoBrowserService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * ego 浏览器 API
 *
 *  GET  /agent/api/v1/browser/status        安装状态 + Chrome 可导入 profile 列表
 *  POST /agent/api/v1/browser/import-chrome 同步 Chrome profile 到 ego（body: {profile:"Default"|""=全部}）
 * @Extra type=fpc enabled=false
 */
class Browser extends FrontendController
{
    private function service(): EgoBrowserService
    {
        return ObjectManager::getInstance(EgoBrowserService::class);
    }

    public function getStatus()
    {
        return $this->fetchJson(['success' => true, 'data' => $this->service()->status()]);
    }

    public function postImportChrome()
    {
        $svc = $this->service();
        if (!$svc->isInstalled()) {
            return $this->fetchJson(['success' => false, 'msg' => 'ego-browser 未安装。' . $svc->installHint()]);
        }
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $profile = is_array($data) ? trim((string)($data['profile'] ?? 'Default')) : 'Default';
        $profile = $profile === '' ? null : $profile;
        $out = $svc->syncChromeWithReplacement($profile, 300);
        if (!$out['success']) {
            return $this->fetchJson(['success' => false, 'msg' => '导入失败：' . trim($out['stderr'] ?: $out['stdout'])]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['stdout' => $out['stdout'], 'reap' => $out['reap'] ?? null]]);
    }
}
