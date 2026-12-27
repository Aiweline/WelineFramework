<?php

declare(strict_types=1);

use LearningMcp\GuidanceWorkflowCatalog;
use LearningMcp\HardConstraintsCatalog;
use LearningMcp\HardConstraintsSymbolDsl;
use LearningMcp\HostEditorRulesGenerator;
use LearningMcp\McpSkillCatalog;
use LearningMcp\ToolService;

require dirname(__DIR__) . '/src/bootstrap.php';

$contract = GuidanceWorkflowCatalog::contract();
// prepare hot path (HC-SL); keep symbol package for form/formula/expand_via assertions
$hardConstraintsSymbolPackage = HardConstraintsCatalog::package();
// Existing summary prose assertions continue against full bodies
$hardConstraintsPackage = HardConstraintsCatalog::packageFull();
$hardRulesFlat = HardConstraintsCatalog::workflowHardRules();
$frontend = is_array($contract['frontend_development'] ?? null)
    ? $contract['frontend_development']
    : [];
$chapterDelivery = is_array($contract['chapter_delivery'] ?? null)
    ? $contract['chapter_delivery']
    : [];
$featureDeliveryUrls = is_array($contract['feature_delivery_urls'] ?? null)
    ? $contract['feature_delivery_urls']
    : [];
$closeoutReminder = is_array($contract['closeout_delivery_reminder'] ?? null)
    ? $contract['closeout_delivery_reminder']
    : [];
$webuiDefaults = is_array($chapterDelivery['webui_defaults'] ?? null)
    ? $chapterDelivery['webui_defaults']
    : [];
$visualEvidence = is_array($webuiDefaults['visual_evidence'] ?? null)
    ? $webuiDefaults['visual_evidence']
    : [];
$templateRules = is_array($contract['template_surface_rules'] ?? null)
    ? $contract['template_surface_rules']
    : [];
$required = is_array($templateRules['required'] ?? null) ? $templateRules['required'] : [];
$forbidden = is_array($templateRules['forbidden'] ?? null) ? $templateRules['forbidden'] : [];
$hardRulesRef = is_array($contract['hard_rules'] ?? null) ? $contract['hard_rules'] : [];
$hardRules = $hardRulesFlat;
$norms = is_array($frontend['norms'] ?? null) ? $frontend['norms'] : [];
// skill-v2: norms holds <=12 summaries; the rest are rule-id pointers in norm_ids.
$frontendNormIdSet = array_merge(
    array_column($norms, 'id'),
    array_map('strval', is_array($frontend['norm_ids'] ?? null) ? $frontend['norm_ids'] : []),
);
$surfaces = is_array($contract['surfaces'] ?? null) ? $contract['surfaces'] : [];
$pinned = GuidanceWorkflowCatalog::pinnedDocumentPaths();

$taglibSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_TAGLIB_UI_CONTROL] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_TAGLIB_UI_CONTROL]
    : [];
$hookSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_HOOK_EXTENSION] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_HOOK_EXTENSION]
    : [];
$eventSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_EVENT_EXTENSION] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_EVENT_EXTENSION]
    : [];
$i18nSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_TEMPLATE_I18N] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_TEMPLATE_I18N]
    : [];
$moduleUpgradeSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_MODULE_UPGRADE] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_MODULE_UPGRADE]
    : [];
$moduleI18nCsvSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_MODULE_I18N_CSV] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_MODULE_I18N_CSV]
    : [];
$webuiBrowserCloseoutSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_WEBUI_BROWSER_CLOSEOUT] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_WEBUI_BROWSER_CLOSEOUT]
    : [];
$activeHookIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('新建 hook view/hooks');
$activeTaglibIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('taglib select switcher');
$activeModuleUpgradeIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('改了 Model #[Col] 新建 Controller');
$activeI18nCsvIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('i18n csv en_US collect 翻译');
$activeWebuiCloseoutIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('后台页面验收交付 Browser 自测');
$activeClarifyIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('需求澄清 用例规格 EARS clarify');
$clarifySurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_REQUIREMENT_CLARIFY_USE_CASE] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_REQUIREMENT_CLARIFY_USE_CASE]
    : [];
$activeTeamIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('工程团队 停工汇报 子智能体');
$teamSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_ENGINEERING_TEAM] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_ENGINEERING_TEAM]
    : [];
$apiSdkSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_API_SDK_DEVELOPMENT] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_API_SDK_DEVELOPMENT]
    : [];
$widgetDevSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_WIDGET_DEVELOPMENT] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_WIDGET_DEVELOPMENT]
    : [];
$themeDevSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_THEME_DEVELOPMENT] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_THEME_DEVELOPMENT]
    : [];
$paymentDevSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_PAYMENT_DEVELOPMENT] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_PAYMENT_DEVELOPMENT]
    : [];
$ecommerceAdvisorSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_ECOMMERCE_ADVISOR] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_ECOMMERCE_ADVISOR]
    : [];
$performanceCheckSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_PERFORMANCE_CHECK] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_PERFORMANCE_CHECK]
    : [];
$promptOptimizationSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_PROMPT_OPTIMIZATION] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_PROMPT_OPTIMIZATION]
    : [];
$translationEngineerSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_TRANSLATION_ENGINEER] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_TRANSLATION_ENGINEER]
    : [];
$documentationEngineerSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_DOCUMENTATION_ENGINEER] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_DOCUMENTATION_ENGINEER]
    : [];
$visitorAnalyticsSurface = is_array($surfaces[GuidanceWorkflowCatalog::SURFACE_VISITOR_DATA_ANALYTICS] ?? null)
    ? $surfaces[GuidanceWorkflowCatalog::SURFACE_VISITOR_DATA_ANALYTICS]
    : [];
$activeWidgetIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('部件开发工程师 default_injections placement');
$activeThemeIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('主题开发工程师 Theme Token 预览三态 app/design');
$activePaymentIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('支付开发工程师 万能支付 退款 Provider');
$activeEcommerceAdvisorIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('电商顾问 结账合规 站店渠');
$activePerformanceCheckIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('性能检查工程师 HotCache N+1 慢请求');
$activePromptOptimizationIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('提示词优化工程师 技能压缩 seat_skill_mirrors');
$activeTranslationEngineerIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('翻译工程师 漏译 i18n:collect');
$activeDocumentationEngineerIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('文档工程师 文档同步 documentation_review_pass');
$activeVisitorAnalyticsIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('数据分析 像素事件 WelinePixel Visitor');
$activeCodeReviewIds = GuidanceWorkflowCatalog::resolveActiveSurfaceIds('代码复审 PR review 模块串融 website_concept_seed');
$codeReviewSurface = GuidanceWorkflowCatalog::allSurfaces()[GuidanceWorkflowCatalog::SURFACE_CODE_REVIEW] ?? [];
$engineeringTeamBundle = McpSkillCatalog::policy()['engineering_team_bundle'] ?? [];

$hasSectionIdentityNorm = false;
foreach ($norms as $norm) {
    if (is_array($norm) && ($norm['id'] ?? '') === 'section_identity') {
        $hasSectionIdentityNorm = true;
        break;
    }
}

$widgetAssetNorm = '';
foreach ($widgetDevSurface['norms'] ?? [] as $norm) {
    if (($norm['id'] ?? '') === 'widget_static_assets_bake_to_head') {
        $widgetAssetNorm = (string) ($norm['summary'] ?? '');
    }
}
$checks = [
    'widget assets expose both position spellings and body alias' => str_contains($widgetAssetNorm, 'source-postion')
        && str_contains($widgetAssetNorm, 'source-position') && str_contains($widgetAssetNorm, 'end-body')
        && str_contains($widgetAssetNorm, 'source-postion（优先）')
        && str_contains($widgetAssetNorm, 'head→footer→body')
        && str_contains($widgetAssetNorm, '无 footer 落 body 末尾'),
    'widget assets forbid all inline CSS and executable JS' => str_contains($widgetAssetNorm, '所有')
        && str_contains($widgetAssetNorm, 'style=') && str_contains($widgetAssetNorm, 'on*=')
        && !str_contains($widgetAssetNorm, '大段'),

    'surface id is frontend_development' => ($frontend['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_FRONTEND_DEVELOPMENT
        && ($frontend['label'] ?? '') === '前端开发规范',
    'session_startup_notices are pointer-only' => is_array($contract['session_startup_notices'] ?? null)
        && count($contract['session_startup_notices']) >= 2
        && count($contract['session_startup_notices']) <= 10
        && array_reduce(
            $contract['session_startup_notices'],
            static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice) && str_contains($notice, 'hard-constraints.v1')),
            false,
        )
        && array_reduce(
            $contract['session_startup_notices'],
            static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice) && str_contains($notice, 'AI硬规则索引.md')),
            false,
        )
        && !array_reduce(
            $contract['session_startup_notices'],
            static fn (bool $hit, mixed $notice): bool => $hit || (is_string($notice) && str_contains($notice, 'Weline UI 2.0') && str_contains($notice, 'w-field')),
            false,
        ),
    // 阈值随常驻硬规则 id 数量走（id 占常驻意图的 6 成），禁在本串塞正文；
    // 实测 2654，留 66 余量。要真正回到 2300 只能把 id 移出常驻指令（会削弱门禁），需单独批准。
    'startup and MCP instructions stay compact pointers' => strlen(ToolService::instructions()) < 2_720
        && strlen(json_encode($contract['session_startup_notices'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) < 2_000
        && !str_contains(ToolService::instructions(), 'required 默认 JSON 注入')
        && !str_contains(implode("\n", $contract['session_startup_notices']), 'Every feature MUST Agent-run Playwright e2e to PASS'),
    'hard_constraints package present' => is_array($hardConstraintsPackage)
        && ($hardConstraintsPackage['schema'] ?? '') === HardConstraintsCatalog::SCHEMA
        && ($hardConstraintsPackage['must_obey'] ?? false) === true
        && ($hardConstraintsPackage['authoritative_doc'] ?? '') === HardConstraintsCatalog::AUTHORITATIVE_DOC
        && is_array($hardConstraintsPackage['rules'] ?? null)
        && count($hardConstraintsPackage['rules']) >= 10
        && is_string($hardConstraintsPackage['preamble'] ?? null)
        && str_contains((string) $hardConstraintsPackage['preamble'], 'hard-constraints.v1'),
    'hard_constraints prepare package is HC-SL symbol form' => is_array($hardConstraintsSymbolPackage)
        && ($hardConstraintsSymbolPackage['form'] ?? '') === 'symbol'
        && ($hardConstraintsSymbolPackage['expand_via'] ?? '') === HardConstraintsSymbolDsl::EXPAND_VIA
        && is_array($hardConstraintsSymbolPackage['legend'] ?? null)
        && is_array($hardConstraintsSymbolPackage['rules'] ?? null)
        && count($hardConstraintsSymbolPackage['rules']) >= 10
        && !isset($hardConstraintsSymbolPackage['rules'][0]['summary'])
        && isset($hardConstraintsSymbolPackage['rules'][0]['formula'], $hardConstraintsSymbolPackage['rules'][0]['gloss_zh'])
        && (int) ($hardConstraintsSymbolPackage['token_usage']['estimated'] ?? PHP_INT_MAX)
            < HardConstraintsSymbolDsl::PACKAGE_TOKEN_BUDGET
        && ($hardConstraintsSymbolPackage['token_usage']['budget_exceeded'] ?? true) === false,
    'workflow hard_rules_ref points to HC-SL expand_via' => is_array($hardRulesRef)
        && ($hardRulesRef['expand_via'] ?? '') === HardConstraintsSymbolDsl::EXPAND_VIA
        && ($hardRulesRef['form'] ?? '') === 'symbol'
        && str_contains((string) ($hardRulesRef['note'] ?? ''), 'HC-SL')
        && !str_contains((string) ($hardRulesRef['note'] ?? ''), 'already in session'),
    'workflow_contract hard_constraints is pointer' => is_array($contract['hard_constraints'] ?? null)
        && ($contract['hard_constraints']['schema'] ?? '') === HardConstraintsCatalog::SCHEMA
        && ($contract['hard_constraints']['must_obey'] ?? false) === true
        && ($contract['hard_constraints']['source'] ?? '') === 'prepare_project.agent_guidance.hard_constraints'
        && !isset($contract['hard_constraints']['rules'])
        && !isset($contract['hard_constraints']['preamble']),
    'workflow_contract hard_rules is id index' => is_array($hardRulesRef)
        && ($hardRulesRef['schema'] ?? '') === 'hard-rules-ref.v1'
        && ($hardRulesRef['source'] ?? '') === 'prepare_project.agent_guidance.hard_constraints'
        && is_array($hardRulesRef['rule_ids'] ?? null)
        && count($hardRulesRef['rule_ids']) >= 10
        && is_array($hardRulesRef['operational_ids'] ?? null)
        && count($hardRulesRef['operational_ids']) >= 1
        && !array_is_list($hardRulesRef),
    'hard_constraints include weline_ui_theme_first' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule) && ($rule['id'] ?? '') === 'weline_ui_theme_first'),
        false,
    ),
    'hard_constraints include preview_storefront_delivery_parity' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'preview_storefront_delivery_parity'
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBIDDEN')
            && str_contains((string) ($rule['summary'] ?? ''), 'SAME business logic')
            && str_contains((string) ($rule['summary'] ?? ''), 'early-return')
            && str_contains((string) ($rule['summary'] ?? ''), 'Hook')),
        false,
    ),
    'hard_constraints include storefront_internal_url_via_url_helper' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'storefront_internal_url_via_url_helper'
            && str_contains((string) ($rule['summary'] ?? ''), '@url')
            && str_contains((string) ($rule['summary'] ?? ''), 'getUrl')
            && str_contains((string) ($rule['summary'] ?? ''), 'getPrefix')
            && (str_contains((string) ($rule['summary'] ?? ''), '禁止拼接')
                || str_contains((string) ($rule['summary'] ?? ''), 'never string-concatenated')
                || str_contains((string) ($rule['summary'] ?? ''), 'FORBIDDEN'))
            && str_contains((string) ($rule['doc'] ?? ''), '06-url')),
        false,
    ),
    'hard_constraints include theme_base_components_token_only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule) && ($rule['id'] ?? '') === 'theme_base_components_token_only'),
        false,
    ),
    'hard_constraints include theme_inverse_raised_paper_ink_pin' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_inverse_raised_paper_ink_pin'
            && str_contains((string) ($rule['summary'] ?? ''), 'WO-UI-CONTRAST-INVERSE')
            && str_contains((string) ($rule['summary'] ?? ''), '#0f1111')
            && (str_contains((string) ($rule['summary'] ?? ''), '--color-text-primary')
                || str_contains((string) ($rule['summary'] ?? ''), 'color-text-primary'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'Tokenization')
                || str_contains((string) ($rule['summary'] ?? ''), 'Token'))
            && str_contains((string) ($rule['doc'] ?? ''), 'theme-css-variables-only')),
        false,
    ),
    'hard_constraints include theme_frontend_must_obey_tokens_and_surface_roles' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_frontend_must_obey_tokens_and_surface_roles'
            && str_contains((string) ($rule['summary'] ?? ''), 'Tokenization')
            && str_contains((string) ($rule['summary'] ?? ''), 'surface')
            && (str_contains((string) ($rule['summary'] ?? ''), 'color-text-primary')
                || str_contains((string) ($rule['summary'] ?? ''), '--color-text-primary'))
            && str_contains((string) ($rule['summary'] ?? ''), 'weline-theme-development')
            && str_contains((string) ($rule['doc'] ?? ''), 'theme-css-variables-only')),
        false,
    ),
    'hard_constraints include theme_semantic_severity_tone_required' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_semantic_severity_tone_required'
            && str_contains((string) ($rule['summary'] ?? ''), 'data-tone')
            && str_contains((string) ($rule['summary'] ?? ''), 'danger')
            && (str_contains((string) ($rule['summary'] ?? ''), 'quiet')
                || str_contains((string) ($rule['summary'] ?? ''), 'neutral'))
            && str_contains((string) ($rule['doc'] ?? ''), 'theme-semantic-color-matrix')),
        false,
    ),
    'hard_constraints include theme_referenced_tokens_must_resolve' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_referenced_tokens_must_resolve'
            && str_contains((string) ($rule['summary'] ?? ''), 'dangling')
            && (str_contains((string) ($rule['summary'] ?? ''), '_dark')
                || str_contains((string) ($rule['summary'] ?? ''), 'dark'))
            && str_contains((string) ($rule['summary'] ?? ''), 'leaves')
            && str_contains((string) ($rule['doc'] ?? ''), 'theme-css-variables-only')),
        false,
    ),
    'hard_constraints include ui_skill_requires_theme_skill' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'ui_skill_requires_theme_skill'
            && str_contains((string) ($rule['summary'] ?? ''), 'weline-theme-development')
            && str_contains((string) ($rule['summary'] ?? ''), 'Forbid inventing')),
        false,
    ),
    'hard_constraints include backend_admin_ui_requires_frontend_theme_skills' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'backend_admin_ui_requires_frontend_theme_skills'
            && str_contains((string) ($rule['summary'] ?? ''), 'w-backend-page')
            && str_contains((string) ($rule['summary'] ?? ''), 'weline-theme-development')),
        false,
    ),
    'hard_constraints include css_or_theme_requires_ui_prototype_theme_skills' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'css_or_theme_requires_ui_prototype_theme_skills'
            && str_contains((string) ($rule['summary'] ?? ''), 'frontend-design')
            && str_contains((string) ($rule['summary'] ?? ''), 'prototype')
            && str_contains((string) ($rule['summary'] ?? ''), 'weline-theme-development')
            && (str_contains((string) ($rule['summary'] ?? ''), 'Tokenization')
                || str_contains((string) ($rule['summary'] ?? ''), 'Token')
                || str_contains((string) ($rule['summary'] ?? ''), '去硬编码'))
            && str_contains((string) ($rule['summary'] ?? ''), 'theme_frontend_must_obey_tokens_and_surface_roles')),
        false,
    ),
    'hard_constraints include user_image_attachment_triggers_shentu' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'user_image_attachment_triggers_shentu'
            && str_contains((string) ($rule['summary'] ?? ''), '审图')
            && str_contains((string) ($rule['summary'] ?? ''), 'image')
            && str_contains((string) ($rule['summary'] ?? ''), 'human factors')
            && str_contains((string) ($rule['summary'] ?? ''), 'frontend-design')
            && str_contains((string) ($rule['summary'] ?? ''), 'prototype')
            && str_contains((string) ($rule['doc'] ?? ''), '审图.md')),
        false,
    ),
    'hard_constraints include requirement_feature_kind_gate' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_feature_kind_gate'
            && str_contains((string) ($rule['summary'] ?? ''), 'work_kind')
            && str_contains((string) ($rule['summary'] ?? ''), 'ui_skill_decision')),
        false,
    ),
    'hard_constraints include requirement_implicit_analysis_skill_decision' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_implicit_analysis_skill_decision'
            && str_contains((string) ($rule['summary'] ?? ''), 'implicit_requirements')
            && str_contains((string) ($rule['summary'] ?? ''), 'ui_skill_decision')),
        false,
    ),
    'hard_constraints include acceptance_phase_requires_shentu' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'acceptance_phase_requires_shentu'
            && str_contains((string) ($rule['summary'] ?? ''), '审图')
            && str_contains((string) ($rule['summary'] ?? ''), 'shentu')),
        false,
    ),
    'ui_driven_development command surface and doc exist' => (static function (): bool {
        $root = dirname(__DIR__, 6);
        if (!is_dir($root . '/dev/ai-command')) {
            $root = dirname(__DIR__, 5);
        }
        $cmd = $root . '/dev/ai-command/theme/按UI开发.md';
        $skill = $root . '/app/code/Weline/Ai/doc/ai/skills/ui-driven-dev/SKILL.md';
        if (!is_file($cmd) || !is_file($skill)) {
            return false;
        }
        $cmdBody = (string) file_get_contents($cmd);
        $surface = GuidanceWorkflowCatalog::allSurfaces()[GuidanceWorkflowCatalog::SURFACE_UI_DRIVEN_DEVELOPMENT] ?? [];
        $policy = McpSkillCatalog::policy($root);
        $bundle = is_array($policy['ui_driven_development_bundle'] ?? null)
            ? $policy['ui_driven_development_bundle']
            : [];

        return ($surface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_UI_DRIVEN_DEVELOPMENT
            && ($surface['authoritative_doc'] ?? '') === 'dev/ai-command/theme/按UI开发.md'
            && str_contains($cmdBody, '按UI开发')
            && str_contains($cmdBody, '截图')
            && str_contains($cmdBody, '参考 UI')
            && ($bundle['command_path'] ?? '') === 'dev/ai-command/theme/按UI开发.md'
            && in_array('按UI开发', $bundle['triggers'] ?? [], true);
    })(),
    'hard_constraints include closeout_requires_huishen' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'closeout_requires_huishen'
            && str_contains((string) ($rule['summary'] ?? ''), '汇审')
            && str_contains((string) ($rule['summary'] ?? ''), 'huishen_notes')),
        false,
    ),
    'hard_constraints include theme_address_for_region_pickers' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_address_for_region_pickers'
            && str_contains((string) ($rule['summary'] ?? ''), '<w:theme:address>')),
        false,
    ),
    'hard_constraints include weline_ui_floating_primitives' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule) && ($rule['id'] ?? '') === 'weline_ui_floating_primitives'),
        false,
    ),
    'hard_constraints include no_native_js_dialogs' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'no_native_js_dialogs'
            && str_contains((string) ($rule['summary'] ?? ''), 'window.alert')
            && str_contains((string) ($rule['summary'] ?? ''), 'Weline.UI.toast')),
        false,
    ),
    'hard_constraints include frontend_unified_content_container' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'frontend_unified_content_container'
            && str_contains((string) ($rule['summary'] ?? ''), 'never invent a private page container')),
        false,
    ),
    'hard_constraints include theme_js_module_declare_only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule) && ($rule['id'] ?? '') === 'theme_js_module_declare_only'),
        false,
    ),
    'hard_constraints include weline_js_loader_framework_only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'weline_js_loader_framework_only'
            && str_contains((string) ($rule['summary'] ?? ''), 'MANDATORY')
            && str_contains((string) ($rule['summary'] ?? ''), 'ModuleLoader core only')
            && str_contains((string) ($rule['summary'] ?? ''), 'account')
            && str_contains((string) ($rule['summary'] ?? ''), 'cart')
            && str_contains((string) ($rule['summary'] ?? ''), 'maintenance')
            && str_contains((string) ($rule['summary'] ?? ''), 'NOT account')
            && !str_contains((string) ($rule['summary'] ?? ''), 'Core aliases allowed: api / account')),
        false,
    ),
    'hard_constraints include dom_mutation_observe_via_weline_dom' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'dom_mutation_observe_via_weline_dom'
            && str_contains((string) ($rule['summary'] ?? ''), 'MANDATORY architecture')
            && str_contains((string) ($rule['summary'] ?? ''), 'Weline.dom.observe')
            && str_contains((string) ($rule['summary'] ?? ''), 'shared coalesced bus')
            && str_contains((string) ($rule['doc'] ?? ''), 'DOM-Mutation观察总线')),
        false,
    ),
    'hard_constraints include at_lang_no_unquoted_comma' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule) && ($rule['id'] ?? '') === 'at_lang_no_unquoted_comma'),
        false,
    ),
    'hard_constraints include no_php_tags_in_comments' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'no_php_tags_in_comments'
            && str_contains((string) ($rule['summary'] ?? ''), 'inside comments')
            && str_contains((string) ($rule['summary'] ?? ''), 'not ordinary commented-out')),
        false,
    ),
    'hard_constraints omit cancelled cache_lookup_tier_process_shared_db' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule) && ($rule['id'] ?? '') === 'cache_lookup_tier_process_shared_db'),
        false,
    ) === false,
    'hard_constraints include chinese_comments_friendly_style' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'chinese_comments_friendly_style'
            && str_contains((string) ($rule['summary'] ?? ''), 'Simplified Chinese')
            && str_contains((string) ($rule['summary'] ?? ''), 'friendly')),
        false,
    ),
    'hard_constraints include browser_operator_self_test' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'browser_operator_self_test'
            && str_contains((string) ($rule['summary'] ?? ''), '真机 Web 测试')
            && str_contains((string) ($rule['summary'] ?? ''), 'browser_click')
            && str_contains((string) ($rule['summary'] ?? ''), 'Runtime.evaluate')
            && str_contains((string) ($rule['summary'] ?? ''), 'acceptance-before-user-report.mdc')),
        false,
    ),
    'hard_constraints include browser_operator_non_preemptive' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'browser_operator_non_preemptive'
            && str_contains((string) ($rule['summary'] ?? ''), 'VIRTUAL')
            && str_contains((string) ($rule['summary'] ?? ''), 'BACKGROUND')
            && str_contains((string) ($rule['summary'] ?? ''), 'position')
            && str_contains((string) ($rule['summary'] ?? ''), 'active')
            && str_contains((string) ($rule['summary'] ?? ''), 'mouse')
            && str_contains((string) ($rule['summary'] ?? ''), 'keyboard')
            && str_contains((string) ($rule['summary'] ?? ''), 'browser-operator-non-preemptive.mdc')),
        false,
    ),
    'hard_constraints include ui_feature_requires_e2e' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'ui_feature_requires_e2e'
            && str_contains((string) ($rule['summary'] ?? ''), 'work_kind=feature')
            && str_contains((string) ($rule['summary'] ?? ''), 'SIMPLE EXEMPTION')
            && str_contains((string) ($rule['summary'] ?? ''), 'WB-OP')),
        false,
    ),
    'hard_constraints include forbid_user_manual_test_handoff' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'forbid_user_manual_test_handoff'
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT ask the user to test')
            && str_contains((string) ($rule['summary'] ?? ''), 'login credentials')
            && str_contains((string) ($rule['summary'] ?? ''), 'admin/admin')),
        false,
    ),
    'hard_constraints include acceptance_real_business_pathway' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'acceptance_real_business_pathway'
            && str_contains((string) ($rule['summary'] ?? ''), 'REAL business-pathway')
            && str_contains((string) ($rule['summary'] ?? ''), 'order_uuid')
            && str_contains((string) ($rule['summary'] ?? ''), 'shell-only')),
        false,
    ),
    'hard_constraints include tester_tests_must_be_real' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'tester_tests_must_be_real'
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST be real')
            && (str_contains((string) ($rule['summary'] ?? ''), 'fake fixtures')
                || str_contains((string) ($rule['summary'] ?? ''), 'invent'))
            && str_contains((string) ($rule['summary'] ?? ''), 'PASS')),
        false,
    ),
    'hard_constraints include browser_strip_automation_flags' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'browser_strip_automation_flags'
            && str_contains((string) ($rule['summary'] ?? ''), 'navigator.webdriver')
            && (str_contains((string) ($rule['summary'] ?? ''), 'AutomationControlled')
                || str_contains((string) ($rule['summary'] ?? ''), 'enable-automation'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'reCAPTCHA')
                || str_contains((string) ($rule['summary'] ?? ''), 'captcha'))),
        false,
    ),
    'hard_constraints include e2e_playwright_headless_default' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'e2e_playwright_headless_default'
            && str_contains((string) ($rule['summary'] ?? ''), 'headless')
            && str_contains((string) ($rule['summary'] ?? ''), '--headed')),
        false,
    ),
    'hard_constraints include e2e_playwright_formal_runner_only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'e2e_playwright_formal_runner_only'
            && str_contains((string) ($rule['summary'] ?? ''), 'formal runner')
            && str_contains((string) ($rule['summary'] ?? ''), 'node -e')
            && str_contains((string) ($rule['summary'] ?? ''), 'chromium.launch')),
        false,
    ),
    'hard_constraints include e2e_ai_record_into_module_formal_path' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'e2e_ai_record_into_module_formal_path'
            && str_contains((string) ($rule['summary'] ?? ''), 'test/e2e')
            && str_contains((string) ($rule['summary'] ?? ''), 'data-testid')
            && str_contains((string) ($rule['summary'] ?? ''), 'formal runner')),
        false,
    ),
    'hard_constraints include full_release_requires_commerce_pathway_e2e' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'full_release_requires_commerce_pathway_e2e'
            && str_contains((string) ($rule['summary'] ?? ''), 'commerce-release')
            && str_contains((string) ($rule['summary'] ?? ''), 'FULL RELEASE')
            && str_contains((string) ($rule['summary'] ?? ''), 'FAIL')),
        false,
    ),
    'hard_constraints include automation_test_report_durable_evidence' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'automation_test_report_durable_evidence'
            && str_contains((string) ($rule['summary'] ?? ''), 'PERSIST')
            && str_contains((string) ($rule['summary'] ?? ''), 'order_uuid')
            && str_contains((string) ($rule['summary'] ?? ''), 'user_facing_brief_plain_report')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBIDDEN')),
        false,
    ),
    'hard_constraints include browser_cache_disabled_on_open' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'browser_cache_disabled_on_open'
            && str_contains((string) ($rule['summary'] ?? ''), 'setCacheDisabled')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBIDDEN')
            && str_contains((string) ($rule['summary'] ?? ''), 'Page.reload')
            && str_contains((string) ($rule['summary'] ?? ''), '_wb_nc')
            && str_contains((string) ($rule['summary'] ?? ''), 'w_fpc_pierce')
            && str_contains((string) ($rule['summary'] ?? ''), 'FALSE PASS')),
        false,
    ),
    'hard_constraints include browser_release_after_delivery' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'browser_release_after_delivery'
            && str_contains((string) ($rule['summary'] ?? ''), 'close')
            && str_contains((string) ($rule['summary'] ?? ''), '交付地址')),
        false,
    ),
    'hard_constraints include browser_operator_fail_closed_release' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'browser_operator_fail_closed_release'
            && str_contains((string) ($rule['summary'] ?? ''), 'curl')
            && str_contains((string) ($rule['summary'] ?? ''), 'max-time')
            && str_contains((string) ($rule['summary'] ?? ''), 'fail-closed')
            && str_contains((string) ($rule['summary'] ?? ''), 'unlock')),
        false,
    ),
    'hard_constraints include cursor_debug_csp_developer_tooling' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'cursor_debug_csp_developer_tooling'
            && str_contains((string) ($rule['summary'] ?? ''), 'csp_developer_tooling')
            && str_contains((string) ($rule['summary'] ?? ''), '127.0.0.1:7277')
            && str_contains((string) ($rule['summary'] ?? ''), 'DEV')),
        false,
    ),
    'hard_constraints include image_explicit_width_height_css' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'image_explicit_width_height_css'
            && str_contains((string) ($rule['summary'] ?? ''), 'width')
            && str_contains((string) ($rule['summary'] ?? ''), 'CLS')
            && str_contains((string) ($rule['summary'] ?? ''), 'file:image')),
        false,
    ),
    'hard_constraints feature_delivery_urls requires section' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'feature_delivery_urls'
            && str_contains((string) ($rule['summary'] ?? ''), '交付地址')
            && str_contains((string) ($rule['summary'] ?? ''), 'w_fpc_pierce')
            && str_contains((string) ($rule['summary'] ?? ''), 'browser_release_after_delivery')),
        false,
    ),
    'hard_constraints include architecture_first_for_requirements' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'architecture_first_for_requirements'
            && str_contains((string) ($rule['summary'] ?? ''), 'architecture')),
        false,
    ),
    'hard_constraints include architecture_grade_change_only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'architecture_grade_change_only'
            && str_contains((string) ($rule['summary'] ?? ''), 'SERIOUS')
            && str_contains((string) ($rule['summary'] ?? ''), 'CONTEXT-CARRIED')
            && str_contains((string) ($rule['summary'] ?? ''), 'architecture-grade')
            && str_contains((string) ($rule['summary'] ?? ''), 're-call prepare_project')),
        false,
    ),
    'hard_constraints include intent_lane_router' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'intent_lane_router'
            && str_contains((string) ($rule['summary'] ?? ''), 'engineering|opc_obc|content_ops|website_ops|chat')
            && str_contains((string) ($rule['summary'] ?? ''), 'weline-lane-router')
            && str_contains((string) ($rule['summary'] ?? ''), 'intent-lane-router.mdc')),
        false,
    ),
    'hard_constraints include requirement_engineering_grade_gate' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_engineering_grade_gate'
            && str_contains((string) ($rule['summary'] ?? ''), 'request_grade')
            && str_contains((string) ($rule['summary'] ?? ''), 'engineering|content_ops|chat')
            && str_contains((string) ($rule['summary'] ?? ''), 'architecture-level')
            && str_contains((string) ($rule['summary'] ?? ''), 'quick patch')
            && str_contains((string) ($rule['summary'] ?? ''), 'requirement-engineering-grade-gate.mdc')),
        false,
    ),
    'hard_constraints include requirement_scan_architecture_smell_gate' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_scan_architecture_smell_gate'
            && str_contains((string) ($rule['summary'] ?? ''), 'patch-grade')
            && str_contains((string) ($rule['summary'] ?? ''), '架构隐患/周边发现')
            && str_contains((string) ($rule['summary'] ?? ''), 'USER decides')
            && str_contains((string) ($rule['summary'] ?? ''), 'requirement-scan-architecture-smell-gate.mdc')),
        false,
    ),
    'hard_constraints include business_forbids_sql_dialect' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'business_forbids_sql_dialect'
            && str_contains((string) ($rule['summary'] ?? ''), 'SERIOUS')
            && str_contains((string) ($rule['summary'] ?? ''), 'ORM database bottom layer')
            && str_contains((string) ($rule['summary'] ?? ''), 'ON CONFLICT')
            && str_contains((string) ($rule['summary'] ?? ''), 'Connection/Adapter')
            && str_contains((string) ($rule['summary'] ?? ''), 'business-forbids-sql-dialect.mdc')),
        false,
    ),
    'mcpInstructions carry architecture_grade_change_only' => str_contains(
        (string) \LearningMcp\HardConstraintsCatalog::mcpInstructions(),
        'architecture_grade_change_only'
    ),
    'mcpInstructions carry intent_lane_router' => str_contains(
        (string) \LearningMcp\HardConstraintsCatalog::mcpInstructions(),
        'intent_lane_router'
    ),
    'mcpInstructions carry requirement_engineering_grade_gate' => str_contains(
        (string) \LearningMcp\HardConstraintsCatalog::mcpInstructions(),
        'requirement_engineering_grade_gate'
    ),
    'mcpInstructions carry requirement_scan_architecture_smell_gate' => str_contains(
        (string) \LearningMcp\HardConstraintsCatalog::mcpInstructions(),
        'requirement_scan_architecture_smell_gate'
    ),
    'mcpInstructions carry business_forbids_sql_dialect' => str_contains(
        (string) \LearningMcp\HardConstraintsCatalog::mcpInstructions(),
        'business_forbids_sql_dialect'
    ),
    'hard_constraints include requirement_framework_scrutiny' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_framework_scrutiny'
            && str_contains((string) ($rule['summary'] ?? ''), 'requirement_scrutiny')
            && str_contains((string) ($rule['summary'] ?? ''), '需求纠偏')),
        false,
    ),
    'hard_constraints include framework_decoupled_only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'framework_decoupled_only'
            && str_contains((string) ($rule['summary'] ?? ''), 'decoupled')
            && str_contains((string) ($rule['summary'] ?? ''), '耦合提示')),
        false,
    ),
    'hard_constraints include runtime_orchestrator_no_business_hardcode' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'runtime_orchestrator_no_business_hardcode'
            && str_contains((string) ($rule['summary'] ?? ''), 'SERIOUS')
            && str_contains((string) ($rule['summary'] ?? ''), 'WlsRuntime')
            && str_contains((string) ($rule['summary'] ?? ''), 'FpcWarmupProvider')
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT hardcode')),
        false,
    ),
    'hard_constraints include website_concept_seed_not_in_modules' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'website_concept_seed_not_in_modules'
            && str_contains((string) ($rule['summary'] ?? ''), 'SERIOUS')
            && str_contains((string) ($rule['summary'] ?? ''), 'CONTEXT-CARRIED')
            && str_contains((string) ($rule['summary'] ?? ''), 'ABSTRACT')
            && str_contains((string) ($rule['summary'] ?? ''), 'NOT a denylist')
            && str_contains((string) ($rule['summary'] ?? ''), 'future website/theme')
            && str_contains((string) ($rule['summary'] ?? ''), 'app/design')),
        false,
    ),
    'mcpInstructions carry website_concept_seed_not_in_modules' => str_contains(
        (string) \LearningMcp\HardConstraintsCatalog::mcpInstructions(),
        'website_concept_seed_not_in_modules'
    ),
    'hard_constraints include code_review_for_module_boundary' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'code_review_for_module_boundary'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:代码复审:')
            && str_contains((string) ($rule['summary'] ?? ''), 'code_review')
            && str_contains((string) ($rule['summary'] ?? ''), 'website_concept_seed_not_in_modules')),
        false,
    ),
    'hard_constraints include shell_provider_business_isomorph' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'shell_provider_business_isomorph'
            && str_contains((string) ($rule['summary'] ?? ''), 'Provider')
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT reimplement')),
        false,
    ),
    'mandatory_before_code includes requirements_confirmed_or_scoped' => in_array(
        'requirements_confirmed_or_scoped',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_code includes requirement_framework_scrutiny' => in_array(
        'requirement_framework_scrutiny',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_code includes architecture_mapped_to_requirements' => in_array(
        'architecture_mapped_to_requirements',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_code includes framework_decoupled_design' => in_array(
        'framework_decoupled_design',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_closeout includes requirement_scrutiny_reported' => in_array(
        'requirement_scrutiny_reported',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'mandatory_before_closeout includes coupling_findings_reported' => in_array(
        'coupling_findings_reported',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'closeout reminder requires requirement scrutiny report' => (bool) ($contract['closeout_delivery_reminder']['requirement_scrutiny_report_required'] ?? false)
        && (($contract['closeout_delivery_reminder']['requirement_scrutiny_section_title'] ?? '') === '需求纠偏'),
    'closeout reminder requires coupling report' => (bool) ($contract['closeout_delivery_reminder']['coupling_report_required'] ?? false)
        && (($contract['closeout_delivery_reminder']['coupling_section_title'] ?? '') === '耦合提示'),
    'closeout reminder requires task drift self check' => (bool) ($contract['closeout_delivery_reminder']['task_drift_self_check_required'] ?? false)
        && (($contract['closeout_delivery_reminder']['task_drift_section_title'] ?? '') === '任务漂移自查')
        && in_array('task_drift_self_checked', is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [], true),
    'closeout reminder requires genuine completion evidence check' => (bool) ($contract['closeout_delivery_reminder']['genuine_completion_check_required'] ?? false)
        && (($contract['closeout_delivery_reminder']['genuine_completion_section_title'] ?? '') === '真完成核验')
        && in_array('genuine_completion_evidence_verified', is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [], true),
    'hard constraint catalog defines task drift and genuine completion gate' => in_array(
        'closeout_task_drift_and_genuine_completion_gate',
        array_column(is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [], 'id'),
        true,
    ) && (static function (): bool {
        $ids = GuidanceWorkflowCatalog::forTask('改一个后台按钮')['mandatory_before_closeout'] ?? [];
        return in_array('task_drift_self_checked', $ids, true) && in_array('genuine_completion_evidence_verified', $ids, true);
    })(),
    'hard_constraints include plan_todo_evidence_closeout' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'plan_todo_evidence_closeout'
            && str_contains((string) ($rule['summary'] ?? ''), 'evidence')),
        false,
    ),
    'hard_constraints include agent_self_verify_before_done' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'agent_self_verify_before_done'
            && str_contains((string) ($rule['summary'] ?? ''), 'self-verify')
            && str_contains((string) ($rule['summary'] ?? ''), 'evidence')),
        false,
    ),
    'hard_constraints include local_verify_before_change_and_after_deploy' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'local_verify_before_change_and_after_deploy'
            && str_contains((string) ($rule['summary'] ?? ''), 'LOCAL VERIFY FIRST')
            && str_contains((string) ($rule['summary'] ?? ''), 'VERIFY PRODUCTION AGAIN')
            && str_contains((string) ($rule['summary'] ?? ''), '线上复验未完成')
            && str_contains((string) ($rule['summary'] ?? ''), 'runtime_status_query_local_first')),
        false,
    ),
    'hard_constraints include no_legacy_code_accumulation_on_change' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'no_legacy_code_accumulation_on_change'
            && str_contains((string) ($rule['summary'] ?? ''), 'SAME CHANGE SET = SAME CLEANUP')
            && str_contains((string) ($rule['summary'] ?? ''), 'NO DANGLING REFERENCES')
            && str_contains((string) ($rule['summary'] ?? ''), '@deprecated')
            && str_contains((string) ($rule['summary'] ?? ''), 'preserve_dirty_workspace')),
        false,
    ),
    'hard_constraints include no_error_masking_or_patch_workaround' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'no_error_masking_or_patch_workaround'
            && str_contains((string) ($rule['summary'] ?? ''), 'NO NEGATIVE ERROR MASKING')
            && str_contains((string) ($rule['summary'] ?? ''), 'NO PATCH-STYLE FIX')
            && str_contains((string) ($rule['summary'] ?? ''), 'ALLOWED (not masking)')
            && str_contains((string) ($rule['summary'] ?? ''), 'agent_self_verify_before_done')),
        false,
    ),
    'mandatory_before_code includes prepare_project_hard_constraints_when_mcp_attached' => in_array(
        'prepare_project_hard_constraints_when_mcp_attached',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_code includes optional_resolve_task_context_or_get_skill' => in_array(
        'optional_resolve_task_context_or_get_skill',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_code is read-only MCP plus engineering gates' => ($contract['mandatory_before_code'] ?? null) === [
        'requirements_confirmed_or_scoped',
        'work_kind_feature_or_non_feature_classified',
        'requirement_fe_be_scope_analyzed',
        'requirement_clarify_use_case_spec',
        'host_plan_mode_enabled_or_simple_skip',
        'engineering_team_staffed_or_exempt',
        'feature_prototype_and_ui_participation_when_feature',
        'requirement_framework_scrutiny',
        'requirement_cross_layer_impact_gate',
        'architecture_mapped_to_requirements',
        'architecture_design_structured',
        'framework_decoupled_design',
        'extension_point_selected',
        'prepare_project_hard_constraints_when_mcp_attached',
        'optional_resolve_task_context_or_get_skill',
        'acceptance_items_planned',
        'use_cases_mapped_to_acceptance',
        'tdd_unit_acceptance_planned',
        'shentu_acceptance_planned_when_feature',
        'webui_acceptance_cases_agreed_for_web_surface',
        'chapter_acceptance_defined_if_multi_chapter_plan',
    ],
    'hard_constraints include requirement_clarify_use_case_spec' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_clarify_use_case_spec'
            && str_contains((string) ($rule['summary'] ?? ''), 'EARS')
            && str_contains((string) ($rule['summary'] ?? ''), 'doc/开发/spec')),
        false,
    ),
    'hard_constraints include host_plan_mode_for_planning' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'host_plan_mode_for_planning'
            && str_contains((string) ($rule['summary'] ?? ''), 'Plan Mode')
            && str_contains((string) ($rule['summary'] ?? ''), 'SIMPLE SKIP')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_complete_self_review_then_implement')
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID stopping to ask')
                || str_contains((string) ($rule['summary'] ?? ''), 'FORBID waiting for the user to click'))),
        false,
    ),
    'hard_constraints include plan_complete_self_review_then_implement' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'plan_complete_self_review_then_implement'
            && str_contains((string) ($rule['summary'] ?? ''), 'self-review')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_three_lenses')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_requires_code_evidence')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_requires_impact_surface')
            && str_contains((string) ($rule['summary'] ?? ''), 'scheme_requires_architecture_review')
            && str_contains((string) ($rule['summary'] ?? ''), 'SwitchMode')
            && (str_contains((string) ($rule['summary'] ?? ''), 'Build')
                || str_contains((string) ($rule['summary'] ?? ''), '批准'))
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBID')),
        false,
    ),
    'hard_constraints include plan_review_three_lenses' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'plan_review_three_lenses'
            && str_contains((string) ($rule['summary'] ?? ''), 'THREE independent review lenses')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_requires_code_evidence')
            && str_contains((string) ($rule['summary'] ?? ''), 'scheme_requires_architecture_review')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_requires_impact_surface')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBID 通过')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan-review-three-lenses.mdc')),
        false,
    ),
    'hard_constraints include host_delegate_explore_plan_review_to_codex_cli' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'host_delegate_explore_plan_review_to_codex_cli'
            && str_contains((string) ($rule['summary'] ?? ''), 'OPT-IN')
            && str_contains((string) ($rule['summary'] ?? ''), 'did NOT mention Codex')
            && str_contains((string) ($rule['summary'] ?? ''), 'codex exec')
            && str_contains((string) ($rule['summary'] ?? ''), 'codex review')
            && str_contains((string) ($rule['summary'] ?? ''), 'Cursor')
            && str_contains((string) ($rule['summary'] ?? ''), 'content_ops_skills_skip_mcp')
            && str_contains((string) ($rule['summary'] ?? ''), 'knowledge.codex.enabled')
            && (str_contains((string) ($rule['summary'] ?? ''), '-m') || str_contains((string) ($rule['summary'] ?? ''), '--model'))
            && str_contains((string) ($rule['summary'] ?? ''), 'host_plan_mode_for_planning')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_content_focus_only')
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID spawning')
                || str_contains((string) ($rule['summary'] ?? ''), 'nested'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'vague')
                || str_contains((string) ($rule['summary'] ?? ''), 'second'))
            && str_contains((string) ($rule['summary'] ?? ''), '正在工作')
            && str_contains((string) ($rule['summary'] ?? ''), 'silent')),
        false,
    ),
    'hostCodexDelegation schema and plan contract' => (static function () use ($hardConstraintsPackage): bool {
        $delegation = HardConstraintsCatalog::hostCodexDelegation();
        $sections = $delegation['plan_content_contract']['sections_only'] ?? null;
        $planTpl = (string) ($delegation['plan_command_template'] ?? '');
        $reviewTpl = (string) ($delegation['review_command_template'] ?? '');
        $fallbackWhen = $delegation['fallback']['when'] ?? [];
        $pkgDelegation = $hardConstraintsPackage['host_codex_delegation'] ?? null;
        $visible = $delegation['user_visible_status'] ?? null;
        $optIn = $delegation['opt_in'] ?? null;

        return ($delegation['schema_version'] ?? '') === 'host-codex-delegation.v1'
            && ($delegation['policy_id'] ?? '') === 'host_delegate_explore_plan_review_to_codex_cli'
            && ($delegation['enabled_when'] ?? '') === 'user_explicitly_mentions_codex_and_codex_cli_available_and_host_is_not_codex'
            && ($delegation['independent_of_nested_planner'] ?? false) === true
            && ($delegation['native_codex_recursion_guard']['when_host_is_codex'] ?? '') === 'do_not_spawn_nested_codex'
            && ($delegation['model_policy']['model_argument_forbidden'] ?? false) === true
            && is_array($optIn)
            && ($optIn['required'] ?? false) === true
            && ($optIn['forbid_auto_delegate_on_cli_presence_alone'] ?? false) === true
            && ($optIn['gate'] ?? '') === 'user_message_mentions_codex'
            && is_array($optIn['trigger_tokens'] ?? null)
            && in_array('Codex', $optIn['trigger_tokens'], true)
            && is_array($sections)
            && $sections === ['背景', '方案', '细节']
            && str_contains($planTpl, 'read-only')
            && str_contains($planTpl, 'approval_policy="never"')
            && str_contains($planTpl, 'printf')
            && str_contains($planTpl, '$PLAN_PROMPT')
            && str_contains($reviewTpl, '--uncommitted')
            && str_contains($reviewTpl, 'cd "$REPOSITORY"')
            && is_string($delegation['plan_prompt'] ?? null)
            && is_string($delegation['review_prompt'] ?? null)
            && str_contains((string) $delegation['plan_prompt'], '背景')
            && !preg_match('/(^|\\s)-m(\\s|=|$)/', $planTpl)
            && !str_contains($planTpl, '--model')
            && !preg_match('/(^|\\s)-m(\\s|=|$)/', $reviewTpl)
            && !str_contains($reviewTpl, '--model')
            && is_array($fallbackWhen)
            && in_array('cli_missing', $fallbackWhen, true)
            && in_array('not_executable', $fallbackWhen, true)
            && in_array('authentication_failure', $fallbackWhen, true)
            && in_array('timeout', $fallbackWhen, true)
            && in_array('invalid_output', $fallbackWhen, true)
            && is_array($pkgDelegation)
            && ($pkgDelegation['policy_id'] ?? '') === 'host_delegate_explore_plan_review_to_codex_cli'
            && is_array($visible)
            && ($visible['required'] ?? false) === true
            && ($visible['forbid_silent_delegation'] ?? false) === true
            && ($visible['announce_in_chat_before_launch'] ?? false) === true
            && is_array($visible['must_include_tokens'] ?? null)
            && in_array('Codex', $visible['must_include_tokens'], true)
            && in_array('正在工作', $visible['must_include_tokens'], true)
            && str_contains((string) ($visible['phrases']['start_zh'] ?? ''), 'Codex 正在工作');
    })(),
    'hard_constraints include plan_content_focus_only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'plan_content_focus_only'
            && str_contains((string) ($rule['summary'] ?? ''), '背景')
            && str_contains((string) ($rule['summary'] ?? ''), '方案')
            && str_contains((string) ($rule['summary'] ?? ''), '细节')
            && str_contains((string) ($rule['summary'] ?? ''), 'topic drift')),
        false,
    ),
    'hard_constraints include plan_implementability_checklist' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'plan_implementability_checklist'
            && str_contains((string) ($rule['summary'] ?? ''), 'feasibility')
            && str_contains((string) ($rule['summary'] ?? ''), 'nfr')
            && str_contains((string) ($rule['summary'] ?? ''), 'THREE shells')
            && str_contains((string) ($rule['summary'] ?? ''), 'align-freeze')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan-implementability-checklist.mdc')),
        false,
    ),
    'hard_constraints include plan_review_requires_code_evidence' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'plan_review_requires_code_evidence'
            && str_contains((string) ($rule['summary'] ?? ''), 'PROBE')
            && str_contains((string) ($rule['summary'] ?? ''), '是否通过')
            && str_contains((string) ($rule['summary'] ?? ''), 'LAST')
            && str_contains((string) ($rule['summary'] ?? ''), '未探测，暂不结论')
            && str_contains((string) ($rule['summary'] ?? ''), '空想')),
        false,
    ),
    'hard_constraints include plan_review_requires_impact_surface' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'plan_review_requires_impact_surface'
            && str_contains((string) ($rule['summary'] ?? ''), 'Weline MCP')
            && str_contains((string) ($rule['summary'] ?? ''), 'host-native')
            && str_contains((string) ($rule['summary'] ?? ''), '未探测影响面，暂不结论')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan-review-requires-impact-surface.mdc')),
        false,
    ),
    'hard_constraints include scheme_requires_architecture_review' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'scheme_requires_architecture_review'
            && str_contains((string) ($rule['summary'] ?? ''), 'ANY engineering')
            && str_contains((string) ($rule['summary'] ?? ''), 'mechanism')
            && str_contains((string) ($rule['summary'] ?? ''), 'owning_module')
            && str_contains((string) ($rule['summary'] ?? ''), 'not_to_do')
            && str_contains((string) ($rule['summary'] ?? ''), 'architecture-grade')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_complexity=simple')
            && str_contains((string) ($rule['summary'] ?? ''), 'scheme-requires-architecture-review.mdc')),
        false,
    ),
    'hard_constraints include user_facing_verdict_last' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'user_facing_verdict_last'
            && str_contains((string) ($rule['summary'] ?? ''), 'LAST')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBID mid-reply')
            && str_contains((string) ($rule['summary'] ?? ''), 'form-matched')
            && str_contains((string) ($rule['summary'] ?? ''), 'user-facing-verdict-last.mdc')),
        false,
    ),
    'hard_constraints include user_facing_brief_plain_report' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'user_facing_brief_plain_report'
            && str_contains((string) ($rule['summary'] ?? ''), '问题：')
            && str_contains((string) ($rule['summary'] ?? ''), '结论：')
            && str_contains((string) ($rule['summary'] ?? ''), '≤5 lines')
            && str_contains((string) ($rule['summary'] ?? ''), '已完成')
            && str_contains((string) ($rule['summary'] ?? ''), '简述')
            && str_contains((string) ($rule['summary'] ?? ''), 'NOT 「减速」')
            && str_contains((string) ($rule['summary'] ?? ''), 'self-store')
            && str_contains((string) ($rule['summary'] ?? ''), 'user_facing_verdict_last')
            && str_contains((string) ($rule['summary'] ?? ''), 'user-facing-brief-plain-report.mdc')),
        false,
    ),
    'hard_constraints include requirement_acceptance_always' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_acceptance_always'
            && str_contains((string) ($rule['summary'] ?? ''), 'WB-OP')
            && str_contains((string) ($rule['summary'] ?? ''), '真机 Web 测试')
            && str_contains((string) ($rule['summary'] ?? ''), 'browser_click')
            && str_contains((string) ($rule['summary'] ?? ''), 'Runtime.evaluate')
            && str_contains((string) ($rule['summary'] ?? ''), 'acceptance-before-user-report.mdc')),
        false,
    ),
    'hard_constraints include requirement_use_case_closed_loop_acceptance' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_use_case_closed_loop_acceptance'
            && str_contains((string) ($rule['summary'] ?? ''), 'covers_use_cases')
            && str_contains((string) ($rule['summary'] ?? ''), '需求用例闭环验收未完成')
            && str_contains((string) ($rule['summary'] ?? ''), '任何需求都要用例闭环验收')
            && str_contains((string) ($rule['summary'] ?? ''), '实际真机测试闭环')
            && str_contains((string) ($rule['summary'] ?? ''), 'WB-OP')),
        false,
    ),
    'hard_constraints include real_machine_usecases_not_unit_tests' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'real_machine_usecases_not_unit_tests'
            && str_contains((string) ($rule['summary'] ?? ''), 'UT≠交付')
            && str_contains((string) ($rule['summary'] ?? ''), 'PHPUnit')
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT substitute')
            && str_contains((string) ($rule['summary'] ?? ''), 'real-machine-usecases-not-unit-tests.mdc')),
        false,
    ),
    'hard_constraints include requirement_fe_be_scope_analysis' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_fe_be_scope_analysis'
            && str_contains((string) ($rule['summary'] ?? ''), 'frontend')
            && str_contains((string) ($rule['summary'] ?? ''), 'backend')),
        false,
    ),
    'hard_constraints ui_skill_surface includes humanization complaints' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'ui_skill_surface_signal_gate'
            && str_contains((string) ($rule['summary'] ?? ''), '不够人性化')
            && str_contains((string) ($rule['summary'] ?? ''), '被吐槽')),
        false,
    ),
    'mandatory_before_code includes requirement_clarify_use_case_spec' => in_array(
        'requirement_clarify_use_case_spec',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_code includes host_plan_mode_enabled_or_simple_skip' => in_array(
        'host_plan_mode_enabled_or_simple_skip',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_code includes engineering_team_staffed_or_exempt' => in_array(
        'engineering_team_staffed_or_exempt',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'hard_constraints include engineering_team_for_new_requirements' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'engineering_team_for_new_requirements'
            && str_contains((string) ($rule['summary'] ?? ''), '停工')
            && str_contains((string) ($rule['summary'] ?? ''), 'simple')
            && str_contains((string) ($rule['summary'] ?? ''), 'work_scale=tiny')
            && str_contains((string) ($rule['summary'] ?? ''), '产品优化')
            && str_contains((string) ($rule['summary'] ?? ''), 'dev/team/')
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:架构师:')
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:项目经理:')
            && str_contains((string) ($rule['summary'] ?? ''), 'ONE_SEAT_ONE_AGENT')
            && str_contains((string) ($rule['summary'] ?? ''), 'PEER_TALK_VIA_CHANNEL')
            && str_contains((string) ($rule['summary'] ?? ''), '监工')
            && str_contains((string) ($rule['summary'] ?? ''), 'admin/admin')
            && str_contains((string) ($rule['summary'] ?? ''), 'DUAL TRACK')
            && str_contains((string) ($rule['summary'] ?? ''), 'acceptance-ui.md')
            && str_contains((string) ($rule['summary'] ?? ''), 'FRAMEWORK FIRST')
            && str_contains((string) ($rule['summary'] ?? ''), '扩展点')
            && str_contains((string) ($rule['summary'] ?? ''), 'component-negotiate.md')
            && str_contains((string) ($rule['summary'] ?? ''), 'SEAT_SKILL_MIRRORS')
            && str_contains((string) ($rule['summary'] ?? ''), 'module_doc_forbids_ephemeral_work_artifacts')),
        false,
    ),
    'hard_constraints include findings_wake_pm' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'findings_wake_pm'
            && str_contains((string) ($rule['summary'] ?? ''), '项目经理')
            && str_contains((string) ($rule['summary'] ?? ''), 'escalate')
            && (str_contains((string) ($rule['summary'] ?? ''), 'Issue') || str_contains((string) ($rule['summary'] ?? ''), 'task list'))),
        false,
    ),
    'hard_constraints include requirement_issuer_owns_acceptance' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_issuer_owns_acceptance'
            && str_contains((string) ($rule['summary'] ?? ''), 'waiting_acceptance')
            && str_contains((string) ($rule['summary'] ?? ''), 'issuer_acceptance')
            && (str_contains((string) ($rule['summary'] ?? ''), 'hands-off')
                || str_contains((string) ($rule['summary'] ?? ''), '甩手')
                || str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT'))),
        false,
    ),
    'hard_constraints include requirement_session_dashboard' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'requirement_session_dashboard'
            && str_contains((string) ($rule['summary'] ?? ''), 'session/')
            && str_contains((string) ($rule['summary'] ?? ''), '项目经理')
            && (str_contains((string) ($rule['summary'] ?? ''), '未完成') || str_contains((string) ($rule['summary'] ?? ''), 'gaps'))),
        false,
    ),
    'hard_constraints include pm_plan_lifecycle' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'pm_plan_lifecycle'
            && str_contains((string) ($rule['summary'] ?? ''), 'notify_pm')
            && str_contains((string) ($rule['summary'] ?? ''), 'DoD')
            && (str_contains((string) ($rule['summary'] ?? ''), 'plan_id') || str_contains((string) ($rule['summary'] ?? ''), 'SESSION'))),
        false,
    ),
    'hard_constraints include ui_prototype_gate_before_test' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'ui_prototype_gate_before_test'
            && str_contains((string) ($rule['summary'] ?? ''), 'acceptance-ui.md')
            && str_contains((string) ($rule['summary'] ?? ''), 'resume')
            && (str_contains((string) ($rule['summary'] ?? ''), 'Tester') || str_contains((string) ($rule['summary'] ?? ''), '测试'))
            && str_contains((string) ($rule['summary'] ?? ''), '汇审')),
        false,
    ),
    'engineering team surface norms include dual track and acceptance signoff' => count(array_intersect(
        [
            'framework_first',
            'dual_track_all_specialty_seats',
            'component_reuse_or_negotiate',
            'surfaces_md_required',
            'acceptance_ui_and_prototype_signoff',
            'ui_prototype_gate_before_test',
            'one_seat_one_agent',
            'peer_talk_via_channel',
            'seat_skill_mirrors_required',
            'api_rest_in_owning_module',
            'widget_work_assigns_widget_engineer',
            'theme_work_assigns_theme_engineer',
            'visitor_work_assigns_data_analytics',
            'findings_wake_pm',
            'requirement_issuer_owns_acceptance',
            'requirement_session_dashboard',
            'pm_plan_lifecycle',
        ],
        array_values(array_merge(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($teamSurface['norms'] ?? null) ? $teamSurface['norms'] : [],
        )), array_map('strval', is_array($teamSurface['norm_ids'] ?? null) ? $teamSurface['norm_ids'] : []))),
    )) === 17,
    'engineering team surface norms include seat_closed_reports_related_web_urls' => in_array(
        'seat_closed_reports_related_web_urls',
        array_values(array_merge(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($teamSurface['norms'] ?? null) ? $teamSurface['norms'] : [],
        )), array_map('strval', is_array($teamSurface['norm_ids'] ?? null) ? $teamSurface['norm_ids'] : []))),
        true,
    ),
    'hard_constraints include api_rest_in_owning_module' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'api_rest_in_owning_module'
            && str_contains((string) ($rule['summary'] ?? ''), 'Weline_Websites')
            && str_contains((string) ($rule['summary'] ?? ''), 'Weline_I18n')
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:API:')
            && (str_contains((string) ($rule['summary'] ?? ''), 'SHARED QUERY CORE')
                || str_contains((string) ($rule['summary'] ?? ''), 'w_query'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'PERMISSION MATRIX')
                || str_contains((string) ($rule['summary'] ?? ''), 'backend_acl'))),
        false,
    ),
    'api_sdk_development surface exists' => ($apiSdkSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_API_SDK_DEVELOPMENT
        && str_contains((string) ($apiSdkSurface['authoritative_doc'] ?? ''), 'API接口开发规范'),
    'api_sdk_development surface includes shared query core norms' => count(array_intersect(
        ['api_shared_query_core', 'api_per_entry_permission_matrix'],
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($apiSdkSurface['norms'] ?? null) ? $apiSdkSurface['norms'] : [],
        ))),
    )) === 2,
    'widget_development surface exists' => ($widgetDevSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_WIDGET_DEVELOPMENT
        && str_contains((string) ($widgetDevSurface['authoritative_doc'] ?? ''), '部件开发指南'),
    'theme_development surface exists' => ($themeDevSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_THEME_DEVELOPMENT
        && str_contains((string) ($themeDevSurface['authoritative_doc'] ?? ''), 'theme-unified-spec')
        && array_filter(
            is_array($themeDevSurface['authoritative_docs'] ?? null) ? $themeDevSurface['authoritative_docs'] : [],
            static fn (mixed $doc): bool => str_contains((string) $doc, 'Theme开发总指南'),
        ) !== []
        && ($themeDevSurface['authoritative_skill'] ?? '') === 'weline-theme-development',
    'theme_development norms include dual_workflow_work_mode_gate' => in_array(
        'dual_workflow_work_mode_gate',
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
        ))),
        true,
    )
        && in_array(
            'forbid_design_override_theme_css_js',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'new_design_theme_lifecycle_checklist',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'area_frontend_backend_and_four_layers',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'required_default_always_present_without_user_deleted',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'theme_seat_integrity_over_peer_requests',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'public_component_library_dual_stack',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        ),
    'theme_development command doc declares work_mode and theme:active' => (static function (): bool {
        $themeCmdPath = dirname(__DIR__, 6) . '/dev/ai-command/ai/主题开发.md';
        if (!is_file($themeCmdPath)) {
            $themeCmdPath = dirname(__DIR__, 5) . '/dev/ai-command/ai/主题开发.md';
        }
        if (!is_file($themeCmdPath)) {
            return false;
        }
        $body = (string) file_get_contents($themeCmdPath);

        return str_contains($body, 'work_mode')
            && str_contains($body, 'theme:active')
            && str_contains($body, 'websites_theme_application');
    })(),
    'theme_development command doc covers required_default_always_present' => (static function (): bool {
        $themeCmdPath = dirname(__DIR__, 6) . '/dev/ai-command/ai/主题开发.md';
        if (!is_file($themeCmdPath)) {
            $themeCmdPath = dirname(__DIR__, 5) . '/dev/ai-command/ai/主题开发.md';
        }
        if (!is_file($themeCmdPath)) {
            return false;
        }
        $body = (string) file_get_contents($themeCmdPath);

        return str_contains($body, '必装永远存在')
            && str_contains($body, 'user_deleted@{versionId}')
            && str_contains($body, 'required_default_always_present_without_user_deleted');
    })(),
    'theme_development command doc covers seat integrity over peer requests' => (static function (): bool {
        $themeCmdPath = dirname(__DIR__, 6) . '/dev/ai-command/ai/主题开发.md';
        if (!is_file($themeCmdPath)) {
            $themeCmdPath = dirname(__DIR__, 5) . '/dev/ai-command/ai/主题开发.md';
        }
        if (!is_file($themeCmdPath)) {
            return false;
        }
        $body = (string) file_get_contents($themeCmdPath);

        return str_contains($body, '席位底线')
            && str_contains($body, 'theme_seat_integrity_over_peer_requests')
            && str_contains($body, 'escalate')
            && str_contains($body, '驳回');
    })(),
    'performance_check command doc forbids strip-shell prescriptions' => (static function (): bool {
        $perfCmdPath = dirname(__DIR__, 6) . '/dev/ai-command/ai/性能检查.md';
        if (!is_file($perfCmdPath)) {
            $perfCmdPath = dirname(__DIR__, 5) . '/dev/ai-command/ai/性能检查.md';
        }
        if (!is_file($perfCmdPath)) {
            return false;
        }
        $body = (string) file_get_contents($perfCmdPath);

        return str_contains($body, '禁拆壳')
            && str_contains($body, 'theme_seat_integrity_over_peer_requests')
            && str_contains($body, 'header');
    })(),
    'performance_cold_chaos_dig skill and command exist' => (static function (): bool {
        $root = dirname(__DIR__, 6);
        if (!is_dir($root . '/dev/ai-command')) {
            $root = dirname(__DIR__, 5);
        }
        $cmd = $root . '/dev/ai-command/ai/性能冷切扫描.md';
        $skill = $root . '/app/code/Weline/Framework/doc/ai/skills/performance-cold-chaos-dig/SKILL.md';
        if (!is_file($cmd) || !is_file($skill)) {
            return false;
        }
        $cmdBody = (string) file_get_contents($cmd);
        $skillBody = (string) file_get_contents($skill);

        return str_contains($cmdBody, 'performance-cold-chaos-dig')
            && str_contains($cmdBody, '_wb_nc')
            && str_contains($cmdBody, '修前冷')
            && str_contains($cmdBody, '修复说明四件套')
            && str_contains($skillBody, '伪写')
            && str_contains($skillBody, '粘性')
            && str_contains($skillBody, '2.5s')
            && str_contains($skillBody, '修前冷')
            && str_contains($skillBody, '修复说明四件套')
            && str_contains($skillBody, '因果链')
            && (str_contains($skillBody, '禁止把 hit2/hit3') || str_contains($skillBody, 'hit2/hit3「命中'));
    })(),
    'performance_check surface lists cold-chaos companion' => (static function () use ($performanceCheckSurface): bool {
        $companions = is_array($performanceCheckSurface['companion_skills'] ?? null)
            ? $performanceCheckSurface['companion_skills']
            : [];
        $docs = is_array($performanceCheckSurface['authoritative_docs'] ?? null)
            ? $performanceCheckSurface['authoritative_docs']
            : [];
        $triggers = is_array($performanceCheckSurface['triggers'] ?? null)
            ? $performanceCheckSurface['triggers']
            : [];
        $normIds = array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($performanceCheckSurface['norms'] ?? null) ? $performanceCheckSurface['norms'] : [],
        )));

        return in_array('performance-cold-chaos-dig', $companions, true)
            && in_array('doc:performance-cold-chaos-dig', $companions, true)
            && in_array('dev/ai-command/ai/性能冷切扫描.md', $docs, true)
            && in_array('perf_cold_chaos_dig_companion', $normIds, true)
            && in_array('性能', $triggers, true)
            && in_array('优化', $triggers, true);
    })(),
    'performance_cold_chaos_dig triggers include 性能 and 优化' => (static function (): bool {
        $root = dirname(__DIR__, 6);
        if (!is_dir($root . '/dev/ai-command')) {
            $root = dirname(__DIR__, 5);
        }
        $cmd = (string) file_get_contents($root . '/dev/ai-command/ai/性能冷切扫描.md');
        $skill = (string) file_get_contents($root . '/app/code/Weline/Framework/doc/ai/skills/performance-cold-chaos-dig/SKILL.md');

        return str_contains($cmd, '`性能`')
            && str_contains($cmd, '`优化`')
            && str_contains($skill, '`性能`')
            && str_contains($skill, '`优化`');
    })(),
    'theme_development command doc covers four layers or public component library' => (static function (): bool {
        $themeCmdPath = dirname(__DIR__, 6) . '/dev/ai-command/ai/主题开发.md';
        if (!is_file($themeCmdPath)) {
            $themeCmdPath = dirname(__DIR__, 5) . '/dev/ai-command/ai/主题开发.md';
        }
        if (!is_file($themeCmdPath)) {
            return false;
        }
        $body = (string) file_get_contents($themeCmdPath);

        return str_contains($body, '四层') || str_contains($body, '公共组件库');
    })(),
    'theme_development command doc covers binding cache semantic weline-code' => (static function (): bool {
        $themeCmdPath = dirname(__DIR__, 6) . '/dev/ai-command/ai/主题开发.md';
        if (!is_file($themeCmdPath)) {
            $themeCmdPath = dirname(__DIR__, 5) . '/dev/ai-command/ai/主题开发.md';
        }
        if (!is_file($themeCmdPath)) {
            return false;
        }
        $body = (string) file_get_contents($themeCmdPath);

        return str_contains($body, 'websites_theme_application')
            && str_contains($body, 'DefaultThemeInterface')
            && str_contains($body, 'theme:disk:compile')
            && str_contains($body, 'weline-code')
            && str_contains($body, '语义色')
            && str_contains($body, 'theme:scope:migrate')
            && str_contains($body, 'Weline.Api')
            && str_contains($body, 'preview_storefront_delivery_parity')
            && str_contains($body, 'theme:scan-variables')
            && str_contains($body, 'Factory Reset')
            && str_contains($body, '破坏性操作高压线');
    })(),
    'theme_development surface norms include binding and compile matrix' => in_array(
        'theme_application_default_authority',
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
        ))),
        true,
    )
        && in_array(
            'compile_matrix_modules_ui_disk',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'frontend_section_weline_code',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'scope_migrate_cli_unimplemented',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        )
        && in_array(
            'editor_dual_preview_parity',
            array_values(array_filter(array_map(
                static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
                is_array($themeDevSurface['norms'] ?? null) ? $themeDevSurface['norms'] : [],
            ))),
            true,
        ),
    'payment_development surface exists' => ($paymentDevSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_PAYMENT_DEVELOPMENT
        && str_contains((string) ($paymentDevSurface['authoritative_doc'] ?? ''), 'payment-shell'),
    'ecommerce_advisor surface exists' => ($ecommerceAdvisorSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_ECOMMERCE_ADVISOR
        && str_contains((string) ($ecommerceAdvisorSurface['authoritative_doc'] ?? ''), '电商顾问')
        && str_contains((string) ($ecommerceAdvisorSurface['label'] ?? ''), '运营策划'),
    'ecommerce_advisor has domain_decide_wake_pm norm' => in_array(
        'advisor_domain_decide_wake_pm',
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($ecommerceAdvisorSurface['norms'] ?? null) ? $ecommerceAdvisorSurface['norms'] : [],
        ))),
        true,
    ),
    'visitor_data_analytics surface exists' => ($visitorAnalyticsSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_VISITOR_DATA_ANALYTICS
        && str_contains((string) ($visitorAnalyticsSurface['authoritative_doc'] ?? ''), '像素拓展使用指南'),
    'visitor_data_analytics requires frontend skill refs' => in_array(
        'frontend_skill_refs_required',
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($visitorAnalyticsSurface['norms'] ?? null) ? $visitorAnalyticsSurface['norms'] : [],
        ))),
        true,
    ),
    'visitor_data_analytics requires gtm_ga4_mutex norm' => in_array(
        'gtm_ga4_mutex_dual_channel',
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($visitorAnalyticsSurface['norms'] ?? null) ? $visitorAnalyticsSurface['norms'] : [],
        ))),
        true,
    ),
    'visitor_data_analytics requires event_dictionary_and_chain norm' => in_array(
        'event_dictionary_and_chain',
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($visitorAnalyticsSurface['norms'] ?? null) ? $visitorAnalyticsSurface['norms'] : [],
        ))),
        true,
    ),
    'resolveActiveSurfaceIds matches widget development task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_WIDGET_DEVELOPMENT,
        $activeWidgetIds,
        true,
    ),
    'resolveActiveSurfaceIds matches theme development task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_THEME_DEVELOPMENT,
        $activeThemeIds,
        true,
    ),
    'resolveActiveSurfaceIds matches payment development task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_PAYMENT_DEVELOPMENT,
        $activePaymentIds,
        true,
    ),
    'resolveActiveSurfaceIds matches ecommerce advisor task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_ECOMMERCE_ADVISOR,
        $activeEcommerceAdvisorIds,
        true,
    ),
    'resolveActiveSurfaceIds matches performance check task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_PERFORMANCE_CHECK,
        $activePerformanceCheckIds,
        true,
    ),
    'performance_check norms include theme_seat_integrity_over_peer_requests' => in_array(
        'theme_seat_integrity_over_peer_requests',
        array_values(array_filter(array_map(
            static fn (mixed $norm): string => is_array($norm) ? (string) ($norm['id'] ?? '') : '',
            is_array($performanceCheckSurface['norms'] ?? null) ? $performanceCheckSurface['norms'] : [],
        ))),
        true,
    ),
    'resolveActiveSurfaceIds matches prompt optimization task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_PROMPT_OPTIMIZATION,
        $activePromptOptimizationIds,
        true,
    ),
    'prompt_optimization surface exists' => ($promptOptimizationSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_PROMPT_OPTIMIZATION
        && str_contains((string) ($promptOptimizationSurface['authoritative_doc'] ?? ''), '提示词优化'),
    'resolveActiveSurfaceIds matches translation engineer task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_TRANSLATION_ENGINEER,
        $activeTranslationEngineerIds,
        true,
    ),
    'translation_engineer surface exists' => ($translationEngineerSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_TRANSLATION_ENGINEER
        && str_contains((string) ($translationEngineerSurface['authoritative_doc'] ?? ''), '翻译工程师'),
    'resolveActiveSurfaceIds matches documentation engineer task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_DOCUMENTATION_ENGINEER,
        $activeDocumentationEngineerIds,
        true,
    ),
    'documentation_engineer surface exists' => ($documentationEngineerSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_DOCUMENTATION_ENGINEER
        && str_contains((string) ($documentationEngineerSurface['authoritative_doc'] ?? ''), '文档工程师'),
    'resolveActiveSurfaceIds matches visitor analytics task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_VISITOR_DATA_ANALYTICS,
        $activeVisitorAnalyticsIds,
        true,
    ),
    'engineering_team_bundle includes 部件开发工程师 seat' => in_array(
        '部件开发工程师',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['部件开发工程师']),
    'engineering_team_bundle includes 主题开发工程师 seat' => in_array(
        '主题开发工程师',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['主题开发工程师'])
        && !isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['主题'])
        && !in_array('主题', is_array($engineeringTeamBundle['core_roster'] ?? null) ? $engineeringTeamBundle['core_roster'] : [], true),
    'engineering_team_bundle includes 支付开发工程师 seat' => in_array(
        '支付开发工程师',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['支付开发工程师']),
    'engineering_team_bundle includes 数据分析 seat' => in_array(
        '数据分析',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['数据分析']),
    'engineering_team_bundle includes 电商顾问 seat' => in_array(
        '电商顾问',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['电商顾问'])
        && !isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['合规']),
    'engineering_team_bundle includes 性能检查工程师 seat' => in_array(
        '性能检查工程师',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['性能检查工程师']),
    'engineering_team_bundle includes 提示词优化工程师 seat' => in_array(
        '提示词优化工程师',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['提示词优化工程师']),
    'engineering_team_bundle includes 代码复审 ops seat' => in_array(
        '代码复审',
        is_array($engineeringTeamBundle['ops_shell_seats'] ?? null)
            ? $engineeringTeamBundle['ops_shell_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['代码复审']),
    'code_review surface exists' => ($codeReviewSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_CODE_REVIEW
        && str_contains((string) ($codeReviewSurface['authoritative_doc'] ?? ''), '代码复审'),
    'resolveActiveSurfaceIds matches code review task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_CODE_REVIEW,
        $activeCodeReviewIds,
        true,
    ),
    'code_review norms include module_boundary_hard' => in_array(
        'code_review_module_boundary_hard',
        array_map(
            static fn ($n) => is_array($n) ? (string) ($n['id'] ?? '') : '',
            is_array($codeReviewSurface['norms'] ?? null) ? $codeReviewSurface['norms'] : []
        ),
        true,
    ),
    'engineering_team_bundle includes 翻译工程师 seat' => in_array(
        '翻译工程师',
        is_array($engineeringTeamBundle['framework_seats'] ?? null)
            ? $engineeringTeamBundle['framework_seats']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['翻译工程师'])
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['i18n']),
    'engineering_team_bundle includes 文档工程师 seat' => in_array(
        '文档工程师',
        is_array($engineeringTeamBundle['core_roster'] ?? null)
            ? $engineeringTeamBundle['core_roster']
            : [],
        true,
    )
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['文档工程师'])
        && isset($engineeringTeamBundle['seat_skill_mirrors']['seats']['文档'])
        && in_array(
            'documentation_review_pass',
            is_array($engineeringTeamBundle['acceptance_gate_order'] ?? null)
                ? $engineeringTeamBundle['acceptance_gate_order']
                : [],
            true,
        ),
    'hard_constraints include payment_engineer_for_payment_work' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'payment_engineer_for_payment_work'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:支付开发工程师:')
            && str_contains((string) ($rule['summary'] ?? ''), 'payment_development')),
        false,
    ),
    'hard_constraints include theme_engineer_for_theme_work' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_engineer_for_theme_work'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:主题开发工程师:')
            && str_contains((string) ($rule['summary'] ?? ''), 'theme_development')
            && str_contains((string) ($rule['summary'] ?? ''), 'work_mode')),
        false,
    ),
    'hard_constraints include required_default_always_present_without_user_deleted' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'required_default_always_present_without_user_deleted'
            && str_contains((string) ($rule['summary'] ?? ''), 'user_deleted@{versionId}')
            && str_contains((string) ($rule['summary'] ?? ''), 'default_injections')
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST memorize')),
        false,
    ),
    'hard_constraints include theme_seat_integrity_over_peer_requests' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_seat_integrity_over_peer_requests'
            && str_contains((string) ($rule['summary'] ?? ''), '主题开发工程师')
            && (str_contains((string) ($rule['summary'] ?? ''), 'OUTRANKS')
                || str_contains((string) ($rule['summary'] ?? ''), 'bottom line'))
            && str_contains((string) ($rule['summary'] ?? ''), 'escalate')
            && str_contains((string) ($rule['summary'] ?? ''), 'header')
            && (str_contains((string) ($rule['summary'] ?? ''), 'reject')
                || str_contains((string) ($rule['summary'] ?? ''), 'veto')
                || str_contains((string) ($rule['summary'] ?? ''), '驳回'))),
        false,
    ),
    'hard_constraints include theme_design_must_not_override_core_runtime_assets' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_design_must_not_override_core_runtime_assets'
            && str_contains((string) ($rule['summary'] ?? ''), 'theme.css')
            && str_contains((string) ($rule['summary'] ?? ''), 'theme.js')),
        false,
    ),
    'hard_constraints include theme_css_architecture_not_style_shell' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_css_architecture_not_style_shell'
            && str_contains((string) ($rule['summary'] ?? ''), 'ARCHITECTURE')
            && (str_contains((string) ($rule['summary'] ?? ''), '.amazon-*')
                || str_contains((string) ($rule['summary'] ?? ''), '.w-amz-*'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))),
        false,
    ),
    'hard_constraints include theme_default_forbids_css_important' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_default_forbids_css_important'
            && str_contains((string) ($rule['summary'] ?? ''), '!important')
            && (str_contains((string) ($rule['summary'] ?? ''), 'DEFAULT')
                || str_contains((string) ($rule['summary'] ?? ''), 'default'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))
            && (str_contains((string) ($rule['summary'] ?? ''), '[hidden]')
                || str_contains((string) ($rule['summary'] ?? ''), 'prefers-reduced-motion'))),
        false,
    ),
    'hard_constraints include theme_mechanism_not_foreign_content' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_mechanism_not_foreign_content'
            && str_contains((string) ($rule['summary'] ?? ''), 'ABSTRACT')
            && str_contains((string) ($rule['summary'] ?? ''), 'MECHANISM')
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))
            && str_contains((string) ($rule['summary'] ?? ''), 'owning')),
        false,
    ),
    'hard_constraints include theme_design_must_inherit_not_mutate_source_widgets' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_design_must_inherit_not_mutate_source_widgets'
            && str_contains((string) ($rule['summary'] ?? ''), 'design_theme')
            && str_contains((string) ($rule['summary'] ?? ''), 'app/design')
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))
            && str_contains((string) ($rule['summary'] ?? ''), 'widgets')
            && (str_contains((string) ($rule['summary'] ?? ''), 'STOP')
                || str_contains((string) ($rule['summary'] ?? ''), 'ask'))),
        false,
    ),
    'hard_constraints include theme_edit_preserve_existing_functionality' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_edit_preserve_existing_functionality'
            && str_contains((string) ($rule['summary'] ?? ''), 'ABSTRACT')
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'explicitly')
                || str_contains((string) ($rule['summary'] ?? ''), '明确'))
            && str_contains((string) ($rule['summary'] ?? ''), 'mini-cart')),
        false,
    ),
    'mcp_operational include theme_edit_preserve_existing_functionality' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_edit_preserve_existing_functionality'
            && str_contains((string) ($rule['summary'] ?? ''), 'theme')
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))),
        false,
    ),
    'hard_constraints include theme_design_multi_path_is_inheritance_normal' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_design_multi_path_is_inheritance_normal'
            && str_contains((string) ($rule['summary'] ?? ''), 'app/design')
            && (str_contains((string) ($rule['summary'] ?? ''), 'inheritance')
                || str_contains((string) ($rule['summary'] ?? ''), '继承'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))
            && (str_contains((string) ($rule['summary'] ?? ''), 'duplicate')
                || str_contains((string) ($rule['summary'] ?? ''), '拷贝')
                || str_contains((string) ($rule['summary'] ?? ''), 'smell'))),
        false,
    ),
    'mcp_operational include theme_design_multi_path_is_inheritance_normal' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'theme_design_multi_path_is_inheritance_normal'
            && str_contains((string) ($rule['summary'] ?? ''), 'app/design')
            && (str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
                || str_contains((string) ($rule['summary'] ?? ''), '禁止'))),
        false,
    ),
    'mcp_operational include session_learning_knowledge_conflict_gate report schema' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'session_learning_knowledge_conflict_gate'
            && str_contains((string) ($rule['summary'] ?? ''), 'user-facing conflict report')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBID reporting only')
            && (str_contains((string) ($rule['summary'] ?? ''), 'options')
                || str_contains((string) ($rule['summary'] ?? ''), '推荐'))),
        false,
    ),
    'hard_constraints include analytics_engineer_for_visitor_work' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'analytics_engineer_for_visitor_work'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:数据分析:')
            && str_contains((string) ($rule['summary'] ?? ''), 'visitor_data_analytics')
            && str_contains((string) ($rule['summary'] ?? ''), 'frontend_development')
            && str_contains((string) ($rule['summary'] ?? ''), 'taglib_ui_control')),
        false,
    ),
    'hard_constraints include ecommerce_advisor_for_commerce' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'ecommerce_advisor_for_commerce'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:电商顾问:')
            && str_contains((string) ($rule['summary'] ?? ''), 'supported countries')
            && (str_contains((string) ($rule['summary'] ?? ''), 'OPS PLANNER')
                || str_contains((string) ($rule['summary'] ?? ''), '要开发什么')
                || str_contains((string) ($rule['summary'] ?? ''), '运营策划'))),
        false,
    ),
    'hard_constraints include performance_engineer_for_design_and_review' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'performance_engineer_for_design_and_review'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:性能检查工程师:')
            && str_contains((string) ($rule['summary'] ?? ''), 'performance_check')
            && str_contains((string) ($rule['summary'] ?? ''), 'theme_seat_integrity_over_peer_requests')),
        false,
    ),
    'hard_constraints include prompt_engineer_for_skill_prompt_work' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'prompt_engineer_for_skill_prompt_work'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:提示词优化工程师:')
            && str_contains((string) ($rule['summary'] ?? ''), 'prompt_optimization')),
        false,
    ),
    'hard_constraints include translation_engineer_for_i18n_work' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'translation_engineer_for_i18n_work'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:翻译工程师:')
            && str_contains((string) ($rule['summary'] ?? ''), 'translation_engineer')
            && !str_contains((string) ($rule['summary'] ?? ''), 'default skip')
            && (str_contains((string) ($rule['summary'] ?? ''), 'system dictionary')
                || str_contains((string) ($rule['summary'] ?? ''), 'FORMAT BOUNDARY'))),
        false,
    ),
    'hard_constraints include documentation_engineer_for_docs_work' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'documentation_engineer_for_docs_work'
            && str_contains((string) ($rule['summary'] ?? ''), 'Team:文档工程师:')
            && str_contains((string) ($rule['summary'] ?? ''), 'documentation_review_pass')
            && str_contains((string) ($rule['summary'] ?? ''), 'documentation_engineer')
            && (str_contains((string) ($rule['summary'] ?? ''), 'doc_debt')
                || str_contains((string) ($rule['summary'] ?? ''), 'UNIFIED AUTHORSHIP')
                || str_contains((string) ($rule['summary'] ?? ''), 'ONLY 文档工程师'))),
        false,
    ),
    'documentation_engineer surface requires unified authorship' => array_reduce(
        is_array($documentationEngineerSurface['norms'] ?? null) ? $documentationEngineerSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'docs_unified_authorship'),
        false,
    ),
    'translation_engineer surface forbids skip-other-locales wording' => !str_contains((string) ($translationEngineerSurface['description'] ?? ''), '默认先不做')
        && array_reduce(
            is_array($translationEngineerSurface['norms'] ?? null) ? $translationEngineerSurface['norms'] : [],
            static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
                && ($norm['id'] ?? '') === 'i18n_default_website_all_locales_on_copy_change'),
            false,
        ),
    'ecommerce_advisor surface includes FAQ/translator wake norm' => array_reduce(
        is_array($ecommerceAdvisorSurface['norms'] ?? null) ? $ecommerceAdvisorSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'advisor_storefront_compliance_copy_surfaces'
            && str_contains((string) ($norm['summary'] ?? ''), '翻译工程师')),
        false,
    ),
    'hard_constraints include local_dev_test_accounts_self_serve' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'local_dev_test_accounts_self_serve'
            && str_contains((string) ($rule['summary'] ?? ''), 'admin')
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT ask the user')
            && str_contains((string) ($rule['summary'] ?? ''), 'e2e.customer@weline.local')),
        false,
    ),
    'surfaces include engineering_team' => ($teamSurface['id'] ?? '')
        === GuidanceWorkflowCatalog::SURFACE_ENGINEERING_TEAM
        && ($teamSurface['authoritative_doc'] ?? '') === 'dev/ai-command/ai/工程团队.md',
    'pinned includes engineering team command doc' => in_array(
        'dev/ai-command/ai/工程团队.md',
        $pinned,
        true,
    ),
    'resolveActiveSurfaceIds matches engineering team task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_ENGINEERING_TEAM,
        $activeTeamIds,
        true,
    ),
    'engineering team phase sits before implement' => array_reduce(
        is_array($contract['phases'] ?? null) ? $contract['phases'] : [],
        static fn (bool $ok, mixed $phase): bool => $ok || (is_array($phase)
            && ($phase['id'] ?? '') === 'engineering_team'
            && str_contains((string) ($phase['label'] ?? ''), '停工')),
        false,
    ),
    'mcp instructions mention engineering team' => str_contains(ToolService::instructions(), 'engineering_team_for_new_requirements')
        && str_contains(ToolService::instructions(), 'Team:项目经理:')
        && str_contains(ToolService::instructions(), 'one_seat_one_agent')
        && str_contains(ToolService::instructions(), 'peer_talk_via_channel')
        && str_contains(ToolService::instructions(), '监工'),
    'mandatory_before_closeout includes requirement_acceptance_always_satisfied' => in_array(
        'requirement_acceptance_always_satisfied',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'mandatory_before_closeout includes requirement_use_cases_closed_loop_passed' => in_array(
        'requirement_use_cases_closed_loop_passed',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'mandatory_before_code includes use_cases_mapped_to_acceptance' => in_array(
        'use_cases_mapped_to_acceptance',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mcp instructions mention requirement_use_case_closed_loop_acceptance' => str_contains(
        ToolService::instructions(),
        'requirement_use_case_closed_loop_acceptance',
    ),
    'mcp instructions mention host Plan Mode' => str_contains(ToolService::instructions(), 'host_plan_mode_for_planning')
        && str_contains(ToolService::instructions(), 'requirement_acceptance_always'),
    'mcp instructions mention host Codex CLI delegation' => str_contains(ToolService::instructions(), 'host_codex_delegation')
        && str_contains(ToolService::instructions(), 'nested codex')
        && str_contains(ToolService::instructions(), 'knowledge.codex.enabled'),
    'mcp instructions mention plan_content_focus_only' => str_contains(ToolService::instructions(), 'plan_content_focus_only')
        && str_contains(ToolService::instructions(), '背景+方案+细节'),
    'mcp instructions mention plan_implementability_checklist' => str_contains(
        ToolService::instructions(),
        'plan_implementability_checklist'
    ),
    'surfaces include requirement_clarify_use_case' => ($clarifySurface['id'] ?? '')
        === GuidanceWorkflowCatalog::SURFACE_REQUIREMENT_CLARIFY_USE_CASE,
    'pinned includes clarify use-case command doc' => in_array(
        'dev/ai-command/ai/需求澄清与用例规格.md',
        $pinned,
        true,
    ),
    'resolveActiveSurfaceIds matches clarify use-case task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_REQUIREMENT_CLARIFY_USE_CASE,
        $activeClarifyIds,
        true,
    ),
    'surfaces include webui_browser_closeout' => ($webuiBrowserCloseoutSurface['id'] ?? '')
        === GuidanceWorkflowCatalog::SURFACE_WEBUI_BROWSER_CLOSEOUT,
    'pinned includes webui browser closeout doc' => in_array(
        'app/code/Weline/Framework/doc/3-开发/WebUI浏览器验收与交付地址门禁.md',
        $pinned,
        true,
    ),
    'resolveActiveSurfaceIds matches webui closeout task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_WEBUI_BROWSER_CLOSEOUT,
        $activeWebuiCloseoutIds,
        true,
    ),
    'mandatory_before_closeout includes browser self-test' => in_array(
        'webui_browser_operator_self_test_pass_or_na',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'mandatory_before_closeout includes agent self verify evidence' => in_array(
        'agent_self_verify_with_acceptance_evidence',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'mandatory_before_code includes tdd unit acceptance planned' => in_array(
        'tdd_unit_acceptance_planned',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'mandatory_before_closeout includes tdd unit tests executed' => in_array(
        'tdd_unit_tests_executed_and_passed',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'mandatory_before_closeout includes browser release after delivery' => in_array(
        'webui_browser_released_after_delivery_or_na',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'closeout reminder requires browser self-test for web' => ($closeoutReminder['browser_self_test_required_for_web'] ?? false) === true
        && (($closeoutReminder['browser_tooling'] ?? '') === 'host_available_real_browser')
        && ($closeoutReminder['agent_self_verify_required'] ?? false) === true
        && ($closeoutReminder['agent_self_verify_rule'] ?? '') === 'agent_self_verify_before_done'
        && ($closeoutReminder['prefer_tdd'] ?? false) === true
        && str_contains((string) ($closeoutReminder['summary_zh'] ?? ''), '真实 Browser'),
    'closeout reminder requires browser release after delivery' => ($closeoutReminder['browser_release_after_delivery_required'] ?? false) === true
        && is_array($closeoutReminder['browser_release_order'] ?? null)
        && in_array('write_delivery_urls_section', $closeoutReminder['browser_release_order'], true)
        && in_array('close_acceptance_browser_tabs', $closeoutReminder['browser_release_order'], true)
        && str_contains((string) ($closeoutReminder['summary_zh'] ?? ''), '关闭'),
    'closeout reminder requires browser cache disabled on open' => ($closeoutReminder['browser_cache_disabled_on_open_required'] ?? false) === true
        && ($closeoutReminder['browser_operator_non_preemptive_required'] ?? false) === true
        && is_array($closeoutReminder['browser_open_order'] ?? null)
        && in_array('probe_http_with_max_time_before_navigate', $closeoutReminder['browser_open_order'], true)
        && in_array('prefer_background_non_preemptive_navigate', $closeoutReminder['browser_open_order'], true)
        && in_array('disable_http_cache_for_session', $closeoutReminder['browser_open_order'], true)
        && in_array('strip_automation_detection_flags', $closeoutReminder['browser_open_order'], true)
        && in_array('navigate_after_cache_disabled_never_page_reload', $closeoutReminder['browser_open_order'], true)
        && str_contains((string) ($closeoutReminder['summary_zh'] ?? ''), '缓存'),
    'closeout reminder requires browser fail-closed release' => ($closeoutReminder['browser_operator_fail_closed_release_required'] ?? false) === true
        && is_array($closeoutReminder['browser_fail_closed_order'] ?? null)
        && in_array('probe_http_with_max_time_before_navigate', $closeoutReminder['browser_fail_closed_order'], true)
        && in_array('on_browser_error_or_timeout_unlock', $closeoutReminder['browser_fail_closed_order'], true)
        && in_array('close_all_acceptance_browser_tabs', $closeoutReminder['browser_fail_closed_order'], true)
        && str_contains((string) ($closeoutReminder['summary_zh'] ?? ''), 'fail-closed'),
    'webui surface requires browser_cache_disabled_on_open norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'browser_cache_disabled_on_open'),
        false,
    ),
    'webui surface requires browser_operator_non_preemptive norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'browser_operator_non_preemptive'),
        false,
    ),
    'webui surface requires browser_operator_fail_closed_release norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'browser_operator_fail_closed_release'),
        false,
    ),
    'webui surface requires browser_release_after_delivery norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'browser_release_after_delivery'),
        false,
    ),
    'webui surface requires e2e_playwright_formal_runner_only norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'e2e_playwright_formal_runner_only'),
        false,
    ),
    'webui surface requires e2e_ai_record_into_module_formal_path norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'e2e_ai_record_into_module_formal_path'),
        false,
    ),
    'webui surface requires full_release_requires_commerce_pathway_e2e norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'full_release_requires_commerce_pathway_e2e'),
        false,
    ),
    'webui surface requires automation_test_report_durable_evidence norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'automation_test_report_durable_evidence'),
        false,
    ),
    'hard_rules require browser operator self-test' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'host') && str_contains($rule, 'Browser')),
        false,
    ),
    'chapter webui browser is host-agnostic' => (($chapterDelivery['webui_defaults']['browser'] ?? '') === 'host_available_real_browser'),
    'template_i18n forbids unquoted @lang commas' => array_reduce(
        is_array($i18nSurface['norms'] ?? null) ? $i18nSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'at_lang_no_unquoted_comma'),
        false,
    ),
    'frontend norms include weline_ui_theme_first' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'weline_ui_theme_first'),
        false,
    ),
    'frontend norms include ui_skill_requires_theme_skill' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'ui_skill_requires_theme_skill'
            && str_contains((string) ($norm['summary'] ?? ''), 'weline-theme-development')
            && (($norm['authoritative_skill'] ?? '') === 'weline-theme-development')),
        false,
    ),
    'frontend norms include backend_admin_ui_requires_frontend_theme_skills' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'backend_admin_ui_requires_frontend_theme_skills'
            && str_contains((string) ($norm['summary'] ?? ''), 'w-backend-page')
            && (($norm['authoritative_skill'] ?? '') === 'weline-theme-development')),
        false,
    ),
    'frontend norms include css_or_theme_requires_ui_prototype_theme_skills' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'css_or_theme_requires_ui_prototype_theme_skills'
            && is_array($norm['required_companion_skills'] ?? null)
            && in_array('frontend-design', $norm['required_companion_skills'], true)
            && in_array('prototype', $norm['required_companion_skills'], true)
            && in_array('weline-theme-development', $norm['required_companion_skills'], true)),
        false,
    ),
    'frontend norms include browser_api_binquery_default' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'browser_api_binquery_default'
            && str_contains((string) ($norm['summary'] ?? ''), 'BinQuery')
            && str_contains((string) ($norm['summary'] ?? ''), '回退')),
        false,
    ),
    'frontend description mandates BinQuery only' => str_contains((string) ($frontend['description'] ?? ''), 'BinQuery')
        && str_contains((string) ($frontend['description'] ?? ''), '原生')
        && str_contains((string) ($frontend['description'] ?? ''), '回退'),
    'frontend authoritative_docs include Weline.Api and BinQuery' => is_array($frontend['authoritative_docs'] ?? null)
        && in_array('app/code/Weline/Frontend/doc/Weline.Api使用指南.md', $frontend['authoritative_docs'], true)
        && in_array('app/code/Weline/Framework/doc/BinQuery/README.md', $frontend['authoritative_docs'], true),
    'hard_constraints include weline_api_not_raw_fetch as BinQuery-only' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'weline_api_not_raw_fetch'
            && str_contains((string) ($rule['summary'] ?? ''), 'BinQuery')
            && str_contains((string) ($rule['summary'] ?? ''), 'fallback')
            && str_contains((string) ($rule['summary'] ?? ''), 'fetch')),
        false,
    ),
    'hard_constraints include ui_page_controllers_mutations_via_async_binquery' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'ui_page_controllers_mutations_via_async_binquery'
            && str_contains((string) ($rule['summary'] ?? ''), 'BinQuery')
            && str_contains((string) ($rule['summary'] ?? ''), 'Controller')
            && str_contains((string) ($rule['summary'] ?? ''), 'multiple Controllers')),
        false,
    ),
    'hard_constraints include admin_manage_ui_requires_humanized_full_ops' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'admin_manage_ui_requires_humanized_full_ops'
            && str_contains((string) ($rule['summary'] ?? ''), 'create-only')
            && str_contains((string) ($rule['summary'] ?? ''), 'batch')
            && str_contains((string) ($rule['summary'] ?? ''), 'delete')),
        false,
    ),
    'hard_constraints include admin_simple_create_edit_via_modal_binquery' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'admin_simple_create_edit_via_modal_binquery'
            && str_contains((string) ($rule['summary'] ?? ''), 'dialog')
            && str_contains((string) ($rule['summary'] ?? ''), 'BinQuery')
            && str_contains((string) ($rule['summary'] ?? ''), 'inline')),
        false,
    ),
    'frontend surface requires companion skills trio' => is_array($frontend['required_companion_skills'] ?? null)
        && in_array('frontend-design', $frontend['required_companion_skills'], true)
        && in_array('prototype', $frontend['required_companion_skills'], true)
        && in_array('weline-theme-development', $frontend['required_companion_skills'], true),
    'frontend surface requires i18n companion skills' => is_array($frontend['required_companion_skills'] ?? null)
        && in_array('template_i18n', $frontend['required_companion_skills'], true)
        && in_array('module_i18n_csv', $frontend['required_companion_skills'], true),
    'frontend description mandates chinese default + zh/en csv' => is_string($frontend['description'] ?? null)
        && str_contains((string) $frontend['description'], '开发语言')
        && str_contains((string) $frontend['description'], '简体中文')
        && str_contains((string) $frontend['description'], 'zh_Hans_CN.csv')
        && str_contains((string) $frontend['description'], 'en_US.csv')
        && str_contains((string) $frontend['description'], '不是 CSS'),
    'frontend norms include frontend_dev_language_chinese_default' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'frontend_dev_language_chinese_default'
            && str_contains((string) ($norm['summary'] ?? ''), '简体中文')),
        false,
    ),
    'frontend norms include frontend_ui_requires_zh_en_csv' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'frontend_ui_requires_zh_en_csv'
            && str_contains((string) ($norm['summary'] ?? ''), 'zh_Hans_CN.csv')
            && str_contains((string) ($norm['summary'] ?? ''), 'en_US.csv')),
        false,
    ),
    'frontend authoritative_docs include 模块翻译CSV规范' => in_array(
        'app/code/Weline/I18n/doc/模块翻译CSV规范.md',
        is_array($frontend['authoritative_docs'] ?? null) ? $frontend['authoritative_docs'] : [],
        true,
    ),
    'frontend template_surface_rules require chinese + csv' => is_array($frontend['template_surface_rules']['required'] ?? null)
        && array_reduce(
            $frontend['template_surface_rules']['required'],
            static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule)
                && str_contains($rule, 'Simplified Chinese')
                && str_contains($rule, 'zh_Hans_CN.csv')),
            false,
        ),
    'frontend template_surface_rules forbid english source' => is_array($frontend['template_surface_rules']['forbidden'] ?? null)
        && array_reduce(
            $frontend['template_surface_rules']['forbidden'],
            static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule)
                && str_contains($rule, 'English')
                && str_contains($rule, 'Simplified Chinese')),
            false,
        ),
    'frontend triggers include css' => in_array('css', $frontend['triggers'] ?? [], true)
        || in_array('CSS', $frontend['triggers'] ?? [], true),
    'frontend surface authoritative_skill is weline-theme-development' => (($frontend['authoritative_skill'] ?? '') === 'weline-theme-development'),
    'forTask frontend surface keeps authoritative_skill' => ((GuidanceWorkflowCatalog::forTask('frontend-design 主题 UI 颜色间距')['surfaces']['frontend_development']['authoritative_skill'] ?? '') === 'weline-theme-development'),
    'frontend norms include theme_address_for_region_pickers' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'theme_address_for_region_pickers'),
        false,
    ),
    'frontend norms include weline_ui_floating_primitives' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'weline_ui_floating_primitives'),
        false,
    ),
    'weline_ui_floating_primitives covers dialog and pickers' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static function (bool $ok, mixed $rule): bool {
            if (!is_array($rule) || ($rule['id'] ?? '') !== 'weline_ui_floating_primitives') {
                return $ok;
            }
            $summary = (string)($rule['summary'] ?? '');

            return $ok
                || (str_contains($summary, 'dialog')
                    && str_contains($summary, 'picker')
                    && str_contains($summary, 'Weline.UI.dialog'));
        },
        false,
    ),
    'hard_rules require Weline UI theme' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'Weline UI 2.0') && str_contains($rule, 'theme CSS variable')),
        false,
    ),
    'session_startup_notices present' => is_array($contract['session_startup_notices'] ?? null)
        && count($contract['session_startup_notices']) >= 2
        && array_reduce(
            $contract['session_startup_notices'],
            static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice) && str_contains($notice, 'hard_constraints')),
            false,
        )
        && array_reduce(
            $contract['session_startup_notices'],
            static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice) && str_contains($notice, 'feature_delivery_urls')),
            false,
        ),
    'mandatory_before_closeout includes docs responsive and delivery urls' => is_array($contract['mandatory_before_closeout'] ?? null)
        && in_array('module_docs_reconciled_with_behavior', $contract['mandatory_before_closeout'], true)
        && in_array('responsive_breakpoints_considered_for_web_ui', $contract['mandatory_before_closeout'], true)
        && in_array('feature_delivery_urls_provided', $contract['mandatory_before_closeout'], true),
    'feature_delivery_urls contract present' => ($featureDeliveryUrls['schema'] ?? '') === 'feature-delivery-urls.v1'
        && ($featureDeliveryUrls['required_on_feature_closeout'] ?? false) === true
        && is_array($featureDeliveryUrls['rules'] ?? null)
        && count($featureDeliveryUrls['rules']) >= 3,
    'feature_delivery_urls defines clickable link format' => is_array($featureDeliveryUrls['link_format'] ?? null)
        && str_contains((string)($featureDeliveryUrls['link_format']['primary_acceptance'] ?? ''), '{url}')
        && !str_contains((string)($featureDeliveryUrls['link_format']['primary_acceptance'] ?? ''), 'command:simpleBrowser'),
    'feature_delivery_urls forbids styled plain open text' => is_array($featureDeliveryUrls['forbidden_delivery_patterns'] ?? null)
        && array_reduce(
            $featureDeliveryUrls['forbidden_delivery_patterns'],
            static fn (bool $ok, mixed $item): bool => $ok || (is_string($item) && str_contains($item, '打开')),
            false,
        ),
    'feature_delivery_urls defaults to project_hash.test.weline.com' => array_reduce(
        is_array($featureDeliveryUrls['link_format']['url_rules'] ?? null) ? $featureDeliveryUrls['link_format']['url_rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule)
            && str_contains($rule, '{project_hash}.test.weline.com')
            && str_contains($rule, '*.weline.test')),
        false,
    ),
    'feature_delivery_urls forbids primary weline.test host' => array_reduce(
        $featureDeliveryUrls['forbidden_delivery_patterns'] ?? [],
        static fn (bool $ok, mixed $item): bool => $ok || (is_string($item) && str_contains($item, '*.weline.test')),
        false,
    ),
    'feature_delivery_urls exposes default_local_host field' => ($featureDeliveryUrls['default_local_host'] ?? '') === '{project_hash}.test.weline.com'
        && is_array($featureDeliveryUrls['forbidden_primary_hosts'] ?? null)
        && in_array('*.weline.test', $featureDeliveryUrls['forbidden_primary_hosts'], true),
    'feature_delivery_urls requires w_fpc_pierce on primary acceptance' => array_reduce(
        is_array($featureDeliveryUrls['link_format']['url_rules'] ?? null) ? $featureDeliveryUrls['link_format']['url_rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'w_fpc_pierce')),
        false,
    )
        && array_reduce(
            is_array($featureDeliveryUrls['rules'] ?? null) ? $featureDeliveryUrls['rules'] : [],
            static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'w_fpc_pierce')),
            false,
        )
        && array_reduce(
            $featureDeliveryUrls['forbidden_delivery_patterns'] ?? [],
            static fn (bool $ok, mixed $item): bool => $ok || (is_string($item) && str_contains($item, 'w_fpc_pierce')),
            false,
        ),
    'closeout_delivery_reminder mentions default host' => is_string($closeoutReminder['summary_zh'] ?? null)
        && str_contains((string)$closeoutReminder['summary_zh'], '{project_hash}.test.weline.com')
        && str_contains((string)$closeoutReminder['summary_zh'], '*.weline.test'),
    'webui surface requires default host norm' => array_reduce(
        is_array($webuiBrowserCloseoutSurface['norms'] ?? null) ? $webuiBrowserCloseoutSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'delivery_default_host_test_weline_com'),
        false,
    ),
    'closeout_delivery_reminder present' => ($closeoutReminder['schema'] ?? '') === 'closeout-delivery-reminder.v1'
        && ($closeoutReminder['required_in_every_feature_report'] ?? false) === true
        && is_string($closeoutReminder['summary_zh'] ?? null)
        && str_contains((string)$closeoutReminder['summary_zh'], '交付地址'),
    'session_startup_notices mandate prepare for engineering' => array_reduce(
        $contract['session_startup_notices'] ?? [],
        static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice)
            && str_contains($notice, 'prepare_project')
            && (str_contains($notice, '必须') || str_contains($notice, 'MUST'))),
        false,
    ),
    'bootstrap phase is mandatory engineering gate' => array_reduce(
        is_array($contract['phases'] ?? null) ? $contract['phases'] : [],
        static fn (bool $ok, mixed $phase): bool => $ok || (is_array($phase)
            && ($phase['id'] ?? '') === 'bootstrap'
            && str_contains((string) ($phase['label'] ?? ''), '工程必做')),
        false,
    ),
    'content_ops_skills_skip_mcp forbids prepare on product/blog ops' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'content_ops_skills_skip_mcp'
            && str_contains((string) ($rule['summary'] ?? ''), '产品优化')
            && str_contains((string) ($rule['summary'] ?? ''), '新建文章')
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT call prepare_project')),
        false,
    ),
    'host_editor_rules mention coldstart generator' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'host_editor_rules_mcp_generated_only'
            && str_contains((string) ($rule['summary'] ?? ''), 'weline-mcp-coldstart.mdc')
            && str_contains((string) ($rule['summary'] ?? ''), 'HostEditorRulesGenerator')),
        false,
    ),
    'session_startup_notices require delivery section in reports' => array_reduce(
        $contract['session_startup_notices'] ?? [],
        static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice) && str_contains($notice, 'feature_delivery_urls')),
        false,
    ),
    'hard_constraints omit retired mcp_capacity_native_fallback' => !array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'mcp_capacity_native_fallback'),
        false,
    ),
    'MCP hard constraints preserve dirty workspace changes' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'preserve_dirty_workspace'
            && str_contains((string) ($rule['summary'] ?? ''), 'staged')
            && str_contains((string) ($rule['summary'] ?? ''), 'untracked')
            && str_contains((string) ($rule['summary'] ?? ''), 'Agent Shell')
            && str_contains((string) ($rule['summary'] ?? ''), 'git checkout')
            && str_contains((string) ($rule['summary'] ?? ''), 'dirty-load')
            && str_contains((string) ($rule['summary'] ?? ''), 'other-session')
            && str_contains((string) ($rule['summary'] ?? ''), 'cross-session overwrite')),
        false,
    ),
    'mcp_operational include machine_shared_side_effects_require_workspace_scope' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'machine_shared_side_effects_require_workspace_scope'
            && str_contains((string) ($rule['summary'] ?? ''), 'SERIOUS')
            && str_contains((string) ($rule['summary'] ?? ''), 'keychain')
            && str_contains((string) ($rule['summary'] ?? ''), 'add-trusted-cert')
            && str_contains((string) ($rule['summary'] ?? ''), 'delete-certificate')
            && str_contains((string) ($rule['summary'] ?? ''), 'retired_sha1_fingerprints.txt')
            && str_contains((string) ($rule['summary'] ?? ''), 'LEARNING_MCP_BOUND_REPOSITORY')
            && str_contains((string) ($rule['summary'] ?? ''), 'sibling')
            && str_contains((string) ($rule['summary'] ?? ''), 'fingerprint')),
        false,
    ),
    'mcp instructions mention machine_shared_side_effects_require_workspace_scope' => str_contains(
        ToolService::instructions(),
        'machine_shared_side_effects_require_workspace_scope'
    ),
    'session_startup_notices mention machine_shared workspace scope' => array_reduce(
        $contract['session_startup_notices'] ?? [],
        static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice)
            && str_contains($notice, 'machine_shared_side_effects_require_workspace_scope')),
        false,
    ),
    'host coldstart mdc mentions machine_shared_side_effects_require_workspace_scope' => str_contains(
        HostEditorRulesGenerator::coldStartMdc(),
        'machine_shared_side_effects_require_workspace_scope'
    ),
    'MCP hard constraints require runtime status query local-first' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'runtime_status_query_local_first'
            && str_contains((string) ($rule['summary'] ?? ''), 'LOCAL')
            && str_contains((string) ($rule['summary'] ?? ''), 'production')
            && str_contains((string) ($rule['summary'] ?? ''), 'default profile')
            && str_contains((string) ($rule['summary'] ?? ''), 'translation')),
        false,
    ),
    'mcp instructions require local-first status queries' => str_contains(ToolService::instructions(), 'runtime_status_query_local_first')
        || str_contains(ToolService::instructions(), 'LOCAL-FIRST'),
    'mcp instructions ban wiping dirty workspace with git' => str_contains(ToolService::instructions(), 'preserve_dirty_workspace')
        && str_contains(ToolService::instructions(), 'never git checkout')
        && str_contains(ToolService::instructions(), 'dirty-load')
        && str_contains(ToolService::instructions(), 'other-session'),
    'session_startup_notices mention dirty-load preserve' => array_reduce(
        $contract['session_startup_notices'] ?? [],
        static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice)
            && str_contains($notice, 'preserve_dirty_workspace')
            && str_contains($notice, 'dirty-load')),
        false,
    ),
    'MCP hard constraints require host editor rules mcp-generated only' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'host_editor_rules_mcp_generated_only'
            && str_contains((string) ($rule['summary'] ?? ''), 'MANDATORY')
            && str_contains((string) ($rule['summary'] ?? ''), 'MUST NOT be hand-authored')
            && str_contains((string) ($rule['summary'] ?? ''), 'generated only by MCP')
            && str_contains((string) ($rule['summary'] ?? ''), '.cursor/rules')
            && str_contains((string) ($rule['summary'] ?? ''), 'global_rules_dual_write_mcp_and_host')),
        false,
    ),
    'mcp_operational include global_rules_dual_write_mcp_and_host' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'dual-write')
            && str_contains((string) ($rule['summary'] ?? ''), '~/.cursor/rules')
            && str_contains((string) ($rule['summary'] ?? ''), 'HardConstraintsCatalog')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBID MCP-only')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_requires_code_evidence')),
        false,
    ),
    'mcp_operational include learning_rule_extraction_must_be_abstract' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'learning_rule_extraction_must_be_abstract'
            && str_contains((string) ($rule['summary'] ?? ''), 'ABSTRACT')
            && str_contains((string) ($rule['summary'] ?? ''), 'positive_example')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
            && str_contains((string) ($rule['summary'] ?? ''), 'reusable_rule')
            && str_contains((string) ($rule['summary'] ?? ''), 'learning-rule-extraction-abstract.mdc')),
        false,
    ),
    'session_learning gate references learning_rule_extraction_must_be_abstract' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'session_learning_knowledge_conflict_gate'
            && str_contains((string) ($rule['summary'] ?? ''), 'learning_rule_extraction_must_be_abstract')),
        false,
    ),
    'mcp instructions mention plan_review_three_lenses' => str_contains(
        ToolService::instructions(),
        'plan_review_three_lenses'
    ),
    'mcp instructions mention plan_review_requires_code_evidence' => str_contains(
        ToolService::instructions(),
        'plan_review_requires_code_evidence'
    ),
    'mcp instructions mention plan_review_requires_impact_surface' => str_contains(
        ToolService::instructions(),
        'plan_review_requires_impact_surface'
    ),
    'mcp instructions mention scheme_requires_architecture_review' => str_contains(
        ToolService::instructions(),
        'scheme_requires_architecture_review'
    ),
    'global_rules_dual_write mentions plan_review_three_lenses mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_three_lenses')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan-review-three-lenses.mdc')),
        false,
    ),
    'mcp instructions mention user_facing_verdict_last' => str_contains(
        ToolService::instructions(),
        'user_facing_verdict_last'
    ),
    'mcp instructions mention user_facing_brief_plain_report' => str_contains(
        ToolService::instructions(),
        'user_facing_brief_plain_report'
    ),
    'mcp instructions mention plan_complete_self_review_then_implement' => str_contains(
        ToolService::instructions(),
        'plan_complete_self_review_then_implement'
    ),
    'mcp instructions mention global_rules_dual_write_mcp_and_host' => str_contains(
        ToolService::instructions(),
        'global_rules_dual_write_mcp_and_host'
    ),
    'global_rules_dual_write mentions plan_review_requires_impact_surface mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_review_requires_impact_surface')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan-review-requires-impact-surface.mdc')),
        false,
    ),
    'global_rules_dual_write mentions scheme_requires_architecture_review mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'scheme_requires_architecture_review')
            && str_contains((string) ($rule['summary'] ?? ''), 'scheme-requires-architecture-review.mdc')),
        false,
    ),
    'global_rules_dual_write mentions plan_complete_self_review_then_implement mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_complete_self_review_then_implement')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan-complete-self-review-then-implement.mdc')),
        false,
    ),
    'global_rules_dual_write mentions plan_implementability_checklist mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'plan_implementability_checklist')
            && str_contains((string) ($rule['summary'] ?? ''), 'plan-implementability-checklist.mdc')),
        false,
    ),
    'global_rules_dual_write mentions requirement_engineering_grade_gate mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'requirement_engineering_grade_gate')
            && str_contains((string) ($rule['summary'] ?? ''), 'requirement-engineering-grade-gate.mdc')),
        false,
    ),
    'global_rules_dual_write mentions requirement_scan_architecture_smell_gate mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'requirement_scan_architecture_smell_gate')
            && str_contains((string) ($rule['summary'] ?? ''), 'requirement-scan-architecture-smell-gate.mdc')),
        false,
    ),
    'global_rules_dual_write mentions business_forbids_sql_dialect mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'business_forbids_sql_dialect')
            && str_contains((string) ($rule['summary'] ?? ''), 'business-forbids-sql-dialect.mdc')),
        false,
    ),
    'global_rules_dual_write mentions user_facing_verdict_last mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'user_facing_verdict_last')
            && str_contains((string) ($rule['summary'] ?? ''), 'user-facing-verdict-last.mdc')),
        false,
    ),
    'global_rules_dual_write mentions user_facing_brief_plain_report mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'user_facing_brief_plain_report')
            && str_contains((string) ($rule['summary'] ?? ''), 'user-facing-brief-plain-report.mdc')),
        false,
    ),
    'global_rules_dual_write mentions browser_operator_non_preemptive mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'browser_operator_non_preemptive')
            && str_contains((string) ($rule['summary'] ?? ''), 'browser-operator-non-preemptive.mdc')),
        false,
    ),
    'mcp_operational include framework_demos_live_in_weline_demo' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'framework_demos_live_in_weline_demo'
            && str_contains((string) ($rule['summary'] ?? ''), 'Weline_Demo')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBID')
            && str_contains((string) ($rule['summary'] ?? ''), '*Demo')
            && str_contains((string) ($rule['summary'] ?? ''), 'gitignored')
            && str_contains((string) ($rule['summary'] ?? ''), 'framework-demos-live-in-weline-demo.mdc')),
        false,
    ),
    'global_rules_dual_write mentions framework_demos_live_in_weline_demo mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'framework_demos_live_in_weline_demo')
            && str_contains((string) ($rule['summary'] ?? ''), 'framework-demos-live-in-weline-demo.mdc')),
        false,
    ),
    'mcp instructions mention framework_demos_live_in_weline_demo' => str_contains(
        ToolService::instructions(),
        'framework_demos_live_in_weline_demo'
    ),
    'mcp_operational include production_http_probe_forbids_agent_local_curl' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'production_http_probe_forbids_agent_local_curl'
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBIDDEN')
            && str_contains((string) ($rule['summary'] ?? ''), 'shared_ban')
            && str_contains((string) ($rule['summary'] ?? ''), '127.0.0.1')
            && str_contains((string) ($rule['summary'] ?? ''), 'production-http-probe-forbids-agent-local-curl.mdc')),
        false,
    ),
    'global_rules_dual_write mentions production_http_probe_forbids_agent_local_curl mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'production_http_probe_forbids_agent_local_curl')
            && str_contains((string) ($rule['summary'] ?? ''), 'production-http-probe-forbids-agent-local-curl.mdc')),
        false,
    ),
    'mcp instructions mention production_http_probe_forbids_agent_local_curl' => str_contains(
        ToolService::instructions(),
        'production_http_probe_forbids_agent_local_curl'
    ),
    'mcp_operational include wls_managed_nginx_supports_fpm_origin' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'wls_managed_nginx_supports_fpm_origin'
            && str_contains((string) ($rule['summary'] ?? ''), 'origin_mode')
            && str_contains((string) ($rule['summary'] ?? ''), 'server:origin:set')
            && str_contains((string) ($rule['summary'] ?? ''), 'php-fpm')
            && str_contains((string) ($rule['summary'] ?? ''), '/etc/nginx')
            && str_contains((string) ($rule['summary'] ?? ''), 'wls-managed-nginx-supports-fpm-origin.mdc')),
        false,
    ),
    'global_rules_dual_write mentions wls_managed_nginx_supports_fpm_origin mirror' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'global_rules_dual_write_mcp_and_host'
            && str_contains((string) ($rule['summary'] ?? ''), 'wls_managed_nginx_supports_fpm_origin')
            && str_contains((string) ($rule['summary'] ?? ''), 'wls-managed-nginx-supports-fpm-origin.mdc')),
        false,
    ),
    'mcp instructions mention wls_managed_nginx_supports_fpm_origin' => str_contains(
        ToolService::instructions(),
        'wls_managed_nginx_supports_fpm_origin'
    ),
    'MCP hard constraints require skills fetch from MCP' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'mcp_skills_fetch_from_mcp'
            && str_contains((string) ($rule['summary'] ?? ''), 'resolve_skill')
            && str_contains((string) ($rule['summary'] ?? ''), 'get_skill')),
        false,
    ),
    'MCP hard constraints require greeting lists skills and commands' => array_reduce(
        is_array($hardConstraintsPackage['mcp_operational'] ?? null) ? $hardConstraintsPackage['mcp_operational'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'greeting_lists_mcp_skills_and_commands'
            && str_contains((string) ($rule['summary'] ?? ''), 'hi')),
        false,
    ),
    'session_startup_notices mention mcp_skills' => array_reduce(
        $contract['session_startup_notices'] ?? [],
        static fn (bool $ok, mixed $notice): bool => $ok || (is_string($notice) && str_contains($notice, 'mcp_skills')),
        false,
    ),
    'mcp instructions include hard-constraints preamble' => str_contains(ToolService::instructions(), 'hard-constraints.v1')
        && str_contains(ToolService::instructions(), 'prepare_project')
        && !str_contains(substr(ToolService::instructions(), 0, 400), 'w-field'),
    'pinned includes Theme开发总指南' => in_array(
        'app/code/Weline/Theme/doc/开发/Theme开发总指南.md',
        $pinned,
        true,
    ),
    'pinned includes AI hard rules index' => in_array(
        'app/code/Weline/Ai/doc/AI硬规则索引.md',
        $pinned,
        true,
    ),
    'pinned includes Taglib scenario mapping' => in_array(
        'app/code/Weline/Taglib/doc/场景映射表.md',
        $pinned,
        true,
    ),
    'surfaces include taglib_ui_control' => ($taglibSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_TAGLIB_UI_CONTROL,
    'surfaces include hook_extension' => ($hookSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_HOOK_EXTENSION,
    'surfaces include event_extension' => ($eventSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_EVENT_EXTENSION,
    'surfaces include template_i18n' => ($i18nSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_TEMPLATE_I18N,
    'surfaces include module_upgrade_gate' => ($moduleUpgradeSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_MODULE_UPGRADE,
    'surfaces include module_i18n_csv' => ($moduleI18nCsvSurface['id'] ?? '') === GuidanceWorkflowCatalog::SURFACE_MODULE_I18N_CSV,
    'pinned includes module i18n csv doc' => in_array(
        'app/code/Weline/I18n/doc/模块翻译CSV规范.md',
        $pinned,
        true,
    ),
    'resolveActiveSurfaceIds matches i18n csv task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_MODULE_I18N_CSV,
        $activeI18nCsvIds,
        true,
    ),
    'hard_rules require i18n collect' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'i18n:collect')),
        false,
    ),
    'mandatory_before_closeout includes i18n csv collect' => in_array(
        'module_i18n_csv_collected_when_strings_changed',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'mandatory_before_closeout includes default website locales translation' => in_array(
        'default_website_locales_translated_when_user_asks_translation',
        is_array($contract['mandatory_before_closeout'] ?? null) ? $contract['mandatory_before_closeout'] : [],
        true,
    ),
    'hard_constraints include user_mentions_translation_all_default_website_locales' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'user_mentions_translation_all_default_website_locales'
            && str_contains((string) ($rule['summary'] ?? ''), 'Website::ID_DEFAULT')
            && str_contains((string) ($rule['summary'] ?? ''), 'never stop at en_US')
            && str_contains((string) ($rule['summary'] ?? ''), 'system dictionary')
            && str_contains((string) ($rule['summary'] ?? ''), 'git-slim')
            && str_contains((string) ($rule['summary'] ?? ''), 'zh_Hans_CN.csv')
            && str_contains((string) ($rule['summary'] ?? ''), 'en_US.csv')
            && str_contains((string) ($rule['summary'] ?? ''), 'NOT a ban on non-framework')),
        false,
    ),
    'hard_constraints include module_i18n_chinese_source_default' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'module_i18n_chinese_source_default'
            && str_contains((string) ($rule['summary'] ?? ''), 'Simplified Chinese')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBIDDEN')
            && str_contains((string) ($rule['summary'] ?? ''), 'English')
            && str_contains((string) ($rule['summary'] ?? ''), 'CORRECT')),
        false,
    ),
    'hard_constraints include active_locale_must_show_target_language' => array_reduce(
        is_array($hardConstraintsPackage['rules'] ?? null) ? $hardConstraintsPackage['rules'] : [],
        static fn (bool $ok, mixed $rule): bool => $ok || (is_array($rule)
            && ($rule['id'] ?? '') === 'active_locale_must_show_target_language'
            && str_contains((string) ($rule['summary'] ?? ''), 'ACTIVE')
            && str_contains((string) ($rule['summary'] ?? ''), 'DEFAULT')
            && str_contains((string) ($rule['summary'] ?? ''), 'FORBIDDEN')
            && str_contains((string) ($rule['summary'] ?? ''), 'Chinese source')),
        false,
    ),
    'mcp instructions mention chinese source default' => str_contains(
        ToolService::instructions(),
        'module_i18n_chinese_source_default',
    ),
    'mcp instructions mention active locale target language' => str_contains(
        ToolService::instructions(),
        'active_locale_must_show_target_language',
    ),
    'mcp instructions mention default-website translation' => str_contains(
        ToolService::instructions(),
        'user_mentions_translation_all_default_website_locales',
    ),
    'module_i18n_csv surface requires chinese source default' => array_reduce(
        is_array($moduleI18nCsvSurface['norms'] ?? null) ? $moduleI18nCsvSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'chinese_source_default'),
        false,
    ),
    'module_i18n_csv surface requires active locale target language' => array_reduce(
        is_array($moduleI18nCsvSurface['norms'] ?? null) ? $moduleI18nCsvSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'active_locale_must_show_target_language'),
        false,
    ),
    'module_i18n_csv surface requires default website locales' => array_reduce(
        is_array($moduleI18nCsvSurface['norms'] ?? null) ? $moduleI18nCsvSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'user_mentions_translation_all_default_website_locales'),
        false,
    ),
    'pinned includes module upgrade gate doc' => in_array(
        'app/code/Weline/Framework/doc/3-开发/模块版本与升级门禁.md',
        $pinned,
        true,
    ),
    'resolveActiveSurfaceIds matches module upgrade task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_MODULE_UPGRADE,
        $activeModuleUpgradeIds,
        true,
    ),
    'hard_rules require module version bump' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'etc/module.php')),
        false,
    ),
    'module_upgrade_gate forbids change set without bump' => in_array(
        'Changing Model/Controller/event/hook/register without bumping etc/module.php version in the same change set',
        is_array($moduleUpgradeSurface['template_surface_rules']['forbidden'] ?? null)
            ? $moduleUpgradeSurface['template_surface_rules']['forbidden']
            : [],
        true,
    ),
    'module_upgrade_gate module_version_bump_gate norm present' => array_reduce(
        is_array($moduleUpgradeSurface['norms'] ?? null) ? $moduleUpgradeSurface['norms'] : [],
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm) && ($norm['id'] ?? '') === 'module_version_bump_gate'),
        false,
    ),
    'taglib surface has authoritative_docs' => is_array($taglibSurface['authoritative_docs'] ?? null)
        && count($taglibSurface['authoritative_docs']) >= 2,
    'resolveActiveSurfaceIds matches hook task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_HOOK_EXTENSION,
        $activeHookIds,
        true,
    ),
    'resolveActiveSurfaceIds matches taglib task' => in_array(
        GuidanceWorkflowCatalog::SURFACE_TAGLIB_UI_CONTROL,
        $activeTaglibIds,
        true,
    ),
    'authoritative_hard_rules_index present' => ($contract['authoritative_hard_rules_index'] ?? '')
        === 'app/code/Weline/Ai/doc/AI硬规则索引.md',
    'hard_rules require Taglib scenario mapping' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'Taglib')),
        false,
    ),
    'hard_rules forbid taglib callback literal @static' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'callback') && str_contains($rule, '@static')),
        false,
    ),
    'taglib surface forbids callback literal @static' => in_array(
        'Literal @static(...) inside Taglib callback()/runtime_callback() HTML return strings',
        is_array($taglibSurface['template_surface_rules']['forbidden'] ?? null)
            ? $taglibSurface['template_surface_rules']['forbidden']
            : [],
        true,
    ),
    'hard_rules require Hook triple' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'hook.php')),
        false,
    ),
    'hard_rules require hook type partials or layouts' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'partials') && str_contains($rule, 'layouts')),
        false,
    ),
    'hook surface forbids invented type segment' => in_array(
        'Inventing type segment (theme-editor, checkout, product, account, …) — type is ONLY partials or layouts',
        is_array($hookSurface['template_surface_rules']['forbidden'] ?? null)
            ? $hookSurface['template_surface_rules']['forbidden']
            : [],
        true,
    ),
    'hard_rules forbid phtml __()' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, '__()')),
        false,
    ),
    'extension matrix ui_control points to scenario mapping' => array_reduce(
        is_array($contract['extension_point_matrix'] ?? null) ? $contract['extension_point_matrix'] : [],
        static fn (bool $ok, mixed $row): bool => $ok || (is_array($row)
            && ($row['intent'] ?? '') === 'ui_control'
            && str_contains((string) ($row['index'] ?? ''), '场景映射表')),
        false,
    ),
    'pinned does not elevate attribute-named specialty as primary skill' => !in_array(
        'app/code/Weline/Theme/doc/frontend-section-weline-code.md',
        $pinned,
        true,
    ),
    'hard_rules point to frontend_development surface' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'frontend_development')),
        false,
    ),
    'hard_rules require doc reconcile' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'reconcile')),
        false,
    ),
    'hard_rules require plan todo evidence closeout' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'per-todo evidence')),
        false,
    ),
    'hard_rules require tablet/PC responsive' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, '768')),
        false,
    ),
    'section identity is one norm among many' => $hasSectionIdentityNorm && count($norms) >= 5,
    'theme_layout_widget_owner norm exists' => in_array('theme_layout_widget_owner', $frontendNormIdSet, true),
    'frontend_development norms include required_default_always_present' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (is_array($norm)
            && ($norm['id'] ?? '') === 'required_default_always_present_without_user_deleted'
            && str_contains((string) ($norm['summary'] ?? ''), 'user_deleted@{versionId}')),
        false,
    ),
    'hard_rules require preview storefront delivery parity' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule)
            && str_contains($rule, 'preview_storefront_delivery_parity')
            && str_contains($rule, 'FORBIDDEN')
            && str_contains($rule, 'SAME business logic')
            && str_contains($rule, 'early-return')),
        false,
    ),
    'hard_rules require theme layout widget owner' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule)
            && str_contains($rule, 'check-theme-layout-widgets')
            && str_contains($rule, 'SAME module')
            && str_contains($rule, 'CROSS module')
            && str_contains($rule, 'default_injections')),
        false,
    ),
    'forbidden rules catch non-Theme layout widgets' => array_reduce(
        $forbidden,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'Non-Weline_Theme')),
        false,
    ),
    'responsive and docs norms exist' => in_array('responsive_tablet_pc', $frontendNormIdSet, true)
        && in_array('docs_reconcile_per_feature', $frontendNormIdSet, true)
        && in_array('feature_delivery_urls', $frontendNormIdSet, true),
    'required rules mention section identity' => array_reduce(
        $required,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'section identity')),
        false,
    ),
    'forbidden rules still catch missing section identity' => array_reduce(
        $forbidden,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'section identity')),
        false,
    ),
    'authoritative_doc is Theme开发总指南' => ($frontend['authoritative_doc'] ?? '')
        === 'app/code/Weline/Theme/doc/开发/Theme开发总指南.md',
    'frontend verification includes welineModules collect' => in_array(
        'php bin/w resource:compile welineModules',
        is_array($frontend['verification_commands'] ?? null) ? $frontend['verification_commands'] : [],
        true,
    ),
    'theme_js_module_declare_only requires collect verify' => array_reduce(
        $norms,
        static fn (bool $ok, mixed $norm): bool => $ok || (
            is_array($norm)
            && ($norm['id'] ?? '') === 'theme_js_module_declare_only'
            && ($norm['verify'] ?? '') === 'php bin/w resource:compile welineModules'
        ),
        false,
    ),
    'chapter_delivery schema present' => ($chapterDelivery['schema'] ?? '') === 'chapter-delivery.v1',
    'chapter_delivery has four acceptance segments' => ($chapterDelivery['acceptance_segments'] ?? []) === [
        'unit_test',
        'runtime',
        'webui',
        'dev_log',
    ],
    'chapter_delivery requires visual acceptance closeout' => in_array(
        'visual_acceptance_pass_for_webui_cases_or_na',
        is_array($chapterDelivery['mandatory_before_chapter_closeout'] ?? null)
            ? $chapterDelivery['mandatory_before_chapter_closeout']
            : [],
        true,
    ),
    'chapter_delivery webui_defaults require visual acceptance' => ($webuiDefaults['visual_acceptance_required'] ?? false) === true,
    'chapter_delivery visual_evidence is non-empty' => $visualEvidence !== [],
    'chapter_delivery forbids text-only visual claims' => in_array(
        'text_only_visual_claim_without_screenshot',
        is_array($webuiDefaults['forbidden_substitutes'] ?? null)
            ? $webuiDefaults['forbidden_substitutes']
            : [],
        true,
    ),
    'hard_rules require delivery urls' => array_reduce(
        $hardRules,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && (
            str_contains($rule, '交付地址') || str_contains($rule, 'Delivery URLs')
        )),
        false,
    ),
    'required rules mention delivery urls' => array_reduce(
        $required,
        static fn (bool $ok, mixed $rule): bool => $ok || (is_string($rule) && str_contains($rule, 'frontend/backend/API URLs')),
        false,
    ),
    'mandatory_before_code includes webui acceptance agreement' => in_array(
        'webui_acceptance_cases_agreed_for_web_surface',
        is_array($contract['mandatory_before_code'] ?? null) ? $contract['mandatory_before_code'] : [],
        true,
    ),
    'template_surface_rules remains compatibility alias' => ($templateRules['surface'] ?? '') === 'frontend_development'
        && ($templateRules['label'] ?? '') === '前端开发规范',
];

$failed = false;
foreach ($checks as $label => $passed) {
    if ($passed) {
        fwrite(STDOUT, "[PASS] {$label}\n");
        continue;
    }
    $failed = true;
    fwrite(STDERR, "[FAIL] {$label}\n");
}

exit($failed ? 1 : 0);
