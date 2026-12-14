<?php

declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentMaterial;
use Weline\Agent\Service\MaterialService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 资料管理 API（组织级/项目级两级）
 *
 * 路由：
 *  GET  /agent/api/v1/material/list?project_id=&keyword=
 *  POST /agent/api/v1/material/save {material_id?,project_id,material_key,title,type,content,path,url,manage_scope}
 *  POST /agent/api/v1/material/delete {material_id,project_id?,manage_scope}
 *  POST /agent/api/v1/material/resolve {project_id,text}
 * @Extra type=fpc enabled=false
 */
class Material extends FrontendController
{
    public function getList()
    {
        $projectId = max(0, (int)(\Weline\Framework\Env\WelineEnv::getGet('project_id', 0) ?? 0));
        $keyword = trim((string)(\Weline\Framework\Env\WelineEnv::getGet('keyword', '') ?? ''));
        $service = ObjectManager::getInstance(MaterialService::class);
        return $this->fetchJson([
            'success' => true,
            'data' => ['list' => $service->listAccessible($projectId, $keyword)],
        ]);
    }

    public function postSave()
    {
        $data = $this->jsonBody();
        $manageScope = strtolower(trim((string)($data['manage_scope'] ?? 'project')));
        $manageScope = in_array($manageScope, ['org', 'project'], true) ? $manageScope : 'project';
        $actorProjectId = max(0, (int)($data['actor_project_id'] ?? $data['project_id'] ?? 0));
        try {
            $service = ObjectManager::getInstance(MaterialService::class);
            $id = (int)($data['material_id'] ?? $data['id'] ?? 0);
            $row = $id > 0
                ? $service->update($id, $data, $manageScope, $actorProjectId)
                : $service->create($data, $manageScope, $manageScope === 'org' ? 0 : $actorProjectId);
            return $this->fetchJson(['success' => true, 'msg' => '资料已保存', 'data' => $row]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('保存资料'))]);
        }
    }

    public function postDelete()
    {
        $data = $this->jsonBody();
        $manageScope = strtolower(trim((string)($data['manage_scope'] ?? 'project')));
        $manageScope = in_array($manageScope, ['org', 'project'], true) ? $manageScope : 'project';
        $actorProjectId = max(0, (int)($data['actor_project_id'] ?? $data['project_id'] ?? 0));
        try {
            ObjectManager::getInstance(MaterialService::class)->delete((int)($data['material_id'] ?? $data['id'] ?? 0), $manageScope, $actorProjectId);
            return $this->fetchJson(['success' => true, 'msg' => '资料已删除']);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('删除资料'))]);
        }
    }

    public function postResolve()
    {
        $data = $this->jsonBody();
        $projectId = max(0, (int)($data['project_id'] ?? 0));
        $text = (string)($data['text'] ?? '');
        $service = ObjectManager::getInstance(MaterialService::class);
        return $this->fetchJson([
            'success' => true,
            'data' => [
                'text' => $service->resolveMentions($projectId, $text),
                'keys' => MaterialService::parseMentionKeys($text),
                'external_read_paths' => $service->externalReadPathsFromText($projectId, $text),
            ],
        ]);
    }

    private function jsonBody(): array
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        return is_array($data) ? $data : [];
    }
}
