<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Service\DeliverablePublishService;
use Weline\Agent\Service\DeliverableService;
use Weline\Agent\Service\DeliverableTagCodec;
use Weline\Agent\Service\PlatformPublishService;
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
        $status = trim((string)$this->request->getQuery('status', ''));
        $q = trim((string)$this->request->getQuery('q', ''));
        $sessionId = (int)$this->request->getQuery('session_id', 0);
        $svc = ObjectManager::getInstance(DeliverableService::class);
        // BUG-302：计数专用轻量通道——前端徽标只需一个数字，
        // 此前拉 326KB 全条目载荷（200 条×内联 content）只为 length。
        if ((int)$this->request->getQuery('count_only', 0) === 1) {
            return $this->fetchJson([
                'success' => true,
                'data' => ['count' => $svc->countByStatus($status, $projectId, (int)$this->request->getQuery('session_id', 0))],
            ]);
        }
        // project_id 缺省 = 全项目聚合（产出页默认视图）；>0 = 单项目过滤
        // q = 名称/路径/链接/类型模糊搜索；session_id = 会话产物召回
        // BUG-302：列表语义正文不出载荷（withContent=false 现为默认）——
        // 预览展开走 detail 端点按需取全量，列表从未消费 content 字段。
        // BUG-326（2026-12-03 R200）：before_id 游标翻页 + limit 尊重调用方——
        // 原实现硬编码 200 且无游标，377 件存量下最老 200+ 件零入口静默截肢。
        // has_more 由「本页拉满」推断（末页不足 limit 即假），无需 count 全表。
        $limit = max(1, min(200, (int)$this->request->getQuery('limit', 100)));
        $beforeId = max(0, (int)$this->request->getQuery('before_id', 0));
        $list = $projectId > 0
            ? $svc->listByProject($projectId, $status, $limit, $q, $sessionId, false, $beforeId)
            : $svc->listAll($status, $limit, $q, $sessionId, false, $beforeId);
        // 服务端派生发布摘要（不依赖智能体写标签）：发布态 + 平台达成/门禁。
        // 一次 IN 查询取全页平台记录，避免 N+1。
        try {
            $platformSvc = ObjectManager::getInstance(PlatformPublishService::class);
            $recordsById = $platformSvc->listForMany(array_map(static fn($r) => (int)($r['deliverable_id'] ?? 0), $list));
            foreach ($list as &$row) {
                $row['publish_summary'] = PlatformPublishService::summarize($row, $recordsById[(int)($row['deliverable_id'] ?? 0)] ?? []);
            }
            unset($row);
        } catch (\Throwable) {
        }
        return $this->fetchJson([
            'success' => true,
            'data' => [
                'list' => $list,
                'has_more' => count($list) >= $limit,
            ],
        ]);
    }

    /** BUG-85：content 直通 Postgres text 列无上限是 BUG-78 同族资源杠杆——
     *  交付物正文是 markdown 文本，512KB 对任何真实文档都过量。 */
    private const MAX_CONTENT_BYTES = 524288;

    public function postSave()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        if (!is_array($data)) {
            return $this->fetchJson(['success' => false, 'msg' => __('请求体非法')]);
        }
        // BUG-85：超限明确拒绝而非静默截断——用户必须知道内容没进去，
        // 静默截断的「半个文档落库」比拒绝更糟糕（谎言式 UI 同族）。
        if (isset($data['content']) && strlen((string)$data['content']) > self::MAX_CONTENT_BYTES) {
            return $this->fetchJson(['success' => false, 'msg' => __('正文内容超过 512KB 上限，请拆分为多个交付物或使用文件路径关联')]);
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
                    $value = (string)$data[$field];
                    // BUG-85：更新路径此前绕过 STATUSES 白名单（注册路径有归一），
                    // 任意字符串可落库成永不匹配任何筛选器的幽灵状态。
                    // BUG-199：非法 status 静默降级 draft 是谎言式成功（用户传 approved 落库变 draft），
                    // 修正为显式拒绝——白名单语义归一化不等于吞掉输入错误
                    if ($field === 'status' && !in_array($value, DeliverableService::statuses(), true)) {
                        return $this->fetchJson(['success' => false, 'msg' => __('无效的状态值「%{1}」，可选：%{2}', [$value, implode('、', DeliverableService::statuses())])]);
                    }
                    $row->setData(constant($const), $value);
                }
            }
            if (array_key_exists('tags', $data)) {
                $row->setData(
                    AgentDeliverable::schema_fields_TAGS,
                    DeliverableTagCodec::encode($data['tags'])
                );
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
            'tags' => $data['tags'] ?? null,
        ]);
        if ($d === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('登记失败：project_id/name 必填')]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['deliverable_id' => (int)$d->getId()]]);
    }

    /**
     * GET /agent/api/v1/deliverable/detail?id=N
     * 产出物详情（REQ-076）：list 轻量不含正文，点开后端按需取全量（content/url/path/version）。
     */
    public function getDetail()
    {
        $id = (int)$this->request->getQuery('id', 0);
        $svc = ObjectManager::getInstance(DeliverableService::class);
        $item = $svc->getById($id);
        if ($item === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('产出物不存在')]);
        }
        // 补孤儿来源字段（getById 面向工具调用不含 origin_*）
        $row = ObjectManager::getInstance(AgentDeliverable::class)
            ->clearData()->load($id)->fetch();
        if ($row->getId()) {
            $item['origin_type'] = (string)$row->getData(AgentDeliverable::schema_fields_ORIGIN_TYPE);
            $item['origin_label'] = (string)$row->getData(AgentDeliverable::schema_fields_ORIGIN_LABEL);
            $item['origin_deleted_at'] = (int)$row->getData(AgentDeliverable::schema_fields_ORIGIN_DELETED_AT);
        }
        try {
            $platformSvc = ObjectManager::getInstance(PlatformPublishService::class);
            $item['platforms'] = $platformSvc->listFor($id);
            $item['publish_summary'] = PlatformPublishService::summarize($item, $item['platforms']);
        } catch (\Throwable) {
        }
        return $this->fetchJson(['success' => true, 'data' => $item]);
    }

    /**
     * GET /agent/api/v1/deliverable/file?id=N
     * 产出物关联文件内联预览：workdir 相对路径解析 + 按扩展名 MIME，
     * Content-Disposition: inline（图片/音视频/PDF/文本可直接在页面内渲染）。
     * 安全：与 download 同口径 realpath+BP 收敛；html 类文件前端须 sandbox iframe。
     */
    public function getFile()
    {
        $id = (int)$this->request->getQuery('id', 0);
        $svc = ObjectManager::getInstance(DeliverableService::class);
        $item = $svc->getById($id);
        if ($item === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('产出物不存在')]);
        }
        $real = $svc->resolveFilePath((int)$item['project_id'], (string)($item['path'] ?? ''));
        if ($real === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('关联文件不存在或不可访问')]);
        }
        $body = @file_get_contents($real);
        if ($body === false) {
            return $this->fetchJson(['success' => false, 'msg' => __('文件读取失败')]);
        }
        $response = $this->request->getResponse();
        $response->setHttpResponseCode(200);
        $response->setHeader('Content-Type', DeliverableService::mimeForPath($real));
        $safeName = preg_replace('/[^\x20-\x7e]/', '_', basename($real)) ?: 'file';
        $response->setHeader(
            'Content-Disposition',
            'inline; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode(basename($real))
        );
        $response->setHeader('Content-Length', (string)strlen($body));
        $response->setHeader('Cache-Control', 'private, max-age=300');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        // SVG/HTML 可内嵌脚本——服务端再加一层 CSP 收紧（iframe sandbox 之外的兜底）
        $ext = strtolower((string)pathinfo($real, PATHINFO_EXTENSION));
        if (in_array($ext, ['svg', 'html', 'htm'], true)) {
            $response->setHeader('Content-Security-Policy', "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'");
        }
        return $body;
    }

    /**
     * GET /agent/api/v1/deliverable/download?id=N
     * 产出物下载（REQ-076）：有正文→.md 文件落盘；无正文有 path→限 BP 内可读文件原样下载；
     * 两者皆无→404。文件名 RFC5987 编码兼容中文名。
     */
    public function getDownload()
    {
        $id = (int)$this->request->getQuery('id', 0);
        $model = ObjectManager::getInstance(AgentDeliverable::class);
        $row = $model->clearData()->load($id)->fetch();
        if (!$row->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('产出物不存在')]);
        }
        $name = trim((string)$row->getData(AgentDeliverable::schema_fields_NAME));
        $version = trim((string)$row->getData(AgentDeliverable::schema_fields_VERSION));
        $content = (string)$row->getData(AgentDeliverable::schema_fields_CONTENT);
        $path = trim((string)$row->getData(AgentDeliverable::schema_fields_PATH));
        // 文件名安全化：剥路径分隔与控制字符，中文名走 RFC5987 filename*
        $safe = preg_replace('/[\\\\\/\x00-\x1f\x7f]+/u', '_', $name !== '' ? $name : ('deliverable-' . $id));
        $verSuffix = $version !== '' ? '-v' . preg_replace('/^v/i', '', $version) : '';

        $body = null;
        $filename = '';
        $mime = 'text/markdown; charset=utf-8';
        if (trim($content) !== '') {
            $body = $content;
            $filename = $safe . $verSuffix . '.md';
        } elseif ($path !== '') {
            // path 下载安全收敛：workdir 相对路径解析 + realpath 后必须 BP 内可读文件
            $svc = ObjectManager::getInstance(DeliverableService::class);
            $real = $svc->resolveFilePath((int)$row->getData(AgentDeliverable::schema_fields_PROJECT_ID), $path);
            if ($real === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('文件不可下载（路径不存在或越出站点目录）')]);
            }
            $body = file_get_contents($real);
            if ($body === false) {
                return $this->fetchJson(['success' => false, 'msg' => __('文件读取失败')]);
            }
            $filename = $safe . $verSuffix . '-' . basename($real);
            $mime = 'application/octet-stream';
        } else {
            return $this->fetchJson(['success' => false, 'msg' => __('该产出物无正文内容也无关联文件，无法下载')]);
        }

        $response = $this->request->getResponse();
        $response->setHttpResponseCode(200);
        $response->setHeader('Content-Type', $mime);
        $response->setHeader(
            'Content-Disposition',
            'attachment; filename="download.md"; filename*=UTF-8\'\'' . rawurlencode($filename)
        );
        $response->setHeader('Content-Length', (string)strlen($body));
        $response->setHeader('Cache-Control', 'no-store, max-age=0');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        return $body;
    }

    /**
     * POST /agent/api/v1/deliverable/tag
     * {deliverable_id, tags?:[], tag?:string, severity?:string, tag_values?:[], replace?:bool}
     * 人工/API 补标签；默认合并。标签可带数组值 values（如发布链接），有值可直接访问。
     */
    public function postTag()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $id = (int)($data['deliverable_id'] ?? 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物 ID 无效')]);
        }
        $tags = DeliverableTagCodec::normalize($data['tags'] ?? null);
        $single = trim((string)($data['tag'] ?? ''));
        if ($single !== '') {
            $severity = mb_strtolower(trim((string)($data['severity'] ?? '')));
            $entry = [
                'label' => $single,
                'severity' => $severity !== '' ? $severity : DeliverableTagCodec::DEFAULT_SEVERITY,
            ];
            $values = $data['tag_values'] ?? $data['values'] ?? null;
            if ($values !== null) {
                $entry['values'] = $values;
            }
            $tags = DeliverableTagCodec::merge($tags, [$entry]);
        }
        if ($tags === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('请提供 tags 或 tag（可带 tag_values 数组值，如社媒链接）')]);
        }
        $merged = ObjectManager::getInstance(DeliverableService::class)
            ->addTags($id, $tags, !empty($data['replace']));
        if ($merged === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物不存在或标签保存失败')]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['deliverable_id' => $id, 'tags' => $merged]]);
    }

    public function postStatus()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $id = (int)($data['deliverable_id'] ?? 0);
        $status = trim((string)($data['status'] ?? ''));
        // BUG-199：「更新失败」四字无原因用户无从自救——显式分流三类失败语义
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物 ID 无效')]);
        }
        if (!in_array($status, DeliverableService::statuses(), true)) {
            return $this->fetchJson(['success' => false, 'msg' => __('无效的状态值「%{1}」，可选：%{2}', [$status, implode('、', DeliverableService::statuses())])]);
        }
        try {
            $ok = ObjectManager::getInstance(DeliverableService::class)->setStatus($id, $status);
        } catch (\InvalidArgumentException $e) {
            // 平台门禁等业务拒绝：JSON 明说缺什么，而不是 422 错误页
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        }
        return $this->fetchJson(['success' => $ok, 'msg' => $ok ? __('已更新') : __('交付物不存在或已被删除')]);
    }

    /**
     * POST /agent/api/v1/deliverable/publish  {deliverable_id, project_id?, instruction?}
     * R269（2026-12-04 用户需求）：未发布产物一键发布——@ 派单给来源智能体会话所在角色，
     * 由该角色真实发布到线上并回写产物状态（published + 回执链接）。queue 投递秒回。
     */
    public function postPublish()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $id = (int)($data['deliverable_id'] ?? 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物 ID 无效')]);
        }
        $projectId = (int)($data['project_id'] ?? 0);
        $instruction = (string)($data['instruction'] ?? '');
        // R272：平台定向发布（产物面板平台标签点击加发）
        $platform = trim((string)($data['platform'] ?? ''));
        try {
            $res = ObjectManager::getInstance(DeliverablePublishService::class)
                ->publish($id, $projectId, $instruction, $platform);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('发布派单失败：%{1}', [$e->getMessage()])]);
        }
        if (!($res['success'] ?? false)) {
            return $this->fetchJson([
                'success' => false,
                'msg' => (string)($res['msg'] ?? __('发布派单失败')),
                'error' => (string)($res['error'] ?? ''),
            ]);
        }
        return $this->fetchJson([
            'success' => true,
            'msg' => (string)($res['msg'] ?? __('已派单发布')),
            'data' => [
                'task_id' => (int)($res['task_id'] ?? 0),
                'delivery' => (string)($res['delivery'] ?? ''),
                'session_id' => (int)($res['session_id'] ?? 0),
                'role_code' => (string)($res['role_code'] ?? ''),
            ],
        ]);
    }

    /**
     * POST /agent/api/v1/deliverable/platform
     * {deliverable_id, platform, state, url?, receipt_id?, reason?, user_step?}
     * 平台级发布状态登记（与 org.route deliverable_platform_set 同一服务层）。
     */
    public function postPlatform()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $id = (int)($data['deliverable_id'] ?? 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物 ID 无效')]);
        }
        try {
            $res = ObjectManager::getInstance(PlatformPublishService::class)->setState(
                $id,
                (string)($data['platform'] ?? ''),
                (string)($data['state'] ?? $data['platform_state'] ?? ''),
                [
                    'url' => (string)($data['url'] ?? ''),
                    'receipt_id' => (string)($data['receipt_id'] ?? ''),
                    'reason' => (string)($data['reason'] ?? ''),
                    'user_step' => (string)($data['user_step'] ?? ''),
                ]
            );
        } catch (\InvalidArgumentException $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('平台状态写入失败：%{1}', [$e->getMessage()])]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('平台状态已登记'), 'data' => $res]);
    }

    /**
     * GET /agent/api/v1/deliverable/platform-list?id=
     * 平台发布矩阵 + 当前门禁判定。
     */
    public function getPlatformList()
    {
        $id = (int)$this->request->getQuery('id', 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物 ID 无效')]);
        }
        $svc = ObjectManager::getInstance(PlatformPublishService::class);
        return $this->fetchJson(['success' => true, 'data' => [
            'deliverable_id' => $id,
            'platforms' => $svc->listFor($id),
            'gate' => $svc->gate($id),
        ]]);
    }

    /**
     * GET /agent/api/v1/deliverable/publish-gate?id=
     * 发布门禁判定：pass 才允许把产物置 published。
     */
    public function getPublishGate()
    {
        $id = (int)$this->request->getQuery('id', 0);
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物 ID 无效')]);
        }
        return $this->fetchJson(['success' => true, 'data' => ObjectManager::getInstance(PlatformPublishService::class)->gate($id)]);
    }

    /**
     * POST /agent/api/v1/deliverable/platform-require
     * {deliverable_id, platforms:[...]} 登记本次发布要求覆盖的平台。
     */
    public function postPlatformRequire()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $id = (int)($data['deliverable_id'] ?? 0);
        $platforms = is_array($data['platforms'] ?? null) ? $data['platforms'] : [];
        if ($id <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('交付物 ID 无效')]);
        }
        if ($platforms === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('platforms 不能为空')]);
        }
        try {
            $list = ObjectManager::getInstance(PlatformPublishService::class)->requirePlatforms($id, $platforms);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('已登记发布平台清单'), 'data' => ['required_platforms' => $list]]);
    }
}
