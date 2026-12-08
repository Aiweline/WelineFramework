<?php

declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Service\FlowTemplateService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程模板 API 控制器
 *
 * 端点：
 *  GET  /agent/api/v1/flow-template/list         模板列表
 *  GET  /agent/api/v1/flow-template/get?id=      模板详情
 *  POST /agent/api/v1/flow-template/recommend    推荐模板
 *  POST /agent/api/v1/flow-template/instantiate  继承模板生成流程
 *  POST /agent/api/v1/flow-template/resolve-vars 补全流程变量
 *  POST /agent/api/v1/flow-template/save         创建/更新模板
 *  POST /agent/api/v1/flow-template/delete       删除模板
 *
 * @Extra type=fpc enabled=false
 */
class FlowTemplate extends FrontendController
{
    private FlowTemplateService $service;

    public function __construct()
    {
        $this->service = ObjectManager::getInstance(FlowTemplateService::class);
    }

    /** GET /flow-template/list?layer=0&active_only=1 */
    public function getList()
    {
        $layer = (int) ($this->request->getParam('layer', 0));
        $activeOnly = (bool) ($this->request->getParam('active_only', 1));
        $templates = $this->service->listTemplates($layer, $activeOnly);
        return $this->fetchJson(['templates' => $templates]);
    }

    /** GET /flow-template/get?id=N */
    public function getGet()
    {
        $id = (int) ($this->request->getParam('id', 0));
        $template = $this->service->getTemplate($id);
        if (!$template) {
            return $this->fetchJson(['error' => '模板不存在']);
        }
        return $this->fetchJson(['template' => $template]);
    }

    /** POST /flow-template/recommend {context: {...}} */
    public function postRecommend()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $context = $data['context'] ?? [];
        if (!is_array($context)) {
            return $this->fetchJson(['error' => 'context 必须是对象']);
        }
        $limit = min(10, max(1, (int) ($data['limit'] ?? 3)));
        $recommendations = $this->service->recommendTemplates($context, $limit);
        return $this->fetchJson(['recommendations' => $recommendations]);
    }

    /** POST /flow-template/instantiate {template_id, project_id, name?, user_vars?, context?} */
    public function postInstantiate()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $templateId = (int) ($data['template_id'] ?? 0);
        if ($templateId <= 0) {
            return $this->fetchJson(['error' => 'template_id 必填']);
        }

        $projectId = (int) ($data['project_id'] ?? 0);
        $name = $data['name'] ?? '';
        $userVars = $data['user_vars'] ?? [];
        $context = $data['context'] ?? [];

        try {
            $result = $this->service->instantiate($templateId, [
                'project_id' => $projectId,
                'name' => $name,
                'user_vars' => is_array($userVars) ? $userVars : [],
                'context' => is_array($context) ? $context : [],
            ]);
            return $this->fetchJson($result);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            // fetchJson 内部抛 ResponseTerminateException 终止响应——必须透传，
            // 否则被本 catch 当业务错误二次 fetchJson，响应体变成 {"error":"Response terminate..."}
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['error' => $e->getMessage()]);
        }
    }

    /** POST /flow-template/resolve-vars {flow_id, user_vars} */
    public function postResolveVars()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int) ($data['flow_id'] ?? 0);
        $userVars = $data['user_vars'] ?? [];

        if ($flowId <= 0) {
            return $this->fetchJson(['error' => 'flow_id 必填']);
        }
        if (!is_array($userVars)) {
            return $this->fetchJson(['error' => 'user_vars 必须是对象']);
        }

        try {
            $result = $this->service->resolveFlowVariables($flowId, $userVars);
            return $this->fetchJson($result);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['error' => $e->getMessage()]);
        }
    }

    /** POST /flow-template/save {template_json, layer?, owner_org?} */
    public function postSave()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $templateJson = $data['template_json'] ?? [];
        if (!is_array($templateJson)) {
            return $this->fetchJson(['error' => 'template_json 必须是对象']);
        }

        try {
            $templateId = $this->service->createTemplate([
                'template_json' => $templateJson,
                'layer' => $data['layer'] ?? 'project',
                'owner_org' => $data['owner_org'] ?? 'weline',
            ]);
            return $this->fetchJson(['template_id' => $templateId]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['error' => $e->getMessage()]);
        }
    }

    /** POST /flow-template/delete {template_id} */
    public function postDelete()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $templateId = (int) ($data['template_id'] ?? 0);
        if ($templateId <= 0) {
            return $this->fetchJson(['error' => 'template_id 必填']);
        }

        try {
            $success = $this->service->deleteTemplate($templateId);
            return $this->fetchJson(['success' => $success]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['error' => $e->getMessage()]);
        }
    }
}
