<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 产物·平台级发布记录（服务端权威状态，2026-12-10 设计）
 *
 * 一个产物在一个平台上只有一条记录（唯一索引 deliverable_id+platform），
 * 智能体只能通过 org.route deliverable_platform_set 经由
 * PlatformPublishService 的状态机写入；产物置 published 前必须过平台门禁。
 */
#[Table(comment: '产物平台级发布记录表')]
#[Index(name: 'idx_adp_deliverable', columns: ['deliverable_id'])]
#[Index(name: 'idx_adp_platform', columns: ['platform'])]
#[Index(name: 'idx_adp_dlv_platform', columns: ['deliverable_id', 'platform'], type: 'UNIQUE')]
class AgentDeliverablePlatform extends Model
{
    public const schema_table = 'weline_agent_deliverable_platform';
    public const schema_primary_key = 'record_id';

    public array $_unit_primary_keys = ['record_id'];
    public array $_index_sort_keys = ['record_id', 'deliverable_id', 'platform'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '记录ID')]
    public const schema_fields_RECORD_ID = 'record_id';

    #[Col('int', nullable: false, comment: '产物ID')]
    public const schema_fields_DELIVERABLE_ID = 'deliverable_id';

    #[Col('varchar', 40, nullable: false, comment: '平台标识（youtube/tiktok/...）')]
    public const schema_fields_PLATFORM = 'platform';

    #[Col('varchar', 16, nullable: false, default: 'pending', comment: '状态：pending/publishing/published/submitted/failed/blocked/skipped')]
    public const schema_fields_STATE = 'state';

    #[Col('varchar', 500, nullable: true, comment: '公开链接')]
    public const schema_fields_URL = 'url';

    #[Col('varchar', 191, nullable: true, comment: '平台回执ID')]
    public const schema_fields_RECEIPT_ID = 'receipt_id';

    #[Col('text', nullable: true, comment: '失败/阻塞原因')]
    public const schema_fields_REASON = 'reason';

    #[Col('varchar', 500, nullable: true, comment: '待用户操作：用户需做的一步')]
    public const schema_fields_USER_STEP = 'user_step';

    #[Col('int', default: 0, comment: '关联派单任务ID')]
    public const schema_fields_TASK_ID = 'task_id';

    #[Col('varchar', 100, nullable: true, comment: '最后更新者（角色/会话）')]
    public const schema_fields_UPDATED_BY = 'updated_by';

    #[Col('int', default: 0, comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', default: 0, comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_primary_key;
    }
}
