<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_Framework\Query;

use Weline\DeveloperWorkspace\Service\TemplateInspectorSession;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;

/**
 * weline 面板「开发者」标签：开启 / 关闭模板来源标记（继承公共穿章鉴权基类）。
 */
final class TemplateInspectorQueryProvider extends AbstractPanelQueryProvider
{
    public function __construct(private readonly TemplateInspectorSession $session)
    {
    }

    public function getProviderName(): string
    {
        return 'template_inspector';
    }

    protected function getProviderTitle(): string
    {
        return (string)__('模板来源标记');
    }

    protected function getProviderModule(): string
    {
        return 'Weline_DeveloperWorkspace';
    }

    protected function panelOperations(): array
    {
        return [
            'start' => ['description' => (string)__('开启模板来源标记'), 'mode' => 'write', 'params' => []],
            'stop' => ['description' => (string)__('关闭模板来源标记'), 'mode' => 'write', 'params' => []],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        $operation === 'start' ? $this->session->start() : $this->session->stop();

        return ['success' => true, 'message' => ''];
    }
}
