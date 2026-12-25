<?php

declare(strict_types=1);

namespace Weline\I18n\Controller\Frontend\Switcher;

use Weline\Framework\App\Controller\FrontendController;
use Weline\I18n\Taglib\LanguageSwitcher;

/**
 * 公开语言目录（只读、HTTP 可缓存）。
 *
 * 语言/货币目录对所有访客一致，不需要 Worker Session。
 * 走 QueryBin 会给每个访客分配会话，量大时触发
 * 「工作会话已达上限」；此端点直接输出缓存友好的 JSON，
 * 前端语言面板优先使用它，QueryBin 仅作兜底。
 *
 * @Extra type=fpc enabled=true ttl=300
 */
class Catalog extends FrontendController
{
    public function get()
    {
        $payload = LanguageSwitcher::renderLazyPanelCatalog([
            'website_id' => (int)($this->request->getParam('website_id') ?? 0),
            'display_locale_code' => (string)($this->request->getParam('display_locale_code') ?? ''),
            'current' => (string)($this->request->getParam('current') ?? ''),
        ]);

        // fetchJson() 内部抛 ResponseTerminateException 从不返回，必须直接在最终发出的
        // Response 上设置缓存头，否则缓存头永远不会上线。
        $response = \Weline\Framework\Http\Response::json($this->success('', $payload));
        // 目录对所有访客一致：允许浏览器/CDN 缓存，避免每次开面板都回源。
        // 公共共享响应不种身份 Cookie，避免 Set-Cookie / Vary: Cookie 阻断浏览器与 CDN 缓存。
        $response->setHeader('X-Weline-Protocol-Document', '1');
        $response->setHeader('Cache-Control', 'public, max-age=300, stale-while-revalidate=600');
        $response->setHeader('CDN-Cache-Control', 'public, max-age=300');
        $response->setHeader('Cloudflare-CDN-Cache-Control', 'public, max-age=300');
        $response->setHeader('Vary', 'Accept-Encoding');

        throw new \Weline\Framework\Http\ResponseTerminateException($response);
    }
}
