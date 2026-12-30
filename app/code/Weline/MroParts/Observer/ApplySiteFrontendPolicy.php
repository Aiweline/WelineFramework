<?php

declare(strict_types=1);

namespace Weline\MroParts\Observer;

use Weline\Framework\App\Env;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Http\RedirectException;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Seo\SeoPageProfileBag;
use Weline\MroParts\Service\GlobalRegionPolicy;
use Weline\MroParts\Service\MroRouteMap;
use Weline\MroParts\Service\MroUrl;
use Weline\SystemConfig\Api\ConfigReader;
use Weline\Theme\Region\GlobalRegion;
use Weline\Theme\Region\GlobalRegionSwitch;

/**
 * 按当前站点作用域的 SystemConfig 应用 MroParts 前端策略（不硬编码任何站点/域名）。
 *
 * 支持的站点级配置（module=Weline_MroParts, area=frontend）：
 * - mroparts/frontend/disabled_global_fragments：要在此站点禁用的全局区片段 id 列表
 *   （作用于 layout 渲染、出口缺失补齐、/theme/frontend/widget/shell 异步水合三条路径，
 *   不影响同实例其他站点）。
 * - mroparts/frontend/redirect_native_search：为真时把原生商城 /search（不含本站 mro_part）301 到 /parts?q=...
 * - mroparts/seo/search_url_template：发布到 SEO SearchAction 的检索 URL 模板（含 {search_term_string}）
 * - mroparts/seo/organization_logo：发布到 JSON-LD Organization 的本站 logo 路径或绝对 URL
 */
final class ApplySiteFrontendPolicy implements ObserverInterface
{
    private const MODULE = 'Weline_MroParts';

    public function __construct(
        private readonly Request $request,
        private readonly ConfigReader $configReader,
    ) {
    }

    public function execute(Event &$event): void
    {
        if ($this->request->isBackend() || $this->request->isApiBackend() || $this->request->isApiFrontend()) {
            return;
        }

        try {
            $this->applyGlobalRegionSwitch();
            $this->applyNativeSearchRedirect();
            $this->applySeoProfile();
        } catch (RedirectException $e) {
            throw $e;
        } catch (\Throwable) {
            // 前端策略属于增量增强，任何配置异常都不应阻断正常页面渲染
        }
    }

    private function applyGlobalRegionSwitch(): void
    {
        $disabled = $this->configReader->get(
            'mroparts/frontend/disabled_global_fragments',
            self::MODULE,
            ConfigReader::area_FRONTEND,
            [],
            null
        );
        if (GlobalRegionPolicy::normalizeIds($disabled) === []) {
            return;
        }
        if (!class_exists(GlobalRegionSwitch::class) || !class_exists(GlobalRegion::class)) {
            return;
        }

        $base = Env::getInstance()->getConfig('theme/base_contributions', []);
        $base = is_array($base) ? $base : [];
        $merged = GlobalRegionPolicy::mergeDisabledItems($base, $disabled);
        GlobalRegion::useSwitch(new GlobalRegionSwitch($merged));
    }

    private function applyNativeSearchRedirect(): void
    {
        $enabled = $this->configReader->get(
            'mroparts/frontend/redirect_native_search',
            self::MODULE,
            ConfigReader::area_FRONTEND,
            false,
            null
        );
        if (!filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $origin = MroRouteMap::rawPublicPathFromServer();
        if ($origin === '') {
            return;
        }
        $path = trim(MroUrl::stripLocaleAndCurrencyPrefix((string)(parse_url($origin, PHP_URL_PATH) ?: $origin)), '/');
        if (strcasecmp($path, 'search') !== 0) {
            return;
        }

        $q = trim((string)$this->request->getParam('q', ''));
        if (mb_strlen($q) > 200) {
            $q = mb_substr($q, 0, 200);
        }
        $target = '/parts' . ($q !== '' ? '?q=' . rawurlencode($q) : '');
        throw new RedirectException($target, 301);
    }

    private function applySeoProfile(): void
    {
        $profile = [];
        $searchTemplate = trim((string)$this->configReader->get(
            'mroparts/seo/search_url_template',
            self::MODULE,
            ConfigReader::area_FRONTEND,
            '',
            null
        ));
        if ($searchTemplate !== '' && str_contains($searchTemplate, '{search_term_string}')) {
            $profile['search_url_template'] = $searchTemplate;
        }

        $logo = trim((string)$this->configReader->get(
            'mroparts/seo/organization_logo',
            self::MODULE,
            ConfigReader::area_FRONTEND,
            '',
            null
        ));
        if ($logo !== '') {
            $profile['organization'] = ['logo' => $logo];
        }

        if ($profile !== [] && class_exists(SeoPageProfileBag::class)) {
            SeoPageProfileBag::publish($profile);
        }
    }
}
