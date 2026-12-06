<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\App;

use Weline\Framework\Cache\Contract\CacheStatusProviderInterface;
use Weline\Framework\Runtime\RuntimeControlBroadcasterInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;

use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Output\PrintInterface;
use Weline\Framework\System\File\Io\File;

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
    public const path_ENV_FILE = APP_ETC_PATH . 'env.php';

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
        if (\defined('VAR_DIR')) {
            return (string)\constant('VAR_DIR');
        }
        // Worker/sidecar early boot may call this before bootstrap defines VAR_DIR.
        // Never use bare VAR_DIR here: inside this namespace it resolves to
        // Weline\Framework\App\VAR_DIR and fatals.
        if (\defined('BP')) {
            return DirectoryList::bootstrapFromEnvFile((string)\constant('BP'))->getVar();
        }

        throw new \RuntimeException('VAR_DIR is not defined and BP is unavailable.');
    }

    /**
     * Backup tree under relocatable var.
     */
    public static function backupDir(): string
    {
        return \rtrim(self::varDir(), '/\\') . DS . 'backup' . DS;
    }

    /**
     * Public upload directory under relocatable PUB.
     */
    public static function uploadDir(): string
    {
        $pub = self::pubDir();
        return \rtrim($pub, '/\\') . DS . 'upload' . DS;
    }

    /**
     * Relocatable media root (env.php directories.media). Prefer global MEDIA_DIR.
     */
    public static function mediaDir(): string
    {
        if (\defined('MEDIA_DIR')) {
            return (string)\constant('MEDIA_DIR');
        }
        $pub = self::pubDir();
        return \rtrim($pub, '/\\') . DS . 'media' . DS;
    }

    /**
     * Relocatable public root. Prefer global PUB after bootstrap.
     */
    private static function pubDir(): string
    {
        if (\defined('PUB')) {
            return (string)\constant('PUB');
        }
        if (\defined('BP')) {
            return \rtrim((string)\constant('BP'), '/\\') . \DIRECTORY_SEPARATOR . 'pub' . \DIRECTORY_SEPARATOR;
        }

        throw new \RuntimeException('PUB is not defined and BP is unavailable.');
    }

    // 变量

    /**
     * @var Env
     */
    private static Env $instance;
    /**
     * 是否由业务逻辑强制开启沙盒模式
     */
    private bool $sandboxOverride = false;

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

    private array $config = [];
    private array $persistentConfig = [];
    private array $runtimeConfig = [];
    private ?bool $runtimeMaintenanceModeOverride = null;
    private float $runtimeMaintenanceModeOverrideUntil = 0.0;

    private array $module_list = [];
    private static array $module_configs = [];
    private array $active_module_list = [];

    private array $hasGetConfig;

    private array $dependencies = [];

    private static $user = '';

    /** 合并 DB 后的 cache 配置缓存，进程/请求内只合并一次，setConfig('cache') 时清空；WLS 下由 StateManager 按请求重置 */
    private static $mergedCacheConfig = null;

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
        $current_user = Env::user();
        if (empty(Env::get('user'))) {
            $etc = str_replace(BP, '', Env::path_ENV_FILE);
            $msg = '[' . PHP_OS . ']' . __('env.php 缺少 user 配置，请在 %{1} 中添加 \'user\' => \'www\'。', $etc);
            if (CLI) {
                /** @var Printing $printing */
                $printing = ObjectManager::getInstance(Printing::class);
                $printing->error($msg);
                exit(1);
            } else {
                die($msg);
            }
        }
        if ($current_user !== Env::get('user')) {
            if (CLI) {
                /** @var Printing $printing */
                $printing = ObjectManager::getInstance(Printing::class);
                $msg = '[' . PHP_OS . ']' . __('当前系统用户与 env.php 配置 user 不一致：当前=%{1}，配置=%{2}。', [
                        $current_user, Env::get('user'),
                    ]);
                $printing->error($msg);
                exit(1);
            } else {
                die('[' . PHP_OS . ']' . __('当前系统用户与 env.php 配置 user 不一致：当前=%{1}，配置=%{2}。', [
                        $current_user, Env::get('user'),
                    ]));
            }
        }
    }

    /**
     * Privileged process identity: Unix euid 0, or Windows elevated High/System integrity.
     * Installer/CLI drops framework commands to the deploy user instead of aborting.
     */
    public static function isElevatedPrivilegedProcess(): bool
    {
        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }

        $out = [];
        $code = 1;
        @\exec('whoami /groups /fo csv 2>NUL', $out, $code);
        if ($code === 0 && $out !== []) {
            $blob = \strtolower(\implode("\n", $out));

            return \str_contains($blob, 's-1-16-12288')
                || \str_contains($blob, 's-1-16-16384');
        }
        $netCode = 1;
        @\exec('net session >NUL 2>&1', $out, $netCode);

        return $netCode === 0;
    }

    public static function user(): string
    {
        if (self::$user !== '') {
            return self::$user;
        }
        // 必须用进程有效用户，禁止 get_current_user()/getmyuid()（二者是脚本文件属主）。
        // 否则 root 执行属主为部署用户的 bin/w 时，check_user 会误放行并把 crontab/var 写成 root。
        self::$user = self::resolveProcessUserName();
        return self::$user;
    }

    /**
     * Resolve the OS account that owns the current process (effective uid).
     * Never use script-file ownership APIs for CLI/runtime identity gates.
     */
    private static function resolveProcessUserName(): string
    {
        if (\function_exists('posix_geteuid') && \function_exists('posix_getpwuid')) {
            $info = @\posix_getpwuid((int) \posix_geteuid());
            if (\is_array($info)) {
                $name = $info['name'] ?? null;
                if (\is_string($name) && $name !== '') {
                    return $name;
                }
            }
        }

        // Windows / environments without posix: prefer process environment identity.
        foreach (['USERNAME', 'USER', 'LOGNAME'] as $key) {
            $value = \getenv($key);
            if (\is_string($value)) {
                $trimmed = \trim($value);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        // Last resort only: script-file owner is intentionally weaker and must not
        // be preferred over process identity when posix/env identity is available.
        $fallback = \get_current_user();
        return \is_string($fallback) ? $fallback : '';
    }

    static function real_config(string $key, mixed $value = null): string|null
    {
        if (null !== $value) {
            self::set($key, $value);
        }
        return ((array)include self::path_ENV_FILE)[$key] ?? null;
    }

    public function reload(): static
    {
        // 清空依赖本实例的缓存，保证后续 getModuleList/getActiveModules/getDependencies/module_env 读取到最新文件
        $this->module_list = [];
        $this->active_module_list = [];
        $this->dependencies = [];
        self::$module_configs = [];

        // 检查环境配置文件是否存在，不存在则原子创建
        if (!is_file(self::path_ENV_FILE)) {
            if (!$this->writeConfigFileAtomically([], self::path_ENV_FILE)) {
                throw new Exception(__('无法创建环境配置文件：%{1}', self::path_ENV_FILE));
            }
        }
        // 合并默认配置与环境配置文件内容
        $envConfig = [];
        $envFile = self::path_ENV_FILE;
        if (is_file($envFile)) {
            $envConfig = include $envFile;
            if (!is_array($envConfig)) {
                $envConfig = [];
            }
        }
        $this->persistentConfig = array_replace_recursive(self::default_CONFIG, $envConfig);
        $this->runtimeConfig = [];
        $this->runtimeMaintenanceModeOverride = null;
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
        if (isset(self::$module_configs[$module]) and $module_env = self::$module_configs[$module]) {
            if (empty($name)) {
                return $module_env;
            }
            return $module_env[$name] ?? null;
        }
        $moduleInfo = Env::getInstance()->getModuleInfo($module);
        if (!is_array($moduleInfo)) {
            return empty($name) ? [] : null;
        }
        $moduleBasePath = $moduleInfo['base_path'] ?? null;
        $moduleName = $moduleInfo['name'] ?? $module;
        if (!is_string($moduleBasePath) || '' === $moduleBasePath) {
            self::$module_configs[$moduleName] = [];
            return empty($name) ? [] : null;
        }
        $local_env = [];
        if (is_file($moduleBasePath . 'etc' . DS . 'env.php')) {
            $local_env = include $moduleBasePath . 'etc' . DS . 'env.php';
            if (!is_array($local_env)) {
                return [];
            }
        }
        self::$module_configs[$moduleName] = $local_env;
        if (empty($name)) {
            return $local_env;
        }
        return $local_env[$name] ?? null;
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
        // Normalize line endings
        $content = str_replace("\r\n", "\n", $content);
        $content = str_replace("\r", "\n", $content);
        
        if (function_exists('w_log') && $append) {
            $channel = self::normalizeLogChannel($filename);
            w_log(strtolower($level), $content, [], $channel);
            return true;
        }

        $timestamp = date('Y-m-d H:i:s');
        
        if ($compact) {
            // Standard compact format: [timestamp] [LEVEL] source - message
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $debug_level + 2);
            $caller = $backtrace[$debug_level + 1] ?? $backtrace[0];
            $sourceFile = basename($caller['file'] ?? 'unknown');
            $sourceLine = $caller['line'] ?? 0;
            
            // For multi-line content, make it single line or format as JSON
            if (str_contains($content, "\n")) {
                // Multi-line content: compress whitespace
                $content = preg_replace('/\s+/', ' ', trim($content));
            }
            
            $logEntry = "[{$timestamp}] [{$level}] {$sourceFile}:{$sourceLine} - {$content}\n";
        } else {
            // Verbose format for backward compatibility
            $header_line = '-------------------------' . $timestamp . ' ' . __('start') . '------------------' . "\n";
            $end_line = '-------------------------' . $timestamp . ' ' . __('end') . '------------------' . "\n";
            
            $backtrace = debug_backtrace();
            $caller = $backtrace[$debug_level];
            $file = $caller['file'] ?? 'unknown';
            $line = $caller['line'] ?? 0;
            $header_line .= '-------------------' . $file . ' line ' . $line . '------------------------' . "\n" . $header_line;
            $end_line .= '-------------------' . $file . ' line ' . $line . '------------------------' . "\n" . $end_line;
            
            $logEntry = $header_line . "\n" . $content . "\n" . $end_line . "\n\n";
        }
        
        $targetFile = self::normalizeLogTargetFile($filename);
        if (!is_dir(dirname($targetFile))) {
            @mkdir(dirname($targetFile), 0777, true);
        }

        if ($append) {
            return file_put_contents($targetFile, $logEntry, FILE_APPEND) !== false;
        }
        return file_put_contents($targetFile, $logEntry) !== false;
    }

    private static function normalizeLogChannel(string $filename): string
    {
        $value = trim($filename);
        if ($value === '') {
            return 'app';
        }

        $normalized = str_replace('\\', '/', $value);
        if (defined('BP')) {
            $projectRoot = str_replace('\\', '/', rtrim(BP, '\\/')) . '/';
            if (str_starts_with($normalized, $projectRoot)) {
                $normalized = substr($normalized, strlen($projectRoot));
            }
        }

        $normalized = ltrim($normalized, '/');
        if (str_starts_with($normalized, 'var/log/')) {
            $normalized = substr($normalized, strlen('var/log/'));
        }

        if ($normalized === '' || $normalized === '.') {
            return 'app';
        }

        $leaf = basename($normalized);
        if (in_array($leaf, ['exception.log', 'php_error.log', 'error.log', 'warning.log', 'notice.log', 'debug.log'], true)) {
            return substr($leaf, 0, -4);
        }

        return preg_replace('/\s+/', '_', $normalized) ?: 'app';
    }

    private static function normalizeLogTargetFile(string $filename): string
    {
        $value = trim($filename);
        if ($value === '') {
            return Env::varDir() . 'log' . DS . 'app.log';
        }

        $normalized = str_replace('\\', '/', $value);
        if (preg_match('/^[A-Za-z]:\//', $normalized) === 1 || str_starts_with($normalized, '/')) {
            return str_replace('/', DS, $normalized);
        }

        $normalized = ltrim($normalized, '/');
        if (str_starts_with($normalized, 'var/log/')) {
            return BP . str_replace('/', DS, $normalized);
        }

        $safe = preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $normalized) ?: 'app';
        if (!str_ends_with(strtolower($safe), '.log')) {
            $safe .= '.log';
        }

        return Env::varDir() . 'log' . DS . $safe;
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
        // Format SQL for readability if verbose mode
        if (!$compact) {
            $sql = \SqlFormatter::format($sql);
        }
        return self::log($filename, $sql, 'QUERY', $compact, true, 1);
    }

    /**
     * Convenience methods for different log levels (PSR-3 inspired)
     * 
     * 这些方法现在代理到统一的日志系统 (Weline\Framework\Log)
     * 使用 $filename 作为日志通道名
     */
    public static function log_error(string $filename, string $message): bool
    {
        if (function_exists('w_log_error')) {
            w_log_error($message, [], $filename);
            return true;
        }
        return self::log($filename, $message, 'ERROR', true, true, 0);
    }

    public static function log_warning(string $filename, string $message): bool
    {
        if (function_exists('w_log_warning')) {
            w_log_warning($message, [], $filename);
            return true;
        }
        return self::log($filename, $message, 'WARNING', true, true, 0);
    }

    public static function log_info(string $filename, string $message): bool
    {
        if (function_exists('w_log_info')) {
            w_log_info($message, [], $filename);
            return true;
        }
        return self::log($filename, $message, 'INFO', true, true, 0);
    }

    public static function log_debug(string $filename, string $message): bool
    {
        if (function_exists('w_log_debug')) {
            w_log_debug($message, [], $filename);
            return true;
        }
        return self::log($filename, $message, 'DEBUG', true, true, 0);
    }

    public static function log_notice(string $filename, string $message): bool
    {
        if (function_exists('w_log_notice')) {
            w_log_notice($message, [], $filename);
            return true;
        }
        return self::log($filename, $message, 'NOTICE', true, true, 0);
    }

    /**
     * WLS 维护模式缓存（进程内缓存，避免每次请求都检查文件）
     * @var bool|null
     */
    private static ?bool $maintenanceCached = null;
    
    /**
     * 维护模式缓存的最后检查时间
     * @var float
     */
    private static float $maintenanceLastCheck = 0.0;
    
    /**
     * 维护模式缓存刷新间隔（秒）
     * 默认 1 秒，可通过 wls.maintenance_check_interval 配置
     */
    private const MAINTENANCE_CHECK_INTERVAL = 1.0;
    
    /**
     * 检查维护模式状态（带缓存优化）
     * 
     * 常驻运行时优先通过编译 Provider 契约查询当前状态；
     * FPM/CLI 下直接使用配置（getConfig 分支）。
     * 性能说明：
     * - 使用进程内缓存，每秒最多只检查一次 IPC 查询
     * - 在 10000 QPS 场景下，从 10000 次/秒降至 1 次/秒的检查
     * 
     * @return bool
     */
    private function checkMaintenanceMode(): bool
    {
        $now = \microtime(true);

        if ($this->runtimeMaintenanceModeOverride !== null) {
            if ($this->runtimeMaintenanceModeOverride && $this->runtimeMaintenanceModeOverrideUntil > 0.0 && $now > $this->runtimeMaintenanceModeOverrideUntil) {
                $this->runtimeMaintenanceModeOverride = null;
                $this->runtimeMaintenanceModeOverrideUntil = 0.0;
                $this->runtimeConfig['system']['maintenance'] = false;
                $this->rebuildEffectiveConfig();
            } else {
                self::$maintenanceCached = $this->runtimeMaintenanceModeOverride;
                self::$maintenanceLastCheck = $now;
                return self::$maintenanceCached;
            }
        }

        $interval = ($this->config['wls'] ?? [])['maintenance_check_interval']
                    ?? self::MAINTENANCE_CHECK_INTERVAL;

        if (self::$maintenanceCached !== null
            && ($now - self::$maintenanceLastCheck) < $interval
        ) {
            return self::$maintenanceCached;
        }

        self::$maintenanceLastCheck = $now;

        if (\Weline\Framework\Runtime\Runtime::isPersistent()) {
            try {
                $maintenanceMode = $this->runtimeControlBroadcaster()?->maintenanceMode();
            } catch (\Throwable) {
                $maintenanceMode = null;
            }
            if (\is_bool($maintenanceMode)) {
                self::$maintenanceCached = $maintenanceMode;
                return self::$maintenanceCached;
            }
        }

        // IPC 查询失败时，不再使用文件标志，退回到当前配置值（通常来自 env.php）
        $configValue = $this->config['system']['maintenance'] ?? $this->config['maintenance'] ?? false;
        self::$maintenanceCached = (bool)$configValue;
        return self::$maintenanceCached;
    }

    private function runtimeControlBroadcaster(): ?RuntimeControlBroadcasterInterface
    {
        $provider = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(RuntimeControlBroadcasterInterface::class);
        return $provider instanceof RuntimeControlBroadcasterInterface ? $provider : null;
    }
    
    /**
     * 强制刷新维护模式缓存（用于接收到 SIGUSR2 信号时）
     * 
     * @return void
     */
    public static function refreshMaintenanceCache(): void
    {
        self::$maintenanceCached = null;
        self::$maintenanceLastCheck = 0.0;
    }

    /**
     * Update maintenance mode for the current process only.
     *
     * This bypasses the WLS maintenance integration event and avoids writing
     * app/etc/env.php, which is important for child-process local state flips.
     */
    public function setRuntimeMaintenanceMode(bool $enabled): void
    {
        $this->runtimeMaintenanceModeOverride = $enabled;
        $now = \microtime(true);
        // 仅短时间覆盖本进程，避免旧 Worker 在维护关闭后长期返回维护页。
        $this->runtimeMaintenanceModeOverrideUntil = $enabled ? ($now + 120.0) : 0.0;
        $this->applyRuntimeConfig([
            'system' => ['maintenance' => $enabled],
        ]);
        self::$maintenanceCached = $enabled;
        self::$maintenanceLastCheck = $now;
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
            $config = $this->config;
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
        if (isset($this->hasGetConfig[$name])) {
            return $this->hasGetConfig[$name];
        }
        if ('' === $name) {
            return $this->config;
        }

        $value = $this->config[$name] ?? $default;
        // 缓存配置以数据库为准：一次性合并 DB 后缓存，避免重复读取（reload 等场景会多次 getConfig('cache')）
        if ($name === 'cache' && is_array($value)) {
            if (self::$mergedCacheConfig !== null) {
                return self::$mergedCacheConfig;
            }
            self::$mergedCacheConfig = $this->mergeCacheStatusFromDb($value);
            return self::$mergedCacheConfig;
        }
        return $value;
    }

    /**
     * 从数据库合并缓存开关状态（后台 admin/system/cache 配置为准）
     * 仅当 CacheManager 模块存在且表可读时合并，避免强依赖
     *
     * @param array $cacheConfig 当前 cache 配置（来自 env.php）
     * @return array 合并后的 cache 配置，status 以 DB 为准
     */
    private function mergeCacheStatusFromDb(array $cacheConfig): array
    {
        static $merging = false;
        if ($merging) {
            return $cacheConfig;
        }
        $merging = true;
        try {
            $provider = $this->cacheStatusProvider();
            $databaseStatus = $provider?->all() ?? [];
            if ($databaseStatus === []) {
                return $cacheConfig;
            }
            $cacheConfig['status'] = array_replace($cacheConfig['status'] ?? [], $databaseStatus);
        } catch (\Throwable $e) {
            // 表不存在或未安装时忽略，继续使用 env 配置
        } finally {
            $merging = false;
        }
        return $cacheConfig;
    }

    /**
     * 获取数据，对 cache/status/* 以数据库为准（后台配置覆盖 env）
     */
    public function getData(string $key = '', $index = null): mixed
    {
        if ($key !== '' && str_starts_with($key, 'cache/status/')) {
            $identity = substr($key, strlen('cache/status/'));
            if ($identity !== '') {
                if (self::$mergedCacheConfig !== null && array_key_exists($identity, self::$mergedCacheConfig['status'] ?? [])) {
                    $v = (int)self::$mergedCacheConfig['status'][$identity];
                    return $index !== null ? [$v][$index] ?? null : $v;
                }
                $fromDb = $this->getCacheStatusByIdentityFromDb($identity);
                if ($fromDb !== null) {
                    return $index !== null ? [$fromDb][$index] ?? null : $fromDb;
                }
            }
        }
        return parent::getData($key, $index);
    }

    /**
     * 从数据库读取单个 identity 的缓存开关状态
     *
     * @return int|null 1 启用 0 禁用，不存在或未安装时返回 null
     */
    private function getCacheStatusByIdentityFromDb(string $identity): ?int
    {
        try {
            return $this->cacheStatusProvider()?->get($identity);
        } catch (\Throwable $e) {
            // 表不存在或未安装时忽略
        }
        return null;
    }

    private function cacheStatusProvider(): ?CacheStatusProviderInterface
    {
        $provider = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(CacheStatusProviderInterface::class);
        return $provider instanceof CacheStatusProviderInterface ? $provider : null;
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
                    self::$maintenanceCached = $enabled;
                    self::$maintenanceLastCheck = \microtime(true);
                    // 已由 IPC 通知 Orchestrator，后续状态以 Orchestrator 为准
                }
            }
        }
        if ($key === 'cache') {
            self::$mergedCacheConfig = null;
        }

        $lock = $this->acquireConfigWriteLock();
        if (!\is_resource($lock)) {
            return false;
        }

        try {
            $diskConfig = $this->readPersistentConfigForWrite();
            if ($diskConfig === null) {
                return false;
            }

            $nextConfig = \array_replace_recursive(self::default_CONFIG, $diskConfig);
            $this->assignConfigValue($nextConfig, $key, $value);
            if (!$this->writeConfigFileAtomically($nextConfig, self::path_ENV_FILE)) {
                return false;
            }

            $this->persistentConfig = $nextConfig;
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
        $lock = $this->acquireConfigWriteLock();
        if (!\is_resource($lock)) {
            return false;
        }

        try {
            $nextConfig = \array_replace_recursive(self::default_CONFIG, $config);
            if (!$this->writeConfigFileAtomically($nextConfig, self::path_ENV_FILE)) {
                return false;
            }

            $this->persistentConfig = $nextConfig;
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
        if (!\is_file(self::path_ENV_FILE)) {
            return false;
        }

        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate(self::path_ENV_FILE, true);
        }
        \clearstatcache(true, self::path_ENV_FILE);

        $envConfig = $this->includeEnvFileFresh(self::path_ENV_FILE);
        if (!\is_array($envConfig)) {
            return false;
        }

        $this->persistentConfig = \array_replace_recursive(self::default_CONFIG, $envConfig);
        $this->hasGetConfig = [];
        self::$mergedCacheConfig = null;
        $this->rebuildEffectiveConfig();

        return true;
    }

    /**
     * Include env.php avoiding sticky OPcache entries that survive a peer process rewrite.
     *
     * @return array<string, mixed>|null
     */
    private function includeEnvFileFresh(string $path): ?array
    {
        $real = \realpath($path) ?: $path;
        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($real, true);
        }
        \clearstatcache(true, $real);

        $tmpDir = \dirname($real);
        $tmp = $tmpDir . \DIRECTORY_SEPARATOR . '.env.reload.' . \getmypid() . '.' . \str_replace('.', '', (string)\microtime(true)) . '.php';
        if (!@\copy($real, $tmp)) {
            $included = include $real;
            return \is_array($included) ? $included : null;
        }

        try {
            if (\function_exists('opcache_invalidate')) {
                @\opcache_invalidate($tmp, true);
            }
            $included = include $tmp;
            return \is_array($included) ? $included : null;
        } finally {
            @\unlink($tmp);
        }
    }

    /**
     * @return resource|false
     */
    private function acquireConfigWriteLock()
    {
        $lock = @\fopen(self::path_ENV_FILE . '.lock', 'c+b');
        if (!\is_resource($lock)) {
            return false;
        }
        if (!@\flock($lock, \LOCK_EX)) {
            \fclose($lock);
            return false;
        }
        return $lock;
    }

    /**
     * Return null for an existing empty/invalid file so a writer cannot silently
     * replace local deployment settings with framework defaults.
     *
     * @return array<string, mixed>|null
     */
    private function readPersistentConfigForWrite(): ?array
    {
        if (!\is_file(self::path_ENV_FILE)) {
            return [];
        }
        if ((int) @\filesize(self::path_ENV_FILE) <= 0) {
            return null;
        }

        try {
            $config = include self::path_ENV_FILE;
        } catch (\Throwable) {
            return null;
        }

        return \is_array($config) ? $config : null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function assignConfigValue(array &$config, string $key, mixed $value): void
    {
        if (!\str_contains($key, '.')) {
            $config[$key] = $value;
            return;
        }

        $keys = \explode('.', $key);
        $lastKey = \array_pop($keys);
        $cursor = &$config;
        foreach ($keys as $segment) {
            if (!isset($cursor[$segment]) || !\is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }
        $cursor[$lastKey] = $value;
    }

    /**
     * Stage a complete PHP config next to the target, flush it, then atomically
     * replace the target. Readers therefore observe either the old or new file,
     * never a file truncated by an opening "w" mode.
     *
     * @param array<string, mixed> $config
     */
    private function writeConfigFileAtomically(array $config, string $targetPath): bool
    {
        $directory = \dirname($targetPath);
        $permissions = @\fileperms($targetPath);
        $owner = @\fileowner($targetPath);
        $group = @\filegroup($targetPath);

        $temporaryPath = @\tempnam($directory, '.env.php.');
        if (!\is_string($temporaryPath) || $temporaryPath === '') {
            return false;
        }

        $handle = @\fopen($temporaryPath, 'wb');
        if (!\is_resource($handle)) {
            @\unlink($temporaryPath);
            return false;
        }

        $text = '<?php return ' . w_var_export($config, true) . ';';
        $written = 0;
        $length = \strlen($text);
        $writeSucceeded = true;
        try {
            while ($written < $length) {
                $bytes = @\fwrite($handle, \substr($text, $written));
                if (!\is_int($bytes) || $bytes <= 0) {
                    $writeSucceeded = false;
                    break;
                }
                $written += $bytes;
            }
            if ($writeSucceeded && !@\fflush($handle)) {
                $writeSucceeded = false;
            }
            if ($writeSucceeded && \function_exists('fsync') && !@\fsync($handle)) {
                $writeSucceeded = false;
            }
        } finally {
            \fclose($handle);
        }

        if (!$writeSucceeded) {
            @\unlink($temporaryPath);
            return false;
        }

        if (\is_int($owner)) {
            @\chown($temporaryPath, $owner);
        }
        if (\is_int($group)) {
            @\chgrp($temporaryPath, $group);
        }
        if (\is_int($permissions)) {
            @\chmod($temporaryPath, $permissions & 0777);
        }
        if (!@\rename($temporaryPath, $targetPath)) {
            @\unlink($temporaryPath);
            return false;
        }

        // Atomic replacement changes the inode while retaining the same path.
        // Long-lived workers and CLI test processes may otherwise keep serving
        // the previously compiled env.php from OPcache immediately after write.
        \clearstatcache(true, $targetPath);
        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($targetPath, true);
        }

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

        $this->runtimeConfig = \array_replace_recursive($this->runtimeConfig, $config);
        $this->rebuildEffectiveConfig();

        if (isset($config['cache'])) {
            self::$mergedCacheConfig = null;
        }
    }

    private function rebuildEffectiveConfig(): void
    {
        $baseConfig = $this->persistentConfig ?: self::default_CONFIG;
        $this->config = $this->runtimeConfig === []
            ? $baseConfig
            : \array_replace_recursive($baseConfig, $this->runtimeConfig);
        $this->setData($this->config);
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
        $configured = (string)($this->config['log'][$type] ?? '');
        return DirectoryList::resolveConfiguredDataPathStatic($configured);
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
        $sandboxEnabled = $this->isSandboxMode();
        if ($sandboxEnabled) {
            $sandbox_db = $this->config['sandbox_db'] ?? [];
            if ($sandbox_db) {
                return $sandbox_db;
            } else {
                # 仅显式沙盒隔离开发允许回退 SQLite
                $driver_type = 'sqlite';
                $path = BP . 'sandbox.db.sqlite';
                $db_conf['type'] = $driver_type;
                $db_conf['path'] = $path;
                return $db_conf;
            }
        }
        $db_conf = $this->config['db'] ?? [];
        if ($db_conf) {
            return $db_conf;
        }

        # 主运行时默认 PostgreSQL；SQLite 只能由 sandbox_db 或显式配置启用
        return self::default_CONFIG['db'];
    }

    /**
     * 强制开启沙盒模式（针对当前请求）
     */
    public function enableSandboxMode(?string $source = null): void
    {
        $this->sandboxOverride = true;
        if ($source) {
            $this->setData('sandbox_source', $source);
        }
    }

    /**
     * 关闭沙盒模式强制（针对当前请求）
     */
    public function disableSandboxMode(): void
    {
        $this->sandboxOverride = false;
        $this->unsetData('sandbox_source');
    }

    /**
     * 判断当前是否处于沙盒模式（包含业务强制）
     */
    public function isSandboxMode(): bool
    {
        return $this->sandboxOverride || (defined('SANDBOX') && SANDBOX);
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
        if (!$reget && $this->module_list) {
            return $this->module_list;
        }
        if (!is_file(Env::path_MODULES_FILE)) {
            return [];
        }

        // 检查文件是否可读
        if (!is_readable(Env::path_MODULES_FILE)) {
            $error = error_get_last();
            throw new \Weline\Framework\Exception\Core(
                __('模块列表文件不可读：%{1}，系统错误：%{2}', [
                    Env::path_MODULES_FILE,
                    $error['message'] ?? 'Permission denied (errno=13)',
                ])
            );
        }
        try {
            $this->module_list = (array)(\Weline\Framework\Compilation\CompiledPhpRegistry::load(Env::path_MODULES_FILE) ?? []);
            foreach ($this->module_list as &$module) {
                if (!is_array($module)) {
                    continue;
                }
                $module['base_path'] = self::resolveModuleBasePath(
                    (string)($module['base_path'] ?? ''),
                    (string)($module['path'] ?? '')
                );
            }
            unset($module);
            $this->module_list = $this->ensureFrameworkFirstInModuleList($this->module_list);
        } catch (\Throwable $e) {
            // 如果是权限错误，提供更友好的提示
            if (strpos($e->getMessage(), 'Permission denied') !== false
                || strpos($e->getMessage(), 'errno=13') !== false
            ) {
                throw new \Weline\Framework\Exception\Core(
                    __('读取模块列表失败：%{1}。请检查文件权限，并确认 Web 与 CLI 运行用户一致。', [
                        Env::path_MODULES_FILE,
                    ])
                );
            }
            throw $e;
        }

        // 重载模块列表时一并清理依赖模块的缓存，避免新模块/卸载模块在 Env 侧仍为旧状态
        $this->active_module_list = [];
        self::$module_configs = [];

        return $this->module_list;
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
        $basePath = trim($basePath);
        $modulePath = trim(str_replace('\\', '/', $modulePath), '/');
        $normalizedBasePath = $basePath === ''
            ? ''
            : rtrim(str_replace(['/', '\\'], DS, $basePath), DS) . DS;

        if ($modulePath === ''
            || str_contains($modulePath, "\0")
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $modulePath)
        ) {
            return $normalizedBasePath;
        }

        $candidate = rtrim((string)BP, '/\\')
            . DS . 'app' . DS . 'code' . DS
            . str_replace('/', DS, $modulePath) . DS;

        $isForeignPlatformPath = PHP_OS_FAMILY === 'Windows'
            ? (str_starts_with($basePath, '/') && !str_starts_with($basePath, '//'))
            : (preg_match('#^[A-Za-z]:[\\\\/]#', $basePath) === 1
                || str_starts_with($basePath, '\\\\'));

        if ($basePath !== '' && !$isForeignPlatformPath && is_dir($basePath)) {
            return $normalizedBasePath;
        }

        return is_dir($candidate) ? $candidate : $normalizedBasePath;
    }

    /**
     * 保证 Weline_Framework 在模块列表中始终排第一，便于先注册、先执行 Model/建表等。
     *
     * @param array<string, array> $list 模块列表 [ module_name => module_data ]
     * @return array<string, array>
     */
    private function ensureFrameworkFirstInModuleList(array $list): array
    {
        if ($list === [] || !isset($list[self::MODULE_FRAMEWORK])) {
            return $list;
        }
        $framework = $list[self::MODULE_FRAMEWORK];
        unset($list[self::MODULE_FRAMEWORK]);
        return [self::MODULE_FRAMEWORK => $framework] + $list;
    }

    public function getDependencies(bool $reget = false): array
    {
        if (!$reget && $this->dependencies) {
            return $this->dependencies;
        }
        if (!\is_file(self::path_MODULE_DEPENDENCIES_FILE)) {
            $this->dependencies = [];

            return $this->dependencies;
        }
        $this->dependencies = (array)(\Weline\Framework\Compilation\CompiledPhpRegistry::load(
            self::path_MODULE_DEPENDENCIES_FILE
        ) ?? []);

        return $this->dependencies;
    }

    public function saveDependencies(array $dependencies): bool
    {
        (new \Weline\Framework\Compilation\CompiledPhpArrayWriter())->write(
            self::path_MODULE_DEPENDENCIES_FILE,
            $dependencies
        );
        $this->dependencies = $dependencies;

        return true;
    }

    public function getActiveModules(bool $reget = false): array
    {
        if (!$reget && $this->active_module_list) {
            return $this->active_module_list;
        }
        $modules = $this->getModuleList($reget);
        $active_modules = [];
        foreach ($modules as $module) {
            if ($module['status']) {
                $active_modules[$module['name']] = $module;
            }
        }
        $this->active_module_list = $active_modules;
        return $active_modules;
    }

    public function getModuleByName(string $name): array
    {
        $modules = $this->getModuleList();
        return $modules[$name] ?? [];
    }

    public function getModuleStatus(string $module)
    {
        $module = $this->getModuleByName($module);
        return $module['status'] ?? false;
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
        if ($modules = $this->getModuleList()) {
            if (isset($modules[$module_name])) {
                return $modules[$module_name];
            }
        }
        return null;
    }

    public static function getCommands(): array
    {
        $commands = [];
        if (file_exists(Env::path_COMMANDS_FILE)) {
            // Process-once via CompiledPhpRegistry — CLI may call getCommands() many times.
            $loaded = \Weline\Framework\Compilation\CompiledPhpRegistry::load(self::path_COMMANDS_FILE);
            $commands = \is_array($loaded) ? $loaded : [];
        }
        if (isset($commands[0]) && $commands[0] === 1) {
            return [];
        }
        return $commands;
    }

    /**
     * @throws Exception
     */
    public static function write(string $filename, string $content): bool
    {
        try {
            $file = new File();
            $file->open($filename, $file::mode_w);
            $file->write($content);
            $file->close();
            return true;
        } catch (Exception $exception) {
            if (DEV) {
                throw $exception;
            }
            return false;
        }
    }

    public static function open(string $filename, string $content): bool
    {
        try {
            $file = new File();
            $file->open($filename, $file::mode_w);
            $file->write($content);
            $file->close();
            return true;
        } catch (Exception $exception) {
            return false;
        }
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
        $areaRoutes = self::getAreaRoutes();
        return $areaRoutes[$area]['prefix'] ?? null;
    }

    /**
     * 前台 Worker query-bin 路径（随 area_routes.rest_frontend.prefix 变化，如 /api123/framework/query-bin）。
     */
    public static function getFrontendQueryBinPath(): string
    {
        try {
            $prefix = \trim((string)(self::getAreaRoutePrefix('rest_frontend') ?: 'api'), '/');
        } catch (\Throwable) {
            $prefix = 'api';
        }
        $prefix = \strtolower($prefix !== '' ? $prefix : 'api');

        return '/' . $prefix . '/framework/query-bin';
    }
    
    /**
     * 根据 URL 前缀判断对应的区域类型
     * 
     * @param string $prefix URL 路径的第一段
     * @return string|null 匹配的区域名称，无匹配返回 null
     */
    public static function getAreaByRoutePrefix(string $prefix): ?string
    {
        $areaRoutes = self::getAreaRoutes();
        foreach ($areaRoutes as $area => $config) {
            if (($config['prefix'] ?? '') === $prefix) {
                return $area;
            }
        }
        return null;
    }
    
    /**
     * 检查给定前缀是否为有效的区域路由前缀
     * 
     * @param string $prefix URL 路径的第一段
     * @return bool
     */
    public static function isAreaRoutePrefix(string $prefix): bool
    {
        return self::getAreaByRoutePrefix($prefix) !== null;
    }

    /**
     * 判断 URL 路径段是否为区域路由前缀（大小写不敏感）。
     *
     * 用于避免将 /api/CNY/... 中的 api 识别为 ISO 4217 货币码 API，导致价格显示为「109.00 API」。
     */
    public static function isAreaRoutePathSegment(string $segment): bool
    {
        $normalized = strtolower(trim($segment));
        if ($normalized === '') {
            return false;
        }

        foreach (self::getAreaRoutes() as $areaConfig) {
            $prefix = strtolower(trim((string)($areaConfig['prefix'] ?? '')));
            if ($prefix !== '' && $prefix === $normalized) {
                return true;
            }
        }

        // 前台 REST 常用语义前缀 api；即 area_routes 配置为 api123，裸 /api/ 也不应被当作货币码
        if ($normalized === 'api' && self::getAreaRoutePrefix('rest_frontend') !== null) {
            return true;
        }

        return false;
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
