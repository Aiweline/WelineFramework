<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 文件锁事件流（审计）
 *
 * kind: acquire / wait_start / wait_5m / verify / stale_release /
 *       abnormal_30m / node_flag / release / force_release
 * 事件写入失败不阻塞锁流程（与 OPS file_lock_events 同口径）。
 */
#[Table(comment: '智能体文件锁事件表')]
#[Index(name: 'idx_filelockev_path', columns: ['path_hash', 'event_id'])]
#[Index(name: 'idx_filelockev_kind', columns: ['kind', 'created_at'])]
class AgentFileLockEvent extends Model
{
    public const schema_table = 'weline_agent_file_lock_event';
    public const schema_primary_key = 'event_id';

    public array $_unit_primary_keys = ['event_id'];
    public array $_index_sort_keys = ['event_id', 'path_hash'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '事件ID')]
    public const schema_fields_EVENT_ID = 'event_id';

    #[Col('varchar', 64, nullable: false, comment: '规范化路径 sha256')]
    public const schema_fields_PATH_HASH = 'path_hash';

    #[Col('varchar', 1024, nullable: false, comment: '规范化绝对路径')]
    public const schema_fields_PATH = 'path';

    #[Col('varchar', 32, nullable: false, comment: '事件类型')]
    public const schema_fields_KIND = 'kind';

    #[Col('varchar', 64, nullable: false, default: '', comment: '操作者回合 token')]
    public const schema_fields_ACTOR_TOKEN = 'actor_token';

    #[Col('int', nullable: false, default: 0, comment: '操作者会话ID')]
    public const schema_fields_ACTOR_SESSION_ID = 'actor_session_id';

    #[Col('text', comment: '事件详情')]
    public const schema_fields_DETAIL = 'detail';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';
}
