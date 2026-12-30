<?php

declare(strict_types=1);

namespace Weline\MroParts\Extends\Module\Weline_Product\ProductProvider;

use Weline\Product\Api\Data\ProductTypeDefinition;
use Weline\Product\Api\Data\ProductValidationContext;
use Weline\Product\Api\Data\ProductValidationResult;
use Weline\Product\Service\Provider\AbstractBuiltInProductProvider;

/**
 * MRO 设备专用零件/密封件产品类型（product_type = mro_part）。
 *
 * 继承框架 AbstractBuiltInProductProvider，复用内置商品数据模型、Offer 与发布生命周期，
 * 仅声明自身能力开关并补充 OEM 件号发布门禁。
 */
final class MroPartProductProvider extends AbstractBuiltInProductProvider
{
    public const TYPE = 'mro_part';
    public const PROVIDER_CODE = 'mro_part';

    public function __construct()
    {
        parent::__construct(true);
    }

    public static function validateOemNumber(mixed $oem): ?string
    {
        $text = trim((string)($oem ?? ''));
        if ($text === '') {
            return 'oem_number_required';
        }
        if (mb_strlen($text) > 64 || preg_match('/[\r\n\t]/', $text) === 1) {
            return 'oem_number_invalid';
        }

        return null;
    }

    public function getCode(): string
    {
        return self::PROVIDER_CODE;
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function getLabel(): string
    {
        return (string)__('MRO 设备专用零件与密封件');
    }

    public function getSortOrder(): int
    {
        return 60;
    }

    public function getDefinition(): ProductTypeDefinition
    {
        return new ProductTypeDefinition(
            code: self::TYPE,
            label: 'MRO Equipment Part & Seal',
            minimumOffers: 1,
            maximumOffers: 100,
            formSchema: [
                'fields' => [
                    ['code' => 'oem_number', 'type' => 'text', 'required' => true],
                    ['code' => 'mro_page_type', 'type' => 'select', 'options' => ['direct', 'quote', 'custom']],
                ],
            ],
            requiredProductAttributes: ['name', 'oem_number'],
            requiredOfferAttributes: [],
            supportsVariants: false,
            supportsPricing: false,
            tracksInventory: false,
            requiresShipping: true,
            supportsDigitalDelivery: false,
            supportsComposition: false,
            mainImageRequired: false,
        );
    }

    protected function validateProviderSpecific(ProductValidationContext $context): ProductValidationResult
    {
        $oem = $context->attribute('oem_number', 0);
        if ($oem === null || $oem === '') {
            $oem = $context->product['oem_number'] ?? null;
        }
        $error = self::validateOemNumber($oem);
        if ($error !== null) {
            return new ProductValidationResult(errors: [[
                'code' => $error,
                'message' => (string)__('MRO 零件发布前必须填写明确的 OEM 件号（oem_number 属性）'),
                'path' => 'attributes.oem_number',
            ]]);
        }

        $pageType = trim((string)($context->attribute('mro_page_type', 0) ?? 'quote'));
        if (!in_array($pageType, ['direct', 'quote', 'custom'], true)) {
            return new ProductValidationResult(errors: [[
                'code' => 'mro_page_type_invalid',
                'message' => (string)__('mro_page_type 必须是 direct / quote / custom'),
                'path' => 'attributes.mro_page_type',
            ]]);
        }

        return new ProductValidationResult();
    }
}
