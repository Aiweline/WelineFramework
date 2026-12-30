<?php

declare(strict_types=1);

namespace Weline\MroParts\Observer;

use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Http\Request;
use Weline\MroParts\Controller\Router;
use Weline\MroParts\Service\MroRouteMap;
use Weline\MroParts\Service\MroUrl;

/**
 * 在 CMS 页面认领前声明 MRO 命名空间，避免被 CMS/商城软页面截胡；
 * 同时把旧商城 /product/{key} 命中本站 mro_part 的请求 301 到 /parts/{OEM}。
 */
final class ClaimMroNamespaceUriBefore implements ObserverInterface
{
    public function __construct(
        private readonly Request $request,
    ) {
    }

    public function execute(Event &$event): void
    {
        if ($this->request->isBackend() || $this->request->isApiBackend() || $this->request->isApiFrontend()) {
            return;
        }

        /** @var DataObject|null $data */
        $data = $event->getData('data');
        if (!$data instanceof DataObject) {
            return;
        }

        $origin = MroRouteMap::rawPublicPathFromServer();
        if ($origin === '') {
            return;
        }

        if (preg_match('#^/product/([^/?#]+)/?$#i', $origin, $m) === 1) {
            $target = MroRouteMap::resolveLegacyProductRedirect(rawurldecode($m[1]));
            if ($target !== null) {
                throw new \Weline\Framework\Http\RedirectException($target, 301);
            }

            return;
        }

        if (!MroUrl::isMroPublicPath($origin)) {
            return;
        }

        $trimmed = trim(MroUrl::stripLocaleAndCurrencyPrefix($origin), '/');
        $data->setData('path', strtolower($trimmed));
        $this->request->setData('cms_uri_skip', [
            'owner' => 'Weline_MroParts',
            'reason' => 'mro_namespace',
        ]);
        $this->request->setData('mro_namespace_owner', 'Weline_MroParts');

        Router::publishEntityFromPublicPath($origin);
    }
}
