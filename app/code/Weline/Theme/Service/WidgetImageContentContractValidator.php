<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\App\Env;
use Weline\Theme\Api\Layout\LayoutContentValidatorInterface;
use Weline\Widget\Service\WidgetConfigService;

/** Enforces typed FileAsset references for all newly published widget image fields. */
final class WidgetImageContentContractValidator implements LayoutContentValidatorInterface
{
    private const IMAGE_TYPES = ['image', 'media_image', 'file_image'];
    private const RESERVED_COMPANION_SUFFIXES = [
        '_file_html',
        '_file_usage',
        '_file_alt',
        '_file_asset_id',
    ];
    /** Hard-cut aliases: old registered code → current placeable code. */
    private const LEGACY_WIDGET_CODE_ALIASES = [
        'footer-help-center-link' => 'footer-faq-link',
    ];
    private const MAX_NODES = 10000;
    private const MAX_DEPTH = 64;

    public function __construct(
        private readonly WidgetConfigService $widgetConfig,
        private readonly ThemePlaceableRegistry $placeables,
        private readonly LayoutValueHydrationRegistry $valueHydrators,
    ) {
    }

    public function validate(array $layoutData, array $context): void
    {
        $nodes = 0;
        foreach ($layoutData as $areaData) {
            if (!is_array($areaData)) {
                continue;
            }
            // ThemeLayoutService::saveLayout receives area => widget-list,
            // while published snapshots expose area => ['widgets' => list].
            // Validate both representations at the persistence boundary.
            $widgets = array_is_list($areaData)
                ? $areaData
                : (is_array($areaData['widgets'] ?? null) ? $areaData['widgets'] : []);
            foreach ($widgets as $widget) {
                if (!is_array($widget)) {
                    continue;
                }
                $config = is_array($widget['config'] ?? null) ? $widget['config'] : [];
                // 没有 module/code 的放置行不可能对应任何部件定义，写入侧按 module+code 落库
                // 也会直接忽略它。历史布局里残留这种行时，抛错会把整个编辑器锁死
                // （实测：一份旧草稿就能让保存/发布全部失败），因此跳过并留痕。
                $ghost = trim((string)($widget['widget_module'] ?? '')) === ''
                    && trim((string)($widget['widget_code'] ?? '')) === '';
                if ($ghost) {
                    continue;
                }
                // 来源模块被禁用/卸载时校验器查不到部件定义，抛错会把整个编辑器锁死
                // （实测：Weline_StoreMusic 被禁用后，其 required default_injections 残留行
                // 让任意无关部件的保存/发布全部失败）。此类行本就是禁用模块的惰性残留，
                // 与幽灵行同理跳过并留痕，运营侧可在编辑器中可视化卸载清行；
                // 模块重新启用后定义恢复即回到严格校验。
                $sourceModule = trim((string)($widget['widget_module'] ?? ''));
                if ($sourceModule !== '' && !Env::getInstance()->getModuleStatus($sourceModule)) {
                    continue;
                }
                $this->assertNoDynamicImageMarkup($config, 0, $nodes);
                $definitions = $this->definitions($widget, $context);
                foreach ($definitions as $key => $definition) {
                    if (!is_array($definition) || !array_key_exists($key, $config)) {
                        continue;
                    }
                    $this->validateValue($config[$key], $definition, '$.config.' . $key, 0, $nodes);
                }
            }
        }
    }

    /** @param array<string,mixed> $widget @param array<string,mixed> $context @return array<string,mixed> */
    private function definitions(array $widget, array $context = []): array
    {
        $module = trim((string)($widget['widget_module'] ?? ''));
        $rawCode = trim((string)($widget['widget_code'] ?? ''));
        $code = self::LEGACY_WIDGET_CODE_ALIASES[$rawCode] ?? $rawCode;
        $type = trim((string)($widget['widget_type'] ?? ''));
        if ($module === '' || $code === '') {
            throw new \RuntimeException((string)__('主题布局包含缺少身份的部件，禁止保存或发布。'));
        }

        $registryArea = $this->resolveWidgetRegistryArea($widget, $context);
        $candidateAreas = array_values(array_unique([
            $registryArea,
            $registryArea === 'frontend' ? 'backend' : 'frontend',
        ]));

        foreach ($candidateAreas as $area) {
            $definitions = $this->widgetConfig->getParamDefinitions($module, $code, $area);
            if ($definitions !== []) {
                return $definitions;
            }
            $definition = $this->placeables->find($module, $type, $code, null, $area);
            if ($definition !== null) {
                return $definition->params ?: $definition->configSchema;
            }
        }

        throw new \RuntimeException((string)__('主题部件 %{1} 未注册，禁止保存或发布。', [
            $module . '::' . $type . '::' . $rawCode,
        ]));
    }

    /**
     * @param array<string,mixed> $widget
     * @param array<string,mixed> $context
     */
    private function resolveWidgetRegistryArea(array $widget, array $context): string
    {
        $pageType = trim((string)($context['page_type'] ?? $widget['page_type'] ?? ''));
        $layoutArea = trim((string)($context['layout_area'] ?? ''));
        $targetType = trim((string)($context['target_type'] ?? $widget['target_type'] ?? ''));

        if ($pageType === 'dashboard'
            || (string)($widget['page_type'] ?? '') === 'dashboard'
            || $targetType === 'website') {
            return 'backend';
        }

        return $layoutArea === 'backend' ? 'backend' : 'frontend';
    }

    /** @param array<string,mixed> $definition */
    private function validateValue(
        mixed $value,
        array $definition,
        string $path,
        int $depth,
        int &$nodes,
    ): void
    {
        $this->guardTraversal($depth, $nodes);
        $type = strtolower(trim((string)(
            $definition['ui_type'] ?? $definition['input'] ?? $definition['type'] ?? 'string'
        )));
        if (in_array($type, self::IMAGE_TYPES, true)) {
            if ($value === null || $value === '') {
                return;
            }
            // media_image 也可承载音频/文件路径选曲（usage=0 / kind=audio|file），不强制 file-image。
            if ($this->allowsNonImageMediaPath($definition)) {
                return;
            }
            $node = $this->normalizeFileImageNode($value);
            if ($node === null) {
                throw new \RuntimeException((string)__('图片字段 %{1} 仍是旧 URL；请从媒体库重新选择资源后再发布。', [$path]));
            }
            if (!$this->valueHydrators->supports($node)) {
                throw new \RuntimeException((string)__('图片字段 %{1} 缺少可用的 file-image 运行时适配器。', [$path]));
            }
            return;
        }

        if (($type === 'array' || $type === 'list' || $type === 'nav_tree')
            && is_array($definition['item_schema'] ?? null)
        ) {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($value)) {
                return;
            }
            foreach ($value as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }
                // Drop nested list junk (e.g. slides:[[]]) — nothing to validate.
                if ($item !== [] && array_is_list($item)) {
                    continue;
                }
                foreach ($definition['item_schema'] as $field => $fieldDefinition) {
                    if (is_array($fieldDefinition) && array_key_exists($field, $item)) {
                        $this->validateValue(
                            $item[$field],
                            $fieldDefinition,
                            $path . '[' . $index . '].' . $field,
                            $depth + 1,
                            $nodes,
                        );
                    }
                }
                // Nested nav_tree children reuse the same item_schema.
                if ($type === 'nav_tree' && is_array($item['children'] ?? null)) {
                    $this->validateValue(
                        $item['children'],
                        $definition,
                        $path . '[' . $index . '].children',
                        $depth + 1,
                        $nodes,
                    );
                }
            }
        }
    }

    /**
     * media_image 在音频/文件选曲场景下允许路径字符串（非 file-image）。
     *
     * @param array<string,mixed> $definition
     */
    private function allowsNonImageMediaPath(array $definition): bool
    {
        $options = is_array($definition['media_options'] ?? null) ? $definition['media_options'] : [];
        $kind = strtolower(trim((string)($options['kind'] ?? '')));
        if (in_array($kind, ['audio', 'file', 'video'], true)) {
            return true;
        }
        $usage = $options['usage'] ?? null;
        if ($usage === 0 || $usage === '0' || $usage === false) {
            return true;
        }
        $valueMode = strtolower(trim((string)($options['value_mode'] ?? '')));
        return $valueMode === 'path' || $valueMode === 'url';
    }

    /** @return array{type:string,usage:array<string,mixed>}|null */
    private function normalizeFileImageNode(mixed $value): ?array
    {
        // Typed layout values must remain structural arrays all the way to the
        // shared validator and runtime hydrator. Accepting an embedded JSON
        // string here would let publication skip FileAsset validation and the
        // derived reference index because those walkers intentionally recurse
        // through typed arrays only.
        if (!is_array($value)
            || ($value['type'] ?? null) !== 'file-image'
            || !is_array($value['usage'] ?? null)
        ) {
            return null;
        }
        return ['type' => 'file-image', 'usage' => $value['usage']];
    }

    /** @param array<string|int,mixed> $value */
    private function assertNoDynamicImageMarkup(array $value, int $depth, int &$nodes): void
    {
        $this->guardTraversal($depth, $nodes);
        if (($value['type'] ?? null) === 'file-image') {
            $node = $this->normalizeFileImageNode($value);
            if ($node === null) {
                throw new \RuntimeException((string)__('file-image 节点缺少类型化 usage。'));
            }
            if (!$this->valueHydrators->supports($node)) {
                throw new \RuntimeException((string)__('file-image 节点缺少可用的运行时适配器。'));
            }
        }
        foreach ($value as $key => $child) {
            if (is_string($key) && $this->isReservedCompanionKey($key)) {
                throw new \RuntimeException((string)__('布局内容不得持久化运行时图片伴生字段：%{1}', [$key]));
            }
            if (is_array($child)) {
                $this->assertNoDynamicImageMarkup($child, $depth + 1, $nodes);
            } elseif (is_string($child) && preg_match('/<img\b[^>]*\bsrc\s*=/i', $child) === 1) {
                throw new \RuntimeException((string)__('动态 <img src> 内容禁止保存，请改用 file-image 类型节点。'));
            }
        }
    }

    private function isReservedCompanionKey(string $key): bool
    {
        foreach (self::RESERVED_COMPANION_SUFFIXES as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }
        return false;
    }

    private function guardTraversal(int $depth, int &$nodes): void
    {
        if (++$nodes > self::MAX_NODES || $depth > self::MAX_DEPTH) {
            throw new \RuntimeException((string)__('主题布局图片内容超过校验上限。'));
        }
    }
}
