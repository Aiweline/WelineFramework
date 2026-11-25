<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 项目交付物台账：流程/任务产出最终管理表单
 */
#[Table(comment: '智能体交付物表')]
#[Index(name: 'idx_deliverable_project', columns: ['project_id', 'status'])]
#[Index(name: 'idx_deliverable_ref', columns: ['ref_type', 'ref_id'])]
#[Index(name: 'idx_deliverable_origin', columns: ['origin_type', 'origin_deleted_at'])]
class AgentDeliverable extends Model
{
    public const schema_table = 'weline_agent_deliverable';
    public const schema_primary_key = 'deliverable_id';

    public array $_unit_primary_keys = ['deliverable_id'];
    public array $_index_sort_keys = ['deliverable_id', 'project_id', 'status'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '交付物ID')]
    public const schema_fields_DELIVERABLE_ID = 'deliverable_id';

    #[Col('int', nullable: false, comment: '所属项目ID')]
    public const schema_fields_PROJECT_ID = 'project_id';

    #[Col('varchar', 191, nullable: false, comment: '交付物名称')]
    public const schema_fields_NAME = 'name';

    #[Col('varchar', 32, nullable: false, default: 'document', comment: '类型：document/code/site/page/report/data/artifact')]
    public const schema_fields_TYPE = 'type';

    #[Col('varchar', 16, nullable: false, default: 'draft', comment: '状态：draft/review/approved/published/archived')]
    public const schema_fields_STATUS = 'status';

    #[Col('varchar', 32, nullable: false, default: 'node', comment: '来源：node=流程节点 / task=团队任务 / manual=手工')]
    public const schema_fields_REF_TYPE = 'ref_type';

    #[Col('varchar', 64, comment: '来源引用：flow_run_id:node_key / task_id')]
    public const schema_fields_REF_ID = 'ref_id';

    #[Col('varchar', 32, comment: '版本号（v1/v2...）')]
    public const schema_fields_VERSION = 'version';

    #[Col('varchar', 512, comment: '访问链接（站点 URL / 仓库文件 / 附件）')]
    public const schema_fields_URL = 'url';

    #[Col('varchar', 512, comment: '仓库内路径（workdir 相对路径）')]
    public const schema_fields_PATH = 'path';

    #[Col('mediumtext', comment: '内容/摘要')]
    public const schema_fields_CONTENT = 'content';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_TIME = 'created_time';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_TIME = 'updated_time';

    #[Col('varchar', 16, comment: '孤儿来源级别：session=会话级 / flow=流程级（仅实体删除且用户保留产物时写入）')]
    public const schema_fields_ORIGIN_TYPE = 'origin_type';

    #[Col('varchar', 255, comment: '孤儿来源标题快照（会话标题/流程名）')]
    public const schema_fields_ORIGIN_LABEL = 'origin_label';

    #[Col('int', comment: '来源实体删除时间（unix）；null=来源健在或未孤儿化')]
    public const schema_fields_ORIGIN_DELETED_AT = 'origin_deleted_at';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_REVIEW = 'review';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const REF_NODE = 'node';
    public const REF_TASK = 'task';
    public const REF_MANUAL = 'manual';
    public const REF_SESSION = 'session';

    public const ORIGIN_SESSION = 'session';
    public const ORIGIN_FLOW = 'flow';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_DELIVERABLE_ID;
    }

    public function save_before(): void
    {
        parent::save_before();
        $now = time();
        if (!$this->getId()) {
            $this->setData(self::schema_fields_CREATED_TIME, $now);
            if (trim((string)$this->getData(self::schema_fields_VERSION)) === '') {
                $this->setData(self::schema_fields_VERSION, 'v1');
            }
        }
        $this->setData(self::schema_fields_UPDATED_TIME, $now);
    }
}
