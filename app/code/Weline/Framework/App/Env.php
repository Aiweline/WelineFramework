<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\App;

use Weline\Framework\App\Env\AreaRoutes;
use Weline\Framework\App\Env\CacheStatus;
use Weline\Framework\App\Env\Commands;
use Weline\Framework\App\Env\ConfigStore;
use Weline\Framework\App\Env\DbConfig;
use Weline\Framework\App\Env\FileWriter;
use Weline\Framework\App\Env\LogWriter;
use Weline\Framework\App\Env\MaintenanceGate;
use Weline\Framework\App\Env\ModuleRegistry;
use Weline\Framework\App\Env\Paths;
use Weline\Framework\App\Env\ProcessIdentity;

use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\PrintInterface;

class Env extends DataObject
{
    public const vendor_path = BP . 'vendor' . DS;

    public const framework_name = 'Weline';
    public const framework_path = self::vendor_path . 'weline' . DS . 'framework' . DS;
    public const framework_code_path = APP_CODE_PATH . 'Weline' . DS . 'Framework' . DS;

    public const path_framework_generated = BP . 'generated' . DS;
    public const path_bin = BP . 'bin' . DS;

    public const path_framework_generated_code = self::path_framework_generated . 'code' . DS;

    # 框架模板文件位置
    public const path_framework_generated_complicate = self::path_framework_generated . 'complicate' . DS;

    // -----------------路径--------------------
    /**
     * 环境配置文件路径。
     *
     * 默认 app/etc/env.php。FPC 协助预热需要「用 bootstrap 再启动一个独立环境」
     * （连线上只读库、Host=线上域名），由子进程在启动前通过 useEnvFile() 指向
     * 另一份配置；主进程从不调用，行为与常量时代完全一致。
     * 写入方（system:install / 部署配置回写）应先读 envFile()，主进程下它就是默认路径。
     */
    public const path_ENV_FILE = APP_ETC_PATH . 'env.php';

    /** 日志写入协作对象（无状态；var 目录经回调传入）。 */
    private static ?LogWriter $logWriter = null;

    /** 配置存储协作对象（进程级单例：bootstrap 早期 useEnvFile 必须先于 Env 实例可用）。 */
    private static ?ConfigStore $configStore = null;

    private static function configStore(): ConfigStore
    {
        return self::$configStore ??= new ConfigStore(self::path_ENV_FILE, self::default_CONFIG);
    }

    /** 当前进程实际使用的 env 文件路径。 */
    public static function envFile(): string
    {
        return self::configStore()->envFile();
    }

    /** 让本进程改用另一份 env 配置（仅限子进程启动早期调用）。 */
    public static function useEnvFile(string $path): void
    {
        self::configStore()->useEnvFile($path);
    }

    /** 清除覆盖，回到默认 app/etc/env.php。 */
    public static function resetEnvFile(): void
    {
        self::configStore()->resetEnvFile();
    }

    /**
     * 当前 env 档案的状态命名空间：默认 env.php 为空串；改用其它 env 文件时由该文件路径派生。
     *
     * 同一份代码树上不同 env 档案连的是不同数据库，库内自增 ID（主题、站点等）互不对应，
     * 以这些 ID 做键的本地运行态（指针、脏标记、退避、在飞锁）必须按档案隔离。
     */
    public static function stateScope(): string
    {
        return self::stateScopeForFile(self::envFile());
    }

    /** 指定 env 文件对应的状态命名空间（默认 env.php 为空串）。 */
    public static function stateScopeForFile(string $file): string
    {
        if ($file === self::path_ENV_FILE) {
            return '';
        }
        $real = \realpath($file) ?: $file;
        $base = \preg_replace('/\.env\.php$|\.php$/', '', \basename($real)) ?? '';
        $base = \trim((string)\preg_replace('/[^a-z0-9_-]+/', '-', \strtolower($base)), '-');

        return ($base !== '' ? $base . '-' : '') . \substr(\sha1($real), 0, 10);
    }

    /** `var/` 下按 env 档案隔离的路径；默认档案即 `var/{relative}`。 */
    public static function scopedVarPath(string $relative, ?string $scope = null): string
    {
        $relative = \trim(\str_replace('\\', '/', $relative), '/');
        $scope ??= self::stateScope();
        $path = \rtrim((string)BP, '/\\') . '/var/' . ($scope === '' ? '' : 'env-scope/' . $scope . '/') . $relative;

        return \str_replace('/', \DIRECTORY_SEPARATOR, $path);
    }

    public const path_SYSTEM_META_DATA = self::path_framework_generated . 'configs.php'; //FIXME 元数据等待开发

    public const path_MODULES_FILE = APP_ETC_PATH . 'modules.php';

    /** 框架模块名，用于保证其始终最先注册、最先执行（Model/建表等） */
    public const MODULE_FRAMEWORK = 'Weline_Framework';

    public const path_MODULE_DEPENDENCIES_FILE = APP_ETC_PATH . 'module_dependencies.php';

    public const path_COMMANDS_FILE = self::path_framework_generated . 'commands.php';

    // 注册register路径

    public const path_VENDOR_CODE = self::vendor_path;

    public const path_CODE_DESIGN = BP . 'app' . DS . 'design' . DS;

    public const path_LANGUAGE_PACK = BP . 'app' . DS . 'i18n' . DS;

    public const register_FILE_PATHS = [
        'app_code' => APP_CODE_PATH,
        'vendor_code' => self::path_VENDOR_CODE,
        'theme_design' => self::path_CODE_DESIGN,
        'language_pack' => self::path_LANGUAGE_PACK,
    ];

    # 助手函数文件位置
    public const path_FUNCTIONS_FILE = self::path_framework_generated . 'functions.php';
    // 路由
    public const path_ROUTERS_DIR = self::path_framework_generated . 'routers' . DS;

    public const path_BACKEND_REST_API_ROUTER_FILE = self::path_ROUTERS_DIR . 'backend_rest_api.php';

    public const path_BACKEND_PC_ROUTER_FILE = self::path_ROUTERS_DIR . 'backend_pc.php';

    public const path_FRONTEND_REST_API_ROUTER_FILE = self::path_ROUTERS_DIR . 'frontend_rest_api.php';

    public const path_FRONTEND_PC_ROUTER_FILE = self::path_ROUTERS_DIR . 'frontend_pc.php';

    public const router_files_PATH = [
        self::path_BACKEND_REST_API_ROUTER_FILE,
        self::path_FRONTEND_REST_API_ROUTER_FILE,
        self::path_BACKEND_PC_ROUTER_FILE,
        self::path_FRONTEND_PC_ROUTER_FILE,
    ];

    // 生成文件的目录
    public const GENERATED_DIR = BP . 'generated';

    // 编译生成文件目录
    public const path_COMPLICATE_GENERATED_DIR = self::GENERATED_DIR . DS . 'complicate' . DS;

    // 翻译词典 目录
    public const path_TRANSLATE_FILES_PATH = self::GENERATED_DIR . DS . 'language' . DS;

    public const default_LANGUAGE_CODE = 'zh_Hans_CN';
    public const default_CURRENCY_CODE = 'CNY';
    // BUG-253：union 袋退役——默认袋锚到 shared 区袋（仅存引用点是化石观察者 GetWordsFile 的 meta 路径）。
    public const path_TRANSLATE_DEFAULT_FILE = self::GENERATED_DIR . DS . 'language' . DS . self::default_LANGUAGE_CODE . '.shared.php';

    // 日志
    public const log_path_ERROR = 'error';

    public const log_path_EXCEPTION = 'exception';

    public const log_path_NOTICE = 'notice';

    public const log_path_WARNING = 'warning';

    public const log_path_DEBUG = 'debug';

    // 拓展目录
    public const extend_dir = BP . 'extend' . DS;

    // 卸载备份目录（默认在项目根目录的上级目录的 storage 目录）
    public const path_UNINSTALL_BACKUP_DIR = null; // 将在 getUninstallBackupDir() 中动态获取

    // 主题设计
    public const path_THEME_DESIGN_DIR = BP . 'app' . DS . 'design' . DS;

    /**
     * Relocatable var root (env.php directories.var). Prefer global VAR_DIR after bootstrap.
     */
    public static function varDir(): string
    {
        return Paths::varDir();
    }

    /**
     * Backup tree under relocatable var.
     */
    public static function backupDir(): string
    {
        return Paths::backupDir();
    }

    /**
     * Public upload directory under relocatable PUB.
     */
    public static function uploadDir(): string
    {
        return Paths::uploadDir();
    }

    /**
     * Relocatable media root (env.php directories.media). Prefer global MEDIA_DIR.
     */
    public static function mediaDir(): string
    {
        return Paths::mediaDir();
    }

    /**
     * Relocatable public root. Prefer global PUB after bootstrap.
     */
    private static function pubDir(): string
    {
        return Paths::pubDir();
    }

    // 变量

    /**
     * @var Env
     */
    private static Env $instance;

    public const default_CONFIG = [
        'seo' => true,
        'cli_language' => self::default_LANGUAGE_CODE,
        'system' => [
            'env' => 'local',
            'deploy' => 'dev',
            'maintenance' => false,
            'lang' => 'zh_Hans_CN',
            'currency' => 'CNY',
        ],
        'db' => [
            'default' => 'pgsql',
            'master' => [
                'type' => 'pgsql',
                'hostname' => '127.0.0.1',
                'hostport' => '5432',
                'database' => 'weline',
                'username' => 'weline',
                'password' => 'weline',
                'prefix' => 'w_',
                'charset' => 'utf8',
                'collate' => 'utf8_general_ci',
            ],
            'slaves' => [],
        ],
        'sandbox_db' => [
            'default' => 'sqlite',
            'master' => [
                'type' => 'sqlite',
                'path' => APP_PATH . 'etc/sandbox_db.sqlite'
            ],
            'slaves' => [],
        ],
        'cache' => self::default_CACHE,
        'session' => self::default_SESSION,
        'log' => self::default_LOG,
        'router' => [
            'area_routes' => [],
        ],
        'queue' => [
            'cron' => [
                'max_concurrent' => 4,
                'memory_limit' => '512M',
            ],
            'worker' => [
                'memory_limit' => '512M',
            ],
        ],
        // Cooperative checkpoints are MANDATORY in WLS (user 2026-10-30: always on,
        // switches removed): CPU-heavy template/FPC assembly must yield so ready
        // socket waiters are not starved. No enable flags are exposed.
        'wls' => [
            'performance' => [],
            // FPC admin (CacheManager 全页缓存): auto-pierce key is absent by default —
            // FpcMode treats absent as OFF (opt-in) so FPC stays hittable until enabled.
            'fpc' => [],
        ],
        'security' => [
            'csrf' => [
                'pc_controller_mode' => 'off',
                'rest_mode' => 'off',
            ],
            'request_filter' => [
                'allow_php_unserialize' => false,
            ],
            'headers' => [
                // 与 SecurityHeaderDefaults 对齐：后台可用 CSP；CORS 空=禁止跨域
                // Report-Only 默认空：避免与强制 CSP 重复输出把响应头翻倍
                'csp_report_only' => '',
                'csp' => "connect-src 'self'; default-src 'self'; font-src 'self' data: https:; frame-src 'self'; img-src 'self' blob: data: https:; media-src 'self' blob: https:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; worker-src 'self' blob:",
                // meta=CSP 进 HTML（响应头不再带大策略）；header=传统响应头
                'csp_delivery' => 'meta',
                // 仅 DEV/DEBUG 响应时临时 union；默认空。本机调试源写在 app/etc/env.php
                'csp_developer_tooling' => '',
                'cors_origins' => '',
            ],
            'view' => [
                'assign_params_mode' => 'all',
                'assign_params_prefixes' => [],
            ],
        ],
        'dev' => [
            'php_cs' => false,
            'static_rand_version' => false,
            'event_debug' => false,
            'event_scan' => false,
            'phpunit_server' => null,
            // 为 true 时 layout 包装失败也输出 X-Weline-* 响应头（不限 deploy=dev）
            'theme_layout_wrap_response_headers' => false,
        ],
    ];

    // 日志
    public const default_LOG = [
        'error' => 'var' . DS . 'log' . DS . 'error.log',
        'exception' => 'var' . DS . 'log' . DS . 'exception.log',
        'notice' => 'var' . DS . 'log' . DS . 'notice.log',
        'warning' => 'var' . DS . 'log' . DS . 'warning.log',
        'debug' => 'var' . DS . 'log' . DS . 'debug.log',
        'db' => [
            'enabled' => false,
            'file' => 'db',
        ],
        'dev_sql' => [
            'enabled' => false,
            'file' => 'dev_sql',
        ],
    ];

    // 缓存
    public const default_CACHE = [
        'default' => 'file',
        'drivers' => [
            'file' => [
                'path' => 'var/cache/',
            ],
            'redis' => [
                'tip' => '开发中...',
                'server' => '127.0.0.1',
                'port' => 6379,
                'database' => 1,
            ],
        ],
        'status' => [
            'config' => 1,
            'framework_controller' => 1,
            'database' => 1,
            'database_model' => 1,
            'framework_event' => 1,
            'framework_object' => 1,
            'framework_phrase' => 1,
            'framework_plugin' => 1,
            'router_cache' => 1,
            'framework_view' => 1,
            'frontend_cache' => 1,
        ]
    ];

    // Session
    public const default_SESSION = [
        'default' => 'file',
        'wls_managed' => true,
        'wls_default' => 'wls',
        'lifetime' => 86400,
        'cookie_lifetime' => 604800,
        'drivers' => [
            'file' => [
                'path' => 'var/session/',
            ],
            'mysql' => [
                'tip' => '开发中...',
            ],
            'redis' => [
                'tip' => '开发中...',
            ],
        ],
    ];

    /** 维护模式协作对象（实例级覆盖状态）。 */
    private ?MaintenanceGate $maintenanceGate = null;

    /** 模块元数据协作对象。 */
    private ?ModuleRegistry $moduleRegistry = null;

    /** 数据库配置协作对象（沙盒覆盖状态）。 */
    private ?DbConfig $dbConfig = null;

    /** 区域路由解析器（持有前缀索引），配置重建时失效。 */
    private static ?AreaRoutes $areaRoutes = null;

    private array $dependencies = [];

    /**
     * @DESC         |私有化克隆函数
     *
     * 参数区：
     */
    private function __clone()
    {
    }

    /**
     * Env 私有化 初始函数...
     */
    private function __construct()
    {
        parent::__construct();
        try {
            $this->reload();
        } catch (Exception $e) {
            throw new Exception(__('Env 配置重载失败：%{1}', $e->getMessage()));
        }
    }

    public static function check_user(): void
    {
        (new ProcessIdentity(self::envFile(), self::get('user')))->check();
    }

    /**
     * Privileged process identity: Unix euid 0, or Windows elevated High/System integrity.
     * Installer/CLI drops framework commands to the deploy user instead of aborting.
     */
    public static function isElevatedPrivilegedProcess(): bool
    {
        return ProcessIdentity::isElevated();
    }

    public static function user(): string
    {
        return ProcessIdentity::user();
    }

    static function real_config(string $key, mixed $value = null): string|null
    {
        if (null !== $value) {
            self::set($key, $value);
        }
        return ((array)include self::envFile())[$key] ?? null;
    }

    public function reload(): static
    {
        // 清空依赖本实例的缓存，保证后续 getModuleList/getActiveModules/getDependencies/module_env 读取到最新文件
        $this->moduleRegistry?->clear();

        // 检查环境配置文件是否存在，不存在则原子创建
        if (!is_file(self::envFile())) {
            if (!$this->configStore()->writeConfigFileAtomically([], self::envFile())) {
                throw new Exception(__('无法创建环境配置文件：%{1}', self::envFile()));
            }
        }
        // 合并默认配置与环境配置文件内容
        $envConfig = [];
        $envFile = self::envFile();
        if (is_file($envFile)) {
            $envConfig = include $envFile;
            if (!is_array($envConfig)) {
                $envConfig = [];
            }
        }
        $this->configStore()->setPersistent(array_replace_recursive(self::default_CONFIG, $envConfig));
        $this->configStore()->clearRuntime();
        $this->maintenanceGate?->clearOverride();
        $this->rebuildEffectiveConfig();
        return $this;
    }

    /**
     * @DESC         |获得实例
     *
     * 参数区：
     *
     * @return Env
     */
    public static function getInstance(): self
    {
        if (!isset(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function get(string $name = '', mixed $defaultOrModule = '', string $module = ''): mixed
    {
        // 如果第三个参数存在，说明第二个参数是默认值，第三个是模块名
        if ($module) {
            $result = self::module_env($module, $name);
            return $result ?? $defaultOrModule;
        }
        
        // 判断第二个参数是模块名还是默认值
        // 如果是字符串且首字母大写或包含反斜杠命名空间，认为是模块名
        if (is_string($defaultOrModule) && $defaultOrModule !== '' && (
            ctype_upper($defaultOrModule[0]) || 
            str_contains($defaultOrModule, '\\') ||
            str_contains($defaultOrModule, '/')
        )) {
            // 当作模块名处理
            return self::module_env($defaultOrModule, $name);
        }
        
        // 否则当作默认值处理
        return self::getInstance()->getConfig($name, $defaultOrModule);
    }

    public static function module_env(string $module, string $name = ''): mixed
    {
        return self::getInstance()->moduleRegistry()->moduleEnv($module, $name);
    }

    public static function set(string $name, $value): bool
    {
        return self::getInstance()->setConfig($name, $value);
    }

    /**
     * Universal logging method with support for standard log formats
     * 
     * @param string $filename Log filename (without path, with or without .log extension)
     * @param string $content Log message content
     * @param string $level Log level: INFO, ERROR, WARNING, NOTICE, DEBUG, QUERY, etc.
     * @param bool $compact Use compact single-line format (true) or verbose multi-line format (false)
     * @param bool $append Append to file (true) or overwrite (false)
     * @param int $debug_level Backtrace depth for file info (0 = immediate caller)
     * @return bool Success status
     */
    public static function log(
        string $filename, 
        string $content, 
        string $level = 'INFO',
        bool $compact = true,
        bool $append = true,
        int $debug_level = 0
    ): bool {
        return self::logWriter()->log($filename, $content, $level, $compact, $append, $debug_level);
    }

    private static function logWriter(): LogWriter
    {
        return self::$logWriter ??= new LogWriter(static fn(): string => self::varDir());
    }

    /**
     * SQL query logging with formatted output
     * 
     * @param string $filename Log filename
     * @param string $sql SQL query to log
     * @param bool $compact Use compact format (default: true for standard format)
     * @return bool Success status
     */
    public static function sql_log(string $filename, string $sql, bool $compact = true): bool
    {
        return self::logWriter()->sqlLog($filename, $sql, $compact);
    }

    /**
     * Convenience methods for different log levels (PSR-3 inspired)
     * 
     * 这些方法现在代理到统一的日志系统 (Weline\Framework\Log)
     * 使用 $filename 作为日志通道名
     */
    public static function log_error(string $filename, string $message): bool
    {
        return self::logWriter()->error($filename, $message);
    }

    public static function log_warning(string $filename, string $message): bool
    {
        return self::logWriter()->warning($filename, $message);
    }

    public static function log_info(string $filename, string $message): bool
    {
        return self::logWriter()->info($filename, $message);
    }

    public static function log_debug(string $filename, string $message): bool
    {
        return self::logWriter()->debug($filename, $message);
    }

    public static function log_notice(string $filename, string $message): bool
    {
        return self::logWriter()->notice($filename, $message);
    }

    /**
     * 检查维护模式状态（带缓存优化）
     * 
     * 常驻运行时优先通过编译 Provider 契约查询当前状态；
     * FPM/CLI 下直接使用配置（getConfig 分支）。
     * 性能说明：
     * - 使用进程内缓存，每秒最多只检查一次 IPC 查询
     * - 在 10000 QPS 场景下，从 10000 次/秒降至 1 次/秒的检查
     */
    private function checkMaintenanceMode(): bool
    {
        return $this->maintenanceGate()->isMaintenance();
    }

    private function maintenanceGate(): MaintenanceGate
    {
        return $this->maintenanceGate ??= new MaintenanceGate(
            fn(): array => $this->configStore()->effective(),
            function (): void {
                $this->applyRuntimeConfig(['system' => ['maintenance' => false]]);
            },
        );
    }

    /**
     * 强制刷新维护模式缓存（用于接收到 SIGUSR2 信号时）
     */
    public static function refreshMaintenanceCache(): void
    {
        MaintenanceGate::refresh();
    }

    /**
     * Update maintenance mode for the current process only.
     *
     * This bypasses the WLS maintenance integration event and avoids writing
     * app/etc/env.php, which is important for child-process local state flips.
     */
    public function setRuntimeMaintenanceMode(bool $enabled): void
    {
        // 仅短时间覆盖本进程，避免旧 Worker 在维护关闭后长期返回维护页。
        $this->maintenanceGate()->setOverride($enabled);
        $this->applyRuntimeConfig([
            'system' => ['maintenance' => $enabled],
        ]);
    }
    
    /**
     * @DESC         |获取环境参数
     *
     * 参数区：
     *
     * @param string $name
     * @param        $default
     *
     * @return mixed
     */
    public function getConfig(string $name = '', $default = null): mixed
    {
        // 维护模式特殊处理：在常驻内存模式下使用带缓存的检查（支持跨进程通信）
        if (($name === 'system.maintenance' || $name === 'maintenance') && \Weline\Framework\Runtime\Runtime::isPersistent()) {
            return $this->checkMaintenanceMode();
        }
        
        # 使用.获取数组数据
        if (str_contains($name, '.')) {
            $config = $this->configStore()->effective();
            $name = explode('.', $name);
            foreach ($name as $key) {
                if (isset($config[$key])) {
                    $config = $config[$key];
                } else {
                    return $default;
                }
            }
            return $config;
        }
        $remembered = $this->configStore()->remembered($name);
        if ($remembered !== null) {
            return $remembered;
        }
        if ('' === $name) {
            return $this->configStore()->effective();
        }

        $value = $this->configStore()->effective()[$name] ?? $default;
        // 缓存配置以数据库为准：一次性合并 DB 后缓存，避免重复读取（reload 等场景会多次 getConfig('cache')）
        if ($name === 'cache' && is_array($value)) {
            return CacheStatus::merged($value);
        }
        return $value;
    }

    /**
     * 获取数据，对 cache/status/* 以数据库为准（后台配置覆盖 env）
     */
    public function getData(string $key = '', $index = null): mixed
    {
        if ($key !== '' && str_starts_with($key, 'cache/status/')) {
            $identity = substr($key, strlen('cache/status/'));
            if ($identity !== '') {
                $mergedStatus = CacheStatus::mergedStatus();
                if ($mergedStatus !== null && array_key_exists($identity, $mergedStatus['status'] ?? [])) {
                    $v = (int)$mergedStatus['status'][$identity];
                    return $index !== null ? [$v][$index] ?? null : $v;
                }
                $fromDb = CacheStatus::statusByIdentity($identity);
                if ($fromDb !== null) {
                    return $index !== null ? [$fromDb][$index] ?? null : $fromDb;
                }
            }
        }
        return parent::getData($key, $index);
    }

    /**
     * 当前进程主题配置；缺省时委托 Theme 注册的全局 Default（不再内嵌主题身份）。
     *
     * @return array<string,mixed>
     */
    public function getTheme(): array
    {
        $configured = $this->getConfig('theme', null);
        if (is_array($configured) && $configured !== []) {
            return $configured;
        }
        try {
            $provider = ObjectManager::getInstance(
                \Weline\Framework\Runtime\DefaultThemeConfigProviderInterface::class
            );
            if (!$provider instanceof \Weline\Framework\Runtime\DefaultThemeConfigProviderInterface) {
                return [];
            }
            $registered = $provider->getRegisteredDefault();

            return is_array($registered) ? $registered : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @DESC         |设置环境参数
     *
     * 参数区：
     *
     * @param string $key
     * @param        $value
     *
     * @return bool
     */
    public function setConfig(string $key, $value = null): bool
    {
        // 维护模式特殊处理：常驻运行时通过 Provider 契约通知控制面；FPM/CLI 仅更新配置
        if ($key === 'maintenance' || $key === 'system.maintenance') {
            $enabled = (bool) $value;
            if (\Weline\Framework\Runtime\Runtime::isPersistent()) {
                try {
                    $result = $this->runtimeControlBroadcaster()?->setMaintenanceMode($enabled);
                } catch (\Throwable) {
                    $result = null;
                }
                if (\is_array($result) && !empty($result['success'])) {
                    $this->maintenanceGate()->noteExternalState($enabled);
                    // 已由 IPC 通知 Orchestrator，后续状态以 Orchestrator 为准
                }
            }
        }
        if ($key === 'cache') {
            CacheStatus::reset();
        }

        $lock = $this->configStore()->acquireWriteLock();
        if (!\is_resource($lock)) {
            return false;
        }

        try {
            $diskConfig = $this->configStore()->readPersistentConfigForWrite();
            if ($diskConfig === null) {
                return false;
            }

            $nextConfig = \array_replace_recursive(self::default_CONFIG, $diskConfig);
            $this->configStore()->assignValue($nextConfig, $key, $value);
            if (!$this->configStore()->writeConfigFileAtomically($nextConfig, self::envFile())) {
                return false;
            }

            $this->configStore()->setPersistent($nextConfig);
            $this->rebuildEffectiveConfig();
            return true;
        } finally {
            \flock($lock, \LOCK_UN);
            \fclose($lock);
        }
    }

    /**
     * Replace the complete persistent environment through the same atomic writer.
     *
     * @param array<string, mixed> $config
     */
    public function replacePersistentConfig(array $config): bool
    {
        $lock = $this->configStore()->acquireWriteLock();
        if (!\is_resource($lock)) {
            return false;
        }

        try {
            $nextConfig = \array_replace_recursive(self::default_CONFIG, $config);
            if (!$this->configStore()->writeConfigFileAtomically($nextConfig, self::envFile())) {
                return false;
            }

            $this->configStore()->setPersistent($nextConfig);
            $this->rebuildEffectiveConfig();
            return true;
        } finally {
            \flock($lock, \LOCK_UN);
            \fclose($lock);
        }
    }

    /**
     * Re-read app/etc/env.php into this process without writing.
     * WLS workers need this after another process bumps keys such as theme_static_version.
     */
    public function reloadPersistentConfigFromDisk(): bool
    {
        if (!\is_file(self::envFile())) {
            return false;
        }

        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate(self::envFile(), true);
        }
        \clearstatcache(true, self::envFile());

        $envConfig = $this->configStore()->includeEnvFileFresh(self::envFile());
        if (!\is_array($envConfig)) {
            return false;
        }

        $this->configStore()->setPersistent(\array_replace_recursive(self::default_CONFIG, $envConfig));
        $this->configStore()->clearRemembered();
        CacheStatus::reset();
        $this->rebuildEffectiveConfig();

        return true;
    }

    /**
     * Merge runtime-only config overrides without mutating app/etc/env.php.
     *
     * @param array<string, mixed> $config
     */
    public function applyRuntimeConfig(array $config): void
    {
        if ($config === []) {
            return;
        }

        $this->configStore()->mergeRuntime($config);
        $this->rebuildEffectiveConfig();

        if (isset($config['cache'])) {
            CacheStatus::reset();
        }
    }

    private function rebuildEffectiveConfig(): void
    {
        // 配置是 area_routes 的唯一来源；重建即让区域路由解析器失效。
        self::$areaRoutes = null;
        $this->setData($this->configStore()->rebuild());
    }
    
    /**
     * @DESC         |读取log路径
     *
     * 参数区：
     *
     * @param string $type
     *
     * @return string
     */
    public function getLogPath(string $type): string
    {
        return self::logWriter()->logPath($type, (string)($this->configStore()->effective()['log'][$type] ?? ''));
    }

    /**
     * @DESC         |获取数据库配置
     *
     * 参数区：
     *
     * @return array
     */
    public function getDbConfig(): array
    {
        return $this->dbConfig()->getDbConfig();
    }

    private function dbConfig(): DbConfig
    {
        return $this->dbConfig ??= new DbConfig(
            fn(): array => $this->configStore()->effective(),
            self::default_CONFIG['db'] ?? [],
        );
    }

    /**
     * 强制开启沙盒模式（针对当前请求）
     */
    public function enableSandboxMode(?string $source = null): void
    {
        $this->dbConfig()->enableSandboxMode();
        if ($source) {
            $this->setData('sandbox_source', $source);
        }
    }

    /**
     * 关闭沙盒模式强制（针对当前请求）
     */
    public function disableSandboxMode(): void
    {
        $this->dbConfig()->disableSandboxMode();
        $this->unsetData('sandbox_source');
    }

    /**
     * 判断当前是否处于沙盒模式（包含业务强制）
     */
    public function isSandboxMode(): bool
    {
        return $this->dbConfig()->isSandboxMode();
    }

    /**
     * @DESC         |读取模块列表
     *
     * 参数区：
     *
     * @param bool $reget
     *
     * @return array
     */
    public function getModuleList(bool $reget = false): array
    {
        return $this->moduleRegistry()->modules($reget);
    }

    private function moduleRegistry(): ModuleRegistry
    {
        return $this->moduleRegistry ??= new ModuleRegistry(
            self::path_MODULES_FILE,
            self::path_MODULE_DEPENDENCIES_FILE,
            self::MODULE_FRAMEWORK,
        );
    }

    /**
     * Rebase generated in-project module paths when metadata is consumed on a
     * different operating system or from a different project root.
     *
     * External module paths remain untouched unless the stable module path has
     * a real counterpart below the current BP/app/code directory.
     */
    public static function resolveModuleBasePath(string $basePath, string $modulePath = ''): string
    {
        return ModuleRegistry::resolveBasePath($basePath, $modulePath);
    }

    public function getDependencies(bool $reget = false): array
    {
        return $this->moduleRegistry()->dependencies($reget);
    }

    public function saveDependencies(array $dependencies): bool
    {
        return $this->moduleRegistry()->saveDependencies($dependencies);
    }

    public function getActiveModules(bool $reget = false): array
    {
        return $this->moduleRegistry()->activeModules($reget);
    }

    public function getModuleByName(string $name): array
    {
        return $this->moduleRegistry()->byName($name);
    }

    public function getModuleStatus(string $module)
    {
        return $this->moduleRegistry()->status($module);
    }

    /**
     * @DESC          # 获取模块信息
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/17 9:13
     * 参数区：
     *
     * @param string $module_name
     *
     * @return mixed
     */
    public function getModuleInfo(string $module_name): mixed
    {
        return $this->moduleRegistry()->info($module_name);
    }

    public static function getCommands(): array
    {
        return (new Commands(self::path_COMMANDS_FILE))->all();
    }

    /**
     * @throws Exception
     */
    public static function write(string $filename, string $content): bool
    {
        return (new FileWriter())->write($filename, $content);
    }

    public static function open(string $filename, string $content): bool
    {
        return (new FileWriter())->open($filename, $content);
    }

    // ==================== 配置分组便捷方法 ====================
    
    /**
     * 获取 system 分组配置
     * 
     * @param string $key 配置键（如 'deploy', 'maintenance'）
     * @param mixed $default 默认值
     * @return mixed
     */
    public static function system(string $key = '', mixed $default = null): mixed
    {
        if ($key === '') {
            return self::get('system', []);
        }
        return self::getInstance()->getConfig('system.' . $key, $default);
    }
    
    /**
     * 获取 router 分组配置
     * 
     * @param string $key 配置键
     * @param mixed $default 默认值
     * @return mixed
     */
    public static function router(string $key = '', mixed $default = null): mixed
    {
        if ($key === '') {
            return self::get('router', []);
        }
        return self::getInstance()->getConfig('router.' . $key, $default);
    }
    
    /**
     * 获取 dev 分组配置
     * 
     * @param string $key 配置键（如 'php_cs', 'event_debug'）
     * @param mixed $default 默认值
     * @return mixed
     */
    public static function dev(string $key = '', mixed $default = null): mixed
    {
        if ($key === '') {
            return self::get('dev', []);
        }
        return self::getInstance()->getConfig('dev.' . $key, $default);
    }
    
    // ==================== 区域路由配置方法 ====================
    
    /**
     * 获取所有区域路由配置
     * 
     * @return array 区域路由配置数组
     */
    public static function getAreaRoutes(): array
    {
        return self::router('area_routes') ?: [];
    }
    
    /**
     * 获取指定区域的路由前缀
     * 
     * @param string $area 区域名称：backend, rest_frontend, rest_backend
     * @return string|null 路由前缀，不存在返回 null
     */
    public static function getAreaRoutePrefix(string $area): ?string
    {
        return self::areaRoutes()->prefix($area);
    }

    /**
     * 前台 Worker query-bin 路径（随 area_routes.rest_frontend.prefix 变化，如 /api123/framework/query-bin）。
     */
    public static function getFrontendQueryBinPath(): string
    {
        try {
            return self::areaRoutes()->frontendQueryBinPath();
        } catch (\Throwable) {
            return '/api/framework/query-bin';
        }
    }
    
    /**
     * 根据 URL 前缀判断对应的区域类型
     * 
     * @param string $prefix URL 路径的第一段
     * @return string|null 匹配的区域名称，无匹配返回 null
     */
    public static function getAreaByRoutePrefix(string $prefix): ?string
    {
        return self::areaRoutes()->areaByPrefix($prefix);
    }
    
    /**
     * 检查给定前缀是否为有效的区域路由前缀
     * 
     * @param string $prefix URL 路径的第一段
     * @return bool
     */
    public static function isAreaRoutePrefix(string $prefix): bool
    {
        return self::areaRoutes()->isPrefix($prefix);
    }

    /**
     * 判断 URL 路径段是否为区域路由前缀（大小写不敏感）。
     *
     * 用于避免将 /api/CNY/... 中的 api 识别为 ISO 4217 货币码 API，导致价格显示为「109.00 API」。
     */
    public static function isAreaRoutePathSegment(string $segment): bool
    {
        return self::areaRoutes()->isPathSegment($segment);
    }

    /**
     * 区域路由前缀索引的驻留统计（优化对照用）。
     *
     * @return array{builds:int, size:int}
     */
    public static function areaRouteSegmentMemoStats(): array
    {
        return self::$areaRoutes?->memoStats() ?? ['builds' => AreaRoutes::indexBuilds(), 'size' => 0];
    }

    private static function areaRoutes(): AreaRoutes
    {
        return self::$areaRoutes ??= new AreaRoutes(self::getAreaRoutes());
    }
    
    // ==================== 其他工具方法 ====================
    
    /**
     * @DESC         |获取卸载备份目录
     *
     * 参数区：
     *
     * @return string
     */
    public static function getUninstallBackupDir(): string
    {
        $backupDir = self::get('uninstall.backup_dir');
        
        // 如果配置了备份目录，使用配置的目录
        if (!empty($backupDir) && is_string($backupDir)) {
            return rtrim($backupDir, DS) . DS;
        }
        
        // 否则使用项目根目录上级的 storage 目录
        $parentDir = dirname(BP);
        $storageDir = $parentDir . DS . 'storage' . DS;
        
        return $storageDir;
    }
}
