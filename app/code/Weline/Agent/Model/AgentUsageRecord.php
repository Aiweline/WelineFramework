<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 智能体用量记录模型（append-only）
 *
 * 每次 AgentEngine 模型调用一条：项目/角色/模型维度的 tokens、成本、耗时归属，
 * 是项目级与角色级消耗监控的唯一真实来源（token 为启发式估算，与 AiService 同口径）。
 */
#[Table(comment: '智能体用量记录表')]
#[Index(name: 'idx_usage_project', columns: ['project_id', 'created_time'])]
#[Index(name: 'idx_usage_role', columns: ['role_id', 'created_time'])]
#[Index(name: 'idx_usage_model', columns: ['model_code', 'created_time'])]
#[Index(name: 'idx_usage_ref', columns: ['ref_type', 'ref_id'])]
class AgentUsageRecord extends Model
{
    public const schema_table = 'weline_agent_usage_record';
    public const schema_primary_key = 'usage_id';

    public array $_unit_primary_keys = ['usage_id'];
    public array $_index_sort_keys = ['usage_id', 'project_id', 'role_id'];

    public const REF_CHAT_TURN = 'chat_turn';
    public const REF_NODE_RUN = 'node_run';
    public const REF_TASK = 'task';
    public const REF_PATROL = 'patrol';
    public const REF_MONITOR = 'monitor';
    public const REF_SCHEDULE = 'schedule';

    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '用量记录ID')]
    public const schema_fields_USAGE_ID = 'usage_id';

    #[Col('int', nullable: false, default: 0, comment: '所属项目ID（0=个人会话/全局）')]
    public const schema_fields_PROJECT_ID = 'project_id';

    #[Col('int', comment: '角色ID')]
    public const schema_fields_ROLE_ID = 'role_id';

    #[Col('varchar', 64, comment: '智能体代码')]
    public const schema_fields_AGENT_CODE = 'agent_code';

    #[Col('int', comment: '会话ID')]
    public const schema_fields_SESSION_ID = 'session_id';

    #[Col('varchar', 32, nullable: false, comment: '关联类型：chat_turn/node_run/task/patrol/monitor/schedule')]
    public const schema_fields_REF_TYPE = 'ref_type';

    #[Col('int', comment: '关联记录ID')]
    public const schema_fields_REF_ID = 'ref_id';

    #[Col('varchar', 128, comment: '模型代码')]
    public const schema_fields_MODEL_CODE = 'model_code';

    #[Col('varchar', 64, comment: '供应商代码')]
    public const schema_fields_SUPPLIER = 'supplier';

    #[Col('int', nullable: false, default: 0, comment: '输入tokens（估算）')]
    public const schema_fields_PROMPT_TOKENS = 'prompt_tokens';

    #[Col('int', nullable: false, default: 0, comment: '输出tokens（估算）')]
    public const schema_fields_COMPLETION_TOKENS = 'completion_tokens';

    #[Col('int', nullable: false, default: 0, comment: '总tokens（估算）')]
    public const schema_fields_TOTAL_TOKENS = 'total_tokens';

    #[Col('int', nullable: false, default: 0, comment: '上游 prefix-cache 命中 tokens（真实 usage 明细；0=未命中或上游未回报）')]
    public const schema_fields_CACHED_TOKENS = 'cached_tokens';

    #[Col('varchar', 8, nullable: false, default: 'est', comment: '记账口径：real=上游真实 usage / est=启发式估算（失败或无回报时）')]
    public const schema_fields_USAGE_SOURCE = 'usage_source';

    #[Col('decimal', '12,6', nullable: false, default: 0, comment: '成本（按模型单价；未配价=0）')]
    public const schema_fields_COST = 'cost';

    #[Col('int', comment: '调用耗时毫秒')]
    public const schema_fields_DURATION_MS = 'duration_ms';

    #[Col('varchar', 16, nullable: false, default: 'success', comment: 'success/failed')]
    public const schema_fields_STATUS = 'status';

    #[Col('varchar', 500, comment: '失败原因')]
    public const schema_fields_ERROR = 'error';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_TIME = 'created_time';

    public function save_before(): void
    {
        parent::save_before();
        if (!$this->getId() && !$this->getData(self::schema_fields_CREATED_TIME)) {
            $this->setData(self::schema_fields_CREATED_TIME, time());
        }
    }
}
