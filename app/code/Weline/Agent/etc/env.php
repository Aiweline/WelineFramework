<?php
/**
 * Weline_Agent module environment config.
 */

return [
    'router' => 'agent',
    'backend_router' => 'agent',
    // 幻觉仿写/空成功 failover 备用模型链（2026-11-28 裸探立法；2026-12-08 run#166 修订；
    // 2026-12-08 run#171 再修订）：
    // 原链全为 magpie 免费池（cline/nvidia/auto），run#166 实证——主模型熔断时
    // 链上候选同时熔断 → 级联耗尽判死。run#171 再实证：免费池集体 quota 风暴
    // （rolling 600000 烧穿）时 ai_work 位全 503/empty → 链上无一活口。
    // 链尾两段兜底位，是否选用由熔断器（ModelBreakerService）+ 账户可行性门禁动态
    // 决定，不预设谁稳定：
    //   ① magpie auto/group 路由位（auto/deepseek-v4.1-flash、group/never-stuck）——
    //      实测健康（2026-12-08 真机探活返回真回复）；与免费池不同上游路由，
    //      免费池 quota 风暴时不受同病灶波及；
    //   ② 跨供应商位（supplier=ai_work）——magpie 全链熔断时的后继位
    //      （池健康动态：2026-12-08 15:22 实证四者当时全 503/empty）。
    'failover_model_codes' => [
        'grok/grok-4.7',
        'cline/baidu/ernie-5.5-flash-preview:free',
        'cline/nvidia/nemotron-3.5-lightning:free',
        'cline/nvidia/nemotron-3-ultra-550b-a55b:free',
        'auto/free',
        // magpie auto/group 路由位：免费池 quota 风暴时不同上游路由的旁路（run#171 立法）
        'auto/deepseek-v4.1-flash',
        'group/never-stuck',
        // 跨供应商兜底（supplier=ai_work）：magpie 全链熔断时的后继位（健康由门禁动态判）
        'deepseek-v4.1-flash-sg',
        'qwen3.8-flash',
        'glm-5.3-flashx',
        'kimi-k3.1-pro-highspeed',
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
