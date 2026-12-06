<?php
declare(strict_types=1);

namespace Weline\Ai\Service;

use Weline\Ai\Api\ModelCatalogInterface;
use Weline\Ai\Model\AiModel;

/**
 * 基于 ai_model 表的只读模型目录：仅活动 + text2text，按 supplier 分组。
 */
final class ModelCatalogService implements ModelCatalogInterface
{
    /** @var array<string, array{code:string,name:string,supplier:string,label:string,is_default:bool}>|null */
    private ?array $flatIndex = null;

    public function __construct(
        private readonly AiService $aiService,
    ) {
    }

    public function listChatModelGroups(): array
    {
        $models = $this->aiService->listModels(AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT);

        /** @var array<string, array{code:string,label:string,models:list<array{code:string,name:string,is_default:bool}>}> $groups */
        $groups = [];
        foreach ($models as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $code = \trim((string)($item['model_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $supplier = \trim((string)($item['supplier'] ?? ''));
            if ($supplier === '') {
                $supplier = 'unknown';
            }
            if (!isset($groups[$supplier])) {
                $groups[$supplier] = [
                    'code' => $supplier,
                    'label' => $this->supplierLabel($supplier),
                    'models' => [],
                ];
            }
            $groups[$supplier]['models'][] = [
                'code' => $code,
                'name' => \trim((string)($item['name'] ?? '')) !== ''
                    ? \trim((string)$item['name'])
                    : $code,
                'is_default' => !empty($item['is_default']),
            ];
        }

        $suppliers = \array_values($groups);
        \usort($suppliers, static function (array $a, array $b): int {
            return \strcasecmp((string)$a['label'], (string)$b['label']);
        });
        foreach ($suppliers as &$group) {
            \usort($group['models'], static function (array $a, array $b): int {
                if ($a['is_default'] !== $b['is_default']) {
                    return $a['is_default'] ? -1 : 1;
                }
                return \strcasecmp((string)$a['code'], (string)$b['code']);
            });
        }
        unset($group);

        return ['suppliers' => $suppliers];
    }

    public function findChatModel(string $modelCode): ?array
    {
        $modelCode = \trim($modelCode);
        if ($modelCode === '') {
            return null;
        }
        $index = $this->buildFlatIndex();
        return $index[$modelCode] ?? null;
    }

    public function isSelectableChatModel(string $modelCode): bool
    {
        return $this->findChatModel($modelCode) !== null;
    }

    /**
     * @return array<string, array{code:string,name:string,supplier:string,label:string,is_default:bool}>
     */
    private function buildFlatIndex(): array
    {
        if ($this->flatIndex !== null) {
            return $this->flatIndex;
        }

        $index = [];
        foreach ($this->listChatModelGroups()['suppliers'] as $supplier) {
            $supplierCode = (string)($supplier['code'] ?? '');
            $supplierLabel = (string)($supplier['label'] ?? $supplierCode);
            foreach (($supplier['models'] ?? []) as $model) {
                $code = (string)($model['code'] ?? '');
                if ($code === '' || isset($index[$code])) {
                    continue;
                }
                $index[$code] = [
                    'code' => $code,
                    'name' => (string)($model['name'] ?? $code),
                    'supplier' => $supplierCode,
                    'label' => $supplierLabel . ' / ' . (string)($model['name'] ?? $code),
                    'is_default' => !empty($model['is_default']),
                ];
            }
        }

        return $this->flatIndex = $index;
    }

    private function supplierLabel(string $supplier): string
    {
        $label = \ucwords(\str_replace(['_', '-'], ' ', $supplier));
        return $label !== '' ? $label : $supplier;
    }
}
