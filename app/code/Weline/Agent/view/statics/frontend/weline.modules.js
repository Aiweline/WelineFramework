/**
 * Weline_Agent 前端模块注册（weline.modules.js）
 *
 * data-weline-load="agentChat" / "agentFlow" → 加载对应 JS 并挂载。
 * 必须使用 Object.assign 形式：resource 编译器只解析该写法。
 */
window.WelineModulesConfig = window.WelineModulesConfig || {};
window.WelineModulesConfig.modules = window.WelineModulesConfig.modules || {};
window.WelineModulesConfig.moduleAliases = window.WelineModulesConfig.moduleAliases || {};

Object.assign(window.WelineModulesConfig.modules, {
    agentChat: {
        paths: [
            "Weline_Agent::js/agent-model-picker.js?v=20261219-model-picker-4",
            "Weline_Agent::js/agent-tree-select.js?v=20261219-tree-select-2",
            "Weline_Agent::js/agent-chat.js?v=20261219-agent-chat-55"
        ],
        globalVar: null,
        load: "eager",
        description: "通用智能体聊天页"
    },
    agentFlow: {
        paths: [
            "Weline_Agent::js/agent-model-picker.js?v=20261219-model-picker-4",
            "Weline_Agent::js/agent-flow.js?v=20261219-agent-flow-28"
        ],
        globalVar: null,
        load: "eager",
        description: "可视化角色流程编辑/运行页"
    },
    agentTeam: {
        paths: [
            "Weline_Agent::js/agent-team.js?v=20261225-agent-team-7"
        ],
        globalVar: null,
        load: "eager",
        description: "团队平台页（组织/项目/任务/监控/流程/产出）"
    }
});
