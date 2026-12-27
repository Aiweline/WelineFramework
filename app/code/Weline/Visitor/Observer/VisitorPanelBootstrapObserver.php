<?php

declare(strict_types=1);

namespace Weline\Visitor\Observer;

use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;

/**
 * 兼容保留的空操作 Observer。
 *
 * 「访问事件」Tab 已迁移至模块 PanelTabProvider + 懒水合静态 bundle，
 * 不再向任何业务页面 HTML 注入内联面板引导脚本。对应 event.xml 监听注册也已移除。
 */
class VisitorPanelBootstrapObserver implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        // Intentionally no-op: panel tab registration via inline HTML bootstrap is retired.
    }
}
