<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Database;

use Weline\Framework\App\Debug;
use Weline\Framework\App\Exception;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Database\Connection\Api\Sql\QueryInterface;
use Weline\Framework\Database\Connection\Api\Sql\TableInterface;
use Weline\Framework\Database\DbManager\ConfigProvider;
use Weline\Framework\Database\Exception\DbException;
use Weline\Framework\Database\Helper\Tool;
use Weline\Framework\Database\Transaction\Exception\RollbackOnlyException;
use Weline\Framework\Database\Transaction\TransactionCoordinator;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Exception\Core;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\View\Form\FormRenderer;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Util\SelectFieldListSplitter;

/**
 * Class AbstractModel
 * @method AbstractModel|QueryInterface identity(string $field)
 * @method AbstractModel|QueryInterface table(string $table_name)
 * @method AbstractModel|QueryInterface fields(string $fields)
 * @method AbstractModel|QueryInterface join(string $table, string $condition, string $type = 'left')
 * @method AbstractModel|QueryInterface where(array|string $field, mixed $value = null, string $con = '=', string $logic = 'AND', string $array_where_logic_type = 'and')
 * @method AbstractModel|QueryInterface limit(int $size, int $offset = 0)
 * @method AbstractModel|QueryInterface page(int $page = 1, int $pageSize = 20)
 * @method AbstractModel|QueryInterface order(string $fields = 'main_table.create_time', string $sort = 'DESC')
 * @method AbstractModel|QueryInterface group(string $fields)
 * @method AbstractModel|QueryInterface concat(string $fields, string $alias_field): QueryInterface;
 * @method AbstractModel|QueryInterface concat_like(string $fields, string $like_word): QueryInterface;
 * @method AbstractModel|QueryInterface group_concat(string $fields, string $concat_field, string $separator = 'json'): QueryInterface
 * @method AbstractModel|QueryInterface find()
 * @method int total(string $field = '*', string $alias = 'total_count')
 * @method AbstractModel|QueryInterface select()
 * @method AbstractModel|QueryInterface insert(array $data, array|string $update_where_fields = [], string $update_fields = '', bool $ignore_primary_key = false)
 * @method AbstractModel|QueryInterface query(string $sql)
 * @method AbstractModel|QueryInterface getIndexFields()
 * @method AbstractModel|QueryInterface reindex(string $table, array $fields = [])
 * @method AbstractModel|QueryInterface additional(string $additional_sql)
 * @method AbstractModel|QueryInterface clearQuery(string $type = '')
 * @method AbstractModel|QueryInterface period(string $period, string $field = 'main_table.create_time'): static;
 *
 * @method AbstractModel|QueryInterface fetch(string $model_class = ''): mixed;
 * @method AbstractModel|QueryInterface reset()
 * @method AbstractModel|QueryInterface test(string $test_code)
 * @method AbstractModel|QueryInterface beginTransaction()
 * @method AbstractModel|QueryInterface rollBack()
 * @method AbstractModel|QueryInterface commit()
 * @method AbstractModel|QueryInterface truncate(string $table = ''): static;
 * @method AbstractModel|QueryInterface backup(string $table = ''): static;
 * @method AbstractModel|QueryInterface getSql()
 * @method AbstractModel|QueryInterface getPrepareSql()
 * @package Weline\Framework\Database
 */
abstract class AbstractModel extends DataObject
{
    # 主数据库连接使用标志
    public const use_main_db_master = false;
    /** 表名（DDL 唯一定义） */
    public const schema_table = '';
    /** 主键字段名（单主键） */
    public const schema_primary_key = '';
    /** 联合主键字段名列表 */
    public const schema_primary_keys = [];
    # 索引名
    public const indexer = '';
    /** 主键字段名常量（默认 id） */
    #[Col(type: 'integer', length: 11, nullable: false, primaryKey: true, autoIncrement: true, comment: 'ID')]
    public const schema_fields_ID = 'id';
    /** 创建时间字段名 */
    #[Col(type: 'timestamp', nullable: false, default: 'CURRENT_TIMESTAMP', comment: '创建时间')]
    public const schema_fields_CREATE_TIME = 'create_time';
    /** 更新时间字段名 */
    #[Col(type: 'timestamp', nullable: false, default: 'CURRENT_TIMESTAMP', comment: '更新时间')]
    public const schema_fields_UPDATE_TIME = 'update_time';

    # 模块名称
    public string $module_name = '';
    public string $table = '';
    public string $alias = '';
    public string $origin_table_name = '';
    private ?ConnectionFactory $connection = null;
    public string $_suffix = '';
    public string $_primary_key = '';
    public string $_primary_key_default = 'id';
    /*联合主键排序*/
    public array $_unit_primary_keys = [];
    /*联合唯一字段*/
    public array $_unit_unique_fields = []; # 用于save保存数据时检查是否update还是insert  示例：['username','password']
    /*索引字段排序*/
    public array $_index_sort_keys = [];

    /** @var array<string,array<string,array{data:array<string,mixed>,gen:int}>> 按框架 request_id 隔离的 load 身份映射 */
    private static array $loadIdentityMap = [];

    /**
     * 写代数：同一 request_id 内任何写操作都会 bump，读缓存时代数不符即视为未命中。
     * 目的：identityMap 跨 Fiber 共享（RequestContext 注释明确 cross-Fiber），
     * 若不做写感知，A Fiber 写库后 B Fiber 仍会拿到写前快照（实测复现）。
     * 计数器落在 {@see LoadIdentityGeneration}，好让 Query 层的裸 SQL 写也能 bump。
     */
    private const LOAD_IDENTITY_MAX_ENTRIES = 512;

    /** identityMap 的桶数上限（每桶 = 一个 request_id）；防异常路径下桶永久驻留 */
    private const LOAD_IDENTITY_MAX_BUCKETS = 64;
    public array $_fields = [];
    # 装载join模型时字段数据，用于字段冲突
    public array $_join_model_fields = [];
    private array $_model_fields = [];
    private array $_bind_model_fields = [];
    private array $_model_fields_data = [];

    # 强制装载内容
    public array $_force_join_models = []; // 强制联合模型

    private bool $force_check_flag = false;
    private array $force_check_fields = [];
    private bool $remove_force_check_field = false;
    private array $unique_data = [];

    private DbManager|null $dbManager = null;
    private ?QueryInterface $_bind_query = null;
    private ?QueryInterface $current_query = null;
    public ?CachePoolInterface $_cache = null;
    private array $_fetch_data = [];
    public array $items = [];
    private mixed $_query_data = null;
    private bool $is_delete = false;
    private bool $is_insert = false;
    private string $find_fields = '';
    public array $pagination = ['page' => 1, 'pageSize' => 20, 'totalSize' => 0, 'lastPage' => 0];

    # Flag
    private bool $use_cache = false;

    public function __sleep()
    {
        return array('table', 'module_name', '_suffix', '_primary_key', 'origin_table_name');
    }

    public function __wakeup()
    {
        $this->__init();
    }

    /**
     * @DESC         |初始化连接、缓存、表前缀 读取模型自身表名字等
     *
     * 参数区：
     *
     */
    public function __init()
    {// 优化：延迟数据库连接初始化，避免在 __init() 中创建连接
        // 直接重置模型状态变量，而不是调用 reset() 方法（reset() 会触发 getQuery() 创建连接）// 直接重置模型状态，不创建数据库连接
        $this->items = [];
        $this->_model_fields_data = [];
        $this->_bind_model_fields = [];
        $this->_fetch_data = [];
        $this->_query_data = null;
        $this->is_delete = false;
        $this->is_insert = false;
        $this->find_fields = '';
        $this->pagination = ['page' => 1, 'pageSize' => 20, 'totalSize' => 0, 'lastPage' => 0];
        $this->use_cache = false;
        // 不清除 current_query，延迟到真正需要时再创建
        // $this->current_query = null;# 如果初始化有数据
        if ($this->getData()) {
            $this->fetch_after();
        }
        # 重置查询
        if (!isset($this->_cache)) {
            $this->_cache = \w_cache('database');
        }
        # dbManager
        if (empty($this->dbManager)) {
            $this->dbManager = ObjectManager::getInstance(DbManager::class);
        }
        # 类属性
        if (empty($this->connection)) {
            $this->connection = $this->getConnection();
        }
        if (empty($this->_suffix)) {
            $this->_suffix = $this->getConnection()->getConfigProvider()->getPrefix() ?: '';
        }
        # 模型属性（仅读 schema_*）
        if (!empty($this::schema_table)) {
            $this->table = $this::schema_table;
        }
        if (empty($this->table)) {
            $this->table = $this->processTable();
        }
        if (empty($this->_primary_key)) {
            $pkKeys = $this::schema_primary_keys;
            if (is_array($pkKeys) && $pkKeys !== []) {
                $this->_unit_primary_keys = $pkKeys;
                $this->_primary_key = (string) reset($pkKeys);
            } elseif (!empty($this::schema_primary_key)) {
                $this->_primary_key = $this::schema_primary_key;
            } elseif ($this::schema_fields_ID !== $this->_primary_key_default) {
                $this->_primary_key = $this::schema_fields_ID;
            } else {
                $this->_primary_key = $this->_primary_key_default;
            }
        }
        
        # 字段解析
        if (empty($this->_fields)) {
            $this->_fields = $this->getModelFields();
        }
        //        # 动态属性字段
        //        if ($this->getData()) {
        //            foreach ($this->getData() as $key => $data) {
        //                if (is_string($key)) {
        //                    $field_name = 'model_field_'.$key;
        //                    $this->$field_name = $data;
        //                }
        //            }
        //        }else{
        //            foreach ($this->_fields as $key => $filed) {
        //                if (is_string($filed)) {
        //                    $field_name = 'model_field_'.$filed;
        //                    $this->$field_name = '';
        //                }
        //            }
        //        }
    }

    // 定义深度克隆逻辑
    public function __clone()
    {
        # 拷贝时克隆新的查询对象
        if ($this->_bind_query instanceof QueryInterface) {
            $this->_bind_query = clone $this->_bind_query;
        }
        # 拷贝时克隆新的查询对象
        if ($this->current_query instanceof QueryInterface) {
            $this->current_query = clone $this->current_query;
        }
    }

    public function export(bool $is_download = true, string $output_file_name = '', array $columns = []): string
    {
        return Tool::export(clone $this, $is_download, $output_file_name, $columns);
    }

    public function getBindModelFields(): array
    {
        return $this->_bind_model_fields;
    }

    /**
     * @throws DbException
     */
    public function getConnection()
    {
        
        # 如果已经有链接直接返回
        if (!empty($this->connection)) {
            return $this->connection;
        }
        # 使用主数据库
        if ($this::use_main_db_master) {
            $dbManagerFactory = ObjectManager::getInstance(DbManager::class . 'Factory');
            // 从 DbManagerFactory 获取 ConnectionFactory 实例
            $this->connection = $dbManagerFactory->create();
        } else {
            # 检测app应用级别的数据库配置信息 读链接 和  写链接
            $filename = ObjectManager::getReflectionInstance($this)->getFileName();
            # 去除相对的模组路径。Windows/Parallels 共享盘下 Reflection 可能返回 T:\app\code\...，
            # 而框架常量可能使用 / 分隔符；前缀判断只做路径规范化，不改变后续 ORM 行为。
            $appRelative = $this->stripFilesystemPrefix($filename, APP_CODE_PATH);
            if ($appRelative !== null) {
                try {
                    $this->processModelDbConnection($appRelative);
                } catch (DbException $e) {
                    throw $e;
                }
            } else {
                $vendorRelative = $this->stripFilesystemPrefix($filename, VENDOR_PATH);
                if ($vendorRelative !== null) {
                    $this->processModelDbConnection($vendorRelative);
                } else {
                    throw new DbException(__('模型文件路径错误，无法确定数据库配置信息') . (DEV ? '(' . $filename . ')' : ''));
                }
            }
        }
        
        return $this->connection;
    }

    public function setConnection(ConnectionFactory $connection): static
    {
        $this->connection = $connection;
        return $this;
    }

    private function stripFilesystemPrefix(string $path, string $prefix): ?string
    {
        $normalizedPath = $this->normalizeFilesystemPathForCompare($path);
        $normalizedPrefix = rtrim($this->normalizeFilesystemPathForCompare($prefix), '/') . '/';

        if (!str_starts_with($normalizedPath, $normalizedPrefix)) {
            return null;
        }

        return ltrim(substr($normalizedPath, strlen($normalizedPrefix)), '/');
    }

    private function normalizeFilesystemPathForCompare(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = preg_replace('#/+#', '/', $path) ?: $path;
        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
        }

        return rtrim($path, '/');
    }

    private function processModelDbConnection(string $filename)
    {
        $filename = trim(str_replace(['\\', '/'], DS, $filename), DS);
        # 读取模组名称
        $file_name_arr = explode(DS, $filename);
        # 模组目录
        $module_name_path = $file_name_arr[0] . DS . $file_name_arr[1];
        $this->module_name = str_replace(DS, '_', $module_name_path);
        # 应用数据库配置
        $db_config_file = APP_CODE_PATH . $module_name_path . DS . 'etc' . DS . 'db.php';
        if (is_file($db_config_file)) {
            $db_config = include $db_config_file;
            # 确认是否有主库配置
            if (!isset($db_config['master'])) {
                throw new DbException(__('请配置主数据库配置信息,或者主数据库配置信息设置错误') . (DEV ? '(' . $db_config_file . ')' : ''));
            }
            $dbManager = ObjectManager::getInstance(DbManager::class);
            $configProvider = new ConfigProvider($db_config);
            $this->connection = $dbManager->create(
                $this->module_name,
                $configProvider
            );
        } else {
            $dbManagerFactory = ObjectManager::getInstance(DbManager::class . 'Factory');
            // 从 DbManagerFactory 获取 ConnectionFactory 实例
            $this->connection = $dbManagerFactory->create();
        }
    }

    public function getIdField(): string
    {
        return $this->_primary_key;
    }

    /**
     * 主键字段名（与 getIdField() 同义，供外部统一通过 getter 访问）
     */
    public function getPrimaryKey(): string
    {
        return $this->_primary_key;
    }

    /**
     * 联合主键字段名数组（供外部统一通过 getter 访问，避免直接读 _unit_primary_keys）
     * @return list<string>
     */
    public function getUnitPrimaryKeys(): array
    {
        return $this->_unit_primary_keys;
    }

    /**
     * @DESC          # 处理表名 存在表名则不处理
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/8/26 20:32
     * 参数区：
     * @return string
     */
    protected function processTable(): string
    {
        if ($this::schema_table) {
            $this->table = $this::schema_table;
        }
        if (!$this->table) {
            $class_file_name_arr = explode('Model', $this::class);
            array_shift($class_file_name_arr);
            $class_file_name = str_replace('\\', '', implode('', $class_file_name_arr));
            if (str_ends_with($class_file_name, 'Interceptor')) {
                $class_file_name = substr($class_file_name, 0, strpos($class_file_name, 'Interceptor'));
            }
            if (str_ends_with($class_file_name, 'Model')) {
                $class_file_name = substr($class_file_name, 0, strpos($class_file_name, 'Model'));
            }
            $table_name = $class_file_name;
            $this->origin_table_name = $this->_suffix . strtolower(implode('_', w_split_by_capital(lcfirst($table_name))));
            $this->table = $this->origin_table_name;
        }
        if (empty($this->origin_table_name)) {
            $this->origin_table_name = $this->table;
        }
        return $this->table;
    }

    public function getData(string $key = '', $index = null): mixed
    {
        if (empty($key)) {
            if ($data = parent::getData()) {
                return $data;
            }
            return $this->getFetchData();
        }
        return parent::getData($key, $index);
    }

    public function getOriginData(string $key = '', $index = null): mixed
    {
        if (empty($key)) {
            $dataObjectData = $this->getData();
            $data = [];
            if (is_int(array_key_first($dataObjectData)) && ($dataObjectData[0] instanceof DataObject)) {
                foreach ($dataObjectData as $datum) {
                    $data[] = $datum->getData();
                }
                return $data;
            }
            if (empty($data)) {
                if (is_int(array_key_first($this->getFetchData())) && ($this->getFetchData()[0] instanceof DataObject)) {
                    foreach ($this->getFetchData() as $datum) {
                        $data[] = $datum->getData();
                    }
                }
                return $data;
            }
        }
        return parent::getData($key, $index);
    }

    /**
     * @DESC          # 读取表名
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/3 20:14
     * 参数区：
     *
     * @param string $table
     *
     * @return string
     */
    public function getTable(string $table = ''): string
    {
        if (empty($table)) {
            $logical = $this->processTable();
        } else {
            $logical = $table;
            if ($this->_suffix && !str_starts_with($logical, $this->_suffix)) {
                $logical = $this->_suffix . $logical;
            }
        }
        try {
            $connector = $this->getConnection()->getConnector();
            if (method_exists($connector, 'formatTableName')) {
                return $connector->formatTableName($logical);
            }
        } catch (\Throwable) {
            // ignore and fallback
        }
        return $logical;
    }

    public function alias(string $alias): static
    {
        $this->alias = $alias;
        return $this;
    }

    public function getAlias(): string
    {
        return $this->alias;
    }

    /**
     * @DESC          # 读取原始表名
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/3 20:14
     * 参数区：
     * @return string
     */
    public function getOriginTableName(): string
    {
        $this->processTable();
        return $this->origin_table_name;
    }

    /**
     * @DESC         |获取数据库基类
     *
     * 参数区：
     *
     * @param bool $keep_condition
     *
     * @return QueryInterface
     * @throws Exception
     * @throws \ReflectionException
     */
    public function getQuery(bool $keep_condition = true): QueryInterface
    {$query = null;
        // 构建表名，如果设置了别名则一起传入（table() 方法支持 "table_name alias" 格式）
        $tableName = $this->getOriginTableName();
        if ($this->alias) {
            $tableName .= ' ' . $this->alias;
        }
        
        # 如果绑定了查询
        if ($this->_bind_query) {
            if (!$keep_condition) {
                $this->_bind_query->clearQuery();
            }
            $query = $this->_bind_query->table($tableName)->identity($this->_primary_key);
        } elseif ($transactionQuery = TransactionContext::queryForModel($this->getConnection(), $this)) {
            if (!$keep_condition) {
                $transactionQuery->clearQuery();
            }
            $query = $transactionQuery->table($tableName)->identity($this->_primary_key);
        } else {
            if ($this->current_query) {
                if (!$keep_condition) {
                    $this->current_query->clearQuery();
                }
                // 已有 SQL 时直接返回，避免 table()/identity() 在部分适配器下覆盖或清空 fetch_type/sql（链式 insert()->fetch() 必须用同一 query）
                $existingSql = $this->current_query->sql ?? '';
                if ($keep_condition && trim((string)$existingSql) !== '') {
                    $query = $this->current_query;
                } else {
                    $query = $this->current_query->table($tableName)->identity($this->_primary_key);
                }
            } else {
                // 区分是否保持查询
                $connection = $this->getConnection();
                $connector = $connection->getConnector();
                $this->current_query = clone $connector->clearQuery()->table($tableName)->identity($this->_primary_key);
                $query = $this->current_query;
            }
        }
        
        // 确保 query 不为 null
        if (is_null($query)) {
            throw new \Exception(__('无法创建查询对象，数据库连接可能未正确初始化'));
        }
        
        // 联合主键索引对where条件进行排序提升查询速度
        $query->_index_sort_keys = array_unique([$this->_primary_key, ...$this->_unit_primary_keys, ...$this->_index_sort_keys]);
        
        return $query;
    }

    /**
     * @DESC         |获取新的查询构建器 基础表和主键默认为模型表和模型主键 可控制是否全新查询器
     *
     * 参数区：
     *
     * @param bool $really_new
     *
     * @return QueryInterface
     */
    public function newQuery(bool $really_new = true): QueryInterface
    {
        $query = TransactionContext::queryForModel($this->getConnection(), $this)
            ?? clone $this->getConnection()->getConnector();
        $query->clearQuery();
        if ($really_new) {
            $query->table($this->getOriginTableName())->identity($this->_primary_key);
        }
        return $query;
    }

    /**
     * @DESC         |获取数据库基类
     *
     * 参数区：
     *
     * @param QueryInterface $query
     *
     * @return AbstractModel
     */
    public function setQuery(QueryInterface $query): static
    {
        # 如果绑定了查询
        if ($this->_bind_query) {
            $this->_bind_query = $query;
        } else {
            # 必须保存操作后的 query，否则链式 insert()->fetch() 时 fetch 会拿到新 query 导致 fetch_type 丢失
            $this->current_query = $query;
        }
        return $this;
    }

    /**
     * @DESC         |读取当前模型的数据
     * 如果只给一个参数则当做读取主键的值
     * 如果给定一个字段，那么必填第二个参数，当做这个字段的值
     *
     * 参数区：
     *
     * @param int|string $field_or_pk_value 字段或者主键的值
     * @param null $value 字段的值，只读取主键就不填
     * @param bool $forceReload 为 true 时跳过请求内 identity map，强制重新查库
     *
     * @return mixed
     * @throws null
     */
    public function load(int|string $field_or_pk_value, $value = null, bool $forceReload = false): AbstractModel
    {
        $requestId = self::loadIdentityMapRequestId();
        if ($requestId !== null) {
            self::registerLoadIdentityMapCleanup($requestId);
        }
        $cacheKey = static::class . '::' . (is_null($value) ? (string) $field_or_pk_value : $field_or_pk_value . '::' . $value);
        if ($forceReload) {
            self::invalidateLoadIdentityMapEntry($cacheKey);
        } elseif ($requestId !== null && isset(self::$loadIdentityMap[$requestId][$cacheKey])
            && is_array(self::$loadIdentityMap[$requestId][$cacheKey]['data'] ?? null)
            && (self::$loadIdentityMap[$requestId][$cacheKey]['gen'] ?? -1) === LoadIdentityGeneration::current()
        ) {
            // 代数一致才复用：写操作会 bump 代数，使所有 Fiber 共享的旧快照自动失效。
            $this->hydrateFromLoadedRow(self::$loadIdentityMap[$requestId][$cacheKey]['data']);
            return $this;
        }

        $this->load_before();
        $this->clearDataObject();
        $tableName = $this->getOriginTableName();
        $eventNameBefore = $tableName . '_model_load_before';
        $eventNameAfter = $tableName . '_model_load_after';
        $eventData = ['model' => $this, 'field_or_pk_value' => $field_or_pk_value, 'value' => $value];
        $eventManager = $this->getEvenManager();
        if (!empty($eventManager->getEventObservers($eventNameBefore))) {
            $eventManager->dispatch($eventNameBefore, $eventData);
        }
        if (is_null($value)) {
            $data = $this->getQuery()->clearQuery()->where($this->getQuery()->table_alias . '.' . $this->_primary_key, $field_or_pk_value)->find()->fetch();
        } else {
            $data = $this->getQuery()->clearQuery()->where($field_or_pk_value, $value)->find()->fetch();
        }

        if (is_array($data)) {
            $this->setObjectData($data);
            $this->_model_fields_data = $data;
            if ($requestId !== null) {
                self::storeLoadIdentityMapEntry($requestId, $cacheKey, $data);
            }
        }
        if (!empty($eventManager->getEventObservers($eventNameAfter))) {
            $eventManager->dispatch($eventNameAfter, $eventData);
        }
        $this->load_after();
        $this->fetch_after();
        $this->clearQuery();
        return $this;
    }

    /**
     * Hydrate this model from an already-resolved row without querying.
     * Used by request identity map and module-level context/shared-cache hits.
     *
     * @param array<string, mixed> $data
     */
    protected function hydrateFromLoadedRow(array $data, ?string $identityMapKey = null): void
    {
        $this->clearDataObject();
        $this->setObjectData($data);
        $this->_model_fields_data = $data;
        $requestId = self::loadIdentityMapRequestId();
        if ($requestId !== null) {
            self::registerLoadIdentityMapCleanup($requestId);
            if ($identityMapKey !== null && $identityMapKey !== '') {
                self::storeLoadIdentityMapEntry($requestId, $identityMapKey, $data);
            }
        }
        $this->fetch_after();
        // Avoid clearQuery() here: hydration must not open a DB connection just to
        // discard a query builder. Callers that need a clean query call clearQuery().
    }

    private static function loadIdentityMapRequestId(): ?string
    {
        $requestId = RequestContext::getRequestId();
        if (!is_string($requestId) || $requestId === '') {
            return null;
        }

        return $requestId;
    }

    private static function registerLoadIdentityMapCleanup(string $requestId): void
    {
        RequestContext::onCleanup(
            static function () use ($requestId): void {
                unset(self::$loadIdentityMap[$requestId]);
            },
            'AbstractModel::loadIdentityMap:' . \hash('sha256', $requestId),
        );
    }

    private static function invalidateLoadIdentityMapEntry(string $cacheKey): void
    {
        $requestId = self::loadIdentityMapRequestId();
        if ($requestId === null) {
            return;
        }
        unset(self::$loadIdentityMap[$requestId][$cacheKey]);
        if ((self::$loadIdentityMap[$requestId] ?? []) === []) {
            unset(self::$loadIdentityMap[$requestId]);
        }
    }

    /**
     * 写入一条 load 身份映射条目，并携带当前写代数。
     * 同时执行条目上限淘汰：异常路径（Fiber 未触发 cleanup）时也不会无界累积。
     *
     * @param array<string, mixed> $data
     */
    private static function storeLoadIdentityMapEntry(string $requestId, string $cacheKey, array $data): void
    {
        // 桶数上限：正常请求结束时由 RequestContext::onCleanup 清桶，但异常路径
        // （Fiber 未走到 cleanup / 致命错误）会让桶永久驻留，长驻 Worker 下即无界泄漏。
        // 超过上限时淘汰最旧的桶；当前桶永远保留。
        if (!isset(self::$loadIdentityMap[$requestId])
            && \count(self::$loadIdentityMap) >= self::LOAD_IDENTITY_MAX_BUCKETS
        ) {
            $oldestBucket = \array_key_first(self::$loadIdentityMap);
            if ($oldestBucket !== null && $oldestBucket !== $requestId) {
                unset(self::$loadIdentityMap[$oldestBucket]);
            }
        }

        self::$loadIdentityMap[$requestId][$cacheKey] = [
            'data' => $data,
            'gen' => LoadIdentityGeneration::current(),
        ];

        if (\count(self::$loadIdentityMap[$requestId]) > self::LOAD_IDENTITY_MAX_ENTRIES) {
            // 条目上限：淘汰桶内最旧条目。
            $oldestKey = \array_key_first(self::$loadIdentityMap[$requestId]);
            if ($oldestKey !== null && $oldestKey !== $cacheKey) {
                unset(self::$loadIdentityMap[$requestId][$oldestKey]);
            }
        }
    }

    /**
     * 标记发生了写操作：使所有 Fiber 共享的 load 身份映射快照失效。
     *
     * identityMap 的桶键是 request_id，而同一逻辑请求的父子 Fiber 共享同一 request_id
     * （见 RequestContext “shared memo (cross-Fiber)”）。不做写感知时，A Fiber 写库后
     * B Fiber 仍会命中写前快照。此处 bump 后代数不符，读路径自动回落真实查询。
     *
     * 写代数按进程内递增，不做 per-key 精确失效：写少读多，全量失效的实现与验证成本最低。
     */
    public static function bumpLoadIdentityGeneration(): void
    {
        LoadIdentityGeneration::bump();
    }
    /***************便捷查询 开始 *********************/
    //    function all(): mixed
    //    {
    //        return $this->where(1)->select()->fetch();
    //    }
    /***************便捷查询 结束 *********************/
    /**
     * @DESC         |载入前
     *
     * 参数区：
     */
    public function load_before()
    {
    }

    /**
     * @DESC         |载入后
     *
     * 参数区：
     */
    public function load_after()
    {
    }

    /**
     * @DESC          # 更新
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/12/24 2:03
     * 参数区：
     *
     * @param array|string $field
     * @param string $condition_field
     *
     * @return $this
     * @throws Null
     */
    public function update(array|string $field = '', int|string $value_or_condition_field = ''): static
    {
        $query = $this->getQuery();
        if (empty($value_or_condition_field)) {
            $value_or_condition_field = $this->_primary_key;
        }
        if ($field) {
            $query->update($field, $value_or_condition_field);
            $this->setModelData($field);
        } else {
            $update = $this->getModelChangedData();
            # 没有更新则不处理
            if (empty($update)) {
                return $this;
            }
            if (empty($query->wheres) && $id = $this->getData($value_or_condition_field)) {
                $this->getQuery()->where($value_or_condition_field, $id)->update($update, $value_or_condition_field);
            } else {
                $this->getQuery()->update($update, $value_or_condition_field);
            }
        }
        return $this;
    }

    /**
     * @DESC         |保存方法
     *
     * 参数区：
     *
     * @param array|bool|AbstractModel $data
     * @param string|array $sequence
     *
     * @return bool|int
     * @throws Exception
     * @throws \ReflectionException
     */
    public function save(string|array|bool|AbstractModel $data = [], string|array $sequence = ''): bool|int
    {

        if (is_object($data)) {
            $this->setModelData($data->getModelData());
        } elseif (is_bool($data)) {
            $this->force_check_flag = $data;
        } elseif (is_array($data)) {
            $this->setModelData($data);
        } elseif (is_string($data)) {
            $this->force_check_flag = true;
            $sequence = $data;
        }

        # 检测是否检查更新
        if ($sequence) {
            if (is_array($sequence)) {
                $this->force_check_fields = $sequence;
            } else {
                $this->force_check_fields = [$sequence => $sequence];
            }
        } elseif (empty($this->force_check_fields)) {
            if ($this->_primary_key) {
                $this->force_check_fields = [$this->_primary_key];
            }
            if ($this->_unit_primary_keys) {
                $this->force_check_fields = array_unique($this->_unit_primary_keys + $this->force_check_fields);
            }
        }

        # 有要检测更新的字段
        if ($this->force_check_fields) {
            foreach ($this->force_check_fields as $force_check_field) {
                if ($this->getData($force_check_field)) {
                    $this->unique_data[$force_check_field] = $this->getData($force_check_field);
                }
            }
        }


        # 1. 优先检查物理主键
        if ($this->_primary_key && $this->getData($this->_primary_key)) {
            $this->unique_data[$this->_primary_key] = $this->getData($this->_primary_key);
        } 
        # 2. 只有在没有主键的情况下，才检查逻辑上的联合唯一键
        else if ($this->_unit_unique_fields) {
            $all_parts_present = true;
            $temp_unique_data = [];
            foreach ($this->_unit_unique_fields as $field) {
                $val = $this->getData($field);
                if (is_null($val) || $val === '') {
                    $all_parts_present = false;
                    break;
                }
                $temp_unique_data[$field] = $val;
            }
            
            // 只有当联合键的所有组成部分都有值时，才将其视为有效的唯一标识
            if ($all_parts_present) {
                $this->unique_data = array_merge($this->unique_data, $temp_unique_data);
            }
        }

        // 如果强制检测更新，但是没有任何条件则使用联合主键的方式进行条件装配
        if ($this->force_check_flag && empty($this->unique_data)) {
            foreach ($this->_unit_primary_keys as $unit_primary_key) {
                if ($this->getData($unit_primary_key)) {
                    $this->unique_data[$unit_primary_key] = $this->getData($unit_primary_key);
                }
            }
        }
        if ($this->_unit_unique_fields) {
            foreach ($this->_unit_unique_fields as $unit_unique_field) {
                if ($this->getData($unit_unique_field)) {
                    $this->unique_data[$unit_unique_field] = $this->getData($unit_unique_field);
                }
            }
        }
        if ($this->unique_data) {
            $this->force_check_flag = true;
        }
        // 保存前
        $this->save_before();
        // save之前事件
        $model_event_name = str_replace('\\', '_', $this::class);
        $evenData = new DataObject(['model' => &$this]);
        $this->getEvenManager()->dispatch($model_event_name . '_model_save_before', $evenData);

        // setData($primaryKey, $value, true) is an explicit identity opt-in.
        // Preserve falsey-but-valid primary keys (for example Website ID 0)
        // instead of replacing them with an UPDATE affected-row result.
        $preservePrimaryIdentity = $this->_primary_key !== ''
            && array_key_exists($this->_primary_key, $this->unique_data);
        $query = $this->getQuery();
        $transactionStarted = false;
        $save_result = false; // 初始化默认值
        try {
            $query->beginTransaction();
            $transactionStarted = true;
            if ($this->force_check_flag) {
                $save_result = $this->checkUpdateOrInsert();
            } else {
                $save_result = $query->clearQuery()->insert($this->getModelData())->fetch();
            }
            // 确保 save_result 不为 null
            if ($save_result === null) {
                $save_result = false;
            }
            if (!$preservePrimaryIdentity && !$this->getId() && $save_result) {
                $this->setData($this->_primary_key, $save_result);
            }
            $query->commit();

            // load() 会命中静态 identity map；save 落库后必须失效，否则后续 load 读到旧行
            if ($this->_primary_key) {
                $pk = $this->getData($this->_primary_key);
                if ($pk !== null && $pk !== '') {
                    self::invalidateLoadIdentityMapEntry(static::class . '::' . (string)$pk);
                }
            }
        } catch (RollbackOnlyException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            if (!$transactionStarted) {
                throw $exception;
            }
            $prepareSql = $query->getPrepareSql(false);
            $executedSql = $query->getSql();
            // commit/rollback 的物理失败路径可能已经由协调器脱离事务并丢弃坏连接。
            // 仅活动 owner 事务允许再次 rollback，避免在已关闭 Connector 上重新租 PDO。
            $connector = $this->getConnection()->getConnector();
            if (TransactionContext::transactionState($connector) !== null) {
                try {
                    TransactionCoordinator::markQueryRollbackOnly($query, $exception);
                    $query->rollBack();
                } catch (\Throwable $rollbackFailure) {
                    unset($rollbackFailure);
                    if (function_exists('w_log_error')) {
                        w_log_error(
                            '[AbstractModel] transaction_control_failed',
                            ['error_code' => 'model_save_rollback_failed'],
                            'database_transaction',
                        );
                    }
                }
            }
            $msg = __('保存数据出错! ');
            $msg .= __('消息: %{1}', $exception->getMessage()) . PHP_EOL . __('预编译SQL: %{1}', $prepareSql) . PHP_EOL . __('执行SQL: %{1}', $executedSql);
            throw new Exception($msg, 0, $exception);
        } finally {
            $query->clearQuery();
        }

        // save之后事件
        $this->getEvenManager()->dispatch($model_event_name . '_model_save_after', $evenData);

        // 保存后
        $this->save_after();
        // 写成功：让所有 Fiber 共享的 load 身份映射快照失效
        self::bumpLoadIdentityGeneration();
        return $save_result;
    }

    public function save_before()
    {
    }

    public function save_after()
    {
    }

    /**
     * @DESC          # 【强制检测】 true:强制查询数据库，检测数据是否存在 不存在则插入记录 false:检测当前模型是否存在主键，存在则更新，不存在则插入
     *                # 【原因】 如果主键非ID自增键时，因为主键就是数据，无法检测，只能先查询后操作，遇到此类情况时使用此函数
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/14 22:49
     * 参数区：
     *
     * @param bool $force_check_flag
     * @param string|array $check_field
     *
     * @return AbstractModel
     */
    public function forceCheck(bool $force_check_flag = true, string|array $check_field = ''): AbstractModel
    {
        $this->force_check_flag = $force_check_flag;
        if ($check_field) {
            if (is_string($check_field)) {
                $this->force_check_fields[$check_field] = $check_field;
            } else {
                $this->force_check_fields = $check_field;
            }
        } else {
            if ($this->_primary_key) {
                $this->force_check_fields = [$this->_primary_key];
            }
            if ($this->_unit_primary_keys) {
                $this->force_check_fields = array_unique($this->_unit_primary_keys + $this->force_check_fields);
            }
        }
        return $this;
    }

    /**
     * @DESC          # 获取事件管理器
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/8/30 21:12
     * 参数区：
     * @return EventsManager
     * @throws Exception
     * @throws \ReflectionException
     */
    protected function getEvenManager(): EventsManager
    {
        return ObjectManager::getInstance(EventsManager::class);
    }

    /** 供 QueryDelegator 等内部组件使用 */
    public function getProcessTableName(): string
    {
        return $this->processTable();
    }

    /** 供 QueryDelegator 等内部组件使用 */
    public function getEventManager(): EventsManager
    {
        return $this->getEvenManager();
    }

    public function setInsertFlag(bool $v): void
    {
        $this->is_insert = $v;
    }

    public function setFindFieldsValue(string $v): void
    {
        $this->find_fields = $v;
    }

    public function setDeleteFlag(bool $v): void
    {
        $this->is_delete = $v;
    }

    public function getFindFieldsValue(): string
    {
        return $this->find_fields;
    }

    public function getIsInsert(): bool
    {
        return $this->is_insert;
    }

    public function getIsDelete(): bool
    {
        return $this->is_delete;
    }

    public function delete_before()
    {
    }

    public function delete_after()
    {
    }

    public function clearData(bool $with_query = true): static
    {
        $this->items = [];
        $this->_fields = [];
        if ($with_query) {
            $this->_bind_query = null;
            $this->clearQuery();
        }
        $this->_model_fields_data = [];
        $this->resetSaveRuntimeState();
        $this->clearDataObject();
        $this->setFetchData([]);
        return $this;
    }

    public function clear(bool $with_query = true): static
    {
        $this->items = [];
        $this->_fields = [];
        $this->setData([]);
        if ($with_query) {
            $this->_bind_query = null;
            $this->clearQuery();
        }
        $this->_model_fields_data = [];
        $this->_bind_model_fields = [];
        $this->_model_fields = [];
        $this->resetSaveRuntimeState();
        $this->clearDataObject();
        $this->setFetchData([]);
        $this->getQuery()->clear();
        // 检测强制联合模型
        foreach ($this->_force_join_models as $joinData) {
            $this->joinModel(...$joinData);
        }
        return $this;
    }

    private function resetSaveRuntimeState(): void
    {
        $this->force_check_flag = false;
        $this->force_check_fields = [];
        $this->remove_force_check_field = false;
        $this->unique_data = [];
        $this->is_delete = false;
        $this->is_insert = false;
        $this->find_fields = '';
    }

    public function recovery(): static
    {
        $this->clearData();
        $this->setQuery($this->getQuery()->table($this->getOriginTableName())->identity($this->_primary_key));
        return $this;
    }

    /**
     * @DESC         |访问不存在的方法时，默认为查询
     *
     * 参数区：
     *
     * @param $method
     * @param $args
     *
     * @return array|bool|mixed|string|AbstractModel|null
     * @throws \Weline\Framework\Exception\Core
     * @throws \ReflectionException
     */
    public function __call($method, $args)
    {
        // fetchModel 是模型层新增 API（不属于 QueryInterface 的 Query 契约）：
        // 显式对象化，等价于改写前 fetch() 的语义。默认 fetch() 走数组形态。
        if ($method === 'fetchModel' || in_array($method, get_class_methods(QueryInterface::class), true)) {
            return (new \Weline\Framework\Database\Query\QueryDelegator())->delegate($this, $method, $args);
        }
        return parent::__call($method, $args);
    }

    public function setQueryData($query_data)
    {
        $this->_query_data = $query_data;
        return $this;
    }

    public function getQueryData()
    {
        return $this->_query_data;
    }

    public function fetch_before()
    {
    }

    public function fetch_after()
    {
    }

    /**
     * @DESC          # 设置取得的数据
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/22 19:32
     * 参数区：
     *
     * @param AbstractModel[] $value
     */
    public function setFetchData(array $value): self
    {
        $this->_fetch_data = $value;
        $this->setItems($value);
        return $this;
    }

    /**
     * @DESC          # 获取查询数据
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/22 19:32
     * 参数区：
     */
    public function getFetchData(): mixed
    {
        return $this->_fetch_data;
    }

    /**
     * @return \Weline\Framework\Database\Model[]
     */
    public function getItems(): array
    {
        return $this->items;
    }

    public function setItems(array $items): self
    {
        $this->items = [];
        foreach ($items as $item) {
            if ($item instanceof AbstractModel) {
                $model = clone $this;
                $this->addItem($model->addData($item->getData()));
            } else {
                if (is_array($item)) {
                    $model = clone $this;
                    $this->addItem($model->addData($item));
                }
            }
        }
        return $this;
    }

    public function addItem(AbstractModel $item): self
    {
        //        $classRef= ObjectManager::getReflectionInstance($item::class);
        //        $properties         = isset($property_scope) ? $classRef->getProperties($property_scope) : $classRef->getProperties();
        //        # 卸载模型属性
        //        foreach ($properties as $property) {
        //            // 为了兼容反射私有属性
        //            $property->setAccessible(true);
        //            // 当不想获取静态属性时
        //            if ($property->isStatic()) {
        //                continue;
        //            }
        //            if ($property->isPublic()) {
        //                $attr = $property->getName();
        //                unset($item->$attr);
        //            }
        //        }
        //        p((object)$item);
        $this->items[] = $item;
        return $this;
    }

    public function setData($key, $value = null, bool $is_unique = false): static
    {
        if ($is_unique) {
            if (is_string($key)) {
                $this->forceCheck(true, $key);
                $this->unique_data[$key] = $value;
                $this->remove_force_check_field = true;
            } elseif (is_array($key)) {
                foreach ($key as $k => $v) {
                    $this->forceCheck(true, $k);
                    $this->unique_data[$k] = $v;
                }
            }
        }

        $this->set_data_before($key, $value);
        if (is_array($key)) {
            $this->_model_fields_data = $key;
        } else {
            $this->_model_fields_data[$key] = $value;
        }
        parent::setData($key, $value);
        $this->set_data_after($key, $value);

        return $this;
    }

    /**
     * @DESC          # 设置模型字段数据
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2023/5/31 20:27
     * 参数区：
     *
     * @param array $data
     *
     * @return $this
     */
    public function setModelFieldsData(array $data): static
    {
        $modelFields = $this->getModelFields();
        foreach ($data as $key => $value) {
            if (in_array($key, $modelFields)) {
                $this->setData($key, $value);
                $this->_model_fields_data[$key] = $value;
            }
        }
        return $this;
    }

    public function getModelFieldsData(bool $filter_origin_model_data = false): array
    {
        if (!$filter_origin_model_data) {
            return $this->_model_fields_data;
        }
        $modelFields = $this->getModelFields();
        $modelFieldsData = [];
        foreach ($this->_model_fields_data as $key => $value) {
            if (!in_array($key, $modelFields)) {
                $modelFieldsData[$key] = $this->_model_fields_data[$key];
            }
        }
        return $modelFieldsData;
    }

    public function set_data_before(mixed $key, mixed $value = null)
    {
    }

    public function set_data_after(mixed $key, mixed $value = null)
    {
    }


    /**----------参数获取---------------*/

    /**
     * @DESC          # 读取模型的主键字段值
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/8/26 21:54
     * 参数区：
     */
    public function getId(mixed $default = 0)
    {
        if (!$this->_primary_key) {
            if ($this::schema_fields_ID) {
                return $this->getData($this::schema_fields_ID) ?: $default;
            }
            return $default;
        }
        return $this->getData($this->_primary_key) ?: $default;
    }

    /**
     * @DESC          # 设置模型的主键字段值
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/8/26 21:54
     * 参数区：
     */
    public function setId($primary_id): AbstractModel
    {
        return $this->setData($this->_primary_key, $primary_id);
    }

    public function delete(): static
    {
        $this->__call('delete', []);
        $this->fetch();
        // 写成功：让所有 Fiber 共享的 load 身份映射快照失效
        self::bumpLoadIdentityGeneration();
        return $this;
    }

    public function getCreateTime()
    {
        return $this->getData(self::schema_fields_CREATE_TIME);
    }

    public function setCreateTime(string $create_time): static
    {
        return $this->setData(self::schema_fields_CREATE_TIME, $create_time);
    }

    public function getUpdateTime()
    {
        return $this->getData(self::schema_fields_UPDATE_TIME);
    }

    public function setUpdateTime(string $update_time): static
    {
        return $this->setData(self::schema_fields_UPDATE_TIME, $update_time);
    }

    public function getModelFields(bool $remove_primary_key = false, bool $remove_force_check_fields = false): array
    {
        //        if (!$remove_force_check_fields&&$_model_fields=$this->_model_fields) {
        //            return array_unique(array_merge($_model_fields, array_values($this->force_check_fields)));
        //        }
        # 模型字段缓存 可能在命令行模式下会未初始化__init()函数就调用$this->_cache，所以先判断$this->_cache是否存在
        // 字段表只由类常量决定，与店面无关；走无维度键。带店面维度会在拼键时解析页代，
        // 页代又要加载模型 → 本方法，形成无界递归。
        $module__fields_cache_key = $this::class . '_module__fields_cache_key';
        if (PROD && $this->_cache && $_model_fields = $this->_cache->getCustom($module__fields_cache_key)) {
            $this->_model_fields = $_model_fields;
            if (!$remove_force_check_fields) {
                return array_unique(array_merge($_model_fields, array_values($this->force_check_fields)));
            }
            return $_model_fields;
        }
        $objClass = new \ReflectionClass($this::class);
        $arrConst = $objClass->getConstants();
        $_fields = [];
        foreach ($arrConst as $key => $val) {
            if ($val && str_starts_with($key, 'schema_fields_')) {
                $_fields[] = $val;
            }
        }
        if (!$remove_primary_key) {
            $_fields[] = $this->_primary_key;
        }
        $_fields = array_unique($_fields);
        # 是否移除强制检测的字段
        if ($remove_force_check_fields && $this->force_check_flag && $this->force_check_fields) {
            foreach ($_fields as $key => $field) {
                if (in_array($field, $this->force_check_fields)) {
                    unset($_fields[$key]);
                }
            }
        }
        $this->_model_fields = $_fields;
        if (PROD && $this->_cache) {
            $this->_cache->setCustom($module__fields_cache_key, $_fields);
        }
        if (!$remove_force_check_fields) {
            return array_unique(array_merge($_fields, array_values($this->force_check_fields)));
        }
        return $_fields;
    }

    public function bindModelFields(array $fields, string $alias = ''): static
    {
        foreach ($fields as $key => $bind_field) {
            if (in_array($bind_field, $this->_model_fields)) {
                unset($fields[$key]);
            }
        }
        $model_fields = array_merge($fields, $this->_model_fields);
        $model_fields = array_unique($model_fields);
        // 遇到as读取最后一个
        foreach ($model_fields as $key => $model_field) {
            if (str_contains($model_field, 'as')) {
                $model_field = explode('as', $model_field);
                $model_field = trim(array_pop($model_field), ' ');
                if ($alias) {
                    $model_field = ltrim($model_field, $alias . '_');
                };
                $this->_model_fields[$key] = $model_field;
            }
        }
        return $this;
    }

    /**
     * @DESC          # 返回模型数据
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/11/16 17:09
     * 参数区：
     *
     * @param string $field
     *
     * @return array|string
     */
    public function getModelData(string $field = ''): array|string
    {
        if (empty($this->_model_fields_data) && $data = $this->getData()) {
            //            $need_fill_fields = [];
            foreach ($this->getModelFields() as $key => $val) {
                if (isset($data[$val])) {
                    $field_data = $data[$val];
                    # 设置沿用主模型的数据
                    //                if ($val !== $this->_primary_key && $field_data && $datas = $this->getId()) {
                    //                    if (!isset($datas[0][$val])) {
                    //                        foreach ($datas as &$data_val) {
                    //                            $data_val[$val] = $field_data;
                    //                        }
                    //                        $this->setData($this->_primary_key, $datas);
                    //                    }
                    //                }
                    if (($val === $this::schema_fields_CREATE_TIME || $val === $this::schema_fields_UPDATE_TIME) && empty($field_data)) {
                        $field_data = date('Y-m-d H:i:s');
                    }
                    $this->_model_fields_data[$val] = $field_data;
                }
            }
        }
        if ($field && isset($this->_model_fields_data[$field]) && $field_data = $this->_model_fields_data[$field]) {
            return $field_data;
        }
        if ($field) {
            return '';
        }
        return $this->_model_fields_data;
    }

    /**
     * 获取模型变化的数据
     * @param string $field
     * @return array|string
     */
    public function getModelChangedData(string $field = ''): array|string|null
    {
        if ($field) {
            $changed_data = $this->getChangedData();
            if (array_key_exists($field, $changed_data)) {
                return $changed_data[$field];
            } else {
                return '';
            }
        } else {
            $data = $this->getModelData();
            $changed_data = $this->getChangedData();
            $changed_model_data = [];
            foreach ($data as $field => $datum) {
                if (array_key_exists($field, $changed_data)) {
                    $changed_model_data[$field] = $changed_data[$field];
                }
            }
            return $changed_model_data;
        }
    }

    /**
     * @DESC          # 设置模型数据
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/11/16 17:09
     * 参数区：
     *
     * @param array|string $key
     * @param mixed $value
     *
     * @return AbstractModel
     */
    public function setModelData(array|string $key, mixed $value = ''): static
    {
        if (is_array($key)) {
            # 如果Key是批量数据 将主数据对应的 键值对 添加到批量数据中
            if (isset($key[0])) {
                foreach ($key as &$fv) {
                    $common_datas = $this->getData();
                    foreach ($common_datas as $common_key => $common_data) {
                        if (!isset($common_data[$common_key])) {
                            $fv[$common_key] = $common_data;
                        }
                    }
                }
            }
            $this->setData($key);
        } else {
            $this->setData($key, $value);
        }
        $this->_model_fields_data = $this->getModelData();
        return $this;
    }

    /**
     * @DESC          # 设置模型数据
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/11/16 17:09
     * 参数区：
     *
     * @param array|string $key
     *
     * @return AbstractModel
     */
    public function unsetModelData(array|string $key): static
    {
        if (is_array($key)) {
            foreach ($key as $item) {
                unset($this->_model_fields_data[$item]);
            }
        } else {
            unset($this->_model_fields_data[$key]);
        }
        return $this;
    }

    /**
     * @DESC          # 处理分页
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/7/7 22:22
     * 参数区：
     *
     * @param int $page 页码
     * @param int $pageSize 页大小
     * @param array $params 请求参数
     *
     * @return AbstractModel|$this
     * @throws Exception
     * @throws \ReflectionException
     *
     */
    public function pagination(int $page = 0, int $pageSize = 0, array $params = [], int $max_limit = 1000, int $total = 0): AbstractModel|static
    {
        if ($pageSize > $max_limit) {
            throw new Exception(__('分页超过每页限制大小！限制每页大小：%{1}', $max_limit));
        }
        if (empty($page)) {
            $page = ObjectManager::getInstance(Request::class)->getGet('page', 1) ?: 1;
        }
        if (empty($pageSize)) {
            $pageSize = ObjectManager::getInstance(Request::class)->getGet('pageSize', 10) ?: 10;
        }
        if (empty($params)) {
            $params = ObjectManager::getInstance(Request::class)->getGet();
        }
        $this->setQuery($this->getQuery()->pagination($page, $pageSize, $params, $max_limit, $total));
        
        $this->pagination = $this->getQuery()->pagination;
        // CLI/queue must not render pagination jump forms: empty base host yields
        // unsafe actions like http://?page=... and FormRenderer aborts the job.
        if (!\in_array(\PHP_SAPI, ['cli', 'phpdbg'], true)) {
            $this->setData('pagination', $this->getPagination());
        }
        return $this;
    }

    public function getPaginationData(string $url_path = '', string $pagination_style = 'pagination-rounded', bool $use_backend_url = false): array
    {
        # 分页数据存在
        if (isset($this->pagination['lastPage']) && $this->pagination['lastPage'] < 2) {
            $this->pagination['html'] = '';
            return $this->pagination;
        }
        # 分页数据存在
        if (isset($this->pagination['html'])) {
            return $this->pagination;
        }
        $this->pagination['path'] = $url_path;
        # 上一页
        if (($this->pagination['page'] - 1) > 0) {
            $this->pagination['prePage'] = $this->pagination['page'] - 1;
        } else {
            $this->pagination['prePage'] = 0;
        }
        # 下一页
        if ($this->pagination['page'] < $this->pagination['lastPage']) {
            $this->pagination['nextPage'] = $this->pagination['page'] + 1;
        } else {
            $this->pagination['nextPage'] = $this->pagination['lastPage'];
        }
        $hasPrePage = intval($this->pagination['prePage']) !== 0;
        $this->pagination['hasPrePage'] = $hasPrePage;
        $hasNextPage = (intval($this->pagination['page']) < intval($this->pagination['lastPage']));
        $this->pagination['hasNextPage'] = $hasNextPage;
        /**@var Request $request */
        $request = ObjectManager::getInstance(Request::class);
        $this->pagination['lang'] = \Weline\Framework\Env\WelineEnv::getLangLocal();
        $this->pagination['uri'] = $request->getUri();

        # 页码缓存（区分样式与是否强制后台 URL，避免 WLS 下区域判断偶发偏差时命中错误缓存）
        # markup_version=w-pagination.v2：跳转表单同行横排（data-w-width=auto + w-pagination__jump）
        $cache_key = md5(json_encode($this->pagination) . '|' . $pagination_style . '|' . ($use_backend_url ? '1' : '0') . '|w-pagination.v2');
        if ($data = $this->_cache->get($cache_key)) {
            $this->pagination = $data;
            return $data;
        }
        /**@var Url $urlBuilder */
        $urlBuilder = ObjectManager::getInstance(Url::class);
        $params = $this->pagination['params'];
        unset($params['page']);
        unset($params['pageSize']);
        $query_flag = $params ? '&' : '?';
        $queryUrl = $use_backend_url
            ? $urlBuilder->getBackendUrl($url_path, $params)
            : $urlBuilder->getUrl($url_path, $params);
        $prePageName = __('上一页');
        unset($params);
        $prePageDisabledAttrs = $hasPrePage ? '' : " aria-disabled='true' tabindex='-1'";
        $params['page'] = $this->pagination['prePage'];
        $params['pageSize'] = $this->pagination['pageSize'];
        $query = http_build_query($params);
        $prePageUrl = $hasPrePage ? $queryUrl . $query_flag . $query :
            '#';

        $page_list_html = '';
        $page = intval($this->pagination['page']);
        $lastPage = intval($this->pagination['lastPage']);
        $have_after_more = false;
        $have_pre_more = false;
        for ($i = 1; $i <= $lastPage; $i++) {
            if ($i < $page - 3) {
                if (!$have_pre_more) {
                    $page_list_html .= "<li class='w-pagination__item'><span class='w-pagination__link' aria-hidden='true'>...</span></li>";
                    $have_pre_more = true;
                }
                continue;
            }
            $isActivePage = ($page === $i);
            $pageActiveAttr = $isActivePage ? " data-state='active'" : '';
            $pageAriaCurrent = $isActivePage ? " aria-current='page'" : '';
            $params['page'] = $i;
            $params['pageSize'] = $this->pagination['pageSize'];
            $query = http_build_query($params);
            $pageUrl = $queryUrl . $query_flag . $query;
            if ($i > $page + 3) {
                if (!$have_after_more) {
                    $page_list_html .= "<li class='w-pagination__item'><span class='w-pagination__link' aria-hidden='true'>...</span></li>";
                    $have_after_more = true;
                }
                continue;
            }
            $page_list_html .= <<<PAGELISTHTML
<li class='w-pagination__item'{$pageActiveAttr}><a
                    class='w-pagination__link'
                    href='{$pageUrl}'{$pageAriaCurrent}>{$i}</a>
            </li>
PAGELISTHTML;
        }

        $nextPageName = __('下一页');
        $params['page'] = 1;
        $params['pageSize'] = $this->pagination['pageSize'];
        $query = http_build_query($params);
        $firstPageUrl = $queryUrl . $query_flag . $query;
        $firstPageName = __('首页');
        $nextPageDisabledAttrs = $hasNextPage ? '' : " aria-disabled='true' tabindex='-1'";
        $params['page'] = $this->pagination['nextPage'];
        $params['pageSize'] = $this->pagination['pageSize'];
        $query = http_build_query($params);
        $nextPageUrl = $hasNextPage ? $queryUrl . $query_flag . $query : '#';
        $params['page'] = $lastPage;
        $params['pageSize'] = $this->pagination['pageSize'];
        $query = http_build_query($params);
        $lastPageUrl = $queryUrl . $query_flag . $query;
        $lastPageName = __('最后一页');
        $total_page = __('一共 %{1} 页', $lastPage);
        $please_input_page_number = __('请输入页码');
        $turn_to_page = __('跳转页');
        $params['page'] = '';
        $params['pageSize'] = $this->pagination['pageSize'];
        $query = http_build_query($params);
        $form_url = $queryUrl . $query_flag . $query;
        // Jump controls stay on one row with pagination links: .w-input defaults to
        // inline-size:100% and would wrap the submit button under a flex-wrap cluster.
        $paginationJumpFormOpen = FormRenderer::open([
            'action' => $form_url,
            'method' => 'get',
            'class' => 'w-cluster w-pagination__jump',
            'intent' => 'pagination.jump',
            'data-align' => 'center',
            'data-wrap' => 'false',
            'style' => '--w-gap:var(--weline-space-2);',
        ]);
        $paginationJumpFormClose = FormRenderer::close();

        $this->pagination['html'] = <<<PAGINATION
<nav aria-label='Page navigation'>
                            <ul class='w-pagination' data-justify='center'>
                                <li class='w-pagination__item'>
                                    <a class='w-pagination__link'
                                       href='{$firstPageUrl}'>{$firstPageName}</a>
                                </li>
                                <li class='w-pagination__item'>
                                    <a class='w-pagination__link'
                                       href='{$prePageUrl}'{$prePageDisabledAttrs}>{$prePageName}</a>
                                </li>
                                {$page_list_html}
                                <li class='w-pagination__item'>
                                    <a class='w-pagination__link'
                                       href='{$nextPageUrl}'{$nextPageDisabledAttrs}>{$nextPageName}</a>
                                </li>
                                <li class='w-pagination__item'>
                                    <a class='w-pagination__link'
                                       href='{$lastPageUrl}'>{$lastPageName}</a>
                                </li>
                                <li class='w-pagination__item'>
                                    <span class='w-pagination__link' aria-disabled='true'>{$total_page}</span>
                                </li>
                                <li class='w-pagination__item'>
                                      {$paginationJumpFormOpen}
                                        <input type="text" class="w-input" data-size="sm" data-w-width="auto" name="page" placeholder="{$please_input_page_number}" inputmode="numeric" autocomplete="off" aria-label="{$please_input_page_number}">
                                        <button type="submit" class="w-button" data-tone="primary" data-size="sm">{$turn_to_page}</button>
                                      {$paginationJumpFormClose}
                                </li>
                            </ul>
                        </nav>
PAGINATION;
        # 页码缓存
        $this->_cache->set($cache_key, $this->pagination);
        return $this->pagination;
    }

    /**
     * Return transport-safe pagination state without rendering framework HTML.
     *
     * UI consumers own their markup and URLs. Keeping this method free of CSS
     * classes lets Weline UI components consume pagination without inheriting a
     * vendor-specific renderer.
     *
     * @return array{
     *     page:int,
     *     pageSize:int,
     *     totalSize:int,
     *     lastPage:int,
     *     previousPage:int,
     *     nextPage:int,
     *     hasPreviousPage:bool,
     *     hasNextPage:bool,
     *     params:array<string,mixed>
     * }
     */
    public function getPaginationState(): array
    {
        $page = max(1, (int)($this->pagination['page'] ?? 1));
        $pageSize = max(1, (int)($this->pagination['pageSize'] ?? 20));
        $totalSize = max(0, (int)($this->pagination['totalSize'] ?? 0));
        $lastPage = max(0, (int)($this->pagination['lastPage'] ?? 0));

        return [
            'page' => $page,
            'pageSize' => $pageSize,
            'totalSize' => $totalSize,
            'lastPage' => $lastPage,
            'previousPage' => max(1, $page - 1),
            'nextPage' => $lastPage > 0 ? min($lastPage, $page + 1) : 1,
            'hasPreviousPage' => $page > 1,
            'hasNextPage' => $lastPage > 0 && $page < $lastPage,
            'params' => is_array($this->pagination['params'] ?? null)
                ? $this->pagination['params']
                : [],
        ];
    }

    public function getPagination(string $pagination_style = 'pagination-rounded', string $url_path = '', bool $use_backend_url = false): string
    {
        return $this->getPaginationData($url_path, $pagination_style, $use_backend_url)['html'] ?? '';
    }

    /**----------链接查询--------------*/

    public function bindQuery(QueryInterface &$query): static
    {
        $query->_index_sort_keys = array_unique([...$query->_index_sort_keys, ...$this->_unit_primary_keys, ...$this->_index_sort_keys]);
        $this->_bind_query = $query;
        return $this;
    }

    public function clearJoin()
    {
        $this->_bind_model_fields = [];
    }

    public function joinModel(AbstractModel|string $model, string $alias = '', $condition = '', $type = 'LEFT', string $fields = '*'): AbstractModel
    {
        // init方法调用的join常驻
        $trace = debug_backtrace();
        $caller = $trace[1];
        if ($caller['function'] === '__init') {
            $this->_force_join_models[is_string($model) ?: $model::class] = func_get_args();
        }
        // 查询处理
        $query = $this->getQuery();
        if (is_string($model)) {
            /**@var Model $model */
            $model = ObjectManager::getInstance($model);
            // 绑定到当前查询（共享同一个 Query 对象）
            $model->bindQuery($query);
            // 注意：不再在这里调用 $model->alias($alias)
            // 主表别名始终保留为 main_table，关联表别名由 join() 中的 $alias 控制
        }

        # 自动设置条件
        $model_table = $model->getTable();
        if (empty($condition)) {
            $condition = "`{$model->getQuery()->table_alias}`.`{$model->getIdField()}`=`{$alias}`.`{$model->getIdField()}`";
        }
        if (empty($this->_join_model_fields)) {
            $this->_join_model_fields = $this->getModelFields();
        }

        if ($fields === '*') {
            $model_fields = '';
            foreach ($model->getModelFields() as $modelField) {
                if (in_array($modelField, $this->_join_model_fields) or str_contains($query->fields, $modelField)) {
                    $model_fields .= "`$alias`.$modelField as {$alias}_{$modelField},";
                    $this->_bind_model_fields["`$alias`" . $modelField] = "`$alias`.$modelField as {$alias}_{$modelField}";
                    $model->_bind_model_fields["`$alias`" . $modelField] = "`$alias`.$modelField as {$alias}_{$modelField}";
                } else {
                    $this->_bind_model_fields["`$alias`" . $modelField] = "`$alias`.$modelField";
                    $model->_bind_model_fields["`$alias`" . $modelField] = "`$alias`.$modelField";
                    $model_fields .= "`$alias`.$modelField,";
                }
            }
            $model_fields = rtrim($model_fields, ',');
            $this->bindModelFields(SelectFieldListSplitter::split($model_fields), $alias);

            if ($this->_bind_model_fields) {
                $model_fields .= ',' . (implode(',', $this->_bind_model_fields));
            }

            $query->fields($query->fields . ',' . $model_fields);
        } else {
            $this->bindModelFields(SelectFieldListSplitter::split($fields), $alias);
            $query->fields($query->fields . ',' . $fields);
        }
        $query->join($model_table . ($alias ? " `{$alias}`" : ''), $condition, $type);
        return $this->bindQuery($query);
    }


    /**缓存控制*/

    public function useCache(bool $cache = true)
    {
        $this->use_cache = $cache;
        return $this;
    }

    public function getCache(string $key)
    {
        if ($this->use_cache) {
            return $this->_cache->get($key);
        }
        return null;
    }

    public function setCache(string $key, mixed $value, $duration = 1800)
    {
        return $this->_cache->set($key, $value, $duration);
    }

    /**
     * @DESC          # 方法描述
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/10/9 21:14
     * 参数区：
     * @return mixed
     * @throws Exception
     * @throws \ReflectionException
     */
    private function checkUpdateOrInsert(): mixed
    {
        if ($this->unique_data) {
            // 必须 clearQuery() 清理 load()/find() 等操作残留的 WHERE 条件，否则条件叠加可能导致查不到记录
            $check_result = $this->getQuery()->clearQuery()->where($this->unique_data)->find()->fetchArray() ?? [];
        } else {
            $check_result = $this->unique_data;
        }
        
        // 🔧 修复：如果 unique_data 中没有主键，但数据中包含主键，也应该检查主键是否存在
        // 避免主键冲突（例如：只检查 code 字段，但 eav_entity_id 已存在的情况）
        // 注意：不能使用 reset()，因为 Query::reset() 会把 table 清空，导致“没有指定table表名！”错误
        $hasCompleteCompositeIdentity = !empty($this->_unit_primary_keys)
            && count(array_intersect($this->_unit_primary_keys, array_keys($this->unique_data))) === count($this->_unit_primary_keys);
        if (empty($check_result) && !$hasCompleteCompositeIdentity && $this->_primary_key && $this->getData($this->_primary_key)) {
            $primaryKeyValue = $this->getData($this->_primary_key);
            // 使用 getQuery(false) + clearQuery() 清理查询条件，但保留表名和连接信息
            $primaryKeyCheck = $this->getQuery(false)
                ->clearQuery()
                ->where($this->_primary_key, $primaryKeyValue)
                ->find()
                ->fetchArray() ?? [];
            if (!empty($primaryKeyCheck) && isset($primaryKeyCheck[$this->_primary_key])) {
                // 主键已存在，使用主键查询结果
                $check_result = $primaryKeyCheck;
                // 将主键添加到 unique_data 中，以便后续更新使用
                if (empty($this->unique_data)) {
                    $this->unique_data = [];
                }
                $this->unique_data[$this->_primary_key] = $primaryKeyValue;
            }
        }

        # 存在更新
        if (isset($check_result[$this->_primary_key])) {
            # 新增更新依赖主键
            $this->setId($check_result[$this->_primary_key]);
            $is_addition_identity = false;
            if (!array_key_exists($this->_primary_key, $this->unique_data)) {
                $this->unique_data[$this->_primary_key] = $check_result[$this->_primary_key];
                $is_addition_identity = true;
            }
            # 获取变更数据
            $data = $this->getModelChangedData();
            if (!$data) {
                return $check_result[$this->_primary_key];
            }
            # 出去条件中的唯一值
            foreach ($this->unique_data as $f => $v) {
                if (isset($data[$f])) {
                    unset($data[$f]);
                }
            }

            # 条件中有主键时，去除主键
            if ($this->force_check_fields and !in_array($this->_primary_key, $this->force_check_fields)) {
                unset($data[$this->_primary_key]);
            }
            if (empty($data)) {
                return $check_result[$this->_primary_key];
            }

            // clearQuery() 清理查询条件后再 update，避免条件叠加
            $query = $this->getQuery()->clearQuery();
            if ($this->_primary_key && $query->identity_field !== $this->_primary_key) {
                $query->identity($this->_primary_key);
            }
            
            $save_result = $query
                ->where($this->unique_data)
                ->update($data, $this->_primary_key)
                ->fetch();
            if ($is_addition_identity) {
                unset($this->unique_data[$this->_primary_key]);
                $data[$this->_primary_key] = $check_result[$this->_primary_key];
            }
            # 按字段合并回写，禁止 setData(array) 整表覆盖：
            # 否则 getModelChangedData() 只含变更列时会抹掉未改字段（如 Website code），
            # 后续 getCode()/ScopeIdentity 读到空串 →「网站身份无效」。
            foreach ($data as $field => $value) {
                $this->setData((string)$field, $value);
            }

        } else {
            $unique_fields = array_keys($this->unique_data);
            $this->_unit_primary_keys = array_unique(array_merge($this->_unit_primary_keys, $unique_fields));
            
            // 🔧 修复：如果数据包含主键，也应该将主键加入到冲突检测字段中
            $conflictFields = $this->unique_data ? array_keys($this->unique_data) : $this->_unit_primary_keys;
            if ($this->_primary_key && $this->getData($this->_primary_key) && !in_array($this->_primary_key, $conflictFields, true)) {
                $conflictFields[] = $this->_primary_key;
            }
            
            // clearQuery() 清理查询条件后再 insert，避免条件叠加
            $save_result = $this->getQuery()->clearQuery()
                ->insert($this->getModelData(), $conflictFields)
                ->fetch();
            $this->setId($save_result);
        }
        return $save_result;
    }

}
