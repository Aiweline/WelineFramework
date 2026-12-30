<?php

declare(strict_types=1);

namespace Weline\Deploy\Service;

use Weline\Framework\App\Env;

class DeployCoreUpdateService
{
    public function __construct(
        private readonly DeployConfigService $configService,
        private readonly DeploySiteBackupService $backupService,
        private readonly DeployReleaseControlService $releaseControlService,
        private readonly DeployReleaseRuntimeService $runtimeService,
        private readonly DeployReleaseFlightGate $flightGate,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPageContext(): array
    {
        $settings = $this->configService->getSettings();
        $coreConfig = $this->configService->getCoreUpdateConfig();
        $defaultBranch = trim((string)($coreConfig['branch_default'] ?? ''));
        if ($defaultBranch === '') {
            $defaultBranch = 'dev';
        }

        $deployRoot = trim((string)($settings['deploy_root'] ?? ''));
        if ($deployRoot === '') {
            $deployRoot = rtrim(BP, "\\/");
        }

        return [
            'core_repo_url' => (string)($coreConfig['repo_url'] ?? ''),
            'default_branch' => $defaultBranch,
            'is_production' => $this->releaseControlService->isProductionSite(),
            'deploy_root' => $deployRoot,
            'core_auto_update_enabled' => $this->configService->isCoreAutoUpdateEnabled(),
            'protected_paths' => [
                'app/etc/env.php',
                '.env',
                'dev/deploy/.config',
                'app/code/Aiweline',
                'app/code/Amayum',
                'app/code/GuoLaiRen',
                'app/code/WeShop',
                'app/design',
            ],
        ];
    }

    /**
     * 校验核心更新 Tag 名称（防命令参数注入 / 非法 Git ref）。
     */
    public static function isValidTagName(string $tag): bool
    {
        $tag = trim($tag);
        if ($tag === '' || strlen($tag) > 200 || $tag[0] === '-') {
            return false;
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/+-]*$/', $tag) !== 1) {
            return false;
        }
        if (str_contains($tag, '..') || str_contains($tag, '//')
            || str_ends_with($tag, '/') || str_ends_with($tag, '.') || str_ends_with($tag, '.lock')
        ) {
            return false;
        }

        return true;
    }

    private static function buildCommandChain(string $deployRoot, string $branch, ?string $tag = null): array
    {
        $cd = 'cd ' . escapeshellarg($deployRoot) . ' && ';
        $php = escapeshellarg(DeployPhpBinaryResolver::resolve($deployRoot));
        $tag = $tag !== null ? trim($tag) : '';
        $tagArg = $tag !== '' ? ' -t ' . escapeshellarg($tag) : '';
        return [
            'update' => $cd . $php . ' bin/w update:core -b ' . escapeshellarg($branch) . $tagArg . ' 2>&1',
            // 核心更新拉入的新文件会自然改变源指纹，setup:upgrade 按指纹只重做受影响部分；
            // -f 不再捆绑菜单全量（2026-10-28），此处保留 -f 仅用于跳过环境检测。
            'setup' => $cd . $php . ' bin/w setup:upgrade -f --from-core-update 2>&1',
            'reload' => $cd . $php . ' bin/w server:reload -r 2>&1',
        ];
    }

    /**
     * @return array{success:bool,message:string,output:string,backup_id:string,busy?:bool}
     */
    public function run(string $branch, ?string $tag = null): array
    {
        $branch = trim($branch);
        if ($branch === '' || preg_match('/[\r\n`|;<>"\']/', $branch) === 1) {
            return [
                'success' => false,
                'message' => (string)__('分支名称无效。'),
                'output' => '',
                'backup_id' => '',
            ];
        }
        $tag = $tag !== null ? trim($tag) : '';
        if ($tag !== '' && !self::isValidTagName($tag)) {
            return [
                'success' => false,
                'message' => (string)__('标签名称无效。'),
                'output' => '',
                'backup_id' => '',
            ];
        }

        $context = $this->buildPageContext();
        $deployRoot = (string)$context['deploy_root'];
        $backupId = '';

        // 与业务 deploy:release 共用发布互斥锁：同一 deploy_root 不允许并发改写代码树。
        if (!$this->flightGate->tryAcquire($deployRoot)) {
            return [
                'success' => false,
                'busy' => true,
                'message' => DeployReleaseFlightGate::BUSY_MESSAGE,
                'output' => '',
                'backup_id' => '',
            ];
        }

        try {
            if ($this->releaseControlService->isProductionSite()) {
                $backup = $this->backupService->createSiteBackup($deployRoot, 'core_update', [
                    'environment' => 'prod',
                    'git_commit' => $this->runtimeService->getCurrent($deployRoot)['git_commit'] ?? '',
                    'deploy_version' => $this->runtimeService->getDeployVersion($deployRoot),
                    'ref' => $tag !== '' ? 'core:' . $tag : 'core:' . $branch,
                ]);
                $backupId = (string)$backup['backup_id'];
            }

            $chain = self::buildCommandChain($deployRoot, $branch, $tag !== '' ? $tag : null);
            $logFile = VAR_DIR . 'log' . DIRECTORY_SEPARATOR . 'core_update.log';
            $text = '';
            foreach ($chain as $step => $command) {
                $output = [];
                $exitCode = 0;
                exec($command, $output, $exitCode);
                $text .= "\n[" . $step . "]\n" . implode("\n", $output);
                if ($exitCode !== 0) {
                    file_put_contents($logFile, $text, FILE_APPEND);
                    $hint = $step === 'update'
                        ? ($backupId !== '' ? ' 可回滚：php bin/w deploy:update:restore ' . $backupId : ' 未生成备份，请检查 var/log/ 后再处理。')
                        : ' 核心已更新但 setup:upgrade 未完成，请修复后重跑 php bin/w setup:upgrade。';
                    return [
                        'success' => false,
                        'message' => (string)__('核心更新失败（%{1} 步骤）。', [$step]) . $hint,
                        'output' => implode("\n", array_slice($output, -200)),
                        'backup_id' => $backupId,
                    ];
                }
            }
            file_put_contents($logFile, $text, FILE_APPEND);

            return [
                'success' => true,
                'message' => (string)__('核心更新完成（已执行 update:core 与 setup:upgrade）。'),
                'output' => implode("\n", array_slice(explode("\n", $text), -200)),
                'backup_id' => $backupId,
            ];
        } catch (\Throwable $throwable) {
            return [
                'success' => false,
                'message' => $throwable->getMessage()
                    . ($backupId !== ''
                        ? ' 可回滚：php bin/w deploy:update:restore ' . $backupId
                        : ' 未生成备份，请检查 var/log/ 后再处理。'),
                'output' => '',
                'backup_id' => $backupId,
            ];
        } finally {
            $this->flightGate->release();
        }
    }
}
