<?php

declare(strict_types=1);

namespace Weline\Agent\Model;

use Weline\Framework\Database\Model;
use Weline\Framework\Database\Schema\Attribute\Col;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Database\Schema\Attribute\Table;

/**
 * 脱壳回合队列表
 *
 * 业务方（如 Care 编排器）把「待执行的脱壳回合」入队；
 * detached worker 经 work.request 帧认领（channel 维度），
 * 后续 model.done/tool.call/turn.done 帧按 turn_id 找回会话并落账本。
 *
 * 状态机：pending → running → done / failed / cancelled
 */
#[Table(comment: '脱壳回合队列表')]
#[Index(name: 'idx_detached_turn_channel', columns: ['channel', 'status'])]
#[Index(name: 'idx_detached_turn_session', columns: ['session_id'])]
class AgentDetachedTurn extends Model
{
    public const schema_table = 'weline_agent_detached_turn';
    public const schema_primary_key = 'turn_row_id';

    public array $_unit_primary_keys = ['turn_row_id'];
    public array $_index_sort_keys = ['turn_row_id', 'session_id', 'channel'];

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    #[Col('int', primaryKey: true, autoIncrement: true, nullable: false, comment: '行ID')]
    public const schema_fields_TURN_ROW_ID = 'turn_row_id';

    #[Col('varchar', 64, nullable: false, comment: '回合标识（worker 帧引用）')]
    public const schema_fields_TURN_ID = 'turn_id';

    #[Col('int', nullable: false, comment: '会话ID（AgentChatSession）')]
    public const schema_fields_SESSION_ID = 'session_id';

    #[Col('varchar', 32, nullable: false, comment: '认领通道：care/acquisition/...')]
    public const schema_fields_CHANNEL = 'channel';

    #[Col('varchar', 16, nullable: false, comment: '状态：pending/running/done/failed/cancelled')]
    public const schema_fields_STATUS = 'status';

    #[Col('text', comment: '下发给 worker 的上下文 JSON：{system_prompt,tools,messages,...}')]
    public const schema_fields_CONTEXT_JSON = 'context_json';

    #[Col('mediumtext', comment: '业务入站元数据 JSON（lead_id/cs_session_id/mail_message_id 等）')]
    public const schema_fields_META_JSON = 'meta_json';

    #[Col('int', comment: '认领时间')]
    public const schema_fields_CLAIMED_AT = 'claimed_at';

    #[Col('int', comment: '完成时间')]
    public const schema_fields_FINISHED_AT = 'finished_at';

    #[Col('int', comment: '创建时间')]
    public const schema_fields_CREATED_AT = 'created_at';

    #[Col('int', comment: '更新时间')]
    public const schema_fields_UPDATED_AT = 'updated_at';

    public function _init(): void
    {
        $this->useMainDbMaster();
    }

    public function getIdFieldName(): string
    {
        return self::schema_fields_TURN_ROW_ID;
    }

    public function getContext(): array
    {
        $raw = $this->getData(self::schema_fields_CONTEXT_JSON);
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    public function getMeta(): array
    {
        $raw = $this->getData(self::schema_fields_META_JSON);
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
