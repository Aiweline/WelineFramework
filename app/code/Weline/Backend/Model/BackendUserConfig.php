<?php
declare(strict_types=1);
/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */
namespace Weline\Backend\Model;
use Weline\Framework\Session\Auth\AuthenticatedSessionInterface;
use Weline\Framework\Session\SessionFactory;
use Weline\Framework\App\Env;
use Weline\Framework\Database\AbstractModel;
use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RuntimeProviderResolution;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Framework\Session\Auth\Device\AuthenticatedDeviceRegistryInterface;
#[Table(comment: '后台用户配置表')]
#[Index(name: 'idx_user_key', columns: ['user_id', 'key'], type: 'UNIQUE', comment: '管理员配置唯一索引')]
#[Index(name: 'idx_module', columns: ['module'], comment: '模组索引')]
#[Index(name: 'idx_name', columns: ['name'], comment: '配置名')]
#[Index(name: 'idx_id', columns: ['id'], comment: 'Legacy surrogate id（MySQL AUTO_INCREMENT 须有索引）')]
class BackendUserConfig extends Model
{
    /** Natural key matches physical UNIQUE `idx_user_key`; legacy `id` is non-PK surrogate. */
    public const schema_primary_keys = ['user_id', 'key'];
    /** MySQL STRICT：非主键 id 插入省略时须 AUTO_INCREMENT + 索引（见 idx_id）。 */
    #[Col('int', 0, nullable: false, autoIncrement: true, comment: 'Legacy surrogate id (not PRIMARY)')]
    public const schema_fields_ID = 'id';
    #[Col('int', 0, nullable: false, default: 0, comment: '管理员ID')]
    public const schema_fields_user_id = 'user_id';
    #[Col('text', comment: '配置信息')]
    public const schema_fields_value = 'value';
    #[Col('varchar', 50, nullable: false, comment: '配置key')]
    public const schema_fields_key = 'key';
    #[Col('varchar', 255, nullable: false, comment: '模组')]
    public const schema_fields_module = 'module';
    #[Col('varchar', 255, nullable: false, comment: '配置名')]
    public const schema_fields_name = 'name';
    private array $config = [];
    private array $default_config = [];
    public array $_index_sort_keys = [self::schema_fields_ID, self::schema_fields_user_id, self::schema_fields_key, self::schema_fields_name, self::schema_fields_module];
    public array $_unit_primary_keys = [self::schema_fields_user_id, self::schema_fields_key];
    public function getCurrentUserId(): int
    {
        try {
            /**@var AuthenticatedSessionInterface $userSession */
            $userSession = SessionFactory::getInstance()->createBackendSession();
            $userId = (int)($userSession->getUserId() ?? 0);
            if ($userId > 0) {
                return $userId;
            }

            $loginUser = $userSession->getLoginUser();
            if (\is_object($loginUser) && \method_exists($loginUser, 'getId')) {
                $userId = (int)$loginUser->getId();
                if ($userId > 0) {
                    return $userId;
                }
            }

            // sess_id is a pre-device-registry compatibility lookup. When the
            // registry is configured, a missing authenticated identity may
            // mean that this exact device was revoked and must stay anonymous.
            if (!$this->legacySessionLookupAllowed()) {
                return 0;
            }

            $sessionId = \trim((string)$userSession->getId());
            if ($sessionId === '') {
                $sessionId = $this->resolveSessionIdFromCookie();
            }
            if ($sessionId === '') {
                return 0;
            }

            /** @var BackendUser $backendUser */
            $backendUser = ObjectManager::getInstance(BackendUser::class);
            $row = $backendUser->clear()
                ->where(BackendUser::schema_fields_sess_id, $sessionId)
                ->find()
                ->fetchArray();
            return (int)($row[BackendUser::schema_fields_ID] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function legacySessionLookupAllowed(): bool
    {
        try {
            $resolution = ObjectManager::getInstance(RuntimeProviderResolver::class)
                ->resolveDetailed(AuthenticatedDeviceRegistryInterface::class);
            return $resolution->status === RuntimeProviderResolution::NOT_CONFIGURED;
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveSessionIdFromCookie(): string
    {
        return \Weline\Framework\Session\SessionIdResolver::fromCurrentRequest();
    }

    private function isCommandLineConfigContext(): bool
    {
        if (!CLI) {
            return false;
        }

        if ($this->resolveSessionIdFromCookie() !== '') {
            return false;
        }

        $serverKeys = [
            'REQUEST_METHOD',
            'REQUEST_URI',
            'HTTP_HOST',
            'SERVER_NAME',
            'WELINE_AREA',
            'WELINE_AREA_ROUTE',
        ];

        foreach ($serverKeys as $key) {
            $serverValue = (string)\Weline\Framework\Env\WelineEnv::serverOrGlobal($key, '');
            if ($serverValue !== '') {
                return false;
            }

            if (\class_exists(\Weline\Framework\Env\WelineEnv::class)) {
                $envValue = (string)\Weline\Framework\Env\WelineEnv::server($key, '');
                if ($envValue !== '') {
                    return false;
                }
            }
        }

        return true;
    }
/** 返回配置
     * @param string $key
     * @param bool $real
     * @return string
     */
    public function getConfig(string $key, string $module = '', string $name = '', bool $real = false): string
    {
        if ($this->isCommandLineConfigContext()) {
            return $this->getDefaultConfig($key);
        }
        if ($real) {
            $userId = $this->getCurrentUserId();
            return $this->clear()->where(self::schema_fields_user_id, $userId)
                ->where(self::schema_fields_key, $key)
                ->find()
                ->fetchArray()['value'] ?? '';
        }
        $self_config_key = self::key($key, $module, $name);
        if (isset($this->config[$self_config_key])) {
            return $this->config[$self_config_key];
        }
        # 读取用户全部配置
        $userId = $this->getCurrentUserId();
        $this->reset()
            ->where(self::schema_fields_user_id, $userId)
            ->where(self::schema_fields_key, $key);
        if ($module) {
            $this->where(self::schema_fields_module, $module);
        }
        if ($name) {
            $this->where(self::schema_fields_name, $name);
        }
        $config = $this
            ->find()
            ->fetchArray();
        $this->config[$self_config_key] = $config['value'] ?? '';
        return $this->config[$self_config_key];
    }
    public function getDefaultConfig(string $key): string
    {
        if (isset($this->default_config[$key])) {
            return $this->default_config[$key];
        }
        # 读取默认配置
        try {
            $config = $this->clear()
                ->where(self::schema_fields_user_id, 0)
                ->find()
                ->fetchArray();
        } catch (\Throwable $e) {
            $config = null;
        }
        $this->default_config[$key] = $config['value'] ?? '';
        return $this->default_config[$key];
    }
    /**
     * 设置用户配置
     * @param string $key
     * @param string $value
     * @param string $module
     * @param string $name
     * @param bool $check
     * @return bool
     * @throws \Exception
     */
    public function setConfig(string $key, string $value, string $module, string $name, $check = true): bool
    {
        $this->config[self::key($key, $module, $name)] = $value;
        if ($this->isCommandLineConfigContext()) {
            return $this->setDefaultConfig($key, $value, $module, $name);
        }
        if ($check) {
            # 检测模组
            $moduleInfo = Env::getInstance()->getModuleInfo($module);
            if (!$moduleInfo) {
                if (DEV) {
                    throw new \Exception('找不到模组' . $module);
                }
                return false;
            }
        }
        # 设置用户配置
        $userId = $this->getCurrentUserId();
        if ($userId <= 0) {
            return false;
        }
        return (bool)$this->clear()
            ->setData(self::schema_fields_key, $key, true)
            ->setData(self::schema_fields_value, $value)
            ->setData(self::schema_fields_user_id, $userId, true)
            // 仅 user_id + key 是真实唯一键；module/name 只是普通更新字段，不能参与 PG 的 ON CONFLICT
            ->setData(self::schema_fields_module, $module)
            ->setData(self::schema_fields_name, $name)
            ->save(true);
    }
    private static function key(string $key, string $module = '', string $name = ''): string
    {
        return ($module ? $module . '::' : '') . ($name ? $name . '::' : '') . $key;
    }
    /**
     * 设置默认配置
     * @param string $key
     * @param string $value
     * @param string $module
     * @param string $name
     * @param bool $check
     * @return bool|int
     * @throws \Exception
     */
    public function setDefaultConfig(string $key, string $value, string $module, string $name, $check = true): bool|int
    {
        if ($check) {
            # 检测模组
            $moduleInfo = Env::getInstance()->getModuleInfo($module);
            if (!$moduleInfo) {
                if (DEV) {
                    throw new \Exception(__('找不到模组: %{1}', $module));
                }
                return false;
            }
        }
        # 设置默认配置
        return (bool)$this->clear()
            ->setData(self::schema_fields_key, $key, true)
            ->setData(self::schema_fields_value, $value)
            ->setData(self::schema_fields_user_id, 0, true)
            // 仅 user_id + key 是真实唯一键；module/name 只是普通更新字段，不能参与 PG 的 ON CONFLICT
            ->setData(self::schema_fields_module, $module)
            ->setData(self::schema_fields_name, $name)
            ->save(true);
    }
    public function save(string|array|bool|AbstractModel $data = [], string|array|null $sequence = ''): bool|int
    {
        $this->forceCheck();
        return parent::save($data, $sequence);
    }

    public function save_before(): void
    {
        parent::save_before();
        $this->ensureSqliteSurrogateId();
    }

    /**
     * SQLite 无法表达「非主键 AUTO_INCREMENT」：物理列保持 int NOT NULL 且无默认值
     * （SchemaDiffEngine 按等价容忍该抑制），因此 sqlite 写入必须显式携带 id。
     * 仅在数据未提供时补 MAX(id)+1，与 AUTO_INCREMENT 语义对齐；id 为遗留代理列，
     * 无唯一约束，更新路径复用该值不影响 (user_id, key) 自然键。
     */
    private function ensureSqliteSurrogateId(): void
    {
        $current = $this->getData(self::schema_fields_ID);
        if ($current !== null && $current !== '') {
            return;
        }
        $next = $this->nextSqliteSurrogateId();
        if ($next !== null) {
            $this->setData(self::schema_fields_ID, $next);
        }
    }

    /**
     * SQLite 下为遗留代理列 id 生成下一个值；非 sqlite 返回 null（交给方言自增）。
     * 供绕过 save() 的直接 insert 路径（BackendUserConfigStore）复用。
     */
    public function nextSqliteSurrogateId(): ?int
    {
        if (!$this->isSqliteConnection()) {
            return null;
        }
        $probe = clone $this;
        $probe->clearData();
        $row = $probe->getQuery()->clearQuery()
            ->fields([self::schema_fields_ID . '_next' => 'MAX(' . self::schema_fields_ID . ')'])
            ->find()
            ->fetchArray();
        return (int)($row[self::schema_fields_ID . '_next'] ?? 0) + 1;
    }

    private function isSqliteConnection(): bool
    {
        return strtolower((string)$this->getConnection()
            ->getConnector()->getConfigProvider()->getDbType()) === 'sqlite';
    }
}
