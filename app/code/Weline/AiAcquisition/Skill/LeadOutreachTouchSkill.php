<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\AiAcquisition\Service\Outreach\OutreachService;
use Weline\Framework\Manager\ObjectManager;

/**
 * lead.outreach.touch —— 对线索发出首次触达邮件（内置流程的 agent 入口）。
 *
 * 与 lead.mail.send 的分工：本技能走 OutreachService 的完整闸门
 * （网站内置邮箱解析、本地模拟识别、幂等、频控、new→contacted 推进），
 * 正文由配置模板确定性生成；lead.mail.send 保留给智能体自由撰写正文的场景。
 * 自动路径（lead_created 观察者）与本技能共用同一闸门，automatic=false 时仍受
 * 线索旗标/幂等/频控约束，仅不受 auto_enabled 总开关约束（智能体显式调用即授权）。
 */
#[Skill(
    code: 'lead.outreach.touch',
    name: '首次触达线索',
    description: '用线索所属网站的内置邮箱向线索发出第一封外联邮件（本地域名自动模拟）。缺省作用于会话绑定线索。',
    parameters: [
        'type' => 'object',
        'properties' => [
            'lead_id' => ['type' => 'integer', 'description' => '线索ID（缺省用会话绑定）'],
        ],
        'required' => [],
    ]
)]
class LeadOutreachTouchSkill extends AbstractLeadSkill
{
    public function getCode(): string
    {
        return 'lead.outreach.touch';
    }

    public function getName(): string
    {
        return '首次触达线索';
    }

    public function getDescription(): string
    {
        return '经网站内置邮箱向线索发送首次触达邮件（幂等、模板正文、本地模拟自动识别）';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'lead_id' => ['type' => 'integer', 'description' => '线索ID（缺省用会话绑定）'],
            ],
            'required' => [],
        ];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $leadId = $this->resolveLeadId($args, $context);
        $lead = $this->loadLead($leadId);
        if ($lead === null) {
            return SkillResult::error('线索不存在：lead_id=' . $leadId);
        }
        $result = ObjectManager::getInstance(OutreachService::class)->touchLead($lead, false);
        if (isset($result['skipped'])) {
            return SkillResult::error('首次触达未发送：' . $result['skipped'] . (isset($result['reason']) ? '（' . $result['reason'] . '）' : ''));
        }
        return SkillResult::success($result);
    }
}
