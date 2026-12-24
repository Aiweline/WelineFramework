<?php

declare(strict_types=1);

namespace Weline\I18n\Extends\Module\Weline_Framework\Query;

use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\DeveloperAccessPolicy;
use Weline\Framework\Service\Query\Provider\QueryProviderInterface;
use Weline\I18n\Service\InlineEdit\InlineEditLaunchService;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

/**
 * weline 面板「国际化」标签的操作入口。
 *
 * 店面没有后台登录态，因此授权使用框架的面板访问契约，而不是后台 ACL。
 */
final class I18nPanelQueryProvider implements QueryProviderInterface
{
    public function __construct(
        private readonly DeveloperAccessPolicy $panelAccess,
        private readonly InlineEditLaunchService $launcher,
    ) {
    }

    public function getProviderName(): string
    {
        return 'i18n_panel';
    }

    public function execute(string $operation, array $params = []): mixed
    {
        if ($operation !== 'startInlineEdit') {
            throw new \InvalidArgumentException('Unsupported i18n panel operation: ' . $operation);
        }

        // Provider 常驻 Worker，请求对象必须在执行时获取。
        if (!$this->panelAccess->canAccessApi(ObjectManager::getInstance(Request::class))) {
            return [
                'success' => false,
                'message' => InlinePhraseMarker::plain('weline 面板未授权，无法开启在线翻译'),
            ];
        }

        return $this->launcher->launchFromPage((string)($params['page_path'] ?? ''));
    }

    public function getDescriptor(): array
    {
        return [
            'provider' => 'i18n_panel',
            'name' => __('weline 面板国际化'),
            'description' => __('在 weline 面板授权范围内开启店面在线翻译。'),
            'module' => 'Weline_I18n',
            'operations' => [
                [
                    'name' => 'startInlineEdit',
                    'description' => __('为当前页面签发在线翻译跳转地址。'),
                    'frontend' => true,
                    'external' => false,
                    'auth' => 'any',
                    'mode' => 'write',
                    'graph' => false,
                    'cost' => 2,
                    'params' => [
                        ['name' => 'page_path', 'type' => 'string', 'required' => true, 'max_length' => 2048],
                    ],
                    'returns' => ['type' => 'map'],
                ],
            ],
        ];
    }
}
