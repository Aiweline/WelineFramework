<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentTask;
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
     * @param array{name:string,type?:string,status?:string,url?:string,path?:string,content?:string,tags?:mixed} $data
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
        $incomingTags = DeliverableTagCodec::normalize($data['tags'] ?? null);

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
        // BUG-95（2026-11-30）：更新路径（既有行升版）不得用缺省值覆盖人工/组织已流转的
        // 状态与类型——deliverable_register 不传 status/type（键恒在但值为 ''），若按
        // 缺省 draft/document 落库：已 approved/published 的交付物被任何一次内容更新
        // 静默降级回 draft（状态机由 deliverable_set_status 显式驱动，登记不越权）。
        // 类型同理。仅在「新建行」或「显式传入有效值」时落库。
        $statusExplicit = in_array((string)($data['status'] ?? ''), self::STATUSES, true);
        $typeExplicit = in_array((string)($data['type'] ?? ''), self::TYPES, true);
        if ($existing === null || $typeExplicit) {
            $deliverable->setData(AgentDeliverable::schema_fields_TYPE, $type);
        }
        if ($existing === null || $statusExplicit) {
            $deliverable->setData(AgentDeliverable::schema_fields_STATUS, $status);
        }
        // url/path/content 更新语义：显式传非空值才覆盖——deliverable_register 的调用方
        // 永远带齐三个键（多为空串），isset 判定会把已登记内容静默清空；空值覆盖的合法
        // 场景（刻意清空）实际上不存在，真有此需求应走显式接口而非登记副作用。
        foreach (['url', 'path', 'content', 'origin_type', 'origin_label'] as $field) {
            $key = 'schema_fields_' . strtoupper($field);
            $value = (string)($data[$field] ?? '');
            if ($existing === null) {
                // 新建行：即使空串也要落键（列默认值兜底，行为不变）
                if (isset($data[$field])) {
                    $deliverable->setData(constant(AgentDeliverable::class . '::' . $key), $value);
                }
                continue;
            }
            if ($value !== '' || !isset($data[$field])) {
                // 更新行：非空覆盖；origin_type/origin_label 例外——空值也允许沿用（不动）
                if ($value !== '') {
                    $deliverable->setData(constant(AgentDeliverable::class . '::' . $key), $value);
                }
            }
        }
        // 标签：登记时传入的标签与既有标签合并（同标签以新严重程度覆盖），
        // 不因一次内容更新丢掉发布节点打过的「已发布」等标签。
        if ($existing !== null) {
            $incomingTags = DeliverableTagCodec::merge(
                DeliverableTagCodec::decode($deliverable->getData(AgentDeliverable::schema_fields_TAGS)),
                $incomingTags
            );
        }
        if (($existing === null || $statusExplicit) && $status === AgentDeliverable::STATUS_PUBLISHED) {
            $incomingTags = DeliverableTagCodec::merge($incomingTags, [['label' => '已发布', 'severity' => 'info']]);
        }
        if ($incomingTags !== []) {
            $deliverable->setData(AgentDeliverable::schema_fields_TAGS, DeliverableTagCodec::encode($incomingTags));
        }
        // R269：来源会话持久化——登记时解析并落列（此前只在读时动态回填，不落库）。
        // 已有非零值时不覆盖（来源会话解析是稳定事实，允许后续显式修正）；
        // 解析不到（manual/来源已删）落 0，不阻断登记。
        $resolvedSessionId = $this->resolveSessionIdForRef($refType, $refId);
        if ($resolvedSessionId > 0
            && (int)($deliverable->getData(AgentDeliverable::schema_fields_SESSION_ID) ?? 0) <= 0) {
            $deliverable->setData(AgentDeliverable::schema_fields_SESSION_ID, $resolvedSessionId);
        }
        $deliverable->save();
        return $deliverable->getId() ? $deliverable : null;
    }

    /**
     * 按来源引用解析来源会话 id（R269 持久化用，attachSessionRefs 的登记侧镜像）：
     *  - ref_type=session → ref_id 即 session_id
     *  - ref_type=node   → ref_id='run_id:node_key' → chat_session.context_id='flow_run_{run_id}'
     *  - ref_type=task   → task.session_id（缺失回退 instance_session_id）
     *  - manual/其它     → 0
     */
    public function resolveSessionIdForRef(string $refType, string $refId): int
    {
        $refType = trim($refType);
        $refId = trim($refId);
        if ($refId === '') {
            return 0;
        }
        try {
            if ($refType === AgentDeliverable::REF_SESSION && ctype_digit($refId)) {
                return (int)$refId;
            }
            if ($refType === AgentDeliverable::REF_NODE) {
                $runId = (int)strstr($refId . ':', ':', true);
                if ($runId <= 0) {
                    return 0;
                }
                $row = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CONTEXT_ID, 'flow_run_' . $runId)
                    ->order(AgentChatSession::schema_fields_SESSION_ID, 'DESC')
                    ->limit(1)
                    ->select()->fetchArray();
                $first = is_array($row) ? ($row[0] ?? null) : null;
                return is_array($first) ? (int)($first[AgentChatSession::schema_fields_SESSION_ID] ?? 0) : 0;
            }
            if ($refType === AgentDeliverable::REF_TASK && ctype_digit($refId)) {
                $task = (clone ObjectManager::getInstance(AgentTask::class))
                    ->reset()->clearQuery()
                    ->where(AgentTask::schema_fields_TASK_ID, (int)$refId)
                    ->limit(1)
                    ->select()->fetchArray();
                $first = is_array($task) ? ($task[0] ?? null) : null;
                if (!is_array($first)) {
                    return 0;
                }
                $sid = (int)($first[AgentTask::schema_fields_SESSION_ID] ?? 0);
                if ($sid <= 0) {
                    $sid = (int)($first[AgentTask::schema_fields_INSTANCE_SESSION_ID] ?? 0);
                }
                return $sid;
            }
        } catch (\Throwable) {
        }
        return 0;
    }

    /**
     * 项目内同名交付物（跨来源）：重复登记检测用。
     * 版本去重键 ref_type+ref_id+name 管得住同源升版，管不住跨会话/跨角色
     * 同名重复登记（2026-11-26 PM 验收实证 #73/#74/#76）——登记后回执提示让组织自我纠偏。
     *
     * @return list<array<string,mixed>>
     */
    public function findByName(int $projectId, string $name): array
    {
        $name = trim($name);
        if ($projectId <= 0 || $name === '') {
            return [];
        }
        try {
            $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentDeliverable::schema_fields_NAME, $name)
                ->order(AgentDeliverable::schema_fields_DELIVERABLE_ID, 'ASC')
                ->limit(20)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'deliverable_id' => (int)($row[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0),
                'version' => (string)($row[AgentDeliverable::schema_fields_VERSION] ?? ''),
                'origin_label' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_LABEL] ?? ''),
                'ref_id' => (string)($row[AgentDeliverable::schema_fields_REF_ID] ?? ''),
            ];
        }
        return $out;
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

    /**
     * @return list<array<string,mixed>>
     * $withContent=false：列表浏览语义下正文不出载荷（BUG-170）——org.route
     * deliverable_list 生产实测 avg 22KB/61KB 峰值进回合，正文识别由 deliverable_get
     * 负责。
     * BUG-302：默认翻转为 false——UI 预览从不消费 list 载荷（展开走 detail 端点取全量），
     * 全量 content 随行返回纯烧带宽：实测 200 条目 222KB/响应 326KB，
     * 徽标计数也为一个 length 拉满 326KB。需要正文的调用方显式传 true。
     */
    public function listByProject(int $projectId, string $status = '', int $limit = 100, string $q = '', int $sessionId = 0, bool $withContent = false, int $beforeId = 0): array
    {
        return $this->listFiltered($projectId, $status, $limit, $q, $sessionId, $withContent, $beforeId);
    }

    /**
     * 全项目聚合视图（产出页默认）：不限项目、按 ID 倒序。
     * 用户打开产出 tab 不该面对空表+「请选择项目」死胡同——默认就要看见全部产出。
     */
    public function listAll(string $status = '', int $limit = 200, string $q = '', int $sessionId = 0, bool $withContent = false, int $beforeId = 0): array
    {
        return $this->listFiltered(0, $status, $limit, $q, $sessionId, $withContent, $beforeId);
    }

    /**
     * BUG-302：计数专用轻量通道——徽标只需一个数字，不该拉 326KB 全条目载荷。
     */
    public function countByStatus(string $status = '', int $projectId = 0, int $sessionId = 0): int
    {
        $model = ObjectManager::getInstance(AgentDeliverable::class);
        $query = clone $model;
        $query->reset()->clearQuery();
        if ($projectId > 0) {
            $query->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId);
        }
        // 产物角标按会话口径：面板默认「本会话」，角标数字必须同源，否则「本会话暂无产物」旁边挂着 39
        if ($sessionId > 0) {
            $query->where(AgentDeliverable::schema_fields_SESSION_ID, $sessionId);
        }
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $query->where(AgentDeliverable::schema_fields_STATUS, $status);
        }
        // 与 AgentMonitorService::countRows 同口径——Model::count()→total() 走 COUNT(*) 不落行数据
        return (int)$query->count();
    }

    private function listFiltered(int $projectId, string $status, int $limit, string $q = '', int $sessionId = 0, bool $withContent = true, int $beforeId = 0): array
    {
        $model = ObjectManager::getInstance(AgentDeliverable::class);
        $query = clone $model;
        // 会话产物召回不在 SQL 层预过滤 ref_type——node/task 登记的产物也能经
        // attachSessionRefs 解析回来源会话（流程运行会话/任务会话），预过滤会漏召回。
        // 改为过量拉取 + 会话标记回填后按 session_id 过滤截断。
        $sessionRecall = $sessionId > 0;
        $query->reset()->clearQuery()
            ->order(AgentDeliverable::schema_fields_DELIVERABLE_ID, 'DESC')
            ->limit(max(1, min(500, $sessionRecall ? $limit * 4 : $limit)));
        if ($projectId > 0) {
            $query->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId);
        }
        // BUG-326（2026-12-03 R200）：游标翻页——ID DESC 序下 before_id 即
        // 「上一页最末 ID 之前」的存量切片。缺游标时面板 100/200 条硬截断，
        // 更早产物从用户视野静默截肢（377 件存量实证最老 200+ 件零入口）。
        if ($beforeId > 0) {
            $query->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $beforeId, '<');
        }
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $query->where(AgentDeliverable::schema_fields_STATUS, $status);
        } elseif ($status === '') {
            // BUG-323（2026-12-03 R199）：默认列表（无 status 过滤）必须排除
            // archived——归档语义是「退出活跃使用」的保管库，混入默认视图会把
            // 死物推回工作视野（实证 16/377 件归档行挤占产物面板，BUG-322
            // 归档的错挂组织日报修复后仍以「已归档」行出现在用户面板=治理无效化）。
            // 档案馆通道保留：显式 status=archived 查询不受影响。
            $query->where(AgentDeliverable::schema_fields_STATUS, AgentDeliverable::STATUS_ARCHIVED, '!=');
        }
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->where(AgentDeliverable::schema_fields_NAME, $like, 'LIKE', 'OR')
                ->where(AgentDeliverable::schema_fields_PATH, $like, 'LIKE', 'OR')
                ->where(AgentDeliverable::schema_fields_URL, $like, 'LIKE', 'OR')
                ->where(AgentDeliverable::schema_fields_TYPE, $like, 'LIKE', 'OR');
        }
        $rows = $query->select()->fetchArray();
        $out = [];
        $items = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            // R269：来源会话优先取持久化列（登记时已解析落库）；历史行为 0，
            // 交给 attachSessionRefs 动态回填兜底，保证新旧行都能显示来源。
            $persistedSid = (int)($row[AgentDeliverable::schema_fields_SESSION_ID] ?? 0);
            $item = [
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
                'content' => $withContent
                    ? mb_substr((string)($row[AgentDeliverable::schema_fields_CONTENT] ?? ''), 0, 2000)
                    : '',
                'content_len' => mb_strlen((string)($row[AgentDeliverable::schema_fields_CONTENT] ?? '')),
                'tags' => DeliverableTagCodec::decode($row[AgentDeliverable::schema_fields_TAGS] ?? ''),
                'created_time' => (int)($row[AgentDeliverable::schema_fields_CREATED_TIME] ?? 0),
                'updated_time' => (int)($row[AgentDeliverable::schema_fields_UPDATED_TIME] ?? 0),
                'origin_type' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_TYPE] ?? ''),
                'origin_label' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_LABEL] ?? ''),
                'origin_deleted_at' => (int)($row[AgentDeliverable::schema_fields_ORIGIN_DELETED_AT] ?? 0),
                'session_id' => $persistedSid,
                'session_title' => '',
                'publish_task_id' => (int)($row[AgentDeliverable::schema_fields_PUBLISH_TASK_ID] ?? 0),
                'publish_state' => (string)($row[AgentDeliverable::schema_fields_PUBLISH_STATE] ?? AgentDeliverable::PUBLISH_IDLE),
                // 门禁摘要（平台 n/m · 门禁未过）依赖必需平台清单；漏投此列会让
                // PlatformPublishService::summarize 永远 total=0，界面门禁态静默消失。
                'publish_platforms' => (string)($row[AgentDeliverable::schema_fields_PUBLISH_PLATFORMS] ?? ''),
                'publish_note' => (string)($row[AgentDeliverable::schema_fields_PUBLISH_NOTE] ?? ''),
                'publish_verify' => (string)($row[AgentDeliverable::schema_fields_PUBLISH_VERIFY] ?? AgentDeliverable::VERIFY_NONE),
                'publish_verify_note' => (string)($row[AgentDeliverable::schema_fields_PUBLISH_VERIFY_NOTE] ?? ''),
            ];
            $items[] = $item;
            $out[] = $item;
        }
        // 批量回填会话标记（session_id/session_title）
        $this->attachSessionRefs($out);
        if ($sessionRecall) {
            $out = array_values(array_filter($out, static function (array $it) use ($sessionId): bool {
                return (int)($it['session_id'] ?? 0) === $sessionId;
            }));
            $out = array_slice($out, 0, max(1, $limit));
        }
        return $out;
    }

    /**
     * 批量解析每条产物的来源会话：
     *  - ref_type=session → ref_id 即 session_id
     *  - ref_type=node   → ref_id='run_id:node_key' → chat_session.context_id='flow_run_{run_id}'
     *  - ref_type=task   → task.session_id（缺失回退 instance_session_id）
     *  - manual          → 无
     * 并回填 session_title（chat_session.title）。就地修改 $items。
     */
    public function attachSessionRefs(array &$items): void
    {
        if ($items === []) {
            return;
        }
        $directSession = [];   // deliverable index => session_id
        $runIds = [];          // node 来源 run_id 集合
        $taskIds = [];         // task 来源 task_id 集合
        foreach ($items as $i => &$it) {
            $rt = (string)($it['ref_type'] ?? '');
            $rid = (string)($it['ref_id'] ?? '');
            if ($rt === AgentDeliverable::REF_SESSION && ctype_digit($rid)) {
                $directSession[$i] = (int)$rid;
            } elseif ($rt === AgentDeliverable::REF_NODE) {
                $runId = (int)strstr($rid . ':', ':', true);
                if ($runId > 0) {
                    $runIds[$runId] = true;
                    $it['_run_id'] = $runId;
                }
            } elseif ($rt === AgentDeliverable::REF_TASK && ctype_digit($rid)) {
                $taskIds[(int)$rid] = true;
                $it['_task_id'] = (int)$rid;
            }
        }
        unset($it);

        // node run → session（context_id='flow_run_{rid}'，同 context 取最新）
        $runSession = [];
        if ($runIds !== []) {
            try {
                $ctxIds = array_map(static fn(int $r): string => 'flow_run_' . $r, array_keys($runIds));
                foreach (array_chunk($ctxIds, 50) as $chunk) {
                    $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                        ->reset()->clearQuery()
                        ->where(AgentChatSession::schema_fields_CONTEXT_ID, $chunk, 'IN')
                        ->order(AgentChatSession::schema_fields_SESSION_ID, 'DESC')
                        ->limit(500)
                        ->select()->fetchArray();
                    foreach ((array)$rows as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $ctx = (string)($row[AgentChatSession::schema_fields_CONTEXT_ID] ?? '');
                        $rid = (int)substr($ctx, strlen('flow_run_'));
                        $sid = (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                        if ($rid > 0 && $sid > 0 && !isset($runSession[$rid])) {
                            $runSession[$rid] = $sid;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        // task → session
        $taskSession = [];
        if ($taskIds !== []) {
            try {
                foreach (array_chunk(array_keys($taskIds), 50) as $chunk) {
                    $rows = (clone ObjectManager::getInstance(AgentTask::class))
                        ->reset()->clearQuery()
                        ->where(AgentTask::schema_fields_TASK_ID, $chunk, 'IN')
                        ->limit(200)
                        ->select()->fetchArray();
                    foreach ((array)$rows as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $tid = (int)($row[AgentTask::schema_fields_TASK_ID] ?? 0);
                        $sid = (int)($row[AgentTask::schema_fields_SESSION_ID] ?? 0);
                        if ($sid <= 0) {
                            $sid = (int)($row[AgentTask::schema_fields_INSTANCE_SESSION_ID] ?? 0);
                        }
                        if ($tid > 0 && $sid > 0) {
                            $taskSession[$tid] = $sid;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        // 汇总 session_id 集合 → 批量取标题
        $sidSet = $directSession;
        foreach ($items as $it) {
            if (isset($it['_run_id']) && isset($runSession[$it['_run_id']])) {
                $sidSet[] = $runSession[$it['_run_id']];
            }
            if (isset($it['_task_id']) && isset($taskSession[$it['_task_id']])) {
                $sidSet[] = $taskSession[$it['_task_id']];
            }
        }
        $titles = $this->sessionTitles(array_values(array_unique(array_filter($sidSet, 'is_int'))));

        foreach ($items as $i => &$it) {
            $sid = $directSession[$i] ?? 0;
            if ($sid <= 0 && isset($it['_run_id'])) {
                $sid = (int)($runSession[$it['_run_id']] ?? 0);
            }
            if ($sid <= 0 && isset($it['_task_id'])) {
                $sid = (int)($taskSession[$it['_task_id']] ?? 0);
            }
            // R269：动态解析缺失时回退持久化列（历史行/来源会话已删但列仍有值）
            if ($sid <= 0) {
                $sid = (int)($it['session_id'] ?? 0);
            }
            $it['session_id'] = $sid;
            $it['session_title'] = $sid > 0 ? (string)($titles[$sid] ?? ($it['session_title'] ?? '')) : '';
            unset($it['_run_id'], $it['_task_id']);
        }
        unset($it);
    }

    /** @return array<int,string> session_id => title */
    private function sessionTitles(array $sessionIds): array
    {
        $out = [];
        if ($sessionIds === []) {
            return $out;
        }
        try {
            foreach (array_chunk($sessionIds, 100) as $chunk) {
                $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_SESSION_ID, $chunk, 'IN')
                    ->limit(300)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $sid = (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                    if ($sid > 0) {
                        $out[$sid] = (string)($row[AgentChatSession::schema_fields_TITLE] ?? '');
                    }
                }
            }
        } catch (\Throwable) {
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
        $item = [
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
            'tags' => DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS)),
            'created_time' => (int)$row->getData(AgentDeliverable::schema_fields_CREATED_TIME),
            'updated_time' => (int)$row->getData(AgentDeliverable::schema_fields_UPDATED_TIME),
            'publish_task_id' => (int)$row->getData(AgentDeliverable::schema_fields_PUBLISH_TASK_ID),
            'publish_state' => (string)$row->getData(AgentDeliverable::schema_fields_PUBLISH_STATE),
            'publish_platforms' => (string)$row->getData(AgentDeliverable::schema_fields_PUBLISH_PLATFORMS),
            'publish_note' => (string)$row->getData(AgentDeliverable::schema_fields_PUBLISH_NOTE),
            'publish_verify' => (string)($row->getData(AgentDeliverable::schema_fields_PUBLISH_VERIFY) ?: AgentDeliverable::VERIFY_NONE),
            'publish_verify_note' => (string)$row->getData(AgentDeliverable::schema_fields_PUBLISH_VERIFY_NOTE),
        ];
        $list = [$item];
        $this->attachSessionRefs($list);
        $item = $list[0] + ['session_id' => 0, 'session_title' => ''];
        // 关联文件可预览时给前端 file_url（/deliverable/file?id=N）
        $item['file_url'] = $this->resolveFilePath(
            (int)$item['project_id'],
            (string)$row->getData(AgentDeliverable::schema_fields_PATH)
        ) !== null ? '/agent/api/v1/deliverable/file?id=' . $deliverableId : '';
        return $item;
    }

    /**
     * 产物 path → 真实文件绝对路径。
     * 登记方习惯写项目 workdir 相对路径（如 output/x.mp4、content/y.md），
     * 依次尝试：绝对路径 → {BP}/{workdir}/{path} → {BP}/{path}。
     * 安全收敛：realpath 后必须是 BP 内可读普通文件。
     */
    public function resolveFilePath(int $projectId, string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }
        $bp = defined('BP') ? rtrim((string)BP, '/') . '/' : '';
        if ($bp === '') {
            return null;
        }
        $candidates = [];
        if (str_starts_with($path, '/')) {
            $candidates[] = $path;
        } else {
            if ($projectId > 0) {
                try {
                    $proj = (clone ObjectManager::getInstance(AgentProject::class))
                        ->reset()->clearQuery()
                        ->where(AgentProject::schema_fields_PROJECT_ID, $projectId)
                        ->limit(1)
                        ->find()->fetch();
                    $wd = trim((string)$proj->getData(AgentProject::schema_fields_WORKDIR));
                    if ($wd !== '') {
                        $candidates[] = rtrim($wd, '/') . '/' . $path;
                        if (!str_starts_with($wd, '/')) {
                            $candidates[] = $bp . rtrim($wd, '/') . '/' . $path;
                        }
                    }
                } catch (\Throwable) {
                }
            }
            $candidates[] = $path;               // 相对 CWD（兼容旧数据）
            $candidates[] = $bp . $path;         // 相对站点根
        }
        foreach (array_unique($candidates) as $cand) {
            $real = realpath($cand);
            if ($real !== false && is_file($real) && is_readable($real)
                && str_starts_with($real . '/', $bp)) {
                return $real;
            }
        }
        return null;
    }

    /** 按扩展名给预览/下载挑 MIME（file 端点 inline 用） */
    public static function mimeForPath(string $path): string
    {
        $ext = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon',
            'bmp' => 'image/bmp',
            'avif' => 'image/avif',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg', 'oga' => 'audio/ogg',
            'm4a', 'aac' => 'audio/mp4',
            'flac' => 'audio/flac',
            'opus' => 'audio/ogg',
            'mp4', 'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'mkv' => 'video/x-matroska',
            'avi' => 'video/x-msvideo',
            'pdf' => 'application/pdf',
            'html', 'htm' => 'text/html; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'md', 'markdown' => 'text/markdown; charset=utf-8',
            'txt', 'log' => 'text/plain; charset=utf-8',
            'csv' => 'text/csv; charset=utf-8',
            'xml' => 'application/xml; charset=utf-8',
            'yaml', 'yml' => 'text/yaml; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'js', 'mjs' => 'text/javascript; charset=utf-8',
            'ts', 'tsx', 'jsx', 'vue', 'py', 'php', 'java', 'go', 'rs', 'c', 'h', 'cpp', 'sh', 'sql', 'rb', 'swift', 'kt', 'lua', 'toml', 'ini', 'conf' => 'text/plain; charset=utf-8',
            default => 'application/octet-stream',
        };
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
        // 平台门禁（2026-12-10 用户立法）：publish_platforms 非空时，
        // 每个平台必须有 published/submitted 记录才允许置 published。
        if ($status === AgentDeliverable::STATUS_PUBLISHED) {
            ObjectManager::getInstance(PlatformPublishService::class)->assertGate($deliverableId);
        }
        // 状态机是「已发布」的权威来源：即使角色忘了打标签，published 也自动补
        // 「已发布」标签（提示词仍要求发布节点显式打标签，这里是兜底不是替代）。
        if ($status === AgentDeliverable::STATUS_PUBLISHED) {
            $tags = DeliverableTagCodec::merge(
                DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS)),
                [['label' => '已发布', 'severity' => 'info']]
            );
            $row->setData(AgentDeliverable::schema_fields_TAGS, DeliverableTagCodec::encode($tags));
            // R271：角色若自行置 published，同步把发布状态机收尾为成功
            $row->setData(AgentDeliverable::schema_fields_PUBLISH_STATE, AgentDeliverable::PUBLISH_PUBLISHED);
        }
        return (bool)$row->save();
    }

    /**
     * 标记发布派单已发出（R271）：记录发布任务 id + 状态机 dispatched。
     */
    public function markPublishDispatched(int $deliverableId, int $taskId): void
    {
        if ($deliverableId <= 0) {
            return;
        }
        try {
            $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
                ->find()->fetch();
            if (!$row->getId()) {
                return;
            }
            // 新一轮派单开始：清掉上一轮终态发布标签（失败/成功/部分/阻塞/发布中），
            // 否则「发布失败」会和当前的「发布中」并排显示，用户无法判断到底在发还是已失败。
            $tags = DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS));
            $tags = array_values(array_filter(
                $tags,
                static fn(array $t): bool => !in_array((string)($t['label'] ?? ''), ['已发布', '发布失败', '发布部分', '发布阻塞', '发布中'], true)
            ));
            $row->setData(AgentDeliverable::schema_fields_TAGS, DeliverableTagCodec::encode($tags));
            $row->setData(AgentDeliverable::schema_fields_PUBLISH_TASK_ID, $taskId);
            $row->setData(AgentDeliverable::schema_fields_PUBLISH_STATE, AgentDeliverable::PUBLISH_DISPATCHED);
            $row->setData(AgentDeliverable::schema_fields_PUBLISH_NOTE, '已派单，等待发布者执行');
            $row->setData(AgentDeliverable::schema_fields_UPDATED_TIME, time());
            $row->save();
        } catch (\Throwable) {
        }
    }

    /** 标记发布执行中（R271）：任务转 running 时调用。 */
    public function markPublishRunning(int $deliverableId): void
    {
        if ($deliverableId <= 0) {
            return;
        }
        try {
            (clone ObjectManager::getInstance(AgentDeliverable::class))->getQuery()
                ->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
                ->update([
                    'publish_state' => AgentDeliverable::PUBLISH_RUNNING,
                    'publish_note' => '发布者正在执行发布',
                    'updated_time' => time(),
                ])
                ->fetch();
        } catch (\Throwable) {
        }
    }

    /**
     * 平台级发布标签落写（R272）：把「平台名·状态」标签按平台互斥合并到产物上。
     * 状态取自 DeliverableTagCodec::PLATFORM_STATES，severity 按映射自动定级；
     * $url 非空时作为标签链接值（发布后线上回执，点击可打开）。
     * 派单/执行/终态三处共用同一入口，保证平台标签单线演进：
     *   小红书·发布中 → 小红书·已发布 / 小红书·发布失败。
     */
    public function tagPlatformState(int $deliverableId, string $platform, string $state, string $url = ''): void
    {
        $platform = trim($platform);
        if ($deliverableId <= 0 || $platform === '' || !in_array($state, DeliverableTagCodec::PLATFORM_STATES, true)) {
            return;
        }
        try {
            $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
                ->find()->fetch();
            if (!$row->getId()) {
                return;
            }
            $tag = [
                'label' => DeliverableTagCodec::platformTagLabel($platform, $state),
                'severity' => DeliverableTagCodec::PLATFORM_STATE_SEVERITY[$state] ?? 'info',
            ];
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                $tag['values'] = [['value' => $url, 'kind' => 'url']];
            }
            $tags = DeliverableTagCodec::merge(
                DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS)),
                [$tag]
            );
            $row->setData(AgentDeliverable::schema_fields_TAGS, DeliverableTagCodec::encode($tags));
            $row->setData(AgentDeliverable::schema_fields_UPDATED_TIME, time());
            $row->save();
        } catch (\Throwable) {
        }
    }

    /**
     * 服务端权威回写发布终态（R271）：任务终态时由调度链调用，不依赖角色自觉。
     *  - 成功：publish_state=published + 产物状态置 published + 「已发布」标签
     *  - 失败：publish_state=failed + 失败原因（产物保持原状态，可重试）
     * 若角色已自行回写过 published，不降级。
     */
    public function finalizePublish(int $deliverableId, bool $ok, string $note = ''): void
    {
        if ($deliverableId <= 0) {
            return;
        }
        try {
            $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
                ->find()->fetch();
            if (!$row->getId()) {
                return;
            }
            $curState = (string)$row->getData(AgentDeliverable::schema_fields_PUBLISH_STATE);
            // 角色已回写 published 时不降级（成功终态优先）
            if ($curState === AgentDeliverable::PUBLISH_PUBLISHED && !$ok) {
                return;
            }
            if ($ok) {
                // 2026-12-10：无回执不得记已发布（系统级判据，不靠智能体自觉）。
                // 发布任务的成功契约是「线上可访问 URL 或平台回执 ID」；两者皆无时
                // 只能按失败处理，交给巡检续跑/用户重试，禁止用一句「已完成」换已发布。
                $hasReceipt = preg_match('#https?://\S+#u', $note) === 1
                    || trim((string)$row->getData(AgentDeliverable::schema_fields_URL)) !== '';
                if (!$hasReceipt) {
                    $ok = false;
                    $note = '发布任务结束但无回执证据（无 URL/凭证）' . ($note !== '' ? '：' . $note : '');
                }
            }
            if ($ok) {
                // 平台门禁（2026-12-10）：要求覆盖的平台必须逐个达成，否则按失败记。
                try {
                    ObjectManager::getInstance(PlatformPublishService::class)->assertGate($deliverableId);
                } catch (\Throwable $gateEx) {
                    $ok = false;
                    $note = $gateEx->getMessage();
                }
            }
            if ($ok) {
                $row->setData(AgentDeliverable::schema_fields_PUBLISH_STATE, AgentDeliverable::PUBLISH_PUBLISHED);
                $row->setData(AgentDeliverable::schema_fields_PUBLISH_NOTE, $note !== '' ? $note : '发布成功');
                $row->setData(AgentDeliverable::schema_fields_STATUS, AgentDeliverable::STATUS_PUBLISHED);
                $tags = DeliverableTagCodec::merge(
                    DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS)),
                    [['label' => '已发布', 'severity' => 'info']]
                );
                $row->setData(AgentDeliverable::schema_fields_TAGS, DeliverableTagCodec::encode($tags));
            } else {
                $row->setData(AgentDeliverable::schema_fields_PUBLISH_STATE, AgentDeliverable::PUBLISH_FAILED);
                $row->setData(AgentDeliverable::schema_fields_PUBLISH_NOTE, $note !== '' ? mb_substr($note, 0, 4000) : '发布失败');
                $tags = DeliverableTagCodec::merge(
                    DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS)),
                    [['label' => '发布失败', 'severity' => 'high']]
                );
                $row->setData(AgentDeliverable::schema_fields_TAGS, DeliverableTagCodec::encode($tags));
            }
            $row->setData(AgentDeliverable::schema_fields_UPDATED_TIME, time());
            $row->save();
        } catch (\Throwable) {
        }
    }

    /**
     * 给交付物补标签（发布节点/验收节点使用）。
     * 默认合并；$replace=true 时整体替换（仅用于纠正错误标签）。
     *
     * @param mixed $tags 字符串 / 字符串数组 / [{label,severity}] / 单个对象
     * @return list<array{label:string,severity:string}>|null null=交付物不存在
     */
    public function addTags(int $deliverableId, mixed $tags, bool $replace = false): ?array
    {
        if ($deliverableId <= 0) {
            return null;
        }
        $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
            ->reset()->clearQuery()
            ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)
            ->find()->fetch();
        if (!$row->getId()) {
            return null;
        }
        $incoming = DeliverableTagCodec::normalize($tags);
        $merged = $replace
            ? DeliverableTagCodec::pruneExclusive($incoming)
            : DeliverableTagCodec::merge(
                DeliverableTagCodec::decode($row->getData(AgentDeliverable::schema_fields_TAGS)),
                $incoming
            );
        $row->setData(AgentDeliverable::schema_fields_TAGS, DeliverableTagCodec::encode($merged));
        if (!$row->save()) {
            return null;
        }
        return $merged;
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
