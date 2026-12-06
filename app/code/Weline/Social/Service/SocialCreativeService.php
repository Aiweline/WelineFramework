<?php

declare(strict_types=1);

namespace Weline\Social\Service;

use Weline\Ai\Api\AiRuntimeInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Social\Model\SocialCreativeDraft;

class SocialCreativeService
{
    /**
     * BUG-176（2026-11-29）：原场景码 media_publisher_creative_generation 从未登记
     * 适配器，generate() 无 null 回退恒抛「场景适配器不存在」——真实模式 AI 生成
     * 自上线全灭（fake_mode 吞异常走兜底文案掩盖了死因）。本服务 prompt 完全
     * 自包含（平台名单+需求直写 prompt），输出自由文本无需后处理/参数校验，
     * 适配器零增益——传 null 直通，模型走全局默认解析链。
     */
    private ?AiRuntimeInterface $aiRuntime;

    public function __construct(
        private readonly SocialPlatformRegistry $registry,
        private readonly ?ObjectManager $objectManager = null,
        ?AiRuntimeInterface $aiRuntime = null
    ) {
        $this->aiRuntime = $aiRuntime;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function generateCreative(array $params): array
    {
        $prompt = \trim((string)($params['prompt'] ?? ''));
        if ($prompt === '') {
            $prompt = (string)__('发布 Weline_Social fake 模式浏览器验证内容。');
        }
        $contentKind = $this->resolveContentKind($params);
        $assets = $this->normalizeAssets($params);
        $platformCodes = \array_values(\array_filter(\array_map('strval', (array)($params['platforms'] ?? ['fake_browser']))));
        $fakeMode = (bool)($params['fake_mode'] ?? false);
        $useAi = (bool)($params['use_ai'] ?? !$fakeMode);
        $content = '';

        if ($useAi) {
            try {
                $content = $this->aiRuntime()->generate(
                    $this->buildPrompt($prompt, $platformCodes),
                    null,
                    null,
                    null,
                    ['platforms' => $platformCodes, 'fake_mode' => $fakeMode],
                    null,
                    true
                );
            } catch (\Throwable $throwable) {
                if (!$fakeMode) {
                    throw $throwable;
                }
                // BUG-176：fake 模式吞异常走兜底文案可容忍，但病因必须留痕——
                // 静默吞掉曾让「场景未登记」存活全周期不可见。
                error_log('[SocialCreativeService::generateCreative] AI 生成失败转入兜底：' . $throwable->getMessage());
            }
        }

        if (\trim($content) === '') {
            $content = $this->buildDeterministicCreative($prompt);
        }

        $variants = $this->buildVariants($content, $platformCodes);
        $now = \date('Y-m-d H:i:s');
        $draft = $this->newDraft();
        $draft->setData(SocialCreativeDraft::schema_fields_TITLE, (string)($params['title'] ?? __('融媒体创意草稿')))
            ->setData(SocialCreativeDraft::schema_fields_PROMPT, $prompt)
            ->setData(SocialCreativeDraft::schema_fields_CONTENT, $content)
            ->setData(SocialCreativeDraft::schema_fields_STATUS, SocialCreativeDraft::STATUS_READY)
            ->setData(SocialCreativeDraft::schema_fields_CREATED_AT, $now)
            ->setData(SocialCreativeDraft::schema_fields_UPDATED_AT, $now)
            ->setVariants($variants)
            ->setAssets($assets)
            ->save();

        return [
            'success' => true,
            'draft' => $draft->toArrayData(),
        ];
    }

    public function resolveContentKind(array $params): string
    {
        $kind = \strtolower(\trim((string)($params['content_kind'] ?? 'text')));
        if ($kind === '') {
            $kind = 'text';
        }
        if (!\in_array($kind, ['text', 'image'], true)) {
            throw new \InvalidArgumentException('unsupported_content_kind: ' . $kind);
        }

        return $kind;
    }

    public function normalizeAssets(array $params): array
    {
        $kind = $this->resolveContentKind($params);
        $raw = \is_array($params['assets'] ?? null) ? $params['assets'] : [];
        if ($raw === [] && \in_array($kind, ['image', 'video'], true)) {
            throw new \InvalidArgumentException('missing_media');
        }

        $assets = [];
        foreach ($raw as $item) {
            if (\is_scalar($item)) {
                $assets[] = [
                    'asset_id' => (int)$item,
                    'kind' => $kind,
                    'path' => '',
                    'checksum' => '',
                ];
                continue;
            }
            $data = \is_array($item) ? $item : [];
            $assets[] = [
                'asset_id' => (int)($data['asset_id'] ?? 0),
                'kind' => (string)($data['kind'] ?? $kind),
                'path' => (string)($data['path'] ?? ''),
                'checksum' => (string)($data['checksum'] ?? ''),
            ];
        }

        return \array_values($assets);
    }

    public function getDraft(int $draftId): ?SocialCreativeDraft
    {
        if ($draftId <= 0) {
            return null;
        }
        $draft = $this->newDraft();
        $draft->load($draftId);

        return $draft->getId() ? $draft : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecentDrafts(int $limit = 10): array
    {
        $rows = $this->newDraft()->reset()
            ->order(SocialCreativeDraft::schema_fields_ID, 'DESC')
            ->limit(\max(1, \min(50, $limit)))
            ->select()
            ->fetch();
        // 下方用 instanceof 过滤并调用 toArrayData()，必须对象化。
        $items = \is_object($rows) && \method_exists($rows, 'toModels') ? $rows->toModels() : $rows;
        if (!\is_array($items)) {
            return [];
        }

        $drafts = [];
        foreach ($items as $item) {
            if ($item instanceof SocialCreativeDraft) {
                $drafts[] = $item->toArrayData();
            } elseif (\is_array($item)) {
                $drafts[] = $item;
            }
        }

        return $drafts;
    }

    private function buildPrompt(string $prompt, array $platformCodes): string
    {
        return (string)__('请为以下平台生成一份统一融媒体发布创意，并输出适合多平台复用的中文稿件：%{1}。需求：%{2}', [
            \implode(', ', $platformCodes),
            $prompt,
        ]);
    }

    private function buildDeterministicCreative(string $prompt): string
    {
        return (string)__('Weline_Social fake 模式发布验证：%{1}', [$prompt]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildVariants(string $content, array $platformCodes): array
    {
        $variants = [];
        foreach ($platformCodes as $platformCode) {
            $provider = $this->registry->getProvider($platformCode);
            $definition = $provider ? $provider->getDefinition() : ['title' => $platformCode];
            $variants[$platformCode] = [
                'platform_code' => $platformCode,
                'platform_title' => (string)($definition['title'] ?? $platformCode),
                'content' => $content,
                'content_types' => \array_values((array)($definition['content_types'] ?? ['text'])),
            ];
        }

        return $variants;
    }

    private function newDraft(): SocialCreativeDraft
    {
        return $this->objectManager()->getInstance(SocialCreativeDraft::class);
    }

    private function objectManager(): ObjectManager
    {
        return $this->objectManager ?? ObjectManager::getInstance();
    }

    private function aiRuntime(): AiRuntimeInterface
    {
        if ($this->aiRuntime instanceof AiRuntimeInterface) {
            return $this->aiRuntime;
        }

        $runtime = $this->objectManager()->getInstance(AiRuntimeInterface::class);
        if (!$runtime instanceof AiRuntimeInterface) {
            throw new \RuntimeException('ai_runtime_provider_unavailable');
        }

        return $this->aiRuntime = $runtime;
    }
}
