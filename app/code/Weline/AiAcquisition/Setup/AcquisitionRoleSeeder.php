<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 寻客角色种子（code=acquisition，幂等）。
 *
 * Agent 流程驱动的多步骤寻客：web_search→inspect_page→save_lead
 * 经脱壳 worker 回合执行（run_mode=detached），或服务端 runTurn。
 */
final class AcquisitionRoleSeeder
{
    public const ROLE_CODE = 'acquisition';

    private const SKILLS = [
        'acq.web_search',
        'acq.inspect_page',
        'acq.save_lead',
        'acq.list_existing',
        'acq.directory_catalog',
        'lead.outreach.touch',
        // CN 出口搜索通道不稳定（Bing 本地化降级/站点封锁），寻客取证须保留真实浏览器后路
        'browser.ego',
    ];

    public function ensure(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }

        $role = clone $prototype;
        $role->clearData()->reset()
            ->where(AgentRole::schema_fields_CODE, self::ROLE_CODE)
            ->find()->fetch();

        if (!$role->getId()) {
            $now = time();
            $role = clone $prototype;
            $role->clearData()->reset();
            $role->setData(AgentRole::schema_fields_CODE, self::ROLE_CODE);
            $role->setData(AgentRole::schema_fields_NAME, '获客专员');
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $this->prompt());
            $role->setData(AgentRole::schema_fields_SKILLS, json_encode(self::SKILLS, JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_PERMISSIONS, json_encode([], JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_SCENARIO_ADAPTER_CODE, 'agent');
            $role->setData(AgentRole::schema_fields_MODEL_CONFIG, json_encode([
                'temperature' => 0.4,
                'max_tokens' => 4096,
            ], JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $role->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
            $role->setData(AgentRole::schema_fields_IS_SYSTEM, 0);
            $role->setData(AgentRole::schema_fields_DESCRIPTION, '寻客 AI 席位：多步骤公开网络检索→取证→入库买家线索');
            $role->setData(AgentRole::schema_fields_ICON, 'mdi-account-search');
            $role->setData('created_at', $now);
            $role->setData('updated_at', $now);
            $role->save();
            return;
        }

        $dirty = false;
        $skills = array_values(array_unique(array_filter(array_map('strval', $role->getSkills()))));
        $missing = array_diff(self::SKILLS, $skills);
        if ($missing !== []) {
            $role->setData(AgentRole::schema_fields_SKILLS, json_encode(array_values(array_merge($skills, $missing)), JSON_UNESCAPED_UNICODE));
            $dirty = true;
        }
        if ((string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $dirty = true;
        }
        if ($dirty) {
            $role->save();
        }
    }

    private function prompt(): string
    {
        return "你是外贸获客专员，任务是在公开网络寻找买家线索并入库。\n"
            . "工作流（多步骤）：\n"
            . "1. acq.directory_catalog 先取 14 站名录目录（可带 query_hint=品类+城市），按站操作要点起手\n"
            . "2. acq.web_search / browser.ego 在名录站或买家意向社区检索（行业+采购/求购/供应意图）\n"
            . "3. acq.inspect_page 对企业页取证（联系人/邮箱/公司）；名录列表页本身不是买家\n"
            . "4. acq.save_lead 把证实线索入库；acq.list_existing 先排查避免重复\n"
            . "5. 搜索/抓取通道异常时（结果与查询无关、403、超时），用 browser.ego 真实浏览器开搜索页/候选页取证\n"
            . "纪律：\n"
            . "- 空结果换关键词或换名录站，绝不编造线索\n"
            . "- 每轮独立工具调用可并行发起\n"
            . "- 线索必须带来源证据（URL+摘要），无证据不入库\n"
            . "- 在 Agent 流程节点内入库时来源记为「来自agent流程」（entry_channel=agent_flow）";
    }
}
