<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Controller\Backend;

use Weline\FpcWarm\Model\FpcWarmJob;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmGrantService;
use Weline\FpcWarm\Service\FpcWarmReplicationService;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Manager\MessageManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\SchedulerSystem;

/**
 * FPC 协助预热后台：两个 Tab。
 *  Tab1 让别人协助预热 —— 选站点/域名，生成 token+同步地址
 *  Tab2 帮别人预热     —— 填 token 登记，立即/中断预热，看本地与线上进度
 */
#[Acl('Weline_FpcWarm::fpc_warm', 'FPC 协助预热', 'fire', 'FPC 协助预热管理', 'Weline_Backend::system')]
class FpcWarm extends BackendController
{
    public function __construct(
        private readonly FpcWarmGrantService $grantService,
        private readonly FpcWarmAssistService $assistService,
        private readonly FpcWarmReplicationService $replicationService,
    ) {
    }

    #[Acl('Weline_FpcWarm::fpc_warm_index', '查看协助预热', 'fire', '查看两个 Tab')]
    public function index(): string
    {
        return $this->getIndex();
    }

    #[Acl('Weline_FpcWarm::fpc_warm_index', '查看协助预热', 'fire', '查看两个 Tab')]
    public function getIndex(): string
    {
        $tab = (string)($this->request->getParam('tab') ?: 'assist');
        $this->assign('activeTab', \in_array($tab, ['grant', 'assist'], true) ? $tab : 'assist');
        $this->assign('grants', $this->grantService->listAll(100));
        $this->assign('assists', $this->withJobs($this->assistService->listAll(100)));
        $this->assign('websites', $this->websiteOptions());
        $this->assign('syncUrl', $this->defaultSyncUrl());
        $this->assign('baseUrl', $this->_url->getBackendUrl('fpcwarm/backend/fpcwarm'));
        $this->assign('issuedGrant', $this->pullIssuedGrant());

        return (string)$this->fetch();
    }

    /** Tab1：生成授权。完整 token 密封保存，列表可再复制。 */
    #[Acl('Weline_FpcWarm::fpc_warm_grant_create', '生成协助授权', 'store', '生成 token 与同步地址')]
    public function postCreateGrant(): string
    {
        $post = (array)$this->request->getPost();
        $websiteCode = \trim((string)($post['website_code'] ?? ''));
        $domains = \array_values(\array_filter(\array_map('strval', (array)($post['domains'] ?? []))));
        $modes = \array_values(\array_filter(\array_map('strval', (array)($post['modes'] ?? [])), static fn (string $m): bool => $m !== ''));
        if ($modes === []) {
            $modes = ['online'];
        }
        $origin = '';
        foreach ($this->websiteOptions() as $w) {
            if ($w['code'] === $websiteCode) {
                $origin = $w['url'];
                break;
            }
        }
        $result = $this->grantService->create($websiteCode, $origin, $domains, $this->defaultSyncUrl(), $modes);
        if (empty($result['ok'])) {
            MessageManager::error((string)__('生成失败：%{1}', [(string)($result['reason'] ?? '')]));
        } else {
            $this->stashIssuedGrant($result, '已生成', $websiteCode);
            MessageManager::success((string)__('授权已生成，请复制同步地址与完整 token；之后也可在授权列表再次复制。'));
        }

        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'grant']));

        return '';
    }

    #[Acl('Weline_FpcWarm::fpc_warm_grant_rotate', '轮换 token', 'store', '作废旧 token 并签发新的')]
    public function postRotateGrant(): string
    {
        $grantId = (int)($this->request->getPost('grant_id') ?? 0);
        $result = $this->grantService->rotate($grantId);
        if (empty($result['ok'])) {
            MessageManager::error((string)__('轮换失败。'));
        } else {
            $this->stashIssuedGrant($result, '已轮换');
            MessageManager::success((string)__('已轮换，旧 token 立即失效。请复制新的完整 token；之后也可在授权列表再次复制。'));
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'grant']));

        return '';
    }

    #[Acl('Weline_FpcWarm::fpc_warm_grant_revoke', '停用授权', 'store', '停用协助授权')]
    public function postRevokeGrant(): string
    {
        $grantId = (int)($this->request->getPost('grant_id') ?? 0);
        MessageManager::success($this->grantService->revoke($grantId) ? (string)__('已停用。') : (string)__('未找到授权。'));
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'grant']));

        return '';
    }

    #[Acl('Weline_FpcWarm::fpc_warm_grant_delete', '删除授权', 'store', '删除协助授权并通知协助方')]
    public function postDeleteGrant(): string
    {
        $grantId = (int)($this->request->getPost('grant_id') ?? 0);
        $result = $this->grantService->delete($grantId);
        if (empty($result['ok'])) {
            MessageManager::error((string)__('未找到授权。'));
        } else {
            $notified = $this->assistService->markOriginDeletedByTokenHash((string)($result['token_hash'] ?? ''));
            MessageManager::success($notified > 0
                ? (string)__('已删除。协助方登记已标记为被协助方已删除，将停止预热。')
                : (string)__('已删除。协助方下次查看同步端点时会得知原站已删除，并不再尝试预热。'));
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'grant']));

        return '';
    }

    /** Tab2 第一步：只填地址+token，拉取线上站点身份（弹窗第二步用）。 */
    public function postPreviewAssist(): string
    {
        $post = (array)$this->request->getPost();
        $res = $this->assistService->preview(
            \trim((string)($post['sync_url'] ?? '')),
            \trim((string)($post['token'] ?? '')),
            \trim((string)($post['sync_host'] ?? ''))
        );

        return \json_encode($res, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /** Tab2 第二步：确认域名与模式后保存（身份仍由线上回告，不允许自报）。 */
    #[Acl('Weline_FpcWarm::fpc_warm_assist_register', '登记协助预热', 'store', '填 token 登记目标站')]
    public function postRegisterAssist(): string
    {
        $post = (array)$this->request->getPost();
        $syncUrl = \trim((string)($post['sync_url'] ?? ''));
        $token = \trim((string)($post['token'] ?? ''));
        $domains = \array_values(\array_filter(\array_map('strval', (array)($post['domains'] ?? []))));
        $mode = \trim((string)($post['mode'] ?? ''));
        if ($syncUrl === '' || $token === '') {
            MessageManager::error((string)__('同步地址和 token 必填。'));
            $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

            return '';
        }
        $result = $this->assistService->registerFromToken($syncUrl, $token);
        if (empty($result['ok'])) {
            MessageManager::error((string)__('登记失败：%{1}', [(string)($result['reason'] ?? '')]));
        } else {
            $sshTarget = \trim((string)($post['ssh_target'] ?? ''));
            $this->assistService->applySelection((int)$result['assist_id'], $domains, $mode, $sshTarget);
            MessageManager::success((string)__('已登记：%{1}', [
                (string)($result['identity']['website_code'] ?? ''),
            ]));
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    /** 实时进度 SSE：前端点“预热”后即时刷新列表状态/渲染进度。 */
    #[Acl('Weline_FpcWarm::fpc_warm_index', '查看协助预热', 'fire', '查看协助预热进度')]
    public function getProgressStream(): void
    {
        $sse = new \Weline\Framework\Http\Sse\SseWriter();
        $sse->start();
        $started = \time();
        // 最长 10 分钟；前端断线会自动重连。
        while ($sse->isAlive() && (\time() - $started) < 600) {
            $rows = $this->withJobs($this->assistService->listAll(100));
            $payload = [];
            foreach ($rows as $a) {
                $last = $a['jobs'][0] ?? null;
                $payload[] = [
                    'assist_id' => (int)$a['assist_id'],
                    'status' => (string)$a['status'],
                    'force_active' => !empty($a['force_active']),
                    'outbox_pending' => (int)($a['outbox_pending'] ?? 0),
                    'failed_pending' => (int)($a['failed_pending'] ?? 0),
                    'last_push_reason' => (string)($a['last_push_reason'] ?? ''),
                    'job' => $last ? [
                        'status' => (string)($last['status'] ?? ''),
                        'deploy_id' => (string)($last['deploy_id'] ?? ''),
                        'total' => (int)($last['total'] ?? 0),
                        'rendered' => (int)($last['rendered'] ?? 0),
                        'pushed' => (int)($last['pushed'] ?? 0),
                        'failed' => (int)($last['failed'] ?? 0),
                    ] : null,
                ];
            }
            $sse->sendEvent('progress', ['assists' => $payload, 'ts' => \date('Y-m-d H:i:s')]);
            // Yield the WLS request Fiber so the worker event loop can accept other requests.
            SchedulerSystem::sleep(2);
        }
        $sse->close();
    }

    /** 已登记条目切换模式（只允许 token 支持的模式）。 */
    #[Acl('Weline_FpcWarm::fpc_warm_assist_mode', '切换协助模式', 'store', '切换已登记条目的协助模式')]
    public function postSwitchMode(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        $mode = \trim((string)($this->request->getPost('mode') ?? ''));
        $allowed = ['online', 'ssh', 'replica'];
        $sshTarget = $this->request->getPost('ssh_target');
        if ($assistId <= 0 || !\in_array($mode, $allowed, true)) {
            MessageManager::error((string)__('参数无效。'));
        } elseif ($this->assistService->applySelection($assistId, [], $mode, $sshTarget === null ? null : \trim((string)$sshTarget))) {
            MessageManager::success((string)__('已切换为 %{1} 模式。', [$mode]));
        } else {
            MessageManager::error((string)__('未找到登记。'));
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    #[Acl('Weline_FpcWarm::fpc_warm_assist_warm', '立即预热', 'store', '对已登记目标立即预热')]
    public function postWarm(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        $categories = $this->postCategories();
        $scope = \strtolower(\trim((string)($this->request->getPost('scope') ?? '')));
        if ($scope === '') {
            $scope = 'missing_expired';
        }
        $options = [
            'scope' => $scope,
            'categories' => $categories,
            'fresh' => (int)($this->request->getPost('fresh') ?? 0),
            'force' => (int)($this->request->getPost('force') ?? 0),
            'dry_run' => (int)($this->request->getPost('dry_run') ?? 0),
            'limit' => (int)($this->request->getPost('limit') ?? 0),
        ];
        $selectedDomains = $this->loadWarmDomains($assistId);
        if ($selectedDomains !== null) {
            $options['domains'] = $selectedDomains;
        }
        // 只试算是轻活：同步返回计数；真实预热是分钟级重活，交给 detached CLI，
        // 否则会撞 90s 网关读超时 / WLS 内存准入 503（按钮看起来像没反应）。
        if ($options['dry_run'] === 1) {
            $result = $this->assistService->warm($assistId, null, null, $options);
            if (empty($result['ok'])) {
                MessageManager::error((string)__('预热失败：%{1}', [(string)($result['reason'] ?? '')]));
            } else {
                MessageManager::success((string)__('试运行：将预热 %{1} 条（范围 %{2}）。', [
                    (string)($result['total'] ?? 0),
                    $scope,
                ]));
            }
        } else {
            $spawn = $this->assistService->spawnBackground($assistId, 'warm', $options);
            if (empty($spawn['ok'])) {
                MessageManager::error((string)__('启动预热失败：%{1}', [(string)($spawn['reason'] ?? '')]));
            } else {
                MessageManager::success((string)__('已在后台开始预热，进度见列表（日志 %{1}）。', [
                    (string)($spawn['log'] ?? ''),
                ]));
            }
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    #[Acl('Weline_FpcWarm::fpc_warm_assist_warm', '失败重试', 'store', '按分类重试失败页')]
    public function postRetryFailed(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        // 同预热：重试是分钟级重活，后台执行。
        $spawn = $this->assistService->spawnBackground($assistId, 'warm', [
            'scope' => 'failed',
            'categories' => $this->postCategories(),
        ]);
        if (empty($spawn['ok'])) {
            MessageManager::error((string)__('启动失败重试失败：%{1}', [(string)($spawn['reason'] ?? '')]));
        } else {
            MessageManager::success((string)__('已在后台重试失败页，进度见列表（日志 %{1}）。', [
                (string)($spawn['log'] ?? ''),
            ]));
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    #[Acl('Weline_FpcWarm::fpc_warm_assist_warm', '传输并激活', 'store', '回传 outbox 并激活线上世代')]
    public function postPush(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        // 传输 + 激活同样是长请求（分片回传 + 线上 promote），后台执行。
        $spawn = $this->assistService->spawnBackground($assistId, 'push');
        if (empty($spawn['ok'])) {
            MessageManager::error((string)__('启动传输失败：%{1}', [(string)($spawn['reason'] ?? '')]));
        } else {
            MessageManager::success((string)__('已在后台传输并激活，结果见列表（日志 %{1}）。', [
                (string)($spawn['log'] ?? ''),
            ]));
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    #[Acl('Weline_FpcWarm::fpc_warm_assist_purge', '清理缓存', 'delete', '按分类清理线上 FPC 与 CDN')]
    public function postPurge(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        $result = $this->assistService->purge($assistId, [
            'categories' => $this->postCategories(),
            'cdn' => (string)($this->request->getPost('cdn') ?? '1') !== '0',
        ]);
        if (empty($result['ok'])) {
            MessageManager::error((string)__('清理失败：%{1}', [(string)($result['reason'] ?? '')]));
        } else {
            MessageManager::success((string)__('已清理 %{1} 条（分类 %{2}）', [
                (string)($result['purged'] ?? 0),
                \implode(',', (array)($result['categories'] ?? [])) ?: '全部',
            ]));
        }
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    /** 盘点（AJAX）：线上总数/已预热/未预热/过期/失败分类。 */
    public function getInventory(): string
    {
        $assistId = (int)($this->request->getParam('assist_id') ?? 0);
        $force = (string)($this->request->getParam('force', '') ?? '') !== '';
        $res = $this->assistService->inventoryForHttp($assistId, $force);

        return \json_encode($res, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /** 失败列表（AJAX）：弹窗查看，支持搜索/分页。 */
    #[Acl('Weline_FpcWarm::fpc_warm_assist_warm', '查看失败', 'read', '查看失败预热记录')]
    public function getFailures(): string
    {
        $assistId = (int)($this->request->getParam('assist_id') ?? 0);
        $keyword = (string)($this->request->getParam('q') ?? $this->request->getParam('keyword') ?? '');
        $page = (int)($this->request->getParam('page') ?? 1);
        $pageSize = (int)($this->request->getParam('page_size') ?? 20);
        $status = (string)($this->request->getParam('status') ?? '');

        return \json_encode(
            $this->assistService->listFailures($assistId, $keyword, $page, $pageSize, $status),
            \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES
        ) ?: '{"ok":false}';
    }

    /** 主从 / binlog 面板（AJAX）：状态、binlog 清单、自动 GC 策略。 */
    public function getReplication(): string
    {
        $assistId = (int)($this->request->getParam('assist_id') ?? 0);
        $refresh = (string)($this->request->getParam('refresh', '1') ?? '1') !== '0';
        $res = $this->replicationService->panelForHttp($assistId, $refresh);

        return \json_encode($res, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /** 保存 binlog 自动 GC 策略（AJAX）。 */
    #[Acl('Weline_FpcWarm::fpc_warm_assist_replica', '主从 binlog 管理', 'store', '配置 binlog 自动 GC 并手动清理')]
    public function postReplicaPolicy(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        $enabled = (string)($this->request->getPost('enabled') ?? '') !== '';
        $thresholdMb = \max(0, (int)($this->request->getPost('threshold_mb') ?? 0));
        $keepLast = \max(1, (int)($this->request->getPost('keep_last_files') ?? 3));
        $res = $this->replicationService->saveBinlogPolicy($assistId, $enabled, $thresholdMb * 1024 * 1024, $keepLast);

        return \json_encode($res, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /** 手动 GC binlog（AJAX）：只清从库已执行完的文件。 */
    #[Acl('Weline_FpcWarm::fpc_warm_assist_replica', '主从 binlog 管理', 'store', '配置 binlog 自动 GC 并手动清理')]
    public function postReplicaGc(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        $res = $this->replicationService->gcBinlogNow($assistId);

        return \json_encode($res, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /** @return list<string> */
    private function postCategories(): array
    {
        $raw = $this->request->getPost('categories');
        if (\is_string($raw)) {
            $raw = \explode(',', $raw);
        }
        $out = [];
        foreach ((array)$raw as $c) {
            $c = \strtolower(\trim((string)$c));
            if ($c !== '') {
                $out[$c] = true;
            }
        }

        return \array_keys($out);
    }

    #[Acl('Weline_FpcWarm::fpc_warm_assist_stop', '中断预热', 'store', '中断正在进行的预热')]
    public function postStop(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        MessageManager::success($this->assistService->stop($assistId) ? (string)__('已中断。') : (string)__('未找到登记。'));
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    /** 进度轮询接口（两个 Tab 都用）。 */
    public function getProgress(): string
    {
        $assistId = (int)($this->request->getParam('assist_id') ?? 0);
        $jobs = $this->jobsForAssist($assistId);
        $this->assign('jobs', $jobs);

        return \json_encode(['ok' => true, 'jobs' => $jobs], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /** @return list<array<string,mixed>> */
    /** 本地保存参与预热的域名选择（子集）。 */
    #[Acl('Weline_FpcWarm::fpc_warm_assist_warm', '保存预热域名', 'store', '保存本地参与预热的域名')]
    public function postWarmDomains(): string
    {
        $assistId = (int)($this->request->getPost('assist_id') ?? 0);
        $domains = \array_values(\array_filter(\array_map('strval', (array)($this->request->getPost('domains') ?? []))));
        $path = $this->warmDomainsPath($assistId);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        @\file_put_contents($path, \json_encode(['assist_id' => $assistId, 'domains' => $domains], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), \LOCK_EX);
        MessageManager::success((string)__('预热域名已保存。'));
        $this->redirect($this->_url->getBackendUrl('fpcwarm/backend/fpcwarm', ['tab' => 'assist']));

        return '';
    }

    private function warmDomainsPath(int $assistId): string
    {
        return \rtrim(\defined('BP') ? (string)BP : '', '\\/') . '/var/fpc-warm/warm-domains-' . $assistId . '.json';
    }

    /** @return list<string>|null null=未设置(默认全选) */
    private function loadWarmDomains(int $assistId): ?array
    {
        $path = $this->warmDomainsPath($assistId);
        if (!\is_file($path)) {
            return null;
        }
        $json = \json_decode((string)@\file_get_contents($path), true);
        if (!\is_array($json) || !\array_key_exists('domains', $json)) {
            return null;
        }
        return \array_values(\array_filter(\array_map('strval', (array)$json['domains'])));
    }

    private function withJobs(array $assists): array
    {
        foreach ($assists as &$a) {
            $a['jobs'] = $this->jobsForAssist((int)$a['assist_id']);
            $a['outbox_pending'] = $this->assistService->outboxPending((int)$a['assist_id']);
            $a['failed_pending'] = $this->assistService->failurePendingCount((int)$a['assist_id']);
            $pushResult = $this->assistService->readPushResult((string)($a['target_website'] ?? ''));
            $a['last_push_reason'] = (string)($pushResult['reason'] ?? '');
            // 主从状态与 binlog 策略直接读状态文件（不 ssh、不连库，列表页零成本）。
            $site = (string)($a['target_website'] ?? '');
            $a['replication_state'] = $this->replicationService->readState($site);
            $a['binlog_policy'] = $this->replicationService->readBinlogPolicy($site);
            $selected = $this->loadWarmDomains((int)$a['assist_id']);
            $allDomains = (array)($a['target_domains'] ?? []);
            $a['warm_domains_selected'] = $selected === null ? $allDomains : $selected;
            $a['warm_domains_is_custom'] = $selected !== null;
        }
        unset($a);

        return $assists;
    }

    /** 回传队列里还没传出去的页数（进度展示用；队列行传完即删）。 */
    private function outboxPending(int $assistId): int
    {
        return $this->assistService->outboxPending($assistId);
    }

    /** @return list<array<string,mixed>> */
    private function jobsForAssist(int $assistId): array
    {
        if ($assistId <= 0) {
            return [];
        }
        /** @var FpcWarmJob $job */
        $job = ObjectManager::getInstance(FpcWarmJob::class);
        $rows = $job->reset()
            ->where(FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
            ->order(FpcWarmJob::schema_fields_ID, 'DESC')
            ->limit(10)
            ->select()
            ->fetchArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'deploy_id' => (string)($r[FpcWarmJob::schema_fields_DEPLOY_ID] ?? ''),
                'status' => (string)($r[FpcWarmJob::schema_fields_STATUS] ?? ''),
                'total' => (int)($r[FpcWarmJob::schema_fields_TOTAL] ?? 0),
                'rendered' => (int)($r[FpcWarmJob::schema_fields_RENDERED] ?? 0),
                'pushed' => (int)($r[FpcWarmJob::schema_fields_PUSHED] ?? 0),
                'failed' => (int)($r[FpcWarmJob::schema_fields_FAILED] ?? 0),
                'created_at' => (string)($r[FpcWarmJob::schema_fields_CREATED_AT] ?? ''),
            ];
        }

        return $out;
    }

    /** @return list<array{code:string,name:string,url:string}> */
    private function websiteOptions(): array
    {
        try {
            $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class);
            $rows = $website->reset()->select()->fetchArray();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        try {
            $domainModel = ObjectManager::getInstance(\Weline\Websites\Model\WebsiteDomain::class);
        } catch (\Throwable) {
            $domainModel = null;
        }
        foreach ($rows as $r) {
            $websiteId = (int)($r[\Weline\Websites\Model\Website::schema_fields_ID] ?? 0);
            $domains = [];
            if ($domainModel !== null) {
                try {
                    foreach ((array)$domainModel->reset()
                        ->where('website_id', $websiteId)
                        ->select()
                        ->fetchArray() as $d) {
                        $domain = (string)($d['domain'] ?? '');
                        if ($domain !== '') {
                            $domains[] = ['domain' => $domain, 'primary' => (int)($d['is_primary'] ?? 0) === 1];
                        }
                    }
                } catch (\Throwable) {
                    $domains = [];
                }
            }
            $out[] = [
                'code' => (string)($r[\Weline\Websites\Model\Website::schema_fields_CODE] ?? ''),
                'name' => (string)($r[\Weline\Websites\Model\Website::schema_fields_NAME] ?? ''),
                'url' => (string)($r[\Weline\Websites\Model\Website::schema_fields_URL] ?? ''),
                'domains' => $domains,
            ];
        }

        return $out;
    }

    private function defaultSyncUrl(): string
    {
        try {
            // 私密同步端点走后台前缀（与前端路由隔离）。
            return (string)$this->_url->getBackendUrl('fpcwarm/backend/sync');
        } catch (\Throwable) {
            return '';
        }
    }

    /** @param array<string,mixed> $result */
    private function stashIssuedGrant(array $result, string $action, string $websiteCode = ''): void
    {
        try {
            MessageManager::session()->set('fpcwarm_issued_grant', [
                'grant_id' => (int)($result['grant_id'] ?? 0),
                'sync_url' => (string)($result['sync_url'] ?? $this->defaultSyncUrl()),
                'token' => (string)($result['token'] ?? ''),
                'website_code' => $websiteCode,
                'action' => $action,
            ]);
        } catch (\Throwable) {
            // Session 异常时退回纯文本 flash，不阻断签发流程。
            MessageManager::success((string)__('新 token：%{1}', [(string)($result['token'] ?? '')]));
        }
    }

    /** 一次性取出刚签发/轮换的完整 token（取出即删，避免刷新重复暴露）。 */
    private function pullIssuedGrant(): array
    {
        try {
            $session = MessageManager::session();
            $issued = $session->get('fpcwarm_issued_grant');
            if (\is_array($issued) && (string)($issued['token'] ?? '') !== '') {
                $session->delete('fpcwarm_issued_grant');
                return $issued;
            }
        } catch (\Throwable) {
            // 忽略 session 读取异常
        }

        return [];
    }
}
