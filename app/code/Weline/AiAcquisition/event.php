<?php

declare(strict_types=1);

/**
 * Weline_AiAcquisition 模块事件定义。
 */
return [
    'Weline_AiAcquisition::lead_created' => [
        'name' => __('新线索已入库'),
        'description' => __('LeadService::save 新增线索落库后派发；载荷含 lead_id / email / status / lead_type / ai_score。Care 编排器据此预建 care 会话。'),
        'doc' => 'doc/event/lead_created.md',
    ],
];
