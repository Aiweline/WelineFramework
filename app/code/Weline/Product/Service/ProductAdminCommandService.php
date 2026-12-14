<?php

declare(strict_types=1);

namespace Weline\Product\Service;

use Throwable;
use Weline\FileManager\Api\FileAssetManagerInterface;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\Service\DatabaseTransactionRunnerInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Inventory\Api\InventoryCatalogCopyCapability;
use Weline\Inventory\Api\InventoryCatalogCopyCapabilityInterface;
use Weline\Product\Api\Data\ProductAdminCommand;
use Weline\Product\Api\Data\ProductAdminResult;
use Weline\Product\Api\Data\ProductValidationContext;
use Weline\Product\Api\Data\ProductValidationResult;
use Weline\Product\Api\ProductAdminCommandInterface;
use Weline\Product\Api\ProductProviderV2Interface;
use Weline\Product\Api\ProductSearchProjectionMutationCoordinatorInterface;
use Weline\Product\Model\Shard\Offer;
use Weline\Product\Model\Shard\Product;
use Weline\Product\Repository\AttributeValueRepository;
use Weline\Product\Repository\CategoryLinkRepository;
use Weline\Product\Repository\CategoryRepository;
use Weline\Product\Repository\MediaRepository;
use Weline\Product\Repository\OfferRepository;
use Weline\Product\Repository\PriceRepository;
use Weline\Product\Repository\ProductRepository;
use Weline\Product\Repository\StoreOfferRepository;
use Weline\Product\Repository\StoreProductRepository;
use Weline\Websites\Api\Catalog\StoreCatalogInterface;

/**
 * Transactional Product-owned admin write boundary.
 *
 * HTTP Controllers and Resources only map requests to this service. Global
 * identity and Website projection versions stay separate and are both checked.
 */
final class ProductAdminCommandService implements ProductAdminCommandInterface
{
    private ?InventoryCatalogCopyCapabilityInterface $resolvedInventory = null;
    private bool $inventoryResolved = false;

    public function __construct(
        private readonly ConnectionFactory $connectionFactory,
        private readonly DatabaseTransactionRunnerInterface $transactions,
        private readonly ProductIdentityV2Service $identities,
        private readonly ProductGovernanceService $governance,
        private readonly ProductProviderRegistry $providers,
        private readonly ProductPublishValidator $publishValidator,
        private readonly ProductVariantMatrixService $variantMatrix,
        private readonly ProductAttributeMetadataCatalog $attributeMetadata,
        private readonly ProductAdminReadService $reader,
        private readonly ProductRepository $products,
        private readonly OfferRepository $offers,
        private readonly AttributeValueRepository $attributes,
        private readonly PriceRepository $prices,
        private readonly CategoryRepository $categories,
        private readonly CategoryLinkRepository $categoryLinks,
        private readonly MediaRepository $media,
        private readonly StorefrontCatalogCacheCoordinator $catalogCache,
        private readonly FileAssetManagerInterface $fileAssets,
        private readonly StoreProductRepository $storeProducts,
        private readonly StoreOfferRepository $storeOffers,
        private readonly StoreCatalogInterface $storeCatalog,
        private readonly ProductBrandAdminService $brandAdmin,
        private readonly ProductSupplierAdminService $supplierAdmin,
        private readonly ProductVideoUrlNormalizer $videoUrls,
        ?InventoryCatalogCopyCapabilityInterface $inventory = null,
    ) {
        $this->resolvedInventory = $inventory;
        $this->inventoryResolved = $inventory !== null;
    }

    public function execute(ProductAdminCommand $command): ProductAdminResult
    {
        try {
            return match ($command->action) {
                ProductAdminCommand::ACTION_CREATE => $this->create($command),
                ProductAdminCommand::ACTION_SAVE => $this->save($command),
                ProductAdminCommand::ACTION_VALIDATE => $this->validate($command),
                ProductAdminCommand::ACTION_PUBLISH => $this->publish($command),
                ProductAdminCommand::ACTION_DISABLE => $this->transition($command, 'disabled'),
                ProductAdminCommand::ACTION_ARCHIVE => $this->transition($command, 'archived'),
                ProductAdminCommand::ACTION_RESTORE => $this->transition($command, 'draft'),
                ProductAdminCommand::ACTION_CHANGE_TYPE => $this->changeType($command),
                ProductAdminCommand::ACTION_SHARE => $this->share($command),
                ProductAdminCommand::ACTION_TRANSFER_INITIATE => $this->initiateTransfer($command),
                ProductAdminCommand::ACTION_TRANSFER_CONFIRM => $this->confirmTransfer($command),
                ProductAdminCommand::ACTION_RENAME_SKU => $this->renameSku($command),
                default => throw new \InvalidArgumentException('product_admin_action_invalid'),
            };
        } catch (ProductV2ConflictException $exception) {
            return ProductAdminResult::fail(
                $exception->errorCode,
                $exception->getMessage(),
                $exception->details,
            );
        } catch (CatalogConflictException $exception) {
            return ProductAdminResult::fail(
                $exception->errorCode(),
                $exception->getMessage(),
                $exception->context(),
            );
        } catch (\InvalidArgumentException $exception) {
            $code = trim($exception->getMessage());
            if (!preg_match('/^[a-z][a-z0-9_.-]{2,127}$/', $code)) {
                $code = 'product_admin_invalid_argument';
            }
            return ProductAdminResult::fail($code, $exception->getMessage());
        } catch (Throwable $exception) {
            return ProductAdminResult::fail(
                'product_admin_internal_error',
                (string)__('商品操作失败，请稍后重试'),
                [
                    'exception' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ],
            );
        }
    }

    private function create(ProductAdminCommand $command): ProductAdminResult
    {
        $payload = $command->payload;
        $name = trim((string)($payload['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('product_name_required');
        }
        $productType = strtolower(trim((string)($payload['product_type'] ?? 'simple')));
        $provider = $this->providers->getByType($productType, true)
            ?? throw new \InvalidArgumentException('product_provider_unavailable');
        $providerV2 = $provider instanceof ProductProviderV2Interface
            ? $provider
            : new ProductProviderV1Adapter($provider);
        $definition = $providerV2->getDefinition();
        $selectedStoreIds = $this->selectedStoreIds($command->websiteId, $payload);
        $prebuiltOfferSpecs = null;
        if ($productType !== 'configurable') {
            $prebuiltOfferSpecs = $this->offerSpecs($productType, $payload);
            $offerCount = count($prebuiltOfferSpecs);
            if ($offerCount < $definition->minimumOffers
                || ($definition->maximumOffers !== null && $offerCount > $definition->maximumOffers)
            ) {
                throw new \InvalidArgumentException('product_offer_cardinality_invalid');
            }
        } else {
            $axes = $payload['axes'] ?? [];
            if (!is_array($axes) || $axes === []) {
                throw new \InvalidArgumentException('variant_axes_invalid');
            }
        }

        /** @var array{identity:array<string,mixed>,offer_identities:list<array<string,mixed>>,product_id:int} $result */
        $result = $this->transactions->run(
            $this->connectionFactory,
            function () use (
                $command,
                $payload,
                $name,
                $productType,
                $provider,
                $definition,
                $prebuiltOfferSpecs,
                $selectedStoreIds,
            ): array {
                $identity = $this->identities->createProduct(
                    $command->websiteId,
                    $provider->getCode(),
                    $productType,
                    $command->requestHash,
                );
                $existing = $this->products->findByGlobalUuid(
                    $command->websiteId,
                    $identity->globalProductUuid,
                );
                if ($existing !== null) {
                    return [
                        'identity' => $identity->toArray(),
                        'offer_identities' => array_map(
                            static fn($offerIdentity): array => $offerIdentity->toArray(),
                            $this->identities->listOffers($identity->globalProductUuid, false),
                        ),
                        'product_id' => (int)$existing->getId(),
                    ];
                }

                $draftSku = trim((string)($payload['sku'] ?? $payload['sku_prefix'] ?? ''));
                if ($draftSku === '') {
                    $draftSku = 'draft-' . substr($identity->globalProductUuid, 0, 12);
                }

                $product = $this->products->create($command->websiteId, [
                    Product::schema_fields_SKU => $draftSku,
                    Product::schema_fields_GLOBAL_PRODUCT_UUID => $identity->globalProductUuid,
                    'product_code' => $identity->productCode,
                    'owner_website_id' => $identity->ownerWebsiteId,
                    'provider_code' => $identity->providerCode,
                    'product_type' => $identity->productType,
                    'identity_version' => $identity->version,
                    'source_website_id' => null,
                    'source_version' => 0,
                ]);
                $productId = (int)$product->getId();

                $canonicalAxes = null;
                if ($productType === 'configurable') {
                    $axes = $payload['axes'] ?? [];
                    if (!is_array($axes)) {
                        throw new \InvalidArgumentException('variant_axes_invalid');
                    }
                    $canonicalAxes = $this->attributeMetadata->ensureAndCanonicalizeVariantAxes(
                        $productId,
                        $axes,
                    );
                    $offerSpecs = $this->offerSpecs(
                        $productType,
                        array_merge($payload, ['axes' => $canonicalAxes]),
                        $productId,
                    );
                } else {
                    $offerSpecs = $prebuiltOfferSpecs ?? [];
                }

                $offerCount = count($offerSpecs);
                if ($offerCount < $definition->minimumOffers
                    || ($definition->maximumOffers !== null && $offerCount > $definition->maximumOffers)
                ) {
                    throw new \InvalidArgumentException('product_offer_cardinality_invalid');
                }

                $offerIdentities = [];
                foreach ($offerSpecs as $index => $spec) {
                    $offerIdentities[] = $this->identities->createOffer(
                        $identity->globalProductUuid,
                        (string)$spec['sku'],
                        $this->subRequestHash($command->requestHash, 'offer:' . $index),
                    );
                }

                $primarySku = $offerIdentities[0]->sku;
                if ($primarySku !== '' && $primarySku !== $draftSku) {
                    $product->setData(Product::schema_fields_SKU, $primarySku)->save();
                }

                $localOffers = [];
                $shippingProfileCode = $this->normalizeShippingProfileCode($payload);
                $shippingHazardClass = $this->normalizeShippingHazardClass($payload);
                $isFreeShipping = $this->normalizeIsFreeShipping($payload);
                $freeShippingMinAmount = $this->normalizeFreeShippingMinAmount($payload);
                foreach ($offerSpecs as $index => $spec) {
                    $offerIdentity = $offerIdentities[$index];
                    $offerData = [
                        Offer::schema_fields_PRODUCT_ID => $productId,
                        Offer::schema_fields_GLOBAL_OFFER_UUID => $offerIdentity->globalOfferUuid,
                        'sku' => $offerIdentity->sku,
                        'identity_version' => $offerIdentity->version,
                        'combination_key' => (string)($spec['combination_key'] ?? ''),
                        'is_default' => $index === 0 ? 1 : 0,
                        'requires_shipping' => $definition->requiresShipping ? 1 : 0,
                    ];
                    if ($shippingProfileCode !== null) {
                        $offerData[Offer::schema_fields_SHIPPING_PROFILE_CODE] = $shippingProfileCode;
                    }
                    if ($shippingHazardClass !== null) {
                        $offerData[Offer::schema_fields_SHIPPING_HAZARD_CLASS] = $shippingHazardClass;
                    }
                    if ($isFreeShipping !== null) {
                        $offerData[Offer::schema_fields_IS_FREE_SHIPPING] = $isFreeShipping;
                    }
                    if ($freeShippingMinAmount !== null) {
                        $offerData[Offer::schema_fields_FREE_SHIPPING_MIN_AMOUNT] = $freeShippingMinAmount;
                    }
                    $configuration = is_array($spec['configuration'] ?? null)
                        ? $spec['configuration']
                        : [];
                    if ($productType !== 'configurable' && $configuration !== []) {
                        $offerData['type_config_json'] = $this->json($configuration);
                    }
                    $localOffer = $this->offers->create($command->websiteId, $offerData);
                    $localOffers[] = $localOffer;
                    if ($productType === 'configurable') {
                        $this->writeOfferAxisValues(
                            $command->websiteId,
                            (int)$localOffer->getId(),
                            is_array($spec['combination'] ?? null) ? $spec['combination'] : [],
                            $productId,
                        );
                    }
                }

                $this->attributes->writeTyped(
                    $command->websiteId,
                    0,
                    'product',
                    $productId,
                    'name',
                    (string)($payload['locale'] ?? ''),
                    'string',
                    $name,
                    true,
                );
                $attributeSetCode = strtolower(trim((string)($payload['attribute_set'] ?? '')));
                if ($attributeSetCode !== '') {
                    $this->attributes->writeTyped(
                        $command->websiteId,
                        0,
                        'product',
                        $productId,
                        'attribute_set',
                        '',
                        'string',
                        $attributeSetCode,
                        false,
                    );
                    $attributeSetLabel = trim((string)($payload['attribute_set_label'] ?? ''));
                    if ($attributeSetLabel !== '') {
                        $this->attributes->writeTyped(
                            $command->websiteId,
                            0,
                            'product',
                            $productId,
                            'attribute_set_label',
                            '',
                            'string',
                            $attributeSetLabel,
                            false,
                        );
                    }
                }

                $typeConfiguration = $payload['type_configuration'] ?? [];
                if (!is_array($typeConfiguration)) {
                    throw new \InvalidArgumentException('product_type_configuration_invalid');
                }
                if ($productType === 'configurable') {
                    $this->writeProductAxisValues(
                        $command->websiteId,
                        $productId,
                        $canonicalAxes ?? [],
                    );
                } elseif ($typeConfiguration !== []) {
                    $this->attributes->writeTyped(
                        $command->websiteId,
                        0,
                        'product',
                        $productId,
                        'type_configuration',
                        '',
                        'json',
                        $typeConfiguration,
                    );
                }

                $this->writeCreateBasicsContent(
                    $command->websiteId,
                    $productId,
                    $this->payloadWithResolvedBrand($command->websiteId, $payload),
                );
                $this->supplierAdmin->upsertPrimaryFromPayload(
                    $command->websiteId,
                    $productId,
                    $payload,
                );

                if (!empty($payload['attributes']) && is_array($payload['attributes'])) {
                    $this->writeAttributes($command->websiteId, $productId, [
                        'attributes' => $payload['attributes'],
                    ]);
                }
                if (array_key_exists('translations', $payload)) {
                    $this->writeTranslations($command->websiteId, $productId, $payload['translations']);
                }

                foreach ($selectedStoreIds as $storeId) {
                    $this->storeProducts->select($command->websiteId, $storeId, $productId, true);
                    foreach ($localOffers as $localOffer) {
                        $this->storeOffers->select(
                            $command->websiteId,
                            $storeId,
                            (int)$localOffer->getId(),
                            true,
                        );
                    }
                }
                $this->writeCreatePrices($command->websiteId, $localOffers, $payload);
                $this->writeTaxonomyAndMedia($command->websiteId, $productId, $payload);

                $offerIdentityArrays = array_map(
                    static fn($offerIdentity): array => $offerIdentity->toArray(),
                    $offerIdentities,
                );
                $inventoryPayload = $this->payloadWithCreateInventory(
                    $payload,
                    $offerIdentityArrays,
                    $selectedStoreIds,
                );
                $inventoryRows = $this->inventoryRows(
                    $command->websiteId,
                    $productType,
                    $productId,
                    $inventoryPayload,
                );
                if ($inventoryRows !== []) {
                    $inventory = $this->inventory();
                    if ($inventory === null) {
                        throw new \InvalidArgumentException('product_inventory_capability_unavailable');
                    }
                    $this->writeInventoryRows($command, $inventoryRows, $inventory);
                }

                return [
                    'identity' => $identity->toArray(),
                    'offer_identities' => $offerIdentityArrays,
                    'product_id' => $productId,
                ];
            },
        );

        return ProductAdminResult::ok($result, (string)__('商品草稿已创建'));
    }

    private function save(ProductAdminCommand $command): ProductAdminResult
    {
        $identity = $this->identity($command);
        $product = $this->localProduct($command, $identity->globalProductUuid);
        if ((string)$product->getData(Product::schema_fields_STATUS) === Product::STATUS_ARCHIVED) {
            throw new ProductV2ConflictException(
                'product_archived_readonly',
                (string)__('已归档商品只能查看，不能继续编辑'),
            );
        }
        $productId = (int)$product->getId();
        $localVersion = $this->localVersion($command);
        $isOwner = $identity->ownerWebsiteId === $command->websiteId;
        $payload = $command->payload;
        foreach (['sku', 'offers', 'axes', 'offer_matrix', 'product_type', 'provider_code'] as $structuralField) {
            if (!$isOwner && array_key_exists($structuralField, $payload)) {
                throw new ProductV2ConflictException(
                    'product_structure_owner_required',
                    (string)__('复制站不能修改 SKU、类型或规格结构'),
                    ['field' => $structuralField, 'owner_website_id' => $identity->ownerWebsiteId],
                );
            }
        }

        $matrixPayload = null;
        if (array_key_exists('offer_matrix', $payload)) {
            if (!is_array($payload['offer_matrix'])) {
                throw new \InvalidArgumentException('product_offer_matrix_invalid');
            }
            if ($identity->productType !== 'configurable') {
                throw new \InvalidArgumentException('product_offer_matrix_type_unsupported');
            }
            $matrixPayload = $payload['offer_matrix'];
            if (!is_array($matrixPayload['axes'] ?? null)) {
                throw new \InvalidArgumentException('variant_axes_invalid');
            }
            if (trim((string)($matrixPayload['sku_prefix'] ?? '')) === '') {
                throw new \InvalidArgumentException('variant_sku_prefix_invalid');
            }
            $matrixPayload = $this->canonicalizeOfferMatrix($matrixPayload, $productId);
        }

        $matrixStoreIds = [];
        if ($matrixPayload !== null) {
            if (array_key_exists('store_ids', $payload)) {
                $matrixStoreIds = $this->selectedStoreIds($command->websiteId, $payload);
            } else {
                foreach ($this->activeStoreIds($command->websiteId) as $storeId) {
                    if ($this->storeProducts->isSelected($command->websiteId, $storeId, $productId)) {
                        $matrixStoreIds[] = $storeId;
                    }
                }
            }
        }

        if (array_key_exists('inventory', $payload) && !is_array($payload['inventory'])) {
            throw new \InvalidArgumentException('product_inventory_rows_invalid');
        }
        $inventoryRequested = is_array($payload['inventory'] ?? null) && $payload['inventory'] !== [];
        $inventoryRows = $matrixPayload === null
            ? $this->inventoryRows(
                $command->websiteId,
                $identity->productType,
                $productId,
                $payload,
            )
            : [];
        $inventory = ($inventoryRequested || $inventoryRows !== []) ? $this->inventory() : null;
        if (($inventoryRequested || $inventoryRows !== []) && $inventory === null) {
            throw new \InvalidArgumentException('product_inventory_capability_unavailable');
        }

        /** @var array{product:Product,offer_matrix:?array<string,mixed>,inventory_updated:int} $result */
        $execute = function () use (
            $command,
            $identity,
            $product,
            $productId,
            $localVersion,
            $payload,
            $matrixPayload,
            $matrixStoreIds,
            $inventoryRows,
            $inventory,
        ): array {
            return $this->transactions->run(
                $this->connectionFactory,
                function () use (
                    $command,
                    $identity,
                    $product,
                    $productId,
                    $localVersion,
                    $payload,
                    $matrixPayload,
                    $matrixStoreIds,
                    $inventoryRows,
                    $inventory,
                ): array {
                    $this->writeAttributes($command->websiteId, $productId, $payload);
                    if (array_key_exists('translations', $payload)) {
                        $this->writeTranslations($command->websiteId, $productId, $payload['translations']);
                    }
                    if ($matrixPayload !== null) {
                        $this->writeProductAxisValues(
                            $command->websiteId,
                            $productId,
                            (array)$matrixPayload['axes'],
                        );
                    }
                    $matrixResult = $matrixPayload === null
                        ? null
                        : $this->reconcileOfferMatrix(
                            $command,
                            $identity->globalProductUuid,
                            $productId,
                            $matrixPayload,
                            $matrixStoreIds,
                        );
                    $resolvedInventoryRows = $matrixPayload === null
                        ? $inventoryRows
                        : $this->inventoryRows(
                            $command->websiteId,
                            $identity->productType,
                            $productId,
                            $payload,
                        );
                    $this->writePrices($command->websiteId, $productId, $payload);
                    $this->writeOfferShippingProfiles($command->websiteId, $productId, $payload);
                    $this->writeOfferShippingHazards($command->websiteId, $productId, $payload);
                    $this->writeOfferIsFreeShipping($command->websiteId, $productId, $payload);
                    $this->writeOfferFreeShippingMinAmount($command->websiteId, $productId, $payload);
                    $this->writeOfferTaxClassCode($command->websiteId, $productId, $payload);
                    $this->writeTaxonomyAndMedia($command->websiteId, $productId, $payload);
                    if (array_key_exists('store_ids', $payload)) {
                        $selected = $this->selectedStoreIds($command->websiteId, $payload);
                        $selectedLookup = array_fill_keys($selected, true);
                        $offers = $this->offers->listByProductIds($command->websiteId, [$productId]);
                        foreach ($this->activeStoreIds($command->websiteId) as $storeId) {
                            $enabled = isset($selectedLookup[$storeId]);
                            $this->storeProducts->select(
                                $command->websiteId,
                                $storeId,
                                $productId,
                                $enabled,
                            );
                            foreach ($offers as $offer) {
                                $offerEnabled = $enabled
                                    && !in_array((string)($offer['status'] ?? ''), ['disabled', 'archived'], true);
                                $this->storeOffers->select(
                                    $command->websiteId,
                                    $storeId,
                                    (int)($offer['offer_id'] ?? 0),
                                    $offerEnabled,
                                );
                            }
                        }
                    }
                    if ($resolvedInventoryRows !== [] && $inventory !== null) {
                        $this->writeInventoryRows($command, $resolvedInventoryRows, $inventory);
                    }
                    $fields = [
                        'identity_version' => $identity->version,
                        'owner_website_id' => $identity->ownerWebsiteId,
                    ];
                    if (is_array($matrixResult) && ($matrixResult['primary_sku'] ?? '') !== '') {
                        $fields[Product::schema_fields_SKU] = (string)$matrixResult['primary_sku'];
                    }
                    $updated = $this->products->updateVersioned(
                        $command->websiteId,
                        (int)$product->getId(),
                        $localVersion,
                        $fields,
                    );
                    return [
                        'product' => $updated,
                        'offer_matrix' => $matrixResult,
                        'inventory_updated' => count($resolvedInventoryRows),
                    ];
                },
            );
        };
        // Capture the public URL before EAV/selection writes so a slug change
        // invalidates its former URL as well as the newly committed URL.
        $catalogWrite = fn(): mixed => ObjectManager::getInstance(
            ProductSearchProjectionMutationCoordinatorInterface::class,
        )->execute(
            $product->getConnection(),
            $command->websiteId,
            ProductSearchProjectionMutationCoordinatorInterface::TARGET_PRODUCT,
            $productId,
            null,
            $execute,
        );
        $result = $inventory !== null
            ? $inventory->transactional($catalogWrite)
            : $catalogWrite();

        $updated = $result['product'];
        return ProductAdminResult::ok([
            'identity' => $identity->toArray(),
            'product_id' => (int)$updated->getId(),
            'local_version' => (int)$updated->getData(Product::schema_fields_PUBLISH_VERSION),
            'offer_matrix' => $result['offer_matrix'],
            'inventory_updated' => $result['inventory_updated'],
        ], (string)__('商品草稿已保存'));
    }

    /**
     * @param array<string,mixed> $matrix
     * @param list<int> $selectedStoreIds
     * @return array<string,mixed>
     */
    private function reconcileOfferMatrix(
        ProductAdminCommand $command,
        string $globalProductUuid,
        int $productId,
        array $matrix,
        array $selectedStoreIds,
    ): array {
        $axes = $matrix['axes'] ?? [];
        $rows = $matrix['rows'] ?? [];
        $skuPrefix = trim((string)($matrix['sku_prefix'] ?? ''));
        if (!is_array($axes) || !is_array($rows) || $skuPrefix === '') {
            throw new \InvalidArgumentException('product_offer_matrix_invalid');
        }
        $existingOffers = $this->offers->listByProductIds($command->websiteId, [$productId]);
        $plan = $this->variantMatrix->reconcile($axes, $skuPrefix, $rows, $existingOffers);
        $provider = $this->providers->getByType('configurable', true)
            ?? throw new \InvalidArgumentException('product_provider_unavailable');
        $definition = ($provider instanceof ProductProviderV2Interface
            ? $provider
            : new ProductProviderV1Adapter($provider))->getDefinition();
        $primaryKey = (string)($plan['desired'][0]['combination_key'] ?? '');

        foreach ($plan['update'] as $row) {
            $uuid = (string)$row['global_offer_uuid'];
            $identity = $this->identities->resolveOfferByUuid($uuid)
                ?? throw new \InvalidArgumentException('offer_v2_identity_not_found');
            if ($identity->globalProductUuid !== $globalProductUuid) {
                throw new \InvalidArgumentException('offer_product_identity_mismatch');
            }
            if ($identity->version !== (int)$row['identity_version']) {
                throw new ProductV2ConflictException(
                    'offer_version_conflict',
                    (string)__('Offer 身份版本冲突，请刷新后重试'),
                    ['expected' => (int)$row['identity_version'], 'actual' => $identity->version],
                );
            }
            if ($identity->sku !== (string)$row['sku']) {
                $identity = $this->identities->renameSku(
                    $uuid,
                    (string)$row['sku'],
                    $identity->version,
                    $command->websiteId,
                    $this->subRequestHash($command->requestHash, 'matrix:rename:' . $row['combination_key']),
                );
            }
            if ($identity->status !== 'active') {
                $identity = $this->identities->transitionOfferStatus(
                    $uuid,
                    'active',
                    $identity->version,
                    $command->websiteId,
                    $this->subRequestHash($command->requestHash, 'matrix:activate:' . $row['combination_key']),
                );
            }

            $local = $this->offers->findByGlobalUuid($command->websiteId, $uuid)
                ?? throw new \InvalidArgumentException('offer_website_projection_not_found');
            if ((int)$local->getData(Offer::schema_fields_PUBLISH_VERSION) !== (int)$row['offer_version']) {
                throw new ProductV2ConflictException(
                    'variant_offer_version_conflict',
                    (string)__('Offer 本地版本冲突，请刷新后重试'),
                );
            }
            if ((string)$local->getData(Offer::schema_fields_STATUS) === 'archived') {
                throw new ProductV2ConflictException(
                    'offer_projection_archived',
                    (string)__('已归档 Offer 不能重新加入规格矩阵'),
                );
            }
            $local = $this->offers->updateVersioned(
                $command->websiteId,
                (int)$local->getId(),
                (int)$row['offer_version'],
                [
                    'sku' => $identity->sku,
                    'identity_version' => $identity->version,
                    'combination_key' => (string)$row['combination_key'],
                    'is_default' => (string)$row['combination_key'] === $primaryKey ? 1 : 0,
                    'requires_shipping' => $definition->requiresShipping ? 1 : 0,
                ],
            );
            $this->writeOfferAxisValues(
                $command->websiteId,
                (int)$local->getId(),
                (array)$row['combination'],
                $productId,
            );
            if ((string)$local->getData(Offer::schema_fields_STATUS) === 'disabled') {
                $local = $this->offers->transition(
                    $command->websiteId,
                    (int)$local->getId(),
                    (int)$local->getData(Offer::schema_fields_PUBLISH_VERSION),
                    'draft',
                );
            }
            $this->writeMatrixPrice($command->websiteId, (int)$local->getId(), $matrix, $row);
        }

        foreach ($plan['create'] as $row) {
            $identity = $this->identities->createOffer(
                $globalProductUuid,
                (string)$row['sku'],
                $this->subRequestHash($command->requestHash, 'matrix:create:' . $row['combination_key']),
            );
            $local = $this->offers->create($command->websiteId, [
                Offer::schema_fields_PRODUCT_ID => $productId,
                Offer::schema_fields_GLOBAL_OFFER_UUID => $identity->globalOfferUuid,
                'sku' => $identity->sku,
                'identity_version' => $identity->version,
                'combination_key' => (string)$row['combination_key'],
                'is_default' => (string)$row['combination_key'] === $primaryKey ? 1 : 0,
                'requires_shipping' => $definition->requiresShipping ? 1 : 0,
            ]);
            $this->writeOfferAxisValues(
                $command->websiteId,
                (int)$local->getId(),
                (array)$row['combination'],
                $productId,
            );
            foreach ($selectedStoreIds as $storeId) {
                $this->storeOffers->select($command->websiteId, $storeId, (int)$local->getId(), true);
            }
            $this->writeMatrixPrice($command->websiteId, (int)$local->getId(), $matrix, $row);
        }

        foreach ($plan['disable'] as $row) {
            $uuid = (string)($row['global_offer_uuid'] ?? '');
            $identity = $this->identities->resolveOfferByUuid($uuid)
                ?? throw new \InvalidArgumentException('offer_v2_identity_not_found');
            if ($identity->status === 'active') {
                $identity = $this->identities->transitionOfferStatus(
                    $uuid,
                    'disabled',
                    $identity->version,
                    $command->websiteId,
                    $this->subRequestHash($command->requestHash, 'matrix:disable:' . ($row['combination_key'] ?? $uuid)),
                );
            }
            $local = $this->offers->findByGlobalUuid($command->websiteId, $uuid)
                ?? throw new \InvalidArgumentException('offer_website_projection_not_found');
            if ((int)$local->getData(Offer::schema_fields_IDENTITY_VERSION) !== $identity->version) {
                $local = $this->offers->updateVersioned(
                    $command->websiteId,
                    (int)$local->getId(),
                    (int)$local->getData(Offer::schema_fields_PUBLISH_VERSION),
                    ['identity_version' => $identity->version],
                );
            }
            if (!in_array((string)$local->getData(Offer::schema_fields_STATUS), ['disabled', 'archived'], true)) {
                $local = $this->offers->transition(
                    $command->websiteId,
                    (int)$local->getId(),
                    (int)$local->getData(Offer::schema_fields_PUBLISH_VERSION),
                    'disabled',
                );
            }
            foreach ($this->activeStoreIds($command->websiteId) as $storeId) {
                $this->storeOffers->select($command->websiteId, $storeId, (int)$local->getId(), false);
            }
        }

        return [
            'created' => count($plan['create']),
            'updated' => count($plan['update']),
            'disabled' => count($plan['disable']),
            'impact' => $plan['impact'],
            'primary_sku' => (string)($plan['desired'][0]['sku'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $matrix @param array<string,mixed> $row */
    private function writeMatrixPrice(
        int $websiteId,
        int $offerId,
        array $matrix,
        array $row,
    ): void {
        if (!array_key_exists('scope_state', $row) && !array_key_exists('amount_minor', $row)) {
            return;
        }
        $price = [
            'store_id' => (int)($row['store_id'] ?? 0),
            'currency' => (string)($row['currency'] ?? $matrix['currency'] ?? 'CNY'),
            'scope_state' => (string)($row['scope_state'] ?? 'explicit'),
        ];
        if (array_key_exists('amount_minor', $row)) {
            $price['amount_minor'] = $row['amount_minor'];
        }
        $this->writePriceRow($websiteId, $offerId, $price);
    }

    private function validate(ProductAdminCommand $command): ProductAdminResult
    {
        $identity = $this->identity($command);
        $context = $this->reader->validationContext(
            $command->websiteId,
            $identity->globalProductUuid,
            isset($command->payload['store_id']) ? (int)$command->payload['store_id'] : null,
            (string)($command->payload['locale'] ?? ''),
            (string)($command->payload['currency'] ?? 'CNY'),
        );
        return ProductAdminResult::ok([
            'diagnostics' => $this->publishDiagnostics($context),
        ]);
    }

    private function publish(ProductAdminCommand $command): ProductAdminResult
    {
        $identity = $this->identity($command);
        $product = $this->localProduct($command, $identity->globalProductUuid);
        $productId = (int)$product->getId();
        $context = $this->reader->validationContext(
            $command->websiteId,
            $identity->globalProductUuid,
            null,
            (string)($command->payload['locale'] ?? ''),
            (string)($command->payload['currency'] ?? 'CNY'),
        );
        $diagnostics = $this->publishDiagnostics($context);
        if (!($diagnostics['valid'] ?? false)) {
            return ProductAdminResult::fail(
                'product_publish_validation_failed',
                $this->publishFailureMessage($diagnostics),
                ['diagnostics' => $diagnostics],
            );
        }

        $result = $this->transactions->run(
            $this->connectionFactory,
            function () use ($command, $identity, $product, $productId): array {
                $publishedOffers = [];
                foreach ($this->offers->listByProductIds($command->websiteId, [$productId]) as $offer) {
                    $offerStatus = strtolower(trim((string)($offer['status'] ?? '')));
                    if (in_array($offerStatus, ['disabled', 'archived'], true)) {
                        continue;
                    }
                    $publishedOffers[] = $this->offers->publish(
                        $command->websiteId,
                        (int)($offer['offer_id'] ?? 0),
                        (int)($offer['publish_version'] ?? 0),
                    )->getData();
                }
                $published = $this->products->publish(
                    $command->websiteId,
                    $productId,
                    $this->localVersion($command),
                );
                $globalIdentity = $identity;
                if ($identity->ownerWebsiteId === $command->websiteId
                    && $identity->lifecycleStatus !== Product::STATUS_PUBLISHED
                ) {
                    $globalIdentity = $this->identities->transitionProduct(
                        $identity->globalProductUuid,
                        Product::STATUS_PUBLISHED,
                        $this->identityVersion($command),
                        $command->websiteId,
                        $command->requestHash,
                    );
                } elseif ($identity->ownerWebsiteId !== $command->websiteId
                    && $identity->lifecycleStatus !== Product::STATUS_PUBLISHED
                ) {
                    throw new ProductV2ConflictException(
                        'product_source_not_published',
                        (string)__('归属站商品尚未发布，复制站不能发布'),
                    );
                }
                return [
                    'identity' => $globalIdentity->toArray(),
                    'product' => $published->getData(),
                    'offers' => $publishedOffers,
                ];
            },
        );

        return ProductAdminResult::ok($result, (string)__('商品已发布'));
    }

    private function transition(ProductAdminCommand $command, string $targetStatus): ProductAdminResult
    {
        $identity = $this->identity($command);
        $product = $this->localProduct($command, $identity->globalProductUuid);
        $productId = (int)$product->getId();
        $currentStatus = strtolower(trim((string)$product->getData(Product::schema_fields_STATUS)));
        $targetStatus = strtolower(trim($targetStatus));

        // 目录「删除」= archive：已归档幂等成功，避免 bulk 全失败仍 toast 成功。
        if ($targetStatus === Product::STATUS_ARCHIVED
            && $currentStatus === Product::STATUS_ARCHIVED
        ) {
            return ProductAdminResult::ok(
                [
                    'identity' => $identity->toArray(),
                    'product' => $product->getData(),
                    'offers' => [],
                    'noop' => true,
                ],
                (string)__('商品已归档'),
            );
        }

        $steps = $this->lifecycleStepsToward($currentStatus, $targetStatus);

        $result = $this->transactions->run(
            $this->connectionFactory,
            function () use ($command, $steps, $identity, $productId): array {
                $localVersion = $this->localVersion($command);
                $identityVersion = $this->identityVersion($command);
                $offerVersions = [];
                $localOffers = [];
                $local = null;
                $global = $identity;

                foreach ($steps as $stepStatus) {
                    $localOffers = [];
                    foreach ($this->offers->listByProductIds($command->websiteId, [$productId]) as $offer) {
                        $offerId = (int)($offer['offer_id'] ?? 0);
                        if ($offerId <= 0) {
                            continue;
                        }
                        $offerVersion = $offerVersions[$offerId]
                            ?? (int)($offer['publish_version'] ?? 0);
                        $updatedOffer = $this->offers->transition(
                            $command->websiteId,
                            $offerId,
                            $offerVersion,
                            $stepStatus,
                        );
                        $offerVersions[$offerId] = (int)$updatedOffer->getData(
                            Offer::schema_fields_PUBLISH_VERSION,
                        );
                        $localOffers[] = $updatedOffer->getData();
                    }
                    $local = $this->products->transition(
                        $command->websiteId,
                        $productId,
                        $localVersion,
                        $stepStatus,
                    );
                    $localVersion = (int)$local->getData(Product::schema_fields_PUBLISH_VERSION);
                    if ($identity->ownerWebsiteId === $command->websiteId) {
                        $global = $this->identities->transitionProduct(
                            $identity->globalProductUuid,
                            $stepStatus,
                            $identityVersion,
                            $command->websiteId,
                            $this->subRequestHash($command->requestHash, 'lifecycle:' . $stepStatus),
                        );
                        $identityVersion = (int)$global->version;
                    }
                }

                return [
                    'identity' => $global->toArray(),
                    'product' => $local !== null ? $local->getData() : [],
                    'offers' => $localOffers,
                ];
            },
        );

        return ProductAdminResult::ok($result);
    }

    /**
     * Expand a lifecycle target into single-edge steps accepted by Repository/Identity.
     * Archive from published goes published → disabled → archived (治理表义不变).
     *
     * @return list<string>
     */
    private function lifecycleStepsToward(string $currentStatus, string $targetStatus): array
    {
        $currentStatus = strtolower(trim($currentStatus));
        $targetStatus = strtolower(trim($targetStatus));
        if ($currentStatus === $targetStatus) {
            return [];
        }

        $allowed = [
            'draft' => ['published', 'archived'],
            'published' => ['disabled'],
            'disabled' => ['published', 'archived'],
            // Official restore: archived catalog can return to draft, then publish.
            'archived' => ['draft'],
        ];
        if (in_array($targetStatus, $allowed[$currentStatus] ?? [], true)) {
            return [$targetStatus];
        }

        // catalog delete: published cannot jump to archived in one edge
        if ($targetStatus === Product::STATUS_ARCHIVED
            && $currentStatus === Product::STATUS_PUBLISHED
            && in_array(Product::STATUS_DISABLED, $allowed['published'] ?? [], true)
            && in_array(Product::STATUS_ARCHIVED, $allowed['disabled'] ?? [], true)
        ) {
            return [Product::STATUS_DISABLED, Product::STATUS_ARCHIVED];
        }

        throw new CatalogConflictException(
            'product_lifecycle_transition_invalid',
            __('非法商品状态转换：%{1} → %{2}', [$currentStatus, $targetStatus]),
            ['from' => $currentStatus, 'to' => $targetStatus],
        );
    }

    private function changeType(ProductAdminCommand $command): ProductAdminResult
    {
        $identity = $this->identity($command);
        $providerCode = strtolower(trim((string)($command->payload['provider_code'] ?? 'default')));
        $productType = strtolower(trim((string)($command->payload['product_type'] ?? '')));
        $this->providers->getByType($productType, true)
            ?? throw new \InvalidArgumentException('product_provider_unavailable');
        $updated = $this->identities->changeType(
            $identity->globalProductUuid,
            $providerCode,
            $productType,
            $this->identityVersion($command),
            $command->websiteId,
            $command->requestHash,
            (bool)($command->payload['has_copies'] ?? false),
            (bool)($command->payload['has_order_references'] ?? false),
        );
        $product = $this->localProduct($command, $identity->globalProductUuid);
        $local = $this->products->updateVersioned(
            $command->websiteId,
            (int)$product->getId(),
            $this->localVersion($command),
            [
                'provider_code' => $updated->providerCode,
                'product_type' => $updated->productType,
                'identity_version' => $updated->version,
            ],
        );
        return ProductAdminResult::ok([
            'identity' => $updated->toArray(),
            'product' => $local->getData(),
        ]);
    }

    private function share(ProductAdminCommand $command): ProductAdminResult
    {
        $identity = $this->identity($command);
        $updated = $this->governance->setShare(
            $identity->globalProductUuid,
            $command->websiteId,
            (int)($command->payload['target_website_id'] ?? -1),
            (bool)($command->payload['allowed'] ?? true),
            $this->identityVersion($command),
            $command->requestHash,
        );
        return ProductAdminResult::ok(['identity' => $updated->toArray()]);
    }

    private function initiateTransfer(ProductAdminCommand $command): ProductAdminResult
    {
        $identity = $this->identity($command);
        $transferUuid = $this->governance->initiateTransfer(
            $identity->globalProductUuid,
            $command->websiteId,
            (int)($command->payload['target_website_id'] ?? -1),
            $this->identityVersion($command),
            $command->requestHash,
        );
        return ProductAdminResult::ok(['transfer_uuid' => $transferUuid]);
    }

    private function confirmTransfer(ProductAdminCommand $command): ProductAdminResult
    {
        $transferUuid = trim((string)($command->payload['transfer_uuid'] ?? ''));
        if ($transferUuid === '') {
            throw new \InvalidArgumentException('ownership_transfer_uuid_required');
        }
        $identity = $this->governance->confirmTransfer(
            $transferUuid,
            $command->websiteId,
            $command->requestHash,
        );
        return ProductAdminResult::ok(['identity' => $identity->toArray()]);
    }

    private function renameSku(ProductAdminCommand $command): ProductAdminResult
    {
        $identity = $this->identity($command);
        if ($identity->ownerWebsiteId !== $command->websiteId) {
            throw new ProductV2ConflictException(
                'product_structure_owner_required',
                (string)__('仅归属 Website 可修改 SKU'),
            );
        }
        $offerUuid = trim((string)($command->payload['global_offer_uuid'] ?? ''));
        $newSku = trim((string)($command->payload['sku'] ?? ''));
        $offerVersion = (int)($command->payload['offer_version'] ?? -1);
        if ($offerUuid === '' || $newSku === '' || $offerVersion < 0) {
            throw new \InvalidArgumentException('offer_rename_payload_invalid');
        }
        $renamed = $this->identities->renameSku(
            $offerUuid,
            $newSku,
            $offerVersion,
            $command->websiteId,
            $command->requestHash,
        );
        $localOffer = $this->offers->findByGlobalUuid($command->websiteId, $offerUuid)
            ?? throw new \InvalidArgumentException('offer_website_projection_not_found');
        $updatedOffer = $this->offers->updateVersioned(
            $command->websiteId,
            (int)$localOffer->getId(),
            (int)$localOffer->getData(Offer::schema_fields_PUBLISH_VERSION),
            ['sku' => $renamed->sku, 'identity_version' => $renamed->version],
        );
        $product = $this->localProduct($command, $identity->globalProductUuid);
        $productOffers = $this->offers->listByProductIds(
            $command->websiteId,
            [(int)$product->getId()],
        );
        $fields = ['identity_version' => $identity->version];
        if (($productOffers[0]['global_offer_uuid'] ?? '') === $offerUuid) {
            $fields[Product::schema_fields_SKU] = $renamed->sku;
        }
        $updatedProduct = $this->products->updateVersioned(
            $command->websiteId,
            (int)$product->getId(),
            $this->localVersion($command),
            $fields,
        );
        return ProductAdminResult::ok([
            'offer_identity' => $renamed->toArray(),
            'offer' => $updatedOffer->getData(),
            'product' => $updatedProduct->getData(),
        ]);
    }

    /** @return list<array<string,mixed>> */
    /** @param list<array<string,mixed>> $axes */
    private function writeProductAxisValues(int $websiteId, int $productId, array $axes): void
    {
        $axes = $this->attributeMetadata->canonicalizeVariantAxes($axes, $productId);
        $written = [];
        foreach ($axes as $axis) {
            $code = strtolower(trim((string)($axis['code'] ?? '')));
            $rawOptions = is_array($axis['options'] ?? null) ? $axis['options'] : [];
            $values = [];
            foreach ($rawOptions as $option) {
                $value = is_array($option)
                    ? trim((string)($option['value'] ?? ''))
                    : trim((string)$option);
                if ($value !== '') {
                    $values[$value] = true;
                }
            }
            if ($code === '' || $values === []) {
                continue;
            }
            $written[$code] = true;
            $this->attributes->writeTyped(
                $websiteId,
                0,
                'product',
                $productId,
                $code,
                '',
                'multiselect',
                array_keys($values),
            );
        }
        // Collapse/rematerialize must drop stale redistributed color-family axes
        // (e.g. leftover product color after merge into style_type).
        foreach (['color', 'style_type', 'character', 'look_ref', 'prop'] as $familyCode) {
            if (isset($written[$familyCode])) {
                continue;
            }
            $this->attributes->writeCleared(
                $websiteId,
                0,
                'product',
                $productId,
                $familyCode,
                '',
            );
        }
    }

    /** @param array<string,mixed> $combination */
    private function writeOfferAxisValues(
        int $websiteId,
        int $offerId,
        array $combination,
        ?int $productId = null,
    ): void {
        $combination = $this->attributeMetadata->canonicalizeVariantCombination(
            $combination,
            $productId,
        );
        foreach ($combination as $code => $value) {
            $this->attributes->writeTyped(
                $websiteId,
                0,
                'offer',
                $offerId,
                $code,
                '',
                'select',
                $value,
            );
        }
    }

    /** @param array<string,mixed> $matrix @return array<string,mixed> */
    private function canonicalizeOfferMatrix(array $matrix, int $productId): array
    {
        $rawAxes = is_array($matrix['axes'] ?? null) ? $matrix['axes'] : [];
        $matrix['axes'] = $this->attributeMetadata->ensureAndCanonicalizeVariantAxes(
            $productId,
            $rawAxes,
        );
        $rows = $matrix['rows'] ?? [];
        if (!is_array($rows)) {
            throw new \InvalidArgumentException('product_offer_matrix_invalid');
        }
        $canonicalRows = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_array($row['combination'] ?? null)) {
                throw new \InvalidArgumentException('variant_offer_row_invalid');
            }
            $combination = $this->attributeMetadata->canonicalizeVariantCombination(
                $row['combination'],
                $productId,
            );
            $row['combination'] = $combination;
            $row['combination_key'] = $this->variantMatrix->combinationKey($combination);
            $canonicalRows[] = $row;
        }
        $matrix['rows'] = $canonicalRows;

        return $matrix;
    }

    private function offerSpecs(string $productType, array $payload, ?int $productId = null): array
    {
        if ($productType === 'configurable') {
            $axes = $payload['axes'] ?? [];
            $overrides = $payload['sku_overrides'] ?? [];
            if (!is_array($axes) || !is_array($overrides)) {
                throw new \InvalidArgumentException('variant_axes_invalid');
            }
            $prefix = trim((string)($payload['sku_prefix'] ?? $payload['sku'] ?? ''));
            // ensureAndCanonicalizeVariantAxes rewrites option values (often to labels);
            // import sku_overrides still use source codes — remap keys via aliases first.
            if ($productId !== null && $overrides !== []) {
                $remappedOverrides = [];
                foreach ($overrides as $key => $sku) {
                    if (!is_string($key) || !is_string($sku)) {
                        throw new \InvalidArgumentException('variant_sku_override_invalid');
                    }
                    $combination = $this->attributeMetadata->canonicalizeVariantCombination(
                        $this->variantMatrix->parseCombinationKey($key),
                        $productId,
                    );
                    $remappedOverrides[$this->variantMatrix->combinationKey($combination)] = $sku;
                }
                $overrides = $remappedOverrides;
            }
            $rawRows = !empty($payload['sparse_variant_matrix'])
                ? $this->variantMatrix->materializeOverrides($axes, $prefix, $overrides)
                : $this->variantMatrix->generate($axes, $prefix, $overrides);
            $canonicalAxes = $this->attributeMetadata->canonicalizeVariantAxes($axes, $productId);
            $canonicalOverrides = [];
            foreach ($rawRows as $row) {
                $combination = $this->attributeMetadata->canonicalizeVariantCombination(
                    $row['combination'],
                    $productId,
                );
                $canonicalOverrides[$this->variantMatrix->combinationKey($combination)] = $row['sku'];
            }

            return array_map(
                static fn(array $row): array => [
                    'sku' => $row['sku'],
                    'combination_key' => $row['combination_key'],
                    'combination' => $row['combination'],
                ],
                !empty($payload['sparse_variant_matrix'])
                    ? $this->variantMatrix->materializeOverrides($canonicalAxes, $prefix, $canonicalOverrides)
                    : $this->variantMatrix->generate($canonicalAxes, $prefix, $canonicalOverrides),
            );
        }

        $raw = $payload['offers'] ?? null;
        if (is_array($raw) && $raw !== []) {
            $rows = [];
            $seen = [];
            foreach ($raw as $index => $item) {
                if (!is_array($item)) {
                    throw new \InvalidArgumentException('product_offer_invalid');
                }
                $sku = trim((string)($item['sku'] ?? ''));
                if ($sku === '' || strlen($sku) > 128) {
                    throw new \InvalidArgumentException('product_offer_sku_invalid');
                }
                $identity = strtolower($sku);
                if (isset($seen[$identity])) {
                    throw new \InvalidArgumentException('product_offer_sku_duplicate');
                }
                $seen[$identity] = true;
                $configuration = $item['configuration'] ?? [];
                if (!is_array($configuration)) {
                    throw new \InvalidArgumentException('product_offer_configuration_invalid');
                }
                $combinationKey = trim((string)($item['combination_key'] ?? ''));
                if ($combinationKey === '' && count($raw) > 1) {
                    $combinationKey = 'offer=' . rawurlencode((string)($item['code'] ?? $index + 1));
                }
                $rows[] = [
                    'sku' => $sku,
                    'combination_key' => $combinationKey,
                    'configuration' => $configuration,
                ];
            }
            return $rows;
        }

        $sku = trim((string)($payload['sku'] ?? ''));
        if ($sku === '' || strlen($sku) > 128) {
            throw new \InvalidArgumentException('product_sku_required');
        }
        return [['sku' => $sku, 'combination_key' => '', 'configuration' => []]];
    }

    /**
     * Map brand_id from create wizard onto brand/brand_code text attributes.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function payloadWithResolvedBrand(int $websiteId, array $payload): array
    {
        $brandId = max(0, (int)($payload['brand_id'] ?? 0));
        if ($brandId <= 0) {
            return $payload;
        }
        $resolved = $this->brandAdmin->resolveForProduct($websiteId, $brandId);
        if ($resolved === null) {
            throw new \InvalidArgumentException('product_brand_invalid');
        }
        $payload['brand'] = $resolved['name'];
        $payload['brand_code'] = $resolved['code'];

        return $payload;
    }

    /**
     * Create-wizard foundation profile (WeShop-aligned product basics, not EAV attribute groups).
     * Price → {@see writeCreatePrices()}; media/categories → {@see writeTaxonomyAndMedia()};
     * stock → inventory rows synthesized by {@see payloadWithCreateInventory()}.
     *
     * @param array<string, mixed> $payload
     */
    private function writeCreateBasicsContent(int $websiteId, int $productId, array $payload): void
    {
        $locale = (string)($payload['locale'] ?? '');
        foreach ([
            'short_description',
            'description',
            'meta_name',
            'meta_description',
            'meta_keywords',
            'slug',
            'spu',
            'brand',
            'brand_code',
            'barcode',
            'visibility',
        ] as $code) {
            if (!array_key_exists($code, $payload)) {
                continue;
            }
            $value = trim((string)$payload[$code]);
            if ($value === '') {
                continue;
            }
            if ($code === 'slug') {
                $slug = strtolower($value);
                if (preg_match('#^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$#D', $slug) !== 1) {
                    throw new \InvalidArgumentException('product_slug_invalid');
                }
                $conflictIds = $this->attributes->findEntityIdsByAttributeValue(
                    $websiteId,
                    'product',
                    'slug',
                    $slug,
                    0,
                );
                foreach ($conflictIds as $conflictId) {
                    if ((int)$conflictId > 0 && (int)$conflictId !== $productId) {
                        throw new \InvalidArgumentException('product_slug_taken');
                    }
                }
                $value = $slug;
            }
            if ($code === 'visibility'
                && !in_array($value, ['catalog', 'search', 'catalog_search', 'hidden'], true)
            ) {
                throw new \InvalidArgumentException('product_visibility_invalid');
            }
            $max = match ($code) {
                'meta_name', 'slug', 'spu', 'brand', 'brand_code', 'barcode', 'visibility' => 255,
                'description' => 20000,
                default => 2000,
            };
            if (strlen($value) > $max) {
                throw new \InvalidArgumentException('product_' . $code . '_too_large');
            }
            $this->attributes->writeTyped(
                $websiteId,
                0,
                'product',
                $productId,
                $code,
                $locale,
                'string',
                $value,
                false,
            );
        }

        foreach (['weight' => 'weight_kg', 'length' => 'length_cm', 'width' => 'width_cm', 'height' => 'height_cm'] as $input => $code) {
            if (!array_key_exists($input, $payload) || $payload[$input] === null || $payload[$input] === '') {
                continue;
            }
            if (!is_numeric($payload[$input])) {
                throw new \InvalidArgumentException('product_' . $input . '_invalid');
            }
            $number = (float)$payload[$input];
            if ($number < 0) {
                throw new \InvalidArgumentException('product_' . $input . '_invalid');
            }
            $this->attributes->writeTyped(
                $websiteId,
                0,
                'product',
                $productId,
                $code,
                '',
                'number',
                $number,
                false,
            );
        }

        $requiresShipping = !array_key_exists('requires_shipping', $payload)
            || (bool)$payload['requires_shipping'];
        if ($requiresShipping) {
            $weight = isset($payload['weight']) && is_numeric($payload['weight']) ? (float)$payload['weight'] : 0.0;
            $length = isset($payload['length']) && is_numeric($payload['length']) ? (float)$payload['length'] : 0.0;
            $width = isset($payload['width']) && is_numeric($payload['width']) ? (float)$payload['width'] : 0.0;
            $height = isset($payload['height']) && is_numeric($payload['height']) ? (float)$payload['height'] : 0.0;
            if ($weight <= 0 || $length <= 0 || $width <= 0 || $height <= 0) {
                throw new \InvalidArgumentException('product_shipping_dims_required');
            }
            $profile = trim((string)($payload['shipping_profile_code'] ?? ''));
            if ($weight > 30.0 && ($profile === '' || $profile === 'SEED_PROFILE_GENERAL')) {
                throw new \InvalidArgumentException('product_shipping_profile_heavy_required');
            }
        }

        if (array_key_exists('quote_only', $payload)) {
            $quoteOnly = $payload['quote_only'];
            $enabled = $quoteOnly === true
                || $quoteOnly === 1
                || $quoteOnly === '1'
                || $quoteOnly === 'true';
            $this->attributes->writeTyped(
                $websiteId,
                0,
                'product',
                $productId,
                'quote_only',
                '',
                'string',
                $enabled ? '1' : '0',
                false,
            );
        }

        if (!array_key_exists('cost', $payload) || $payload['cost'] === null || $payload['cost'] === '') {
            return;
        }
        if (!is_numeric($payload['cost'])) {
            throw new \InvalidArgumentException('product_cost_invalid');
        }
        $cost = (float)$payload['cost'];
        if ($cost < 0) {
            throw new \InvalidArgumentException('product_cost_invalid');
        }
        $this->attributes->writeTyped(
            $websiteId,
            0,
            'product',
            $productId,
            'cost',
            '',
            'number',
            $cost,
            false,
        );
    }

    /**
     * Null = field absent (do not write). 0/1 = explicit product free-shipping flag.
     *
     * @param array<string, mixed> $payload
     */
    private function normalizeIsFreeShipping(array $payload): ?int
    {
        if (!array_key_exists('is_free_shipping', $payload)) {
            return null;
        }
        $value = $payload['is_free_shipping'];
        if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
            return 1;
        }

        return 0;
    }

    /**
     * Null = absent. Major-unit threshold; 0 = no minimum once enabled.
     *
     * @param array<string, mixed> $payload
     */
    private function normalizeFreeShippingMinAmount(array $payload): ?string
    {
        if (!array_key_exists('free_shipping_min_amount', $payload)) {
            return null;
        }
        $raw = $payload['free_shipping_min_amount'];
        if ($raw === null || $raw === '') {
            return '0';
        }
        if (!is_numeric($raw)) {
            throw new \InvalidArgumentException('free_shipping_min_amount_invalid');
        }
        $amount = (float)$raw;
        if ($amount < 0 || $amount > 99999999) {
            throw new \InvalidArgumentException('free_shipping_min_amount_invalid');
        }

        return number_format($amount, 4, '.', '');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeOfferIsFreeShipping(int $websiteId, int $productId, array $payload): void
    {
        $flag = $this->normalizeIsFreeShipping($payload);
        if ($flag === null) {
            return;
        }
        $offers = $this->offers->listByProductIds($websiteId, [$productId]);
        foreach ($offers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $offerId = (int)($row['offer_id'] ?? $row['id'] ?? 0);
            $version = (int)($row['publish_version'] ?? $row['offer_version'] ?? 0);
            if ($offerId <= 0) {
                continue;
            }
            $this->offers->updateVersioned(
                $websiteId,
                $offerId,
                $version,
                [Offer::schema_fields_IS_FREE_SHIPPING => $flag],
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeOfferFreeShippingMinAmount(int $websiteId, int $productId, array $payload): void
    {
        $amount = $this->normalizeFreeShippingMinAmount($payload);
        if ($amount === null) {
            return;
        }
        $offers = $this->offers->listByProductIds($websiteId, [$productId]);
        foreach ($offers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $offerId = (int)($row['offer_id'] ?? $row['id'] ?? 0);
            $version = (int)($row['publish_version'] ?? $row['offer_version'] ?? 0);
            if ($offerId <= 0) {
                continue;
            }
            $this->offers->updateVersioned(
                $websiteId,
                $offerId,
                $version,
                [Offer::schema_fields_FREE_SHIPPING_MIN_AMOUNT => $amount],
            );
        }
    }

    /**
     * Empty string = unbound (no restriction). Null = field absent (do not write).
     *
     * @param array<string, mixed> $payload
     */
    private function normalizeShippingProfileCode(array $payload): ?string
    {
        if (!array_key_exists('shipping_profile_code', $payload)) {
            return null;
        }
        $code = trim((string)$payload['shipping_profile_code']);
        if ($code === '') {
            return '';
        }
        try {
            /** @var \Weline\Product\Service\Storefront\StorefrontShippingProfileCatalogProviderRegistry $registry */
            $registry = ObjectManager::getInstance(
                \Weline\Product\Service\Storefront\StorefrontShippingProfileCatalogProviderRegistry::class,
            );
            $provider = $registry->primary();
        } catch (Throwable) {
            $provider = null;
        }
        if ($provider === null) {
            return $code;
        }
        foreach ($provider->listActiveProfiles() as $profile) {
            if (!is_array($profile)) {
                continue;
            }
            if (trim((string)($profile['code'] ?? '')) === $code) {
                return $code;
            }
        }
        throw new \InvalidArgumentException('shipping_profile_code_invalid');
    }

    /**
     * Empty = general cargo. Null = field absent.
     *
     * @param array<string, mixed> $payload
     */
    private function normalizeShippingHazardClass(array $payload): ?string
    {
        if (!array_key_exists('shipping_hazard_class', $payload)) {
            return null;
        }
        $code = strtolower(trim((string)$payload['shipping_hazard_class']));
        if ($code === '' || $code === 'none' || $code === 'general') {
            return '';
        }
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $code)) {
            throw new \InvalidArgumentException('shipping_hazard_class_invalid');
        }

        return $code;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeOfferShippingProfiles(int $websiteId, int $productId, array $payload): void
    {
        $code = $this->normalizeShippingProfileCode($payload);
        if ($code === null) {
            return;
        }
        $offers = $this->offers->listByProductIds($websiteId, [$productId]);
        foreach ($offers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $offerId = (int)($row['offer_id'] ?? $row['id'] ?? 0);
            $version = (int)($row['publish_version'] ?? $row['offer_version'] ?? 0);
            if ($offerId <= 0) {
                continue;
            }
            $this->offers->updateVersioned(
                $websiteId,
                $offerId,
                $version,
                [Offer::schema_fields_SHIPPING_PROFILE_CODE => $code],
            );
        }
    }

    /**
     * Null = field absent. Must match an enabled TaxClass for the website (or standard).
     *
     * @param array<string, mixed> $payload
     */
    private function normalizeTaxClassCode(int $websiteId, array $payload): ?string
    {
        if (!array_key_exists('tax_class_code', $payload)) {
            return null;
        }
        $code = strtolower(trim((string)$payload['tax_class_code']));
        if ($code === '') {
            $code = 'standard';
        }
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('tax_class_code_invalid');
        }
        if ($code === 'standard') {
            return $code;
        }
        if (!class_exists(\Weline\Tax\Model\TaxClass::class)) {
            if (in_array($code, ['standard', 'reduced', 'exempt'], true)) {
                return $code;
            }
            throw new \InvalidArgumentException('tax_class_code_invalid');
        }
        try {
            /** @var \Weline\Tax\Model\TaxClass $model */
            $model = ObjectManager::getInstance(\Weline\Tax\Model\TaxClass::class);
            $rows = $model->clear()
                ->where(\Weline\Tax\Model\TaxClass::schema_fields_WEBSITE_ID, $websiteId)
                ->where(\Weline\Tax\Model\TaxClass::schema_fields_ENABLED, 1)
                ->where(\Weline\Tax\Model\TaxClass::schema_fields_CLASS_CODE, $code)
                ->select()
                ->fetchArray();
            if (is_array($rows) && $rows !== []) {
                return $code;
            }
        } catch (Throwable) {
            if (in_array($code, ['standard', 'reduced', 'exempt'], true)) {
                return $code;
            }
        }
        throw new \InvalidArgumentException('tax_class_code_invalid');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeOfferTaxClassCode(int $websiteId, int $productId, array $payload): void
    {
        $code = $this->normalizeTaxClassCode($websiteId, $payload);
        if ($code === null) {
            return;
        }
        $offers = $this->offers->listByProductIds($websiteId, [$productId]);
        foreach ($offers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $offerId = (int)($row['offer_id'] ?? $row['id'] ?? 0);
            $version = (int)($row['publish_version'] ?? $row['offer_version'] ?? 0);
            if ($offerId <= 0) {
                continue;
            }
            $this->offers->updateVersioned(
                $websiteId,
                $offerId,
                $version,
                [Offer::schema_fields_TAX_CLASS_CODE => $code],
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeOfferShippingHazards(int $websiteId, int $productId, array $payload): void
    {
        $code = $this->normalizeShippingHazardClass($payload);
        if ($code === null) {
            return;
        }
        $offers = $this->offers->listByProductIds($websiteId, [$productId]);
        foreach ($offers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $offerId = (int)($row['offer_id'] ?? $row['id'] ?? 0);
            $version = (int)($row['publish_version'] ?? $row['offer_version'] ?? 0);
            if ($offerId <= 0) {
                continue;
            }
            $this->offers->updateVersioned(
                $websiteId,
                $offerId,
                $version,
                [Offer::schema_fields_SHIPPING_HAZARD_CLASS => $code],
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $offerIdentities
     * @param list<int> $selectedStoreIds
     * @return array<string, mixed>
     */
    private function payloadWithCreateInventory(
        array $payload,
        array $offerIdentities,
        array $selectedStoreIds,
    ): array {
        if (array_key_exists('inventory', $payload) || !array_key_exists('stock', $payload)) {
            return $payload;
        }
        if ($payload['stock'] === null || $payload['stock'] === '') {
            return $payload;
        }
        $raw = trim((string)$payload['stock']);
        if (preg_match('/^\d+$/', $raw) !== 1) {
            throw new \InvalidArgumentException('product_stock_invalid');
        }
        $onHand = (int)$raw;
        if ($selectedStoreIds === [] || $offerIdentities === []) {
            return $payload;
        }
        $rows = [];
        foreach ($selectedStoreIds as $storeId) {
            foreach ($offerIdentities as $offerIdentity) {
                $uuid = strtolower(trim((string)($offerIdentity['global_offer_uuid'] ?? '')));
                if ($uuid === '') {
                    continue;
                }
                $rows[] = [
                    'store_id' => (int)$storeId,
                    'global_offer_uuid' => $uuid,
                    'on_hand_minor' => $onHand,
                ];
            }
        }
        if ($rows !== []) {
            $payload['inventory'] = $rows;
        }
        return $payload;
    }

    /** @param list<object> $localOffers */
    private function writeCreatePrices(int $websiteId, array $localOffers, array $payload): void
    {
        $currency = strtoupper(trim((string)($payload['currency'] ?? 'CNY')));
        if (array_key_exists('price_minor', $payload)) {
            $amount = (int)$payload['price_minor'];
            foreach ($localOffers as $offer) {
                $this->prices->writeExplicit($websiteId, 0, (int)$offer->getId(), $currency, $amount);
            }
        }
        $priceRows = $payload['prices'] ?? [];
        if (!is_array($priceRows)) {
            throw new \InvalidArgumentException('product_prices_invalid');
        }
        $uuidToId = [];
        foreach ($localOffers as $offer) {
            $uuidToId[(string)$offer->getData(Offer::schema_fields_GLOBAL_OFFER_UUID)] = (int)$offer->getId();
            $uuidToId[(string)$offer->getData('sku')] = (int)$offer->getId();
        }
        foreach ($priceRows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('product_price_invalid');
            }
            $key = (string)($row['global_offer_uuid'] ?? $row['sku'] ?? '');
            $offerId = $uuidToId[$key] ?? null;
            if ($offerId === null) {
                throw new \InvalidArgumentException('product_price_offer_unknown');
            }
            $this->writePriceRow($websiteId, $offerId, $row);
        }
    }

    private function writeTaxonomyAndMedia(
        int $websiteId,
        int $productId,
        array $payload,
    ): void {
        if (array_key_exists('category_assignments', $payload)) {
            $rows = $this->categoryRows($websiteId, $payload['category_assignments'], false);
            $this->categoryLinks->syncProductScope($websiteId, $productId, 0, $rows);
        }

        $activeStoreIds = $this->activeStoreIds($websiteId);
        $activeStoreLookup = array_fill_keys($activeStoreIds, true);
        if (array_key_exists('store_category_overrides', $payload)) {
            $rows = $payload['store_category_overrides'];
            if (!is_array($rows)) {
                throw new \InvalidArgumentException('product_store_category_overrides_invalid');
            }
            $byStore = array_fill_keys($activeStoreIds, []);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new \InvalidArgumentException('product_store_category_override_invalid');
                }
                $storeId = (int)($row['store_id'] ?? 0);
                if (!isset($activeStoreLookup[$storeId])) {
                    throw new \InvalidArgumentException('product_store_not_active');
                }
                $byStore[$storeId][] = $row;
            }
            foreach ($byStore as $storeId => $storeRows) {
                $this->categoryLinks->syncProductScope(
                    $websiteId,
                    $productId,
                    (int)$storeId,
                    $this->categoryRows($websiteId, $storeRows, true),
                );
            }
        }

        if (array_key_exists('category_assignments', $payload)
            || array_key_exists('store_category_overrides', $payload)
        ) {
            $this->catalogCache->notifyCatalogChanged($websiteId, 'product_category_assignments', [
                'product_id' => $productId,
            ]);
        }

        $validMediaCombinationKeys = [];
        if (array_key_exists('media_assignments', $payload)
            || array_key_exists('store_media_overrides', $payload)
        ) {
            foreach ($this->offers->listByProductIds($websiteId, [$productId]) as $offer) {
                $combinationKey = trim((string)($offer['combination_key'] ?? ''));
                if ($combinationKey !== '') {
                    $validMediaCombinationKeys[$combinationKey] = true;
                }
            }
        }
        if (array_key_exists('media_assignments', $payload)) {
            $assignmentInput = $payload['media_assignments'];
            if (!is_array($assignmentInput)) {
                throw new \InvalidArgumentException('product_media_assignments_invalid');
            }
            $hasVariantPayload = false;
            foreach ($assignmentInput as $row) {
                if (is_array($row)
                    && strtolower(trim((string)($row['role'] ?? ''))) === 'variant'
                ) {
                    $hasVariantPayload = true;
                    break;
                }
            }
            if (!$hasVariantPayload) {
                $preservePosition = 1000;
                foreach ($this->media->listByProductIds($websiteId, [$productId], [0]) as $existing) {
                    if (strtolower(trim((string)($existing['role'] ?? ''))) !== 'variant') {
                        continue;
                    }
                    $assetId = strtolower(trim((string)($existing['asset_id'] ?? '')));
                    $combinationKey = trim((string)($existing['combination_key'] ?? ''));
                    if ($assetId === '' || $combinationKey === '') {
                        continue;
                    }
                    $assignmentInput[] = [
                        'asset_id' => $assetId,
                        'role' => 'variant',
                        'combination_key' => $combinationKey,
                        'locale' => \Weline\Product\Service\MediaLocaleSelector::normalize(
                            (string)($existing['locale'] ?? ''),
                        ),
                        'hidden' => !empty($existing['hidden']),
                        'scope_state' => (string)($existing['scope_state'] ?? 'explicit'),
                        'position' => (int)($existing['position'] ?? $preservePosition),
                    ];
                    $preservePosition++;
                }
            }
            $rows = $this->mediaRows($assignmentInput, $validMediaCombinationKeys, $productId);
            $this->media->syncProductScope($websiteId, $productId, 0, $rows);
        }
        if (array_key_exists('store_media_overrides', $payload)) {
            $rows = $payload['store_media_overrides'];
            if (!is_array($rows)) {
                throw new \InvalidArgumentException('product_store_media_overrides_invalid');
            }
            $baseAssetIds = [];
            foreach ($this->media->listByProductIds($websiteId, [$productId], [0]) as $row) {
                $assetId = strtolower(trim((string)($row['asset_id'] ?? '')));
                if ($assetId !== '') {
                    $baseAssetIds[$assetId] = true;
                }
            }
            $byStore = array_fill_keys($activeStoreIds, []);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new \InvalidArgumentException('product_store_media_override_invalid');
                }
                $storeId = (int)($row['store_id'] ?? 0);
                $assetId = strtolower(trim((string)($row['asset_id'] ?? '')));
                if (!isset($activeStoreLookup[$storeId])) {
                    throw new \InvalidArgumentException('product_store_not_active');
                }
                if (!isset($baseAssetIds[$assetId])) {
                    throw new \InvalidArgumentException('product_store_media_base_asset_required');
                }
                $byStore[$storeId][] = $row;
            }
            foreach ($byStore as $storeId => $storeRows) {
                $this->media->syncProductScope(
                    $websiteId,
                    $productId,
                    (int)$storeId,
                    $this->mediaRows($storeRows, $validMediaCombinationKeys, $productId),
                );
            }
        }
    }

    /** @return list<array<string,mixed>> */
    private function categoryRows(int $websiteId, mixed $input, bool $allowExcluded): array
    {
        if (!is_array($input)) {
            throw new \InvalidArgumentException('product_category_assignments_invalid');
        }
        $rows = [];
        foreach ($input as $index => $row) {
            $row = is_array($row) ? $row : ['category_id' => $row];
            $categoryId = (int)($row['category_id'] ?? 0);
            if ($categoryId < 1 || $this->categories->findById($websiteId, $categoryId) === null) {
                throw new \InvalidArgumentException('product_category_not_found');
            }
            $selected = filter_var(
                $row['selected'] ?? true,
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            );
            if ($selected === null || (!$allowExcluded && !$selected)) {
                throw new \InvalidArgumentException('product_category_assignment_invalid');
            }
            $rows[] = [
                'category_id' => $categoryId,
                'scope_state' => (string)($row['scope_state'] ?? 'explicit'),
                'selected' => $selected,
                'position' => (int)($row['position'] ?? $index),
            ];
        }
        return $rows;
    }

    /** @param array<string,bool> $validCombinationKeys @return list<array<string,mixed>> */
    private function mediaRows(
        mixed $input,
        array $validCombinationKeys = [],
        ?int $productId = null,
    ): array
    {
        if (!is_array($input)) {
            throw new \InvalidArgumentException('product_media_assignments_invalid');
        }
        $rows = [];
        foreach ($input as $index => $row) {
            if (!is_array($row)
                || array_key_exists('blob_key', $row)
            ) {
                throw new \InvalidArgumentException('product_media_legacy_input_forbidden');
            }
            $role = strtolower(trim((string)($row['role'] ?? 'gallery')));
            if (!in_array($role, ['main', 'gallery', 'variant', 'file', 'download', 'video'], true)) {
                throw new \InvalidArgumentException('product_media_role_invalid');
            }

            $combinationKey = trim((string)($row['combination_key'] ?? ''));
            if (is_array($row['combination'] ?? null)) {
                $combination = $this->attributeMetadata->canonicalizeVariantCombination(
                    $row['combination'],
                    $productId,
                );
                $combinationKey = $this->variantMatrix->combinationKey($combination);
            }
            if (($role === 'variant' && $combinationKey === '')
                || ($role !== 'variant' && $combinationKey !== '')
                || strlen($combinationKey) > 512
            ) {
                throw new \InvalidArgumentException('product_variant_media_combination_invalid');
            }
            if ($role === 'variant' && !isset($validCombinationKeys[$combinationKey])) {
                throw new \InvalidArgumentException('product_variant_media_offer_unknown');
            }

            if ($role === 'video') {
                $rows[] = $this->videoMediaRow($row, $index);
                continue;
            }

            if (array_key_exists('path', $row)) {
                throw new \InvalidArgumentException('product_media_legacy_input_forbidden');
            }

            $assetId = strtolower(trim((string)($row['asset_id'] ?? '')));
            try {
                $asset = $this->fileAssets->get($assetId);
            } catch (Throwable) {
                throw new \InvalidArgumentException('product_media_asset_not_found');
            }
            if (!$asset->isReady() || $asset->isDeleted()) {
                throw new \InvalidArgumentException('product_media_asset_not_ready');
            }

            $mimeType = strtolower(trim($asset->getMimeType()));
            $visibility = strtolower(trim($asset->getVisibility()));
            if (in_array($role, ['main', 'gallery', 'variant'], true) && !str_starts_with($mimeType, 'image/')) {
                throw new \InvalidArgumentException('product_media_image_required');
            }
            if ($role === 'download' && $visibility !== 'private') {
                throw new \InvalidArgumentException('product_download_asset_must_be_private');
            }

            $policyInput = $row['access_policy'] ?? $row['access_policy_json'] ?? null;
            $policy = null;
            if ($policyInput !== null && $policyInput !== '') {
                if (is_string($policyInput)) {
                    try {
                        $policyInput = json_decode($policyInput, true, 64, JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        throw new \InvalidArgumentException('product_media_access_policy_invalid');
                    }
                }
                if (!is_array($policyInput)) {
                    throw new \InvalidArgumentException('product_media_access_policy_invalid');
                }
                $policy = $this->json($policyInput);
            } elseif ($role === 'download') {
                $policy = '{}';
            }
            if ($policy !== null && strlen($policy) > 65535) {
                throw new \InvalidArgumentException('product_media_access_policy_too_large');
            }
            $rows[] = [
                'asset_id' => $asset->getAssetId(),
                'asset_visibility' => $visibility,
                'mime_type' => $mimeType,
                'access_policy_json' => $policy,
                'scope_state' => 'explicit',
                'hidden' => !empty($row['hidden']),
                'role' => $role,
                'combination_key' => $combinationKey,
                'locale' => \Weline\Product\Service\MediaLocaleSelector::normalize(
                    (string)($row['locale'] ?? ''),
                ),
                'position' => max(0, (int)($row['position'] ?? $index)),
            ];
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function videoMediaRow(array $row, int $index): array
    {
        $assetId = strtolower(trim((string)($row['asset_id'] ?? '')));
        $externalRaw = trim((string)($row['external_url'] ?? $row['video_url'] ?? ''));
        if ($assetId !== '' && $externalRaw !== '') {
            throw new \InvalidArgumentException('product_media_video_source_conflict');
        }

        if ($assetId !== '') {
            if (array_key_exists('path', $row)) {
                throw new \InvalidArgumentException('product_media_legacy_input_forbidden');
            }
            try {
                $asset = $this->fileAssets->get($assetId);
            } catch (Throwable) {
                throw new \InvalidArgumentException('product_media_asset_not_found');
            }
            if (!$asset->isReady() || $asset->isDeleted()) {
                throw new \InvalidArgumentException('product_media_asset_not_ready');
            }
            $mimeType = strtolower(trim($asset->getMimeType()));
            if (!str_starts_with($mimeType, 'video/')) {
                throw new \InvalidArgumentException('product_media_video_required');
            }

            return [
                'asset_id' => $asset->getAssetId(),
                'asset_visibility' => strtolower(trim($asset->getVisibility())),
                'mime_type' => $mimeType,
                'access_policy_json' => null,
                'scope_state' => 'explicit',
                'hidden' => !empty($row['hidden']),
                'role' => 'video',
                'combination_key' => '',
                'locale' => \Weline\Product\Service\MediaLocaleSelector::normalize(
                    (string)($row['locale'] ?? ''),
                ),
                'position' => max(0, (int)($row['position'] ?? $index)),
                'path' => 'asset://' . $asset->getAssetId(),
            ];
        }

        if ($externalRaw === '') {
            // Allow round-trip of already-normalized external video rows.
            $path = trim((string)($row['path'] ?? ''));
            $policyInput = $row['access_policy'] ?? $row['access_policy_json'] ?? null;
            $fromPolicy = $this->videoUrls->fromAccessPolicy($policyInput);
            if ($fromPolicy !== null && $path === '') {
                $path = trim((string)($fromPolicy['path'] ?? ''));
            }
            if ($path === '' || $fromPolicy === null) {
                throw new \InvalidArgumentException('product_media_video_source_required');
            }
            $normalized = $fromPolicy;
            if (($normalized['path'] ?? '') !== $path && $path !== '') {
                $normalized['path'] = $path;
            }
        } else {
            $normalized = $this->videoUrls->normalize($externalRaw);
        }

        $policy = $this->json(['video' => $normalized]);
        if (strlen($policy) > 65535) {
            throw new \InvalidArgumentException('product_media_access_policy_too_large');
        }

        return [
            'asset_id' => '',
            'asset_visibility' => 'public',
            'mime_type' => (string)$normalized['mime_type'],
            'access_policy_json' => $policy,
            'scope_state' => 'explicit',
            'hidden' => !empty($row['hidden']),
            'role' => 'video',
            'combination_key' => '',
            'locale' => \Weline\Product\Service\MediaLocaleSelector::normalize(
                (string)($row['locale'] ?? ''),
            ),
            'position' => max(0, (int)($row['position'] ?? $index)),
            'path' => (string)$normalized['path'],
        ];
    }

    private function writeAttributes(
        int $websiteId,
        int $productId,
        array $payload,
        bool $mirrorDefault = true,
    ): void
    {
        $locale = (string)($payload['locale'] ?? '');
        $storeId = (int)($payload['store_id'] ?? 0);
        $localFields = [];

        if (array_key_exists('name', $payload)) {
            $name = (string)$payload['name'];
            $this->attributes->writeTyped(
                $websiteId,
                $storeId,
                'product',
                $productId,
                'name',
                $locale,
                'string',
                $name,
                true,
            );
            if ($mirrorDefault && $storeId === 0 && $locale !== '') {
                $this->attributes->writeTyped(
                    $websiteId,
                    0,
                    'product',
                    $productId,
                    'name',
                    '',
                    'string',
                    $name,
                    true,
                );
            }
            if ($mirrorDefault || $storeId === 0) {
                $localFields['name'] = $name;
            }
        }

        foreach (['short_description', 'description', 'meta_name', 'meta_description', 'meta_keywords'] as $code) {
            if (!array_key_exists($code, $payload)) {
                continue;
            }
            $value = trim((string)$payload[$code]);
            if ($code === 'description') {
                $value = (new ProductAdminMediaPresenter($this->fileAssets))->persistDescriptionHtml($value);
            }
            $max = $code === 'description' ? 20000 : 2000;
            if (strlen($value) > $max) {
                throw new \InvalidArgumentException('product_' . $code . '_too_large');
            }
            $this->attributes->writeTyped(
                $websiteId,
                $storeId,
                'product',
                $productId,
                $code,
                $locale,
                'string',
                $value,
                false,
            );
            if ($mirrorDefault && $storeId === 0 && $locale !== '') {
                $this->attributes->writeTyped(
                    $websiteId,
                    0,
                    'product',
                    $productId,
                    $code,
                    '',
                    'string',
                    $value,
                    false,
                );
            }
            if ($mirrorDefault || $storeId === 0) {
                $localFields[$code] = $value;
            }
        }

        $rows = $payload['attributes'] ?? [];
        if (!is_array($rows)) {
            throw new \InvalidArgumentException('product_attributes_invalid');
        }
        $rows = $this->attributeMetadata->normalizeRows($rows, $productId);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('product_attribute_invalid');
            }
            $scopeState = strtolower(trim((string)($row['scope_state'] ?? 'explicit')));
            $rowStoreId = (int)($row['store_id'] ?? 0);
            $entityType = (string)($row['entity_type'] ?? 'product');
            $entityId = (int)($row['entity_id'] ?? 0);
            if ($entityId <= 0) {
                $entityId = $productId;
            }
            $code = (string)($row['attribute_code'] ?? '');
            if ($code === 'type_configuration') {
                throw new \InvalidArgumentException('product_type_configuration_reserved');
            }
            $rowLocale = (string)($row['locale'] ?? '');
            if ($scopeState === 'inherit') {
                $this->attributes->deleteOverlay(
                    $websiteId,
                    $rowStoreId,
                    $entityType,
                    $entityId,
                    $code,
                    $rowLocale,
                );
            } elseif ($scopeState === 'cleared') {
                $this->attributes->writeCleared(
                    $websiteId,
                    $rowStoreId,
                    $entityType,
                    $entityId,
                    $code,
                    $rowLocale,
                    (bool)($row['is_required'] ?? false),
                );
            } elseif ($scopeState === 'explicit') {
                $this->attributes->writeTyped(
                    $websiteId,
                    $rowStoreId,
                    $entityType,
                    $entityId,
                    $code,
                    $rowLocale,
                    (string)($row['value_type'] ?? 'string'),
                    $row['value'] ?? null,
                    (bool)($row['is_required'] ?? false),
                );
                if ($entityType === 'product'
                    && $entityId === $productId
                    && $rowStoreId === 0
                    && in_array($code, \Weline\Product\Model\Product\LocalDescription::LOCAL_FIELDS, true)
                    && is_scalar($row['value'] ?? null)
                ) {
                    $localFields[$code] = trim((string)$row['value']);
                    if ($mirrorDefault && $rowLocale !== '') {
                        $this->attributes->writeTyped(
                            $websiteId,
                            0,
                            'product',
                            $productId,
                            $code,
                            '',
                            (string)($row['value_type'] ?? 'string'),
                            $row['value'] ?? null,
                            (bool)($row['is_required'] ?? false),
                        );
                    }
                }
            } else {
                throw new \InvalidArgumentException('product_attribute_scope_state_invalid');
            }
        }

        if ($localFields !== [] && !\Weline\Product\Model\Product\LocalDescription::isSyncing()) {
            \Weline\Product\Model\Product\LocalDescription::upsertQuiet(
                $productId,
                !$mirrorDefault || $locale !== '' ? $locale : (string)($payload['local_code'] ?? ''),
                $localFields,
            );
        }

        if (array_key_exists('type_configuration', $payload)) {
            if (!is_array($payload['type_configuration'])) {
                throw new \InvalidArgumentException('product_type_configuration_invalid');
            }
            if ($payload['type_configuration'] === []) {
                return;
            }
            if (array_key_exists('axes', $payload['type_configuration'])
                || array_key_exists('combination', $payload['type_configuration'])
            ) {
                throw new \InvalidArgumentException('variant_configuration_must_use_eav');
            }
            $this->attributes->writeTyped(
                $websiteId,
                0,
                'product',
                $productId,
                'type_configuration',
                '',
                'json',
                $payload['type_configuration'],
            );
        }
    }

    /**
     * 在当前创建或保存事务内按语言增量写入文案及 EAV 属性。
     * 每组只修改对应语言，不回写默认语言；店铺覆盖不反写全局本地化表。
     *
     * @param array<string, array<string, mixed>> $translations
     */
    private function writeTranslations(int $websiteId, int $productId, mixed $translations): void
    {
        if (!is_array($translations) || ($translations !== [] && array_is_list($translations))) {
            throw new \InvalidArgumentException('product_translations_invalid');
        }
        $localizedPayloads = [];
        $allowedFields = array_fill_keys([
            ...ProductRestTranslations::FIELDS,
            'attributes',
            'store_id',
        ], true);
        foreach ($translations as $localeKey => $translation) {
            $locale = ProductRestTranslations::normalizeLocale($localeKey);
            if (array_key_exists($locale, $localizedPayloads)) {
                throw new \InvalidArgumentException('product_translation_locale_duplicate');
            }
            if (!is_array($translation) || ($translation !== [] && array_is_list($translation))) {
                throw new \InvalidArgumentException('product_translation_invalid');
            }
            $localized = array_intersect_key($translation, $allowedFields);
            $localized['locale'] = $locale;
            if (array_key_exists('attributes', $localized)) {
                if (!is_array($localized['attributes'])) {
                    throw new \InvalidArgumentException('product_attributes_invalid');
                }
                foreach ($localized['attributes'] as $index => $row) {
                    if (!is_array($row)) {
                        throw new \InvalidArgumentException('product_attribute_invalid');
                    }
                    if (array_key_exists('locale', $row)
                        && ProductRestTranslations::normalizeLocale($row['locale']) !== $locale
                    ) {
                        throw new \InvalidArgumentException('product_translation_attribute_locale_mismatch');
                    }
                    $row['locale'] = $locale;
                    if (!array_key_exists('store_id', $row)) {
                        $row['store_id'] = $localized['store_id'] ?? 0;
                    }
                    $localized['attributes'][$index] = $row;
                }
            }
            $localizedPayloads[$locale] = $localized;
        }
        foreach ($localizedPayloads as $localized) {
            $this->writeAttributes($websiteId, $productId, $localized, false);
        }
    }


    private function writePrices(int $websiteId, int $productId, array $payload): void
    {
        $offers = $this->offers->listByProductIds($websiteId, [$productId]);
        if (array_key_exists('price_minor', $payload)) {
            $currency = strtoupper(trim((string)($payload['currency'] ?? 'CNY')));
            if ($currency === '') {
                $currency = 'CNY';
            }
            $amount = (int)$payload['price_minor'];
            foreach ($offers as $offer) {
                $offerId = (int)($offer['offer_id'] ?? 0);
                if ($offerId <= 0) {
                    continue;
                }
                $this->prices->writeExplicit($websiteId, 0, $offerId, $currency, $amount);
            }
        }

        $rows = $payload['prices'] ?? [];
        if (!is_array($rows)) {
            throw new \InvalidArgumentException('product_prices_invalid');
        }
        $byUuid = [];
        foreach ($offers as $offer) {
            $byUuid[(string)($offer['global_offer_uuid'] ?? '')] = (int)($offer['offer_id'] ?? 0);
            $byUuid[(string)($offer['sku'] ?? '')] = (int)($offer['offer_id'] ?? 0);
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('product_price_invalid');
            }
            $key = (string)($row['global_offer_uuid'] ?? $row['sku'] ?? '');
            $offerId = $byUuid[$key] ?? null;
            if ($offerId === null) {
                throw new \InvalidArgumentException('product_price_offer_unknown');
            }
            $this->writePriceRow($websiteId, $offerId, $row);
        }
    }

    private function writePriceRow(int $websiteId, int $offerId, array $row): void
    {
        $storeId = (int)($row['store_id'] ?? 0);
        $currency = (string)($row['currency'] ?? 'CNY');
        $scopeState = strtolower(trim((string)($row['scope_state'] ?? 'explicit')));
        if ($scopeState === 'inherit') {
            $this->prices->deleteOverlay($websiteId, $storeId, $offerId, $currency);
        } elseif ($scopeState === 'cleared') {
            $this->prices->writeCleared($websiteId, $storeId, $offerId, $currency);
        } elseif ($scopeState === 'explicit') {
            if (!array_key_exists('amount_minor', $row)) {
                throw new \InvalidArgumentException('product_price_amount_required');
            }
            $this->prices->writeExplicit(
                $websiteId,
                $storeId,
                $offerId,
                $currency,
                (int)$row['amount_minor'],
            );
        } else {
            throw new \InvalidArgumentException('product_price_scope_state_invalid');
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<array{store_id:int,offer_id:int,on_hand_minor:int}>
     */
    private function inventoryRows(
        int $websiteId,
        string $productType,
        int $productId,
        array $payload,
    ): array {
        if (!array_key_exists('inventory', $payload)) {
            return [];
        }
        if (!is_array($payload['inventory'])) {
            throw new \InvalidArgumentException('product_inventory_rows_invalid');
        }
        if ($payload['inventory'] === []) {
            return [];
        }

        $provider = $this->providers->getByType($productType, false)
            ?? throw new \InvalidArgumentException('product_provider_unavailable');
        $providerV2 = $provider instanceof ProductProviderV2Interface
            ? $provider
            : new ProductProviderV1Adapter($provider);
        if (!$providerV2->getDefinition()->tracksInventory) {
            throw new \InvalidArgumentException('product_inventory_type_unsupported');
        }

        $selectedStoreIds = array_key_exists('store_ids', $payload)
            ? $this->selectedStoreIds($websiteId, $payload)
            : array_values(array_filter(
                $this->activeStoreIds($websiteId),
                fn(int $storeId): bool => $this->storeProducts->isSelected(
                    $websiteId,
                    $storeId,
                    $productId,
                ),
            ));
        $selectedStores = array_fill_keys($selectedStoreIds, true);
        $offersById = [];
        $offersByUuid = [];
        $offersBySku = [];
        foreach ($this->offers->listByProductIds($websiteId, [$productId]) as $offer) {
            $offerId = (int)($offer['offer_id'] ?? 0);
            $offerUuid = strtolower(trim((string)($offer['global_offer_uuid'] ?? '')));
            $sku = strtolower(trim((string)($offer['sku'] ?? '')));
            if ($offerId <= 0
                || in_array((string)($offer['status'] ?? ''), ['disabled', 'archived'], true)
            ) {
                continue;
            }
            $offersById[$offerId] = $offerId;
            if ($offerUuid !== '') {
                $offersByUuid[$offerUuid] = $offerId;
            }
            if ($sku !== '') {
                $offersBySku[$sku] = $offerId;
            }
        }

        $rows = [];
        $seen = [];
        foreach ($payload['inventory'] as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('product_inventory_row_invalid');
            }
            foreach (['reserved_minor', 'available_minor', 'stock_version', 'sellable', 'strategy'] as $field) {
                if (array_key_exists($field, $row)) {
                    throw new \InvalidArgumentException('product_inventory_readonly_field');
                }
            }
            $storeId = (int)($row['store_id'] ?? 0);
            if ($storeId < 0 || !isset($selectedStores[$storeId])) {
                throw new \InvalidArgumentException('product_inventory_store_not_selected');
            }

            $offerId = (int)($row['offer_id'] ?? 0);
            $offerUuid = strtolower(trim((string)($row['global_offer_uuid'] ?? '')));
            $sku = strtolower(trim((string)($row['sku'] ?? '')));
            $resolvedByUuid = $offerUuid === '' ? null : ($offersByUuid[$offerUuid] ?? null);
            $resolvedBySku = $sku === '' ? null : ($offersBySku[$sku] ?? null);
            if ($offerId <= 0) {
                $offerId = (int)($resolvedByUuid ?? $resolvedBySku ?? 0);
            }
            if (!isset($offersById[$offerId])
                || ($resolvedByUuid !== null && $resolvedByUuid !== $offerId)
                || ($resolvedBySku !== null && $resolvedBySku !== $offerId)
            ) {
                throw new \InvalidArgumentException('product_inventory_offer_unknown');
            }

            $rawOnHand = $row['on_hand_minor'] ?? null;
            if (is_int($rawOnHand)) {
                $onHandMinor = $rawOnHand;
            } elseif (is_string($rawOnHand) && preg_match('/^\d+$/', $rawOnHand) === 1) {
                $onHandMinor = (int)$rawOnHand;
            } else {
                throw new \InvalidArgumentException('product_inventory_on_hand_invalid');
            }
            if ($onHandMinor < 0) {
                throw new \InvalidArgumentException('product_inventory_on_hand_invalid');
            }

            $key = $storeId . ':' . $offerId;
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('product_inventory_row_duplicate');
            }
            $seen[$key] = true;
            $rows[] = [
                'store_id' => $storeId,
                'offer_id' => $offerId,
                'on_hand_minor' => $onHandMinor,
            ];
        }
        usort(
            $rows,
            static fn(array $left, array $right): int => [
                $left['store_id'],
                $left['offer_id'],
            ] <=> [
                $right['store_id'],
                $right['offer_id'],
            ],
        );
        return $rows;
    }

    /**
     * @param list<array{store_id:int,offer_id:int,on_hand_minor:int}> $rows
     */
    private function writeInventoryRows(
        ProductAdminCommand $command,
        array $rows,
        InventoryCatalogCopyCapabilityInterface $inventory,
    ): void {
        foreach ($rows as $row) {
            $scope = 'inventory:' . $row['store_id'] . ':' . $row['offer_id'];
            $idempotencyKey = 'product-admin-' . substr(
                hash('sha256', $command->requestHash . ':' . $scope),
                0,
                64,
            );
            $requestHash = hash(
                'sha256',
                $command->requestHash . ':' . $scope . ':' . $row['on_hand_minor'],
            );
            try {
                $inventory->setOnHand(
                    $command->websiteId,
                    $row['store_id'],
                    $row['offer_id'],
                    $row['on_hand_minor'],
                    $idempotencyKey,
                    $requestHash,
                );
            } catch (Throwable $exception) {
                throw new CatalogConflictException(
                    'product_inventory_write_failed',
                    (string)__('库存保存失败，商品修改已回滚'),
                    [
                        'store_id' => $row['store_id'],
                        'offer_id' => $row['offer_id'],
                    ],
                    $exception,
                );
            }
        }
    }

    private function inventory(): ?InventoryCatalogCopyCapabilityInterface
    {
        if ($this->inventoryResolved) {
            return $this->resolvedInventory;
        }
        $this->inventoryResolved = true;
        if (!class_exists(InventoryCatalogCopyCapability::class)) {
            return null;
        }
        try {
            $resolved = ObjectManager::getInstance(InventoryCatalogCopyCapability::class);
            $this->resolvedInventory = $resolved instanceof InventoryCatalogCopyCapabilityInterface
                ? $resolved
                : null;
        } catch (Throwable) {
            $this->resolvedInventory = null;
        }
        return $this->resolvedInventory;
    }

    /** @return list<int> */
    private function selectedStoreIds(int $websiteId, array $payload): array
    {
        $active = $this->activeStoreIds($websiteId);
        if (!array_key_exists('store_ids', $payload)) {
            return $active;
        }
        if (!is_array($payload['store_ids'])) {
            throw new \InvalidArgumentException('product_store_ids_invalid');
        }
        $requested = array_values(array_unique(array_map('intval', $payload['store_ids'])));
        $allowed = array_fill_keys($active, true);
        foreach ($requested as $storeId) {
            if (!isset($allowed[$storeId])) {
                throw new \InvalidArgumentException('product_store_not_active');
            }
        }
        sort($requested, SORT_NUMERIC);
        return $requested;
    }

    /** @return list<int> */
    private function activeStoreIds(int $websiteId): array
    {
        $rows = [];
        foreach ($this->storeCatalog->byWebsite($websiteId) as $store) {
            if ($store->websiteId === $websiteId
                && $store->enabled
                && $store->lifecycleStatus === 'active'
                && $store->tombstonedAt === null
            ) {
                $rows[] = $store->id;
            }
        }
        sort($rows, SORT_NUMERIC);
        return array_values(array_unique($rows));
    }

    /** @return array<string, mixed> */
    private function publishDiagnostics(ProductValidationContext $context): array
    {
        $validation = $this->publishValidator->validate($context);
        if ($context->storeIds === []) {
            $validation = $validation->merge(new ProductValidationResult(
                errors: [$this->storeSelectionDiagnostic()],
            ));
        }
        return $validation->toArray($context);
    }

    /** @param array<string, mixed> $diagnostics */
    private function publishFailureMessage(array $diagnostics): string
    {
        $errors = is_array($diagnostics['errors'] ?? null) ? $diagnostics['errors'] : [];
        $messages = [];
        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }
            $message = trim((string)($error['message'] ?? ''));
            if ($message === '' || in_array($message, $messages, true)) {
                continue;
            }
            $messages[] = $message;
            if (count($messages) >= 3) {
                break;
            }
        }
        if ($messages === []) {
            return (string)__('发布校验未通过');
        }
        $suffix = count($errors) > count($messages) ? '…' : '';

        return (string)__('发布校验未通过') . '：' . implode('；', $messages) . $suffix;
    }

    /** @return array{code:string,message:string,path:string} */
    private function storeSelectionDiagnostic(): array
    {
        return [
            'code' => 'product_publish_store_required',
            'message' => (string)__('至少选择一个活动 Store 才能发布'),
            'path' => 'stores',
        ];
    }

    private function identity(ProductAdminCommand $command): \Weline\Product\Api\Data\ProductIdentityV2
    {
        $uuid = $command->globalProductUuid
            ?? throw new \InvalidArgumentException('product_admin_product_uuid_required');
        return $this->identities->resolveProductByUuid($uuid)
            ?? throw new \InvalidArgumentException('product_v2_identity_not_found');
    }

    private function localProduct(ProductAdminCommand $command, string $uuid): Product
    {
        return $this->products->findByGlobalUuid($command->websiteId, $uuid)
            ?? throw new \InvalidArgumentException('product_website_projection_not_found');
    }

    private function identityVersion(ProductAdminCommand $command): int
    {
        if ($command->expectedVersion === null) {
            throw new \InvalidArgumentException('product_admin_expected_version_required');
        }
        return $command->expectedVersion;
    }

    private function localVersion(ProductAdminCommand $command): int
    {
        $version = $command->payload['local_version'] ?? null;
        if ($version === null || (int)$version < 0) {
            throw new \InvalidArgumentException('product_admin_local_version_required');
        }
        return (int)$version;
    }

    private function subRequestHash(string $requestHash, string $scope): string
    {
        return hash('sha256', $requestHash . ':' . $scope);
    }

    private function json(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }
}
