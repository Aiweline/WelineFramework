<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 智能体集成配置（键值）：gitlab / ego_browser / chrome_sync 等外部系统连接参数
 */
#[Table(comment: '智能体集成配置表')]
#[Index(name: 'idx_integration_key', columns: ['integration_key'], type: 'UNIQUE')]
class AgentIntegration extends Model
{
    public const schema_table = 'weline_agent_integration';
    public const schema_primary_key = 'integration_id';

    public array $_unit_primary_keys = ['integration_id'];
    public array $_index_sort_keys = ['integration_id', 'integration_key'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '集成ID')]
    public const schema_fields_INTEGRATION_ID = 'integration_id';

    #[Col('varchar', 64, nullable: false, comment: '集成键：gitlab / ego_browser / chrome_sync ...')]
    public const schema_fields_INTEGRATION_KEY = 'integration_key';

    #[Col('varchar', 191, nullable: false, comment: '集成名称')]
    public const schema_fields_NAME = 'name';

    #[Col('varchar', 16, nullable: false, default: 'active', comment: 'active/disabled')]
    public const schema_fields_STATUS = 'status';

    #[Col('mediumtext', comment: '集成配置 JSON')]
    public const schema_fields_CONFIG_JSON = 'config_json';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_TIME = 'created_time';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_TIME = 'updated_time';

    public const KEY_GITLAB = 'gitlab';
    public const KEY_EGO_BROWSER = 'ego_browser';
    public const KEY_CHROME_SYNC = 'chrome_sync';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISABLED = 'disabled';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_INTEGRATION_ID;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        $raw = $this->getData(self::schema_fields_CONFIG_JSON);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($raw) ? $raw : [];
    }

    public function save_before(): void
    {
        parent::save_before();
        $now = time();
        if (!$this->getId()) {
            $this->setData(self::schema_fields_CREATED_TIME, $now);
        }
        $this->setData(self::schema_fields_UPDATED_TIME, $now);

        $config = $this->getData(self::schema_fields_CONFIG_JSON);
        if (is_array($config)) {
            $this->setData(self::schema_fields_CONFIG_JSON, json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
}
