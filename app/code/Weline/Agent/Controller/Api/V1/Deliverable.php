<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Service\DeliverableService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 交付物台账 API
 *
 * 路由（自动生成）：
 *   GET  /agent/api/v1/deliverable/list?project_id=&status=
 *   POST /agent/api/v1/deliverable/save    {deliverable_id?,project_id,name,type,status,url,path,content}
 *   POST /agent/api/v1/deliverable/status  {deliverable_id,status}
 */
class Deliverable extends FrontendController
{
    public function getList()
    {
        $projectId = (int)$this->request->getQuery('project_id', 0);
        if ($projectId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('project_id 必填')]);
        }
        $status = trim((string)$this->request->getQuery('status', ''));
        $svc = ObjectManager::getInstance(DeliverableService::class);
        return $this->fetchJson([
            'success' => true,
            'data' => ['list' => $svc->listByProject($projectId, $status)],
        ]);
    }

    public function postSave()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        if (!is_array($data)) {
            return $this->fetchJson(['success' => false, 'msg' => __('请求体非法')]);
        }
        $projectId = (int)($data['project_id'] ?? 0);
        $deliverableId = (int)($data['deliverable_id'] ?? 0);
        $svc = ObjectManager::getInstance(DeliverableService::class);

        if ($deliverableId > 0) {
            // 更新：仅允许改 name/type/status/url/path/content
            $model = ObjectManager::getInstance(AgentDeliverable::class);
            $row = $model->clearData()->load($deliverableId)->fetch();
            if (!$row->getId() || (int)$row->getData(AgentDeliverable::schema_fields_PROJECT_ID) !== $projectId) {
                return $this->fetchJson(['success' => false, 'msg' => __('交付物不存在')]);
            }
            foreach (['name', 'type', 'status', 'url', 'path', 'content'] as $field) {
                $const = 'Weline\\Agent\\Model\\AgentDeliverable::schema_fields_' . strtoupper($field);
                if (defined($const) && array_key_exists($field, $data)) {
                    $row->setData(constant($const), (string)$data[$field]);
                }
            }
            $row->save();
            return $this->fetchJson(['success' => true, 'data' => ['deliverable_id' => $deliverableId]]);
        }

        $refType = trim((string)($data['ref_type'] ?? AgentDeliverable::REF_MANUAL));
        $refId = trim((string)($data['ref_id'] ?? ''));
        $d = $svc->register($projectId, $refType, $refId !== '' ? $refId : 'manual:' . uniqid(), [
            'name' => (string)($data['name'] ?? ''),
            'type' => (string)($data['type'] ?? ''),
            'status' => (string)($data['status'] ?? ''),
            'url' => (string)($data['url'] ?? ''),
            'path' => (string)($data['path'] ?? ''),
            'content' => (string)($data['content'] ?? ''),
        ]);
        if ($d === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('登记失败：project_id/name 必填')]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['deliverable_id' => (int)$d->getId()]]);
    }

    public function postStatus()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $id = (int)($data['deliverable_id'] ?? 0);
        $status = trim((string)($data['status'] ?? ''));
        $ok = ObjectManager::getInstance(DeliverableService::class)->setStatus($id, $status);
        return $this->fetchJson(['success' => $ok, 'msg' => $ok ? __('已更新') : __('更新失败')]);
    }
}
