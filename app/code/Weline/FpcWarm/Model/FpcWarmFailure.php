<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 协助预热失败页：把渲染失败从「进程内 state 数组」提升为可查询台账。
 *
 * 失败在渲染回调里逐条落库（同一 assist+path 只保留一行，重试成功置 retried），
 * 后台据此按分类统计、选择性重试；state 里的 failures 仍保留用于当轮去重。
 */
#[Table(comment: 'FPC 协助预热失败页台账')]
#[Index(name: 'idx_fpcwarm_failure_status', columns: ['assist_id', 'status'])]
#[Index(name: 'idx_fpcwarm_failure_category', columns: ['assist_id', 'category'])]
#[Index(name: 'idx_fpcwarm_failure_path', columns: ['assist_id', 'path'])]
class FpcWarmFailure extends Model
{
    public const schema_table = 'w_fpcwarm_failure';
    public const schema_primary_key = 'failure_id';

    public const STATUS_PENDING = 'pending';
    public const STATUS_RETRIED = 'retried';
    public const STATUS_IGNORED = 'ignored';

    #[Col('int', 11, primaryKey: true, autoIncrement: true, nullable: false, comment: 'ID')]
    public const schema_fields_ID = 'failure_id';

    #[Col('int', 11, nullable: false, comment: '协助登记 id')]
    public const schema_fields_ASSIST_ID = 'assist_id';

    #[Col('int', 11, nullable: false, default: 0, comment: '任务 id')]
    public const schema_fields_JOB_ID = 'job_id';

    #[Col('varchar', 64, nullable: false, default: '', comment: '部署 id')]
    public const schema_fields_DEPLOY_ID = 'deploy_id';

    #[Col('varchar', 512, nullable: false, comment: '页面路径')]
    public const schema_fields_PATH = 'path';

    #[Col('varchar', 64, nullable: false, default: '', comment: '分类（sitemap entity/module）')]
    public const schema_fields_CATEGORY = 'category';

    #[Col('varchar', 255, nullable: false, default: '', comment: '失败原因')]
    public const schema_fields_REASON = 'reason';

    #[Col('int', 11, nullable: false, default: 0, comment: '渲染进程退出码')]
    public const schema_fields_EXIT_CODE = 'exit_code';

    #[Col('smallint', 1, nullable: false, default: 1, comment: '是否可重试（准入永久拒绝=0）')]
    public const schema_fields_RETRYABLE = 'retryable';

    #[Col('varchar', 16, nullable: false, default: 'pending', comment: '状态')]
    public const schema_fields_STATUS = 'status';

    #[Col('varchar', 32, nullable: false, comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('varchar', 32, nullable: true, comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';
}
