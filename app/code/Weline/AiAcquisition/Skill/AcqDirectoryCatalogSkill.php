<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Skill;

use Weline\Agent\Attribute\Skill;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\AiAcquisition\Service\Directory\ForeignTradeDirectoryCatalog;

/**
 * acq.directory_catalog —— 外贸名录找客渠道目录（14 站）。
 *
 * 只读知识工具：返回可操作的公开企业名录站点清单与检索建议，
 * 供获客角色在流程节点中按城市/品类关键词地毯式开发。
 */
#[Skill(
    code: 'acq.directory_catalog',
    name: '外贸名录找客目录',
    description: '返回 14 个亲测可用的海外企业名录/黄页站点（含简介与操作要点），供寻客检索起手。'
)]
class AcqDirectoryCatalogSkill implements SkillInterface
{
    public function getCode(): string
    {
        return 'acq.directory_catalog';
    }

    public function getName(): string
    {
        return '外贸名录找客目录';
    }

    public function getDescription(): string
    {
        return '返回 14 个海外企业名录站点与操作要点，供寻客起手';
    }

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

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'market' => [
                    'type' => 'string',
                    'description' => '可选：市场过滤（us/uk/global/americas）。空=全部。',
                ],
                'query_hint' => [
                    'type' => 'string',
                    'description' => '可选：当前品类/城市关键词，用于生成每站检索示例。',
                ],
            ],
        ];
    }

    public function execute(array $args, SkillContext $context): SkillResult
    {
        $market = strtolower(trim((string)($args['market'] ?? '')));
        $hint = trim((string)($args['query_hint'] ?? ''));
        $catalog = ForeignTradeDirectoryCatalog::entries();
        if ($market !== '') {
            $catalog = array_values(array_filter(
                $catalog,
                static fn(array $e): bool => in_array($market, $e['markets'] ?? ['global'], true)
                    || ($market === 'global')
            ));
        }

        $withHints = [];
        foreach ($catalog as $entry) {
            $row = $entry;
            if ($hint !== '') {
                $row['suggested_query'] = ForeignTradeDirectoryCatalog::suggestQuery($entry, $hint);
            }
            $withHints[] = $row;
        }

        return SkillResult::success([
            'count' => count($withHints),
            'source' => 'zhuanlan.zhihu.com/p/1996991567228068889',
            'source_title' => '14个外贸高手也在用的找客户方法',
            'discipline' => [
                '只采公开页面与公开商务联系方式',
                '目录站本身不是买家——打开企业页核实后再 save_lead',
                '品类与打分门槛以当前流程/角色 prompt 为准，本技能只提供通用名录',
                '流程节点内入库 entry_channel 自动标记为 agent_flow（来自agent流程）',
            ],
            'directories' => $withHints,
        ]);
    }
}
