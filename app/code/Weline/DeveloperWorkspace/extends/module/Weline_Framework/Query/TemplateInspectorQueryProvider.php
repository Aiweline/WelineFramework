<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query;

use Weline\DeveloperWorkspace\Service\TemplateInspectorSession;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\DeveloperAccessPolicy;
use Weline\Framework\Service\Query\Provider\QueryProviderInterface;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

/**
 * weline 面板「开发者」标签：开启 / 关闭模板来源标记。
 *
 * 店面没有后台登录态，因此授权使用框架的面板访问契约，而不是后台 ACL。
 */
final class TemplateInspectorQueryProvider implements QueryProviderInterface
{
    public function __construct(
        private readonly DeveloperAccessPolicy $panelAccess,
        private readonly TemplateInspectorSession $session,
    ) {
    }

    public function getProviderName(): string
    {
        return 'template_inspector';
    }

    public function execute(string $operation, array $params = []): mixed
    {
        if (!\in_array($operation, ['start', 'stop'], true)) {
            throw new \InvalidArgumentException('Unsupported template inspector operation: ' . $operation);
        }
        // Provider 常驻 Worker，请求对象必须在执行时获取。
        if (!$this->panelAccess->canAccessApi(ObjectManager::getInstance(Request::class))) {
            return [
                'success' => false,
                'message' => InlinePhraseMarker::plain('weline 面板未授权，无法切换模板来源标记'),
            ];
        }
        $operation === 'start' ? $this->session->start() : $this->session->stop();

        return ['success' => true, 'message' => ''];
    }

    public function getDescriptor(): array
    {
        $operation = static fn(string $name, string $description): array => [
            'name' => $name,
            'description' => $description,
            'frontend' => true,
            'external' => false,
            'auth' => 'any',
            'mode' => 'write',
            'graph' => false,
            'cost' => 2,
            'params' => [],
            'returns' => ['type' => 'map'],
        ];

        return [
            'provider' => 'template_inspector',
            'name' => (string)__('模板来源标记'),
            'description' => (string)__('在 weline 面板授权范围内查看页面引用了哪些模板。'),
            'module' => 'Weline_DeveloperWorkspace',
            'operations' => [
                $operation('start', (string)__('开启模板来源标记')),
                $operation('stop', (string)__('关闭模板来源标记')),
            ],
        ];
    }
}
