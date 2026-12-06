<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 工具调用审批单
 *
 * 引擎拦截 requires_confirmation/is_dangerous 技能时落一行（status=pending，
 * req_id 供前端审批回写）；AgentEngine 轮询等待决定：
 *   approved / denied / always（会话级始终允许）/ timeout。
 * scope/result/tool_call_id 为扩展字段（once/always 粒度与执行结果回填）。
 */
#[Table(comment: '智能体工具审批单表')]
#[Index(name: 'idx_tapproval_session', columns: ['session_id', 'status'])]
#[Index(name: 'idx_tapproval_req', columns: ['req_id'])]
class AgentToolApproval extends Model
{
    public const schema_table = 'weline_agent_tool_approval';
    public const schema_primary_key = 'approval_id';

    public array $_unit_primary_keys = ['approval_id'];
    public array $_index_sort_keys = ['approval_id', 'session_id'];

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_DENIED = 'denied';
    public const STATUS_CONSUMED = 'consumed';
    public const STATUS_TIMEOUT = 'timeout';
    public const STATUS_ALWAYS = 'always';

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '审批单ID')]
    public const schema_fields_APPROVAL_ID = 'approval_id';

    #[Col('varchar', 64, comment: '审批请求标识（前端回写键）')]
    public const schema_fields_REQ_ID = 'req_id';

    #[Col('int', nullable: false, comment: '所属会话ID')]
    public const schema_fields_SESSION_ID = 'session_id';

    #[Col('varchar', 64, comment: '工具调用ID（对齐 agent_tool_call）')]
    public const schema_fields_TOOL_CALL_ID = 'tool_call_id';

    #[Col('varchar', 128, nullable: false, comment: '技能代码')]
    public const schema_fields_SKILL_CODE = 'skill_code';

    #[Col('text', comment: '调用参数 JSON')]
    public const schema_fields_ARGUMENTS = 'arguments';

    #[Col('varchar', 16, nullable: false, default: 'pending', comment: 'pending/approved/denied/always/timeout/consumed')]
    public const schema_fields_STATUS = 'status';

    #[Col('varchar', 16, nullable: false, default: 'once', comment: '批准范围：once=仅此一次 / always=本会话始终允许')]
    public const schema_fields_SCOPE = 'scope';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '解决时间')]
    public const schema_fields_RESOLVED_AT = 'resolved_at';

    #[Col('text', comment: '执行结果 JSON')]
    public const schema_fields_RESULT = 'result';

    #[Col('varchar', 16, nullable: false, default: 'tool', comment: '审批种类：tool=危险工具确认 / permission=权限不足授权')]
    public const schema_fields_KIND = 'kind';

    #[Col('text', comment: '权限审批缺失授权串建议清单 JSON（kind=permission 时填充，审批卡授权范围展示）')]
    public const schema_fields_MISSING_GRANTS = 'missing_grants';

    public function isPending(): bool
    {
        return (string)$this->getData(self::schema_fields_STATUS) === self::STATUS_PENDING;
    }
}
