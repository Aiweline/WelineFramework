<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\AiAcquisition\Service\Tool\WebSearchTool;

/**
 * acq.web_search —— 寻客网页搜索（薄壳包 WebSearchTool）。
 */
#[Skill(
    code: 'acq.web_search',
    name: '寻客网页搜索',
    description: '公开网络检索买家线索。返回标题/链接/摘要；空结果须换关键词，禁止编造。'
)]
class AcqWebSearchSkill extends AbstractAcqToolSkill
{
    protected function toolClass(): string
    {
        return WebSearchTool::class;
    }

    public function getCode(): string
    {
        return 'acq.web_search';
    }

    public function getName(): string
    {
        return '寻客网页搜索';
    }

    public function getDescription(): string
    {
        return '公开网络检索买家线索（标题/链接/摘要）';
    }
}
