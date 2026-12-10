<?php
/**
 * Weline_Agent 模块事件定义文件
 */

return [
    'Weline_Agent::detached_turn_done' => [
        'name' => __('脱壳回合完成'),
        'description' => __('脱壳 worker 上报 turn.done 时派发。事件数据含 turn_id/session_id/channel/meta/output/finish_reason，供业务方按渠道投递（邮件/客服消息等）。'),
        'doc' => '脱壳回合完成.md',
        'version' => '1.0.0',
        'type' => 'runtime',
        'data_contract' => [
            'turn_id' => ['type' => 'string', 'required' => true, 'description' => __('回合标识')],
            'session_id' => ['type' => 'int', 'required' => true, 'description' => __('AgentChatSession ID')],
            'channel' => ['type' => 'string', 'required' => false, 'description' => __('认领通道（care/acquisition）')],
            'meta' => ['type' => 'array', 'required' => false, 'description' => __('业务入站元数据（lead_id/cs_session_id 等）')],
            'output' => ['type' => 'string', 'required' => false, 'description' => __('回合产出文本')],
            'finish_reason' => ['type' => 'string', 'required' => false, 'description' => __('收尾原因')],
        ],
    ],
];
