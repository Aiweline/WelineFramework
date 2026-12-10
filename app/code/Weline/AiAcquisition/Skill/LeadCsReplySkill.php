<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Framework\Manager\ObjectManager;

/**
 * lead.cs.reply —— 向客服会话回写消息（sender_type=agent 的客服席位回复）。
 *
 * 会话绑定：care 会话 metadata.cs_session_id（由 cs_chat 入站时写入），
 * 或参数显式传 cs_session_id。
 */
#[Skill(
    code: 'lead.cs.reply',
    name: '回复客服会话',
    description: '向客服浮窗会话发送 AI 客服回复（站内消息）。cs_session_id 缺省取会话绑定值。',
    parameters: [
        'type' => 'object',
        'properties' => [
            'content' => ['type' => 'string', 'description' => '回复内容'],
            'cs_session_id' => ['type' => 'integer', 'description' => '客服会话ID（缺省取会话绑定）'],
        ],
        'required' => ['content'],
    ]
)]
class LeadCsReplySkill extends AbstractLeadSkill
{
    public function getCode(): string
    {
        return 'lead.cs.reply';
    }

    public function getName(): string
    {
        return '回复客服会话';
    }

    public function getDescription(): string
    {
        return '向客服浮窗会话发送 AI 客服回复（站内消息）';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'content' => ['type' => 'string', 'description' => '回复内容'],
                'cs_session_id' => ['type' => 'integer', 'description' => '客服会话ID（缺省取会话绑定）'],
            ],
            'required' => ['content'],
        ];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $content = trim((string)($args['content'] ?? ''));
        if ($content === '') {
            return SkillResult::error('content 不能为空');
        }
        $csSessionId = (int)($args['cs_session_id'] ?? 0);
        if ($csSessionId <= 0) {
            $meta = $context->getSession()->getMetadata();
            $csSessionId = (int)($meta['cs_session_id'] ?? 0);
        }
        if ($csSessionId <= 0) {
            return SkillResult::error('未绑定客服会话（cs_session_id）');
        }
        if (!class_exists(\Weline\CustomerService\Service\ChatService::class)) {
            return SkillResult::error('客服模块未安装');
        }
        try {
            $chat = ObjectManager::getInstance(\Weline\CustomerService\Service\ChatService::class);
            $chat->sendMessage($csSessionId, \Weline\CustomerService\Model\ChatMessage::SENDER_TYPE_AGENT, 0, $content);
        } catch (\Throwable $e) {
            return SkillResult::error('回写失败：' . mb_substr($e->getMessage(), 0, 200));
        }
        return SkillResult::success(['sent' => true, 'cs_session_id' => $csSessionId]);
    }
}
