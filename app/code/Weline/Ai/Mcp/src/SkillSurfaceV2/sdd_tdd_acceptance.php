<?php

declare(strict_types=1);

/**
 * skill-v2 surface: sdd_tdd_acceptance（格物验收 · SDD+TDD+PM 细节验收）
 *
 * 可执行程序：规格 AC 先行 -> 失败测试先行 -> 版本指纹 -> curl 分层 -> 真机逐条取证 -> 边界制造 -> 矩阵收尾。
 * 踩坑库与流程控制细节在权威文档；本 surface 只放可执行骨架与判据。
 * 标准：app/code/Weline/Ai/doc/AI技能编写标准.md
 * 权威：app/code/Weline/Ai/doc/格物验收方法论.md
 */
return [
    'id' => 'sdd_tdd_acceptance',
    'spec' => 'skill-v2',
    'label' => '格物验收（SDD+TDD · PM 细节验收）',
    'description' => '验收/测试/验证功能/开发新需求时强制执行：AC 编号规格先行、核心逻辑失败测试先行、真机逐条取证（DOM/截图/DB/curl）；验版本指纹防缓存假象；金标准端到端证据优先；主动制造异常态；探针埋独有串+攻击载荷用完归档；矩阵+台账收尾。拒绝宏观验收一句话。',
    'triggers' => [
        '验收', '测试', '验证功能', '走验收', '格物', '细节验收', 'acceptance', 'sdd', 'tdd',
        '产品经理验收', 'pm 验收', '测试就按照这个', '验收流程', 'ac-', '验收矩阵',
    ],
    'authoritative_skill' => 'sdd-tdd-acceptance',
    'authoritative_doc' => 'app/code/Weline/Ai/doc/格物验收方法论.md',
    'authoritative_docs' => [
        'app/code/Weline/Ai/doc/格物验收方法论.md',
        'app/code/Weline/Ai/doc/AI工程交付流程.md',
    ],
    'when' => [
        '用户要求验收/测试/验证功能或开发新需求',
        '功能开发完成进入收口汇报前',
        '修复 bug 后需要证明已修复',
        '排除：纯文档/纯咨询无运行产物',
    ],
    'inputs' => [
        '需求原文与验收标准（无则先写 AC 编号规格）',
        '被测环境地址与访问凭据（穿章/账号）',
        '本回合改动文件清单（回归范围依据）',
    ],
    'procedure' => [
        '写规格：AC 逐条编号，各含主路径+边界+异常+明确不做，禁空话。',
        '核心逻辑先写失败测试（数据/状态机/权限/计算），UI 层列验收用例。',
        '实现后验版本指纹：静态版本号递增或特征串在线，再开始取证。',
        'curl 先验 API 层（状态/字段/错误文案），修好后端再上浏览器。',
        '真机逐条 AC 取证：真实操作路径，每条独立 DOM/截图/DB/日志证据。',
        '制造异常：空/不存在/无权限至少 3 个；安全面加活性攻击载荷探针。',
        '金标准收尾：成本可承受就走真实端到端（真发真点），矩阵+台账记录。',
    ],
    'checklist' => [
        '每条 AC 有独立可复核证据，非一句话宏观验收',
        '版本指纹已验（被测的就是刚写的代码）',
        '至少制造过 3 个异常路径且错误文案可读可行动',
        '探针带独有标记串且用完已归档/删除',
        '回归失败已用 git 定位归属，他人 WIP 如实标注未触碰',
        '修复后对原失败 AC 重新取证，未引用旧证据',
        '未覆盖项与测试伪影已诚实记录',
    ],
    'anti_patterns' => [
        '单测通过冒充真机验收',
        '只测开心路径不制造失败',
        '没验版本指纹把缓存假象当修复无效或成功',
        '合成事件不查绑定类型就报产品 bug（pointer/mouse 伪影）',
        '间谍盯错端点误判行为缺失',
        '证据是转述而非 DOM/截图/curl 可复核产物',
        '用既有业务数据当探针',
        'UI 能渲染就过，不查数据源是否真供该字段',
    ],
    'evidence' => [
        '验收矩阵表（AC/场景/操作/证据/结果）入台账',
        '探针构造与归档记录',
        'curl/API 层输出摘录 + 浏览器 DOM/截图证据',
    ],
    'norms' => [
        ['id' => 'gewu_no_macro_acceptance', 'summary' => '拒绝宏观验收：禁止「实测通过」一句话；每条 AC 单独操作单独取证，证据必须可复核（DOM/截图/DB/日志/curl 输出），转述不算。'],
        ['id' => 'gewu_version_fingerprint_first', 'summary' => 'UI 验收前先验版本指纹（静态版本号/特征串在线）；新端点必先 route upgrade+server reload，静态必先 republish+reload，否则证据无效。'],
        ['id' => 'gewu_gold_standard_evidence', 'summary' => '证据强度：真实端到端行为 > 网络载荷 > 日志/DB > 代码走读；成本可承受必走最强层，弱层标「旁证」。'],
        ['id' => 'gewu_test_artifact_discipline', 'summary' => '验证失败先怀疑测试装置（事件类型/端点/选择器三层核对），证实装置无误才算产品缺陷；伪影记录防重踩。'],
        ['id' => 'gewu_probe_pattern', 'summary' => '探针三要素：独有标记串（金标准回读）+攻击载荷（安全面）+用完归档；禁用既有业务数据当探针。'],
        ['id' => 'gewu_layered_verification', 'summary' => 'curl 先验 API 层再验浏览器层；对每个 UI 字段追问数据源是否真供给（防 list 接口缺字段类潜伏 bug）。'],
        ['id' => 'gewu_dirty_workspace_attribution', 'summary' => '回归失败先 git 定位归属：非本次引入的不修不碰但如实标注；自己引入的当场修复并复验。'],
        ['id' => 'gewu_fresh_user_path', 'summary' => '以首次进入用户路径验收：默认落地态/必填输入引导/空态死胡同均为必查项，走不到数据即缺陷。'],
    ],
    'verification_commands' => [
        'php app/code/Weline/Ai/Mcp/tests/skill-surface-standard.php',
    ],
];
