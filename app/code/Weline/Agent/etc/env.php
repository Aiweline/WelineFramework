<?php
/**
 * Weline_Agent module environment config.
 */

return [
    'router' => 'agent',
    'backend_router' => 'agent',
    // 幻觉仿写/空成功 failover 备用模型链（2026-11-28 裸探立法）：
    // 首选 cline/nvidia/nemotron-3-ultra——3/3 工具透传 + 中文生成双通（唯一双通免费上游）；
    // auto/free 仅作末位兜底：工具透传 3/3 稳定但 zh 生成返空率 endemic，靠空成功熔断兜底拦截
    'failover_model_codes' => [
        'grok/grok-4.7',
        'cline/baidu/ernie-5.5-flash-preview:free',
        'cline/nvidia/nemotron-3.5-lightning:free',
        'cline/nvidia/nemotron-3-ultra-550b-a55b:free',
        'auto/free',
    ],
    // Humanized guided setup defaults for role configuration.
    'guided_setup' => [
        'enabled' => true,
        'default_template' => 'general_assistant',
        'default_profile' => 'multi_project',
        'max_project_count' => 200,
        'profiles' => [
            [
                'code' => 'single_project',
                'name' => '单项目',
                'description' => '适合单个项目的轻量配置。',
            ],
            [
                'code' => 'multi_project',
                'name' => '多项目',
                'description' => '适合并行管理多个项目的团队。',
            ],
            [
                'code' => 'enterprise',
                'name' => '企业治理',
                'description' => '以治理与安全为先，审批更清晰。',
            ],
        ],
        'default_model_config' => [
            'temperature' => 0.4,
            'max_tokens' => 4096,
        ],
        'steps' => [
            '选择角色模板',
            '描述业务场景与项目数量',
            '生成 AI 建议并自动填充字段',
            '检查高级设置并保存',
        ],
        'safety_first' => true,
        'show_advanced_after_suggestion' => true,
    ],
    'humanized_config' => [
        'ai_suggestion_enabled' => true,
        'quick_template_enabled' => true,
        'permission_hint_enabled' => true,
    ],
];
