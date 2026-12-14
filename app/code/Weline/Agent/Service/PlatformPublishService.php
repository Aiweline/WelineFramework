<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentDeliverablePlatform;
use Weline\Framework\Manager\ObjectManager;

/**
 * 产物·平台级发布状态服务（2026-12-10 用户立法）
 *
 * 唯一写通道：org.route action=deliverable_platform_set（智能体）/ REST
 * /agent/api/v1/deliverable/platform。记录落在 weline_agent_deliverable_platform，
 * 一个产物一个平台一条权威记录。
 *
 * 门禁（服务端强制，不靠提示词）：产物 publish_platforms 非空时，
 * 置 published / finalizePublish(ok) 前每个平台必须是 published 或 submitted，
 * 否则抛 InvalidArgumentException 并列出缺失平台。
 *
 * 纯函数（normalizePlatform/validateEvidence/isLegalTransition/evaluateGate）
 * 与 DB 操作分离，单测无需数据库。
 */
final class PlatformPublishService
{
    /** 平台状态机（与发布回执 5 种字面一致） */
    public const STATE_PENDING = 'pending';
    public const STATE_PUBLISHING = 'publishing';
    public const STATE_PUBLISHED = 'published';
    public const STATE_SUBMITTED = 'submitted';
    public const STATE_FAILED = 'failed';
    public const STATE_BLOCKED = 'blocked';
    public const STATE_SKIPPED = 'skipped';

    public const STATES = [
        self::STATE_PENDING, self::STATE_PUBLISHING, self::STATE_PUBLISHED,
        self::STATE_SUBMITTED, self::STATE_FAILED, self::STATE_BLOCKED, self::STATE_SKIPPED,
    ];

    /** 门禁视为已达成（有公开链接或已提交审核）的状态 */
    public const GATE_PASS_STATES = [self::STATE_PUBLISHED, self::STATE_SUBMITTED];

    /** 已知平台的规范显示名（大小写归一；未知平台原样保留） */
    private const PLATFORM_CANON = [
        'youtube' => 'YouTube', 'yt' => 'YouTube',
        'tiktok' => 'TikTok', 'douyin' => '抖音',
        'facebook' => 'Facebook', 'fb' => 'Facebook',
        'mastodon' => 'Mastodon', 'x' => 'X', 'twitter' => 'X',
        'pinterest' => 'Pinterest', 'instagram' => 'Instagram', 'ig' => 'Instagram',
        'bluesky' => 'Bluesky', 'bsky' => 'Bluesky',
        'blog' => '博客', 'website' => '官网',
        'xiaohongshu' => '小红书', 'reddit' => 'Reddit', 'linkedin' => 'LinkedIn',
    ];

    /** 合法迁移：from => 允许的 to 列表；'*' 表示任意（首次记录） */
    private const TRANSITIONS = [
        self::STATE_PENDING => [self::STATE_PUBLISHING, self::STATE_SKIPPED, self::STATE_BLOCKED],
        self::STATE_PUBLISHING => [self::STATE_PUBLISHED, self::STATE_SUBMITTED, self::STATE_FAILED, self::STATE_BLOCKED],
        self::STATE_FAILED => [self::STATE_PUBLISHING],
        self::STATE_BLOCKED => [self::STATE_PUBLISHING],
        self::STATE_SUBMITTED => [self::STATE_PUBLISHED, self::STATE_FAILED],
        // published 为终态：只允许核验服务降级为 failed（显式传 force）
        self::STATE_PUBLISHED => [],
        self::STATE_SKIPPED => [self::STATE_PENDING, self::STATE_PUBLISHING],
    ];

    /* ================= 纯函数（可单测） ================= */

    /** 平台名归一：命中别名返回规范显示名，否则原样（trim，最长 40）。 */
    public static function normalizePlatform(string $platform): string
    {
        $platform = trim($platform);
        if ($platform === '') {
            throw new \InvalidArgumentException(__('platform 不能为空'));
        }
        $key = mb_strtolower($platform);
        $canon = self::PLATFORM_CANON[$key] ?? $platform;
        if (mb_strlen($canon) > 40) {
            throw new \InvalidArgumentException(__('platform 过长（最多 40 字符）'));
        }
        return $canon;
    }

    /**
     * 状态↔证据校验（服务端硬规则）：
     * - published / submitted：必须有公开 URL 或平台回执 ID；
     * - failed：必须说明原因；
     * - blocked：必须说明原因 + 用户需做的一步；
     * - pending / publishing / skipped：无强制。
     *
     * @param array{url?:string,receipt_id?:string,reason?:string,user_step?:string} $evidence
     */
    public static function validateEvidence(string $state, array $evidence): void
    {
        if (!in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException(__('非法平台状态：%{1}（可选 %{2}）', [$state, implode('/', self::STATES)]));
        }
        $url = trim((string)($evidence['url'] ?? ''));
        $receipt = trim((string)($evidence['receipt_id'] ?? ''));
        $reason = trim((string)($evidence['reason'] ?? ''));
        $userStep = trim((string)($evidence['user_step'] ?? ''));
        if ($url !== '' && preg_match('#^https?://#i', $url) !== 1) {
            throw new \InvalidArgumentException(__('url 必须是 http(s) 链接'));
        }
        if (($state === self::STATE_PUBLISHED || $state === self::STATE_SUBMITTED) && $url === '' && $receipt === '') {
            throw new \InvalidArgumentException(__('状态 %{1} 必须带 url 或 receipt_id（公开链接/平台回执）', [$state]));
        }
        if ($state === self::STATE_FAILED && $reason === '') {
            throw new \InvalidArgumentException(__('状态 failed 必须说明 reason（失败原因）'));
        }
        if ($state === self::STATE_BLOCKED && ($reason === '' || $userStep === '')) {
            throw new \InvalidArgumentException(__('状态 blocked 必须说明 reason 与 user_step（用户需做的一步）'));
        }
    }

    /** 状态迁移是否合法；$from 为 null/空 表示首次记录。 */
    public static function isLegalTransition(?string $from, string $to, bool $force = false): bool
    {
        if ($force) {
            return true;
        }
        if ($from === null || $from === '') {
            return true;
        }
        if ($from === $to) {
            return true;
        }
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * 门禁判定（纯逻辑）。
     *
     * @param list<string> $required 本次要求覆盖的平台
     * @param array<string,string> $statesByPlatform 平台 => 状态（大小写不敏感匹配）
     * @return array{pass:bool,required:list<string>,missing:list<array{platform:string,state:string}>,summary:string}
     */
    public static function evaluateGate(array $required, array $statesByPlatform): array
    {
        $norm = [];
        foreach ($statesByPlatform as $pl => $st) {
            $norm[mb_strtolower(trim((string)$pl))] = (string)$st;
        }
        $missing = [];
        foreach ($required as $pl) {
            $pl = trim((string)$pl);
            if ($pl === '') {
                continue;
            }
            $st = $norm[mb_strtolower($pl)] ?? '';
            if (!in_array($st, self::GATE_PASS_STATES, true)) {
                $missing[] = ['platform' => $pl, 'state' => $st === '' ? 'missing' : $st];
            }
        }
        return [
            'pass' => $missing === [],
            'required' => array_values(array_filter(array_map('strval', $required), static fn($v) => trim($v) !== '')),
            'missing' => $missing,
            'summary' => $missing === []
                ? __('全部平台已达成（已公开/已提交审核）')
                : __('未达成的平台：%{1}', [implode('、', array_map(static fn($m) => $m['platform'] . '(' . $m['state'] . ')', $missing))]),
        ];
    }

    /* ================= 实例操作（DB） ================= */

    private function deliverables(): DeliverableService
    {
        return ObjectManager::getInstance(DeliverableService::class);
    }

    private function loadDeliverable(int $deliverableId): AgentDeliverable
    {
        $row = ObjectManager::getInstance(AgentDeliverable::class);
        $row->clear()->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $deliverableId)->find()->fetch();
        if (!$row->getId()) {
            throw new \InvalidArgumentException(__('产物不存在：#%{1}', [$deliverableId]));
        }
        return $row;
    }

    /**
     * 写一个平台的状态（唯一写通道）。
     *
     * @param array{url?:string,receipt_id?:string,reason?:string,user_step?:string,task_id?:int,updated_by?:string} $evidence
     * @return array{deliverable_id:int,platform:string,state:string,previous:string,url:string,receipt_id:string,reason:string,user_step:string}
     */
    public function setState(int $deliverableId, string $platform, string $state, array $evidence = [], bool $force = false): array
    {
        if ($deliverableId <= 0) {
            throw new \InvalidArgumentException(__('deliverable_id 无效'));
        }
        $platform = self::normalizePlatform($platform);
        $state = mb_strtolower(trim($state));
        self::validateEvidence($state, $evidence);
        $this->loadDeliverable($deliverableId);

        $row = ObjectManager::getInstance(AgentDeliverablePlatform::class);
        $row->clear()
            ->where(AgentDeliverablePlatform::schema_fields_DELIVERABLE_ID, $deliverableId)
            ->where(AgentDeliverablePlatform::schema_fields_PLATFORM, $platform)
            ->find()->fetch();
        $previous = $row->getId() ? (string)$row->getData(AgentDeliverablePlatform::schema_fields_STATE) : '';
        if (!self::isLegalTransition($previous ?: null, $state, $force)) {
            throw new \InvalidArgumentException(__('平台 %{1} 不允许从 %{2} 变为 %{3}（需先回到 publishing）', [$platform, $previous, $state]));
        }

        $now = time();
        $row->setData(AgentDeliverablePlatform::schema_fields_DELIVERABLE_ID, $deliverableId);
        $row->setData(AgentDeliverablePlatform::schema_fields_PLATFORM, $platform);
        $row->setData(AgentDeliverablePlatform::schema_fields_STATE, $state);
        $row->setData(AgentDeliverablePlatform::schema_fields_URL, trim((string)($evidence['url'] ?? '')));
        $row->setData(AgentDeliverablePlatform::schema_fields_RECEIPT_ID, trim((string)($evidence['receipt_id'] ?? '')));
        $row->setData(AgentDeliverablePlatform::schema_fields_REASON, trim((string)($evidence['reason'] ?? '')));
        $row->setData(AgentDeliverablePlatform::schema_fields_USER_STEP, trim((string)($evidence['user_step'] ?? '')));
        $row->setData(AgentDeliverablePlatform::schema_fields_TASK_ID, (int)($evidence['task_id'] ?? 0));
        $row->setData(AgentDeliverablePlatform::schema_fields_UPDATED_BY, mb_substr(trim((string)($evidence['updated_by'] ?? '')), 0, 100));
        $row->setData(AgentDeliverablePlatform::schema_fields_UPDATED_AT, $now);
        if (!$row->getId()) {
            $row->setData(AgentDeliverablePlatform::schema_fields_CREATED_AT, $now);
        }
        $row->save();

        // 派生展示标签（标签永远由记录决定，智能体不用手写）：审核中补充到平台状态表
        $tagState = self::tagStateFor($state);
        if ($tagState !== null) {
            $this->deliverables()->tagPlatformState($deliverableId, $platform, $tagState, trim((string)($evidence['url'] ?? '')));
        }

        return [
            'deliverable_id' => $deliverableId,
            'platform' => $platform,
            'state' => $state,
            'previous' => $previous,
            'url' => trim((string)($evidence['url'] ?? '')),
            'receipt_id' => trim((string)($evidence['receipt_id'] ?? '')),
            'reason' => trim((string)($evidence['reason'] ?? '')),
            'user_step' => trim((string)($evidence['user_step'] ?? '')),
        ];
    }

    /** 平台状态 → 标签状态（null=不写标签） */
    public static function tagStateFor(string $state): ?string
    {
        return match ($state) {
            self::STATE_PUBLISHING => '发布中',
            self::STATE_PUBLISHED => '已发布',
            self::STATE_SUBMITTED => '审核中',
            self::STATE_FAILED, self::STATE_BLOCKED => '发布失败',
            default => null,
        };
    }

    /** @return list<array<string,mixed>> 该产物的全部平台记录 */
    public function listFor(int $deliverableId): array
    {
        if ($deliverableId <= 0) {
            return [];
        }
        $rows = (clone ObjectManager::getInstance(AgentDeliverablePlatform::class))
            ->reset()->clearQuery()
            ->where(AgentDeliverablePlatform::schema_fields_DELIVERABLE_ID, $deliverableId)
            ->order(AgentDeliverablePlatform::schema_fields_RECORD_ID, 'ASC')
            ->limit(100)
            ->select()->fetchArray();
        $out = [];
        foreach ((array)$rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $out[] = [
                'platform' => (string)($r[AgentDeliverablePlatform::schema_fields_PLATFORM] ?? ''),
                'state' => (string)($r[AgentDeliverablePlatform::schema_fields_STATE] ?? ''),
                'url' => (string)($r[AgentDeliverablePlatform::schema_fields_URL] ?? ''),
                'receipt_id' => (string)($r[AgentDeliverablePlatform::schema_fields_RECEIPT_ID] ?? ''),
                'reason' => (string)($r[AgentDeliverablePlatform::schema_fields_REASON] ?? ''),
                'user_step' => (string)($r[AgentDeliverablePlatform::schema_fields_USER_STEP] ?? ''),
                'updated_at' => (int)($r[AgentDeliverablePlatform::schema_fields_UPDATED_AT] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * 设定本次发布要求覆盖的平台（落 deliverable.publish_platforms）。
     *
     * @param list<string> $platforms
     * @return list<string>
     */
    public function requirePlatforms(int $deliverableId, array $platforms): array
    {
        $row = $this->loadDeliverable($deliverableId);
        $norm = [];
        foreach ($platforms as $pl) {
            $pl = trim((string)$pl);
            if ($pl === '') {
                continue;
            }
            $norm[mb_strtolower($pl)] = self::normalizePlatform($pl);
        }
        $list = array_values($norm);
        $row->setData(AgentDeliverable::schema_fields_PUBLISH_PLATFORMS, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $row->setData(AgentDeliverable::schema_fields_UPDATED_TIME, time());
        $row->save();
        return $list;
    }

    /** @return list<string> 本次发布要求的平台清单 */
    public function requiredPlatforms(int $deliverableId): array
    {
        $row = $this->loadDeliverable($deliverableId);
        $raw = (string)$row->getData(AgentDeliverable::schema_fields_PUBLISH_PLATFORMS);
        $arr = $raw !== '' ? json_decode($raw, true) : [];
        return is_array($arr) ? array_values(array_map('strval', $arr)) : [];
    }

    /**
     * 门禁判定（DB）：返回 evaluateGate 结果。
     *
     * @return array{pass:bool,required:list<string>,missing:list<array{platform:string,state:string}>,summary:string}
     */
    public function gate(int $deliverableId): array
    {
        $required = $this->requiredPlatforms($deliverableId);
        $states = [];
        foreach ($this->listFor($deliverableId) as $rec) {
            $states[(string)$rec['platform']] = (string)$rec['state'];
        }
        return self::evaluateGate($required, $states);
    }

    /**
     * 门禁硬闸：不通过抛异常（带缺失平台清单），供 setStatus(published)/finalizePublish 调用。
     *
     * @throws \InvalidArgumentException
     */
    public function assertGate(int $deliverableId): void
    {
        $gate = $this->gate($deliverableId);
        if (!$gate['pass']) {
            throw new \InvalidArgumentException(__('平台发布门禁未通过：%{1}', [$gate['summary']]));
        }
    }

    /**
     * 批量取多个产物的平台记录（列表页一次查询，避免 N+1）。
     *
     * @param list<int> $deliverableIds
     * @return array<int,list<array<string,mixed>>> deliverable_id => records
     */
    public function listForMany(array $deliverableIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deliverableIds), static fn($v) => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = (clone ObjectManager::getInstance(AgentDeliverablePlatform::class))
            ->reset()->clearQuery()
            ->where(AgentDeliverablePlatform::schema_fields_DELIVERABLE_ID, $ids, 'IN')
            ->limit(count($ids) * 100)
            ->select()->fetchArray();
        $out = [];
        foreach ((array)$rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $id = (int)($r[AgentDeliverablePlatform::schema_fields_DELIVERABLE_ID] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[$id][] = [
                'platform' => (string)($r[AgentDeliverablePlatform::schema_fields_PLATFORM] ?? ''),
                'state' => (string)($r[AgentDeliverablePlatform::schema_fields_STATE] ?? ''),
                'url' => (string)($r[AgentDeliverablePlatform::schema_fields_URL] ?? ''),
                'reason' => (string)($r[AgentDeliverablePlatform::schema_fields_REASON] ?? ''),
                'user_step' => (string)($r[AgentDeliverablePlatform::schema_fields_USER_STEP] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * 发布摘要（服务端派生，不依赖智能体写标签）：发布态 + 平台达成数 + 门禁。
     *
     * @param array<string,mixed> $deliverable 产物行（含 publish_state/publish_platforms）
     * @param list<array<string,mixed>> $records 该产物的平台记录
     * @return array{state:string,label:string,reached:int,total:int,gate_pass:bool,missing:list<string>}
     */
    public static function summarize(array $deliverable, array $records): array
    {
        $pubState = (string)($deliverable['publish_state'] ?? 'idle');
        $requiredRaw = (string)($deliverable['publish_platforms'] ?? '');
        $required = $requiredRaw !== '' ? (json_decode($requiredRaw, true) ?: []) : [];
        $states = [];
        foreach ($records as $rec) {
            $states[(string)($rec['platform'] ?? '')] = (string)($rec['state'] ?? '');
        }
        $gate = self::evaluateGate(is_array($required) ? array_map('strval', $required) : [], $states);
        $lower = array_change_key_case($states, CASE_LOWER);
        $reached = 0;
        foreach ($gate['required'] as $pl) {
            if (in_array($lower[mb_strtolower($pl)] ?? '', self::GATE_PASS_STATES, true)) {
                $reached++;
            }
        }
        $label = match ($pubState) {
            'dispatched' => '发布中（排队）',
            'running' => '发布中',
            'published' => '已发布',
            'failed' => '发布失败',
            default => $records !== [] ? '待发布' : '',
        };
        return [
            'state' => $pubState,
            'label' => $label,
            'reached' => $reached,
            'total' => count($gate['required']),
            'gate_pass' => $gate['pass'],
            'missing' => array_map(static fn($mm) => (string)($mm['platform'] ?? ''), $gate['missing']),
        ];
    }
}
