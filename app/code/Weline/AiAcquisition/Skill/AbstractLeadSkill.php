<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Service\SkillContext;
use Weline\AiAcquisition\Model\Lead;
use Weline\Framework\Manager\ObjectManager;

/**
 * 线索技能基类：共享「从 SkillContext 会话 metadata 解析 lead」。
 *
 * care 会话 metadata.lead_id 是绑定点；无绑定时允许 params.lead_id 显式传入。
 */
abstract class AbstractLeadSkill implements SkillInterface
{
    public function getCategory(): string
    {
        return 'api';
    }

    public function getPermissionRequired(): array
    {
        return [];
    }

    public function isDangerous(): bool
    {
        return false;
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    /** 会话绑定的 lead_id（metadata），参数显式传入优先。 */
    protected function resolveLeadId(array $args, SkillContext $context): int
    {
        $explicit = (int)($args['lead_id'] ?? 0);
        if ($explicit > 0) {
            return $explicit;
        }
        $meta = $context->getSession()->getMetadata();
        return (int)($meta['lead_id'] ?? 0);
    }

    protected function loadLead(int $leadId): ?Lead
    {
        if ($leadId <= 0) {
            return null;
        }
        $lead = (clone ObjectManager::getInstance(Lead::class))->load($leadId);
        return $lead->getId() ? $lead : null;
    }
}
