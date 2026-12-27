<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Api;

/**
 * Weline_DeveloperWorkspace 对外发布的 Hook 名称契约。
 * 面板扩展 Tab 已统一改由各模块 PanelTabProvider 提供，不再使用 Hook 注入按钮/HTML。
 */
final class HookNames
{
    private function __construct()
    {
    }
}
