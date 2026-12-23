<?php
declare(strict_types=1);

namespace Weline\Agent\Component;

/**
 * AgentDock 可复用组件：左侧图标菜单 + 右侧智能体面板。
 *
 * 同一份模板按配置渲染：
 *   - 只传 menu  → 只有左侧菜单；
 *   - 只传 panel → 只有智能体面板；
 *   - 两者都传   → 完整停靠布局。
 *
 * 用法（任意 Weline 页面，模板内可直接 include，控制器内可直接调用）：
 *
 *   echo AgentDock::render([
 *       'id' => 'afSide',
 *       'menu' => [
 *           'class' => 'af-side',            // 可选：宿主既有布局类
 *           'brand' => ['mark' => 'F', 'title' => __('角色流程'), 'sub' => 'Weline_Agent'],
 *           'items' => [
 *               ['icon' => '＋', 'label' => __('新建流程'), 'action' => 'flow-new'],
 *               ['icon' => '🧩', 'label' => __('流程'), 'href' => '/agent/frontend/flow', 'active' => true],
 *           ],
 *           'body' => $flowMenuHtml,          // 展开后的完整菜单内容（宿主 HTML）
 *       ],
 *       'panel' => [
 *           'class' => 'af-run',
 *           'title' => __('建站助手'),
 *           'status' => ['state' => 'idle', 'text' => __('智能体空闲')],
 *           'placeholder' => __('描述你要建的站点/页面…'),
 *           'textarea_id' => 'flowInput',
 *           'run' => ['id' => 'flowRunBtn', 'label' => '▶', 'title' => __('直接运行流程')],
 *           'extra_html' => '<div class="af-log" id="flowRunLog"></div>',
 *       ],
 *   ]);
 *
 * 前端 API（window.AgentDock）：
 *   setStatus(id, state, text)   state: idle|working|error
 *   setBubbles(id, [{role, text}])
 *   openPanel(id) / closePanel(id)
 *   setPanelAside(id, bool)
 * 事件（document 上监听）：agentdock:action / agentdock:send / agentdock:panel-action
 *   detail = { id, action | text }
 */
final class AgentDock
{
    /** 组件模板绝对路径（宿主可 include 或经 render 调用）。 */
    public static function templatePath(): string
    {
        return BP . 'app/code/Weline/Agent/view/templates/frontend/widgets/agent-dock.phtml';
    }

    /**
     * 渲染组件。
     *
     * @param array{
     *   id?: string,
     *   menu?: array|false|null,
     *   panel?: array|false|null
     * } $config
     */
    public static function render(array $config = []): string
    {
        $dock = $config;
        \ob_start();
        include self::templatePath();

        return (string)\ob_get_clean();
    }
}
