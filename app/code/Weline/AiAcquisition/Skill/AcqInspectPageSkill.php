<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\AiAcquisition\Service\Tool\InspectPageTool;

/**
 * acq.inspect_page —— 页面取证（薄壳包 InspectPageTool）。
 */
#[Skill(
    code: 'acq.inspect_page',
    name: '页面取证',
    description: '抓取指定页面内容提取联系人/公司线索证据。'
)]
class AcqInspectPageSkill extends AbstractAcqToolSkill
{
    protected function toolClass(): string
    {
        return InspectPageTool::class;
    }

    public function getCode(): string
    {
        return 'acq.inspect_page';
    }

    public function getName(): string
    {
        return '页面取证';
    }

    public function getDescription(): string
    {
        return '抓取指定页面内容提取联系人/公司线索证据';
    }
}
