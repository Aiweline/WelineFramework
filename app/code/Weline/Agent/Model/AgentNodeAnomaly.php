<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 画布节点异常标记（文件锁超时等）
 *
 * 由 FileLockService 异常钩子写入：等待方与持锁方的流程节点
 * 都标异常，画布节点卡直接可见（⚠ 徽标 + 悬浮详情）。
 * status: open=异常中 / resolved=已了结（锁等待结束自动了结）。
 */
#[Table(comment: '智能体画布节点异常表')]
#[Index(name: 'idx_nodeanomaly_flow_node', columns: ['flow_id', 'node_key', 'status'])]
#[Index(name: 'idx_nodeanomaly_status', columns: ['status', 'updated_at'])]
class AgentNodeAnomaly extends Model
{
    public const schema_table = 'weline_agent_node_anomaly';
    public const schema_primary_key = 'anomaly_id';

    public array $_unit_primary_keys = ['anomaly_id'];
    public array $_index_sort_keys = ['anomaly_id', 'flow_id'];

    public const KIND_FILELOCK = 'filelock_abnormal';

    public const STATUS_OPEN = 'open';
    public const STATUS_RESOLVED = 'resolved';

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '异常ID')]
    public const schema_fields_ANOMALY_ID = 'anomaly_id';

    #[Col('int', nullable: false, comment: '流程ID')]
    public const schema_fields_FLOW_ID = 'flow_id';

    #[Col('varchar', 64, nullable: false, comment: '节点 node_key')]
    public const schema_fields_NODE_KEY = 'node_key';

    #[Col('varchar', 32, nullable: false, default: 'filelock_abnormal', comment: '异常类型')]
    public const schema_fields_KIND = 'kind';

    #[Col('text', comment: '异常详情 JSON（路径/等待秒数/对方会话等）')]
    public const schema_fields_DETAIL = 'detail';

    #[Col('varchar', 16, nullable: false, default: 'open', comment: 'open/resolved')]
    public const schema_fields_STATUS = 'status';

    #[Col('int', comment: '首次标记时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '最近更新（重复标记刷新）')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    #[Col('int', comment: '了结时间')]
    public const schema_fields_RESOLVED_AT = 'resolved_at';
}
