<?php
declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * @提及/通知审计模型
 *
 * 每一次 @ 操作（含不派单的 kb/file 提及）落一行证据：
 * 谁在什么会话、@了什么目标、什么投递模式、产生了什么任务/实例会话、结果如何。
 */
#[Table(comment: '智能体@提及审计表')]
#[Index(name: 'idx_agent_mention_project', columns: ['project_id'])]
#[Index(name: 'idx_agent_mention_session', columns: ['session_id'])]
#[Index(name: 'idx_agent_mention_target', columns: ['target_role_id', 'created_time'])]
#[Index(name: 'idx_agent_mention_status', columns: ['status'])]
class AgentMention extends Model
{
    public const schema_table = 'weline_agent_mention';
    public const schema_primary_key = 'mention_id';

    public array $_unit_primary_keys = ['mention_id'];
    public array $_index_sort_keys = ['mention_id', 'project_id', 'status'];

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '提及ID')]
    public const schema_fields_MENTION_ID = 'mention_id';

    #[Col('int', nullable: false, default: 0, comment: '所属项目ID')]
    public const schema_fields_PROJECT_ID = 'project_id';

    #[Col('int', nullable: false, default: 0, comment: '来源会话ID')]
    public const schema_fields_SESSION_ID = 'session_id';

    #[Col('int', nullable: false, default: 0, comment: '发起方角色ID')]
    public const schema_fields_ACTOR_ROLE_ID = 'actor_role_id';

    #[Col('varchar', 64, comment: '发起方智能体代码')]
    public const schema_fields_ACTOR_AGENT_CODE = 'actor_agent_code';

    #[Col('varchar', 64, comment: '发起方上下文（channel+context_id）')]
    public const schema_fields_ACTOR_CONTEXT = 'actor_context';

    #[Col('varchar', 16, nullable: false, default: 'user', comment: '发起方类型：user/agent/system')]
    public const schema_fields_CREATED_BY_TYPE = 'created_by_type';

    #[Col('varchar', 64, comment: '发起方标识（session_*/agent_code）')]
    public const schema_fields_CREATED_BY_ID = 'created_by_id';

    #[Col('varchar', 16, nullable: false, comment: '目标类型：role/agent/kb/file')]
    public const schema_fields_TARGET_TYPE = 'target_type';

    #[Col('int', nullable: false, default: 0, comment: '目标角色ID')]
    public const schema_fields_TARGET_ROLE_ID = 'target_role_id';

    #[Col('varchar', 64, comment: '目标智能体代码')]
    public const schema_fields_TARGET_AGENT_CODE = 'target_agent_code';

    #[Col('varchar', 255, comment: '目标显示名')]
    public const schema_fields_TARGET_LABEL = 'target_label';

    #[Col('varchar', 16, comment: '投递模式：queue/interrupt/guide；空=非派单型提及')]
    public const schema_fields_DELIVERY_MODE = 'delivery_mode';

    #[Col('int', comment: '产生的派单任务ID')]
    public const schema_fields_TASK_ID = 'task_id';

    #[Col('int', comment: 'Weline.Queue 队列行ID')]
    public const schema_fields_QUEUE_ID = 'queue_id';

    #[Col('int', comment: '承载实例会话ID')]
    public const schema_fields_INSTANCE_SESSION_ID = 'instance_session_id';

    #[Col('char', 64, comment: '派单内容 sha256')]
    public const schema_fields_PROMPT_SHA256 = 'prompt_sha256';

    #[Col('varchar', 500, comment: '派单内容摘要')]
    public const schema_fields_PROMPT_EXCERPT = 'prompt_excerpt';

    #[Col('varchar', 16, nullable: false, default: 'recorded', comment: 'recorded/queued/running/done/failed/cancelled/guided/needs_context')]
    public const schema_fields_STATUS = 'status';

    #[Col('text', comment: '错误信息（LLM/工具错误文本较长，不能截断）')]
    public const schema_fields_ERROR = 'error';

    #[Col('mediumtext', comment: 'interrupt 模式被打断的 running 任务ID JSON')]
    public const schema_fields_INTERRUPTED_TASK_IDS = 'interrupted_task_ids';

    #[Col('tinyint', 1, nullable: false, default: 0, comment: '反向通知深度（防环）')]
    public const schema_fields_MENTION_DEPTH = 'mention_depth';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_TIME = 'created_time';

    #[Col('int', comment: '派发时间')]
    public const schema_fields_DISPATCHED_TIME = 'dispatched_time';

    #[Col('int', comment: '完成时间')]
    public const schema_fields_FINISHED_TIME = 'finished_time';

    public const STATUS_RECORDED = 'recorded';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_GUIDED = 'guided';
    public const STATUS_NEEDS_CONTEXT = 'needs_context';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_MENTION_ID;
    }

    /** @return list<int> */
    public function getInterruptedTaskIds(): array
    {
        $raw = $this->getData(self::schema_fields_INTERRUPTED_TASK_IDS);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? array_map('intval', $decoded) : [];
        }
        return is_array($raw) ? array_map('intval', $raw) : [];
    }

    /** @param list<int> $ids */
    public function setInterruptedTaskIds(array $ids): self
    {
        return $this->setData(
            self::schema_fields_INTERRUPTED_TASK_IDS,
            json_encode(array_values($ids), JSON_UNESCAPED_UNICODE)
        );
    }

    public function save_before(): void
    {
        parent::save_before();
        $now = time();
        if (!$this->getId()) {
            $this->setData(self::schema_fields_CREATED_TIME, $now);
        }
    }
}
