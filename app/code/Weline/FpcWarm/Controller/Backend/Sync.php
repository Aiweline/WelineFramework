<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Controller\Backend;

use Weline\FpcWarm\Controller\SyncActions;
use Weline\Framework\App\Controller\BackendController;

/**
 * 协助预热同步端点（后台前缀下，机器对机器）。
 *
 * 鉴权不走后台登录会话，而是 Bearer token（grant 表校验）；
 * 后台前缀本身是私密路径，双重门槛。
 */
class Sync extends BackendController
{
    use SyncActions;

    /** 机器调用没有后台会话，token 由 SyncActions::index() 校验。 */
    protected function loginCheck(): void
    {
    }
}
