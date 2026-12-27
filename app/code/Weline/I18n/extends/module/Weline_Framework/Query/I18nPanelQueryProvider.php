<?php

declare(strict_types=1);

namespace Weline\I18n\Extends\Module\Weline_Framework\Query;

use Weline\Framework\Http\Request;
use Weline\Framework\Http\RequestUri;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;
use Weline\I18n\Service\InlineEdit\InlineEditLaunchService;
use Weline\I18n\Service\InlineEdit\InlineEditSession;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

/**
 * weline 面板「国际化」标签的操作入口。
 *
 * 店面没有后台登录态，鉴权由 AbstractPanelQueryProvider 统一校验穿章。
 */
final class I18nPanelQueryProvider extends AbstractPanelQueryProvider
{
    public function getProviderName(): string
    {
        return 'i18n_panel';
    }

    protected function getProviderModule(): string
    {
        return 'Weline_I18n';
    }

    protected function getProviderTitle(): string
    {
        return InlinePhraseMarker::plain('weline 面板国际化');
    }

    protected function getProviderDescription(): string
    {
        return InlinePhraseMarker::plain('在 weline 面板授权范围内开启或关闭店面在线翻译。');
    }

    protected function panelOperations(): array
    {
        return [
            'start' => [
                'description' => InlinePhraseMarker::plain('开启在线翻译并签发跳转地址'),
                'mode' => 'write',
                'params' => [
                    ['name' => 'page_path', 'type' => 'string', 'required' => false],
                    ['name' => 'area', 'type' => 'string', 'required' => false],
                ],
            ],
            'stop' => [
                'description' => InlinePhraseMarker::plain('关闭在线翻译并清除点译 Cookie'),
                'mode' => 'write',
                'params' => [],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        if ($operation === 'stop') {
            /** @var InlineEditSession $session */
            $session = ObjectManager::getInstance(InlineEditSession::class);
            $session->stop();

            return [
                'success' => true,
                'message' => InlinePhraseMarker::plain('已退出店面点译'),
            ];
        }

        $pagePath = \trim((string)($params['page_path'] ?? ''));
        if ($pagePath === '') {
            $pagePath = $this->resolveCurrentPagePath();
        }

        /** @var InlineEditLaunchService $launcher */
        $launcher = ObjectManager::getInstance(InlineEditLaunchService::class);

        return $launcher->launchFromPage($pagePath);
    }

    private function resolveCurrentPagePath(): string
    {
        try {
            $uri = (string)RequestUri::current();
            if ($uri !== '') {
                return $uri;
            }
            $request = ObjectManager::getInstance(Request::class);
            $requestUri = (string)$request->getServer('REQUEST_URI', '');
            if ($requestUri !== '') {
                return $requestUri;
            }
        } catch (\Throwable) {
            // 回退到站点根路径
        }

        return '/';
    }
}
