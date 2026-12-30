<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\Http\ErrorPageRenderer;
use Weline\Framework\Http\Seo\SeoPageProfileBag;
use Weline\MroParts\Service\MroRouteMap;
use Weline\Websites\Api\Catalog\WebsiteCatalogInterface;

/**
 * MRO 前台控制器公共渲染与 SEO 收口（Trait，非抽象类，兼容框架控制器扫描器）。
 */
trait MroPageTrait
{
    protected function mroWebsiteId(): int
    {
        return MroRouteMap::resolveWebsiteId();
    }

    protected function mroBaseUrl(): string
    {
        $websiteId = $this->mroWebsiteId();
        try {
            /** @var WebsiteCatalogInterface $catalog */
            $catalog = \Weline\Framework\Manager\ObjectManager::getInstance(WebsiteCatalogInterface::class);
            foreach ($catalog->all() as $w) {
                if ((int)$w->id === $websiteId && trim((string)$w->url) !== '') {
                    return rtrim(trim((string)$w->url), '/');
                }
            }
        } catch (\Throwable) {
        }
        $host = (string)($this->request->getServer('HTTP_HOST') ?: 'mro-demo.test.weline.com');

        return 'https://' . $host;
    }

    protected function mroParam(string $key, string $default = ''): string
    {
        $value = $this->request->getParam($key, null);
        if ($value === null || is_array($value) || $value === '') {
            // 兜底 Context / 全局回填（持久 Worker 下 query 重建可能丢参）
            try {
                $ctxVal = \Weline\Framework\Context::current()->get('input.query.' . $key);
                if (is_string($ctxVal) && $ctxVal !== '') {
                    return trim($ctxVal);
                }
            } catch (\Throwable) {
            }
            $globals = $_GET[$key] ?? ($GLOBALS['_GET'][$key] ?? null);
            if (is_string($globals) && $globals !== '') {
                return trim($globals);
            }

            return $default;
        }

        return trim((string)$value);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function renderMroPage(
        string $template,
        string $title,
        string $description,
        string $canonicalPath,
        array $data = [],
        string $robots = 'index,follow'
    ): string {
        $base = $this->mroBaseUrl();
        $canonical = str_starts_with($canonicalPath, 'http')
            ? $canonicalPath
            : $base . (str_starts_with($canonicalPath, '/') ? $canonicalPath : '/' . $canonicalPath);

        SeoPageProfileBag::replace([
            'page_type' => 'mro_page',
            'title' => $title,
            'meta_title' => $title,
            'description' => $description,
            'meta_description' => $description,
            'canonical_url' => $canonical,
            'robots' => $robots,
            'site_name' => 'SpecParts Supply',
        ]);

        $this->layoutType = 'mro.default';
        $this->request->setGet('page_type', 'mro_page');
        $this->request->setGet('layout_type', 'mro');
        $this->request->setGet('layout_option', 'default');
        $this->request->setGet('theme_page_title', $title);

        $this->assign('page_title', $title);
        $this->assign('title', $title);
        $this->assign('meta_title', $title);
        $this->assign('meta_description', $description);
        $this->assign('canonical_url', $canonical);
        $this->assign('robots', $robots);
        $this->assign('showSidebar', false);
        $this->assign('mro_base_url', $base);
        $this->assign('mro_content_template', 'Weline_MroParts::templates/frontend/' . $template . '.phtml');

        foreach ($data as $key => $value) {
            $this->assign((string)$key, $value);
        }

        return (string)$this->fetch('Weline_Theme::theme/frontend/layouts/mro/default.phtml');
    }

    protected function mroNotFound(string $message = 'Not Found'): never
    {
        $html = ErrorPageRenderer::render(404, $message, [
            'area' => 'frontend',
            'lang' => (string)(\Weline\Framework\Env\WelineEnv::getLang() ?: 'en_US'),
            'website_code' => (string)(\Weline\Framework\Runtime\RequestContext::getWelineWebsiteCode() ?: ''),
        ]);
        $response = $this->request->getResponse();
        $response->setHttpResponseCode(404);
        $response->setHeader('Content-Type', 'text/html; charset=UTF-8');
        $response->setHeader('Cache-Control', 'no-store');
        $response->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $response->setBody($html);
        throw $response->terminate();
    }

    /**
     * 提取访客在 /parts/{xxx} 中实际输入的原始大小写串（不取已被路由灌参规范化过的 query）。
     */
    protected function mroRawPartSegmentFromUri(): string
    {
        $uris = [
            (string)$this->request->getServer('WELINE_ORIGIN_REQUEST_URI'),
            (string)\Weline\Framework\Env\WelineEnv::serverOrGlobal('WELINE_ORIGIN_REQUEST_URI', ''),
            (string)$this->request->getServer('REQUEST_URI'),
            (string)\Weline\Framework\Env\WelineEnv::serverOrGlobal('REQUEST_URI', ''),
        ];
        foreach ($uris as $uri) {
            if ($uri === '') {
                continue;
            }
            if (preg_match('#/parts/([^/?#]+)#i', $uri, $m) === 1) {
                return rawurldecode((string)$m[1]);
            }
        }

        return $this->mroParam('oem');
    }

    protected function mroRedirect301(string $path): never
    {
        // 直接抛官方 RedirectException，避免 response_redirect_before 观察者给相对路径补尾斜杠
        $target = str_starts_with($path, 'http') ? $path : ($this->mroBaseUrl() . $path);
        throw new \Weline\Framework\Http\RedirectException($target, 301);
    }
}
