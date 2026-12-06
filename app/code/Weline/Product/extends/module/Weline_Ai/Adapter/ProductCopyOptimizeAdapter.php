<?php

declare(strict_types=1);

namespace Weline\Product\Extends\Module\Weline_Ai\Adapter;

use Weline\Ai\Api\AdapterModelBindingInterface;
use Weline\Ai\Api\AiModel;
use Weline\Ai\Api\ScenarioAdapterInterface;

/**
 * 商品文案 AI 优化场景（product_copy_optimize）。
 *
 * BUG-177（2026-11-29）：ProductAiModelResolver 引用的场景码此前从未登记适配器
 * ——inspectScenarioReadiness 恒 ADAPTER_UNAVAILABLE 显式模型路径可用但自动解析路径
 * 全灭，且 generate() 第三参无 null 回退必抛「场景适配器不存在」。本适配器为薄登记：
 * prompt 契约与 JSON 提取/净化由 ProductAiPromptBuilder 自包含承担（单一事实源），
 * 适配器仅提供场景注册、模态声明与模型绑定锚点。
 */
class ProductCopyOptimizeAdapter implements ScenarioAdapterInterface, AdapterModelBindingInterface
{
    public function getDefaultModelBindings(): array
    {
        // 运行时绑定：商品文案属站点业务场景，默认模型由后台 AI 场景管理按环境绑定。
        return [];
    }

    public function getCode(): string
    {
        return 'product_copy_optimize';
    }

    public function getName(): string
    {
        return (string)__('商品文案 AI 优化');
    }

    public function getDescription(): string
    {
        return (string)__('商品 AI 优化任务的文案改写场景：基于商品快照事实重写标题/摘要/详情/SEO 元信息，输出白名单 JSON。');
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getSupportedModelTypes(): array
    {
        return [AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT];
    }

    public function adaptPrompt(string $prompt, array $params = []): string
    {
        // 输出契约已在 ProductAiPromptBuilder::copyPrompt 内联（单一事实源）——不重复注入。
        return $prompt;
    }

    public function processResponse(string $response, array $params = []): string
    {
        // JSON 提取/字段白名单/长度钳制由 ProductAiPromptBuilder::parseCopyResponse 承担。
        return $response;
    }

    public function validateParams(array $params = []): array
    {
        return [];
    }

    public function getParamTemplate(): array
    {
        return [
            'description' => 'Product copy optimize parameters',
            'fields' => [
                'scope' => ['type' => 'select', 'options' => ['', 'missing', 'empty', 'weak', 'seo']],
                'timeout_seconds' => ['type' => 'integer'],
            ],
        ];
    }

    public function getExamples(): array
    {
        return [
            [
                'title' => (string)__('商品文案重写'),
                'description' => (string)__('基于商品快照事实重写文案并输出白名单 JSON。'),
                'input' => (string)__('优化该商品的标题与详情'),
                'expected_output' => (string)__('单个 JSON 对象，键为 name/short_description/description/meta_*'),
            ],
        ];
    }

    public function supportsModel(string $modelCode): bool
    {
        return $modelCode !== '';
    }
}
