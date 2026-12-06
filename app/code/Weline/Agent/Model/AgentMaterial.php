<?php

declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 智能体资料：组织级/项目级两级资料管理。
 * project_id=0 表示组织级资料；>0 表示项目级资料。
 */
#[Table(comment: '智能体资料表')]
#[Index(name: 'idx_agent_material_key', columns: ['material_key'], type: 'UNIQUE')]
#[Index(name: 'idx_agent_material_project', columns: ['project_id', 'status'])]
class AgentMaterial extends Model
{
    public const schema_table = 'weline_agent_material';
    public const schema_primary_key = 'material_id';

    public array $_unit_primary_keys = ['material_id'];
    public array $_index_sort_keys = ['material_id', 'project_id', 'material_key', 'status'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '资料ID')]
    public const schema_fields_MATERIAL_ID = 'material_id';

    #[Col('int', nullable: false, default: 0, comment: '项目ID；0=组织级资料，>0=项目级资料')]
    public const schema_fields_PROJECT_ID = 'project_id';

    #[Col('varchar', 128, nullable: false, comment: '资料键（@资料引用用，字母数字下划线中划线）')]
    public const schema_fields_MATERIAL_KEY = 'material_key';

    #[Col('varchar', 191, nullable: false, comment: '资料标题')]
    public const schema_fields_TITLE = 'title';

    #[Col('varchar', 16, nullable: false, default: 'text', comment: 'text/file/link/data')]
    public const schema_fields_TYPE = 'type';

    #[Col('mediumtext', comment: '资料正文/摘要')]
    public const schema_fields_CONTENT = 'content';

    #[Col('varchar', 512, comment: '文件资料路径（可为项目外只读授权路径）')]
    public const schema_fields_PATH = 'path';

    #[Col('varchar', 512, comment: '链接资料 URL')]
    public const schema_fields_URL = 'url';

    #[Col('varchar', 16, nullable: false, default: 'active', comment: 'active/archived')]
    public const schema_fields_STATUS = 'status';

    #[Col('mediumtext', comment: '扩展元数据 JSON')]
    public const schema_fields_META_JSON = 'meta_json';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_TIME = 'created_time';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATE_TIME = 'update_time';

    public const TYPE_TEXT = 'text';
    public const TYPE_FILE = 'file';
    public const TYPE_LINK = 'link';
    public const TYPE_DATA = 'data';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_ARCHIVED = 'archived';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_MATERIAL_ID;
    }

    public function save_before(): void
    {
        parent::save_before();
        $now = time();
        if (!$this->getId()) {
            $this->setData(self::schema_fields_CREATED_TIME, $now);
        }
        $this->setData(self::schema_fields_UPDATE_TIME, $now);
        if (is_array($this->getData(self::schema_fields_META_JSON))) {
            $this->setData(self::schema_fields_META_JSON, json_encode($this->getData(self::schema_fields_META_JSON), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
}
