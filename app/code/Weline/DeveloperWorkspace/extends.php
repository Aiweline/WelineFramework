<?php

declare(strict_types=1);

return [
    'type' => 'module',
    'documentation' => 'extends.md',
    'extends' => [
        'PanelTabProvider' => [
            'path' => 'extends/module/Weline_DeveloperWorkspace/PanelTabProvider',
            'interface' => 'Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface',
            'description' => 'weline 面板一级/二级 Tab 清单 Provider。',
            'required' => false,
            'multiple' => true,
        ],
        'PageAuditRuleProvider' => [
            'path' => 'extends/module/Weline_DeveloperWorkspace/PageAuditRuleProvider',
            'interface' => 'Weline\DeveloperWorkspace\Interface\PageAuditRuleProviderInterface',
            'description' => '速度/规范体检规则 Provider（各模块提供自己的检查项）。',
            'required' => false,
            'multiple' => true,
        ],
    ],
];
