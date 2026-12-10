<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\AiAcquisition\Service\Tool\SaveLeadTool;

/**
 * acq.save_lead —— 线索入库（薄壳包 SaveLeadTool：dedupe_hash 去重）。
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
}
