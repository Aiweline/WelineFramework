<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 预热任务与进度（本地渲染 → 打包 → 推送 → 线上导入 → 激活）。
 */
#[Table(comment: 'FPC 协助预热任务')]
#[Index(name: 'idx_fpcwarm_job_assist', columns: ['assist_id'])]
#[Index(name: 'idx_fpcwarm_job_status', columns: ['status'])]
class FpcWarmJob extends Model
{
    public const schema_table = 'w_fpcwarm_job';
    public const schema_primary_key = 'job_id';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RENDERING = 'rendering';
    public const STATUS_PUSHING = 'pushing';
    public const STATUS_RECEIVED = 'received';
    public const STATUS_ACTIVATED = 'activated';
    public const STATUS_STOPPED = 'stopped';
    public const STATUS_FAILED = 'failed';

    #[Col('int', 11, primaryKey: true, autoIncrement: true, nullable: false, comment: 'ID')]
    public const schema_fields_ID = 'job_id';

    #[Col('int', 11, nullable: false, comment: 'assist_id')]
    public const schema_fields_ASSIST_ID = 'assist_id';

    #[Col('varchar', 64, nullable: false, comment: 'deploy_id')]
    public const schema_fields_DEPLOY_ID = 'deploy_id';

    #[Col('varchar', 16, nullable: false, default: 'queued', comment: '状态')]
    public const schema_fields_STATUS = 'status';

    #[Col('int', 11, nullable: false, default: 0, comment: '总页数')]
    public const schema_fields_TOTAL = 'total';

    #[Col('int', 11, nullable: false, default: 0, comment: '已渲染')]
    public const schema_fields_RENDERED = 'rendered';

    #[Col('int', 11, nullable: false, default: 0, comment: '已推送')]
    public const schema_fields_PUSHED = 'pushed';

    #[Col('int', 11, nullable: false, default: 0, comment: '失败')]
    public const schema_fields_FAILED = 'failed';

    #[Col('text', nullable: true, comment: '最近失败明细 JSON')]
    public const schema_fields_FAILURES = 'failures';

    #[Col('varchar', 32, nullable: false, comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('varchar', 32, nullable: true, comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';
}
