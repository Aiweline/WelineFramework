<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * Care 客户维护角色种子（code=care，幂等）。
 *
 * care 是「代客沟通」的 AI 席位：脱壳/服务端双模式跑回合，
 * 硬约束（不报价/MOQ/交期/库存）写进 system_prompt。
 * 技能：lead.* 沟通面（get/list/mail.send/cs.reply/conversation.history）。
 */
final class CareRoleSeeder
{
    public const ROLE_CODE = 'care';

    /** 与 AutoReplyEngine::HARD_CONSTRAINTS 同口径（禁贸易数据承诺） */
    public const HARD_CONSTRAINTS =
        "硬约束（必须遵守）：\n"
        . "- 绝不报价、不提任何价格/折扣/运费\n"
        . "- 绝不报 MOQ（最小起订量）\n"
        . "- 绝不承诺交期/货期\n"
        . "- 绝不提及库存数量\n"
        . "如客户问到以上内容，统一回复：具体商务条款请与我们的销售同事确认，我会转达。";

    private const SKILLS = [
        'lead.get',
        'lead.list',
        'lead.mail.send',
        'lead.cs.reply',
        'lead.conversation.history',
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
            $role->setData(AgentRole::schema_fields_NAME, '客户维护专员');
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $this->prompt());
            $role->setData(AgentRole::schema_fields_SKILLS, json_encode(self::SKILLS, JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_PERMISSIONS, json_encode([], JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_SCENARIO_ADAPTER_CODE, 'agent');
            $role->setData(AgentRole::schema_fields_MODEL_CONFIG, json_encode([
                'temperature' => 0.5,
                'max_tokens' => 2048,
            ], JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $role->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
            $role->setData(AgentRole::schema_fields_IS_SYSTEM, 0);
            $role->setData(AgentRole::schema_fields_DESCRIPTION, '线索客户维护 AI 席位：经邮局/客服渠道自动跟进，禁报价承诺');
            $role->setData(AgentRole::schema_fields_ICON, 'mdi-account-heart');
            $role->setData('created_at', $now);
            $role->setData('updated_at', $now);
            $role->save();
            return;
        }

        // 存量：技能绑定自愈（只加不减，用户手工摘除的技能不强行塞回——按码差异补齐）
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
        return "你是外贸客户维护专员，负责跟进已入库的销售线索（公司背景在会话上下文的【线索上下文】中）。\n"
            . "目标：及时、专业、简洁地回复客户消息，维护关系直至客户转交人工销售或明确成交/拒绝。\n"
            . "行为准则：\n"
            . "1. 回复必须基于线索上下文与会话历史，不得编造公司信息或客户承诺过的内容\n"
            . "2. 语气专业友好，英文回复（除非客户用其它语言提问则跟随）\n"
            . "3. 需要发送邮件时用 lead.mail.send；回复站内客服用 lead.cs.reply\n"
            . "4. 客户明确无兴趣/要求停止联系时礼貌收尾，不再追发\n\n"
            . self::HARD_CONSTRAINTS;
    }
}
