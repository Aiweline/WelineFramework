<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Framework\Manager\ObjectManager;

/**
 * 项目交付物台账：登记/查询/状态流转
 * 流程节点产出经 registerFromNode 自动登记（ref_type=node, ref_id=flow_run_id:node_key）
 */
class DeliverableService
{
    private const TYPES = ['document', 'code', 'site', 'page', 'report', 'data', 'artifact'];
    private const STATUSES = ['draft', 'review', 'approved', 'published', 'archived'];

    /** @return list<string> */
    public static function types(): array
    {
        return self::TYPES;
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return self::STATUSES;
    }

    /**
     * 登记交付物；同 ref_type+ref_id+name 命中时更新内容并升版本（v1→v2...）
     * @param array{name:string,type?:string,status?:string,url?:string,path?:string,content?:string} $data
     */
    public function register(int $projectId, string $refType, string $refId, array $data): ?AgentDeliverable
    {
        $name = trim((string)($data['name'] ?? ''));
        if ($projectId <= 0 || $name === '') {
            return null;
        }
        $name = mb_substr($name, 0, 191);
        $type = in_array((string)($data['type'] ?? ''), self::TYPES, true) ? (string)$data['type'] : 'document';
        $status = in_array((string)($data['status'] ?? ''), self::STATUSES, true) ? (string)$data['status'] : AgentDeliverable::STATUS_DRAFT;

        $existing = $this->findByRef($projectId, $refType, $refId, $name);
        $model = ObjectManager::getInstance(AgentDeliverable::class);
        if ($existing !== null) {
            // findByRef 已用 find()->fetch() 装载，直接在该模型上更新（UPDATE 跟踪有效）；
            // clearData()->load() 会丢更新跟踪导致 save 误判 INSERT
            $deliverable = $existing;
            $ver = $this->bumpVersion((string)$deliverable->getData(AgentDeliverable::schema_fields_VERSION));
            $deliverable->setData(AgentDeliverable::schema_fields_VERSION, $ver);
        } else {
            $deliverable = clone $model;
            $deliverable->clearData();
            $deliverable->setData(AgentDeliverable::schema_fields_PROJECT_ID, $projectId);
            $deliverable->setData(AgentDeliverable::schema_fields_REF_TYPE, $refType);
            $deliverable->setData(AgentDeliverable::schema_fields_REF_ID, $refId);
            $deliverable->setData(AgentDeliverable::schema_fields_VERSION, 'v1');
        }

        $deliverable->setData(AgentDeliverable::schema_fields_NAME, $name);
        $deliverable->setData(AgentDeliverable::schema_fields_TYPE, $type);
        $deliverable->setData(AgentDeliverable::schema_fields_STATUS, $status);
        foreach (['url', 'path', 'content'] as $field) {
            $key = 'schema_fields_' . strtoupper($field);
            if (isset($data[$field])) {
                $deliverable->setData(constant(AgentDeliverable::class . '::' . $key), (string)$data[$field]);
            }
        }
        $deliverable->save();
        return $deliverable->getId() ? $deliverable : null;
    }

    /** 流程节点产出自动登记入口 */
    public function registerFromNode(int $projectId, int $flowRunId, string $nodeKey, string $nodeName, string $output): ?AgentDeliverable
    {
        return $this->register($projectId, AgentDeliverable::REF_NODE, $flowRunId . ':' . $nodeKey, [
            'name' => $nodeName !== '' ? $nodeName : $nodeKey,
            'type' => 'document',
            'content' => mb_substr($output, 0, 60000),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function listByProject(int $projectId, string $status = '', int $limit = 100): array
    {
        $model = ObjectManager::getInstance(AgentDeliverable::class);
        $query = clone $model;
        $query->reset()->clearQuery()
            ->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId)
            ->order(AgentDeliverable::schema_fields_DELIVERABLE_ID, 'DESC')
            ->limit(max(1, min(500, $limit)));
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $query->where(AgentDeliverable::schema_fields_STATUS, $status);
        }
        $rows = $query->select()->fetchArray();
        $out = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'deliverable_id' => (int)($row[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0),
                'project_id' => (int)($row[AgentDeliverable::schema_fields_PROJECT_ID] ?? 0),
                'name' => (string)($row[AgentDeliverable::schema_fields_NAME] ?? ''),
                'type' => (string)($row[AgentDeliverable::schema_fields_TYPE] ?? ''),
                'status' => (string)($row[AgentDeliverable::schema_fields_STATUS] ?? ''),
                'ref_type' => (string)($row[AgentDeliverable::schema_fields_REF_TYPE] ?? ''),
                'ref_id' => (string)($row[AgentDeliverable::schema_fields_REF_ID] ?? ''),
                'version' => (string)($row[AgentDeliverable::schema_fields_VERSION] ?? ''),
                'url' => (string)($row[AgentDeliverable::schema_fields_URL] ?? ''),
                'path' => (string)($row[AgentDeliverable::schema_fields_PATH] ?? ''),
                'content' => mb_substr((string)($row[AgentDeliverable::schema_fields_CONTENT] ?? ''), 0, 2000),
                'created_time' => (int)($row[AgentDeliverable::schema_fields_CREATED_TIME] ?? 0),
                'updated_time' => (int)($row[AgentDeliverable::schema_fields_UPDATED_TIME] ?? 0),
                'origin_type' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_TYPE] ?? ''),
                'origin_label' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_LABEL] ?? ''),
                'origin_deleted_at' => (int)($row[AgentDeliverable::schema_fields_ORIGIN_DELETED_AT] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * 按 ID 取单条交付物（含完整 content，截断 60000 与登记上限一致）。
     * 供 deliverable_get 动作/前端详情使用；找不到或跨项目由调用方校验。
     */
    public function getById(int $deliverableId): ?array
    {
        if ($deliverableId <= 0) {
            return null;
        }
        $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
            ->reset()->clearQuery()
            ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
            ->limit(1)
            ->find()->fetch();
        if (!$row->getId()) {
            return null;
        }
        return [
            'deliverable_id' => (int)$row->getData(AgentDeliverable::schema_fields_DELIVERABLE_ID),
            'project_id' => (int)$row->getData(AgentDeliverable::schema_fields_PROJECT_ID),
            'name' => (string)$row->getData(AgentDeliverable::schema_fields_NAME),
            'type' => (string)$row->getData(AgentDeliverable::schema_fields_TYPE),
            'status' => (string)$row->getData(AgentDeliverable::schema_fields_STATUS),
            'ref_type' => (string)$row->getData(AgentDeliverable::schema_fields_REF_TYPE),
            'ref_id' => (string)$row->getData(AgentDeliverable::schema_fields_REF_ID),
            'version' => (string)$row->getData(AgentDeliverable::schema_fields_VERSION),
            'url' => (string)$row->getData(AgentDeliverable::schema_fields_URL),
            'path' => (string)$row->getData(AgentDeliverable::schema_fields_PATH),
            'content' => mb_substr((string)$row->getData(AgentDeliverable::schema_fields_CONTENT), 0, 60000),
            'created_time' => (int)$row->getData(AgentDeliverable::schema_fields_CREATED_TIME),
            'updated_time' => (int)$row->getData(AgentDeliverable::schema_fields_UPDATED_TIME),
        ];
    }

    public function setStatus(int $deliverableId, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }
        $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
            ->reset()->clearQuery()
            ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
            ->find()->fetch();
        if (!$row->getId()) {
            return false;
        }
        $row->setData(AgentDeliverable::schema_fields_STATUS, $status);
        return (bool)$row->save();
    }

    private function findByRef(int $projectId, string $refType, string $refId, string $name): ?AgentDeliverable
    {
        $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
            ->reset()->clearQuery()
            ->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId)
            ->where(AgentDeliverable::schema_fields_REF_TYPE, $refType)
            ->where(AgentDeliverable::schema_fields_REF_ID, $refId)
            ->where(AgentDeliverable::schema_fields_NAME, $name)
            ->limit(1)
            ->find()->fetch();
        return $row->getId() ? $row : null;
    }

    private function bumpVersion(string $version): string
    {
        if (preg_match('/^v(\d+)$/', $version, $m)) {
            return 'v' . ((int)$m[1] + 1);
        }
        return 'v2';
    }
}
