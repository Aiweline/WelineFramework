<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\AiAcquisition\Model\Lead;

/**
 * lead.get —— 读取线索档案（care 会话按 metadata.lead_id 隐式绑定）。
 */
#[Skill(
    code: 'lead.get',
    name: '查询线索档案',
    description: '按 lead_id（或当前会话绑定线索）读取线索画像：公司/联系人/邮箱/类型/状态/评分/来源证据。',
    parameters: [
        'type' => 'object',
        'properties' => [
            'lead_id' => ['type' => 'integer', 'description' => '线索ID（缺省用当前会话绑定的线索）'],
        ],
    ]
)]
class LeadGetSkill extends AbstractLeadSkill
{
    public function getCode(): string
    {
        return 'lead.get';
    }

    public function getName(): string
    {
        return '查询线索档案';
    }

    public function getDescription(): string
    {
        return '读取线索画像（公司/联系人/邮箱/类型/状态/评分/来源证据）';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'lead_id' => ['type' => 'integer', 'description' => '线索ID（缺省用当前会话绑定的线索）'],
            ],
        ];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $leadId = $this->resolveLeadId($args, $context);
        $lead = $this->loadLead($leadId);
        if ($lead === null) {
            return SkillResult::error('线索不存在或未绑定：lead_id=' . $leadId);
        }
        return SkillResult::success([
            'lead_id' => (int)$lead->getId(),
            'company_name' => (string)$lead->getData(Lead::schema_fields_COMPANY_NAME),
            'contact_name' => (string)$lead->getData(Lead::schema_fields_CONTACT_NAME),
            'email' => (string)$lead->getData(Lead::schema_fields_EMAIL),
            'country' => (string)$lead->getData(Lead::schema_fields_COUNTRY_NAME),
            'lead_type' => (string)$lead->getData(Lead::schema_fields_LEAD_TYPE),
            'status' => (string)$lead->getData(Lead::schema_fields_STATUS),
            'ai_score' => (float)$lead->getData(Lead::schema_fields_AI_SCORE),
            'source_url' => (string)$lead->getData(Lead::schema_fields_SOURCE_URL),
            'source_excerpt' => mb_substr((string)$lead->getData(Lead::schema_fields_SOURCE_EXCERPT), 0, 800),
        ]);
    }
}
