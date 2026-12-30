<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Service\Tool\SaveLeadTool;
use Weline\Framework\Manager\ObjectManager;

/**
 * acq.save_lead —— 线索入库（薄壳包 SaveLeadTool：dedupe_hash 去重）。
 *
 * 流程节点上下文（flow_node）下强制 entry_channel=agent_flow（来自agent流程），
 * 避免被 SaveLeadTool 默认的 ai_select 盖掉来源标记。
 */
#[Skill(
    code: 'acq.save_lead',
    name: '保存线索',
    description: '把已证实的买家线索入库（公司/联系人/邮箱/来源证据），自动去重。'
)]
class AcqSaveLeadSkill extends AbstractAcqToolSkill
{
    protected function toolClass(): string
    {
        return SaveLeadTool::class;
    }

    public function getCode(): string
    {
        return 'acq.save_lead';
    }

    public function getName(): string
    {
        return '保存线索';
    }

    public function getDescription(): string
    {
        return '把已证实的买家线索入库（自动去重）';
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $fromFlow = is_array($context->getExtra('flow_node'))
            && trim((string)($context->getExtra('flow_node')['node_key'] ?? '')) !== '';
        if ($fromFlow) {
            $payload = is_array($args['payload'] ?? null) ? $args['payload'] : $args;
            if (!is_array($payload)) {
                $payload = [];
            }
            $payload['entry_channel'] = Lead::ENTRY_CHANNEL_AGENT_FLOW;
            $args['payload'] = $payload;
            $args['entry_channel'] = Lead::ENTRY_CHANNEL_AGENT_FLOW;
        }

        $tool = ObjectManager::getInstance(SaveLeadTool::class);
        try {
            $result = $tool->execute($args);
        } catch (\Throwable $e) {
            return SkillResult::error(mb_substr($e->getMessage(), 0, 300));
        }
        if (is_array($result) && isset($result['error'])) {
            return SkillResult::error((string)$result['error'], $result);
        }
        return SkillResult::success($result);
    }
}
