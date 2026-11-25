<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 智能体文件锁（参照 OPS filelocks）
 *
 * 粒度 = 规范化绝对路径（path_hash 唯一）；持锁方 = AgentEngine 回合 token。
 * 写文件（filesystem.write/delete）前必须拿到锁；同 token 重入幂等；
 * 回合结束由引擎 finally 强制释放全部持锁。持锁方进程死亡由
 * FileLockService 死活判定兜底释放（见 file_lock_event stale_release）。
 */
#[Table(comment: '智能体文件锁表')]
#[Index(name: 'uk_filelock_path', columns: ['path_hash'], type: 'UNIQUE')]
#[Index(name: 'idx_filelock_state', columns: ['state', 'acquired_at'])]
#[Index(name: 'idx_filelock_session', columns: ['holder_session_id'])]
class AgentFileLock extends Model
{
    public const schema_table = 'weline_agent_file_lock';
    public const schema_primary_key = 'lock_id';

    public array $_unit_primary_keys = ['lock_id'];
    public array $_index_sort_keys = ['lock_id', 'path_hash'];

    public const STATE_HELD = 'held';
    public const STATE_RELEASED = 'released';

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '锁ID')]
    public const schema_fields_LOCK_ID = 'lock_id';

    #[Col('varchar', 64, nullable: false, comment: '规范化路径 sha256')]
    public const schema_fields_PATH_HASH = 'path_hash';

    #[Col('varchar', 1024, nullable: false, comment: '规范化绝对路径')]
    public const schema_fields_PATH = 'path';

    #[Col('varchar', 64, nullable: false, comment: '持锁回合 token')]
    public const schema_fields_HOLDER_TOKEN = 'holder_token';

    #[Col('int', nullable: false, default: 0, comment: '持锁会话ID')]
    public const schema_fields_HOLDER_SESSION_ID = 'holder_session_id';

    #[Col('varchar', 191, nullable: false, default: '', comment: '持锁方展示名（会话/角色/节点）')]
    public const schema_fields_HOLDER_LABEL = 'holder_label';

    #[Col('int', nullable: false, default: 0, comment: '持锁进程 PID')]
    public const schema_fields_HOLDER_PID = 'holder_pid';

    #[Col('varchar', 64, nullable: false, default: '', comment: '持锁 runtime 任务 task_id（进程死活判定主信号）')]
    public const schema_fields_HOLDER_TASK_ID = 'holder_task_id';

    #[Col('int', nullable: false, default: 0, comment: '持锁节点所属流程ID（画布异常标记用）')]
    public const schema_fields_HOLDER_FLOW_ID = 'holder_flow_id';

    #[Col('varchar', 64, nullable: false, default: '', comment: '持锁节点 node_key')]
    public const schema_fields_HOLDER_NODE_KEY = 'holder_node_key';

    #[Col('varchar', 16, nullable: false, default: 'held', comment: 'held/released')]
    public const schema_fields_STATE = 'state';

    #[Col('int', nullable: false, default: 0, comment: '获取时间')]
    public const schema_fields_ACQUIRED_AT = 'acquired_at';

    #[Col('int', nullable: false, default: 0, comment: '释放时间')]
    public const schema_fields_RELEASED_AT = 'released_at';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    public function isHeld(): bool
    {
        return (string)$this->getData(self::schema_fields_STATE) === self::STATE_HELD;
    }
}
