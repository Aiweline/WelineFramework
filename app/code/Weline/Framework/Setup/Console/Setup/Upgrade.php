<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 作者：Admin
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 * 日期：2022/11/26 15:02:25
 */

namespace Weline\Framework\Setup\Console\Setup;


use Weline\Framework\App\Env;
use Weline\Framework\App\Exception;
use Weline\Framework\App\System;
use Weline\Framework\Compilation\AtomicCompiledFilePublisher;
use Weline\Framework\Compilation\CompiledPhpArrayWriter;
use Weline\Framework\Compilation\ModuleRegistryCompiler;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Console\CommandResult;
use Weline\Framework\Database\Model\ModelManager;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Module\Handle;
use Weline\Framework\Module\Helper\Data as ModuleHelperData;
use Weline\Framework\Module\Manifest\ModuleManifestReader;
use Weline\Framework\Module\Model\Module;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Register\Register;
use Weline\Framework\Rules\RulesManager;
use Weline\Framework\Setup\Stage\StageUpdateManager;
use Weline\Framework\Setup\Stage\RouteUpdateStage;
use Weline\Framework\Setup\Stage\FileUpdateStage;
use Weline\Framework\Setup\Kernel\ChangeSet;
use Weline\Framework\Setup\Kernel\RegistrationState;
use Weline\Framework\Setup\Kernel\StagePipeline;
use Weline\Framework\Setup\Kernel\StageResult;
use Weline\Framework\Setup\Kernel\UpgradeStageInterface;
use Weline\Framework\Setup\Kernel\UpgradeSession;
use Weline\Framework\Setup\Stage\FrameworkDbBootstrapStage;
use Weline\Framework\Setup\Stage\ModuleSetupStage;
use Weline\Framework\Setup\Stage\EavSchemaStage;
use Weline\Framework\Setup\Stage\ReleaseDatabaseStage;
use Weline\Framework\Php\FiberTaskBatch;
use Weline\Framework\Php\FiberTaskRunner;
use Weline\Framework\Phrase\DatabaseFreeTranslator;
use Weline\Framework\Phrase\Parser;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Setup\Data\Context as SetupContext;
use Weline\Framework\Setup\Lock\SetupDatabaseAccessLock;
use Weline\Framework\Setup\Lock\SoakExclusiveGate;
use Weline\Framework\Setup\Operation\SetupOperationContext;
use Weline\Framework\Setup\Service\SetupScriptContractValidator;
use Weline\Framework\Setup\Service\SetupSourceFingerprint;
use Weline\Framework\Setup\Service\SetupUpgradeMetrics;
use Weline\Framework\System\Text;
use Weline\Framework\Router\Service\RouteUpdateService;
use Weline\Framework\Registry\Service\RegistryModulePresence;
use Weline\Framework\Registry\Service\RegistryProgress;
use Weline\Framework\Registry\Service\RegistryUpdateService;
use Weline\Framework\Test\Service\TestCollectionService;
use Weline\Framework\Runtime\RuntimeControlBroadcasterInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Framework\Console\ParseModuleArgsTrait;

class Upgrade implements \Weline\Framework\Console\CommandInterface
{
    use ParseModuleArgsTrait;

    /** 阶段 code 名（用于 --stage= 只运行指定阶段，便于单阶段测试） */
    public const STAGE_MODULE_SETUP = 'module_setup';
    public const STAGE_FRAMEWORK_DB_BOOTSTRAP = 'framework_db_bootstrap';
    public const STAGE_MODULE_MANAGER_BOOTSTRAP = 'module_manager_bootstrap';
    public const STAGE_EAV_SCHEMA = 'eav_schema';
    public const STAGE_SCHEMA_DIFF = 'schema_diff';
    public const STAGE_DATABASE_UPDATE = 'database_update';
    public const STAGE_ROUTE_UPDATE = 'route_update';
    public const STAGE_FILE_UPDATE = 'file_update';
    private const EVENT_CLEANUP_MISSING_MODULE_ACL_RESIDUES = 'Weline_Framework_Setup::cleanup_missing_module_acl_residues';
    private const EVENT_COLLECT_TAGLIB_REGISTRY = 'Weline_Framework_Setup::collect_taglib_registry';

    /** 所有阶段 code 列表（按执行顺序） */
    /** 真实阶段顺序（schema 三阶段全量路径必执行；module_setup 在 SchemaDiff 之后） */
    public const STAGE_CODES_ORDERED = [
        self::STAGE_FRAMEWORK_DB_BOOTSTRAP,
        self::STAGE_EAV_SCHEMA,
        self::STAGE_SCHEMA_DIFF,
        self::STAGE_MODULE_SETUP,
        self::STAGE_DATABASE_UPDATE,
        self::STAGE_ROUTE_UPDATE,
        self::STAGE_FILE_UPDATE,
    ];

    /** 全量路径不可通过 --stage 跳过的 schema 依赖阶段 */
    public const STAGE_CODES_SCHEMA_REQUIRED = [
        self::STAGE_FRAMEWORK_DB_BOOTSTRAP,
        self::STAGE_EAV_SCHEMA,
        self::STAGE_SCHEMA_DIFF,
    ];

    /** setup:upgrade 支持的参数键（用于严格校验未知参数） */
    private const SUPPORTED_ARG_KEYS = [
        'model',
        'route',
        'module',
        'm',
        'stage',
        'hot',
        'h',
        'skip-env-check',
        's',
        'force',
        'f',
        'skip-reflection-compile',
        'skip-reflect',
        'skip-framework-compile',
        'background-optimize',
        'skip-background-optimize',
        'sync',
        'dev-rerun-install',
        'force-schema-rebind',
        'force-optimize',
        'force-i18n-collect',
        'skip-extends-rebuild',
        'force-menu',
        'skip-classmap',
        'skip-composer-dump',
        'keep-maintenance',
        'from-core-update',
        'y',
        'yes',
        '-y',
        '--yes',
        'help',
        '-h',
        '--help',
    ];

    /** 用于错误提示的参数展示顺序 */
    private const SUPPORTED_ARGS_DISPLAY = [
        '--model',
        '--route',
        '--module, -m',
        '--stage',
        '--hot',
        '--skip-env-check, -s',
        '--force, -f', // 强制菜单重收集 + 跳过环境检测；门禁侧：不等待 cron，强制收回 setup DB 锁
        '--skip-reflection-compile, --skip-reflect',
        '--skip-framework-compile',
        '--background-optimize',
        '--skip-background-optimize, --sync',
        '--dev-rerun-install',
        '--force-schema-rebind',
        '--force-optimize',
        '--force-i18n-collect',
        '--skip-extends-rebuild',
        '--force-menu',
        '--skip-classmap',
        '--skip-composer-dump',
        '--keep-maintenance',
        '--from-core-update',
        '--resume',
        '--resume=<operation_id>',
        '--yes, -y',
        '--help, -h',
    ];

    /**
     * 记录是否有模块被安装或升级
     * @var bool
     */
    private ?ChangeSet $changeSet = null;

    private ?RegistrationState $registrationState = null;

    private bool $hasModuleInstalledOrUpgraded = false;
    
    /**
     * 标识符文件路径，用于标记是否需要再次收集信息
     * @var string
     */
    private string $recollectFlagFile = '';
    
    /**
     * 记录本次升级是否已经收集过注册表（避免重复收集）
     * 遵循SOLID原则：通过状态标志控制流程，避免重复操作
     * @var bool
     */
    private bool $registryCollectedInThisRun = false;

    /** @var string[] 本次升级 --module/-m 作用域；空表示全量 */
    private array $scopedRegistryModules = [];

    /** Current non-hot command ID; passed explicitly to persistence consumers. */
    private string $setupOperationId = '';

    private ?SetupUpgradeMetrics $upgradeMetrics = null;

    /** Controller/Api 源指纹全员命中时跳过 route collect/commit */
    private bool $skipRouteCollect = false;

    /**
     * 本轮需重扫路由的模块；null=全量重扫；非空=seed+仅扫这些；[] 且 skipRouteCollect=全跳。
     * @var list<string>|null
     */
    private ?array $routeChangedModules = null;

    /** @var array<string, string> */
    private array $routeFingerprintPending = [];

    /** Model/Controller/menu 等源树本轮有变更时，禁止自动跳过 completeUpgrade */
    private bool $sourceTreeChanged = false;

    private array $preRouteSchemaStages = [];

    private array $resumeCompleted = [];
    /** -f/--force-menu：本轮升级必须强制菜单全量重收集 */
    private bool $forceMenuThisRun = false;

    /** 收尾关闭维护失败时置位，最终退出码必须非 0 */
    private bool $closeoutFailed = false;

    private ?UpgradeSession $upgradeSession = null;
    private bool $maintenanceClosed = true;

    private string $forceMenuReason = '';

    function __construct(
        private Printing $printing
    )
    {
        // 勿在构造函数里收集 extends/注册表：无升级锁、无 defer 上下文，且实例可能被多次构造，会导致顺序错乱或退化为逐模块递归扫描。
        // extends（generated/extends.php）须在 prepareUpgrade() 内、紧接「延迟注册表 + recollect 标记」之后作为第一步聚合，见该处步骤 4。
    }

    private function metrics(): SetupUpgradeMetrics
    {
        if ($this->upgradeMetrics === null) {
            $this->upgradeMetrics = new SetupUpgradeMetrics($this->printing);
        }

        return $this->upgradeMetrics;
    }

    /**
     * CLI 打印当前/峰值内存（委托 SetupUpgradeMetrics）。
     */
    private function noteSetupMemory(string $label): void
    {
        $this->metrics()->noteMemory($label);
    }

    /**
     * 在 setup:upgrade 因异常卸载/搬迁中断前，先清理这些模块遗留的 ACL / 菜单。
     *
     * @param string[] $moduleNames
     */
    private function cleanupMissingModuleAclResidues(array $moduleNames): void
    {
        $moduleNames = array_values(array_filter(array_unique($moduleNames)));
        if (empty($moduleNames)) {
            return;
        }

        try {
            /** @var EventsManager $eventsManager */
            $eventsManager = ObjectManager::getInstance(EventsManager::class);
            $eventData = [
                'module_names' => $moduleNames,
                'cleaned_count' => 0,
                'result' => null,
            ];
            $eventsManager->dispatch(self::EVENT_CLEANUP_MISSING_MODULE_ACL_RESIDUES, $eventData);
            $cleanedCount = (int)($eventData['cleaned_count'] ?? 0);
            if ($cleanedCount > 0) {
                $this->printing->note(__('已清理异常卸载模块 ACL/菜单残留 %{1} 条：%{2}', [
                    $cleanedCount,
                    implode(', ', $moduleNames),
                ]));
            }
        } catch (\Throwable $e) {
            $this->printing->warning(__('清理异常卸载模块 ACL/菜单残留失败：%{1}', [$e->getMessage()]));
        }
    }

    /**
     * 从 app/etc/modules.php 中移除异常卸载/搬迁的模块，避免下次升级仍报错。
     * 解决「module:remove 提示成功但再次 setup:upgrade 仍提示未找到」的问题。
     *
     * @param string[] $moduleNames
     */
    private function removeMissingModulesFromModulesFile(array $moduleNames): void
    {
        $moduleNames = array_values(array_filter(array_unique($moduleNames)));
        if (empty($moduleNames)) {
            return;
        }
        if (!is_file(Env::path_MODULES_FILE)) {
            return;
        }
        try {
            $list = Env::getInstance()->getModuleList(true);
            $changed = false;
            foreach ($moduleNames as $name) {
                if (isset($list[$name])) {
                    unset($list[$name]);
                    $changed = true;
                }
            }
            if ($changed) {
                /** @var ModuleHelperData $moduleData */
                $moduleData = ObjectManager::getInstance(ModuleHelperData::class);
                $moduleData->updateModules($list);
                $this->printing->note(__('已从 modules.php 中移除以下异常卸载的模块：%{1}', [implode(', ', $moduleNames)]));
            }
        } catch (\Throwable $e) {
            $this->printing->warning(__('从 modules.php 移除异常模块时失败：%{1}', [$e->getMessage()]));
        }
    }

    /**
     * 运行 composer dump-autoload 命令
     * 如果找不到 composer 命令则抛出异常
     * 
     * @return void
     * @throws Exception
     */
    private function cleanupMissingModuleSourcesBeforeRegistryRefresh(): void
    {
        $modules = Env::getInstance()->getModuleList(true);
        $missingModules = RegistryModulePresence::detectMissingSourceModules($modules);
        if ($missingModules === []) {
            return;
        }

        $this->printing->warning(__('检测到以下模块源目录已不存在，将在刷新注册表前移除：%{1}', [
            implode(', ', $missingModules),
        ]));
        $this->cleanupMissingModuleAclResidues($missingModules);
        $this->removeMissingModulesFromModulesFile($missingModules);
        Env::getInstance()->reload();
    }

    private function runComposerDump(): void
    {
        $composerStamp = null;
        $composerFp = null;
        if ($this->changeSet !== null && $this->changeSet->isEmpty()) {
            try {
                $composerStamp = $this->computeComposerDumpStamp();
                $composerFp = new SetupSourceFingerprint();
                if ($composerFp->matches('composer_dump', $composerStamp)) {
                    $this->printing->note(__('composer 依赖与模块变更均未变化，跳过 composer dump-autoload'));
                    return;
                }
            } catch (\Throwable) {
                $composerStamp = null;
                $composerFp = null;
            }
        }

        $this->printing->note(__('正在检查 composer 命令...'));
        
        // 检查 composer 命令是否存在
        $composerCommand = $this->findComposerCommand();
        
        if (!$composerCommand) {
            throw new Exception(__('未找到 composer 命令！请确保 composer 已安装并添加到系统 PATH 中。'));
        }
        
        $this->printing->note(__('找到 composer 命令: %{1}', [$composerCommand]));
        
        // 在运行 composer dump-autoload 之前，先清理 generated/code 目录
        // 这样可以避免 Composer 扫描不存在的拦截器文件
        $this->printing->note(__('正在清理 generated/code 目录...'));
        $this->cleanGeneratedCodeDirectory();
        
        $this->printing->note(__('正在运行 composer dump-autoload...'));
        
        // 执行 composer dump-autoload
        // 先切换到项目根目录
        $originalCwd = getcwd();
        try {
            chdir(BP);
        } catch (\Exception $e) {
            throw new Exception(__('无法切换到项目根目录: %{1}', [$e->getMessage()]));
        }
        
        try {
            /** @var System $system */
            $system = ObjectManager::getInstance(System::class);
            
            // 构建命令（不需要 cd，因为已经切换了目录）
            $command = $composerCommand . ' dump-autoload';
            
            $result = $system->exec($command);
            // 检查返回码
            $returnCode = $result['return_vars'] ?? -1;
            if (!$this->composerDumpAutoloadSucceeded($result['output'] ?? [], (int)$returnCode)) {
                $errorOutput = implode("\n", $result['output'] ?? []);
                throw new Exception(__('composer dump-autoload 执行失败（返回码: %{1}）: %{2}', [$returnCode, $errorOutput]));
            }
            
            $this->printing->success(__('✓ composer dump-autoload 执行成功。'));

            if ($composerFp !== null && $composerStamp !== null) {
                try {
                    $composerFp->set('composer_dump', $composerStamp);
                } catch (\Throwable) {
                }
            }
            
            // 输出 composer 的输出信息（如果有）
            if (!empty($result['output'])) {
                foreach ($result['output'] as $line) {
                    if (trim($line) !== '') {
                        $this->printing->printing($line);
                    }
                }
            }
        } catch (\Exception $e) {
            // 如果是我们抛出的异常，直接抛出
            if (strpos($e->getMessage(), 'composer dump-autoload') !== false || 
                strpos($e->getMessage(), '未找到 composer') !== false ||
                strpos($e->getMessage(), '无法切换到项目根目录') !== false) {
                throw $e;
            }
            // 其他异常也抛出
            throw new Exception(__('执行 composer dump-autoload 时发生错误: %{1}', [$e->getMessage()]));
        } finally {
            // 恢复原始工作目录
            if (isset($originalCwd) && $originalCwd) {
                @chdir($originalCwd);
            }
        }
    }
    
    private function computeComposerDumpStamp(): string
    {
        $parts = [];
        foreach (['composer.json', 'composer.lock', 'vendor/composer/autoload_static.php'] as $rel) {
            $path = rtrim((string)BP, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $parts[] = $rel . ':' . (is_file($path) ? (string)hash_file('sha256', $path) : 'missing');
        }
        return hash('sha256', implode("\n", $parts));
    }
    /**
     * 查找 composer 命令路径
     * 优先检查 extend/server/composer.phar，然后检查全局 composer 命令
     * 
     * @return string|null
     */
    private function findComposerCommand(): ?string
    {
        // 0. installer/runtime override
        $envComposerCommand = getenv('WELINE_COMPOSER_COMMAND');
        if (is_string($envComposerCommand) && trim($envComposerCommand) !== '') {
            exec($envComposerCommand . ' --version 2>&1', $envOutput, $envReturnCode);
            if ($this->composerVersionCheckPassed($envOutput, (int)$envReturnCode)) {
                return $envComposerCommand;
            }
        }

        // 1. 检查项目根目录下的 composer.phar
        // 注意：在 Windows 上，is_executable() 对 .phar 文件可能返回 false
        // 所以只要文件存在，就尝试使用 PHP 执行它
        $composerPhar = BP . 'composer.phar';
        if (file_exists($composerPhar)) {
            // 验证文件是否真的是 composer.phar（尝试执行 --version）
            $testCommand = PHP_BINARY . ' ' . escapeshellarg($composerPhar) . ' --version 2>&1';
            exec($testCommand, $testOutput, $testReturnCode);
            if ($this->composerVersionCheckPassed($testOutput, (int)$testReturnCode)) {
                return PHP_BINARY . ' ' . escapeshellarg($composerPhar);
            }
        }

        // 1. 检查 extend/server/composer.phar（安装脚本按 composer.json 自动下载，与 php/pgsql 同目录）
        $serverPhar = BP . 'extend' . DS . 'server' . DS . 'composer.phar';
        if (file_exists($serverPhar)) {
            $installerIni = BP . 'extend' . DS . 'server' . DS . 'php' . DS . 'php.installer.ini';
            $phpBinary = PHP_BINARY;
            if (file_exists($installerIni)) {
                $phpBinary .= ' -c ' . escapeshellarg($installerIni);
            }
            $testCommand = $phpBinary . ' ' . escapeshellarg($serverPhar) . ' --version 2>&1';
            exec($testCommand, $serverOutput, $serverReturnCode);
            if ($this->composerVersionCheckPassed($serverOutput, (int)$serverReturnCode)) {
                return $phpBinary . ' ' . escapeshellarg($serverPhar);
            }
        }

        // 2. 检查全局 composer 命令（Windows 使用 where，Linux/Mac 使用 which）
        $checkCommand = IS_WIN ? 'where composer' : 'which composer';
        exec($checkCommand . ' 2>&1', $output, $returnCode);
        
        if ($returnCode === 0 && !empty($output[0])) {
            $composerPath = trim($output[0]);
            // 验证找到的路径是否有效
            if (file_exists($composerPath)) {
                return $composerPath;
            }
            // 如果路径包含 composer，也尝试使用（可能是符号链接）
            if (strpos($composerPath, 'composer') !== false) {
                // 验证命令是否可用
                exec($composerPath . ' --version 2>&1', $verifyOutput, $verifyReturnCode);
                if ($this->composerVersionCheckPassed($verifyOutput, (int)$verifyReturnCode)) {
                    return $composerPath;
                }
            }
        }
        
        // 3. 尝试直接使用 composer（可能在 PATH 中）
        exec('composer --version 2>&1', $output, $returnCode);
        if ($this->composerVersionCheckPassed($output, (int)$returnCode)) {
            return 'composer';
        }
        
        return null;
    }

    private function composerVersionCheckPassed(array $output, int $returnCode): bool
    {
        if ($returnCode === 0) {
            return true;
        }

        return $this->composerOutputContains($output, 'Composer version');
    }

    private function composerDumpAutoloadSucceeded(array $output, int $returnCode): bool
    {
        if ($returnCode === 0) {
            return true;
        }

        return $this->composerOutputContains($output, 'Generated autoload files')
            || $this->composerOutputContains($output, 'Generating autoload files');
    }

    private function composerOutputContains(array $output, string $needle): bool
    {
        foreach ($output as $line) {
            if (stripos((string)$line, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
    

    /**
     * 清理 generated/code 目录
     * 在运行 composer dump-autoload 之前清理，避免扫描不存在的拦截器文件
     * 
     * @return void
     */
    private function cleanGeneratedCodeDirectory(): void
    {
        $generatedCodePath = BP . 'generated' . DS . 'code';

        try {
            if (is_dir($generatedCodePath)) {
                // 一次性删除整个目录（比逐文件 scandir + unlink 快数倍）
                if (PHP_OS_FAMILY === 'Windows') {
                    exec('rd /s /q ' . escapeshellarg(str_replace('/', '\\', $generatedCodePath)));
                } else {
                    exec('rm -rf ' . escapeshellarg($generatedCodePath));
                }
            }
            mkdir($generatedCodePath, 0755, true);
            $this->printing->success(__('✓ generated/code 目录已清理。'));
        } catch (\Exception $e) {
            // 清理失败不影响主流程，只记录警告
            $this->printing->warning(__('清理 generated/code 目录时发生错误: %{1}，将继续执行。', [$e->getMessage()]));
        }
    }

    /**
     * 清空缓存内容但保留运行时目录边界。
     *
     * setup:upgrade 可能由 root 执行，而 Web/WLS 通常由项目运行用户执行。
     * 删除整个 var/cache 会让后续重建目录继承 CLI 用户，导致运行时无法创建锁文件。
     *
     * 部署 webhook 常以 www 运行，而 BP 属主可能是部署账号（如 weline）：此时无法
     * chown 到 BP 属主。只要目录对当前进程可写，就不应让升级失败。
     *
     * 存活 Worker 可能在清空过程中回写 cache 条目：多轮重试后仍残留的可写路径仅告警，
     * 禁止因此中断整个 setup:upgrade。
     */
    private function clearCacheContentsPreservingRuntimeOwner(): void
    {
        $varDir = rtrim(VAR_DIR, '/\\');
        $cacheDir = $varDir . DS . 'cache';

        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            throw new \RuntimeException((string)__('无法创建缓存目录：%{1}', [$cacheDir]));
        }

        $remaining = [];
        $oldDir = $varDir . DS . 'cache.old.' . date('YmdHis') . '.' . getmypid();
        $moved = false;
        if (PHP_OS_FAMILY !== 'Windows' && @rename($cacheDir, $oldDir)) {
            $moved = true;
            if (!mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
                @rename($oldDir, $cacheDir);
                throw new \RuntimeException((string)__('无法重建缓存目录：%{1}', [$cacheDir]));
            }
            @mkdir($cacheDir . DS . 'frontend_worker', 0700, true);
            @chmod($cacheDir . DS . 'frontend_worker', 0700);
            @exec('rm -rf ' . escapeshellarg($oldDir) . ' > /dev/null 2>&1 &');
        }
        if (!$moved) {
            for ($pass = 1; $pass <= 3; $pass++) {
                $remaining = $this->clearCacheDirectoryPass($cacheDir);
                if ($remaining === []) {
                    break;
                }
                \usleep(50_000 * $pass);
            }
        }

        if ($remaining !== []) {
            $permissionBlocked = [];
            foreach ($remaining as $path) {
                $parent = \dirname($path);
                if (\is_writable($path) || \is_writable($parent) || \is_writable($cacheDir)) {
                    $this->printing->warning(__(
                        '无法彻底清理缓存路径（可能被运行中的 Worker 占用，已跳过）：%{1}',
                        [$path]
                    ));
                    continue;
                }
                $permissionBlocked[] = $path;
            }
            if ($permissionBlocked !== []) {
                throw new \RuntimeException((string)__(
                    '无法清理缓存路径：%{1}',
                    [\implode(', ', \array_slice($permissionBlocked, 0, 5))]
                ));
            }
        }

        // setup:upgrade 可能由 root 启动；项目根目录才代表部署时约定的运行身份。
        $runtimeOwner = @fileowner(BP);
        $runtimeGroup = @filegroup(BP);
        foreach ([$varDir, $cacheDir] as $runtimeDir) {
            if ($runtimeOwner !== false && function_exists('chown')) {
                @chown($runtimeDir, $runtimeOwner);
            }
            if ($runtimeGroup !== false && function_exists('chgrp')) {
                @chgrp($runtimeDir, $runtimeGroup);
            }
            @chmod($runtimeDir, 0775);
        }
        clearstatcache(true, $varDir);
        clearstatcache(true, $cacheDir);

        foreach ([$varDir, $cacheDir] as $runtimeDir) {
            $ownerMatch = $runtimeOwner === false || @fileowner($runtimeDir) === $runtimeOwner;
            $groupMatch = $runtimeGroup === false || @filegroup($runtimeDir) === $runtimeGroup;
            if ($ownerMatch && $groupMatch) {
                continue;
            }
            // www 跑 POST_DEPLOY 时无法把属主改回 BP（常为 weline）；可写即满足运行时。
            if (is_writable($runtimeDir)) {
                $this->printing->warning(__(
                    '缓存目录属主未能对齐到项目根（%{1}），但当前进程可写，已继续。',
                    [$runtimeDir]
                ));
                continue;
            }
            throw new \RuntimeException((string)__('无法恢复缓存目录所有权：%{1}', [$runtimeDir]));
        }
    }

    /**
     * @return list<string> 本轮仍残留的路径
     */
    private function clearCacheDirectoryPass(string $cacheDir): array
    {
        if (!\is_dir($cacheDir)) {
            return [];
        }

        clearstatcache(true, $cacheDir);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($cacheDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        // Worker session store must stay owner-private (0600/0700). Widening to 0664
        // during a failed unlink leaves Backend attestation permanently broken.
        $frontendWorkerPrefix = $cacheDir . DS . 'frontend_worker';
        $remaining = [];
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $isDir = !$item->isLink() && $item->isDir();
            $removed = $isDir ? @\rmdir($path) : @\unlink($path);
            if (!$removed && (\file_exists($path) || \is_link($path))) {
                $privateWorkerStore = \str_starts_with($path, $frontendWorkerPrefix . DS)
                    || $path === $frontendWorkerPrefix;
                @\chmod(
                    $path,
                    $isDir
                        ? ($privateWorkerStore ? 0700 : 0775)
                        : ($privateWorkerStore ? 0600 : 0664)
                );
                $removed = $isDir ? @\rmdir($path) : @\unlink($path);
            }
            if (!$removed && (\file_exists($path) || \is_link($path))) {
                $remaining[] = $path;
            }
        }

        return $remaining;
    }

    /**
     * @inheritDoc
     * 系统升级主流程，按照 SOLID 原则组织：
     * 1. 准备阶段：获取锁、检查系统状态、准备环境
     * 2. 执行阶段：收集注册表、执行升级、重新收集（如需要）
     * 3. 清理阶段：释放命令内 setup_upgrade.lock、关闭维护模式；顶层数据库访问租约由 CLI 入口保留至进程退出
     */
    public function execute(array $args = [], array $data = [])
    {
        $this->validateSupportedArgs($args);
        $this->validateStageArgument($args);

        // 检查是否为热更新模式
        if (isset($args['hot']) || isset($args['h'])) {
            $this->executeHotReload();
            return;
        }

        // Soak 排他：在 prepare/开维护之前拦截，避免中途污染 TOTAL_ERRORS=0 窗口。
        SoakExclusiveGate::assertClearForMaintenanceFlip('setup:upgrade');

        // setup:upgrade 全程跳过全局 DB 词典整表 hydrate（__() 进度文案仍可用源串/文件层）
        Parser::setSetupUpgradeLightDictionary(true);
        try {
            return $this->executeUpgradeWithLocks($args, $data);
        } finally {
            Parser::setSetupUpgradeLightDictionary(false);
        }
    }

    /**
     * 持锁执行升级主流程（由 execute() 在轻词典 flag 保护下调用）。
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $data
     */
    private function executeUpgradeWithLocks(array $args, array $data)
    {
        $lockFile = '';
        $lockHandle = null;
        $maintenanceEnabled = false;

        $databaseAccessLock = SetupDatabaseAccessLock::borrowCliBootstrapExclusiveLease();
        $databaseAccessLock ??= new SetupDatabaseAccessLock();
        $releaseTransferred = false;
        $exitCode = 0;
        try {
            if (SetupDatabaseAccessLock::borrowCliBootstrapExclusiveLease() === null) {
                // Entrypoint normally retains EX already. Direct callers still need
                // upgrade-priority wait semantics (intent + drain), not a single NB fail.
                $gateExit = \Weline\Framework\Console\EarlyDatabaseAccessGate::prepare(
                    ['bin/w', 'setup:upgrade'],
                );
                if ($gateExit !== null) {
                    return CommandResult::shortCircuit($gateExit);
                }
                $databaseAccessLock = SetupDatabaseAccessLock::borrowCliBootstrapExclusiveLease()
                    ?? $databaseAccessLock;
                if (SetupDatabaseAccessLock::borrowCliBootstrapExclusiveLease() === null
                    && !$databaseAccessLock->acquireExclusive()
                ) {
                    $message = DatabaseFreeTranslator::translate(
                        '系统升级文件门禁等待计划任务释放超时，本次升级未启动、未访问数据库；当前数据库驱动配置未被切换，请稍后再试。',
                        'Weline_Framework',
                    );
                    $this->printing->warning($message);
                    return CommandResult::shortCircuit(75);
                }
            }

            /** @var SetupOperationContext $operationContext */
            $operationContext = ObjectManager::getInstance(SetupOperationContext::class);

            $upgradeSucceeded = false;
            try {
                $this->setupOperationId = $operationContext->begin();
                $this->upgradeSession = new UpgradeSession(
                    $this->setupOperationId,
                    VAR_DIR . 'setup' . DIRECTORY_SEPARATOR . 'runs',
                    isset($args['keep-maintenance']),
                    isset($args['from-core-update']) ? 'core_update' : 'cli',
                );
                $this->upgradeSession->begin();
                if (isset($args['resume']) && is_string($args['resume']) && trim($args['resume']) !== '') {
                    $resumeDir = VAR_DIR . 'setup' . DIRECTORY_SEPARATOR . 'runs'
                        . DIRECTORY_SEPARATOR . trim($args['resume']);
                    $loaded = UpgradeSession::load($resumeDir);
                    if ($loaded !== null) {
                        $this->resumeCompleted = array_values(array_filter(
                            $loaded->completedStages(),
                            [UpgradeSession::class, 'isIdempotentStage'],
                        ));
                        $this->printing->note(__('续跑：跳过已完成幂等阶段 %{1}', [implode(', ', $this->resumeCompleted)]));
                    } else {
                        $this->printing->warning(__('续跑：未找到运行记录，按全量执行。'));
                    }
                }
                $discoverStartedNs = \hrtime(true);
                $this->changeSet = $this->buildChangeSet($this->readSetupState(), $this->snapshotModuleState());
                $this->registrationState = RegistrationState::fromChangeSet($this->changeSet);
                $this->upgradeSession->recordStage(
                    'discover',
                    'ok',
                    (\hrtime(true) - $discoverStartedNs) / 1_000_000,
                    $this->changeSet->toArray(),
                );
                $this->metrics()->start($this->setupOperationId);
                $lockFile = $this->getLockFile();
                // ========== 准备阶段 ==========
                $this->metrics()->begin('prepareUpgrade');
                try {
                    $this->prepareUpgrade($lockFile, $lockHandle, $args);
                } finally {
                    $this->metrics()->end('prepareUpgrade');
                }
                // 检查系统是否已安装
                if (!$this->checkSystemInstalled() && !$this->isRouteOnlyUpgradeRequest($args)) {
                    $this->releaseLock($lockHandle, $lockFile);
                    $exitCode = $this->handleSystemNotInstalled($args);
                    $upgradeSucceeded = ($exitCode === 0);
                } else {
                    // ========== 执行阶段 ==========
                    $this->metrics()->begin('executeUpgradeProcess');
                    try {
                        $this->upgradeSession->recordStage('execute', 'running', 0.0);
                        $executeStartedNs = \hrtime(true);
                        try {
                            $this->executeUpgradeProcess($args, $data, $maintenanceEnabled);
                        } catch (\Exception $e) {
                            $this->upgradeSession->recordStage(
                                'execute',
                                'failed',
                                (\hrtime(true) - $executeStartedNs) / 1_000_000,
                            );
                            $this->upgradeSession->fatal($e->getMessage());
                            throw $e;
                        }
                        $this->upgradeSession->recordStage(
                            'execute',
                            'ok',
                            (\hrtime(true) - $executeStartedNs) / 1_000_000,
                        );
                    } finally {
                        $this->metrics()->end('executeUpgradeProcess');
                    }

                    // ========== 完成阶段 ==========
                    $this->metrics()->begin('completeUpgrade');
                    try {
                        $this->completeUpgrade($args);
                    } finally {
                        $this->metrics()->end('completeUpgrade');
                    }
                    $upgradeSucceeded = true;
                    // 代码重载改由 CliCommandExecutedObserver 在 cleanup 关闭维护之后触发，
                    // 禁止在仍处维护态时 SIGUSR1/重载（否则易留下 Direct Worker 粘性门禁）。
                }

            } catch (\Exception $e) {
                $this->metrics()->setInterrupted(true);
                $this->printing->error(__('系统升级过程中发生错误：%{1}', [$e->getMessage()]));
                throw $e;
            } finally {
                try {
                    // ========== 清理阶段 ==========
                    $this->cleanupUpgrade(
                        $lockHandle,
                        $lockFile,
                        $maintenanceEnabled,
                        isset($args['keep-maintenance'])
                    );
                } finally {
                    try {
                        $this->metrics()->printOverview();
                    } catch (\Throwable) {
                    }
                    // Clear process context after release attempt; DB bindings stay if release failed.
                    $this->setupOperationId = '';
                    $operationContext->clear();
                }
            }

            if ($this->closeoutFailed && $exitCode === 0) {
                $exitCode = 1;
            }
            $exitCode = $this->closeoutUpgradeSession($exitCode);

            $result = CommandResult::deferFinalizer([$databaseAccessLock, 'release'], $exitCode);
            $releaseTransferred = true;
            return $result;
        } finally {
            if (!$releaseTransferred) {
                $databaseAccessLock->release();
            }
        }
    }

    private function closeoutUpgradeSession(int $exitCode): int
    {
        if ($this->upgradeSession === null) {
            return $exitCode;
        }
        $this->upgradeSession->recordMetrics($this->metrics()->snapshot());
        $sessionExit = $this->upgradeSession->closeout($this->maintenanceClosed);
        $this->upgradeSession = null;
        if ($exitCode === 0 && $sessionExit === 0) {
            $stateDir = VAR_DIR . 'setup';
            if (!is_dir($stateDir)) {
                @mkdir($stateDir, 0775, true);
            }
            @file_put_contents(
                $stateDir . DIRECTORY_SEPARATOR . 'state.json',
                json_encode(['schema_version' => 1, 'modules' => $this->snapshotModuleState()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
            );
        }
        return $exitCode === 0 ? $sessionExit : $exitCode;
    }

    private function buildChangeSet(array $previous, array $current): ChangeSet
    {
        return new ChangeSet($previous, $current, []);
    }

    private function snapshotModuleState(): array
    {
        $out = [];
        foreach (Env::getInstance()->getModuleList() as $name => $data) {
            $out[(string)$name] = [
                'version' => (string)($data['version'] ?? ''),
                'status' => (bool)($data['status'] ?? true),
                'fingerprint' => method_exists($this, 'moduleFileFingerprint')
                    ? ''
                    : '',
            ];
        }
        return $out;
    }

    private function readSetupState(): array
    {
        $path = VAR_DIR . 'setup' . DIRECTORY_SEPARATOR . 'state.json';
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) && is_array($data['modules'] ?? null) ? $data['modules'] : [];
    }

    /**
     * @return bool true when WLS sync succeeded or no running instance needed sync
     */
    private function syncWlsMaintenanceMode(bool $enabled): bool
    {
        try {
            $dispatchService = ObjectManager::getInstance(RuntimeProviderResolver::class)
                ->resolve(RuntimeControlBroadcasterInterface::class);
            if (!$dispatchService instanceof RuntimeControlBroadcasterInterface) {
                return true;
            }
            $result = $dispatchService->setMaintenanceMode($enabled);
            // 控制面在负载高时可能短暂读超时（"读取控制命令响应失败"）：启用维护模式
            // 重试几次，避免一次读超时直接打断整个 setup:upgrade 把站点留在半发布态。
            if ($enabled && empty($result['success']) && !empty($result['attempted'] ?? [])) {
                for ($attempt = 1; $attempt <= 2; $attempt++) {
                    \Weline\Framework\Runtime\SchedulerSystem::usleep(1500000);
                    $retry = $dispatchService->setMaintenanceMode($enabled);
                    if (!empty($retry['success'])) {
                        $result = $retry;
                        break;
                    }
                    $result = $retry;
                }
            }

            $skipped = $result['skipped_by_instance'] ?? [];
            if ($skipped !== []) {
                foreach ($skipped as $name => $reason) {
                    $this->printing->warning(__('WLS 实例 %{1} 已跳过维护同步：%{2}', [$name, $reason]));
                }
            }

            if (($result['attempted'] ?? []) === []) {
                return true;
            }

            if (!empty($result['success'])) {
                $this->printing->note(__('WLS 维护模式已同步：%{1}', [$result['message'] ?? 'ok']));
                return true;
            }

            $failed = $result['failed_by_instance'] ?? [];
            $aliveFailures = [];
            foreach ($failed as $name => $message) {
                $msg = (string)$message;
                if ($this->isDeadInstanceMaintenanceFailure($msg)) {
                    $this->printing->warning(__('WLS 实例 %{1} 视为已死亡并跳过：%{2}', [$name, $msg]));
                    continue;
                }
                $aliveFailures[$name] = $msg;
            }

            if ($aliveFailures === []) {
                $this->printing->warning(__('WLS 维护模式同步：无存活失败实例（死亡实例已跳过）'));
                return true;
            }

            $detail = implode('; ', array_map(
                static fn ($n, $m) => $n . ': ' . $m,
                array_keys($aliveFailures),
                array_values($aliveFailures)
            ));
            if ($enabled) {
                throw new Exception(__('WLS 维护模式启用失败（存活实例）：%{1}', [$detail]));
            }
            $this->printing->warning(__('WLS 维护模式同步未完全成功：%{1}', [$detail]));
            return false;
        } catch (Exception $e) {
            throw $e;
        } catch (\Throwable $throwable) {
            if ($enabled) {
                throw new Exception(__('WLS 维护模式同步失败：%{1}', [$throwable->getMessage()]), 0, $throwable);
            }
            $this->printing->warning(__('WLS 维护模式同步失败：%{1}', [$throwable->getMessage()]));
            return false;
        }
    }

    private function isDeadInstanceMaintenanceFailure(string $message): bool
    {
        $lower = strtolower($message);
        return str_contains($lower, 'connection refused')
            || str_contains($lower, 'no such process')
            || str_contains($lower, 'unauthorized control command')
            || str_contains($message, '实例未运行')
            || str_contains($message, 'Master 未运行');
    }

    /**
     * 严格校验 setup:upgrade 参数，避免误传参数被静默忽略
     *
     * @param array $args
     * @return void
     * @throws Exception
     */
    private function validateStageArgument(array $args): void
    {
        if (!array_key_exists('stage', $args)) {
            return;
        }
        $raw = $args['stage'];
        $codes = is_array($raw) ? $raw : explode(',', (string)$raw);
        $codes = array_values(array_filter(array_map(static fn($v) => trim((string)$v), $codes), static fn($v) => $v !== ''));
        if ($codes === []) {
            throw new Exception(__('--stage 需要一个阶段 code；可选：%{1}', [implode(', ', self::STAGE_CODES_ORDERED)]));
        }
        $unknown = array_diff($codes, self::STAGE_CODES_ORDERED);
        if ($unknown !== []) {
            throw new Exception(__('未知阶段 code：%{1}。可选：%{2}', [implode(', ', $unknown), implode(', ', self::STAGE_CODES_ORDERED)]));
        }
    }

    private function validateSupportedArgs(array $args): void
    {
        $unknownArgs = [];
        foreach ($args as $key => $value) {
            // 数字键为位置参数（模块名），不参与选项校验
            if (is_int($key) || ctype_digit((string) $key)) {
                continue;
            }
            // 控制台框架注入的内部参数，不作为命令选项
            if ($key === 'command') {
                continue;
            }
            $normalizedKey = $this->normalizeArgKey((string) $key);
            if ($normalizedKey === '') {
                continue;
            }
            if (
                !in_array($key, self::SUPPORTED_ARG_KEYS, true)
                && !in_array($normalizedKey, self::SUPPORTED_ARG_KEYS, true)
            ) {
                $unknownArgs[] = $this->formatArgForDisplay((string) $key);
            }
        }
        if ($unknownArgs === []) {
            return;
        }
        $unknownArgs = array_values(array_unique($unknownArgs));
        sort($unknownArgs);
        $message = DatabaseFreeTranslator::translate(
            '指定了不存在的参数：%{1}。可用参数：%{2}',
            'Weline_Framework',
        );
        throw new Exception(str_replace(
            ['%{1}', '%{2}'],
            [implode(', ', $unknownArgs), implode(', ', self::SUPPORTED_ARGS_DISPLAY)],
            $message,
        ));
    }

    private function isRouteOnlyUpgradeRequest(array $args): bool
    {
        return isset($args['route']) && !isset($args['model']);
    }

    private function normalizeArgKey(string $argKey): string
    {
        return ltrim(trim($argKey), '-');
    }

    private function formatArgForDisplay(string $argKey): string
    {
        if (str_starts_with($argKey, '--') || str_starts_with($argKey, '-')) {
            return $argKey;
        }
        if (strlen($argKey) === 1) {
            return '-' . $argKey;
        }
        return '--' . $argKey;
    }
    
    /**
     * 准备升级：获取锁、清理环境、运行 composer
     * 
     * @param string $lockFile 锁文件路径
     * @param mixed $lockHandle 锁句柄（引用传递）
     * @param array $args 命令参数
     * @return void
     * @throws Exception
     */
    private function prepareUpgrade(string $lockFile, &$lockHandle, array $args = []): void
    {
        // 1. 获取文件锁
        try {
            $lockHandle = $this->acquireLock($lockFile);
            if ($lockHandle === null) {
                $this->printing->warning(__('系统升级命令正在执行中，请稍后再试。'));
                $this->printing->note(__('如果确认没有其他升级进程在运行，可以手动删除锁文件：%{1}', [$lockFile]));
                throw new Exception((string)__('系统升级命令锁正在被占用。'));
            }
        } catch (\Exception $e) {
            $this->printing->error(__('获取升级锁失败：%{1}', [$e->getMessage()]));
            throw $e;
        }
        
        // 2. 启用延迟注册表更新模式（优化：避免每个模块注册时都触发完整的注册表更新）
        // 遵循SOLID原则：单一职责 - 注册表更新由顶层统一管理
        Handle::setDeferRegistryUpdate(true);
        $this->printing->note(__('已启用延迟注册表更新模式（批量优化）'));
        
        // 3. 创建标识符文件，标记需要再次收集（升级过程中可能有新模块安装）
        $this->createRecollectFlag();

        // 4. 最先聚合框架注册表（含 generated/extends.php）。须先于 composer 与后续收集，否则易退化为逐模块递归扫描。
        $this->printing->note(__('正在准备系统环境...'));
        $argsModule = $this->parseModuleArgs($args);
        $this->scopedRegistryModules = $argsModule;
        $this->preRegisterDiscoveredModulesForRegistryBootstrap($argsModule);
        $this->compileAndInstallBootstrapProviderRegistry();
        $this->collectFrameworkRegistries(true, $argsModule);

        // 5. composer dump-autoload（刷新类映射，供后续模块升级与运行时加载）
        if ($this->shouldSkipComposerDump($args)) {
            $this->printing->note(__('已跳过 composer dump-autoload（快速更新模式）'));
        } else {
            $this->runComposerDump();
        }

        // 6. 环境依赖检测
        $this->checkEnvironmentDependencies($args);

        // 6b. --force-menu：清除 menu:* 指纹并强制下一轮全量重解析（-f 不再捆绑菜单全量，见方法注释）
        $this->requestForceMenuCollectIfNeeded($args);

        // 7. 验证框架约束规则（必须在模块升级前验证，遵循框架约束）
        $this->validateFrameworkRules($args);
    }

    /**
     * --force-menu：强制菜单全量重收集。
     *
     * 2026-10-28 起 -f/--force 不再触发菜单全量：菜单增删改只来自 menu.xml 或模块激活集变化，
     * MenuXmlReader 的源指纹（menu:<module> + menu:active_set）与「ACL 产物为空禁止跳过」兜底
     * 已覆盖真实变更；-f 捆绑全量重解析使线上每次部署固定走最慢路径（实测本机 --force-menu
     * 单段 >15 分钟未完，暖增量全程仅 18.3s）。-f 保留语义：跳过环境检测 + 门禁侧强制收回 setup DB 锁。
     */
    private function requestForceMenuCollectIfNeeded(array $args): void
    {
        if (!isset($args['force-menu'])) {
            return;
        }
        $this->forceMenuThisRun = true;
        $this->forceMenuReason = '--force-menu';
        // Force-full menu is applied by Backend Observer via before_route_collection eventData.
    }

    /**
     * Merge force_menu payload into Setup before_route_collection event data.
     *
     * @param array<string, mixed> $eventData
     * @return array<string, mixed>
     */
    private function withForceMenuEventData(array $eventData): array
    {
        if (!$this->forceMenuThisRun) {
            return $eventData;
        }
        $eventData['force_menu'] = true;
        $eventData['force_menu_reason'] = $this->forceMenuReason !== ''
            ? $this->forceMenuReason
            : 'setup:upgrade menu-collect';

        return $eventData;
    }

    private function releaseForceMenuHold(): void
    {
        if (!$this->forceMenuThisRun) {
            return;
        }
        try {
            /** @var EventsManager $eventsManager */
            $eventsManager = ObjectManager::getInstance(EventsManager::class);
            $eventsManager->dispatch('Weline_Framework_Setup::upgrade_after', [
                'force_menu_release' => true,
            ]);
        } catch (\Throwable) {
        }
        $this->forceMenuThisRun = false;
        $this->forceMenuReason = '';
    }

    private function shouldSkipComposerDump(array $args): bool
    {
        return isset($args['skip-composer-dump']) || isset($args['skip-classmap']);
    }

    /**
     * Publish the authoritative module provider map before registry refreshers
     * consume module-owned contracts during a generated-free cold bootstrap.
     */
    private function compileAndInstallBootstrapProviderRegistry(): void
    {
        $outputDirectory = BP . 'generated' . DS . 'framework';
        $registryFile = $outputDirectory . DS . 'modules.php';
        $cliPublisher = AtomicCompiledFilePublisher::forCli();
        $writer = new CompiledPhpArrayWriter($cliPublisher);
        try {
            $compiled = (new ModuleRegistryCompiler(null, null, $writer))->compile(
                BP . 'app' . DS . 'code' . DS . 'Weline',
                $registryFile,
            );
        } catch (\Throwable $e) {
            $holder = AtomicCompiledFilePublisher::formatLockHolder($outputDirectory);
            $this->printing->error(__(
                'Bootstrap 模块注册表写入等待框架编译锁失败：%{1}；%{2}',
                [$e->getMessage(), $holder]
            ));
            throw $e;
        }

        $providerRegistry = new ServiceProviderRegistry($registryFile);
        ObjectManager::replaceServiceProviderRegistry($providerRegistry);

        // Command bootstrap may already have shared concrete registry/resolver
        // instances that permanently cached the generated-free empty result.
        ObjectManager::removeInstance(ServiceProviderRegistry::class);
        ObjectManager::removeInstance(RuntimeProviderResolver::class);
        ObjectManager::setInstance(ServiceProviderRegistry::class, $providerRegistry);
        RegistryProgress::count(
            'Bootstrap provider registry installed',
            count($compiled['modules'] ?? []),
            'modules',
        );
    }
    
    /**
     * 环境依赖检测
     *
     * 在 extends 聚合与 composer dump-autoload 之后执行。
     * 如果检测不通过，提示用户并提供自动修复选项。
     * 
     * @param array $args 命令参数
     * @return void
     */
    private function checkEnvironmentDependencies(array $args): void
    {
        // 检查是否跳过环境检测（支持 --force, --skip-env-check, -s）
        if (isset($args['skip-env-check']) || isset($args['s']) || isset($args['force']) || isset($args['f'])) {
            $this->printing->note(__('已跳过环境依赖检测'));
            return;
        }
        
        $this->printing->note(__('正在检测环境依赖...'));
        
        try {
            // 获取收集器和检查器
            /** @var \Weline\Framework\Env\Service\EnvRequirementsCollector $collector */
            $collector = ObjectManager::getInstance(\Weline\Framework\Env\Service\EnvRequirementsCollector::class);
            
            /** @var \Weline\Framework\Env\Service\EnvChecker $checker */
            $checker = ObjectManager::getInstance(\Weline\Framework\Env\Service\EnvChecker::class);
            
            // 收集环境需求
            $requirements = $collector->collect();
            
            // 执行检测
            $checker->setRequirements($requirements);
            $result = $checker->check();
            
            if (!$result->hasError()) {
                $this->printing->success(__('✓ 环境依赖检测通过'));
                return;
            }
            
            // 环境检测不通过，直接尝试自动修复
            $this->printing->warning(__('环境依赖检测未通过，正在自动修复...'));
            $this->printing->note('');
            
            /** @var \Weline\Framework\Env\Console\Env\Install $envInstall */
            $envInstall = ObjectManager::getInstance(\Weline\Framework\Env\Console\Env\Install::class);
            $envInstall->execute(['y' => true], []);
            
            // 修复后重新检测
            $this->printing->note(__('自动修复完成，重新检测环境...'));
            $requirements = $collector->collect();
            $checker->setRequirements($requirements);
            $result = $checker->check();
            
            if (!$result->hasError()) {
                $this->printing->success(__('✓ 环境问题已全部修复'));
            } else {
                // 仍有问题，显示详情并询问用户
                $this->printing->warning(__('部分问题未能自动修复：'));
                $this->printing->note('');
                
                if ($result->getPhpVersionIssue()) {
                    $this->printing->error(__('PHP 版本问题: %{issue}', ['issue' => $result->getPhpVersionIssue()]));
                }
                
                $missing = $result->getMissingExtensions();
                if (!empty($missing)) {
                    $this->printing->error(__('缺失的扩展: %{exts}', ['exts' => implode(', ', $missing)]));
                }
                
                $disabled = $result->getDisabledFunctions();
                if (!empty($disabled)) {
                    $this->printing->error(__('被禁用的函数: %{funcs}', ['funcs' => implode(', ', $disabled)]));
                }
                
                $unsatisfied = $result->getUnsatisfiedItems();
                if (!empty($unsatisfied)) {
                    foreach ($unsatisfied as $item) {
                        $name = $item['name'] ?? __('未命名');
                        $this->printing->error(__('未满足的依赖: %{name}', ['name' => $name]));
                    }
                }
                
                $this->printing->note('');
                $this->printing->warning(__('您可以选择：'));
                $this->printing->note(__('1. 仍继续升级（可能导致问题）'));
                $this->printing->note(__('2. 退出升级，手动修复后重试'));
                $this->printing->setup(__('请选择 (1/2)：'));
                
                /** @var \Weline\Framework\App\System $system */
                $system = ObjectManager::getInstance(\Weline\Framework\App\System::class);
                $input = trim($system->input() ?? '');
                
                if ($input === '1') {
                    $this->printing->warning(__('您选择继续升级，可能会遇到问题'));
                } else {
                    $this->printing->note(__('升级已取消'));
                    $this->printing->note(__('请运行 php bin/w env:check 查看环境问题'));
                    $this->printing->note(__('运行 php bin/w env:install 尝试自动修复'));
                    throw new Exception(__('用户选择退出升级'));
                }
            }
            
        } catch (Exception $e) {
            if (strpos($e->getMessage(), '用户选择') !== false) {
                throw $e;
            }
            // 环境检测本身出错，记录警告但不阻断升级
            w_log_warning(__('环境依赖检测出错: %{1}', [$e->getMessage()]), [], 'setup/env_check.log');
            $this->printing->warning(__('环境依赖检测出错：%{1}，继续执行升级...', [$e->getMessage()]));
        }
    }
    
    /**
     * 验证框架约束规则
     *
     * schema-only stage profile 排除 category=frontend；完整 upgrade 仍跑全部规则。
     * 禁止产品级 --skip-frontend-rules 逃逸旗。
     *
     * @param array<string, mixed> $args
     * @throws Exception 如果有任何规则验证失败
     */
    private function validateFrameworkRules(array $args = []): void
    {
        try {
            /** @var RulesManager $rulesManager */
            $rulesManager = ObjectManager::getInstance(RulesManager::class);
            if ($this->isSchemaOnlyRulesProfile($args)) {
                $this->printing->note(__(
                    '升级意图为 schema-only stage profile：排除 category=frontend 规则（Theme 归属仍由完整 upgrade / frontend:check 覆盖）'
                ));
                $rulesManager->validateExcluding(['frontend']);
            } else {
                $rulesManager->validateAll();
            }
        } catch (Exception $e) {
            // 规则验证失败，必须停止升级
            // 这是框架约束，不允许继续执行
            throw $e;
        } catch (\Throwable $e) {
            // 规则管理器本身的错误（如找不到规则类等），也停止升级
            // 确保规则系统正常工作
            $this->printing->error(__('框架约束规则系统错误：%{1}', [$e->getMessage()]));
            throw new Exception(__('框架约束规则系统错误，无法继续升级。请检查规则系统配置。'));
        }
    }

    /**
     * Schema-only stage profile: --stage 已给出且每一项都属于 schema 强绑定子集。
     *
     * @param array<string, mixed> $args
     */
    private function isSchemaOnlyRulesProfile(array $args): bool
    {
        if (!isset($args['stage'])) {
            return false;
        }
        $stageFilter = is_array($args['stage'])
            ? $args['stage']
            : array_map('trim', explode(',', (string)$args['stage']));
        $stageFilter = array_values(array_filter($stageFilter, static fn($s) => $s !== ''));
        if ($stageFilter === []) {
            return false;
        }
        $schemaStages = [
            self::STAGE_FRAMEWORK_DB_BOOTSTRAP,
            self::STAGE_EAV_SCHEMA,
            self::STAGE_SCHEMA_DIFF,
            self::STAGE_MODULE_SETUP,
            self::STAGE_DATABASE_UPDATE,
        ];
        foreach ($stageFilter as $stage) {
            if (!in_array((string)$stage, $schemaStages, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 执行升级流程：维护模式、模块升级、注册表重新收集
     * 
     * @param array $args 命令参数
     * @param array $data 命令数据
     * @param bool $maintenanceEnabled 维护模式状态（引用传递）
     * @return void
     * @throws Exception
     */
    private function executeUpgradeProcess(array $args, array $data, bool &$maintenanceEnabled): void
    {
        // Soak / 长稳窗口：禁止 setup:upgrade 翻维护，避免店面 503「网站维护」污染 TOTAL_ERRORS=0。
        SoakExclusiveGate::assertClearForMaintenanceFlip('setup:upgrade');

        // 1. 启用维护模式
        Env::getInstance()->setConfig('system.maintenance', true);
        $this->syncWlsMaintenanceMode(true);
        $maintenanceEnabled = true;
        $this->printing->note(__('系统已设置为维护模式，开始执行升级...'));
        
        // 2. 执行模块升级流程
        $this->executeModuleUpgrade($args, $data);
        
        // 3. 检测是否有模块被安装或升级，如果有则重新收集注册表
        if ($this->hasModuleInstalledOrUpgraded) {
            $this->printing->note(__('检测到模块安装或升级，正在重新收集注册表信息...'));
            $this->recollectRegistryAfterModuleChange();
        }
        
        // 4. 触发系统升级后事件（传递部分更新模式参数）
        /**@var EventsManager $eventsManager */
        $eventsManager = ObjectManager::getInstance(EventsManager::class);
        // 检查是否指定了部分更新模式
        $doModel = isset($args['model']);
        $doRoute = isset($args['route']);
        $isPartialUpgrade = $doModel || $doRoute;
        $eventData = [
            'is_partial_upgrade' => $isPartialUpgrade,
            'route_only' => $doRoute && !$doModel,
            'model_only' => $doModel,
            'args' => $args,
            'operation_id' => $this->setupOperationId,
            'migrations_already_run' => true,
            'changed_modules' => $this->registrationState?->dirtyModules() ?? [],
        ];
        RegistryProgress::run(function () use ($eventsManager, $eventData): void {
            RegistryProgress::section('setup:upgrade after observers');
            RegistryProgress::log('upgrade_after dispatch started');
        $this->metrics()->begin('upgrade_after');
        try {
            $eventsManager->dispatch('Weline_Framework_Setup::upgrade_after', $eventData);
        } finally {
            $this->metrics()->end('upgrade_after');
        }
        RegistryProgress::log('upgrade_after dispatch finished');
        });
        
        // 5. 检查是否需要再次收集（升级过程中可能有新模块安装）
        $this->checkAndRecollectIfNeeded();
    }
    
    /**
     * 完成升级：显示成功信息
     *
     * @param array $args 命令参数（用于 --skip-reflection-compile 等）
     * @return void
     */
    private function completeUpgrade(array $args = []): void
    {
        if ($this->shouldRunBackgroundOptimize($args)) {
            // 仅显式请求时异步执行；默认升级必须等待优化完成后才能报告成功。
            $this->startBackgroundOptimize($args);
        } else {
            $this->generateOptimizationCache($args);
        }

        if (!isset($args['keep-logs'])) {
            $this->pruneStaleVarLogs();
        }

        // 收尾：把 worker 启动预热产物算好落盘（worker 启动只读，不再各自组装）。
        try {
            \Weline\Framework\Service\Warmup\WarmupTaskRegistry::discover();
            $warmupTasks = \Weline\Framework\Service\Warmup\WarmupTaskRegistry::all();
            if ($warmupTasks !== []) {
                $warmupResolver = \Weline\Framework\Service\Warmup\WarmupResolver::createDefault();
                foreach ($warmupTasks as $warmupTask) {
                    try {
                        $warmupResolver->prime($warmupTask);
                        $this->printing->note(\sprintf('%s: %s', (string)__('预热产物'), $warmupTask->name()));
                    } catch (\Throwable) {
                        // 单个任务失败不影响升级结果
                    }
                }
            }
        } catch (\Throwable) {
        }

        $this->printing->success(__('系统升级完成！'));
    }

    /**
     * 更新收尾清理 var 下无主日志（有界、只删历史文件，不动当前活动日志）。
     *
     * 背景：`var/process/*.log`（队列/进程一次性日志）与 `var/log/{other,deploy,queue,cron,wls}`
     * 下的历史分片只增不减，changanhanfu 实测 `var/process` 已到 170MB（8 个 i18n AI 队列日志
     * 各 20MB），叠加磁盘 76% 会拖慢每次更新。这里按目录 + 文件龄白名单清理：
     * - var/process：`*.log|*.out|*.err` 超过 24 小时删除（一次性进程日志）
     * - var/log/{other,deploy,queue,cron,wls}：`*.log*` 超过 14 天删除
     * - var/log/debug|tmp：超过 3 天删除
     * 顶层活动日志（php_error.log / error.log / exception.log / info.log / warning.log /
     * crash.log 等）永不触碰。
     */
    private function pruneStaleVarLogs(): void
    {
        $varRoot = \rtrim((string)BP, '/\\') . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR;
        $plan = [
            ['dir' => $varRoot . 'process', 'globs' => ['*.log', '*.out', '*.err'], 'seconds' => 86400],
            ['dir' => $varRoot . 'log' . DIRECTORY_SEPARATOR . 'other', 'globs' => ['*.log', '*.log.*'], 'seconds' => 1209600],
            ['dir' => $varRoot . 'log' . DIRECTORY_SEPARATOR . 'deploy', 'globs' => ['*.log', '*.log.*'], 'seconds' => 1209600],
            ['dir' => $varRoot . 'log' . DIRECTORY_SEPARATOR . 'queue', 'globs' => ['*.log', '*.log.*'], 'seconds' => 1209600],
            ['dir' => $varRoot . 'log' . DIRECTORY_SEPARATOR . 'cron', 'globs' => ['*.log', '*.log.*'], 'seconds' => 1209600],
            ['dir' => $varRoot . 'log' . DIRECTORY_SEPARATOR . 'wls', 'globs' => ['*.log', '*.log.*'], 'seconds' => 1209600],
            ['dir' => $varRoot . 'log' . DIRECTORY_SEPARATOR . 'debug', 'globs' => ['*.log', '*.log.*'], 'seconds' => 259200],
            ['dir' => $varRoot . 'log' . DIRECTORY_SEPARATOR . 'tmp', 'globs' => ['*.log', '*.log.*'], 'seconds' => 259200],
        ];
        $now = \time();
        $maxFiles = 5000;
        $deleted = 0;
        $bytes = 0;
        $capped = false;
        foreach ($plan as $rule) {
            $dir = (string)$rule['dir'];
            if (!\is_dir($dir)) {
                continue;
            }
            foreach ((array)$rule['globs'] as $glob) {
                foreach (\glob($dir . DIRECTORY_SEPARATOR . $glob) ?: [] as $file) {
                    if ($deleted >= $maxFiles) {
                        $capped = true;
                        break 3;
                    }
                    if (!\is_file($file) || \is_link($file)) {
                        continue;
                    }
                    $mtime = @\filemtime($file);
                    if ($mtime === false || ($now - $mtime) < (int)$rule['seconds']) {
                        continue;
                    }
                    $size = (int)@\filesize($file);
                    if (@\unlink($file)) {
                        $deleted++;
                        $bytes += \max(0, $size);
                    }
                }
            }
        }
        if ($deleted > 0) {
            $this->printing->success(__('✓ 已清理无主历史日志 %{1} 个，释放 %{2} MB', [
                (string)$deleted,
                \number_format($bytes / 1048576, 1),
            ]));
        }
        if ($capped) {
            $this->printing->warning(__('历史日志清理达到单次上限 %{1} 个，剩余留待下次更新。', [(string)$maxFiles]));
        }
    }

    /**
     * 默认同步完成优化；旧 --sync / --skip-background-optimize 继续作为兼容性同步选项。
     */
    private function shouldRunBackgroundOptimize(array $args): bool
    {
        if (isset($args['sync']) || isset($args['skip-background-optimize'])) {
            return false;
        }

        if (isset($args['background-optimize'])) {
            return true;
        }
        try {
            return (bool)Env::getInstance()->getConfig('setup.optimize.background', true);
        } catch (\Throwable) {
            return true;
        }
    }
    
    /**
     * 在后台启动优化缓存生成任务
     * 
     * 使用 Processer::create() 创建后台进程执行 setup:background-optimize 命令。
     * 这样可以避免类映射、PSR-4 映射和反射编译占用升级主流程时间。
     *
     * @param array $args 命令参数
     * @return void
     */
    private function startBackgroundOptimize(array $args = []): void
    {
        $this->printing->note(__('正在启动后台优化任务...'));
        
        $phpBin = PHP_BINARY ?: 'php';
        $binW = BP . 'bin' . DIRECTORY_SEPARATOR . 'w';
        
        // 构建命令（命令名根据类名自动转换为 setup:backgroundoptimize）
        $cmd = '"' . $phpBin . '" "' . $binW . '" setup:backgroundoptimize';
        
        // 传递跳过反射编译参数
        if (isset($args['skip-reflection-compile']) || isset($args['skip-reflect'])) {
            $cmd .= ' --skip-reflection-compile';
        }

        // 传递跳过框架运行时编译参数
        if (isset($args['skip-framework-compile'])) {
            $cmd .= ' --skip-framework-compile';
        }

        // 传递跳过 classmap 参数
        if (isset($args['skip-classmap'])) {
            $cmd .= ' --skip-classmap';
        }
        
        // 添加进程名标识
        $processName = 'weline-setup-background-optimize-' . time();
        $cmd .= ' --name=' . $processName;
        
        try {
            // 使用进程管理器在后台启动任务（非阻塞）
            $pid = \Weline\Framework\System\Process\Processer::create($cmd, false);
            
            if ($pid > 0) {
                $this->printing->success(__('✓ 后台优化任务已启动 (PID: %{1})', [$pid]));
                $this->printing->note(__('  优化内容：类映射缓存、PSR-4 映射、framework:compile、反射编译'));
                $this->printing->note(__('  日志文件：var/log/setup_background_optimize.log'));
            } else {
                // 启动失败，回退到同步执行
                $this->printing->warning(__('后台任务启动失败，改为同步执行...'));
                $this->generateOptimizationCache($args);
            }
        } catch (\Throwable $e) {
            // 启动失败，回退到同步执行
            $this->printing->warning(__('后台任务启动异常: %{1}，改为同步执行...', [$e->getMessage()]));
            $this->generateOptimizationCache($args);
        }
    }
    
    /**
     * 生成优化缓存：类映射和 PSR-4 映射
     * 这些缓存在运行时只读取，不更新，以提高性能
     *
     * @param array $args 命令参数（支持 --skip-reflection-compile / --skip-reflect）
     * @return void
     */
    private function optimizeStageKeys(): array
    {
        return ['classmap', 'psr4', 'extends', 'framework', 'reflection'];
    }

    private function shouldRunOptimizeStage(string $key, array $args): bool
    {
        if (in_array($key, $this->resumeCompleted, true)) {
            return false;
        }
        return match ($key) {
            'classmap' => !isset($args['skip-classmap']),
            'psr4' => true,
            'extends' => !isset($args['skip-extends-rebuild']),
            'framework' => !isset($args['skip-framework-compile']),
            'reflection' => !isset($args['skip-reflection-compile']) && !isset($args['skip-reflect']),
            default => true,
        };
    }

    private function buildOptimizePipeline(array $args): StagePipeline
    {
        $session = $this->upgradeSession ?? new UpgradeSession('optimize-' . getmypid(), VAR_DIR . 'setup' . DIRECTORY_SEPARATOR . 'runs');
        $pipeline = new StagePipeline($session);
        $make = function (string $key, array $requires, bool $shouldRun, callable $run): UpgradeStageInterface {
            return new class($key, $requires, $shouldRun, $run) implements UpgradeStageInterface {
                public function __construct(private string $k, private array $r, private bool $s, private $fn) {}
                public function key(): string { return $this->k; }
                public function requires(): array { return $this->r; }
                public function shouldRun(): bool { return $this->s; }
                public function run(): StageResult { ($this->fn)(); return new StageResult(StageResult::OK); }
            };
        };
        $pipeline->add($make('classmap', [], $this->shouldRunOptimizeStage('classmap', $args), function () {
            $this->metrics()->measure('completeUpgrade.classmap', fn() => $this->generateClassmapCache());
        }));
        $pipeline->add($make('psr4', ['classmap'], $this->shouldRunOptimizeStage('psr4', $args), function () {
            $this->metrics()->measure('completeUpgrade.psr4', fn() => $this->generatePsr4Cache());
        }));
        $pipeline->add($make('extends', ['psr4'], $this->shouldRunOptimizeStage('extends', $args), function () use ($args) {
            $this->metrics()->measure('completeUpgrade.extends', fn() => $this->rebuildExtendsRegistry($this->parseModuleArgs($args)));
        }));
        $pipeline->add($make('framework', ['extends'], $this->shouldRunOptimizeStage('framework', $args), function () {
            $this->metrics()->measure('completeUpgrade.framework_compile', fn() => $this->compileFrameworkRuntimeRegistries());
        }));
        $pipeline->add($make('reflection', ['framework'], $this->shouldRunOptimizeStage('reflection', $args), function () {
            $this->metrics()->measure('completeUpgrade.reflection', fn() => $this->compileReflectionAndFactories());
        }));
        return $pipeline;
    }

    private function generateOptimizationCache(array $args = []): void
    {
        $this->printing->note(__('正在生成优化缓存...'));

        $forceOptimize = isset($args['force-optimize']);
        $fpService = new SetupSourceFingerprint();
        $canAutoSkip = !$forceOptimize
            && !$this->sourceTreeChanged
            && !$this->hasModuleInstalledOrUpgraded;
        if ($canAutoSkip) {
            $stamp = $fpService->computeOptimizeStamp();
            if ($fpService->matches(SetupSourceFingerprint::OPTIMIZE_STAMP_KEY, $stamp)) {
                $this->printing->note(__(
                    '  - optimize stamp 新鲜且本轮无模块源变更，跳过 classmap / framework:compile / reflection（可用 --force-optimize 强制）'
                ));
                // PSR-4 / extends 仍可能被显式 skip 参数控制；默认热跑也跳过重活
                if (!isset($args['skip-classmap'])) {
                    $this->printing->note(__('  - 已跳过类映射缓存（stamp）'));
                }
                if (!isset($args['skip-framework-compile'])) {
                    $this->printing->note(__('  - 已跳过框架运行时编译（stamp）'));
                }
                if (!isset($args['skip-reflection-compile']) && !isset($args['skip-reflect'])) {
                    $this->printing->note(__('  - 已跳过反射/工厂编译（stamp）'));
                }
                $this->printing->success(__('✓ 优化缓存生成完成（stamp 跳过）。'));

                return;
            }
        }

        $pipeline = $this->buildOptimizePipeline($args);
        if ($pipeline->run() !== 0) {
            $this->printing->warning(__('部分优化阶段失败，请查看 var/setup/runs 报告或手动重跑。'));
        }

        try {
            $fpService->set(
                SetupSourceFingerprint::OPTIMIZE_STAMP_KEY,
                $fpService->computeOptimizeStamp()
            );
        } catch (\Throwable) {
        }
        
        $this->printing->success(__('✓ 优化缓存生成完成。'));
    }

    /**
     * Controller/Api 树源指纹计划（非裸目录 mtime）。
     *
     * @param array<string, mixed> $modules
     * @param string[] $argsModule
     * @return array{skip_all: bool, changed: list<string>, fingerprints: array<string, string>}
     */
    private function resolveRouteFingerprintPlan(array $modules, array $argsModule): array
    {
        $fpService = new SetupSourceFingerprint();
        $moduleTotal = \count($modules);
        $fingerprints = [];
        $changed = [];
        $scope = $argsModule !== []
            ? \array_values(\array_unique(\array_map('strval', $argsModule)))
            : null;

        foreach ($modules as $moduleName => $moduleData) {
            $name = \is_string($moduleName) && $moduleName !== ''
                ? $moduleName
                : (string)(\is_array($moduleData) ? ($moduleData['name'] ?? '') : '');
            if ($name === '') {
                continue;
            }
            if ($scope !== null && !\in_array($name, $scope, true)) {
                continue;
            }

            $status = \is_array($moduleData) ? (int)($moduleData['status'] ?? 1) : 1;
            $module = new Module(\is_array($moduleData) ? $moduleData : ['name' => $name]);
            $basePath = \rtrim((string)$module->getBasePath(), DIRECTORY_SEPARATOR);
            $parts = [];
            if ($basePath !== '') {
                foreach (['Controller', 'Api'] as $dirName) {
                    $dir = $basePath . DIRECTORY_SEPARATOR . $dirName;
                    if (\is_dir($dir)) {
                        $parts[] = $fpService->fingerprintTree($dir);
                    }
                }
            }
            $suffix = '|status=' . $status . '|total=' . $moduleTotal;
            $hash = $parts === []
                ? \hash('sha256', 'route-empty:' . $name . $suffix)
                : \hash('sha256', \implode('|', $parts) . $suffix);
            $key = 'route:' . $name;
            $fingerprints[$key] = $hash;
            // -m 作用域：始终重扫指定模块；全量：仅指纹未命中者
            if ($scope !== null || !$fpService->matches($key, $hash)) {
                $changed[] = $name;
            }
        }

        $skipAll = $scope === null && $modules !== [] && $changed === [] && $fingerprints !== [];
        // 源指纹全员命中但磁盘路由产物缺失/空：禁止 skip_all（否则 seed 无源、运行无路由）
        if ($skipAll && !$this->routeArtifactsPresent()) {
            $skipAll = false;
            $changed = \array_keys($fingerprints);
            $changed = \array_map(
                static fn(string $k): string => \str_starts_with($k, 'route:') ? \substr($k, 6) : $k,
                $changed
            );
            if (\PHP_SAPI === 'cli') {
                $this->printing->note(__(
                    '   - 路由磁盘产物缺失或为空，忽略 Controller 源指纹，强制全量重扫'
                ));
            }
        }

        // 有 Controller 树却不在 PC 路由表：指纹会「全绿跳扫」导致永久 404（seed 无该模块、又不再收集）
        $orphanModules = $this->detectPcRouteOrphanModules($modules, $scope);
        if ($orphanModules !== []) {
            $skipAll = false;
            foreach ($orphanModules as $orphanName) {
                if (!\in_array($orphanName, $changed, true)) {
                    $changed[] = $orphanName;
                }
            }
            if (\PHP_SAPI === 'cli') {
                $this->printing->note(__(
                    '   - 检测到 %{1} 个 PC 路由孤儿模块（有 Controller 却不在 backend_pc/frontend_pc），强制重扫：%{2}',
                    [
                        \count($orphanModules),
                        \implode(', ', \array_slice($orphanModules, 0, 12))
                            . (\count($orphanModules) > 12 ? '…' : ''),
                    ]
                ));
            }
        }

        return [
            'skip_all' => $skipAll,
            'changed' => $changed,
            'fingerprints' => $fingerprints,
        ];
    }

    /**
     * generated/routers 下主路由文件是否可读且非空。
     */
    private function routeArtifactsPresent(): bool
    {
        $required = [Env::path_BACKEND_PC_ROUTER_FILE, Env::path_FRONTEND_PC_ROUTER_FILE];
        foreach ($required as $path) {
            if (!\is_string($path) || $path === '' || !\is_file($path)) {
                return false;
            }
            if ((int)@\filesize($path) <= 32) {
                return false;
            }
        }
        return true;
    }
    /**
     * 已启用模块：磁盘有可注册的 PC Controller，但 backend_pc/frontend_pc 均无该 module 条目。
     *
     * @param array<string, mixed> $modules
     * @param list<string>|null $scope
     * @return list<string>
     */
    private function detectPcRouteOrphanModules(array $modules, ?array $scope): array
    {
        $present = [];
        foreach ([Env::path_BACKEND_PC_ROUTER_FILE, Env::path_FRONTEND_PC_ROUTER_FILE] as $routerFile) {
            if (!\is_string($routerFile) || $routerFile === '' || !\is_file($routerFile)) {
                continue;
            }
            try {
                if (\function_exists('opcache_invalidate')) {
                    @\opcache_invalidate($routerFile, true);
                }
                // Setup may have just rewritten routers — forget stale bag then load via gate.
                if (!\Weline\Framework\Runtime\Runtime::isPersistent()) {
                    \Weline\Framework\Compilation\CompiledPhpRegistry::forgetForTests($routerFile);
                }
                $routes = \Weline\Framework\Compilation\CompiledPhpRegistry::load($routerFile);
            } catch (\Throwable) {
                continue;
            }
            if (!\is_array($routes)) {
                continue;
            }
            foreach ($routes as $info) {
                if (!\is_array($info)) {
                    continue;
                }
                $moduleName = (string)($info['module'] ?? '');
                if ($moduleName !== '') {
                    $present[$moduleName] = true;
                }
            }
        }

        $orphans = [];
        foreach ($modules as $moduleName => $moduleData) {
            $name = \is_string($moduleName) && $moduleName !== ''
                ? $moduleName
                : (string)(\is_array($moduleData) ? ($moduleData['name'] ?? '') : '');
            if ($name === '') {
                continue;
            }
            if ($scope !== null && !\in_array($name, $scope, true)) {
                continue;
            }
            if (isset($present[$name])) {
                continue;
            }
            if (\is_array($moduleData) && \array_key_exists('status', $moduleData) && empty($moduleData['status'])) {
                continue;
            }
            $module = new Module(\is_array($moduleData) ? $moduleData : ['name' => $name]);
            $basePath = \rtrim((string)$module->getBasePath(), DIRECTORY_SEPARATOR);
            if ($basePath === '') {
                continue;
            }
            $controllerDir = $basePath . DIRECTORY_SEPARATOR . 'Controller';
            if (!$this->moduleHasPcControllerCandidates($controllerDir)) {
                continue;
            }
            $orphans[] = $name;
        }

        \sort($orphans, \SORT_STRING);

        return $orphans;
    }

    /**
     * Controller 树下是否存在可注册的 PC 控制器候选（排除 Trait / Router 入口）。
     */
    private function moduleHasPcControllerCandidates(string $controllerDir): bool
    {
        $controllerDir = \rtrim(\str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $controllerDir), DIRECTORY_SEPARATOR);
        if ($controllerDir === '' || !\is_dir($controllerDir)) {
            return false;
        }
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $controllerDir,
                    \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO
                )
            );
            foreach ($iterator as $info) {
                if (!$info instanceof \SplFileInfo || !$info->isFile()) {
                    continue;
                }
                if (\strtolower($info->getExtension()) !== 'php') {
                    continue;
                }
                $base = $info->getBasename('.php');
                if ($base === 'Router' || \str_ends_with($base, 'Trait')) {
                    continue;
                }

                return true;
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * @param array<string, string> $fingerprints
     */
    private function persistRouteFingerprints(array $fingerprints): void
    {
        if ($fingerprints === []) {
            return;
        }
        $fpService = new SetupSourceFingerprint();
        $fpService->mergeUpdates($fingerprints);
    }

    /**
     * 重建 generated/extends.php，确保 Query/Provider 等扩展点与磁盘一致。
     */
    private function shouldSkipStep2RegistryRefresh(): bool
    {
        return $this->registrationState !== null
            && !$this->registrationState->needsFullRefresh()
            && $this->registrationState->dirtyModules() === [];
    }

    private function resolveExtendsRebuildScope(array $argsModule): array
    {
        if ($argsModule !== []) {
            return ['mode' => 'scoped', 'modules' => array_values(array_map('strval', $argsModule))];
        }
        if ($this->registrationState === null) {
            return ['mode' => 'full', 'modules' => []];
        }
        if ($this->registrationState->needsFullRefresh()) {
            return ['mode' => 'full', 'modules' => []];
        }
        $dirty = $this->registrationState->dirtyModules();
        if ($dirty === []) {
            return ['mode' => 'skip', 'modules' => []];
        }
        return ['mode' => 'scoped', 'modules' => $dirty];
    }

    private function rebuildExtendsRegistry(array $argsModule = []): void
    {
        $scope = $this->resolveExtendsRebuildScope($argsModule);
        if ($scope['mode'] === 'skip') {
            $this->printing->note(__('扩展注册表无变化，跳过重建'));
            return;
        }
        $command = 'extends:rebuild';
        if ($scope['mode'] === 'scoped') {
            $command .= ' -m ' . implode(',', $scope['modules']);
        }
        $this->runOptimizeSubcommand(
            $command,
            '正在重建扩展注册表（extends:rebuild）...',
            '扩展注册表重建出现警告（exit=%{1}）。可手动执行：php bin/w extends:rebuild',
            '扩展注册表重建跳过：%{1}'
        );
    }

    /**
     * 执行 framework:compile，重建 provides / container / QueryProvider 等运行时索引。
     * module.php provides 变更后必须刷新，否则接口无法解析。
     */
    private function compileFrameworkRuntimeRegistries(): void
    {
        $this->runOptimizeSubcommand(
            'framework:compile',
            '正在编译框架运行时索引（framework:compile）...',
            '框架运行时编译出现警告（exit=%{1}）。可手动执行：php bin/w framework:compile',
            '框架运行时编译跳过：%{1}'
        );
    }
    
    /**
     * 执行 reflection:compile，生成反射元数据和编译型工厂容器
     * 在子进程中运行，避免代码质量问题导致的 fatal error 阻断升级流程
     */
    private function compileReflectionAndFactories(): void
    {
        $this->runOptimizeSubcommand(
            'reflection:compile',
            '正在预编译反射元数据与工厂（reflection:compile，首次可能需数分钟，请等待进度）...',
            '反射/工厂编译出现警告（exit=%{1}），不影响系统功能。',
            '反射/工厂编译跳过：%{1}'
        );
    }

    /**
     * 优化阶段子命令：实时透传输出，避免 exec() 缓冲到结束才打印造成“卡住”观感。
     */
    private function runOptimizeSubcommand(
        string $command,
        string $startNote,
        string $exitWarningTemplate,
        string $skipWarningTemplate
    ): void {
        try {
            $this->printing->note(__($startNote));
            if (\function_exists('flush')) {
                @\ob_flush();
                @\flush();
            }
            $phpBin = PHP_BINARY ?: 'php';
            $binW = BP . 'bin' . DIRECTORY_SEPARATOR . 'w';
            // 子命令由 setup:upgrade 内部调起：父命令收尾会统一 reload，
            // 子命令不要再各自触发 WSL 代码重载（每次约 12s 的 IPC 等待）。
            \putenv('WELINE_SETUP_CHILD=1');
            $cmd = '"' . $phpBin . '" "' . $binW . '" ' . $command . ' 2>&1';
            $exitCode = 0;
            try {
                \passthru($cmd, $exitCode);
            } finally {
                \putenv('WELINE_SETUP_CHILD');
            }
            if ($exitCode !== 0) {
                $this->printing->warning(__($exitWarningTemplate, [$exitCode]));
            }
        } catch (\Throwable $e) {
            $this->printing->warning(__($skipWarningTemplate, [$e->getMessage()]));
        }
    }
    
    /**
     * 生成类映射缓存
     * 扫描 app/code 和 generated/code 目录，生成类名到文件路径的映射
     * 使用指纹文件（.classmap.manifest）跳过未改动的重复扫描
     *
     * @return void
     */
    private function generateClassmapCache(): void
    {
        $directories = [
            APP_CODE_PATH,
            BP . 'generated' . DS . 'code' . DS,
        ];
        $classMapFile = BP . 'generated' . DS . 'classmap.php';
        $manifestFile = BP . 'generated' . DS . '.classmap.manifest';

        // 计算当前源目录指纹
        $currentHash = $this->computeDirectoryFingerprint($directories);

        // 指纹命中且 classmap 文件存在 → 直接跳过
        if (
            is_file($manifestFile)
            && is_file($classMapFile)
            && file_get_contents($manifestFile) === $currentHash
        ) {
            $this->printing->note(__('  - classmap 无变化，跳过重新生成'));
            return;
        }

        $classMap = [];
        foreach ($directories as $baseDir) {
            if (!is_dir($baseDir)) {
                continue;
            }
            $this->scanDirectoryForClasses($baseDir, $baseDir, $classMap);
        }

        // 保存类映射缓存
        $content = '<?php' . PHP_EOL;
        $content .= '// 类映射缓存 - 由 setup:upgrade 自动生成' . PHP_EOL;
        $content .= '// 生成时间: ' . date('Y-m-d H:i:s') . PHP_EOL;
        $content .= 'return ' . var_export($classMap, true) . ';' . PHP_EOL;

        file_put_contents($classMapFile, $content, LOCK_EX);
        file_put_contents($manifestFile, $currentHash, LOCK_EX);

        $this->printing->note(__('  - 类映射缓存已生成，共 %{1} 个类', [count($classMap)]));
    }

    /**
     * 计算多个目录的 mtime 指纹（用于判断目录内容是否改变）
     * 仅读取 mtime，不读取文件内容，比 hash_file() 快得多。
     *
     * @param list<string> $dirs
     */
    private function computeDirectoryFingerprint(array $dirs): string
    {
        $parts = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)
            );
            /** @var \SplFileInfo $file */
            foreach ($it as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $parts[] = $file->getPathname() . ':' . $file->getMTime();
            }
        }
        sort($parts);
        return md5(implode("\n", $parts));
    }
    
    /**
     * 递归扫描目录查找 PHP 类文件（使用 RecursiveDirectoryIterator，减少递归调用栈）
     *
     * @param string $dir 当前扫描目录
     * @param string $baseDir 基础目录（保留参数，供兼容）
     * @param array $classMap 类映射数组（引用）
     * @return void
     */
    private function scanDirectoryForClasses(string $dir, string $baseDir, array &$classMap): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)
        );
        /** @var \SplFileInfo $fileInfo */
        foreach ($it as $fileInfo) {
            if ($fileInfo->getExtension() !== 'php') {
                continue;
            }
            $path = $fileInfo->getPathname();
            $className = $this->extractFullyQualifiedClassName($path);
            if ($className !== null) {
                $classMap[$className] = $path;
            }
        }
    }
    
    /**
     * 从 PHP 文件中提取完整类名（namespace + class）
     * 
     * 通过解析文件内容获取实际声明的 namespace 和 class 名称，
     * 而不是从文件路径推断，确保大小写正确（解决 Linux 区分大小写问题）
     * 
     * @param string $filePath PHP 文件路径
     * @return string|null 完整类名，解析失败返回 null
     */
    private function extractFullyQualifiedClassName(string $filePath): ?string
    {
        $content = @file_get_contents($filePath);
        if ($content === false) {
            return null;
        }
        
        // 只读取文件前 4KB（namespace 和 class 声明通常在文件开头）
        $content = substr($content, 0, 4096);
        
        $namespace = '';
        $className = '';
        
        // 解析 namespace
        if (preg_match('/^\s*namespace\s+([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff\\\\]*)\s*;/m', $content, $matches)) {
            $namespace = $matches[1];
        }
        
        // 解析 class/interface/trait/enum 名称
        if (preg_match('/^\s*(?:abstract\s+|final\s+|readonly\s+)*(?:class|interface|trait|enum)\s+([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)/m', $content, $matches)) {
            $className = $matches[1];
        }
        
        if ($className === '') {
            return null;
        }
        
        // 组合完整类名
        if ($namespace !== '') {
            return $namespace . '\\' . $className;
        }
        
        return $className;
    }
    
    /**
     * 生成 PSR-4 映射缓存
     * 
     * @return void
     */
    private function generatePsr4Cache(): void
    {
        // 加载 Composer 的 autoload
        $autoloader = VENDOR_PATH . 'autoload.php';
        if (!is_file($autoloader)) {
            $this->printing->warning(__('  - 跳过 PSR-4 缓存生成：Composer autoload 未找到'));
            return;
        }
        
        $composerLoader = require $autoloader;
        $psr4Map = $composerLoader->getPrefixesPsr4();
        $modifiedPsr4 = [];
        
        foreach ($psr4Map as $prefix => $paths) {
            $relativePath = str_replace('\\', DS, trim($prefix, '\\'));
            $appCodePath = APP_CODE_PATH . $relativePath . DS;
            
            if (is_dir($appCodePath)) {
                // 移除已存在的 app/code 路径
                $paths = array_filter($paths, function($path) use ($appCodePath) {
                    $normalizedPath = rtrim($path, DS) . DS;
                    return $normalizedPath !== $appCodePath;
                });
                // 将 app/code 路径添加到最前面
                array_unshift($paths, $appCodePath);
                $modifiedPsr4[$prefix] = array_values($paths);
            }
        }
        
        // 保存 PSR-4 映射缓存
        if (!empty($modifiedPsr4)) {
            $psr4CacheFile = BP . 'generated' . DS . 'psr4_map.php';
            $content = '<?php' . PHP_EOL;
            $content .= '// PSR-4 映射缓存 - 由 setup:upgrade 自动生成' . PHP_EOL;
            $content .= '// 生成时间: ' . date('Y-m-d H:i:s') . PHP_EOL;
            $content .= 'return ' . var_export($modifiedPsr4, true) . ';' . PHP_EOL;

            file_put_contents($psr4CacheFile, $content, LOCK_EX);
            
            $this->printing->note(__('  - PSR-4 映射缓存已生成，共 %{1} 个命名空间', [count($modifiedPsr4)]));
        } else {
            $this->printing->note(__('  - 跳过 PSR-4 缓存生成：没有需要优化的映射'));
        }
    }
    
    /**
     * 清理升级：释放锁、关闭维护模式
     * 
     * @param mixed $lockHandle 锁句柄
     * @param string $lockFile 锁文件路径
     * @param bool $maintenanceEnabled 维护模式是否已启用
     * @param bool $keepMaintenance 外层部署窗拥有维护生命周期时跳过清除
     * @return void
     */
    private function cleanupUpgrade(
        $lockHandle,
        string $lockFile,
        bool $maintenanceEnabled,
        bool $keepMaintenance = false
    ): void {
        $this->releaseForceMenuHold();

        // 1. 禁用延迟注册表更新模式（无论升级是否成功，都要恢复正常模式）
        // 遵循SOLID原则：确保状态在 finally 块中被正确清理
        if (Handle::isDeferRegistryUpdate()) {
            Handle::setDeferRegistryUpdate(false);
            $this->printing->note(__('已禁用延迟注册表更新模式'));
        }
        
        // 2. 释放锁
        $this->releaseLock($lockHandle, $lockFile);
        
        // 注意：标识符文件的清理在 checkAndRecollectIfNeeded() 中完成
        // 如果标识符文件在 cleanupUpgrade 时还存在，说明可能发生了异常
        // 这种情况下，标识符文件会保留到下次运行，以便检测到需要再次收集
        
        // 3. 关闭维护模式（须先写 env 再同步 WLS；成功判定含 Worker 门禁 ACK）
        // 升级命令收尾恒退出「升级 503」：即使本轮未置位 $maintenanceEnabled，
        // 也清掉历史粘性 system.maintenance=true（失败升级/竞态残留）。
        // --keep-maintenance：外层 Deploy 窗拥有开关，禁止此处抢关。
        if ($keepMaintenance) {
            $this->printing->note(__('已保留维护模式（--keep-maintenance）：由外层部署窗负责关闭。'));
            $this->maintenanceClosed = true;

            return;
        }
        $edgeOn = \class_exists(\Weline\Maintenance\Helper\MaintenanceEdgeFlag::class)
            && \Weline\Maintenance\Helper\MaintenanceEdgeFlag::isOn();
        $shouldClearMaintenance = $maintenanceEnabled
            || (bool)Env::getInstance()->getConfig('system.maintenance', false)
            || $edgeOn;
        if ($shouldClearMaintenance) {
            try {
                $envOk = Env::getInstance()->setConfig('system.maintenance', false);
                // 升级路径此前只改 env + WLS，不清理边缘标志与开启现场；
                // 进程被 kill 后会出现「env 已关 / edge 仍在」或 status 残留。
                $this->clearMaintenanceSideChannels();
                $wlsOk = $this->syncWlsMaintenanceMode(false);
                if (!$wlsOk) {
                    // Worker 偶发未 ACK：退避一次再同步，避免假关。
                    \usleep(250_000);
                    $wlsOk = $this->syncWlsMaintenanceMode(false);
                }
                if ($envOk && $wlsOk) {
                    $this->maintenanceClosed = true;
                    $this->printing->note(__('维护模式已关闭。'));
                } elseif ($envOk) {
                    $this->printing->warning(__(
                        '框架维护标志已关闭，但 WLS Worker 门禁未完全同步。请手动运行 php bin/w maintenance:disable 关闭维护模式。'
                    ));
                    $this->closeoutFailed = true;
                    $this->maintenanceClosed = false;
                } else {
                    $this->printing->warning(__('关闭维护模式失败，配置可能未保存。请手动运行 php bin/w maintenance:disable 关闭维护模式。'));
                    $this->closeoutFailed = true;
                    $this->maintenanceClosed = false;
                }
            } catch (\Exception $e) {
                $this->printing->warning(__('关闭维护模式时发生错误：%{1}。请手动运行 php bin/w maintenance:disable 关闭维护模式。', [$e->getMessage()]));
                $this->closeoutFailed = true;
                $this->maintenanceClosed = false;
            }
        }
    }

    /**
     * Best-effort clear of Maintenance-owned side channels (edge flag + session marker).
     * Soft-depends on Weline_Maintenance so Framework stays bootable without it.
     */
    private function clearMaintenanceSideChannels(): void
    {
        try {
            if (\class_exists(\Weline\Maintenance\Helper\MaintenanceEdgeFlag::class)) {
                \Weline\Maintenance\Helper\MaintenanceEdgeFlag::disable();
            }
        } catch (\Throwable) {
        }
        try {
            if (\class_exists(\Weline\Maintenance\Helper\MaintenanceSessionMarker::class)) {
                (new \Weline\Maintenance\Helper\MaintenanceSessionMarker())->clear();
            }
        } catch (\Throwable) {
        }
    }
    
    
    /**
     * Resolve -m scope against Env module list without falling back to full collect.
     *
     * @param list<string> $requested
     * @param list<string> $knownModuleNames
     * @return array{modules: list<string>, skip_bootstrap_collect: bool}
     */
    private function resolveRegistryCollectScope(array $requested, array $knownModuleNames): array
    {
        $requested = array_values(array_filter(array_map('strval', $requested), static fn(string $name): bool => $name !== ''));
        if ($requested === []) {
            return ['modules' => [], 'skip_bootstrap_collect' => false];
        }
        if ($knownModuleNames === []) {
            // Env 尚未有模块表时保留请求列表，交给增量路径（或后续 step2）。
            return ['modules' => $requested, 'skip_bootstrap_collect' => false];
        }
        $modules = array_values(array_intersect($requested, $knownModuleNames));
        if ($modules === []) {
            // -m 指向尚未写入 modules.php 的模块：禁止退回全量 Event/Hook 扫描。
            return ['modules' => [], 'skip_bootstrap_collect' => true];
        }

        return ['modules' => $modules, 'skip_bootstrap_collect' => false];
    }

    /**
     * 收集所有框架自带的注册表信息
     * 顺序：Extends -> 插件 -> 事件 -> Hook -> Tag
     * 系统更新前必须运行，更新后如果有模块安装或升级也要再次运行
     * 
     * 优化：统一管理所有注册表收集，包括 Tag 注册表
     * 遵循SOLID原则：单一职责 - 本方法负责所有注册表的收集
     * 
     * @param bool $includeTag 是否包含 Tag 注册表收集（默认true）
     * @param array $moduleNames 指定模块名列表，如果为空则更新所有（增量更新支持）
     * @return void
     */
    private function collectFrameworkRegistries(bool $includeTag = true, array $moduleNames = []): void
    {
        // 仅保留已注册模块名（含未激活），避免 stage code 误入；不要用 active-only。
        // -m 求交为空时跳过 bootstrap 收集，留给 MODULE 注册后的 step2，禁止退回全量。
        $knownModuleNames = array_keys(Env::getInstance()->getModuleList());
        $scope = $this->resolveRegistryCollectScope($moduleNames, $knownModuleNames);
        $moduleNames = $scope['modules'];
        if ($scope['skip_bootstrap_collect']) {
            $this->printing->note(__('目标模块尚未写入模块表，跳过 bootstrap 全量注册表收集（将于 MODULE 注册后增量刷新）'));
            return;
        }

        // 使用统一服务更新所有注册表
        try {
            /** @var RegistryUpdateService $registryService */
            $registryService = ObjectManager::getInstance(RegistryUpdateService::class);
            
            if (!empty($moduleNames)) {
                $this->printing->note(
                    __('正在增量更新 Extends 及模块 %{1} 相关注册表…', [implode(', ', $moduleNames)])
                );
                $ok = RegistryProgress::run(function () use ($registryService, $moduleNames): bool {
                    RegistryProgress::section('setup:upgrade framework registry incremental collect');
                    RegistryProgress::count('setup:upgrade framework registry incremental collect', count($moduleNames), 'modules');
                    return $registryService->updateModuleRegistriesIncremental($moduleNames);
                });
                if ($ok) {
                    $this->printing->success(__('✓ Extends 与模块注册表增量更新完成。'));
                } else {
                    $msg = __('部分注册表增量更新失败。');
                    if (defined('DEV') && DEV) {
                        throw new Exception($msg . __('（DEV 下硬失败）'));
                    }
                    $this->printing->warning($msg . __('将继续执行，请检查 setup/registry_update.log'));
                }
            } else {
                $this->printing->note(
                    __('正在收集 Extends 及框架注册表（插件、事件、Hook、命令）…')
                );
                // 传入 false 强制跳过自动编译（升级流程中会在后面统一编译一次）
                $ok = RegistryProgress::run(function () use ($registryService): bool {
                    RegistryProgress::section('setup:upgrade framework registry full collect');
                    return $registryService->updateAllRegistries(false, false, true);
                });
                if ($ok) {
                    $this->printing->success(__('✓ Extends 与框架注册表已更新完成。'));
                } else {
                    $msg = __('部分注册表更新失败。');
                    if (defined('DEV') && DEV) {
                        throw new Exception($msg . __('（DEV 下硬失败）'));
                    }
                    $this->printing->warning($msg . __('将继续执行，请检查 setup/registry_update.log'));
                }
            }
        } catch (\Exception $e) {
            // 检查是否是致命错误（包含"【致命错误】"标记）
            $errorMessage = $e->getMessage();
            if (str_contains($errorMessage, '【致命错误】')) {
                // 在开发环境下，致命错误必须中断系统更新
                if (defined('DEV') && DEV) {
                    $this->printing->error(__('注册表更新失败（致命错误）: %{1}', [$errorMessage]));
                    w_log_error(__('注册表更新失败（致命错误）: %{1}', [$errorMessage]), [], 'setup/registry_update.log');
                    throw $e; // 重新抛出异常，中断系统更新
                }
            }
            // 注册表更新失败不影响系统更新，只记录错误日志
            w_log_warning(__('注册表更新失败: %{1}', [$e->getMessage()]), [], 'setup/registry_update.log');
            $this->printing->warning(__('注册表更新失败：%{1}，但将继续执行。', [$e->getMessage()]));
        }
        
        // 收集 Tag 注册表（Tag 不是框架自带的，需要单独收集）
        if ($includeTag) {
            try {
                $this->printing->note(__('收集标签注册表...'));
                /** @var EventsManager $eventsManager */
                $eventsManager = ObjectManager::getInstance(EventsManager::class);
                $taglibEventData = [
                    'module_names' => $moduleNames,
                    'skip_template_cache_clear' => true,
                    'result' => null,
                ];
                RegistryProgress::run(function () use ($eventsManager, &$taglibEventData, $moduleNames): void {
                    RegistryProgress::section('setup:upgrade taglib registry collect');
                    if (!empty($moduleNames)) {
                        RegistryProgress::count('setup:upgrade taglib registry collect', count($moduleNames), 'modules');
                    }
                    RegistryProgress::log('Taglib registry collect dispatch started');
                    $eventsManager->dispatch(self::EVENT_COLLECT_TAGLIB_REGISTRY, $taglibEventData);
                    RegistryProgress::log('Taglib registry collect dispatch returned');
                    $taglibResult = $taglibEventData['result'] ?? null;
                    if (is_array($taglibResult) && isset($taglibResult['success']) && !$taglibResult['success']) {
                        RegistryProgress::log('Taglib registry collect failed: ' . (string)($taglibResult['message'] ?? ''));
                        return;
                    }
                    RegistryProgress::log('Taglib registry collect finished');
                });
                $taglibResult = $taglibEventData['result'] ?? null;
                if (is_array($taglibResult) && isset($taglibResult['success']) && !$taglibResult['success']) {
                    $this->printing->warning(__('标签注册表收集失败：%{1}', [$taglibResult['message'] ?? '']));
                } else {
                    $this->printing->success(__('✓ 标签注册表已收集完成。'));
                }
            } catch (\Exception $e) {
                // 标签收集失败不影响系统更新，只记录警告
                w_log_warning(__('标签注册表收集失败: %{1}', [$e->getMessage()]), [], 'setup/registry_update.log');
                $this->printing->warning(__('标签注册表收集时发生错误：%{1}，但将继续执行。', [$e->getMessage()]));
            }
        }
    }
    
    /**
     * 在模块安装或升级后重新收集注册表信息
     * 包括：框架注册表（Extends、插件、事件、Hook）和其他注册表（Tag）
     * 
     * 优化：使用 registryCollectedInThisRun 标志避免重复收集
     * 遵循SOLID原则：单一职责 - 本方法只负责触发收集，不重复执行
     * 
     * @param bool $force 是否强制收集（忽略已收集标志）
     * @return void
     */
    private function recollectRegistryAfterModuleChange(bool $force = false): void
    {
        // 优化：如果本次升级已经收集过注册表，且不是强制收集，则跳过
        if ($this->registryCollectedInThisRun && !$force) {
            $this->printing->note(__('注册表已在本次升级中收集过，跳过重复收集'));
            return;
        }
        
        // 有 -m 作用域时保持增量，避免模块安装后再次全量 Event/Hook 扫描。
        $moduleNames = $this->scopedRegistryModules;
        $this->printing->note(
            $moduleNames === []
                ? __('检测到模块安装或升级，正在重新收集所有注册表信息...')
                : __('检测到模块安装或升级，正在增量刷新模块注册表：%{1}', [implode(', ', $moduleNames)])
        );
        $this->collectFrameworkRegistries(true, $moduleNames);
        
        // 标记本次升级已经收集过注册表
        $this->registryCollectedInThisRun = true;
    }

    /**
     * Make newly deployed modules visible before rebuilding registries.
     *
     * Registry collection runs before the normal module setup stage. If a deployed
     * module owns hook specs but is not yet present in app/etc/modules.php, active
     * modules can expose hook implementation files before the owner module's
     * hook.php is scanned. Register only MODULE entries here; the regular setup
     * flow still handles installs, upgrades, and pending non-module registrations.
     */
    private function preRegisterDiscoveredModulesForRegistryBootstrap(array $moduleNames = []): void
    {
        $currentModules = Env::getInstance()->getModuleList(true);
        [, $dependencyModules] = Register::getOriginModulesData();

        if ($moduleNames !== []) {
            $dependencyModules = array_intersect_key($dependencyModules, array_flip($moduleNames));
        }

        $normalisePath = static fn(string $path): string => rtrim(str_replace(['/', '\\'], DS, $path), DS);
        $moduleRelativePath = static function (string $basePath, array $fallbackModule): string {
            $normalisedBase = rtrim(str_replace(['/', '\\'], DS, $basePath), DS);
            $parts = array_values(array_filter(explode(DS, $normalisedBase), static fn(string $part): bool => $part !== ''));
            $count = count($parts);
            if ($count >= 2) {
                return $parts[$count - 2] . DS . $parts[$count - 1];
            }

            return (string)($fallbackModule['path'] ?? '');
        };

        $missingModules = [];
        $metadataRefreshModules = [];
        $relocatedModules = [];
        // BUG-155（2026-11-30）：register.php 版本参数 vs etc/module.php 双源漂移检测。
        // etc/module.php 存在时是版本权威（resolveAuthoritativeModuleMetadata 静默覆盖
        // register.php 参数）——bump 错文件升级永不触发且零提示（BUG-150 实证：
        // register.php 2.12.0 / module.php 2.11.0 挂了一个版本周期无人察觉，全库抽样
        // 7/7 模块漂移）。此处只告警不改行为：register.php 参数仍是非权威兼容桥。
        $versionDivergentModules = [];
        foreach ($dependencyModules as $moduleName => $module) {
            $registerFile = (string)($module['register'] ?? '');
            if ($registerFile === '' || !is_file($registerFile)) {
                continue;
            }

            $localBasePath = rtrim(dirname($registerFile), '/\\') . DS;
            $localBasePathKey = $normalisePath($localBasePath);

            $registerVersion = trim((string)($module['register_version'] ?? ''));
            if ($registerVersion !== '') {
                $manifestFile = $localBasePath . 'etc' . DS . 'module.php';
                if (is_file($manifestFile)) {
                    try {
                        $manifestVersion = (string)(new ModuleManifestReader())->read($localBasePath)->version;
                        if ($manifestVersion !== '' && $manifestVersion !== $registerVersion) {
                            $versionDivergentModules[] = sprintf(
                                '%s(register.php=%s module.php=%s)',
                                $moduleName,
                                $registerVersion,
                                $manifestVersion
                            );
                        }
                    } catch (\Throwable) {
                        // 清单不可读时跳过漂移比对（解析异常由 moduleMetadataNeedsRefresh 路径另行暴露）
                    }
                }
            }

            if (!isset($currentModules[$moduleName])) {
                $missingModules[$moduleName] = $registerFile;
                continue;
            }

            $currentBasePath = isset($currentModules[$moduleName]['base_path'])
                ? $normalisePath((string)$currentModules[$moduleName]['base_path'])
                : '';

            if ($this->moduleMetadataNeedsRefresh($currentModules[$moduleName], $registerFile)) {
                $metadataRefreshModules[$moduleName] = $registerFile;
            }

            if ($currentBasePath !== $localBasePathKey) {
                $currentModules[$moduleName]['base_path'] = $localBasePath;
                $currentModules[$moduleName]['path'] = $moduleRelativePath($localBasePath, $module);
                $currentModules[$moduleName]['env_file'] = $localBasePath . 'etc' . DS . 'env.php';
                $relocatedModules[] = $moduleName;
            }
        }

        if ($versionDivergentModules !== []) {
            $this->printing->warning(__(
                '以下模块 register.php 版本与权威清单 etc/module.php 不一致（升级触发以 module.php 为准，register.php 版本参数将被静默忽略）：%{1}',
                [implode('、', $versionDivergentModules)]
            ));
        }

        if ($relocatedModules !== []) {
            $this->printing->note(__('检测到工作区路径变化，先修正模块路径：%{1}', [implode(', ', $relocatedModules)]));
            /** @var ModuleHelperData $moduleData */
            $moduleData = ObjectManager::getInstance(ModuleHelperData::class);
            $moduleData->updateModules($currentModules);
            Env::getInstance()->reload();
            Env::getInstance()->getModuleList(true);
        }

        if ($metadataRefreshModules !== []) {
            $this->printing->note(__('Module manifest metadata changed; refreshing module registration first: %{1}', [
                implode(', ', array_keys($metadataRefreshModules)),
            ]));
            Register::setRegisterPhase(Register::PHASE_MODULE_ONLY);
            foreach ($metadataRefreshModules as $registerFile) {
                require $registerFile;
            }
            Env::getInstance()->reload();
            Env::getInstance()->getModuleList(true);
        }

        if ($missingModules === []) {
            return;
        }

        $this->printing->note(__('检测到新部署模块，先写入模块注册表：%{1}', [implode(', ', array_keys($missingModules))]));
        Register::setRegisterPhase(Register::PHASE_MODULE_ONLY);
        // Re-sort the missing subset with authoritative dependencies so dependents
        // (e.g. Weline_I18n → Weline_Captcha) never register before their requires.
        $sortedMissing = [];
        foreach ($dependencyModules as $moduleName => $module) {
            if (isset($missingModules[$moduleName])) {
                $sortedMissing[$moduleName] = $missingModules[$moduleName];
            }
        }
        foreach ($missingModules as $moduleName => $registerFile) {
            if (!isset($sortedMissing[$moduleName])) {
                $sortedMissing[$moduleName] = $registerFile;
            }
        }
        foreach ($sortedMissing as $registerFile) {
            require $registerFile;
        }
        Env::getInstance()->reload();
        Env::getInstance()->getModuleList(true);
    }

    private function moduleMetadataNeedsRefresh(array $currentModule, string $registerFile): bool
    {
        $modulePath = dirname($registerFile);
        $manifestPath = $modulePath . DIRECTORY_SEPARATOR . 'etc' . DIRECTORY_SEPARATOR . 'module.php';
        if (!is_file($manifestPath)) {
            return false;
        }

        $manifest = (new ModuleManifestReader())->read($modulePath);
        $currentDependencies = array_values(array_filter(
            (array)($currentModule['dependencies'] ?? []),
            static fn(mixed $dependency): bool => is_string($dependency) && $dependency !== '',
        ));
        $manifestDependencies = array_keys($manifest->requires);
        sort($currentDependencies);
        sort($manifestDependencies);

        return (string)($currentModule['name'] ?? '') !== $manifest->name
            || (string)($currentModule['version'] ?? '') !== $manifest->version
            || $currentDependencies !== $manifestDependencies;
    }

    /**
     * 执行模块升级流程（原 module:upgrade 的功能）
     * @param array $args
     * @param array $data
     * @return void
     * @throws Exception
     * @throws \ReflectionException
     */
    private function profileMark(string $label, int &$last): void
    {
        if (\getenv('WELINE_SETUP_PROFILE') === false) {
            return;
        }
        $now = \hrtime(true);
        $ms = ($now - $last) / 1_000_000;
        $last = $now;
        @\file_put_contents(
            \VAR_DIR . 'log' . \DIRECTORY_SEPARATOR . 'setup_profile.log',
            sprintf("%s\t%.1fms\tpeak=%dMB\n", $label, $ms, (int)round(\memory_get_peak_usage(true) / 1048576)),
            FILE_APPEND
        );
    }

    private function executeModuleUpgrade(array $args = [], array $data = []): void
    {
        $__profileAt = \hrtime(true);
        $this->profileMark('start', $__profileAt);
        $setupStageContext = ['operation_id' => $this->setupOperationId];
        if (isset($args['force-schema-rebind'])) {
            if (!(defined('DEV') && DEV)) {
                throw new Exception(__(
                    '--force-schema-rebind 仅允许在 DEV 环境使用；生产请提升 etc/module.php version'
                ));
            }
            $setupStageContext['force_schema_rebind'] = true;
            $this->printing->warning(__(
                'DEV --force-schema-rebind：同版本 Schema checkpoint 冲突时将 supersede 旧记录后重绑（与 -f/--force 无关）'
            ));
        }

        /**@var EventsManager $eventsManager */
        $eventsManager = ObjectManager::getInstance(EventsManager::class);
        // 统一模块过滤解析，再派发 before 事件
        $argsModule = $this->parseModuleArgs($args);
        $beforeEventData = ['modules' => $argsModule];
        $eventsManager->dispatch('Weline_Framework_Module::module_upgrade_before', $beforeEventData);
        $appoint = false;
        
        // 如果指定了模块，明示 SchemaDiff 仍全量
        if ($argsModule) {
            $this->printing->setup(__(
                '指定模块升级模式：module_setup/路由等按模块过滤：%{1}；前置 SchemaDiff 仍全量',
                [implode(', ', $argsModule)]
            ));
        }

        // 解析 --stage=code 或 --stage code（只运行指定阶段，便于单阶段测试）
        $stageFilter = null;
        if (isset($args['stage'])) {
            $stageFilter = is_array($args['stage']) ? $args['stage'] : array_map('trim', explode(',', (string) $args['stage']));
            $stageFilter = array_values(array_filter($stageFilter, fn($s) => $s !== ''));
            $validCodes = self::STAGE_CODES_ORDERED;
            if (in_array(self::STAGE_MODULE_MANAGER_BOOTSTRAP, $stageFilter, true)) {
                throw new Exception(__(
                    '未知或已移除的阶段 code：%{1}。可选：%{2}',
                    [self::STAGE_MODULE_MANAGER_BOOTSTRAP, implode(', ', $validCodes)]
                ));
            }
            $unknown = array_diff($stageFilter, $validCodes);
            if ($unknown !== []) {
                throw new Exception(__('未知阶段 code：%{1}。可选：%{2}', [implode(', ', $unknown), implode(', ', $validCodes)]));
            }
            $this->printing->setup(__(
                '优先阶段过滤：%{1}（schema 三阶段全量路径仍必执行）',
                [implode(', ', $stageFilter)]
            ));
        }
        $shouldCommitStage = function (string $code) use ($stageFilter): bool {
            if (in_array($code, self::STAGE_CODES_SCHEMA_REQUIRED, true)) {
                return true; // schema 依赖不可跳过
            }
            return $stageFilter === null || in_array($code, $stageFilter, true);
        };
        
        // 检查是否指定了部分更新模式
        $doModel = isset($args['model']);
        $doRoute = isset($args['route']);
        // 仅 --route（无 --model）走早退的 route-only 路径；--model 必须落入全量 SchemaDiff
        $appoint = $doRoute && !$doModel;
        
        if ($doModel) {
            $this->printing->setup(__(
                '--model：将执行声明式 Schema（framework_db_bootstrap / eav_schema / schema_diff），不再使用空壳 ModelManager::update'
            ));
        }
        
        if ($doRoute) {
            /** @var Handle $routeModuleHandle */
            $routeModuleHandle = ObjectManager::getInstance(Handle::class);

            if (!$this->isRouteOnlyUpgradeRequest($args)) {
                // --model 与 --route 联合执行时，路由扫描可以依赖本次声明式 Schema 更新。
                $connectionFactory = ObjectManager::getInstance(ConnectionFactory::class);
                $frameworkDbBootstrapStage = ObjectManager::make(FrameworkDbBootstrapStage::class, ['connectionFactory' => $connectionFactory]);
                $frameworkDbBootstrapStage->prepare([]);
                $frameworkDbBootstrapStage->commit();

                $eavSchemaStage = ObjectManager::make(EavSchemaStage::class, [
                    'eventsManager' => ObjectManager::getInstance(\Weline\Framework\Event\EventsManager::class),
                    'connectionFactory' => $connectionFactory,
                    'printing' => $this->printing,
                ]);
                $eavSchemaStage->prepare([]);
                $eavSchemaStage->commit();

                $schemaDiffStage = ObjectManager::make(ReleaseDatabaseStage::class);
                $schemaDiffStage->prepare($setupStageContext);
                $schemaDiffStage->commit();
                $this->preRouteSchemaStages = [
                    'framework_db_bootstrap' => $frameworkDbBootstrapStage,
                    'eav_schema' => $eavSchemaStage,
                    'schema_diff' => $schemaDiffStage,
                ];
            } else {
                $this->printing->note(__('--route：复用已安装数据库结构，不执行声明式 Schema 更新。'));
            }

            // prepareUpgrade() 可能为新发现模块将 Register 切到 MODULE_ONLY。
            // 路由扫描通过 Register::register() 写入；若不先恢复 ALL，
            // 所有路由只会进入 pending 队列，全量路由 batch 始终为空。
            //
            // Windows/macOS/Linux 之间复制或搬迁工作区时，modules.php 中可能还保留旧 base_path。
            // route-only 模式同样必须先刷新模块列表与注册表，否则 register_installer 事件仍可能缺少
            // Theme/I18n 等模块提供的 installer 映射，随后 pending registration 会回退到不存在的
            // Framework\\Theme\\Handle / Framework\\I18n\\Handle。
            RegistryProgress::run(function () use ($argsModule): void {
                RegistryProgress::section('setup:upgrade route-only module list refresh');
                $activeModules = Env::getInstance()->getModuleList(true);
                RegistryProgress::count('Route-only active module list refresh finished', count($activeModules), 'modules');

                RegistryProgress::section('setup:upgrade route-only registry refresh before pending');
                /** @var RegistryUpdateService $registryService */
                $registryService = ObjectManager::getInstance(RegistryUpdateService::class);
                try {
                    if ($argsModule !== []) {
                        RegistryProgress::count('setup:upgrade route-only registry incremental', count($argsModule), 'modules');
                        $registryService->updateModuleRegistriesIncremental($argsModule);
                    } else {
                        $registryService->updateAllRegistries(true, false, true);
                    }
                    $this->registryCollectedInThisRun = true;
                } catch (\RuntimeException $exception) {
                    if (!str_contains($exception->getMessage(), 'Hook registry refresher provider is missing.')) {
                        throw $exception;
                    }

                    RegistryProgress::log('Route-only Hook registry refresh skipped during bootstrap: ' . $exception->getMessage());
                }

                RegistryProgress::section('setup:upgrade route-only pending registrations');
                /** @var EventsManager $eventsManager */
                $eventsManager = ObjectManager::getInstance(EventsManager::class);
                $eventsManager->clearObserverCache();
                Register::runPendingRegistrations();
                Register::clearRegisterPhase();
            });

            // 使用独立的路由更新服务
            // 注意：路由更新不依赖 register.php，register.php 只负责模块注册
            $stageNum = 1;
            $this->printing->note($stageNum . '、指定注册路由信息...', '系统');

            /**@var RouteUpdateService $routeUpdateService */
            $routeUpdateService = ObjectManager::make(RouteUpdateService::class, [
                'printing' => $this->printing,
                'moduleHandle' => $routeModuleHandle
            ]);

            /** @var EventsManager $eventsManager */
            $eventsManager = ObjectManager::getInstance(EventsManager::class);
            $beforeRouteCollectionEventData = $this->withForceMenuEventData([]);
            $eventsManager->dispatch('Weline_Framework_Setup::before_route_collection', $beforeRouteCollectionEventData);

            // route-only 也走指纹增量：全命中跳过；部分命中只收集变更模块（保留其他模块旧路由）。
            $routeOnlyFilter = $argsModule;
            $routeOnlySkip = false;
            if ($routeOnlyFilter === []) {
                $routeOnlyHandle = ObjectManager::getInstance(Handle::class);
                $routeOnlyModulesMap = $routeOnlyHandle->getModules();
                $routeOnlyPlan = $this->resolveRouteFingerprintPlan(
                    \is_array($routeOnlyModulesMap) ? $routeOnlyModulesMap : [],
                    []
                );
                $this->routeFingerprintPending = $routeOnlyPlan['fingerprints'] ?? [];
                if (!empty($routeOnlyPlan['skip_all'])) {
                    $routeOnlySkip = true;
                    $this->skipRouteCollect = true;
                    $this->routeChangedModules = [];
                    $this->printing->note(__('   - 路由 Controller 源指纹全员命中，跳过路由收集'));
                } else {
                    $routeOnlyFilter = \is_array($routeOnlyPlan['changed'] ?? null) ? $routeOnlyPlan['changed'] : [];
                    $this->routeChangedModules = $routeOnlyFilter;
                    $this->printing->note(__(
                        '   - 路由增量收集：%{n} 个变更模块（其余模块保留旧路由）',
                        ['n' => \count($routeOnlyFilter)]
                    ));
                }
            } elseif ($routeOnlyFilter !== []) {
                // scoped -m（update:core 注入路径）：绕过 resolveRouteFingerprintPlan，
                // 历史上正是这条分支静默丢整模块路由仍落指纹。这里补齐两件事：
                // 1) changed 声明 → RouteUpdateStage commit 前完整性断言（吞模块即拒写回滚）；
                // 2) 孤儿检测 → 有 Controller 却不在 PC 路由表的启用模块强制并入重扫。
                $this->routeChangedModules = array_values(array_unique(array_map('strval', $routeOnlyFilter)));
                $routeScopedHandle = ObjectManager::getInstance(Handle::class);
                $routeScopedModulesMap = $routeScopedHandle->getModules();
                $orphanModules = $this->detectPcRouteOrphanModules(
                    \is_array($routeScopedModulesMap) ? $routeScopedModulesMap : [],
                    $routeOnlyFilter
                );
                foreach ($orphanModules as $orphanName) {
                    if (!\in_array($orphanName, $this->routeChangedModules, true)) {
                        $this->routeChangedModules[] = $orphanName;
                        $routeOnlyFilter[] = $orphanName;
                    }
                }
                if ($orphanModules !== []) {
                    $this->printing->note(__(
                        '   - scoped 路由收集并入孤儿模块（有 Controller 却不在 PC 路由表）：%{1}',
                        [\implode(', ', $orphanModules)]
                    ));
                }
            }
            if (!$routeOnlySkip) {
                // 更新路由（支持指定模块）
                $routeUpdateService->updateRoutes($routeOnlyFilter);
                // 委托部分更新同样须先 flush ACL 再 orphan，避免误删方法级 source。
                try {
                    /** @var \Weline\Framework\Module\Helper\Data $moduleHelperForAcl */
                    $moduleHelperForAcl = ObjectManager::getInstance(\Weline\Framework\Module\Helper\Data::class);
                    $moduleHelperForAcl->flushDeferredControllerAttributes();
                } catch (\Throwable $e) {
                    $this->printing->warning(__('委托升级 orphan 前 ACL 落盘失败：%{1}', [$e->getMessage()]));
                }
                $afterRouteCollectionEventData = [
                    'touched_modules' => $argsModule ?: ($this->routeChangedModules ?: null),
                ];
                $eventsManager->dispatch('Weline_Framework_Setup::after_route_collection', $afterRouteCollectionEventData);
            }
        }
        
        if ($appoint) {
            $this->printing->success(__('委托部分更新已运行！'));
            return;
        }
        
        $i = 1;
        // 如果没有指定模块，执行全局清理操作
        if (!$argsModule) {
            // 路由指纹计划：全员/部分命中时禁止删路由文件（否则 seedBatchFromDisk 无源）
            $earlyModules = ObjectManager::getInstance(Handle::class)->getModules();
            $routePlanEarly = $this->resolveRouteFingerprintPlan(
                \is_array($earlyModules) ? $earlyModules : [],
                []
            );
            $this->skipRouteCollect = !empty($routePlanEarly['skip_all']);
            $this->routeChangedModules = $this->skipRouteCollect
                ? []
                : (\is_array($routePlanEarly['changed'] ?? null) ? $routePlanEarly['changed'] : null);
            $this->routeFingerprintPending = $routePlanEarly['fingerprints'] ?? [];
            $preserveRouterFiles = $this->skipRouteCollect
                || ($this->routeChangedModules !== null && $this->routeChangedModules !== []);

            $this->printing->warning($i . '、路由更新...', '系统');
            if ($preserveRouterFiles) {
                $this->printing->note(__(
                    '   - 路由源指纹命中（全跳=%{all}，变更模块 %{n}），保留磁盘路由文件供 seed/跳扫',
                    [
                        'all' => $this->skipRouteCollect ? '1' : '0',
                        'n' => \is_array($this->routeChangedModules) ? \count($this->routeChangedModules) : 0,
                    ]
                ));
            } else {
                // 不再删除路由文件：全量收集完成后由 RouteUpdateStage 原子覆盖，
                // 收集期间旧路由仍可用；收集失败/中断时也不会留下“路由全丢”的窗口。
                $this->printing->note(__('   - 保留磁盘路由文件，全量收集后原子覆盖（不再先删后写）'));
            }
            $i += 1;
            $this->printing->note($i . '、命令行更新...');
            /**@var \Weline\Framework\Console\Console\Command\Upgrade $commandManagerConsole */
            $commandManagerConsole = ObjectManager::getInstance(\Weline\Framework\Console\Console\Command\Upgrade::class);
            $commandManagerConsole->execute();

            $this->printing->note($i . '、事件清理...');
            /**@var \Weline\Framework\Event\Console\Event\Cache\Clear $cacheManagerConsole */
            $cacheManagerConsole = ObjectManager::getInstance(\Weline\Framework\Event\Console\Event\Cache\Clear::class);
            $cacheManagerConsole->execute();

            $i += 1;
            $this->printing->note($i . '、插件编译...');
            /**@var \Weline\Framework\Plugin\Console\Plugin\Di\Compile $cacheManagerConsole */
            $cacheManagerConsole = ObjectManager::getInstance(\Weline\Framework\Plugin\Console\Plugin\Di\Compile::class);
            $cacheManagerConsole->execute();
            $i += 1;
        } else {
            // prepareUpgrade() 已对 -m 做过增量收集；此处不再重复扫描 Event/Hook/Plugin。
            $this->printing->note('指定模块升级，跳过重复的中段注册表增量（将于 MODULE 注册后的 step2 刷新）...');
            $i += 1;
        }
        
        // 扫描代码
        $this->printing->note($i . '、清理模板缓存', '系统');
        list($origin_vendor_modules, $dependencyModules) = Register::getOriginModulesData();
        $this->cleanupMissingModuleSourcesBeforeRegistryRefresh();
        /**@var System $system */
        $system = ObjectManager::getInstance(System::class);
        foreach ($origin_vendor_modules as $modules) {
            foreach ($modules as $module) {
                if ($argsModule and !in_array($module['name'], $argsModule)) {
                    continue;
                }
                $tpl_dir = $module['base_path'] . DS . 'view' . DS . 'tpl';
                if (is_dir($tpl_dir)) {
                    $system->exec("rm -rf {$tpl_dir}");
                }
            }
        }
        
        if (!$argsModule) {
            $i += 1;
            $this->printing->note($i . '、清理缓存...');
            /**@var \Weline\Framework\Cache\Console\Cache\Flush $cacheManagerConsole */
            $cacheManagerConsole = ObjectManager::getInstance(\Weline\Framework\Cache\Console\Cache\Flush::class);
            $cacheManagerConsole->execute();
            $this->clearCacheContentsPreservingRuntimeOwner();
        } elseif ($argsModule) {
            // 指定模块时，清理指定模块的缓存
            $i += 1;
            $this->printing->note($i . '、清理指定模块缓存...');
            foreach ($argsModule as $moduleName) {
                $this->printing->note(__('清理模块 %{1} 的缓存...', [$moduleName]));
                // 清理模块特定的缓存目录
                $moduleCacheDirs = [
                    VAR_DIR . 'cache' . DS . strtolower(str_replace('_', DS, $moduleName)),
                    BP . 'generated' . DS . 'code' . DS . str_replace('_', '\\', $moduleName),
                    BP . 'generated' . DS . 'metadata' . DS . str_replace('_', '\\', $moduleName),
                ];
                foreach ($moduleCacheDirs as $cacheDir) {
                    if (is_dir($cacheDir)) {
                        $system->exec('rm -rf ' . $cacheDir);
                        $this->printing->success(__('已清理：%{1}', [$cacheDir]));
                    }
                }
            }
            // 清理模板缓存（已在前面处理，这里只是确保）
            $this->printing->note(__('指定模块缓存清理完成'));
        }

        $this->printing->note($i . '、module模块更新...');
        // 注册模块
        $all_modules = [];
        // 扫描模型注册代码
        list($origin_vendor_modules, $dependencyModules) = Register::getOriginModulesData();
        // 两阶段注册：先只执行 MODULE，再刷新依赖，再执行 THEME/ROUTER/i18n
        Register::setRegisterPhase(Register::PHASE_MODULE_ONLY);
        $this->printing->note(__('1)注册模组'));
        foreach ($dependencyModules as $module_name => $module) {
            if ($argsModule and !in_array($module_name, $argsModule)) {
                continue;
            }
            if (is_file($module['register'])) {
                require $module['register'];
            }
        }
        $this->printing->note(__('2)刷新注册表（事件/Hook/Extends）'));
        // 强制重读模块列表并清理 Env 中依赖模块的缓存（active_module_list、module_configs），使事件/Hook/Extends 刷新时能扫到刚在 1) 中完成 MODULE 注册的模块（Theme、I18n 等），否则 register_installer 观察者不在表内，后续 runPendingRegistrations 会仍用不存在的 Framework\Theme\Handle、Framework\I18n\Handle；先更新 Env 再刷新注册表，确保新模块的 event/hook/extends 立即生效
        RegistryProgress::run(function (): void {
            RegistryProgress::section('setup:upgrade step 2 module list refresh');
            RegistryProgress::log('Active module list refresh started');
            $activeModules = Env::getInstance()->getModuleList(true);
            RegistryProgress::count('Active module list refresh finished', count($activeModules), 'modules');
        });
        /** @var RegistryUpdateService $registryService */
        $registryService = ObjectManager::getInstance(RegistryUpdateService::class);
        // 跳过命令更新，因为后面会单独执行 command:upgrade
        if (!empty($argsModule)) {
            // 增量更新模式：只更新指定模块的注册表
            RegistryProgress::run(function () use ($registryService, $argsModule): void {
                RegistryProgress::section('setup:upgrade step 2 incremental registry refresh');
                RegistryProgress::count('setup:upgrade step 2 incremental registry refresh', count($argsModule), 'modules');
                $registryService->updateModuleRegistriesIncremental($argsModule);
            });
        } else {
            // 全量更新模式：更新所有注册表
            if ($this->shouldSkipStep2RegistryRefresh()) {
                $this->printing->note(__('模块集合与版本未变化，跳过 step2 重复全量注册表刷新'));
            } elseif ($this->registrationState !== null && $this->registrationState->needsFullRefresh()) {
                RegistryProgress::run(function () use ($registryService): void {
                    RegistryProgress::section('setup:upgrade step 2 full registry refresh');
                    $registryService->updateAllRegistries(true, false, true);
                });
            } elseif ($this->registrationState !== null && $this->registrationState->dirtyModules() !== []) {
                $dirty = $this->registrationState->dirtyModules();
                RegistryProgress::run(function () use ($registryService, $dirty): void {
                    RegistryProgress::section('setup:upgrade step 2 incremental registry refresh');
                    $registryService->updateModuleRegistriesIncremental($dirty);
                });
            }
        }
        // step2 已刷新；后续 recollectRegistryAfterModuleChange 应跳过，避免再扫一遍。
        $this->registryCollectedInThisRun = true;
        // 🔧 runPendingRegistrations 会触发 Theme Installer 等查询 m_weline_theme 等表，必须先提交 SchemaDiff 确保表结构完整（如 module_name 等缺失列已添加）
        /**
         * Reuse these already prepared/committed instances in the later stage
         * manager. Pending registrations need the schema now, but constructing a
         * second set afterwards would execute SchemaDiff twice in one command.
         *
         * @var array{
         *   framework_db_bootstrap: FrameworkDbBootstrapStage,
         *   eav_schema: EavSchemaStage,
         *   schema_diff: ReleaseDatabaseStage
         * } $preSchemaStages
         */
        $this->profileMark('before-preSchema', $__profileAt);
        $preSchemaStages = RegistryProgress::run(function () use ($setupStageContext, &$__profileAt): array {
            RegistryProgress::section('setup:upgrade post-registry database readiness');
            RegistryProgress::log('Framework DB bootstrap prepare started');
            $connectionFactory = ObjectManager::getInstance(ConnectionFactory::class);
            $preSchemaFrameworkBootstrap = $this->preRouteSchemaStages['framework_db_bootstrap']
                ?? ObjectManager::make(FrameworkDbBootstrapStage::class, ['connectionFactory' => $connectionFactory]);
            if (!$preSchemaFrameworkBootstrap->isCommitted()) {
                $preSchemaFrameworkBootstrap->prepare([]);
                RegistryProgress::log('Framework DB bootstrap commit started');
                $preSchemaFrameworkBootstrap->commit();
            }
            RegistryProgress::log('Framework DB bootstrap finished');

            RegistryProgress::section('setup:upgrade post-registry EAV schema');
            /** @var Handle $preSchemaModuleHandle */
            $preSchemaModuleHandle = ObjectManager::getInstance(Handle::class);
            $preSchemaEavStage = $this->preRouteSchemaStages['eav_schema']
                ?? ObjectManager::make(EavSchemaStage::class, [
                'eventsManager' => ObjectManager::getInstance(\Weline\Framework\Event\EventsManager::class),
                'connectionFactory' => $connectionFactory,
                'printing' => $this->printing,
            ]);
            if (!$preSchemaEavStage->isCommitted()) {
                RegistryProgress::log('EAV schema prepare started');
                $preSchemaEavStage->prepare([]);
                RegistryProgress::log('EAV schema commit started');
                $preSchemaEavStage->commit();
            }
            RegistryProgress::log('EAV schema finished');

            RegistryProgress::section('setup:upgrade setup script contract preflight');
            $preflightModules = Env::getInstance()->getModuleList();
            $preflightInstall = [];
            $preflightUpgrade = [];
            $moduleHelperPreflight = ObjectManager::getInstance(\Weline\Framework\Module\Helper\Data::class);
            foreach ($preflightModules as $preName => $preMod) {
                if (!empty($preMod['installing'])) {
                    $preflightInstall[] = new Module($preMod);
                }
                $targetV = (string)($preMod['version'] ?? '1.0.0');
                $setupV = (string)($preMod['setup_version'] ?? '');
                $needUp = !empty($preMod['upgrading']) || !empty($preMod['pending_setup_upgrade']);
                if ($setupV !== '') {
                    $needUp = $needUp || $moduleHelperPreflight->isUpgrade($setupV, $targetV);
                }
                if ($needUp) {
                    $preflightUpgrade[] = new Module($preMod);
                }
            }
            ObjectManager::getInstance(SetupScriptContractValidator::class)
                ->assertContracts($preflightInstall, $preflightUpgrade);
            RegistryProgress::log('Setup script contract preflight finished');

            RegistryProgress::section('setup:upgrade post-registry schema diff');
            $preSchemaDiffStage = $this->preRouteSchemaStages['schema_diff']
                ?? ObjectManager::make(ReleaseDatabaseStage::class);
            if (!$preSchemaDiffStage->isCommitted()) {
                RegistryProgress::log('Schema diff prepare started');
                $preSchemaDiffStage->prepare($setupStageContext);
                $this->profileMark('schema-prepare', $__profileAt);
                RegistryProgress::log('Schema diff commit started');
                $preSchemaDiffStage->commit();
                $this->profileMark('schema-commit', $__profileAt);
            }
            RegistryProgress::log('Schema diff finished');

            RegistryProgress::section('setup:upgrade pending registrations');
            RegistryProgress::log('Pending module registrations started');
            Register::runPendingRegistrations();
            RegistryProgress::log('Pending module registrations finished');
            Register::clearRegisterPhase();
            RegistryProgress::log('Register phase cleared');

            return [
                'framework_db_bootstrap' => $preSchemaFrameworkBootstrap,
                'eav_schema' => $preSchemaEavStage,
                'schema_diff' => $preSchemaDiffStage,
            ];
        });
        // MODULE 注册与 pending registration 可能刚修正模块版本/路径；
        // 搬迁校验必须以落盘结果为准，不能继续使用注册前的 Env 快照。
        $modules = Env::getInstance()->getModuleList(true);
        $no_modules = [];
        $diff_base_path_modules = [];
        $missing_register_files = [];
        foreach ($modules as $module) {
            if (!isset($dependencyModules[$module['name']])) {
                // 检查模块的 register.php 文件是否存在
                $expected_register_file = ($module['base_path'] ?? '') . DS . 'register.php';
                if (file_exists($expected_register_file)) {
                    // register.php 文件存在但无法解析，可能是文件格式问题
                    // 这种情况下，模块实际上是存在的，只是 register.php 无法解析
                    // 我们应该允许继续执行，但给出警告
                    $missing_register_files[$module['name']] = $expected_register_file;
                } else {
                    // register.php 文件不存在，这是真正的"未找到"模块
                    $no_modules[] = $module['name'];
                }
            }
            $dependencyModule = $dependencyModules[$module['name']]??[];
            $moduleBasePath = $module['base_path'] ?? '';
            $dependencyBasePath = $dependencyModule['base_path'] ?? '';
            // Composer/vendor 目录可能通过符号链接挂载。发现器保留别名路径，
            // 而 register.php 的 __DIR__ 返回真实路径；两者指向同一目录时不应误判搬迁。
            $moduleComparablePath = realpath(rtrim($moduleBasePath, '/\\'))
                ?: rtrim($moduleBasePath, '/\\');
            $dependencyComparablePath = realpath(rtrim($dependencyBasePath, '/\\'))
                ?: rtrim($dependencyBasePath, '/\\');
            if ($moduleComparablePath !== $dependencyComparablePath) {
                $diff_base_path_modules[] = $module['name'];
            }
        }
        
        // 如果有 register.php 文件存在但无法解析的模块，输出详细信息
        // 这些模块实际上是存在的，只是 register.php 无法解析，不应该阻止升级
        if (!empty($missing_register_files)) {
            $this->printing->warning(__('以下模块的 register.php 文件存在但无法解析，将尝试手动注册：'));
            foreach ($missing_register_files as $moduleName => $registerFile) {
                $this->printing->warning(__('  - %{1}: %{2}', [$moduleName, $registerFile]));
                // 尝试读取文件内容，帮助调试
                $fileContent = file_get_contents($registerFile);
                if (trim($fileContent) === '') {
                    $this->printing->warning(__('    文件为空，将跳过该模块的自动注册。'));
                } elseif (strpos($fileContent, 'Register::register') === false) {
                    $this->printing->warning(__('    文件中未找到 Register::register() 调用，将跳过该模块的自动注册。'));
                } else {
                    $this->printing->warning(__('    文件中包含 Register::register() 调用，但解析失败，可能是语法错误。将尝试直接执行该文件。'));
                    // 尝试直接执行 register.php 文件
                    try {
                        if (is_file($registerFile)) {
                            require $registerFile;
                            $this->printing->success(__('    ✓ 已成功执行 register.php 文件。'));
                        }
                    } catch (\Exception $e) {
                        $this->printing->warning(__('    执行 register.php 文件时出错：%{1}', [$e->getMessage()]));
                    }
                }
            }
            $this->printing->note(__('这些模块的 register.php 文件无法自动解析，但不会中断升级流程。'));
        }
        
        // 只有真正找不到 register.php 文件的模块才抛出异常
        if ($no_modules) {
            $this->cleanupMissingModuleAclResidues($no_modules);
            $this->removeMissingModulesFromModulesFile($no_modules);
            $system->exec(PHP_BINARY . ' bin/w cache:clear -f');
            $this->printing->setup(__('发现网站正在进行搬迁，请再次运行php bin/w setup:upgrade命令！如果还有有问题请运行composer update后再次运行。'));
            $this->printing->setup(__('%{modules} 模块未找到(异常卸载)，已从 modules.php 移除；请再次执行：php bin/w setup:upgrade', ['modules' => implode(' ', $no_modules)]));
            // 抛出异常而不是exit，让外层的try-catch-finally可以正确处理并释放锁
            throw new Exception(__('模块检查失败：%{modules} 模块未找到(异常卸载)，已自动从 modules.php 移除，请再次执行 php bin/w setup:upgrade 完成升级', ['modules' => implode(' ', $no_modules)]));
        }
        if ($diff_base_path_modules) {
            $this->cleanupMissingModuleAclResidues($diff_base_path_modules);
            $this->removeMissingModulesFromModulesFile($diff_base_path_modules);
            $system->exec(PHP_BINARY . ' bin/w cache:clear -f');
            $this->printing->setup(__('发现网站正在进行搬迁，请再次运行php bin/w setup:upgrade命令！如果还有有问题请运行composer update后再次运行。'));
            $this->printing->setup(__('%{modules} 模块路径不一致(异常搬迁)，已从 modules.php 移除；请再次执行：php bin/w setup:upgrade', ['modules' => implode(' ', $diff_base_path_modules)]));
            // 抛出异常而不是exit，让外层的try-catch-finally可以正确处理并释放锁
            throw new Exception(__('模块检查失败：%{modules} 模块路径不一致(异常搬迁)，已自动从 modules.php 移除，请再次执行 php bin/w setup:upgrade 完成升级', ['modules' => implode(' ', $diff_base_path_modules)]));
        }

        $dependencyModuleNames = array_keys($dependencyModules);
        foreach ($modules as $module) {
            if (!in_array($module['name'], $dependencyModuleNames)) {
                $this->printing->error(__('发现严重错误！请检查 %{1} 模块是否已经被删除，请手动确认并删除 %{2} 中关于此模块的信息！', [$module['name'], Env::path_MODULES_FILE]));
                $this->printing->note(__('输入以下信息选项，确认操作！'));
                $this->printing->note(__('1) 停止执行。手动确认模块信息并处理。【默认】'));
                $this->printing->note(__('2) 继续执行。（可能会出现不可预知的错误）'));
                $anser = $system->input();
                if ($anser == '1' || ($anser != '2')) {
                    $this->printing->setup(__('程序停止运行，请检查问题后继续执行！'));
                    // 抛出异常而不是exit，让外层的try-catch-finally可以正确处理并释放锁
                    throw new Exception(__('用户选择停止执行：模块 %{1} 已被删除，请手动确认并删除 %{2} 中关于此模块的信息', [$module['name'], Env::path_MODULES_FILE]));
                }
                $this->printing->setup(__('你选择了继续执行，可能会出现不可预知的错误。'));
                $total = 3;
                for ($i = 1; $i <= $total; $i++) {
                    echo __("%{1} 秒后程序继续执行 %{2} ...\r", [$total, $i]);
                    // 模拟处理时间
                    usleep(1000000);
                }
            }
        }

        // ========== 使用阶段更新管理器统一管理所有更新 ==========
        // 仅路由模式已在上方 $appoint 早退；此处只处理全量/--model 路径。
        /**@var Handle $module_handle */
        $module_handle = ObjectManager::getInstance(Handle::class);
        $modules = $module_handle->getModules();
        
        $stageNumber = 1;
        $this->profileMark('registry+register', $__profileAt);
        $this->printing->note($stageNumber . '、初始化阶段更新管理器...', '系统');
        /**@var StageUpdateManager $stageManager */
        $stageManager = ObjectManager::getInstance(StageUpdateManager::class);

        // Order 0: Framework 数据库引导（Migration/MigrationBackup 等 bootstrap 表）
        $connectionFactory = ObjectManager::getInstance(ConnectionFactory::class);
        $frameworkDbBootstrapStage = $preSchemaStages['framework_db_bootstrap'];
        $stageManager->registerStage($frameworkDbBootstrapStage, 0);

        // 创建各个更新阶段
        $moduleSetupStage = ObjectManager::make(ModuleSetupStage::class, ['moduleHandle' => $module_handle]);
        $stageManager->registerStage($moduleSetupStage, 1);

        // 创建数据库更新阶段与声明式 Schema Diff 阶段（仅路由模式已早退）
        $databaseStage = null;
        $eavSchemaStage = $preSchemaStages['eav_schema'];
        $stageManager->registerStage($eavSchemaStage, 2);


        $schemaDiffStage = $preSchemaStages['schema_diff'];
        $stageManager->registerStage($schemaDiffStage, 4);

        /**@var \Weline\Framework\Router\Helper\Data $routerHelper */
        $routerHelper = ObjectManager::getInstance(\Weline\Framework\Router\Helper\Data::class);
        $routeStage = ObjectManager::make(RouteUpdateStage::class, ['routerHelper' => $routerHelper]);
        $stageManager->registerStage($routeStage, 5);

        $fileStage = ObjectManager::make(FileUpdateStage::class);
        $stageManager->registerStage($fileStage, 6);
        
        // ========== 批量收集所有更新任务 ==========
        $stageNumber++;
        $this->profileMark('preSchema/pending', $__profileAt);
        $this->printing->note($stageNumber . '、批量收集模块更新任务...', '系统');
        
        // 收集模块安装/升级任务（按模块 Fiber 调度，主线程登记）
        /** @var \Weline\Framework\Module\Helper\Data $moduleHelper */
        $moduleHelper = ObjectManager::getInstance(\Weline\Framework\Module\Helper\Data::class);
        $setupCollectBatch = new FiberTaskBatch(null, true, 'WELINE_SETUP_FIBER_CONCURRENCY');
        $setupCollectBatch->mapModules(
            $modules,
            static function (string $module_name, array $module) use ($moduleHelper, $modules, $args): array {
                $moduleObj = new Module($module);
                $targetVersion = (string)($module['version'] ?? '1.0.0');
                $setupVersion = (string)($module['setup_version'] ?? '');
                if ($setupVersion === '') {
                    $needsUpgrade = !empty($module['upgrading']) || !empty($module['pending_setup_upgrade']);
                } else {
                    $needsUpgrade = $moduleHelper->isUpgrade($setupVersion, $targetVersion)
                        || !empty($module['upgrading'])
                        || !empty($module['pending_setup_upgrade']);
                }

                $actions = [];
                if ($needsUpgrade) {
                    $actions[] = [
                        'type' => 'upgrade',
                        'module' => $moduleObj,
                        'from' => $setupVersion !== '' ? $setupVersion : ($module['version'] ?? '?'),
                        'to' => $targetVersion,
                    ];
                }
                if (isset($module['installing']) and $module['installing']) {
                    $actions[] = ['type' => 'install', 'module' => $moduleObj];
                }
                if (defined('DEV') && DEV && isset($args['dev-rerun-install'])
                    && empty($module['installing']) && !$needsUpgrade
                    && !$moduleHelper->isDisabled($modules, $module_name)) {
                    $moduleObj->setData('dev_force_run_install', true);
                    $actions[] = ['type' => 'dev_install', 'module' => $moduleObj];
                }

                return $actions;
            },
            function (string $phase, array $ctx) use ($moduleSetupStage): void {
                if ($phase !== 'task' || !($ctx['ok'] ?? false)) {
                    return;
                }
                $actions = $ctx['result'] ?? [];
                if (!\is_array($actions)) {
                    return;
                }
                foreach ($actions as $action) {
                    if (!\is_array($action)) {
                        continue;
                    }
                    $type = (string)($action['type'] ?? '');
                    $mod = $action['module'] ?? null;
                    if (!$mod instanceof Module) {
                        continue;
                    }
                    if ($type === 'upgrade') {
                        $moduleSetupStage->addUpgradeTask($mod);
                        $this->printing->note(__('收集模块升级任务：%{1}（%{2} → %{3}）', [
                            $mod->getName(),
                            (string)($action['from'] ?? '?'),
                            (string)($action['to'] ?? '?'),
                        ]));
                    } elseif ($type === 'install') {
                        $moduleSetupStage->addInstallTask($mod);
                        $this->printing->note(__('收集模块安装任务：%{1}', [$mod->getName()]));
                    } elseif ($type === 'dev_install') {
                        $moduleSetupStage->addInstallTask($mod);
                        $this->printing->note(__('收集模块开发环境重跑安装脚本：%{1}', [$mod->getName()]));
                    }
                }
            },
            [
                'env' => 'WELINE_SETUP_FIBER_CONCURRENCY',
                'fail_fast' => true,
                'label' => 'module-setup-collect',
                'filter' => $argsModule ?: null,
                'keep_results' => false,
            ]
        );
        unset($setupCollectBatch);
        
        // 收集数据库更新任务（仅在非仅更新路由模式下执行）
        // 如果是仅更新路由模式，跳过数据库更新任务收集
        if ($databaseStage !== null) {
            $this->printing->note(__('   - 批量收集数据库更新任务（Fiber 按模块）...'));
            $moduleHelper = ObjectManager::getInstance(\Weline\Framework\Module\Helper\Data::class);
            $oldModules = $module_handle->getModules();
            $dbCollectBatch = new FiberTaskBatch(null, true, 'WELINE_SETUP_FIBER_CONCURRENCY');
            $dbCollectBatch->mapModules(
                $modules,
                static function (string $module_name, array $module) use ($moduleHelper, $oldModules): array {
                    $moduleObj = new Module($module);
                    $fromSetup = (string)($module['setup_version']
                        ?? $oldModules[$moduleObj->getName()]['setup_version']
                        ?? $oldModules[$moduleObj->getName()]['version']
                        ?? '0.0.0');
                    $setupContext = ObjectManager::make(SetupContext::class, [
                        'module_name' => $moduleObj->getName(),
                        'module_version' => $moduleObj->getVersion(),
                        'module_description' => $moduleObj->getDescription(),
                        'from_setup_version' => $fromSetup !== '' ? $fromSetup : '0.0.0',
                    ], '__construct');

                    $tasks = [];
                    if (isset($module['installing']) and $module['installing']) {
                        $tasks[] = [$moduleObj, $setupContext, 'install'];
                        if (DEV) {
                            $tasks[] = [$moduleObj, $setupContext, 'setup'];
                        }
                    } elseif (isset($module['upgrading']) and $module['upgrading']) {
                        $old_version = $moduleHelper->isInstalled($oldModules, $moduleObj->getName())
                            ? ($oldModules[$moduleObj->getName()]['version'] ?? '1.0.0')
                            : '1.0.0';
                        if ($moduleHelper->isUpgrade($old_version, $moduleObj->getVersion())) {
                            $tasks[] = [$moduleObj, $setupContext, 'upgrade'];
                        }
                        if (DEV) {
                            $tasks[] = [$moduleObj, $setupContext, 'setup'];
                        }
                    } else {
                        if (DEV) {
                            $tasks[] = [$moduleObj, $setupContext, 'setup'];
                        }
                    }

                    return $tasks;
                },
                function (string $phase, array $ctx) use ($databaseStage): void {
                    if ($phase === 'start') {
                        $this->printing->note(__(
                            '   - 数据库任务 Fiber 收集：%{total} 模块，并发 %{c}',
                            [
                                'total' => (int)($ctx['total'] ?? 0),
                                'c' => (int)($ctx['concurrency'] ?? 1),
                            ]
                        ));
                        return;
                    }
                    if ($phase !== 'task' || !($ctx['ok'] ?? false)) {
                        return;
                    }
                    $moduleTasks = $ctx['result'] ?? [];
                    if (!\is_array($moduleTasks)) {
                        return;
                    }
                    foreach ($moduleTasks as $row) {
                        if (!\is_array($row) || \count($row) < 3) {
                            continue;
                        }
                        [$moduleObj, $setupContext, $type] = $row;
                        $databaseStage->addUpdateTask($moduleObj, $setupContext, $type);
                    }
                },
                [
                    'env' => 'WELINE_SETUP_FIBER_CONCURRENCY',
                    'fail_fast' => true,
                    'label' => 'db-task-collect',
                    'filter' => $argsModule ?: null,
                    'keep_results' => false,
                ]
            );
            unset($dbCollectBatch);
        } else {
            $this->printing->note(__('   - 仅更新路由模式，跳过数据库更新任务收集'));
        }
        gc_collect_cycles();
        $this->noteSetupMemory('模块/DB 任务收集后');
        
        // 仅在将提交 route_update 时准备并收集路由；单独指定其他阶段（如 schema_diff）时跳过，避免 enableBatchMode 清空缓冲后不 flush 导致路由丢失
        $willCommitRoute = $shouldCommitStage(self::STAGE_ROUTE_UPDATE);
        if ($willCommitRoute && $this->routeFingerprintPending === []) {
            $routePlan = $this->resolveRouteFingerprintPlan($modules, $argsModule ?: []);
            $this->skipRouteCollect = !empty($routePlan['skip_all']);
            $this->routeChangedModules = $this->skipRouteCollect
                ? []
                : ($routePlan['changed'] !== [] ? $routePlan['changed'] : null);
            $this->routeFingerprintPending = $routePlan['fingerprints'];
        }
        $skipRouteEntirely = $willCommitRoute && $this->skipRouteCollect;
        if ($skipRouteEntirely) {
            $this->printing->note(__('   - 路由 Controller 源指纹全员命中，跳过 route prepare/collect/commit'));
            $routeStage->prepare(['skip_route_stage' => true]);
            // 仍收集菜单；禁止 after_route 全量 orphan（无 registry 时会误删 ACL）
            $this->printing->note(__('   - 收集菜单（路由全跳仍需 menu.xml / 启停集合同步）...'));
            try {
                $eventsManager = ObjectManager::getInstance(EventsManager::class);
                $menuEventData = $this->withForceMenuEventData([]);
                $eventsManager->dispatch('Weline_Framework_Setup::before_route_collection', $menuEventData);
            } catch (\Throwable $e) {
                $this->printing->warning(__('菜单预收集失败（可能影响 ACL 断言）：%{1}', [$e->getMessage()]));
            }
            gc_collect_cycles();
            $willCommitRoute = false;
        } elseif ($willCommitRoute) {
            $modulesToClear = $argsModule ?: [];
            $seedPartial = false;
            if ($modulesToClear === [] && \is_array($this->routeChangedModules) && $this->routeChangedModules !== []) {
                // 部分指纹命中：batch seed 后仅 clear+重扫变更模块（非 -m 磁盘增量路径）
                $modulesToClear = $this->routeChangedModules;
                $seedPartial = true;
            }
            $routeStage->prepare([
                'modules_to_clear' => $modulesToClear,
                'seed_partial' => $seedPartial,
            ]);
        }
        
        // 🔧 先提交 SchemaDiff，确保表已创建，再收集路由（registerRoute 会触发 ControllerAttributes 查询 m_acl 等表；--route 模式同样需要表已存在）
        if ($databaseStage !== null) {
            $frameworkDbBootstrapStage = $stageManager->getStage('framework_db_bootstrap');
            $eavSchemaStage = $stageManager->getStage('eav_schema');
            $schemaDiffStage = $stageManager->getStage('schema_diff');
            if ($frameworkDbBootstrapStage && !$frameworkDbBootstrapStage->isCommitted()) {
                $frameworkDbBootstrapStage->prepare($setupStageContext);
                if ($frameworkDbBootstrapStage->isPrepared()) {
                    $this->printing->note(__('   - 提前提交 Framework 数据库引导（供 SchemaDiff 使用）...'));
                    $frameworkDbBootstrapStage->commit();
                }
            }
            if ($eavSchemaStage && !$eavSchemaStage->isCommitted()) {
                $eavSchemaStage->prepare($setupStageContext);
                if ($eavSchemaStage->isPrepared()) {
                    $this->printing->note(__('   - 提前提交 EavSchema...'));
                    $eavSchemaStage->commit();
                }
            }
            if ($schemaDiffStage && !$schemaDiffStage->isCommitted()) {
                $schemaDiffStage->prepare($setupStageContext);
                if (\method_exists($schemaDiffStage, 'wasSourceFingerprintSkipped')
                    && !$schemaDiffStage->wasSourceFingerprintSkipped()) {
                    $this->sourceTreeChanged = true;
                }
                if ($schemaDiffStage->isPrepared()) {
                    $this->printing->note(__('   - 提前提交 SchemaDiff（确保表在路由收集前已创建）...'));
                    $schemaDiffStage->commit();
                }
            }
            gc_collect_cycles();
        }
        if ($willCommitRoute && !$this->skipRouteCollect) {
            $this->sourceTreeChanged = true;
        }
        
        // 先收集菜单（MenuCollector diff 写入 weline_acl type=menus），确保 ControllerAttributes 断言时 parent_source 已存在
        if ($willCommitRoute) {
            $this->printing->note(__('   - 收集菜单（先于路由，供 ACL 断言校验 parent_source）...'));
            try {
                $eventsManager = ObjectManager::getInstance(EventsManager::class);
                $menuEventData = $this->withForceMenuEventData([]);
                $eventsManager->dispatch('Weline_Framework_Setup::before_route_collection', $menuEventData);
            } catch (\Throwable $e) {
                $this->printing->warning(__('菜单预收集失败（可能影响 ACL 断言）：%{1}', [$e->getMessage()]));
            }
            gc_collect_cycles();
        }
        
        // 收集路由注册任务（仅在将提交 route_update 时执行，避免污染路由缓冲）
        if ($willCommitRoute) {
        $this->profileMark('stages-prepare', $__profileAt);
            $this->printing->note(__('   - 批量收集路由注册任务（Fiber 协作）...'));
            $routeBatch = new FiberTaskBatch(
                null,
                true,
                'WELINE_ROUTE_FIBER_CONCURRENCY'
            );
            $routeFilter = $argsModule ?: null;
            if ($routeFilter === null && \is_array($this->routeChangedModules) && $this->routeChangedModules !== []) {
                $routeFilter = $this->routeChangedModules;
            }
            try {
                $routeBatch->mapModules(
                    $modules,
                    static function (string $module_name, mixed $module) use ($module_handle): string {
                        $module_handle->registerRoute(new Module(\is_array($module) ? $module : []));

                        return $module_name;
                    },
                    function (string $phase, array $ctx): void {
                        if ($phase !== 'start' && $phase !== 'task') {
                            return;
                        }
                        if ($phase === 'start') {
                            $this->printing->note(__(
                                '   - 路由 Fiber 收集：%{total} 模块，并发 %{c}',
                                [
                                    'total' => (int)($ctx['total'] ?? 0),
                                    'c' => (int)($ctx['concurrency'] ?? 1),
                                ]
                            ));
                            return;
                        }
                        $done = (int)($ctx['done'] ?? 0);
                        $total = (int)($ctx['total'] ?? 0);
                        if ($done === 1 || ($done % 20) === 0 || $done === $total) {
                            $this->printing->note(__(
                                '   - 路由扫描进度：[%{i}/%{total}] %{module}',
                                [
                                    'i' => $done,
                                    'total' => $total,
                                    'module' => (string)($ctx['key'] ?? ''),
                                ]
                            ));
                            if (\defined('STDOUT') && \is_resource(STDOUT)) {
                                \fflush(STDOUT);
                            }
                        }
                    },
                    [
                'env' => 'WELINE_ROUTE_FIBER_CONCURRENCY',
                'fail_fast' => true,
                'label' => 'route-collect',
                'filter' => $routeFilter,
                'keep_results' => false,
            ]
                );
            } catch (Exception $exception) {
                $this->printing->error(__('模块路由注册失败：%{1}', [$exception->getMessage()]));
                $routeStage->rollback();
                throw new Exception(__('模块路由注册失败：%{1}', [$exception->getMessage()]));
            } catch (\Throwable $exception) {
                $this->printing->error(__('模块路由注册失败：%{1}', [$exception->getMessage()]));
                $routeStage->rollback();
                throw new Exception(__('模块路由注册失败：%{1}', [$exception->getMessage()]));
            } finally {
                unset($routeBatch);
            }
            $this->printing->success(__(
                '✓ 路由扫描收集完成（内存缓冲）；先落盘控制器 ACL，再 orphan diff，路由文件仍在 route_update 提交时写入'
            ));
            $this->noteSetupMemory('路由扫描收集后');
            // Defer 队列必须在 orphan diff 前落盘并写入 CollectedAclSourceIdsRegistry；
            // 否则 touched 模块上「尚未 flush 的方法级 ACL」会被当成孤儿删掉。
            try {
                /** @var \Weline\Framework\Module\Helper\Data $moduleHelperForAcl */
                $moduleHelperForAcl = ObjectManager::getInstance(\Weline\Framework\Module\Helper\Data::class);
                $deferredAclCount = $moduleHelperForAcl->getDeferredControllerAttributesCount();
                if ($deferredAclCount > 0) {
                    $this->printing->note(__(
                        '   - orphan 前落盘暂存控制器 ACL 事件：%{n} 条…',
                        ['n' => $deferredAclCount]
                    ));
                }
                $moduleHelperForAcl->flushDeferredControllerAttributes();
            } catch (\Throwable $e) {
                $this->printing->error(__('orphan 前 ACL 落盘失败：%{1}', [$e->getMessage()]));
                throw new Exception(__('orphan 前 ACL 落盘失败：%{1}', [$e->getMessage()]));
            }
            // 路由收集完成后做 ACL diff（清理已卸载模块的 type=pc 等）
            try {
                $eventsManager = ObjectManager::getInstance(EventsManager::class);
                $touchedForAcl = $argsModule ?: null;
                if ($touchedForAcl === null && \is_array($this->routeChangedModules) && $this->routeChangedModules !== []) {
                    $touchedForAcl = $this->routeChangedModules;
                }
                $afterRouteCollectionEventData = [
                    'touched_modules' => $touchedForAcl,
                ];
                $eventsManager->dispatch('Weline_Framework_Setup::after_route_collection', $afterRouteCollectionEventData);
            } catch (\Throwable $e) {
                $this->printing->warning(__('路由收集后 ACL 同步失败：%{1}', [$e->getMessage()]));
            }
            gc_collect_cycles();
        }
        
        // ========== 准备所有阶段 ==========
        $stageNumber++;
        $this->profileMark('route/menu-collect', $__profileAt);
        $this->printing->note($stageNumber . '、准备所有更新阶段...', '系统');
        try {
            $stageManager->prepareAll([
                'skip_route_stage' => !$willCommitRoute,
                'operation_id' => $this->setupOperationId,
            ]);
            $this->printing->success(__('✓ 所有阶段准备完成'));
            gc_collect_cycles();
        } catch (Exception $e) {
            $this->printing->error(__('阶段准备失败：%{1}', [$e->getMessage()]));
            throw $e;
        }
        
        // ========== 验证所有阶段 ==========
        $stageNumber++;
        $this->printing->note($stageNumber . '、验证所有更新阶段...', '系统');
        try {
            $stageManager->validateAll();
            $this->printing->success(__('✓ 所有阶段验证通过'));
            gc_collect_cycles();
        } catch (Exception $e) {
            $this->printing->error(__('阶段验证失败：%{1}', [$e->getMessage()]));
            // 回滚所有已准备的阶段
            foreach ($stageManager->getStatus() as $stageName => $status) {
                $stage = $stageManager->getStage($stageName);
                // Framework/EAV/SchemaDiff 为 pending registration 已前置提交的
                // 依赖事实。保持原行为：后续阶段验证失败时不回滚
                // 这些已提交阶段，只回滚尚未提交的准备数据。
                if ($stage && $stage->isPrepared() && !$stage->isCommitted()) {
                    $stage->rollback();
                }
            }
            throw $e;
        }
        
        // ========== 提交所有阶段（分步执行，支持动态收集） ==========
        $stageNumber++;
        $this->printing->note($stageNumber . '、提交所有更新阶段（批量执行）...', '系统');
        try {
            // 第一步：先提交 SchemaDiff 等数据库阶段，确保表已创建，再执行模块 Install/Upgrade（种子数据依赖表已存在）
            if ($databaseStage !== null) {
                $frameworkDbBootstrapStage = $stageManager->getStage('framework_db_bootstrap');
                $needBootstrapTables = $shouldCommitStage(self::STAGE_EAV_SCHEMA) || $shouldCommitStage(self::STAGE_SCHEMA_DIFF) || $shouldCommitStage(self::STAGE_DATABASE_UPDATE);
                if ($needBootstrapTables && $frameworkDbBootstrapStage && $frameworkDbBootstrapStage->isPrepared() && !$frameworkDbBootstrapStage->isCommitted()) {
                    $this->printing->note(__('   - 提交 Framework 数据库引导阶段（%{1}）（依赖阶段，先执行）...', [self::STAGE_FRAMEWORK_DB_BOOTSTRAP]));
                    $frameworkDbBootstrapStage->commit();
                } elseif ($shouldCommitStage(self::STAGE_FRAMEWORK_DB_BOOTSTRAP) && $frameworkDbBootstrapStage && $frameworkDbBootstrapStage->isPrepared() && !$frameworkDbBootstrapStage->isCommitted()) {
                    $this->printing->note(__('   - 提交 Framework 数据库引导阶段（%{1}）...', [self::STAGE_FRAMEWORK_DB_BOOTSTRAP]));
                    $frameworkDbBootstrapStage->commit();
                } elseif (($needBootstrapTables || $shouldCommitStage(self::STAGE_FRAMEWORK_DB_BOOTSTRAP)) && $frameworkDbBootstrapStage?->isCommitted()) {
                    $this->printing->note(__('   - Framework 数据库引导阶段已在 pending registration 前提交，跳过重复执行'));
                } elseif ($stageFilter !== null && !$shouldCommitStage(self::STAGE_FRAMEWORK_DB_BOOTSTRAP) && !$needBootstrapTables) {
                    $this->printing->note(__('   - 跳过阶段 %{1}', [self::STAGE_FRAMEWORK_DB_BOOTSTRAP]));
                }
                $eavSchemaStage = $stageManager->getStage('eav_schema');
                if ($shouldCommitStage(self::STAGE_EAV_SCHEMA) && $eavSchemaStage && $eavSchemaStage->isPrepared() && !$eavSchemaStage->isCommitted()) {
                    $this->printing->note(__('   - 提交 EavSchema 阶段（%{1}）...', [self::STAGE_EAV_SCHEMA]));
                    $eavSchemaStage->commit();
                } elseif ($shouldCommitStage(self::STAGE_EAV_SCHEMA) && $eavSchemaStage?->isCommitted()) {
                    $this->printing->note(__('   - EavSchema 阶段已在 pending registration 前提交，跳过重复执行'));
                } elseif ($stageFilter !== null && !$shouldCommitStage(self::STAGE_EAV_SCHEMA)) {
                    $this->printing->note(__('   - 跳过阶段 %{1}', [self::STAGE_EAV_SCHEMA]));
                }
                $schemaDiffStage = $stageManager->getStage('schema_diff');
                if ($shouldCommitStage(self::STAGE_SCHEMA_DIFF) && $schemaDiffStage && $schemaDiffStage->isPrepared() && !$schemaDiffStage->isCommitted()) {
                    $this->printing->note(__('   - 提交 SchemaDiff 阶段（%{1}）（表结构先于 Install 种子数据）...', [self::STAGE_SCHEMA_DIFF]));
                    $schemaDiffStage->commit();
                } elseif ($shouldCommitStage(self::STAGE_SCHEMA_DIFF) && $schemaDiffStage?->isCommitted()) {
                    $this->printing->note(__('   - SchemaDiff 阶段已在 pending registration 前提交，跳过重复执行'));
                } elseif ($stageFilter !== null && !$shouldCommitStage(self::STAGE_SCHEMA_DIFF)) {
                    $this->printing->note(__('   - 跳过阶段 %{1}', [self::STAGE_SCHEMA_DIFF]));
                }
                gc_collect_cycles();
            }

            // 第三步：提交模块安装/升级阶段（此时表与文件迁移已就绪）
            if ($shouldCommitStage(self::STAGE_MODULE_SETUP)) {
                $setupTaskCount = method_exists($moduleSetupStage, 'getTaskCount')
                    ? (int)$moduleSetupStage->getTaskCount()
                    : 0;
                $this->printing->note(__(
                    '   - 提交模块安装/升级阶段（%{1}），待执行任务 %{2} 个...',
                    [self::STAGE_MODULE_SETUP, $setupTaskCount]
                ));
                if (\defined('STDOUT') && \is_resource(STDOUT)) {
                    \fflush(STDOUT);
                }
                $moduleSetupStage->commit();
            } else {
                $this->printing->note(__('   - 跳过阶段 %{1}', [self::STAGE_MODULE_SETUP]));
            }
            gc_collect_cycles();

            // 检查是否有模块被安装或升级（仅当执行了 module_setup 时）
            if ($shouldCommitStage(self::STAGE_MODULE_SETUP) && $moduleSetupStage->hasModuleInstalledOrUpgraded()) {
                $this->hasModuleInstalledOrUpgraded = true;
                
                // 模块安装/升级后，需要重新收集可能产生的新任务
                $this->printing->note(__('检测到模块安装/升级，重新收集后续任务...'));
                
                // 重新加载模块列表（可能有新模块被安装，或者模块状态已更新）
                $module_handle = ObjectManager::getInstance(Handle::class);
                $updatedModules = $module_handle->getModules();
                
                // 重新收集路由注册任务（仅当将提交 route_update 时执行）
                if ($willCommitRoute) {
                    $this->printing->note(__('   - 重新收集路由注册任务（Fiber 协作）...'));
                    $reRouteTasks = [];
                    foreach ($updatedModules as $module_name => $module) {
                        if ($argsModule and !in_array($module_name, $argsModule)) {
                            continue;
                        }
                        // 检查路由是否已经注册（通过检查批量缓存）
                        $needsRoute = true;
                        foreach (Env::router_files_PATH as $path) {
                            $routers = $routerHelper->getBatchRouters($path);
                            foreach ($routers as $router) {
                                $routerModule = '';
                                if (is_array($router)) {
                                    if (isset($router['module'])) {
                                        $routerModule = $router['module'];
                                    } elseif (isset($router['rule']) && is_array($router['rule']) && isset($router['rule']['module'])) {
                                        $routerModule = $router['rule']['module'];
                                    }
                                }
                                if ($routerModule === $module_name) {
                                    $needsRoute = false;
                                    break 2;
                                }
                            }
                        }
                        if (!$needsRoute) {
                            continue;
                        }
                        $reRouteTasks[$module_name] = function () use ($module_handle, $module_name, $module): string {
                            FiberTaskRunner::yield();
                            $module_handle->registerRoute(new Module($module));
                            FiberTaskRunner::yield();

                            return $module_name;
                        };
                    }
                    if ($reRouteTasks !== []) {
                        $reRouteBatch = new FiberTaskBatch(null, true, 'WELINE_ROUTE_FIBER_CONCURRENCY');
                        $reSettled = $reRouteBatch->settle(
                            $reRouteTasks,
                            function (string $phase, array $ctx): void {
                                if ($phase !== 'task' || !($ctx['ok'] ?? false)) {
                                    return;
                                }
                                $this->printing->note(__(
                                    '   - 为模块 %{1} 注册路由...',
                                    [(string)($ctx['key'] ?? '')]
                                ));
                            },
                            [
                                'env' => 'WELINE_ROUTE_FIBER_CONCURRENCY',
                                'fail_fast' => false,
                                'label' => 'route-recollect',
                            ]
                        );
                        foreach ($reSettled['failed'] as $item) {
                            $this->printing->warning(__('模块 %{1} 路由重新注册失败：%{2}，继续执行...', [
                                (string)($item['key'] ?? ''),
                                (string)($item['error'] ?? ''),
                            ]));
                        }
                        unset($reSettled, $reRouteBatch, $reRouteTasks);
                    }
                }
                
                // 重新验证已更新的阶段（确保新添加的任务有效）
                $this->printing->note(__('   - 重新验证更新的阶段...'));
                if ($databaseStage !== null) {
                    if (!$databaseStage->validate()) {
                        $status = $databaseStage->getStatus();
                        $errors = $status['errors'] ?? [];
                        $errorMsg = !empty($errors) ? implode('; ', $errors) : __('验证失败');
                        throw new Exception(__('数据库更新阶段验证失败：%{1}', [$errorMsg]));
                    }
                }
                if ($willCommitRoute && !$routeStage->validate()) {
                    $status = $routeStage->getStatus();
                    $errors = $status['errors'] ?? [];
                    $errorMsg = !empty($errors) ? implode('; ', $errors) : __('验证失败');
                    throw new Exception(__('路由更新阶段验证失败：%{1}', [$errorMsg]));
                }
            }
            
            // 第三步：提交数据库更新阶段（framework/eav/schema_diff 已在第一步提交）
            if ($databaseStage !== null) {
                if ($shouldCommitStage(self::STAGE_DATABASE_UPDATE)) {
                    $this->printing->note(__('   - 提交数据库更新阶段（%{1}）...', [self::STAGE_DATABASE_UPDATE]));
                    $databaseStage->commit();
                } else {
                    $this->printing->note(__('   - 跳过阶段 %{1}', [self::STAGE_DATABASE_UPDATE]));
                }
            } else {
                $this->printing->note(__('   - 跳过数据库更新阶段提交（databaseStage 未创建）'));
            }
            gc_collect_cycles();
            
            // 第四步：提交路由更新阶段
                if ($shouldCommitStage(self::STAGE_ROUTE_UPDATE)) {
                    $this->printing->note(__('   - 提交路由更新阶段（%{1}）...', [self::STAGE_ROUTE_UPDATE]));
                    if (\defined('STDOUT') && \is_resource(\STDOUT)) {
                        \fflush(\STDOUT);
                    }
                    $routeStage->commit();
                    $this->printing->success(__('   - 路由更新阶段已提交'));
                    if ($this->routeFingerprintPending !== []) {
                        $toPersist = $this->routeFingerprintPending;
                        if (\is_array($this->routeChangedModules) && $this->routeChangedModules !== []) {
                            $toPersist = [];
                            foreach ($this->routeChangedModules as $mod) {
                                $k = 'route:' . $mod;
                                if (isset($this->routeFingerprintPending[$k])) {
                                    $toPersist[$k] = $this->routeFingerprintPending[$k];
                                }
                            }
                        }
                        $this->persistRouteFingerprints($toPersist);
                    }
                    if (\defined('STDOUT') && \is_resource(\STDOUT)) {
                        \fflush(\STDOUT);
                    }
                } else {
                    $this->printing->note(__('   - 跳过阶段 %{1}', [self::STAGE_ROUTE_UPDATE]));
                }
            gc_collect_cycles();
            
            // 第五步：提交文件更新阶段
            if ($shouldCommitStage(self::STAGE_FILE_UPDATE)) {
                $this->printing->note(__('   - 提交文件更新阶段（%{1}）...', [self::STAGE_FILE_UPDATE]));
                $fileStage->commit();
            } else {
                $this->printing->note(__('   - 跳过阶段 %{1}', [self::STAGE_FILE_UPDATE]));
            }
            gc_collect_cycles();
            // 一次性重载 Env（含 modules.php），避免本进程后续 getModuleList 仍用旧缓存导致 base_path 等错误
            Env::getInstance()->reload();

            $this->printing->success(__('✓ 所有阶段更新完成！'));
            gc_collect_cycles();
        } catch (Exception $e) {
            $this->printing->error(__('阶段提交失败：%{1}', [$e->getMessage()]));
            throw $e;
        }
        
        if ($argsModule) {
            $this->printing->note(__('指定模块 %{1} 更新完毕！', [implode(', ', $argsModule)]));
        } else {
            $this->printing->note('模块更新完毕！');
        }
        $stageNumber++;
        $this->profileMark('stage-commit', $__profileAt);
        $this->printing->note($stageNumber . '、收集模块信息', '系统');
        # 加载module中的助手函数
        $modules = Env::getInstance()->getActiveModules();
        $function_files_content = '';
        
        // 文件头部：必须包含 <?php 和 declare(strict_types=1);
        $file_header = "<?php" . PHP_EOL . "declare(strict_types=1);" . PHP_EOL;
        
        // 如果指定了模块，先读取现有文件内容（保留其他模块的函数）
        $existing_content = '';
        if ($argsModule && is_file(Env::path_FUNCTIONS_FILE)) {
            $existing_content = file_get_contents(Env::path_FUNCTIONS_FILE);
            // 移除文件头部（如果存在），保留实际内容
            $existing_content = preg_replace('/^<\?php\s*declare\(strict_types=1\);\s*/i', '', $existing_content);
            // 尝试移除指定模块的旧函数（通过注释标记识别）
            // 注意：这是一个简化的实现，假设函数文件中有模块标记注释
            foreach ($argsModule as $moduleName) {
                // 移除以 "// Module: $moduleName" 开头的块直到下一个 "// Module:" 或文件结束
                $pattern = '/\/\/\s*Module:\s*' . preg_quote($moduleName, '/') . '.*?(?=\/\/\s*Module:|$)/s';
                $existing_content = preg_replace($pattern, '', $existing_content);
            }
            // 清理多余的空行
            $existing_content = preg_replace('/\n{3,}/', "\n\n", $existing_content);
            $existing_content = trim($existing_content);
        }
        
        foreach ($modules as $module) {
            if ($argsModule and !in_array($module['name'], $argsModule)) {
                continue;
            }
            $global_file_pattern = $module['base_path'] . 'Global' . DS . '*.php';
            $global_files = glob($global_file_pattern);
            if (!empty($global_files)) {
                // 添加模块标记注释（放在 declare 之后）
                $function_files_content .= PHP_EOL . '// Module: ' . $module['name'] . PHP_EOL;
                foreach ($global_files as $global_file) {
                    # 读取文件内容 去除注释以及每个文件末尾的 '\?\>'结束符
                    $file_content = file_get_contents($global_file);
                    // 移除文件中的 <?php 和 declare 语句（如果存在），因为已经在文件头部统一处理
                    $file_content = preg_replace('/^<\?php\s*/i', '', $file_content);
                    $file_content = preg_replace('/declare\(strict_types=1\);\s*/i', '', $file_content);
                    $file_content = str_replace('?>', '', $file_content);
                    $function_files_content .= trim($file_content) . PHP_EOL;
                }
            }
        }
        
        // 使用 FileUpdateStage 写入文件（内部 AtomicCompiledFilePublisher 原子发布）
        /**@var FileUpdateStage $fileStage */
        $fileStage = ObjectManager::make(FileUpdateStage::class);
        
        // 准备函数文件内容
        if ($argsModule && $function_files_content) {
            # 合并现有内容和新内容，确保文件头部正确
            $final_content = $file_header;
            if ($existing_content) {
                $final_content .= $existing_content . PHP_EOL;
            }
            $final_content .= trim($function_files_content);
            $fileStage->addFunctionsFile($final_content);
        } elseif (!$argsModule) {
            # 写入文件（完整升级，覆盖所有内容），确保文件头部正确
            $final_content = $file_header;
            if ($function_files_content) {
                $final_content .= trim($function_files_content);
            }
            $fileStage->addFunctionsFile($final_content);
        }
        
        // 准备并提交文件更新（只有在有内容需要写入时才执行）
        if (!empty($function_files_content)) {
            try {
                $this->printing->note(__('   - 准备函数文件更新...'));
                $fileStage->prepare();
                if ($fileStage->validate()) {
                    $this->printing->note(__('   - 写入函数文件：%{1}', [Env::path_FUNCTIONS_FILE]));
                    $fileStage->commit();
                    $this->printing->success(__('✓ 函数文件写入完成！'));
                } else {
                    $status = $fileStage->getStatus();
                    $errors = $status['errors'] ?? [];
                    $errorMsg = !empty($errors) ? implode('; ', $errors) : __('验证失败');
                    throw new Exception(__('函数文件更新验证失败：%{1}', [$errorMsg]));
                }
            } catch (Exception $exception) {
                $this->printing->error(__('函数文件写入失败：%{1}', [$exception->getMessage()]));
                $fileStage->rollback();
                throw $exception;
            }
        }

        $stageNumber++;

        // 步骤 7 前释放步 1–6 可能残留的引用
        gc_collect_cycles();


        // 清理其他
        $this->printing->note($stageNumber . '、触发模块升级后事件...', '系统');
        /**@var EventsManager $eventsManager */
        $eventsManager = ObjectManager::getInstance(EventsManager::class);
        // 将本次参与升级的模块名称传递给事件，便于观察者按模块增量处理
        $eventModules = $args['module'] ?? $args['m'] ?? [];
        if (is_string($eventModules)) {
            $eventModules = explode(' ', $eventModules);
        }
        
        // 区分启用和禁用的模块
        $enabledModules = [];
        $disabledModules = [];
        $env = Env::getInstance();
        
        if (empty($eventModules)) {
            // 如果没有指定模块，获取所有模块并分类
            $allModules = $env->getModuleList();
            foreach ($allModules as $moduleName => $moduleConfig) {
                if (!empty($moduleConfig['status'])) {
                    $enabledModules[] = $moduleName;
                } else {
                    $disabledModules[] = $moduleName;
                }
            }
        } else {
            // 如果指定了模块，检查每个模块的状态
            foreach ($eventModules as $moduleName) {
                if ($env->getModuleStatus($moduleName)) {
                    $enabledModules[] = $moduleName;
                } else {
                    $disabledModules[] = $moduleName;
                }
            }
        }
        
        // 先处理启用的模块（正常更新）
        if (!empty($enabledModules)) {
            $this->printing->note(__('处理已启用模块的升级后事件：%{1}', [implode(', ', $enabledModules)]));
            $moduleEventData = ['modules' => $enabledModules];
            $eventsManager->dispatch('Weline_Framework_Module::module_upgrade', $moduleEventData);
        }
        
        // 最后处理禁用的模块（仅做清理，不收集菜单等）
        if (!empty($disabledModules)) {
            $this->printing->note(__('跳过已禁用模块的菜单收集：%{1}', [implode(', ', $disabledModules)]));
            // 禁用的模块不触发菜单收集等操作，但可以触发其他清理操作
            // 如果需要，可以在这里添加禁用模块的特殊处理逻辑
        }


        // 生成 modules.json 用于 E2E 测试用例收集
        $stageNumber++;
        $this->printing->note($stageNumber . '、生成模块信息文件...', '系统');
        $this->generateModulesJson();
    }
    
    /**
     * 生成 modules.json 文件，用于 E2E 测试用例收集
     * 
     * @return void
     */
    private function generateModulesJson(): void
    {
        try {
            $this->printing->note(__('生成 modules.json 用于 E2E 测试用例收集...'));
            
            // 获取所有模块信息
            $modules = Env::getInstance()->getModuleList();
            
            // 构建 modules.json 数据结构
            $modulesData = [
                'generated_at' => date('c'), // ISO 8601 格式
                'modules' => []
            ];
            
            // 遍历所有模块，检查是否有测试目录
            foreach ($modules as $moduleName => $module) {
                $basePath = $module['base_path'] ?? '';
                if (empty($basePath)) {
                    continue;
                }
                
                // 检查测试目录是否存在
                $testPath = $this->resolveModuleE2eTestPath($basePath);
                $hasTests = $testPath !== null;
                
                // 转换为相对路径（统一使用正斜杠，兼容 Windows 和 Linux）
                $relativeBasePath = str_replace([BP . DS, DS], ['', '/'], $basePath);
                $relativeTestPath = $hasTests ? str_replace([BP . DS, DS], ['', '/'], $testPath) : null;
                
                // 移除末尾的斜杠
                $relativeBasePath = rtrim($relativeBasePath, '/');
                if ($relativeTestPath) {
                    $relativeTestPath = rtrim($relativeTestPath, '/');
                }
                
                $modulesData['modules'][$moduleName] = [
                    'name' => $moduleName,
                    'base_path' => $relativeBasePath,
                    'test_path' => $relativeTestPath,
                    'status' => $module['status'] ?? false,
                    'version' => $module['version'] ?? '1.0.0',
                    'has_tests' => $hasTests
                ];
            }
            
            // 确保 tests/e2e 目录存在
            $e2eDir = BP . 'tests' . DS . 'e2e';
            if (!is_dir($e2eDir)) {
                mkdir($e2eDir, 0755, true);
            }
            
            // 写入 modules.json
            $jsonFile = $e2eDir . DS . 'modules.json';
            $jsonContent = json_encode($modulesData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            file_put_contents($jsonFile, $jsonContent);

            /** @var TestCollectionService $testCollector */
            $testCollector = ObjectManager::getInstance(TestCollectionService::class);
            $testCollector->writeJson(
                $testCollector->collectE2eManifest(),
                $e2eDir . DS . 'collected-tests.json'
            );
            
            $this->printing->success(__('✓ modules.json 已生成: %{1}', [$jsonFile]));
        } catch (\Exception $e) {
            // 生成失败不影响系统升级，只记录警告
            w_log_warning(__('生成 modules.json 失败: %{1}', [$e->getMessage()]), [], 'setup/modules_json.log');
            $this->printing->warning(__('生成 modules.json 时发生错误：%{1}，但将继续执行。', [$e->getMessage()]));
        }
    }
    
    /**
     * 获取锁文件路径
     * @return string
     */
    private function resolveModuleE2eTestPath(string $basePath): ?string
    {
        $candidates = [
            $basePath . DS . 'test' . DS . 'e2e',
            $basePath . DS . 'Test' . DS . 'e2e',
            $basePath . DS . 'test' . DS . 'E2E',
            $basePath . DS . 'Test' . DS . 'E2E',
        ];

        foreach ($candidates as $candidate) {
            if (is_dir($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function getLockFile(): string
    {
        $lockDir = VAR_DIR . 'process';
        if (!is_dir($lockDir)) {
            mkdir($lockDir, 0755, true);
        }
        return $lockDir . DS . 'setup_upgrade.lock';
    }
    
    /**
     * 尝试获取文件锁
     * @param string $lockFile 锁文件路径
     * @return resource|null 返回文件句柄，如果获取失败返回null
     */
    private function acquireLock(string $lockFile)
    {
        # 打开锁文件（如果不存在则创建）
        $handle = @fopen($lockFile, 'c+');
        if ($handle === false) {
            return null;
        }
        
        # 尝试获取排他锁（非阻塞模式）
        # LOCK_EX | LOCK_NB: 排他锁 + 非阻塞
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            # 写入当前进程ID和时间戳
            ftruncate($handle, 0);
            fwrite($handle, json_encode([
                'pid' => getmypid(),
                'time' => date('Y-m-d H:i:s'),
                'command' => 'setup:upgrade'
            ], JSON_UNESCAPED_UNICODE));
            fflush($handle);
            return $handle;
        }
        
        # 获取锁失败，关闭文件句柄
        fclose($handle);
        return null;
    }
    
    /**
     * 读取锁文件信息
     * @param string $lockFile 锁文件路径
     * @return array|null
     */
    private function readLockInfo(string $lockFile): ?array
    {
        if (!file_exists($lockFile)) {
            return null;
        }
        
        $content = @file_get_contents($lockFile);
        if ($content === false || empty(trim($content))) {
            return null;
        }
        
        $info = @json_decode($content, true);
        return is_array($info) ? $info : null;
    }
    
    /**
     * 检查进程是否还在运行
     * @param int $pid 进程ID
     * @return bool
     */
    private function isProcessRunning(int $pid): bool
    {
        if (IS_WIN) {
            # Windows 系统：使用 tasklist 命令检查进程
            $output = [];
            $returnVar = 0;
            exec("tasklist /FI \"PID eq $pid\" 2>NUL", $output, $returnVar);
            if ($returnVar === 0 && !empty($output)) {
                # 检查输出中是否包含进程ID
                foreach ($output as $line) {
                    if (strpos($line, (string)$pid) !== false) {
                        return true;
                    }
                }
            }
            return false;
        } else {
            # Linux/Unix 系统：使用 kill -0 检查进程
            return posix_kill($pid, 0);
        }
    }
    
    /**
     * 释放文件锁
     * @param resource|null $handle 文件句柄
     * @param string $lockFile 锁文件路径
     */

    /**
     * SchemaDiff 之后、ModuleSetup 之前执行文件迁移，避免 Install 依赖未跑的迁移 DDL。
     *
     * @param array $args
     * @param array $argsModule
     */
    private function releaseLock($handle, string $lockFile): void
    {
        $held = $handle !== null && is_resource($handle);
        if ($held) {
            flock($handle, LOCK_UN);
            fclose($handle);
            if (file_exists($lockFile)) {
                @unlink($lockFile);
            }
        }
        # 未持有句柄时不 unlink，避免抢锁失败方删除赢家锁文件
    }

    /**
     * 获取标识符文件路径
     * 
     * @return string
     */
    private function getRecollectFlagFile(): string
    {
        $processDir = VAR_DIR . 'process';
        if (!is_dir($processDir)) {
            mkdir($processDir, 0755, true);
        }
        return $processDir . DS . 'setup_upgrade_recollect.flag';
    }
    
    /**
     * 创建标识符文件，标记需要再次收集
     * 在升级开始时创建，升级过程中如果有新模块安装，会保持这个标识符
     * 
     * @return void
     */
    private function createRecollectFlag(): void
    {
        if (empty($this->recollectFlagFile)) {
            $this->recollectFlagFile = $this->getRecollectFlagFile();
        }
        
        // 记录升级开始时的模块列表
        $modulesBefore = $this->getModuleList();
        $flagData = [
            'created_at' => date('Y-m-d H:i:s'),
            'modules_before' => $modulesBefore,
            'need_recollect' => true
        ];
        
        file_put_contents($this->recollectFlagFile, json_encode($flagData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
    
    /**
     * 检查是否需要再次收集，如果需要则执行收集
     * 
     * @return void
     */
    private function checkAndRecollectIfNeeded(): void
    {
        if (empty($this->recollectFlagFile)) {
            $this->recollectFlagFile = $this->getRecollectFlagFile();
        }
        
        // 检查标识符文件是否存在
        if (!file_exists($this->recollectFlagFile)) {
            return;
        }
        
        // 读取标识符文件
        $flagContent = @file_get_contents($this->recollectFlagFile);
        if ($flagContent === false) {
            return;
        }
        
        $flagData = @json_decode($flagContent, true);
        if (!is_array($flagData) || !isset($flagData['need_recollect']) || !$flagData['need_recollect']) {
            // 不需要再次收集，删除标识符文件
            @unlink($this->recollectFlagFile);
            return;
        }
        
        // 获取升级后的模块列表
        $modulesAfter = $this->getModuleList();
        $modulesBefore = $flagData['modules_before'] ?? [];
        
        // 比较模块列表，检查是否有新模块
        $newModules = array_diff($modulesAfter, $modulesBefore);
        
        if (!empty($newModules)) {
            $this->printing->note(__('检测到新安装的模块：%{1}，正在重新收集注册表信息...', [implode(', ', $newModules)]));
            $this->recollectRegistryAfterModuleChange();
            $this->printing->success(__('✓ 信息收集完成。'));
        } else {
            // 没有新模块，但标识符文件存在，说明可能是从上次异常恢复
            // 这种情况下，我们仍然需要删除标识符文件，因为升级已经完成
            $this->printing->note(__('未检测到新安装的模块，跳过信息收集。'));
        }
        
        // 收集完成（无论是否有新模块），删除标识符文件
        @unlink($this->recollectFlagFile);
    }
    
    /**
     * 获取当前模块列表
     * 
     * @return array 模块名数组
     */
    private function getModuleList(): array
    {
        try {
            $env = Env::getInstance();
            $modules = $env->getModuleList();
            return array_keys($modules);
        } catch (\Exception $e) {
            // 如果获取模块列表失败，返回空数组
            return [];
        }
    }
    
    /**
     * @inheritDoc
     */
    public function tip(): string
    {
        return '框架代码刷新。';
    }
    
    /**
     * 执行热更新模式
     * 
     * 向运行中的 WLS Worker 发送 SIGUSR1 信号，触发热重载
     */
    private function executeHotReload(): void
    {
        $this->printing->note(__('正在执行热更新...'));
        $broadcaster = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(RuntimeControlBroadcasterInterface::class);
        if (!$broadcaster instanceof RuntimeControlBroadcasterInterface) {
            throw new Exception((string)__('热更新失败：未找到可用的运行时广播实现（WLS 未启用？）。'));
        }
        $result = $broadcaster->reloadAsync(null, 'code');
        if (empty($result['success'])) {
            throw new Exception((string)__('热更新失败：%{1}', [(string)($result['message'] ?? 'no running instance')]));
        }
        $this->printing->success(__('热更新信号已发送：%{1}', [(string)($result['message'] ?? 'ok')]));
    }
    
    public function help(): array|string
    {
        // 基于tip的默认help实现
        $stageCodes = implode(', ', self::STAGE_CODES_ORDERED);
        return \Weline\Framework\Console\CommandHelper::formatHelp(
            'setup:upgrade',
            __(
                '升级模块系统（数据库模型、路由等）。全量默认按源指纹跳过未变更工作：'
                . 'Schema/路由/菜单/404·维护静态页/收尾编译；'
                . '路由跳扫须 seedBatchFromDisk 或全员跳过（禁止空 batch）；'
                . 'ACL orphan 须 touched_modules=重扫模块。冷跑无指纹接近全量；可用 --force-optimize 强制收尾。'
            ),
            [
                '--model' => '升级声明式数据库模型（执行 SchemaDiff；与全量相同的 schema 前置）',
                '--route' => '仅升级路由（新增/变更 Controller 且不需要 Schema 时；部署与系统更新默认不要加此参数）',
                '-m, --module=<模块名>' => '升级指定模块（例如：Vendor_Module）',
                '--stage=<code>[,code...]' => __('优先运行指定阶段；framework_db_bootstrap/eav_schema/schema_diff 在全量路径仍必执行。阶段 code：%{1}。幽灵阶段 module_manager_bootstrap 已移除。', [$stageCodes]),
                '--hot' => __('热更新模式，仅通知 WLS 服务器重载（不执行 Schema/路由操作）。适用：只改了 Controller/Template/CSS/JS'),
                '-s, --skip-env-check' => '跳过环境依赖检测（不强制菜单）',
                '-f, --force' => '强制升级：跳过环境依赖检测（菜单收集仍按源指纹增量；强制全量重解析请用 --force-menu）',
                '--skip-reflection-compile, --skip-reflect' => __('跳过反射元数据与编译型工厂生成（可事后执行 reflection:compile）'),
                '--skip-framework-compile' => __('跳过 framework:compile（modules provides / container 等运行时索引；可事后执行 framework:compile）'),
                '--background-optimize' => __('显式在后台执行优化；主命令不会等待类映射与反射编译完成'),
                '--skip-background-optimize' => __('兼容选项：保持同步执行优化（现在已是默认行为）'),
                '--sync' => __('兼容选项：保持同步执行优化（现在已是默认行为）'),
                '--resume=<operation_id>' => __('从 var/setup/runs/<id> 读取上次进度，只跳过已完成的幂等阶段（classmap/psr4/extends/framework/reflection/registry/file）；schema/迁移仍重跑。'),
                '--dev-rerun-install' => __('DEV 下显式重跑全模块 Install.php（默认关闭）'),
                '--force-schema-rebind' => __('DEV only：同版本 Schema checkpoint 冲突时 supersede 旧记录并重绑；与 -f/--force（跳过环境检测）无关'),
                '--force-optimize' => __('强制重跑 classmap / reflection / framework:compile（忽略 optimize stamp）'),
                '--force-menu' => __('强制全量重解析 menu.xml 并写入 ACL 菜单（清除 menu:* 指纹；不跳过环境检测）'),
                '--skip-classmap' => __('跳过 composer dump-autoload 与类映射缓存生成。适用：未变更 Composer 依赖/自动加载配置的快速更新'),
                '--skip-composer-dump' => __('仅跳过 composer dump-autoload。适用：Composer 子进程不可用但需要执行 setup 阶段'),
                '--keep-maintenance' => __('保留维护模式：收尾不关闭 system.maintenance（供外层 deploy:release 窗拥有生命周期）'),
                '--keep-logs' => __('收尾跳过 var 无主历史日志清理（默认清理：var/process/*.log 超 24h、var/log/{other,deploy,queue,cron,wls} 超 14 天、debug/tmp 超 3 天；不动当前活动日志）'),
                '--from-core-update' => __('标记本次升级由后台核心更新触发（报告 source=core_update）。'),
                '--force-i18n-collect' => __('强制在 upgrade_after 跑全量短语 collect（默认跳过，避免 locale 稀表前扇出拖死升级；平时用 i18n:collect）'),
                '--skip-extends-rebuild' => __('跳过扩展注册表重建（generated/extends.php）；需要时执行 extends:rebuild'),
                '--yes, -y' => __('未安装时免交互：有 db 配置按现有配置安装，否则走开发环境快速安装'),
                '-h, --help' => '显示帮助信息',
            ],
            [],
            [
                '升级所有模块（默认；部署/系统更新用此命令，已含路由同步）' => 'php bin/w setup:upgrade',
                __('升级并强制全量语言包收集') => 'php bin/w setup:upgrade --force-i18n-collect',
                __('部署窗内升级（不关维护）') => 'php bin/w setup:upgrade --keep-maintenance',
                '升级数据库模型（含 SchemaDiff）' => 'php bin/w setup:upgrade --model',
                '仅升级路由（仅新增 Controller、无需 Schema 时）' => 'php bin/w setup:upgrade --route',
                __('以 schema_diff 为优先阶段（测试声明式表；schema 三阶段仍必执行）') => 'php bin/w setup:upgrade --stage=schema_diff',
                __('以 framework_db_bootstrap 为优先阶段（schema 三阶段仍必执行）') => 'php bin/w setup:upgrade --stage=framework_db_bootstrap',
                '升级指定模块（位置参数）' => 'php bin/w setup:upgrade Vendor_Module',
                '升级指定模块（长选项）' => 'php bin/w setup:upgrade --module Vendor_Module',
                '升级指定模块（短选项）' => 'php bin/w setup:upgrade -m Vendor_Module',
                '升级指定模块（SchemaDiff 仍全量）' => 'php bin/w setup:upgrade --model -m Vendor_Module',
                '热更新 WLS 服务器（最快，< 1s）' => 'php bin/w setup:upgrade --hot',
                __('跳过 classmap 生成（未新增/删除文件时）') => 'php bin/w setup:upgrade --skip-classmap',
                __('跳过 composer dump-autoload') => 'php bin/w setup:upgrade --skip-composer-dump',
                __('跳过反射编译（加快 s:up）') => 'php bin/w setup:upgrade --skip-reflection-compile',
                __('跳过框架运行时编译') => 'php bin/w setup:upgrade --skip-framework-compile',
                __('强制重跑收尾优化') => 'php bin/w setup:upgrade --force-optimize',
                __('强制重收集菜单') => 'php bin/w setup:upgrade --force-menu',
                __('强制升级并重收集菜单') => 'php bin/w setup:upgrade -f',
                __('显式在后台执行优化') => 'php bin/w setup:upgrade --background-optimize',
                __('兼容旧脚本的同步参数') => 'php bin/w setup:upgrade --sync',
                __('DEV 同版本 Schema 重绑') => 'php bin/w setup:upgrade --force-schema-rebind',
            ],
            'php bin/w setup:upgrade [--model|--route|--stage=<code>|--hot|--force-optimize|--force-menu|--background-optimize|--sync|--force-schema-rebind|--keep-maintenance] [-m|--module=<模块名>]'
        );
    }

    /**
     * @inheritDoc
     */
    public function aliases(): array
    {
        return ['s:up'];
    }

    /**
     * 检查系统是否已安装
     * @return bool
     */
    private function checkSystemInstalled(): bool
    {
        // 检查 install.lock 文件是否存在
        if (!file_exists(BP . 'setup/install.lock')) {
            return false;
        }
        
        // 检查 env.php 文件是否存在
        $env_file = APP_PATH . 'etc/env.php';
        if (!file_exists($env_file)) {
            return false;
        }
        
        // 检查 env.php 文件是否为空
        $env_content = file_get_contents($env_file);
        if (empty(trim($env_content))) {
            return false;
        }
        
        return true;
    }

    /**
     * 处理系统未安装的情况
     * @param array $args 命令参数，含 -y/--yes 时不提示直接安装
     */
    private function handleSystemNotInstalled(array $args = []): int
    {
        $skipConfirm = isset($args['y']) || isset($args['yes']);

        // 若 env.php 中已配置数据库且可连接，直接安装不提示
        if ($this->envHasWorkingDb()) {
            $this->printing->note(__('env.php 中数据库配置有效，直接执行安装...'));
            $this->executeInstallWithExistingDb();
            return 0;
        }

        // -y/--yes 时不做交互检测：有 db 配置则用现有配置直接安装，否则走开发环境快速安装
        if ($skipConfirm) {
            if ($this->envHasDbConfig()) {
                $this->printing->note(__('检测到系统尚未安装（-y 模式），按 env.php 中 db 配置直接安装...'));
                $this->executeInstallWithExistingDb();
            } else {
                $this->printing->note(__('检测到系统尚未安装（-y 模式），直接执行开发环境快速安装...'));
                $this->executeDevelopmentInstall();
            }
            return 0;
        }

        $this->printing->warning(__('检测到系统尚未安装！'), __('警告'));
        
        // 检查是否在交互式环境中
        $isInteractive = $this->isInteractive();
        
        if (!$isInteractive) {
            // 非交互式环境，自动使用默认 PostgreSQL 开发连接
            $this->printing->note(__('检测到非交互式环境，自动使用默认 PostgreSQL 开发连接安装...'));
            $this->printing->warning(__('SQLite 仅允许通过显式沙盒或隔离开发配置启用，不作为默认安装数据库。'));
            $this->printing->note(__('开始使用 PostgreSQL 默认开发连接安装...'));
            $this->executeDevelopmentInstall();
            return 0;
        }
        
        // 交互式环境，显示选项
        $this->printing->note(__('请选择安装方式：'));
        $this->printing->note(__('1. 使用命令行安装（推荐生产环境）'));
        $this->printing->note(__('2. 使用默认开发环境快速安装（仅建议开发者使用，生产环境慎用）'));
        $this->printing->setup(__('请输入选项 (1/2)：'));
        
        // 获取用户输入
        $system = ObjectManager::getInstance(\Weline\Framework\App\System::class);
        $input = trim($system->input() ?? '');
        
        if ($input === '1') {
            // 显示 system:install 命令的帮助信息
            $this->showSystemInstallHelp();
            return 1;
        } elseif ($input === '2' || empty($input)) {
            // 如果输入为空，默认选择选项2
            if (empty($input)) {
                $this->printing->note(__('未输入选项，使用默认开发环境快速安装模式...'));
            } else {
                $this->printing->warning(__('您选择了开发环境快速安装模式。'));
            }
            // 确认是否继续使用开发环境安装
            $this->printing->warning(__('此模式将使用默认 PostgreSQL 开发连接；生产环境必须提供独立凭据。'));
            $this->printing->warning(__('SQLite 仅允许通过显式沙盒或隔离开发配置启用。'));
            $this->printing->setup(__('是否继续？(y/n)：'));
            
            $confirm = strtolower(trim($system->input() ?? ''));
            if ($confirm === 'y' || $confirm === 'yes' || empty($confirm)) {
                // 如果确认输入为空，默认继续
                if (empty($confirm)) {
                    $this->printing->note(__('未输入确认，默认继续安装...'));
                }
                $this->printing->note(__('开始使用开发环境快速安装...'));
                // 继续执行原来的安装逻辑
                $this->executeDevelopmentInstall();
            } else {
                $this->printing->note(__('安装已取消。'));
                return 1;
            }
        } else {
            $this->printing->error(__('无效的选项！请重新运行命令。'));
            return 1;
        }

        return 0;
    }
    
    /**
     * 检查是否在交互式环境中
     * @return bool
     */
    private function isInteractive(): bool
    {
        // 检查 STDIN 是否是终端（TTY）
        if (function_exists('stream_isatty') && defined('STDIN')) {
            return stream_isatty(STDIN);
        }
        
        // 备用检查：尝试读取 STDIN 是否可用
        if (defined('STDIN') && is_resource(STDIN)) {
            // 检查 STDIN 是否可读
            $read = [STDIN];
            $write = [];
            $except = [];
            $result = @stream_select($read, $write, $except, 0);
            return $result !== false;
        }
        
        // 如果无法确定，假设是非交互式环境
        return false;
    }

    /**
     * 显示 system:install 命令的帮助信息
     */
    private function showSystemInstallHelp(): void
    {
        $this->printing->note(__(''));
        $this->printing->note(__('═══════════════════════════════════════════════════════════════'));
        $this->printing->setup(__('正在显示 system:install 命令帮助信息...'));
        $this->printing->note(__('═══════════════════════════════════════════════════════════════'));
        $this->printing->note(__(''));
        
        // 直接调用 system:install 命令的帮助方法
        try {
            $installCommand = ObjectManager::getInstance(\Weline\Framework\System\Console\System\Install::class);
            if (method_exists($installCommand, 'help')) {
                // 直接输出帮助信息，颜色代码会被保留
                $helpContent = $installCommand->help();
                // 直接打印到标准输出，保留 ANSI 颜色代码
                fwrite(STDOUT, $helpContent);
                fwrite(STDOUT, "\n");
            } else {
                $this->printing->error(__('无法加载 system:install 命令帮助信息'));
            }
        } catch (\Exception $e) {
            $this->printing->error(__('加载帮助信息失败：') . $e->getMessage());
        }
        
    }

    /**
     * 执行开发环境快速安装
     */
    private function executeDevelopmentInstall(): void
    {
        # 主运行时始终使用默认 PostgreSQL；SQLite 只保留在显式 sandbox_db
        $db = Env::get('db') ?? Env::default_CONFIG['db'];
        if (empty($db['master']) || strtolower((string)($db['master']['type'] ?? '')) !== 'pgsql') {
            $db = Env::default_CONFIG['db'];
        }
        $db['default'] = 'pgsql';
        $db['master']['type'] = 'pgsql';
        $db['slaves'] = [];

        Env::set('db', $db);
        
        // 检查并初始化 area_routes 配置
        $areaRoutes = Env::getAreaRoutes();
        if (empty($areaRoutes) || empty($areaRoutes['backend']['prefix'] ?? '')) {
            // 初始化 area_routes 配置
            $newAreaRoutes = [
                'backend' => [
                    'prefix' => $areaRoutes['backend']['prefix'] ?? Text::random_string(32),
                    'description' => '后台管理',
                ],
                'rest_frontend' => [
                    'prefix' => $areaRoutes['rest_frontend']['prefix'] ?? 'api',
                    'description' => '前端 REST API',
                ],
                'rest_backend' => [
                    'prefix' => $areaRoutes['rest_backend']['prefix'] ?? Text::random_string(32),
                    'description' => '后台 REST API',
                ],
            ];
            Env::set('router.area_routes', $newAreaRoutes);
        }
        
        // 执行模块升级流程（原 module:upgrade 的功能）
        $this->executeModuleUpgrade([], []);
        
        # 触发系统升级后事件
        /**@var EventsManager $eventsManager */
        $eventsManager = ObjectManager::getInstance(EventsManager::class);
        RegistryProgress::run(function () use ($eventsManager): void {
            RegistryProgress::section('setup:upgrade after observers');
            RegistryProgress::log('upgrade_after dispatch started');
            $upgradeAfterPayload = [
                'operation_id' => $this->setupOperationId,
                'migrations_already_run' => true,
            ];
            $eventsManager->dispatch('Weline_Framework_Setup::upgrade_after', $upgradeAfterPayload);
            RegistryProgress::log('upgrade_after dispatch finished');
        });
        
        $backendPrefix = Env::getAreaRoutePrefix('backend');
        $restBackendPrefix = Env::getAreaRoutePrefix('rest_backend');
        
        $this->printing->success(__('系统识别到您初次安装！已为您初始化安装参数。'), __('安装'));
        $this->printing->success(__('您的后台入口地址密钥：%{1} ', $backendPrefix), __('安装'));
        $this->printing->success(__('您的 REST 后台入口地址密钥：%{1}', $restBackendPrefix), __('安装'));
        $this->printing->success(__('使用server:start命令指定的地址访问网站，默认使用http://127.0.0.1:9981，例如:'), __('安装'));
        $this->printing->note(__('访问后台：%{1}/admin/login', 'http://127.0.0.1:9981/' . $backendPrefix), __('安装'));
        $this->printing->note(__('访问后台 REST API：%{1}', 'http://127.0.0.1:9981/' . $restBackendPrefix), __('安装'));
        $this->printing->warning(__('默认使用 PostgreSQL 作为开发与生产数据库；SQLite 仅用于显式沙盒或隔离开发。配置位置：%{1}env.php 的 db 键。', APP_ETC_PATH), __('安装'));
        $this->printing->setup(__('由于您属于第一次安装，您可以使用命令行：php bin/w setup:upgrade , 然后使用：php bin/w server:start 快速开启本地开发服务器。'), __('安装'));
        
        # 设置环境用户
        Env::set('user', Env::user());
        
        # 设置安装文件
        file_put_contents(BP . 'setup/install.lock', date('Y-m-d H:i:s'));
    }

    /**
     * 检查 env.php 中是否有 pgsql/mysql 的 db 配置（不检测连接，供 -y 时用）
     */
    private function envHasDbConfig(): bool
    {
        $envFile = defined('APP_ETC_PATH') ? (APP_ETC_PATH . 'env.php') : (BP . 'app' . DIRECTORY_SEPARATOR . 'etc' . DIRECTORY_SEPARATOR . 'env.php');
        if (!is_file($envFile)) {
            return false;
        }
        $config = @include $envFile;
        if (!is_array($config) || empty($config['db']['master'])) {
            return false;
        }
        $m = $config['db']['master'];
        $type = strtolower((string)($m['type'] ?? ''));
        if ($type === 'sqlite') {
            // 桌面 APP 等嵌入式场景允许 sqlite 主库（显式配置 path 即视为有效）
            $path = trim((string)($m['path'] ?? $m['database'] ?? ''));
            return $path !== '';
        }
        $dbname = trim((string)($m['database'] ?? ''));
        $user = trim((string)($m['username'] ?? ''));
        return ($type === 'pgsql' || $type === 'mysql') && $dbname !== '' && $user !== '';
    }

    /**
     * 检查 env.php 中是否已配置数据库且能连接（能连上则直接安装不提示）
     */
    private function envHasWorkingDb(): bool
    {
        if (!$this->envHasDbConfig()) {
            return false;
        }
        $envFile = defined('APP_ETC_PATH') ? (APP_ETC_PATH . 'env.php') : (BP . 'app' . DIRECTORY_SEPARATOR . 'etc' . DIRECTORY_SEPARATOR . 'env.php');
        $config = @include $envFile;
        if (!is_array($config) || empty($config['db']['master'])) {
            return false;
        }
        $m = $config['db']['master'];
        $type = strtolower((string)($m['type'] ?? ''));
        if ($type === 'sqlite') {
            $path = trim((string)($m['path'] ?? $m['database'] ?? ''));
            if ($path === '' || $path === ':memory:') {
                return true;
            }
            $dir = dirname($path);
            if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                return is_writable(dirname($dir)) || is_writable(BP ?? $dir);
            }
            if (is_file($path)) {
                return is_writable($path) || is_writable(dirname($path));
            }
            return is_writable($dir !== '' && $dir !== '.' ? $dir : (BP ?? '.'));
        }
        $host = $m['hostname'] ?? $m['host'] ?? '127.0.0.1';
        $port = $m['hostport'] ?? $m['port'] ?? ('pgsql' === $type ? '5432' : '3306');
        $dbname = trim((string)($m['database'] ?? ''));
        $user = trim((string)($m['username'] ?? ''));
        $pass = $m['password'] ?? '';
        if ($dbname === '' || $user === '') {
            return false;
        }
        if ($type !== 'pgsql' && $type !== 'mysql') {
            return false;
        }
        try {
            if ($type === 'pgsql') {
                $dsn = "pgsql:host=" . $host . ";port=" . $port . ";dbname=" . $dbname;
                new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            } else {
                $dsn = "mysql:host=" . $host . ";port=" . $port . ";dbname=" . $dbname . ";charset=utf8mb4";
                new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 使用 env.php 中已有数据库配置直接完成安装（不覆盖 db、不提示）
     */
    private function executeInstallWithExistingDb(): void
    {
        // 检查并初始化 area_routes 配置
        $areaRoutes = Env::getAreaRoutes();
        if (empty($areaRoutes) || empty($areaRoutes['backend']['prefix'] ?? '')) {
            $newAreaRoutes = [
                'backend' => [
                    'prefix' => $areaRoutes['backend']['prefix'] ?? Text::random_string(32),
                    'description' => '后台管理',
                ],
                'rest_frontend' => [
                    'prefix' => $areaRoutes['rest_frontend']['prefix'] ?? 'api',
                    'description' => '前端 REST API',
                ],
                'rest_backend' => [
                    'prefix' => $areaRoutes['rest_backend']['prefix'] ?? Text::random_string(32),
                    'description' => '后台 REST API',
                ],
            ];
            Env::set('router.area_routes', $newAreaRoutes);
        }

        $this->executeModuleUpgrade([], []);

        /** @var EventsManager $eventsManager */
        $eventsManager = ObjectManager::getInstance(EventsManager::class);
        RegistryProgress::run(function () use ($eventsManager): void {
            RegistryProgress::section('setup:upgrade after observers');
            RegistryProgress::log('upgrade_after dispatch started');
            $upgradeAfterPayload = [
                'operation_id' => $this->setupOperationId,
                'migrations_already_run' => true,
            ];
            $eventsManager->dispatch('Weline_Framework_Setup::upgrade_after', $upgradeAfterPayload);
            RegistryProgress::log('upgrade_after dispatch finished');
        });

        $backendPrefix = Env::getAreaRoutePrefix('backend');
        $restBackendPrefix = Env::getAreaRoutePrefix('rest_backend');

        $this->printing->success(__('系统已按 env.php 中数据库配置完成安装。'), __('安装'));
        $this->printing->success(__('您的后台入口地址密钥：%{1} ', $backendPrefix), __('安装'));
        $this->printing->success(__('您的 REST 后台入口地址密钥：%{1}', $restBackendPrefix), __('安装'));
        $this->printing->note(__('访问后台：%{1}/admin/login', 'http://127.0.0.1:9981/' . $backendPrefix), __('安装'));

        Env::set('user', Env::user());
        file_put_contents(BP . 'setup/install.lock', date('Y-m-d H:i:s'));
    }
}
