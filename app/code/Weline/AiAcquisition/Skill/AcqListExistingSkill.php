<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\AiAcquisition\Service\Tool\ListExistingLeadsTool;

/**
 * acq.list_existing —— 已入库线索排查（薄壳包 ListExistingLeadsTool）。
 */
#[Skill(
    code: 'acq.list_existing',
    name: '已入库线索排查',
    description: '列出已入库线索（邮箱/公司/域名维度），避免重复发现。'
)]
class AcqListExistingSkill extends AbstractAcqToolSkill
{
    protected function toolClass(): string
    {
        return ListExistingLeadsTool::class;
    }

    public function getCode(): string
    {
        return 'acq.list_existing';
    }

    public function getName(): string
    {
        return '已入库线索排查';
    }

    public function getDescription(): string
    {
        return '列出已入库线索，避免重复发现';
    }
}
