<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\AiAcquisition\Model\Lead;
use Weline\Framework\Manager\ObjectManager;

/**
 * lead.list —— 查重/上下文：按 email/公司/状态过滤线索。
 */
#[Skill(
    code: 'lead.list',
    name: '线索检索',
    description: '按邮箱/公司名/状态检索线索，返回简要列表。用于查重与上下文联想。',
    parameters: [
        'type' => 'object',
        'properties' => [
            'email' => ['type' => 'string', 'description' => '精确邮箱匹配'],
            'keyword' => ['type' => 'string', 'description' => '公司名/联系人模糊匹配'],
            'status' => ['type' => 'string', 'description' => 'new/qualified/contacted/replied/converted/rejected'],
            'limit' => ['type' => 'integer', 'description' => '返回条数，默认 10，最大 50'],
        ],
    ]
)]
class LeadListSkill extends AbstractLeadSkill
{
    public function getCode(): string
    {
        return 'lead.list';
    }

    public function getName(): string
    {
        return '线索检索';
    }

    public function getDescription(): string
    {
        return '按邮箱/公司名/状态检索线索（查重与上下文联想）';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'email' => ['type' => 'string', 'description' => '精确邮箱匹配'],
                'keyword' => ['type' => 'string', 'description' => '公司名/联系人模糊匹配'],
                'status' => ['type' => 'string', 'description' => 'new/qualified/contacted/replied/converted/rejected'],
                'limit' => ['type' => 'integer', 'description' => '返回条数，默认 10，最大 50'],
            ],
        ];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $email = strtolower(trim((string)($args['email'] ?? '')));
        $keyword = trim((string)($args['keyword'] ?? ''));
        $status = trim((string)($args['status'] ?? ''));
        $limit = max(1, min(50, (int)($args['limit'] ?? 10)));

        $m = clone ObjectManager::getInstance(Lead::class);
        $q = $m->clearData()->reset();
        if ($email !== '') {
            $q->where(Lead::schema_fields_EMAIL, $email);
        }
        if ($status !== '' && isset(Lead::STATUSES[$status])) {
            $q->where(Lead::schema_fields_STATUS, $status);
        }
        if ($keyword !== '') {
            $q->where(Lead::schema_fields_COMPANY_NAME, '%' . $keyword . '%', 'LIKE', 'OR')
              ->where(Lead::schema_fields_CONTACT_NAME, '%' . $keyword . '%', 'LIKE', 'OR');
        }
        $rows = $q->order(Lead::schema_fields_ID, 'DESC')->limit($limit)->select()->fetchArray();

        $items = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $items[] = [
                'lead_id' => (int)($row[Lead::schema_fields_ID] ?? 0),
                'company_name' => (string)($row[Lead::schema_fields_COMPANY_NAME] ?? ''),
                'contact_name' => (string)($row[Lead::schema_fields_CONTACT_NAME] ?? ''),
                'email' => (string)($row[Lead::schema_fields_EMAIL] ?? ''),
                'status' => (string)($row[Lead::schema_fields_STATUS] ?? ''),
                'lead_type' => (string)($row[Lead::schema_fields_LEAD_TYPE] ?? ''),
            ];
        }
        return SkillResult::success(['count' => count($items), 'items' => $items]);
    }
}
