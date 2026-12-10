<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Framework\Manager\ObjectManager;

/**
 * lead.conversation.history —— 读当前 care 会话的近期消息（跨上下文补全）。
 *
 * worker 上下文滚动有界；需要回溯更久历史时主动拉取。
 */
#[Skill(
    code: 'lead.conversation.history',
    name: '读取沟通历史',
    description: '读取当前 care 会话的近期消息（role+content 摘要）。limit 默认 20，最大 50。',
    parameters: [
        'type' => 'object',
        'properties' => [
            'limit' => ['type' => 'integer', 'description' => '返回条数，默认 20，最大 50'],
        ],
    ]
)]
class LeadConversationHistorySkill extends AbstractLeadSkill
{
    public function getCode(): string
    {
        return 'lead.conversation.history';
    }

    public function getName(): string
    {
        return '读取沟通历史';
    }

    public function getDescription(): string
    {
        return '读取当前 care 会话的近期沟通记录';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'description' => '返回条数，默认 20，最大 50'],
            ],
        ];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $limit = max(1, min(50, (int)($args['limit'] ?? 20)));
        $sessionId = (int)$context->getSession()->getId();
        $m = clone ObjectManager::getInstance(AgentChatMessage::class);
        $rows = $m->clearData()->reset()
            ->where(AgentChatMessage::schema_fields_SESSION_ID, $sessionId)
            ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
            ->limit($limit)
            ->select()
            ->fetchArray();
        $items = [];
        foreach (array_reverse(is_array($rows) ? $rows : []) as $row) {
            $items[] = [
                'role' => (string)($row[AgentChatMessage::schema_fields_ROLE] ?? ''),
                'content' => mb_substr((string)($row[AgentChatMessage::schema_fields_CONTENT] ?? ''), 0, 500),
                'created_at' => (int)($row[AgentChatMessage::schema_fields_CREATED_AT] ?? 0),
            ];
        }
        return SkillResult::success(['count' => count($items), 'items' => $items]);
    }
}
