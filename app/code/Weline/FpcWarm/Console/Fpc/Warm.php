<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Console\Fpc;

use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmAssistVerifyService;
use Weline\FpcWarm\Service\FpcWarmReceiverService;
use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * FPC 协助预热命令行：登记 / 立即预热 / 导入暂存 / 激活 / 回滚。
 *
 *   php bin/w fpc-warm:register --sync-url=... --token=... --website=amayum --origin=https://amayum.com
 *   php bin/w fpc-warm:warm --assist-id=1
 *   php bin/w fpc-warm:stage --dir=/path/to/package
 *   php bin/w fpc-warm:activate --dir=/path/to/package
 *   php bin/w fpc-warm:rollback
 */
final class Warm extends CommandAbstract implements CommandInterface
{
    public const ACTIONS = ['register', 'warm', 'push', 'purge', 'outbox-gc', 'stage', 'activate', 'rollback', 'list', 'replication', 'inventory', 'verify'];

    public function tip(): string
    {
        return (string)__('FPC assist warm: register/warm/stage/activate/rollback.');
    }

    public function help(): array|string
    {
        return [
            'php bin/w fpc-warm:register --sync-url=... --token=... --website=CODE --origin=https://host --db-host=... --db-name=... --db-user=... --db-password=... [--sync-host=HOST --code-commit=... --theme-build-id=...]'
                => (string)__('Register an assist target (writes var/fpc-warm/{site}.env.php, main env.php untouched; --sync-host for loopback sync URL)'),
            'php bin/w fpc-warm:warm --assist-id=N [--limit=N] [--concurrency=N] [--timeout=SEC] [--force]' => (string)__('Render sitemap locs (all by default; --limit for single-URL pilot), enqueue to outbox and write the render-complete marker; --force re-renders everything and skips online version assertions'),
            'php bin/w fpc-warm:push --assist-id=N [--wait-for-renderer]' => (string)__('Drain the outbox (chunk/SSH) and activate once render is complete; --wait-for-renderer keeps draining while warm is still enqueueing (pipeline)'),
            'php bin/w fpc-warm:outbox-gc --assist-id=N' => (string)__('Delete pending outbox rows (and local ssh-pkg dirs) for non-active deploys; keeps warm-state/current job deploy'),
            'php bin/w fpc-warm:stage --dir=PKG' => (string)__('Import package into the staging FPC generation'),
            'php bin/w fpc-warm:activate --dir=PKG [--code-commit=... --theme-build-id=... --website=... --origin=...]'
                => (string)__('Assert version identity then promote staging to live'),
            'php bin/w fpc-warm:rollback' => (string)__('Abandon staging and switch live back to previous generation'),
            'php bin/w fpc-warm:list' => (string)__('List registered assist targets'),
        ];
    }

    public function execute(array $args = [], array $data = [])
    {
        // 命令名后的第一个非选项词即动作（如 `php bin/w fpc:warm list`）。
        // 兼容 --action=list。命令名本身已被 CLI 解析器剔除。
        $action = (string)($data['action'] ?? '');
        if ($action === '') {
            foreach ($args as $k => $v) {
                if (\is_string($k) || !\is_string($v) || \str_starts_with($v, '-')) {
                    continue;
                }
                if ($v === 'fpc:warm' || $v === 'fpc-warm') {
                    continue;
                }
                $action = $v;
                break;
            }
        }
        $action = \strtolower(\trim($action));
        if (!\in_array($action, self::ACTIONS, true)) {
            $this->printer->error((string)__('Unknown action. Use one of: %{1}', [\implode(', ', self::ACTIONS)]));

            return 2;
        }

        return match ($action) {
            'register' => $this->doRegister($args, $data),
            'warm' => $this->doWarm($args, $data),
            'push' => $this->doPush($args, $data),
            'purge' => $this->doPurge($args, $data),
            'outbox-gc' => $this->doOutboxGc($args, $data),
            'stage' => $this->doStage($args, $data),
            'activate' => $this->doActivate($args, $data),
            'rollback' => $this->doRollback(),
            'list' => $this->doList(),
            'replication' => $this->doReplication($args, $data),
            'inventory' => $this->doInventory($args, $data),
            'verify' => $this->doVerify($args, $data),
        };
    }

    private function doOutboxGc(array $args, array $data): int
    {
        $assistId = (int)$this->opt($args, $data, 'assist-id', '0');
        if ($assistId <= 0) {
            $this->printer->error((string)__('Required: --assist-id'));

            return 2;
        }
        /** @var FpcWarmAssistService $svc */
        $svc = ObjectManager::getInstance(FpcWarmAssistService::class);
        $res = $svc->purgeStaleOutbox($assistId, true);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Outbox GC failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->success((string)__('Outbox GC keep=%{1} removed_rows=%{2} stale_deploys=%{3} pkg_dirs=%{4}', [
            (string)($res['keep_deploy'] ?? ''),
            (string)($res['removed_rows'] ?? 0),
            (string)\count((array)($res['removed_deploys'] ?? [])),
            (string)\count((array)($res['removed_pkg_dirs'] ?? [])),
        ]));
        foreach ((array)($res['removed_deploys'] ?? []) as $deploy => $count) {
            $this->printer->printing('  - ' . $deploy . ' × ' . $count);
        }

        return 0;
    }

    /**
     * 主从复制链路：--op=status（只读状态）| setup（建立/修复，detached 重活入口）。
     * 巡检每分钟只走 probe（本地廉价检查）；setup 由巡检按需拉起或手动执行。
     */
    private function doReplication(array $args, array $data): int
    {
        $assistId = (int)$this->opt($args, $data, 'assist-id', '0');
        if ($assistId <= 0) {
            $this->printer->error((string)__('Required: --assist-id'));

            return 2;
        }
        $op = \strtolower($this->opt($args, $data, 'op', 'status'));
        /** @var \Weline\FpcWarm\Service\FpcWarmReplicationService $svc */
        $svc = ObjectManager::getInstance(\Weline\FpcWarm\Service\FpcWarmReplicationService::class);
        if ($op === 'panel') {
            $res = $svc->refreshPanelCache($assistId);
            if (empty($res['ok'])) {
                $this->printer->error((string)__('Replication panel failed: %{1}', [(string)($res['reason'] ?? '')]));

                return 1;
            }
            $this->printer->printing(\json_encode($res, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT));

            return 0;
        }
        if ($op === 'setup') {
            $res = $svc->ensure($assistId);
            if (empty($res['ok'])) {
                $this->printer->error((string)__('Replication setup failed: %{1}', [(string)($res['reason'] ?? '')]));

                return 1;
            }
            $this->printer->success((string)__('Replication ready: state=%{1}', [(string)($res['state'] ?? '')]));

            return 0;
        }
        $res = $svc->status($assistId);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Replication status failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->printing(\json_encode($res, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT));

        return 0;
    }

    private function doRegister(array $args, array $data): int
    {
        $syncUrl = $this->opt($args, $data, 'sync-url');
        $token = $this->opt($args, $data, 'token');
        $website = $this->opt($args, $data, 'website');
        $origin = $this->opt($args, $data, 'origin');
        if ($syncUrl === '' || $token === '') {
            $this->printer->error((string)__('Required: --sync-url --token'));

            return 2;
        }
        $syncHost = $this->opt($args, $data, 'sync-host');
        $db = [
            'host' => $this->opt($args, $data, 'db-host'),
            'port' => $this->opt($args, $data, 'db-port'),
            'name' => $this->opt($args, $data, 'db-name'),
            'user' => $this->opt($args, $data, 'db-user'),
            'password' => $this->opt($args, $data, 'db-password'),
        ];
        $dbOverride = \array_filter($db, static fn (string $v): bool => $v !== '');
        /** @var FpcWarmAssistService $svc */
        $svc = ObjectManager::getInstance(FpcWarmAssistService::class);

        // 本机协助线上：只给同步地址+token（身份由线上回告），可用 --db-* 覆盖库连接（隧道/只读账号）。
        if ($dbOverride !== [] || $website === '' || $origin === '') {
            $res = $svc->registerFromToken($syncUrl, $token, $syncHost, $dbOverride);
            if (empty($res['ok'])) {
                $this->printer->error((string)__('Register failed: %{1}', [(string)($res['reason'] ?? '')]));

                return 1;
            }
            $this->printer->success((string)__('Registered assist_id=%{1} website=%{2}', [
                (string)$res['assist_id'],
                (string)($res['identity']['website_code'] ?? ''),
            ]));

            return 0;
        }

        if ($db['name'] === '') {
            $this->printer->error((string)__('Required: --db-name'));

            return 2;
        }
        $db['host'] = $db['host'] !== '' ? $db['host'] : '127.0.0.1';
        $db['port'] = $db['port'] !== '' ? $db['port'] : '5432';
        $db['user'] = $db['user'] !== '' ? $db['user'] : 'weline_fpc_ro';
        $res = $svc->register($syncUrl, $token, [
            'website_code' => $website,
            'origin' => $origin,
            'domains' => [(string)(\parse_url($origin, \PHP_URL_HOST) ?: '')],
            'code_commit' => $this->opt($args, $data, 'code-commit'),
            'theme_build_id' => $this->opt($args, $data, 'theme-build-id'),
        ], ['database' => $db], $syncHost);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Register failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->success((string)__('Registered assist_id=%{1} website=%{2}', [
            (string)$res['assist_id'],
            $website,
        ]));

        return 0;
    }

    private function doWarm(array $args, array $data): int
    {
        $assistId = (int)$this->opt($args, $data, 'assist-id', '0');
        if ($assistId <= 0) {
            $this->printer->error((string)__('Required: --assist-id'));

            return 2;
        }
        /** @var FpcWarmAssistService $svc */
        $svc = ObjectManager::getInstance(FpcWarmAssistService::class);
        $res = $svc->warm($assistId, function (array $p): void {
            $this->printer->printing(\sprintf(
                '  %s %s %sms',
                !empty($p['ok']) ? 'OK ' : 'ERR',
                (string)($p['path'] ?? ''),
                isset($p['ms']) ? \round((float)$p['ms']) : ''
            ));
        }, $svc->identityShouldStop($assistId), [
            'limit' => (int)$this->opt($args, $data, 'limit', '0'),
            'concurrency' => (int)$this->opt($args, $data, 'concurrency', '0'),
            'timeout' => (int)$this->opt($args, $data, 'timeout', '0'),
            'batch' => (int)$this->opt($args, $data, 'batch', '0'),
            'category' => $this->opt($args, $data, 'category', ''),
            'categories' => array_values(array_filter(array_map('trim', explode(',', (string)$this->opt($args, $data, 'categories', ''))))),
            'scope' => (string)$this->opt($args, $data, 'scope', ''),
            'fresh' => (isset($data['fresh']) || \in_array('--fresh', $args, true)) ? 1 : 0,
            'push_only' => (isset($data['push-only']) || isset($data['push_only']) || \in_array('--push-only', $args, true)) ? 1 : 0,
            'missing_only' => (isset($data['missing-only']) || isset($data['missing_only']) || \in_array('--missing-only', $args, true)) ? 1 : 0,
            'force' => (isset($data['force']) || \in_array('--force', $args, true)) ? 1 : 0,
            'dry_run' => (isset($data['dry-run']) || isset($data['dry_run']) || \in_array('--dry-run', $args, true)) ? 1 : 0,
        ]);
        if (!empty($res['ok']) && ($res['reason'] ?? '') === 'dry_run') {
            $this->printer->note((string)__('Dry run: %{1} pages pending', [(string)($res['total'] ?? 0)]));
            foreach ((array)($res['sample'] ?? []) as $p) {
                $this->printer->printing('  ' . $p);
            }

            return 0;
        }
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Warm failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->success((string)__('Warm done rendered=%{1} pushed=%{2} failed=%{3} package=%{4}', [
            (string)($res['rendered'] ?? 0),
            (string)($res['pushed'] ?? 0),
            (string)($res['failed'] ?? 0),
            (string)($res['package_dir'] ?? ''),
        ]));

        return 0;
    }

    private function doPush(array $args, array $data): int
    {
        $assistId = (int)$this->opt($args, $data, 'assist-id', '0');
        if ($assistId <= 0) {
            $this->printer->error((string)__('Required: --assist-id'));

            return 2;
        }
        /** @var FpcWarmAssistService $svc */
        $svc = ObjectManager::getInstance(FpcWarmAssistService::class);
        $waitForRenderer = isset($data['wait-for-renderer'])
            || isset($data['wait_for_renderer'])
            || \in_array('--wait-for-renderer', $args, true);
        $res = $svc->push($assistId, [
            'throttle' => (int)$this->opt($args, $data, 'throttle', '0'),
            'force' => (isset($data['force']) || \in_array('--force', $args, true)) ? 1 : 0,
            'wait_for_renderer' => $waitForRenderer ? 1 : 0,
            'should_stop' => $svc->identityShouldStop($assistId),
        ]);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Push failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $reason = (string)($res['reason'] ?? '');
        if ($reason === 'partial_pushed') {
            $this->printer->success((string)__('Push partial (pipeline) pushed=%{1} chunks=%{2} generation=%{3}', [
                (string)($res['pushed'] ?? 0),
                (string)($res['chunks'] ?? 0),
                (string)($res['activation']['generation'] ?? ''),
            ]));

            return 0;
        }
        $this->printer->success((string)__('Push done pushed=%{1} chunks=%{2} generation=%{3}', [
            (string)($res['pushed'] ?? 0),
            (string)($res['chunks'] ?? 0),
            (string)($res['activation']['generation'] ?? ''),
        ]));

        return 0;
    }

    private function doPurge(array $args, array $data): int
    {
        $assistId = (int)$this->opt($args, $data, 'assist-id', '0');
        if ($assistId <= 0) {
            $this->printer->error((string)__('Required: --assist-id'));

            return 2;
        }
        /** @var FpcWarmAssistService $svc */
        $svc = ObjectManager::getInstance(FpcWarmAssistService::class);
        $res = $svc->purge($assistId, ['category' => $this->opt($args, $data, 'category', '')]);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Purge failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->success((string)__('Purge done purged=%{1} cdn=%{2}', [
            (string)($res['purged'] ?? 0),
            \json_encode($res['cdn'] ?? [], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        ]));

        return 0;
    }

    private function doStage(array $args, array $data): int
    {
        $dir = $this->opt($args, $data, 'dir');
        if ($dir === '') {
            $this->printer->error((string)__('Required: --dir'));

            return 2;
        }
        /** @var FpcWarmReceiverService $svc */
        $svc = ObjectManager::getInstance(FpcWarmReceiverService::class);
        $res = $svc->stage($dir);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Stage failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->success((string)__('Staged generation=%{1} imported=%{2}', [
            (string)($res['generation'] ?? ''),
            (string)($res['imported'] ?? 0),
        ]));

        return 0;
    }

    private function doActivate(array $args, array $data): int
    {
        $dir = $this->opt($args, $data, 'dir');
        if ($dir === '') {
            $this->printer->error((string)__('Required: --dir'));

            return 2;
        }
        $expected = [
            'code_commit' => $this->opt($args, $data, 'code-commit'),
            'theme_build_id' => $this->opt($args, $data, 'theme-build-id'),
            'website_code' => $this->opt($args, $data, 'website'),
            'origin' => $this->opt($args, $data, 'origin'),
        ];
        /** @var FpcWarmReceiverService $svc */
        $svc = ObjectManager::getInstance(FpcWarmReceiverService::class);
        $res = $svc->activate($dir, $expected);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Activate refused: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->success((string)__('Activated generation=%{1}', [(string)($res['generation'] ?? '')]));
        $cdn = (array)($res['cdn_purge'] ?? []);
        if ($cdn !== []) {
            $this->printer->note((string)__('CDN purge: ok=%{1} batches=%{2} purged=%{3} errors=%{4}', [
                !empty($cdn['ok']) ? '1' : '0',
                (string)($cdn['batches'] ?? 0),
                (string)($cdn['purged'] ?? 0),
                \implode(';', (array)($cdn['errors'] ?? [])),
            ]));
        }

        return 0;
    }

    private function doRollback(): int
    {
        /** @var FpcWarmReceiverService $svc */
        $svc = ObjectManager::getInstance(FpcWarmReceiverService::class);
        $res = $svc->rollback();
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Rollback failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->success((string)__('Rolled back to previous generation.'));

        return 0;
    }

    private function doVerify(array $args, array $data): int
    {
        $assistId = (int)$this->opt($args, $data, 'assist-id', '0');
        if ($assistId <= 0) {
            $this->printer->error((string)__('Required: --assist-id'));

            return 2;
        }
        $sample = (int)$this->opt($args, $data, 'sample', '3');
        if ($sample < 1) {
            $sample = 3;
        }
        $pathsRaw = $this->opt($args, $data, 'paths', '');
        $paths = $pathsRaw !== '' ? \array_values(\array_filter(\array_map('trim', \explode(',', $pathsRaw)))) : [];
        $svc = new FpcWarmAssistVerifyService((string)\BP);
        $res = $svc->verify($assistId, $sample, $paths);
        $this->printer->printing(\json_encode($res, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT));
        if (empty($res['ok'])) {
            return 1;
        }

        return 0;
    }

    private function doInventory(array $args, array $data): int
    {
        $assistId = (int)$this->opt($args, $data, 'assist-id', '0');
        if ($assistId <= 0) {
            $this->printer->error((string)__('Required: --assist-id'));

            return 2;
        }
        $force = isset($data['force']) || \in_array('--force', $args, true);
        /** @var FpcWarmAssistService $svc */
        $svc = ObjectManager::getInstance(FpcWarmAssistService::class);
        $res = $svc->inventory($assistId, [], $force);
        if (empty($res['ok'])) {
            $this->printer->error((string)__('Inventory failed: %{1}', [(string)($res['reason'] ?? '')]));

            return 1;
        }
        $this->printer->printing(\json_encode($res, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT));

        return 0;
    }

    private function doList(): int
    {
        /** @var FpcWarmAssistService $svc */
        $svc = ObjectManager::getInstance(FpcWarmAssistService::class);
        $rows = $svc->listAll(50);
        if ($rows === []) {
            $this->printer->note((string)__('No assist targets.'));

            return 0;
        }
        foreach ($rows as $r) {
            $this->printer->printing(\sprintf(
                '#%d %s %s status=%s commit=%s theme=%s',
                (int)$r['assist_id'],
                (string)$r['target_website'],
                (string)$r['target_origin'],
                (string)$r['status'],
                \substr((string)$r['code_commit'], 0, 8),
                \substr((string)$r['theme_build_id'], 0, 12)
            ));
        }

        return 0;
    }

    private function opt(array $args, array $data, string $name, string $default = ''): string
    {
        if (isset($data[$name]) && \is_scalar($data[$name])) {
            return (string)$data[$name];
        }
        $prefix = '--' . $name . '=';
        foreach ($args as $arg) {
            if (\is_string($arg) && \str_starts_with($arg, $prefix)) {
                return \substr($arg, \strlen($prefix));
            }
        }

        return $default;
    }
}
