<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Service\Directory;

/**
 * 外贸名录找客渠道目录（14 站）。
 *
 * 来源：知乎专栏《14个外贸高手也在用的找客户方法，外贸人收藏》
 * https://zhuanlan.zhihu.com/p/1996991567228068889 （2026-01-20）
 *
 * 纯数据，无站名业务硬编码到编排层——由技能/流程 prompt 消费。
 */
final class ForeignTradeDirectoryCatalog
{
    /**
     * @return list<array{
     *   id:string,url:string,name:string,summary:string,how_to:string,
     *   markets:list<string>,notes:string
     * }>
     */
    public static function entries(): array
    {
        return [
            [
                'id' => 'turingsou',
                'url' => 'http://www.turingsou.com',
                'name' => '图灵搜 TuringSou',
                'summary' => '可查全球 180+ 国家客户；定位城市 + 关键字，客户质量不错。',
                'how_to' => '定位城市 → 输入关键字搜索 → 点过滤筛更精准企业；号码可验证是否有 WhatsApp。',
                'markets' => ['global'],
                'notes' => '老牌地毯式开发工具',
            ],
            [
                'id' => 'thomasnet',
                'url' => 'http://www.thomasnet.com/',
                'name' => 'ThomasNet',
                'summary' => '老牌企业目录，全美最全企业库之一，适合查制造商与供应商/买家背景。',
                'how_to' => '按关键字或行业目录查找；已知公司名时查背景效果好。',
                'markets' => ['us'],
                'notes' => '',
            ],
            [
                'id' => 'yellowpages',
                'url' => 'https://www.yellowpages.com/',
                'name' => 'Yellow Pages',
                'summary' => '传统名录线上版，覆盖全美各行业；支持按类别或地区筛选。',
                'how_to' => '按企业名、关键字、人名查；通常有名称、地址、电话、网站。',
                'markets' => ['us'],
                'notes' => '',
            ],
            [
                'id' => 'superpages',
                'url' => 'http://Superpages.com',
                'name' => 'Superpages',
                'summary' => '类似 Yellow Pages，提供地图定位；可搜本地企业与服务提供商。',
                'how_to' => '按本地/地图定位搜企业。',
                'markets' => ['us'],
                'notes' => '',
            ],
            [
                'id' => 'smtso',
                'url' => 'https://hg.smtso.com/?i=4D5F82',
                'name' => 'SMTSO 进口商名录',
                'summary' => '专注进口商与供应商名录，适合外贸相关搜索。',
                'how_to' => '输入 HS 编码、公司名或关键词；可查美国、南美、东南亚等部分国家客户。',
                'markets' => ['us', 'americas', 'global'],
                'notes' => '进口商向',
            ],
            [
                'id' => 'manta',
                'url' => 'https://www.manta.com/',
                'name' => 'Manta',
                'summary' => '中小企业数据库；可查基本信息、行业分类与员工规模（约 1600 万美国公司）。',
                'how_to' => '输入关键字或公司名查找。',
                'markets' => ['us'],
                'notes' => '',
            ],
            [
                'id' => 'yelp',
                'url' => 'http://Yelp.com',
                'name' => 'Yelp',
                'summary' => '本地服务类企业目录（评价/营业时间/联系方式），类似大众点评。',
                'how_to' => '关键字或目录 + 城市搜索；适合餐饮/零售等商家。',
                'markets' => ['us'],
                'notes' => '偏本地零售/服务，须严筛 B2B',
            ],
            [
                'id' => 'brownbook',
                'url' => 'http://Brownbook.net',
                'name' => 'Brownbook',
                'summary' => '全球约 4400 万家企业综合名录，主要查美国企业。',
                'how_to' => '输入业务范围或公司名；有联系方式。',
                'markets' => ['us', 'global'],
                'notes' => '',
            ],
            [
                'id' => 'cylex_uk',
                'url' => 'http://Cylex-uk.co.uk',
                'name' => 'Cylex',
                'summary' => '覆盖约 32 国企业名录系统，有多国分站；重点开发欧美客户。',
                'how_to' => '从官网进国家分站；可按邮箱、网站、行业分类筛选。',
                'markets' => ['uk', 'global'],
                'notes' => '多国分站',
            ],
            [
                'id' => '2findlocal',
                'url' => 'http://2FindLocal.com',
                'name' => '2FindLocal',
                'summary' => '本地企业名录，适合中小企业；开发美国客户。',
                'how_to' => '关键字搜索，或 popular towns → 城市 → 目录。',
                'markets' => ['us'],
                'notes' => '',
            ],
            [
                'id' => 'callupcontact',
                'url' => 'http://CallUpContact.com',
                'name' => 'CallUpContact',
                'summary' => '综合型企业名录，作基础联系方式补充。',
                'how_to' => '只输入关键字搜索（不要选目录）；结果常有网站，部分有邮箱。',
                'markets' => ['us', 'global'],
                'notes' => '目录筛选可能异常',
            ],
            [
                'id' => 'whitepages',
                'url' => 'https://www.whitepages.com/',
                'name' => 'Whitepages',
                'summary' => '以美国市场为主的企业与个人信息查询。',
                'how_to' => '公司名/地址/电话反查；也可按人名查所在企业。',
                'markets' => ['us'],
                'notes' => '',
            ],
            [
                'id' => 'citysearch',
                'url' => 'http://Citysearch.com',
                'name' => 'Citysearch',
                'summary' => '美国城市级企业导航，按城市/地区找本地公司。',
                'how_to' => '关键字或城市查找，最后选择目录。',
                'markets' => ['us'],
                'notes' => '',
            ],
            [
                'id' => 'looksmart',
                'url' => 'http://Looksmart.com',
                'name' => 'Looksmart',
                'summary' => '美国名录网站，提供企业搜索。',
                'how_to' => '搜索框直接输入关键字。',
                'markets' => ['us'],
                'notes' => '',
            ],
        ];
    }

    /**
     * @param array{name?:string,url?:string} $entry
     */
    public static function suggestQuery(array $entry, string $hint): string
    {
        $hint = trim($hint);
        $name = (string)($entry['name'] ?? 'directory');
        if ($hint === '') {
            return $name;
        }

        return $name . ' · query≈ ' . $hint;
    }

    /** 供流程节点 prompt / 资料引用的压缩 Markdown */
    public static function toMarkdown(): string
    {
        $lines = [
            '# 外贸名录找客目录（14 站）',
            '',
            '来源：https://zhuanlan.zhihu.com/p/1996991567228068889',
            '',
        ];
        $i = 1;
        foreach (self::entries() as $e) {
            $lines[] = sprintf(
                '%d. **%s** — %s',
                $i,
                (string)$e['name'],
                (string)$e['url']
            );
            $lines[] = '   - 简介：' . (string)$e['summary'];
            $lines[] = '   - 操作：' . (string)$e['how_to'];
            $lines[] = '';
            $i++;
        }

        return implode("\n", $lines);
    }
}
