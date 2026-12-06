<?php

declare(strict_types=1);

namespace Weline\Product\Extends\Module\Weline_Ai\Adapter;

use Weline\Ai\Api\AdapterModelBindingInterface;
use Weline\Ai\Api\AiModel;
use Weline\Ai\Api\ScenarioAdapterInterface;

/**
 * 商品主图 AI 优化场景（product_image_optimize）。
 *
 * BUG-177（2026-11-29）：与 product_copy_optimize 同病灶——场景码从未登记适配器。
 * 本适配器为薄登记：构图/约束契约已在 ProductAiPromptBuilder::imagePrompt 内联
 * （单一事实源），此处仅注册场景、声明文生图模态与提供模型绑定锚点。
 */
class ProductImageOptimizeAdapter implements ScenarioAdapterInterface, AdapterModelBindingInterface
{
    public function getDefaultModelBindings(): array
    {
        return [];
    }

    public function getCode(): string
    {
        return 'product_image_optimize';
    }

    public function getName(): string
    {
        return (string)__('商品主图 AI 优化');
    }

    public function getDescription(): string
    {
        return (string)__('商品 AI 优化任务的主图生成场景：白底影棚级单品图，保持商品既有纹样与细节，禁文字水印。');
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getSupportedModelTypes(): array
    {
        return [AiModel::PRIMARY_MODALITY_TEXT_TO_IMAGE];
    }

    public function adaptPrompt(string $prompt, array $params = []): string
    {
        return $prompt;
    }

    public function processResponse(string $response, array $params = []): string
    {
        return $response;
    }

    public function validateParams(array $params = []): array
    {
        $errors = [];
        $candidates = (int)($params['candidate'] ?? 1);
        if ($candidates < 1) {
            $errors[] = (string)__('候选序号必须大于等于 1');
        }

        return $errors;
    }

    public function getParamTemplate(): array
    {
        return [
            'description' => 'Product image optimize parameters',
            'fields' => [
                'size' => ['type' => 'string'],
                'n' => ['type' => 'integer'],
                'job_id' => ['type' => 'string'],
                'candidate' => ['type' => 'integer'],
            ],
        ];
    }

    public function getExamples(): array
    {
        return [
            [
                'title' => (string)__('商品主图生成'),
                'description' => (string)__('生成白底影棚级单品主图候选。'),
                'input' => (string)__('为该商品生成主图'),
                'expected_output' => (string)__('1024x1280 单张产品图'),
            ],
        ];
    }

    public function supportsModel(string $modelCode): bool
    {
        return $modelCode !== '';
    }
}
