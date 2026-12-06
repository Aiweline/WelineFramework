<?php
declare(strict_types=1);

namespace Weline\Websites\Service\AiWorkbench;

use Weline\Ai\Api\ModelCatalogInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;

/**
 * 建站工作台模型选项：可选解析 Weline_Ai 模型目录，读写会话 scope 中的
 * ai_model_code，并把模型码归一化为「空串=跟随系统默认」。
 *
 * Weline_Ai 未启用/未提供目录时全部能力静默降级为空目录，业务流程不受影响。
 */
final class AiModelOptionService
{
    public const SCOPE_KEY = 'ai_model_code';

    private ?ModelCatalogInterface $catalog = null;
    private bool $catalogResolved = false;

    public function __construct(
        private readonly RuntimeProviderResolver $runtimeProviderResolver,
    ) {
    }

    /**
     * @return array{available:bool, suppliers:list<array<string,mixed>>, current:array<string,mixed>|null}
     */
    public function catalogPayload(?string $currentCode = null): array
    {
        $catalog = $this->catalog();
        if ($catalog === null) {
            return ['available' => false, 'suppliers' => [], 'current' => null];
        }

        $current = null;
        $normalized = $this->normalizeCode($currentCode);
        if ($normalized !== '') {
            $current = $catalog->findChatModel($normalized);
        }

        return [
            'available' => true,
            'suppliers' => $catalog->listChatModelGroups()['suppliers'] ?? [],
            'current' => $current,
        ];
    }

    /**
     * 归一化外部传入的模型码；非法/不存在的码回退为空串（跟随系统默认）。
     */
    public function normalizeCode(mixed $raw): string
    {
        $code = \is_scalar($raw) ? \trim((string)$raw) : '';
        if ($code === '') {
            return '';
        }
        $catalog = $this->catalog();
        if ($catalog === null) {
            // 目录不可用时仍放行非空码，由 AiService::selectModel 兜底校验。
            return $code;
        }
        return $catalog->isSelectableChatModel($code) ? $code : '';
    }

    public function readFromScope(array $scope): string
    {
        return $this->normalizeCode($scope[self::SCOPE_KEY] ?? null);
    }

    /**
     * @param array<string,mixed> $scope
     * @return array<string,mixed>
     */
    public function applyToScope(array $scope, string $modelCode): array
    {
        $normalized = $this->normalizeCode($modelCode);
        if ($normalized === '') {
            unset($scope[self::SCOPE_KEY]);
        } else {
            $scope[self::SCOPE_KEY] = $normalized;
        }
        return $scope;
    }

    public function labelFor(?string $modelCode): string
    {
        $code = $this->normalizeCode($modelCode);
        if ($code === '') {
            return '';
        }
        $catalog = $this->catalog();
        if ($catalog === null) {
            return $code;
        }
        $found = $catalog->findChatModel($code);
        return (string)($found['label'] ?? $found['name'] ?? $code);
    }

    private function catalog(): ?ModelCatalogInterface
    {
        if (!$this->catalogResolved) {
            $resolved = $this->runtimeProviderResolver->resolve(ModelCatalogInterface::class);
            $this->catalog = $resolved instanceof ModelCatalogInterface ? $resolved : null;
            $this->catalogResolved = true;
        }
        return $this->catalog;
    }
}
