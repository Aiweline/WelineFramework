<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 文件锁等待异常（「标记异常到表，让下一次智能体验证」）
 *
 * kind: wait_5m（等待超 5 分钟，等待方/后续智能体复核持锁方死活）
 *       abnormal_30m（等待超 30 分钟，已联动节点异常标记）
 * status: pending=待验证 / verified=已确认持锁方存活 / resolved=已了结
 *         （拿到锁、持锁方被判死释放、或等待结束）
 */
#[Table(comment: '智能体文件锁异常表')]
#[Index(name: 'uk_filelockanomaly_path_kind_waiter', columns: ['path_hash', 'kind', 'waiter_token'], type: 'UNIQUE')]
#[Index(name: 'idx_filelockanomaly_status', columns: ['status', 'updated_at'])]
class AgentFileLockAnomaly extends Model
{
    public const schema_table = 'weline_agent_file_lock_anomaly';
    public const schema_primary_key = 'anomaly_id';

    public array $_unit_primary_keys = ['anomaly_id'];
    public array $_index_sort_keys = ['anomaly_id', 'path_hash'];

    public const KIND_WAIT_5M = 'wait_5m';
    public const KIND_ABNORMAL_30M = 'abnormal_30m';

    public const STATUS_PENDING = 'pending';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_RESOLVED = 'resolved';

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '异常ID')]
    public const schema_fields_ANOMALY_ID = 'anomaly_id';

    #[Col('varchar', 64, nullable: false, comment: '规范化路径 sha256')]
    public const schema_fields_PATH_HASH = 'path_hash';

    #[Col('varchar', 1024, nullable: false, comment: '规范化绝对路径')]
    public const schema_fields_PATH = 'path';

    #[Col('varchar', 32, nullable: false, comment: 'wait_5m / abnormal_30m')]
    public const schema_fields_KIND = 'kind';

    #[Col('varchar', 64, nullable: false, comment: '等待方回合 token')]
    public const schema_fields_WAITER_TOKEN = 'waiter_token';

    #[Col('int', nullable: false, default: 0, comment: '等待方会话ID')]
    public const schema_fields_WAITER_SESSION_ID = 'waiter_session_id';

    #[Col('varchar', 64, nullable: false, default: '', comment: '持锁方回合 token')]
    public const schema_fields_HOLDER_TOKEN = 'holder_token';

    #[Col('int', nullable: false, default: 0, comment: '持锁方会话ID')]
    public const schema_fields_HOLDER_SESSION_ID = 'holder_session_id';

    #[Col('int', nullable: false, default: 0, comment: '已等待秒数')]
    public const schema_fields_WAITED_SECONDS = 'waited_seconds';

    #[Col('varchar', 16, nullable: false, default: 'pending', comment: 'pending/verified/resolved')]
    public const schema_fields_STATUS = 'status';

    #[Col('text', comment: '验证/处置详情 JSON')]
    public const schema_fields_DETAIL = 'detail';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    #[Col('int', comment: '了结时间')]
    public const schema_fields_RESOLVED_AT = 'resolved_at';
}
