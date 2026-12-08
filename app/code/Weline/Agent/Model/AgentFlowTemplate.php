<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 流程模板模型
 *
 * 存储系统/组织/项目级流程模板，支持继承生成 AgentFlow 实例。
 * template_json 包含：nodes/edges/roles/vars/params/applies_when 等声明式结构。
 */
#[Table(comment: '智能体流程模板表')]
#[Index(name: 'idx_tpl_code', columns: ['code'], type: 'UNIQUE')]
#[Index(name: 'idx_tpl_layer', columns: ['layer', 'status'])]
class AgentFlowTemplate extends Model
{
    public const schema_table = 'weline_agent_flow_template';
    public const schema_primary_key = 'template_id';

    public array $_unit_primary_keys = ['template_id'];
    public array $_index_sort_keys = ['template_id', 'code', 'layer'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '模板ID')]
    public const schema_fields_TEMPLATE_ID = 'template_id';

    #[Col('varchar', 100, nullable: false, comment: '模板代码（唯一）')]
    public const schema_fields_CODE = 'code';

    #[Col('varchar', 255, nullable: false, comment: '模板名称')]
    public const schema_fields_NAME = 'name';

    #[Col('text', comment: '模板描述')]
    public const schema_fields_DESCRIPTION = 'description';

    #[Col('mediumtext', nullable: false, comment: '模板 JSON：流程骨架/角色/技能/变量/推荐条件')]
    public const schema_fields_TEMPLATE_JSON = 'template_json';

    #[Col('varchar', 16, nullable: false, default: 'system', comment: 'system/org/project')]
    public const schema_fields_LAYER = 'layer';

    #[Col('varchar', 100, nullable: false, default: 'weline', comment: '归属组织')]
    public const schema_fields_OWNER_ORG = 'owner_org';

    #[Col('int', nullable: false, default: 1, comment: '版本号')]
    public const schema_fields_VERSION = 'version';

    #[Col('varchar', 16, nullable: false, default: 'active', comment: 'active/disabled')]
    public const schema_fields_STATUS = 'status';

    #[Col('tinyint', nullable: false, default: 0, comment: '是否系统模板（1=框架内置，不可改）')]
    public const schema_fields_IS_SYSTEM = 'is_system';

    #[Col('varchar', 100, nullable: true, comment: '来源 OPC tpl_id（如 marketing-cycle）')]
    public const schema_fields_SOURCE_OPC_TPL = 'source_opc_tpl';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    public const LAYER_SYSTEM = 'system';
    public const LAYER_ORG = 'org';
    public const LAYER_PROJECT = 'project';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISABLED = 'disabled';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_primary_key;
    }

    /** @return array<string,mixed> */
    public function getTemplateJson(): array
    {
        $raw = $this->getData(self::schema_fields_TEMPLATE_JSON);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($raw) ? $raw : [];
    }

    /** @param array<string,mixed> $json */
    public function setTemplateJson(array $json): self
    {
        return $this->setData(self::schema_fields_TEMPLATE_JSON, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function isSystem(): bool
    {
        return (int) $this->getData(self::schema_fields_IS_SYSTEM) === 1;
    }

    public function isActive(): bool
    {
        return $this->getData(self::schema_fields_STATUS) === self::STATUS_ACTIVE;
    }

    public function save_before(): void
    {
        $now = time();
        if (!$this->getId()) {
            $this->setData(self::schema_fields_CREATED_AT, $now);
        }
        $this->setData(self::schema_fields_UPDATED_AT, $now);

        $json = $this->getData(self::schema_fields_TEMPLATE_JSON);
        if (is_array($json)) {
            $this->setData(self::schema_fields_TEMPLATE_JSON, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        parent::save_before();
    }
}
