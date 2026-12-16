<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\View;

use Weline\Framework\App\Debug;
use Weline\Framework\Compilation\CompiledExtensionRegistry;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Framework\Taglib\CompileTimeStaticMirror;
use Weline\Framework\View\Block\Csrf;
use Weline\Framework\View\Exception\TemplateException;

// 优化组件
use Weline\Framework\View\Taglib\Parser\PhpExtractor;
use Weline\Framework\View\Taglib\Parser\Tokenizer;
use Weline\Framework\View\Taglib\Parser\AstBuilder;
use Weline\Framework\View\Taglib\Compiler\CompilePipeline;
use Weline\Framework\View\Taglib\Compiler\NodeCompiler;
use Weline\Framework\View\Taglib\Compiler\StageResolver;
use Weline\Framework\View\Taglib\Compiler\Pass\StageResolutionPass;
use Weline\Framework\View\Taglib\Compiler\Pass\ConstantFoldingPass;
use Weline\Framework\View\Taglib\Compiler\Pass\DeadCodeEliminationPass;
use Weline\Framework\View\Taglib\Compiler\Pass\HeadAssetOrderPass;
use Weline\Framework\View\Taglib\Compiler\Pass\InlineOptimizationPass;
use Weline\Framework\View\Taglib\Generator\CodeGenerator;
use Weline\Framework\View\Taglib\Cache\MultiLevelCache;
use Weline\Framework\View\Taglib\Registry\TagRegistry;
use Weline\Framework\View\Taglib\Registry\TagDefinition;
use Weline\Framework\View\Taglib\Runtime\RuntimeTag;
use Weline\Framework\View\Taglib\Debug\SourceMap;
use Weline\Framework\View\Taglib\Ast\TagNode as AstTagNode;
use Weline\Framework\View\Taglib\Ast\AttrNode as AstAttrNode;
use Weline\Framework\View\Taglib\Ast\TextNode as AstTextNode;
use Weline\Framework\View\Taglib\Ast\PhpNode as AstPhpNode;
use Weline\Framework\View\Taglib\Ast\ProgramNode as AstProgramNode;
use Weline\Framework\View\Taglib\Ast\PhpPlaceholder as AstPhpPlaceholder;

class Taglib
{
    /**
     * Bumped when compiled Taglib output shape changes (e.g. form body capture).
     * Embedded into Template compile hash so view/tpl cannot keep stale PHP.
     */
    public const COMPILER_GENERATION = '20261120-compile-scope-v14-lang-free';

    /** 回调 `$config` 中的渲染阶段键；只有 {@see renderRuntimeTag()} 会写入 runtime。 */
    public const RENDER_PHASE_KEY = 'render_phase';
    public const RENDER_PHASE_RUNTIME = 'runtime';

    /**
     * 回调 `$config` 中携带本次编译的 PhpExtractor。
     * 属性导出只认它——占位符映射不挂在单例上，也不跨编译复用。
     */
    private const COMPILE_EXTRACTOR_KEY = '__compile_php_extractor';

    // PHP 标签常量，避免在回调函数中重复定义
    private const PHP_OPEN_TAG = '<' . '?';
    private const PHP_CLOSE_TAG = '?' . '>';
    private const PHP_ECHO_TAG = '<' . '?' . '=';
    
    private const STAGE_COMPILE_TIME = 'COMPILE_TIME';
    private const STAGE_RUNTIME = 'RUNTIME';
    private const HTML_VOID_TAGS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img',
        'input', 'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];
    
    // ====== 优化组件 ======

    /**
     * 编译管道（只保存 pass 列表，无单次编译状态；供 addCompilePass()/统计复用）
     */
    private ?CompilePipeline $pipeline = null;
    
    /**
     * 多级缓存
     */
    private ?MultiLevelCache $cache = null;
    
    /**
     * 标签注册表
     */
    private ?TagRegistry $tagRegistry = null;
    
    /**
     * 阶段解析器
     */
    private ?StageResolver $stageResolver = null;
    
    /**
     * 运行期标签渲染器
     */
    private ?RuntimeTag $runtimeTag = null;
    
    /**
     * 源码映射（调试模式下使用）
     */
    private ?SourceMap $sourceMap = null;
    
    /**
     * 编译统计
     */
    private int $compilations = 0;
    private int $cacheHits = 0;
    
    /**
     * 调试模式
     */
    private bool $debug = false;
    
    // ====== 原有缓存 ======
    
    /**
     * 进程热缓存：变量解析结果（纯函数，跨请求可复用；配置变更时 invalidateProcessCaches）
     */
    private static array $varParserCache = [];

    /** @var \WeakMap<\Fiber, int>|null */
    private static ?\WeakMap $fiberCompileDepth = null;

    private static function currentFiber(): ?\Fiber
    {
        if (!class_exists(\Weline\Framework\Runtime\Runtime::class)) {
            return null;
        }

        if (!\Weline\Framework\Runtime\Runtime::isPersistent()) {
            return null;
        }

        return \Fiber::getCurrent();
    }

    private static function getCompileDepthValue(): int
    {
        $fiber = self::currentFiber();
        if ($fiber === null) {
            return self::$compileDepth;
        }

        return self::$fiberCompileDepth[$fiber] ?? 0;
    }

    private static function setCompileDepthValue(int $depth): void
    {
        $fiber = self::currentFiber();
        if ($fiber === null) {
            self::$compileDepth = $depth;
            return;
        }

        self::$fiberCompileDepth ??= FiberTeardown::registerStore(new \WeakMap());
        self::$fiberCompileDepth[$fiber] = $depth;
    }

    /**
     * Process-hot tag config (built-in + generated/taglibs.php). Not request-scoped —
     * shared across Fibers; invalidated only via {@see invalidateProcessCaches()}.
     */
    private static function getCachedTagsValue(): ?array
    {
        return self::$cachedTags;
    }

    private static function setCachedTagsValue(?array $tags): void
    {
        self::$cachedTags = $tags;
    }
    
    // ====== 懒加载获取器 ======
    
    /**
     * 获取编译管道
     * 
     * 默认包含四个优化通道（按文档约定优先级）：
     * - StageResolutionPass (优先级 0-10) - 预处理：解析标签阶段
     * - ConstantFoldingPass (优先级 10-30) - 常量折叠
     * - DeadCodeEliminationPass (优先级 30-50) - 死代码消除
     * - InlineOptimizationPass (优先级 50-70) - 内联优化
     *
     * 管道只保存 pass 列表（process() 无内部游标），可以安全地跨编译复用；
     * 单次编译的 extractor/tokenizer/AST/generator 一律在 compile() 栈上。
     */
    private function getCompilePipeline(): CompilePipeline
    {
        if ($this->pipeline === null) {
            $this->pipeline = $this->newCompilePipeline();
        }
        return $this->pipeline;
    }

    private function newCompilePipeline(): CompilePipeline
    {
        $pipeline = new CompilePipeline();
        $pipeline->addPass(new StageResolutionPass($this->getStageResolver()));
        $pipeline->addPass(new ConstantFoldingPass());
        $pipeline->addPass(new DeadCodeEliminationPass());
        $pipeline->addPass(new HeadAssetOrderPass());
        $pipeline->addPass(new InlineOptimizationPass());

        return $pipeline;
    }

    /**
     * 获取多级缓存
     */
    private function getCache(): MultiLevelCache
    {
        if ($this->cache === null) {
            $this->cache = new MultiLevelCache();
        }
        return $this->cache;
    }
    
    /**
     * 获取标签注册表
     */
    private function getTagRegistry(): TagRegistry
    {
        if ($this->tagRegistry === null) {
            $this->tagRegistry = new TagRegistry();
        }
        return $this->tagRegistry;
    }
    
    /**
     * 获取阶段解析器
     */
    private function getStageResolver(): StageResolver
    {
        if ($this->stageResolver === null) {
            $this->stageResolver = new StageResolver($this->getTagRegistry());
        }
        return $this->stageResolver;
    }
    
    /**
     * 获取运行期标签渲染器
     */
    private function getRuntimeTag(): RuntimeTag
    {
        if ($this->runtimeTag === null) {
            $this->runtimeTag = new RuntimeTag();
        }
        return $this->runtimeTag;
    }
    
    /**
     * 获取源码映射
     */
    public function getSourceMap(): ?SourceMap
    {
        return $this->sourceMap;
    }
    
    // ====== 核心编译方法（v2 API）======

    /**
     * 内联标签预展开（阶段 0）
     *
     * 在 PHP 提取之前对全文做一次扫描，把 @tagname(...) / @tagname{...} 形式的内联标签
     * 替换为对应的 PHP 代码。这样后续 Tokenizer/AST 不再需要处理「属性里的 @」等边界情况。
     *
     * @param string $content 原始模板内容
     * @param Template $template 模板对象
     * @param string $fileName 文件名
     * @return string 展开后的内容（内联标签已替换为 PHP）
     */
    /**
     * 迁移期只读桥：v3 的 PHP Fragment 需要与旧链一样，在 PHP 块/字符串内展开内联标签。
     * P6 删除旧编译器时，用 v3 原生实现替换。
     */
    public function expandInlineTagsForCompiler(string $content, Template $template, string $fileName = ''): string
    {
        return $this->expandInlineTags($content, $template, $fileName);
    }

    private function expandInlineTags(string $content, Template &$template, string $fileName): string
    {
        // 快速路径：无 @ 则无内联标签
        if (!str_contains($content, '@')) {
            return $content;
        }

        $tags = $this->getTags($template, $fileName, $content);
        $len = strlen($content);
        $offset = 0;

        while ($offset < $len) {
            $pos = strpos($content, '@', $offset);
            if ($pos === false) {
                break;
            }

            // 尝试解析内联标签
            $token = $this->tryParseInlineTagToken($content, $pos, 1, 1);
            if ($token === null) {
                // 不是有效内联标签，跳过这个 @
                $offset = $pos + 1;
                continue;
            }

            $name = $token->meta['name'] ?? '';
            $tagKey = $token->meta['inlineKey'] ?? '@tag()';
            $value = $token->meta['value'] ?? '';
            $raw = $token->meta['raw'] ?? $token->value;

            // 查找 tag 配置（支持 w: 前缀别名）
            $tagConfig = $tags[$name] ?? $tags['w:' . $name] ?? null;
            if ($tagConfig === null || !isset($tagConfig['callback'])) {
                // 该标签无回调或不存在，跳过
                $offset = $pos + strlen($raw);
                continue;
            }

            // 构造回调参数，与现有 callback 签名一致：($tag_key, $config, $tag_data, $attributes)
            $tagData = [$raw, $value, ''];
            $callback = $tagConfig['callback'];

            try {
                $replacement = $callback($tagKey, $tagConfig, $tagData, [], $template);
            } catch (\Throwable $e) {
                if ($e instanceof \Weline\Framework\Runtime\RequestExitException) {
                    // Request exit / Worker cancellation is control flow, not a
                    // best-effort tag failure: keep unwinding the request Fiber.
                    throw $e;
                }
                // 回调异常时保留原文不替换，继续扫描
                $offset = $pos + strlen($raw);
                continue;
            }

            if (!is_string($replacement)) {
                $offset = $pos + strlen($raw);
                continue;
            }

            $normalizedInline = \strtolower(\ltrim((string)$name, 'w:'));
            if (($normalizedInline === 'lang' || $normalizedInline === 'trans')
                && !$this->isOffsetInsidePhp($content, $pos)
            ) {
                [$pos, $raw, $replacement] = $this->adjustLangInlineAttributeContext(
                    $content,
                    $pos,
                    (string)$raw,
                    (string)$replacement
                );
            }

            // @lang/@trans/@url 族：PHP 语境须 var_export 安全
            [$pos, $raw, $replacement] = $this->adjustBakedStaticInlineReplacement(
                $content,
                $pos,
                (string) $raw,
                $replacement,
                (string) $name
            );

            // 替换原文中的 @tag{...} 为生成的 PHP 代码
            $content = substr($content, 0, $pos) . $replacement . substr($content, $pos + strlen($raw));
            $len = strlen($content);
            // 跳过替换后的内容（替换结果可能含 PHP 标签，不应再被当成 @ 扫描）
            $offset = $pos + strlen($replacement);
        }

        return $content;
    }

    /**
     * title="@lang(词)" → attribute emit(true)，保留成对引号。
     * 引号必须保留：InlinePhraseMarker::emit 无论 true/false 都只返回裸文本
     * （HTML-safe marker 协议），吞引号会让含空格的译文变成裸属性值被截断
     * （placeholder=Please enter… 只剩首词）。JS 字符串同理保留引号。
     *
     * @return array{0:int,1:string,2:string}
     */
    private function adjustLangInlineAttributeContext(
        string $content,
        int $pos,
        string $raw,
        string $replacement
    ): array {
        $rawLen = \strlen($raw);
        $before = $pos > 0 ? $content[$pos - 1] : '';
        $afterPos = $pos + $rawLen;
        $after = $afterPos < \strlen($content) ? $content[$afterPos] : '';
        if (!(($before === '"' && $after === '"') || ($before === "'" && $after === "'"))) {
            return [$pos, $raw, $replacement];
        }
        // Switch emit(..., false) → emit(..., true) when present.
        $replacement = \preg_replace(
            '/InlinePhraseMarker::emit\((.+),\s*false\)/',
            'InlinePhraseMarker::emit($1, true)',
            $replacement,
            1
        ) ?? $replacement;
        // Bare short-echo __() → attribute emit when I18n marker unavailable.
        $open = self::PHP_OPEN_TAG;
        $close = self::PHP_CLOSE_TAG;
        if (!\str_contains($replacement, 'InlinePhraseMarker::emit')
            && \preg_match('/^' . \preg_quote($open, '/') . '=__\((.+)\)' . \preg_quote($close, '/') . '$/s', \trim($replacement), $m)
        ) {
            $replacement = $open
                . '=\\Weline\\I18n\\Service\\InlineEdit\\InlinePhraseMarker::emit('
                . $m[1] . ', true)'
                . $close;
        }

        // Keep surrounding quotes: emit() returns bare text in both modes, so
        // consuming them truncates any translation containing spaces at the
        // first word (placeholder=Please enter… → "Please"). Quotes stay in
        // the source; emit(..., true) only selects attribute marker mode.
        return [$pos, $raw, $replacement];
    }

    /**
     * Keep compile-time baked lang/trans/url-family text PHP-parse-safe.
     *
     * HTML context keeps the raw bake (apostrophes are fine in markup).
     * Inside PHP echo context, emit var_export(); if the token is wrapped as
     * '@lang(...)' / "@url{...}", consume the surrounding quotes so we do not
     * produce nested quote collisions.
     *
     * @return array{0:int,1:string,2:string} [replacePos, replaceRaw, replacement]
     */
    private function adjustBakedStaticInlineReplacement(
        string $content,
        int $pos,
        string $raw,
        string $replacement,
        string $tagName
    ): array {
        $normalized = strtolower(ltrim($tagName, 'w:'));
        static $bakeTags = [
            'lang' => true,
            'trans' => true,
            'url' => true,
            'frontend-url' => true,
            'api' => true,
            'frontend-api' => true,
        ];
        if (!isset($bakeTags[$normalized])) {
            return [$pos, $raw, $replacement];
        }

        // Dynamic/runtime stubs already return PHP echo — leave untouched.
        if (str_contains($replacement, '<?')) {
            return [$pos, $raw, $replacement];
        }

        if (!$this->isOffsetInsidePhp($content, $pos)) {
            return [$pos, $raw, $replacement];
        }

        $rawLen = strlen($raw);
        $before = $pos > 0 ? $content[$pos - 1] : '';
        $afterPos = $pos + $rawLen;
        $after = $afterPos < strlen($content) ? $content[$afterPos] : '';
        $exported = var_export($replacement, true);

        if (($before === "'" && $after === "'") || ($before === '"' && $after === '"')) {
            return [$pos - 1, $before . $raw . $after, $exported];
        }

        return [$pos, $raw, $exported];
    }

    /**
     * @deprecated Use adjustBakedStaticInlineReplacement (lang + url family).
     * @return array{0:int,1:string,2:string}
     */
    private function adjustBakedLangInlineReplacement(
        string $content,
        int $pos,
        string $raw,
        string $replacement,
        string $tagName
    ): array {
        return $this->adjustBakedStaticInlineReplacement($content, $pos, $raw, $replacement, $tagName);
    }

    /**
     * Compile-time array literal for framework_view_process_block(...).
     *
     * expandInlineTags may turn title="@lang(词)" into <?=InlinePhraseMarker::emit(...)?>,
     * then PhpExtractor replaces that with __PHP_N__. Those must be emitted as PHP
     * expressions — w_var_export() would quote the placeholder and restore() would
     * nest emit('…') quotes → ParseError (unexpected identifier).
     *
     * @param array<array-key, mixed> $attributes
     */
    private function exportBlockProcessAttributes(array $attributes, ?PhpExtractor $extractor = null): string
    {
        if ($attributes === []) {
            return '[]';
        }

        $pairs = [];
        foreach ($attributes as $key => $value) {
            $pairs[] = var_export((string)$key, true) . ' => ' . $this->exportBlockAttributeValue($value, $extractor);
        }

        return '[' . implode(', ', $pairs) . ']';
    }

    /**
     * @param mixed $value
     * @param PhpExtractor|null $extractor 本次编译的 extractor；null 表示不在编译期（如运行期标签渲染）
     */
    private function exportBlockAttributeValue(mixed $value, ?PhpExtractor $extractor = null): string
    {
        if (!\is_string($value)) {
            return w_var_export($value, true);
        }

        $trimmed = \trim($value);
        // 关闭标签吞换行后，自闭合的斜杠可能粘在占位符后面。
        $placeholder = $trimmed;
        if (\preg_match('/^(__PHP_\d+__)\/$/', $trimmed, $glued) === 1) {
            $placeholder = $glued[1];
        }
        if ($extractor instanceof PhpExtractor && $extractor->isPlaceholder($placeholder)) {
            $expr = $this->placeholderValueExpression($extractor, $placeholder);
            // 占位符指向 if/else/endif 这类语句时，映射已被别的编译污染：
            // 属性值只可能是「值」，宁可丢掉属性，也不要编出 (endif) 或把 PHP 源码当字符串。
            return $expr !== null ? '(' . $expr . ')' : 'null';
        }
        if (\preg_match('/^<\?=\s*(.*?)\s*\?>$/s', $trimmed, $m) === 1) {
            return '(' . $m[1] . ')';
        }
        if (\preg_match('/^<\?(?:php)?\s+echo\s+(.*?);\s*\?>$/s', $trimmed, $m) === 1) {
            return '(' . \rtrim(\trim($m[1]), ';') . ')';
        }

        return \var_export($value, true);
    }

    /**
     * 占位符能当属性值用的前提是它本身是「值」：`<?= expr ?>` 或 `<?php echo expr; ?>`。
     * 语句块（if/else/endif/foreach…）即使号对上了也不能内联，否则编出 `(endif)`。
     */
    private function placeholderValueExpression(PhpExtractor $extractor, string $placeholder): ?string
    {
        $info = $extractor->getPlaceholderInfo($placeholder);
        if (!\is_array($info)) {
            return null;
        }
        if (($info['isEcho'] ?? false) === true) {
            $expr = \rtrim(\trim((string)($info['expression'] ?? '')), ';');

            return $expr !== '' ? $expr : null;
        }
        if (\preg_match('/^<\?php\s+echo\s+(.+?);?\s*\?>$/s', (string)($info['code'] ?? ''), $m) === 1) {
            $expr = \rtrim(\trim($m[1]), ';');

            return $expr !== '' ? $expr : null;
        }

        return null;
    }

    /**
     * When path (+ optional params) are compile-time literals, resolve via Template
     * Url helpers and bake the final string into com_*. Dynamic path/params keep PHP stubs.
     *
     * @param 'getUrl'|'getFrontendUrl'|'getApi' $method
     * @param array<string, mixed> $attributes
     * @param array<int, mixed> $tagData
     */
    /**
     * 只读转发：供新编译器（v3）复用 URL 家族的编译期烘焙结果。
     *
     * 纯新增、无既有行为变更：内部原样调用 `tryBakeUrlFamily()`。
     * 之所以必须有这一层：`tryBakeUrlFamily()` 是 private，而 v3 不允许复制一份
     * 烘焙逻辑（会产生两份实现并漂移）。等 P6 迁移完成、旧编译器删除时一并移除。
     */
    public function bakeUrlFamily(Template $template, string $method, string $tagKey, array $tagData, array $attributes): ?string
    {
        return $this->tryBakeUrlFamily($template, $method, $tagKey, $tagData, $attributes);
    }

    private function tryBakeUrlFamily(
        Template $template,
        string $method,
        string $tagKey,
        array $tagData,
        array $attributes,
    ): ?string {
        if ($tagKey === 'tag-start' || $tagKey === 'tag-end') {
            return null;
        }

        // v12：编译产物按 locale 收敛为单份。前台 URL 解析经 getLocalePrefix()/getPrefix()
        // 输出随请求 locale/currency 变化，烘死字面量会让非默认 locale 拿到错链；
        // 同一份编译产物无法证明站点单语言 → 前台家族一律回退运行期 stub。
        // 后台链路（getBackendUrl/getBackendApiUrl）不带本地化段，仍可烘。
        if ($this->urlBakeIsLocaleSensitive($method)) {
            return null;
        }

        $path = null;
        $params = [];

        if ($tagKey === 'tag'
            || $tagKey === 'tag-self-close'
            || $tagKey === 'tag-self-close-with-attrs'
        ) {
            if (isset($attributes['path'])) {
                $path = $this->extractLiteralUrlPath((string)$attributes['path']);
                if ($path === null) {
                    return null;
                }
                if (isset($attributes['params']) && (string)$attributes['params'] !== '') {
                    $parsed = $this->tryParseLiteralUrlParams((string)$attributes['params']);
                    if ($parsed === null) {
                        return null;
                    }
                    $params = $parsed;
                }
            } else {
                $body = trim((string)($tagData[2] ?? ''));
                if ($body === '') {
                    return null;
                }
                $parts = explode('|', str_replace(' ', '', $body), 2);
                $path = $this->extractLiteralUrlPath((string)($parts[0] ?? ''));
                if ($path === null) {
                    return null;
                }
                if (isset($parts[1]) && trim((string)$parts[1]) !== '') {
                    $parsed = $this->tryParseLiteralUrlParams((string)$parts[1]);
                    if ($parsed === null) {
                        return null;
                    }
                    $params = $parsed;
                }
            }
        } else {
            // @url{'path'} / @url{'path'|['k'=>1]} / @url{$route}
            $raw = str_replace(' ', '', (string)($tagData[1] ?? ''));
            $parts = explode('|', $raw, 2);
            $path = $this->extractLiteralUrlPath((string)($parts[0] ?? ''));
            if ($path === null) {
                return null;
            }
            if (isset($parts[1]) && trim((string)$parts[1]) !== '') {
                $parsed = $this->tryParseLiteralUrlParams((string)$parts[1]);
                if ($parsed === null) {
                    return null;
                }
                $params = $parsed;
            }
        }

        if ($path === null || $path === '') {
            return null;
        }

        try {
            $url = match ($method) {
                'getFrontendUrl' => $template->getFrontendUrl($path, $params),
                'getApi' => $template->getApi($path, $params),
                default => $template->getUrl($path, $params),
            };
        } catch (\Throwable) {
            return null;
        }

        if (!is_string($url) || $url === '') {
            return null;
        }

        // Bake document-root-relative paths only — never lock compile-time Host into com_*.
        return Url::toDocumentRootRelative($url);
    }

    /**
     * 前台 URL 家族是否 locale 敏感：frontend-url/frontend-api 恒真；
     * url/api 按编译期 area 分流——前台经本地化前缀，后台可烘。
     */
    private function urlBakeIsLocaleSensitive(string $method): bool
    {
        if ($method === 'getFrontendUrl' || $method === 'getFrontendApiUrl') {
            return true;
        }
        $area = '';
        try {
            $area = \function_exists('w_env')
                ? \strtolower(\trim((string)\w_env('area', '')))
                : '';
        } catch (\Throwable) {
            $area = '';
        }

        return $area !== 'backend' && $area !== 'admin';
    }

    private function extractLiteralUrlPath(string $pathExpr): ?string
    {
        $pathExpr = trim($pathExpr);
        if ($pathExpr === '') {
            return null;
        }
        if (
            (str_starts_with($pathExpr, "'") && str_ends_with($pathExpr, "'") && strlen($pathExpr) >= 2)
            || (str_starts_with($pathExpr, '"') && str_ends_with($pathExpr, '"') && strlen($pathExpr) >= 2)
        ) {
            $inner = substr($pathExpr, 1, -1);
            if (!CompileTimeStaticMirror::isLiteralMarkup($inner) || str_contains($inner, '$')) {
                return null;
            }

            return $inner;
        }
        if (!CompileTimeStaticMirror::isLiteralAttributeValue($pathExpr)) {
            return null;
        }
        if (str_starts_with($pathExpr, '$')) {
            return null;
        }

        return CompileTimeStaticMirror::literalString($pathExpr);
    }

    /**
     * @return array<string, mixed>|null null = dynamic / unparseable (keep PHP stub)
     */
    private function tryParseLiteralUrlParams(string $paramsExpr): ?array
    {
        $paramsExpr = trim($paramsExpr);
        if ($paramsExpr === '') {
            return [];
        }
        if (!CompileTimeStaticMirror::isLiteralMarkup($paramsExpr) || str_contains($paramsExpr, '$')) {
            return null;
        }
        if (str_starts_with($paramsExpr, '[')) {
            if (!$this->isSafeLiteralExpression($paramsExpr)) {
                return null;
            }
            try {
                /** @var mixed $value */
                $value = eval('return ' . $paramsExpr . ';');
            } catch (\Throwable) {
                return null;
            }
            if (!is_array($value)) {
                return null;
            }

            return $value;
        }
        // XML params="id=1&name=test"
        $normalized = html_entity_decode($paramsExpr, ENT_QUOTES | ENT_HTML5);
        if (str_contains($normalized, '<?') || str_contains($normalized, '$')) {
            return null;
        }
        $out = [];
        parse_str(str_replace('&amp;', '&', $normalized), $out);

        return is_array($out) ? $out : null;
    }

    /**
     * Guard in front of the compile-time eval() calls in this class.
     *
     * Only literal arrays/scalars are accepted. Function calls, operators,
     * includes, backticks, interpolated strings and every other executable
     * construct are rejected, so a template cannot smuggle code into the
     * compiler. With $allowVariableReferences, `&$name` references are allowed
     * (block `$vars=['x'=>&$x]`) together with the literal `$vars` parameter.
     *
     * @param string|null $allowedCall single function name allowed as the first token
     */
    private function isSafeLiteralExpression(
        string $expr,
        bool $allowVariableReferences = false,
        ?string $allowedCall = null
    ): bool {
        $expr = \trim($expr);
        if ($expr === '') {
            return false;
        }

        $tokens = @\token_get_all('<?php ' . $expr . ';');
        if (!\is_array($tokens) || $tokens === []) {
            return false;
        }

        $previous = null;
        $semicolons = 0;
        $callSeen = false;
        $expectOpenParen = false;

        foreach ($tokens as $index => $token) {
            if (\is_array($token)) {
                [$id, $text] = $token;
                if ($id === \T_OPEN_TAG || $id === \T_WHITESPACE) {
                    continue;
                }
            }

            if ($expectOpenParen) {
                if (\is_array($token) || $token !== '(') {
                    return false;
                }
                $expectOpenParen = false;
                $previous = '(';
                continue;
            }

            if (\is_array($token)) {
                [$id, $text] = $token;

                if ($id === \T_CONSTANT_ENCAPSED_STRING || $id === \T_LNUMBER || $id === \T_DNUMBER) {
                    $previous = $id;
                    continue;
                }
                if ($id === \T_DOUBLE_ARROW || $id === \T_ARRAY) {
                    $previous = $id;
                    continue;
                }
                if ($id === \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG || $id === \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) {
                    if (!$allowVariableReferences) {
                        return false;
                    }
                    $previous = '&';
                    continue;
                }
                if ($id === \T_STRING) {
                    $lower = \strtolower($text);
                    if (!$callSeen && $allowedCall !== null && $previous === null && $lower === \strtolower($allowedCall)) {
                        $callSeen = true;
                        $previous = $id;
                        $expectOpenParen = true;
                        continue;
                    }
                    if (\in_array($lower, ['true', 'false', 'null'], true)) {
                        $previous = $id;
                        continue;
                    }
                    return false;
                }
                if ($id === \T_VARIABLE) {
                    if (!$allowVariableReferences) {
                        return false;
                    }
                    if ($previous !== '&' && $text !== '$vars') {
                        return false;
                    }
                    // 禁止变量函数调用：$vars('id') —— 模板数据可把 $vars 赋成任意
                    // 可调用名，等于把白名单调用变成任意函数执行。
                    for ($peekIndex = $index + 1, $peekCount = \count($tokens); $peekIndex < $peekCount; $peekIndex++) {
                        $peek = $tokens[$peekIndex];
                        if (\is_array($peek) && $peek[0] === \T_WHITESPACE) {
                            continue;
                        }
                        if ($peek === '(') {
                            return false;
                        }
                        break;
                    }
                    $previous = $id;
                    continue;
                }

                return false;
            }

            if ($token === '&') {
                if (!$allowVariableReferences) {
                    return false;
                }
                $previous = '&';
                continue;
            }
            if (\in_array($token, ['[', ']', '(', ')', ',', '='], true)) {
                $previous = $token;
                continue;
            }
            if ($token === ';') {
                $semicolons++;
                $previous = ';';
                continue;
            }

            return false;
        }

        return $semicolons === 1
            && $callSeen === ($allowedCall !== null)
            && !\str_ends_with($expr, ';');
    }

    /**
     * Whether $offset sits inside an open PHP block (<?php / <?= / <? ... ?>).
     *
     * P-1：原实现是 PHP 层逐字节 `while` 循环（实测 32.9 MB/s），且被每个内联标签
     * 调用两次、每次从 offset 0 重扫，整体 O(k·n)。改为 C 层 strpos 推进后语义等价、
     * 实测快两个数量级。
     *
     * 语义必须与逐字节版**完全一致**，两条边界不能丢：
     *  1. token 起点 p 只在 `p < $offset && p + 1 < $len` 时才算数（见 $limit）；
     *  2. 命中 token 后游标跳 p+2，因此 `?<?>` 这类重叠串里，`<?` 会吞掉紧随的 `?`，
     *     那个 `?>` 不被识别 —— 用 strpos 从 p+2 起搜即可复现该行为。
     */
    /**
     * Whether $offset sits inside an open PHP block (<?php / <?= / <? ... ?>).
     *
     * P-1：原实现是 PHP 层逐字节 `while` 循环（实测 32.9 MB/s），且被每个内联标签
     * 调用两次、每次从 offset 0 重扫，整体 O(k·n)。改为 C 层 strpos 推进后语义等价、
     * 实测快两个数量级。
     *
     * 语义必须与逐字节版**完全一致**，两条边界不能丢：
     *  1. token 起点 p 只在 `p < $offset && p + 1 < $len` 时才算数（见 $limit）；
     *  2. 命中 token 后游标跳 p+2，因此 `?<?>` 这类重叠串里，`<?` 会吞掉紧随的 `?`，
     *     那个 `?>` 不被识别 —— 用 strpos 从 p+2 起搜即可复现该行为。
     */
    private function isOffsetInsidePhp(string $content, int $offset): bool
    {
        if ($offset <= 0) {
            return false;
        }

        $len = strlen($content);
        // token 起点 p 必须满足 p < $offset 且 p + 1 < $len
        $limit = min($offset, $len - 1);
        if ($limit <= 0) {
            return false;
        }

        $open = false;
        $i = 0;
        while ($i < $limit) {
            $nextOpen = strpos($content, '<?', $i);
            $nextClose = $open ? strpos($content, '?>', $i) : false;

            if ($nextOpen !== false && $nextOpen >= $limit) {
                $nextOpen = false;
            }
            if ($nextClose !== false && $nextClose >= $limit) {
                $nextClose = false;
            }
            if ($nextOpen === false && $nextClose === false) {
                break;
            }

            if ($nextOpen !== false && ($nextClose === false || $nextOpen < $nextClose)) {
                $open = true;
                $i = $nextOpen + 2;
            } else {
                $open = false;
                $i = $nextClose + 2;
            }
        }

        return $open;
    }

    /**
     * 编译深度（用于检测嵌套编译，如 <w:template> 引入子模板时）
     * 嵌套编译必须使用独立 PhpExtractor，否则会覆盖父级的占位符映射导致 __PHP_X__ 未恢复
     */
    private static int $compileDepth = 0;

    /**
     * 编译模板（v2 主入口）
     * 
     * 使用新的编译管道：
     * 0. expandInlineTags - 内联标签预展开（@tag 替换为 PHP）
     * 1. PhpExtractor - 提取 PHP 代码为占位符
     * 2. Tokenizer - 词法分析
     * 3. AstBuilder - 构建 AST
     * 4. CompilePipeline - 编译优化（含 ConstantFolding、DeadCodeElimination、InlineOptimization）
     * 5. CodeGenerator - 生成代码（含 SourceMap）
     *
     * @param Template $template 模板对象
     * @param string $content 模板内容
     * @param string $fileName 文件名
     * @param string $cacheScope 编译结果除正文外还依赖的上下文摘要；非空时与文件名一起进入缓存键
     * @return string 编译后的内容
     */
    public function compile(Template &$template, string &$content, string $fileName = '', string $cacheScope = ''): string
    {
        // 生产环境移除 HTML 注释
        if (PROD) {
            $content = $this->removeHtmlComments($content);
        }
        
        // 使用多级缓存：优先 L0（Template WeakMap），再 L1（APCu），最后 L3（File）
        $cache = $this->getCache();
        $cachePath = $cacheScope === '' ? $fileName : $fileName . '#scope:' . $cacheScope;
        $cached = $cache->get($template, $cachePath, $content);
        if ($cached !== null) {
            $this->cacheHits++;
            return $cached;
        }
        
        $this->compilations++;
        $topLevelCompile = false;
        $tags = [];
        
        // 调试模式：创建 SourceMap
        if ($this->debug) {
            $this->sourceMap = new SourceMap();
            $this->sourceMap->setSourceFile($fileName);
        }

        // 内联展开前预取；滚动更新时旧 Worker 可能尚未加载新 Parser API。
        if (\method_exists(\Weline\Framework\Phrase\Parser::class, 'prefetchTemplateWords')) {
            \Weline\Framework\Phrase\Parser::prefetchTemplateWords($this->collectTranslationWords($content));
        }

        // 阶段 0: 内联标签预展开（在 PHP 提取前把 @tag{...}/@tag(...) 替换为 PHP 代码）
        $content = $this->expandInlineTags($content, $template, $fileName);
        
        // 阶段 1: 提取 PHP 代码
        //
        // 架构约束：一次编译的全部中间状态（extractor / tokenizer / AST / generator）
        // 只活在本方法的栈上，不挂到 Taglib 单例。占位符映射因此天然属于「这一次编译」，
        // 嵌套编译、并发 Fiber 或重入都不可能看见/覆盖另一个模板的 __PHP_N__；
        // 也不存在“上一次编译的映射”可以回退。
        $compileDepth = self::getCompileDepthValue() + 1;
        self::setCompileDepthValue($compileDepth);
        $topLevelCompile = $compileDepth === 1;
        try {
            $extractor = new PhpExtractor();
            $cleanContent = $extractor->extract($content);

            // 阶段 2: 词法分析
            $tokenizer = new Tokenizer();
            $tokenizer->reset();
            $tags = $this->getTags($template, $fileName, $content);
            if ($topLevelCompile) {
                $this->resetCompileScopedTagState();
            }
            $tokenizer->setFrameworkTags(array_keys($tags));
            $tokens = $tokenizer->tokenize($cleanContent);

            // 阶段 3: 构建 AST
            $astBuilder = new AstBuilder();
            $astBuilder->reset();
            $astBuilder->setPhpExtractor($extractor);
            $ast = $astBuilder->build($tokens, $fileName);

            // 阶段 4: 编译管道优化（管道只保存 pass 列表，无本次编译状态）
            $ast = $this->getCompilePipeline()->process($ast);

            // 阶段 5: 生成代码
            $generator = new CodeGenerator();
            $generator->reset();
            $generator->setPhpExtractor($extractor);

            // 调试模式：传递 SourceMap 给生成器
            if ($this->debug && $this->sourceMap !== null) {
                $generator->setSourceMap($this->sourceMap);
            }

            // extractor 随本次编译的标签配置走，回调不再从单例上取环境状态。
            $this->registerTagCallbacks($generator, $tags, $template, $fileName, $extractor);
            $result = $generator->generate($ast);

            // 恢复 PHP 占位符
            $result = $extractor->restore($result);

            $result = \Weline\Framework\View\Taglib\TemplateTranslationWords::withRuntimePrefetch($result);

            // 缓存结果（写入所有缓存层）
            $cache->set($template, $cachePath, $content, $result);

            return $result;
        } finally {
            self::setCompileDepthValue(\max(0, $compileDepth - 1));
            if ($topLevelCompile) {
                $this->resetCompileScopedTagState();
            }
        }
    }

    private function collectTranslationWords(string $content): array
    {
        $words = \array_merge(
            \Weline\Framework\View\Taglib\TemplateTranslationWords::phpWords($content),
            \Weline\Framework\View\Taglib\TemplateTranslationWords::pairedWords($content),
        );
        $offset = 0;
        while (($position = \strpos($content, '@', $offset)) !== false) {
            $token = $this->tryParseInlineTagToken($content, $position, 1, 1);
            $offset = $position + ($token === null ? 1 : \strlen($token->value));
            if ($token !== null && \in_array($token->meta['name'] ?? '', ['lang', 'w:lang'], true)) {
                $word = \Weline\Framework\View\Taglib\TemplateTranslationWords::inlineWord((string)($token->meta['value'] ?? ''));
                if ($word !== null) {
                    $words[] = $word;
                }
            }
        }
        return \array_values(\array_unique($words));
    }

    /**
     * 某些 Taglib 会用静态属性追踪“单次编译周期”的状态。
     * 在 WLS 常驻 Worker 中，这类状态必须在每次顶层编译前后重置，避免跨请求残留。
     */
    private function resetCompileScopedTagState(): void
    {
        $resetter = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(CompileStateResetterInterface::class);
        if ($resetter instanceof CompileStateResetterInterface) {
            $resetter->resetCompileState();
        }
    }
    
    /**
     * 注册标签回调到代码生成器
     */
    private function registerTagCallbacks(
        CodeGenerator $generator,
        array $tags,
        Template &$template,
        string $fileName,
        PhpExtractor $extractor
    ): void {
        foreach ($tags as $tagName => $tagConfig) {
            if (!isset($tagConfig['callback'])) {
                continue;
            }
            
            $callback = $tagConfig['callback'];
            // 本次编译的占位符映射随配置下发；$tagConfig 是缓存数组的副本，不会污染全局标签表。
            $tagConfig[self::COMPILE_EXTRACTOR_KEY] = $extractor;
            
            // 构建注册闭包
            $registerCallback = function(string $registerName) use ($generator, $callback, $tagConfig, $tagName, $fileName, &$template) {
                $ownsChildCompilation = isset($tagConfig['class'])
                    && \is_string($tagConfig['class'])
                    && \is_a(
                        $tagConfig['class'],
                        \Weline\Framework\Taglib\OwnsChildCompilationInterface::class,
                        true
                    );
                if ($ownsChildCompilation) {
                    // 运行期 generateRuntimeTag 需识别：禁止先编译子标签
                    $generator->markOwnsChildCompilation($registerName);
                }

                // 将回调适配到原始参数格式：function ($tag_key, $config, $tag_data, $attributes)
                $generator->registerTag($registerName, function(array $params) use ($callback, $tagConfig, $tagName, $fileName, $ownsChildCompilation, &$template) {
                // 从 params 中提取属性
                $attrs = [];
                foreach ($params as $key => $value) {
                    if (!in_array($key, ['tagName', 'line', 'selfClosing', 'rawContent', 'children', 'childrenCode'])) {
                        // 处理 AttrNode 对象（使用 Property Hooks，不是 __get）
                        if ($value instanceof \Weline\Framework\View\Taglib\Ast\AttrNode) {
                            $attrs[$key] = $value->staticValue ?? $value->rawValue ?? '';
                        } elseif (is_object($value) && method_exists($value, '__get')) {
                            $attrs[$key] = $value->staticValue ?? $value->rawValue ?? '';
                        } else {
                            $attrs[$key] = $value;
                        }
                    }
                }
                
                // 获取子内容代码
                $isHookTag = ($tagName === 'hook' || $tagName === 'w:hook');
                $innerContent = '';
                $rawContent = $params['rawContent'] ?? '';
                
                if ($isHookTag && $rawContent !== '') {
                    // 对于 hook 标签，需要特殊处理：
                    // - rawContent 包含 <else/> 但内容未编译
                    // - childrenCode() 已编译但不包含 <else/>（格式：hookname + fallback_without_else）
                    // 策略：从 rawContent 提取 hook 名称，从 childrenCode() 中移除 hook 名称保留 fallback
                    
                    // 检查 rawContent 中是否有 <else/>
                    $else_pattern = '/<(?:w:)?else\s*\/?>/i';
                    if (preg_match($else_pattern, $rawContent, $else_matches, PREG_OFFSET_CAPTURE)) {
                        $else_pos = (int)$else_matches[0][1];
                        $else_match_str = $else_matches[0][0];
                        $hook_name_from_raw = trim(substr($rawContent, 0, $else_pos));
                        $hook_name_from_raw = preg_replace('/\s+/', '', $hook_name_from_raw);
                        
                        // 获取已编译的全部子内容（hookname + fallback_without_else）
                        $compiled_all = '';
                        if (isset($params['childrenCode']) && is_callable($params['childrenCode'])) {
                            $compiled_all = $params['childrenCode']();
                        }
                        
                        // 从已编译内容中移除开头的 hook 名称，只保留 fallback 部分
                        // compiled_all 格式：hookname + fallback_content（AstBuilder 移除了 <else/>）
                        $compiled_fallback = $compiled_all;
                        if (str_starts_with($compiled_all, $hook_name_from_raw)) {
                            $compiled_fallback = substr($compiled_all, strlen($hook_name_from_raw));
                        }
                        
                        // 重新组装：hook_name + <else/> + compiled_fallback
                        $innerContent = $hook_name_from_raw . $else_match_str . $compiled_fallback;
                    } else {
                        // 没有 <else/>，直接使用 rawContent（只是 hook 名称）
                        $compiled_all = '';
                        if (isset($params['childrenCode']) && is_callable($params['childrenCode'])) {
                            $compiled_all = $params['childrenCode']();
                        }
                        if ($compiled_all !== '' && $compiled_all !== $rawContent) {
                            $compiled_ltrim = ltrim($compiled_all);
                            $raw_ltrim = ltrim($rawContent);
                            $innerContent = ($raw_ltrim !== '' && str_starts_with($compiled_ltrim, $raw_ltrim))
                                ? $compiled_all
                                : $rawContent . $compiled_all;
                        } else {
                            $innerContent = $rawContent;
                        }
                    }
                } elseif ($ownsChildCompilation) {
                    $innerContent = \is_string($rawContent) ? $rawContent : '';
                } elseif (isset($params['childrenCode']) && is_callable($params['childrenCode'])) {
                    $innerContent = $params['childrenCode']();
                }
                
                // 确定 tag_key
                $selfClosing = $params['selfClosing'] ?? false;
                $rawContent = $params['rawContent'] ?? '';
                $children = $params['children'] ?? [];

                // InlineOptimizationPass 会把 rawContent 写成 __INLINE_OPTIMIZED__ / __STATIC_CHILDREN__，
                // 这不是 @tag() 内联语法，必须走带属性的自闭合分支。
                $isOptimizerMarker = is_string($rawContent)
                    && (str_starts_with($rawContent, '__INLINE_OPTIMIZED__')
                        || str_starts_with($rawContent, '__STATIC_CHILDREN__'));
                
                // 内联标签格式：@tag() 或 @tag{}
                // 特征：selfClosing=true, rawContent不为空, children为空
                if ($selfClosing && $rawContent !== '' && empty($children) && !$isOptimizerMarker) {
                    // 内联标签格式 @tag()
                    $tag_key = '@tag()';
                } elseif ($selfClosing && !empty($attrs)) {
                    $tag_key = 'tag-self-close-with-attrs';
                } elseif ($selfClosing) {
                    $tag_key = 'tag-self-close';
                } else {
                    $tag_key = 'tag';
                }
                
                // 构建 tag_data 数组：[原始标签, 内联内容, 子内容]
                $tag_data = [
                    '<' . $tagName . '>', // [0] 原始标签
                    $rawContent,           // [1] 内联内容（@tag() 格式的值）
                    $innerContent,         // [2] 子内容
                ];

                // 调用原始回调：function ($tag_key, $config, $tag_data, $attributes)
                $runtimeConfig = $this->enrichTagConfigWithSource(
                    $tagConfig,
                    $fileName,
                    (int)($params['line'] ?? 0)
                );

                return $callback($tag_key, $runtimeConfig, $tag_data, $attrs, $template);
                });
            };
            
            // 注册原始标签名
            $registerCallback($tagName);
            
            // 同时注册 w: 前缀版本（如果原始名没有 w: 前缀）
            if (!str_starts_with($tagName, 'w:')) {
                $registerCallback('w:' . $tagName);
            }
        }
    }
    
    /**
     * 设置调试模式
     */
    public function setDebug(bool $debug): void
    {
        $this->debug = $debug;
    }
    
    /**
     * 获取统计信息
     */
    public function stats(): array
    {
        return [
            'compilations' => $this->compilations,
            'cacheHits' => $this->cacheHits,
            'cache' => $this->cache?->stats() ?? [],
            'pipeline' => [
                'passes' => $this->pipeline?->getPassNames() ?? [],
                'passCount' => $this->pipeline?->count() ?? 0,
            ],
            'tagRegistry' => $this->tagRegistry?->stats() ?? [],
            'runtimeTag' => $this->runtimeTag?->stats() ?? [],
            'debug' => $this->debug,
        ];
    }
    
    /**
     * 清除缓存
     */
    public function clearCache(): void
    {
        $this->getCache()->flush();
        $this->getTagRegistry()->clearCache();
        $this->stageResolver?->clearCache();
        TemplateCacheManager::getInstance()->clearAll();
        self::invalidateProcessCaches();
    }

    /**
     * WLS 请求边界：只复位请求态（嵌套编译深度）。
     * 不丢弃 varParser / tags 进程热缓存。
     */
    public static function resetRequestState(): void
    {
        self::setCompileDepthValue(0);
    }

    /**
     * 进程级失效：标签注册表/模块变更、cache clear、显式 clearCache 时调用。
     * 必须直接清主槽（不可只走「当前 Fiber」路径），挂起 Fiber 恢复后也会 miss 并重建。
     */
    public static function invalidateProcessCaches(): void
    {
        self::$varParserCache = [];
        self::$cachedTags = null;
    }

    /**
     * 兼容别名：等同 {@see invalidateProcessCaches()}（进程失效，非请求边界）。
     */
    public static function clearStaticCaches(): void
    {
        self::invalidateProcessCaches();
    }

    /**
     * Production: bake ordered include() of hook contributor com PHP into parent com.
     * DEV / runtime / editor / preview: keep <?= $this->getHook() ?>.
     *
     * @param array<string, mixed> $attributes
     */
    private static function emitCompiledHookPhp(string $hookName, array $attributes = [], string $prefix = ''): string
    {
        $inline = HookCompiledPhpInliner::tryEmit($hookName, $attributes);
        if ($inline !== null) {
            return $prefix . $inline;
        }

        return $prefix . self::PHP_OPEN_TAG . '=$this->getHook(\'' . $hookName . '\')' . self::PHP_CLOSE_TAG;
    }
    
    /**
     * 添加编译优化通道
     */
    public function addCompilePass(object $pass): void
    {
        $this->getCompilePipeline()->addPass($pass);
    }
    
    /**
     * 注册编译期标签
     * 
     * @param string $name 标签名
     * @param callable $callback 回调函数 function(array $params): string
     * @param array $options 可选配置：aliases, priority, dependencies
     */
    public function registerTag(string $name, callable $callback, array $options = []): void
    {
        $definition = new TagDefinition(
            name: $name,
            stage: TagDefinition::STAGE_COMPILE,
            priority: $options['priority'] ?? TagDefinition::PRIORITY_DEFAULT,
            aliases: $options['aliases'] ?? [],
            dependencies: $options['dependencies'] ?? [],
            callback: $callback,
        );
        $this->getTagRegistry()->registerDefinition($definition);
    }
    
    /**
     * 注册运行期标签
     * 
     * @param string $name 标签名
     * @param callable $callback 回调函数 function(array $params): string
     */
    public function registerRuntimeTag(string $name, callable $callback): void
    {
        $this->getRuntimeTag()->registerCallback($name, $callback);
    }
    
    // ====== 常量定义 ======
    
    public const operators_symbols = [
        # 比较
        '>',
        '<',
        '!==',
        '===',
        '==',
        '!=',
        '<>',
        '>=',
        '<=>',
        '<=',
        # 逻辑
        '&&',
        '||',
        '|',
        '!',
        ' and ',
        ' or ',
        ' xor ',
        # 算数运算
        '**',
        '%',
        '/',
        '*',
        '-',
        '+',
        # 位运算
        '<<',
        '>>',
        '&',
        '^^',
        '^',
        '|',
        # 赋值运算
        '=',
        '+=',
        '-=',
        '*=',
        '/=',
        '%=',
        '<<=',
        '>>=',
        '&=',
        '^^=',
        '^=',
        '|='
    ];

    public const operators_symbols_to_lang = [
        '||' => ' or ',
        '&&' => ' and ',
//        '|'=>' or ', 已当做过滤器使用
        '&' => ' and ',
        'xor' => ' xor ',
        ' neq ' => ' !== ',
        ' eq ' => ' == ',
        ' gt ' => ' > ',
        ' lt ' => ' < ',
        ' gte ' => ' >= ',
        ' lte ' => ' <= '
    ];

    public const special_lang_symbols = [
        'null', 'and', 'or', 'xor', '||', 'neq', 'eq', 'gt', 'lt', 'gte', 'lte'
    ];
    
    /**
     * 性能优化：操作符查找表（使用 isset 比 in_array 快 3-5 倍）
     */
    private const OPERATOR_LOOKUP = [
        '||' => true, '&&' => true, '==' => true, '!=' => true, 
        '!==' => true, '===' => true, '>' => true, '<' => true, 
        '>=' => true, '<=' => true, 'or' => true, 'and' => true, 'xor' => true
    ];
    
    /**
     * 性能优化：特殊语言符号查找表
     */
    private const SPECIAL_SYMBOLS_LOOKUP = [
        'null' => true, 'and' => true, 'or' => true, 'xor' => true, 
        '||' => true, 'neq' => true, 'eq' => true, 'gt' => true, 
        'lt' => true, 'gte' => true, 'lte' => true
    ];

    public function checkFilter(string $name, string $filter = '|', $default = '\'\''): array
    {
        if (str_contains($name, PHP_EOL)) {
            $name = str_replace(array("\r\n", "\r", "\n", "\t", ' '), '', $name);
        }
        if (str_contains($name, $filter)) {
            // 排除逻辑操作符 || 和 &&，它们不是默认值分隔符
            // 使用正则表达式匹配单个 | 而不是 || 或 |=
            // 匹配模式：| 前面不是 | 或 =，后面可以是引号（默认值可能是字符串）
            $pattern = '/(?<![\|=])' . preg_quote($filter, '/') . '(?![\|])/';
            if (preg_match($pattern, $name)) {
                $name_arr = explode('|', $name, 2); // 只分割第一个 |，避免分割 ||
                $name = $name_arr[0];
                if (isset($name_arr[1])) {
                    $filterPart = $name_arr[1];
                    // 处理 default:value 过滤器语法，如 default:"" 或 default:$var
                    if (str_starts_with($filterPart, 'default:')) {
                        $defaultValue = substr($filterPart, 8); // 去掉 'default:' 前缀
                        if ($defaultValue !== '' && w_get_string_between_quotes($defaultValue)) {
                            $default = $defaultValue;
                        } elseif ($defaultValue !== '') {
                            $default = $this->varParser($defaultValue);
                        }
                    } elseif (w_get_string_between_quotes($filterPart)) {
                        $default = $filterPart;
                    } else {
                        $default = $this->varParser($filterPart);
                    }
                }
            }
        }
        return [$name, $default];
    }

    public function checkVar(string $name): string
    {
        if (str_starts_with($name, '$')) {
            //            return '('.$name.'??"")';
            return $name;
        }
        
        // 处理可能的前导括号，如 (env 应该变成 ($env
        $prefix = '';
        $originalName = $name;
        while ($name !== '' && str_starts_with($name, '(')) {
            $prefix .= '(';
            $name = substr($name, 1);
        }

        // Function calls / language helpers must stay bare identifiers.
        // Otherwise @var(__('停用')) / @var(count($items)) compile to
        // ($__('停用')) / ($count($items)) and blow up at runtime.
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\s*\(/', $name) === 1) {
            return $prefix . $name;
        }
        
        # 有字母的，且不是字符串，不存在特殊字符内的，可以加$
        if (preg_match('/^[a-zA-Z_]/', $name)) {
            if (!in_array($name, self::special_lang_symbols) and !str_starts_with($name, '"') and !str_starts_with($name, "'")) {
                $name = $name ? '$' . $name : $name;
            }
        }
        return $prefix . $name;
    }

    public function varParser(string $name): string
    {
        // 性能优化：检查缓存
        if (isset(self::$varParserCache[$name])) {
            return self::$varParserCache[$name];
        }
        
        $name_str = '';
        # 处理过滤器
        list($originalName, $default) = $this->checkFilter($name);
        # 去除空白以及空格
        $originalName = $this->checkVar($originalName);

        # 处理转行变量
        $originalName = preg_replace('/ {4,}/', '', $originalName);

        # 单双引号包含的字符串不解析
        $exclude_names = w_get_string_between_quotes($originalName);

        foreach ($exclude_names as $key => $exclude_name) {
            $originalName = str_replace($exclude_name, 'w_var_str' . $key, $originalName);
        }

        // 性能优化：缓存编译后的正则表达式
        // 注意：负向后瞻移除了 )，因为 ') === ' 是合法的 PHP 语法
        // static $operatorPattern = '/(?<![\-\>()\s])\s*(===|!==|==|!=|>=|<=|>|<|&&|\|\|)\s*(?![()\s])/';  旧正则
        static $operatorPattern = '/(?<![\-\>\s])\s*(===|!==|==|!=|>=|<=|>|<|&&|\|\|)\s*(?![()\s])/';
        $originalName = preg_replace($operatorPattern, ' $1 ', $originalName);

        foreach ($exclude_names as $key => $exclude_name) {
            $originalName = str_replace('w_var_str' . $key, $exclude_name, $originalName);
        }
        
        $names = explode(' ', $originalName);
        foreach ($names as $name_key => $var) {
            # 排除字符串
            if (!str_contains($var, '"') && !str_contains($var, '\'')) {
                $var = $this->checkVar($var);
            }
            $pieces = explode('.', $var);
            $has_piece = false;
            $pieceCount = count($pieces);
            if ($pieceCount > 1) {
                $name_str .= '(';
                $has_piece = true;
            }
            foreach ($pieces as $key => $piece) {
                if (0 !== $key) {
                    if (str_contains($piece, '$')) {
                        $piece = '[' . $this->varParser(implode('.', $pieces)) . ']';
                        $name_str .= $piece;
                        break;
                    } else {
                        $piece = '[\'' . $piece . '\']';
                    }
                }
                $name_str .= $piece;
                unset($pieces[$key]);
            }
            // 如果有嵌套属性，需要闭合括号并添加默认值
            if ($has_piece) {
                $name_str = "{$name_str}??{$default}) ";
            } else {
                // 检查是否是操作符（||, &&, ==, !=, >, <, >=, <= 等）
                $isOperator = in_array(trim($var), ['||', '&&', '==', '!=', '!==', '===', '>', '<', '>=', '<=', 'or', 'and', 'xor']);
                if ($isOperator) {
                    // 操作符不需要添加默认值，直接添加空格
                    $name_str = $name_str . ' ';
                } else {
                    // 对于简单变量，如果提供了默认值，也要添加默认值
                    if ($default !== '\'\'') {
                        $name_str = "{$name_str}??{$default} ";
                    } else {
                        $name_str = $name_str . ' ';
                    }
                }
            }
        }

        // 修复：移除重复的操作符处理
        // operators_symbols_to_lang 是用于特定模板语法转换的（如 eq → ==），不应该在这里使用
        // 操作符的空格已经在上面的正则处理和循环中处理过了

        // 缓存结果
        self::$varParserCache[$name] = $name_str;
        
        return $name_str;
    }


    /**
     * 使用 PHP tokenizer 统一解析 PHP 代码片段，提取纯表达式
     * 这是一个静态方法，供所有 Taglib callback 使用，避免重复解析
     * 
     * @param string $value 属性值（可能是 PHP 代码片段，如 PHP_ECHO_TAG 包裹的表达式，或普通字符串）
     * @return array ['is_php' => bool, 'expression' => string] 
     *               - is_php: 是否是 PHP 代码片段
     *               - expression: 如果是 PHP 代码，返回提取的纯表达式；否则返回原值
     */
    public static function parsePhpCodeToken(string $value): array
    {
        // 检查是否以 PHP 短标签开始（PHP_ECHO_TAG 或 PHP_OPEN_TAG）
        if (strpos($value, self::PHP_ECHO_TAG) !== 0 && strpos($value, self::PHP_OPEN_TAG) !== 0) {
            return ['is_php' => false, 'expression' => $value];
        }
        
        // 尝试使用 tokenizer 解析
        try {
            // 移除 PHP 标签，获取纯代码
            $code = $value;
            
            // 移除开头的 PHP_ECHO_TAG 或 PHP_OPEN_TAG
            if (strpos($code, self::PHP_ECHO_TAG) === 0) {
                $code = substr($code, 3);
            } elseif (strpos($code, self::PHP_OPEN_TAG) === 0) {
                $code = substr($code, 2);
            }
            
            // 移除结尾的 PHP_CLOSE_TAG 和可能的分号
            // 先移除尾随空白
            $code = rtrim($code);
            $codeLen = strlen($code);
            
            // 使用正则表达式更准确地移除 PHP_CLOSE_TAG 和可能的分号
            // 匹配模式：可能的分号 + PHP_CLOSE_TAG 或单独的 PHP_CLOSE_TAG
            $code = preg_replace('/;?\s*' . preg_quote(self::PHP_CLOSE_TAG, '/') . '\s*$/', '', $code);
            $code = rtrim($code);
            
            // 再次检查并移除可能残留的分号
            if (substr($code, -1) === ';') {
                $code = substr($code, 0, -1);
                $code = rtrim($code);
            }
            
            $code = trim($code);
            
            // 如果代码为空，不是有效的 PHP 代码
            if (empty($code)) {
                return ['is_php' => false, 'expression' => $value];
            }
            
            // 尝试 tokenize 来验证是否是有效的 PHP 代码
            // 包装在 PHP_OPEN_TAG . 'php' 和 PHP_CLOSE_TAG 中以便 tokenize
            $wrappedCode = self::PHP_OPEN_TAG . 'php ' . $code . ' ' . self::PHP_CLOSE_TAG;
            $tokens = @token_get_all($wrappedCode);
            
            // 检查是否包含有效的 PHP tokens（不仅仅是字符串）
            $hasValidPhpTokens = false;
            foreach ($tokens as $token) {
                if (is_array($token)) {
                    $tokenType = $token[0];
                    // 跳过 T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE
                    if (!in_array($tokenType, [T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE])) {
                        $hasValidPhpTokens = true;
                        break;
                    }
                }
            }
            
            if ($hasValidPhpTokens) {
                // 移除可能的外层括号（如果整个表达式被括号包裹）
                $code = preg_replace('/^\((.*)\)$/', '$1', $code);
                return ['is_php' => true, 'expression' => trim($code)];
            }
        } catch (\Throwable $e) {
            // 如果解析失败，当作普通字符串处理
        }
        
        return ['is_php' => false, 'expression' => $value];
    }

    /**
     * 使用 tokenizer 解析 HTML 标签属性
     * 可以准确识别包含 PHP 代码的属性值边界
     * 
     * @param string $rawAttributes 原始属性字符串
     * @return array 解析后的属性数组 [attrName => attrValue]
     */
    private function parseAttributesWithTokenizer(string $rawAttributes): array
    {
        $attributes = [];
        $length = strlen($rawAttributes);
        $i = 0;
        
        while ($i < $length) {
            // 跳过空白字符
            while ($i < $length && preg_match('/\s/', $rawAttributes[$i])) {
                $i++;
            }
            
            if ($i >= $length) {
                break;
            }
            
            // 匹配属性名
            if (!preg_match('/^(\S+?)=/', substr($rawAttributes, $i), $nameMatch)) {
                $i++;
                continue;
            }
            
            $attrName = trim($nameMatch[1]);
            $i += strlen($nameMatch[0]);
            
            // 跳过等号后的空白
            while ($i < $length && preg_match('/\s/', $rawAttributes[$i])) {
                $i++;
            }
            
            if ($i >= $length) {
                break;
            }
            
            // 检测引号类型
            $quote = $rawAttributes[$i];
            if ($quote !== '"' && $quote !== "'") {
                $i++;
                continue;
            }
            
            $i++; // 跳过开始引号
            $valueStart = $i;
            
            // 先检查属性值是否以 PHP 代码开始，如果是，需要特殊处理
            $peekAhead = substr($rawAttributes, $i, 10); // 向前查看最多10个字符
            $isPhpValue = (strpos($peekAhead, self::PHP_ECHO_TAG) === 0 || strpos($peekAhead, self::PHP_OPEN_TAG) === 0);
            
            $value = '';
            $inPhpTag = false;
            $phpTagDepth = 0;
            
            // 使用状态机解析属性值，识别 PHP 标签
            while ($i < $length) {
                $char = $rawAttributes[$i];
                $nextChar = ($i + 1 < $length) ? $rawAttributes[$i + 1] : '';
                $nextNextChar = ($i + 2 < $length) ? $rawAttributes[$i + 2] : '';
                
                // 检测 PHP 开始标签（PHP_OPEN_TAG 或 PHP_ECHO_TAG）
                if ($char === '<' && $nextChar === '?') {
                    if ($nextNextChar === '=') {
                        $value .= self::PHP_ECHO_TAG;
                        $i += 3;
                    } else {
                        $value .= self::PHP_OPEN_TAG;
                        $i += 2;
                    }
                    $inPhpTag = true;
                    $phpTagDepth = 1;
                    continue;
                }
                
                // 检测 PHP 结束标签（必须在 PHP 标签内）
                // 必须精确匹配 PHP_CLOSE_TAG，不能只是 ? 或 >
                if ($inPhpTag && $char === '?' && $nextChar === '>') {
                    $value .= self::PHP_CLOSE_TAG; // 添加完整的 PHP_CLOSE_TAG
                    $i += 2; // 跳过 ? 和 > 两个字符
                    $phpTagDepth--;
                    if ($phpTagDepth === 0) {
                        $inPhpTag = false;
                        // PHP 标签已结束，继续查找结束引号
                        continue;
                    }
                    continue;
                }
                
                // 在 PHP 标签内，如果遇到单独的 ? 但下一个不是 >，也要保留
                // 这确保不会误判 PHP 结束标签
                
                // 检测结束引号（不在 PHP 标签内时）
                if (!$inPhpTag && $char === $quote) {
                    // 检查是否是转义的引号
                    if ($i > 0 && $rawAttributes[$i - 1] === '\\') {
                        $value .= $char;
                        $i++;
                        continue;
                    }
                    // 找到结束引号
                    $i++; // 跳过结束引号
                    break;
                }
                
                // 在 PHP 标签内时，所有字符都要保留（包括 ? 和 >，除非是完整的 PHP_CLOSE_TAG）
                // 如果当前是 ? 但下一个不是 >，或者当前是 > 但上一个不是 ?，都要保留
                $value .= $char;
                $i++;
            }
            
            if (!empty($attrName) && !empty($value)) {
                $attributes[$attrName] = $value;
            }
        }
        
        return $attributes;
    }

    /**
     * 进程热缓存：已收集的标签配置（内置 + generated/taglibs.php）。
     * 跨请求/Fiber 共享；仅 invalidateProcessCaches 清空。
     */
    private static ?array $cachedTags = null;

    public function getTags(Template $template, string $fileName = '', $content = ''): array
    {
        // 优化：使用静态缓存，避免同一请求内重复收集标签
        $cachedTags = self::getCachedTagsValue();
        if ($cachedTags !== null) {
            return $cachedTags;
        }
        
        $tags = [
            'php' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        return match ($tag_key) {
                            'tag-start' => self::PHP_OPEN_TAG . 'php ',
                            'tag-end' => self::PHP_CLOSE_TAG,
                            default => self::PHP_OPEN_TAG . 'php ' . ($tag_data[1] ?? '') . ' ' . self::PHP_CLOSE_TAG
                        };
                    }
            ],
            'include' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        return match ($tag_key) {
                            'tag-start' => self::PHP_OPEN_TAG . 'php include(',
                            'tag-end' => ');' . self::PHP_CLOSE_TAG,
                            default => self::PHP_OPEN_TAG . 'php include(' . ($tag_data[1] ?? '') . ');' . self::PHP_CLOSE_TAG
                        };
                    }
            ],
            'form' => [
                // Only the explicit <w:form> source tag enters the framework
                // form pipeline. The renderer still emits a native <form>.
                'w_only' => true,
                'tag-start' => 1,
                'tag-end' => 1,
                'attr' => [
                    'attributes' => 0,
                    'id' => 0,
                    'method' => 0,
                    'action' => 0,
                    'class' => 0,
                    'enctype' => 0,
                    'autocomplete' => 0,
                    'name' => 0,
                    'target' => 0,
                    'rel' => 0,
                    'accept-charset' => 0,
                    'role' => 0,
                    'style' => 0,
                    'novalidate' => 0,
                    'hidden' => 0,
                    'intent' => 0,
                    'csrf' => 0,
                    'captcha' => 0,
                ],
                // Dynamic parent templates are emitted through
                // renderRuntimeTag(). That path needs final HTML rather than a
                // second layer of PHP source code.
                'runtime_callback' => static function (
                    Template $template,
                    string $tagKey,
                    array $attributes,
                    string $content,
                ): string {
                    return \Weline\Framework\View\Form\FormRenderer::renderRuntime(
                        $template,
                        $attributes,
                        $content,
                    );
                },
                'callback' => static function ($tag_key, $config, $tag_data, $attributes): string {
                    if ($tag_key === 'tag-end') {
                        // End Fiber-local body capture started after open(), so captcha can
                        // replace data-weline-form-captcha-slot ahead of submit controls.
                        // Native ob_start is process-global and unsafe under WLS Fiber concurrency.
                        return self::PHP_OPEN_TAG
                            . 'php $Taglib__form_body = \\Weline\\Framework\\Runtime\\FiberOutputBuffer::endCapture();'
                            . ' if (!\\is_string($Taglib__form_body)) { $Taglib__form_body = \'\'; }'
                            . ' echo \\Weline\\Framework\\View\\Form\\FormRenderer::close($Taglib__form_body);'
                            . self::PHP_CLOSE_TAG;
                    }
                    if ($tag_key !== 'tag-start') {
                        return '';
                    }

                    $attributes = \is_array($attributes) ? $attributes : [];
                    foreach ($attributes as $attrName => $attrValue) {
                        if (
                            !\is_string($attrValue)
                            || !\Weline\Framework\View\Form\FormRenderer::isReservedLiteralAttributeValue(
                                (string)$attrName,
                                $attrValue,
                            )
                        ) {
                            continue;
                        }
                        $literal = \strtolower(\trim($attrValue));
                        if ($attrName === 'enctype') {
                            $literal = \trim($attrValue);
                        }
                        $attributes[$attrName] = '<?= ' . \var_export($literal, true) . ' ?>';
                    }
                    $compiledAttributes = \Weline\Framework\Taglib\AttributeCodeCompiler::attributes($attributes);
                    return self::PHP_OPEN_TAG . 'php ' . $compiledAttributes
                        . ' $Taglib__form_attributes = json_decode($Taglib__json, true);'
                        . ' echo \\Weline\\Framework\\View\\Form\\FormRenderer::open('
                        . 'is_array($Taglib__form_attributes) ? $Taglib__form_attributes : []'
                        . ');'
                        . ' \\Weline\\Framework\\Runtime\\FiberOutputBuffer::beginCapture();'
                        . self::PHP_CLOSE_TAG;
                },
            ],
            'var' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        switch ($tag_key) {
                            case '@tag()':
                            case '@tag{}':
                                $var_name = $this->varParser($tag_data[1]);
                                return self::PHP_OPEN_TAG . '=' . $var_name . self::PHP_CLOSE_TAG;
                            default:
                                $var_name = $this->varParser($this->checkVar($tag_data[2]));
                                return self::PHP_OPEN_TAG . '=' . $var_name . self::PHP_CLOSE_TAG;
                        }
                    }
            ],
            'pp' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        switch ($tag_key) {
                            case '@tag{}':
                            case '@tag()':
                                $var_name = $tag_data[1];
                                if (!str_starts_with($var_name, '$')) {
                                    $var_name .= '$' . $var_name;
                                }
                                $var_name = $this->varParser($var_name);
                                return self::PHP_OPEN_TAG . '=p(' . $var_name . ')' . self::PHP_CLOSE_TAG;
                            default:
                                $var_name = $tag_data[2];
                                if (!str_starts_with($var_name, '$')) {
                                    $var_name = '$' . $var_name;
                                }
                                $var_name = $this->varParser($var_name);
                                return self::PHP_OPEN_TAG . '=p(' . $var_name . ')' . self::PHP_CLOSE_TAG;
                        }
                    }
            ],
            'dd' => [
                // Native HTML <dd> (description list) must not be hijacked.
                // Debug dump only via <w:dd>…</w:dd>, @dd(var), @dd{var}.
                'w_only' => true,
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        if ($attributes) {
                            return $tag_data[0];
                        }
                        switch ($tag_key) {
                            case '@tag{}':
                            case '@tag()':
                                $var_name = $tag_data[1];
                                if (!str_starts_with($var_name, '$')) {
                                    $var_name = '$' . $var_name;
                                }
                                $var_name = $this->varParser($var_name);
                                return self::PHP_OPEN_TAG . '=dd(' . $var_name . ')' . self::PHP_CLOSE_TAG;
                            default:
                                $var_name = $tag_data[2];
                                if (!str_starts_with($var_name, '$')) {
                                    $var_name = '$' . $var_name;
                                }
                                $var_name = $this->varParser($var_name);
                                return self::PHP_OPEN_TAG . '=dd(' . $var_name . ')' . self::PHP_CLOSE_TAG;
                        }
                    }
            ],
            'count' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        if ($attributes) {
                            return $tag_data[0];
                        }
                        switch ($tag_key) {
                            case '@tag{}':
                            case '@tag()':
                                $var_name = $tag_data[1];
                                if (!str_starts_with($var_name, '$')) {
                                    $var_name .= '$' . $var_name;
                                }
                                $var_name = $this->varParser($var_name);
                                return self::PHP_OPEN_TAG . '=' . $var_name . '?count(' . $var_name . '):0' . self::PHP_CLOSE_TAG;
                            default:
                                $var_name = $tag_data[2];
                                if (!str_starts_with($var_name, '$')) {
                                    $var_name = '$' . $var_name;
                                }
                                $var_name = $this->varParser($var_name);
                                return self::PHP_OPEN_TAG . '=' . $var_name . '?count(' . $var_name . '):0' . self::PHP_CLOSE_TAG;
                        }
                    }
            ],
            
            'hook' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        // 优化：使用静态缓存 HookReader 实例，避免重复实例化（在函数最外层声明）
                        
                        // 处理成对标签的情况（支持 else）
                        if ($tag_key === 'tag') {
                            $content = $tag_data[2] ?? '';
                            
                            // 检查是否有 else 标签（支持多种格式）
                            $else_pattern = '/<(?:w:)?else\s*\/?>/i';
                            $has_else = preg_match($else_pattern, $content, $else_matches, PREG_OFFSET_CAPTURE) === 1;
                            
                            if ($has_else && isset($else_matches[0]) && is_array($else_matches[0]) && isset($else_matches[0][1])) {
                                // 分割内容：else 之前是 hook 名称，之后是 else 内容
                                $else_pos = is_int($else_matches[0][1]) ? $else_matches[0][1] : (int)$else_matches[0][1];
                                $else_match_str = $else_matches[0][0] ?? '';
                                $hook_name = trim(substr($content, 0, $else_pos));
                                // 移除 hook 名称中的所有空白字符（包括换行符、制表符等）
                                $hook_name = preg_replace('/\s+/', '', $hook_name);
                                $else_content = substr($content, $else_pos + strlen($else_match_str));
                            } else {
                                // 没有 else 标签的情况
                                // 支持简单格式：<w:hook>HookName</w:hook>
                                $trimmed_content = trim($content);
                                
                                // 检查是否包含 HTML 标签或 PHP 代码
                                $html_pos = strpos($content, '<');
                                $php_pos = strpos($content, self::PHP_OPEN_TAG);
                                
                                if ($html_pos === false && $php_pos === false) {
                                    // 没有 HTML 标签和 PHP 代码，直接作为 hook 名称处理
                                    // 移除所有空白字符（包括换行符、制表符等），只保留 hook 名称
                                    $hook_name = preg_replace('/\s+/', '', $trimmed_content);
                                    $else_content = '';
                                } else {
                                    // 可能内容中混入了 HTML 或其他内容
                                    // 找到第一个 HTML 标签或 PHP 代码的位置，在那之前提取 hook 名称
                                    $min_pos = false;
                                    if ($html_pos !== false) {
                                        $min_pos = $html_pos;
                                    }
                                    if ($php_pos !== false) {
                                        $min_pos = ($min_pos === false) ? $php_pos : min($min_pos, $php_pos);
                                    }
                                    if ($min_pos !== false) {
                                        $hook_name = trim(substr($content, 0, $min_pos));
                                        // 移除 hook 名称中的空白字符
                                        $hook_name = preg_replace('/\s+/', '', $hook_name);
                                        $else_content = substr($content, $min_pos);
                                    } else {
                                        // 如果没找到 HTML 或 PHP 标签，尝试提取 hook 名称（在遇到非合法字符前停止）
                                        $hook_name = preg_replace('/[^a-zA-Z0-9_.\-:].*$/', '', $trimmed_content);
                                        $hook_name = preg_replace('/\s+/', '', $hook_name);
                                        $else_content = '';
                                    }
                                }
                            }
                            
                            // 移除 else 内容开头可能存在的已编译的 <?php else: ?\>（AST 可能已将 <else/> 编译进子内容，导致返回的 fallback 含孤立 else 引发 ParseError）
                            $else_content = preg_replace('/^\s*<\?php\s*else\s*:?\s*\?>\s*/i', '', $else_content ?? '');
                            
                            // 统一清理 hook 名称，移除可能混入的 PHP 代码标签和 HTML 标签
                            $hook_name = preg_replace('/<\?php\s*else\s*:?\s*' . self::PHP_CLOSE_TAG . '/i', '', $hook_name);
                            $hook_name = preg_replace('/<\?=\s*else\s*' . self::PHP_CLOSE_TAG . '/i', '', $hook_name);
                            // 移除可能混入的 HTML 标签（防止 else 内容被错误包含）
                            $hook_name = preg_replace('/<[^>]+>/', '', $hook_name);
                            // 移除可能混入的 PHP 代码
                            $hook_name = preg_replace('/<\?[^?]+' . self::PHP_CLOSE_TAG . '/', '', $hook_name);
                            // 只保留 hook 名称（在遇到非合法字符前停止，防止包含后续内容）
                            $hook_name = preg_replace('/[^a-zA-Z0-9_.\-:].*$/', '', $hook_name);
                            $hook_name = trim($hook_name);
                            
                            // 检查 hook 是否存在
                            $hook_exists = false;
                            $hook_has_files = false;
                            
                            try {
                                // 使用 HookData 检查 hook 是否存在
                                $hook_exists = CompiledExtensionRegistry::hookExists($hook_name);
                                // 检查 hook 是否有实现文件
                                if ($hook_exists) {
                                    try {
                                        // 使用缓存的 HookReader 实例
                                        $hookReader = \Weline\Framework\Manager\ObjectManager::make(\Weline\Framework\Hook\Config\HookReader::class);
                                        $hookReader->setPath($hook_name);
                                        $hook_files = $hookReader->getFileList();
                                        $hook_has_files = !empty($hook_files);
                                    } catch (\Throwable $e) {
                                        // 如果检查失败，假设有文件（运行时处理）
                                        $hook_has_files = true;
                                    }
                                }
                            } catch (\Throwable $e) {
                                // HookData 不可用时，继续执行
                            }
                            
                            // 如果 hook 存在且有实现文件，返回 hook 调用代码
                            if ($hook_exists && $hook_has_files) {
                                $hook_comment = '';
                                // 在开发环境下，检查 hook 是否有规约
                                if (defined('DEV') && DEV) {
                                    try {
                                        // 在开发环境下，如果 generated/hooks.php 不存在，提示需要运行 setup:upgrade
                                        $registryFile = BP . 'generated' . DIRECTORY_SEPARATOR . 'hooks.php';
                                        if (!file_exists($registryFile)) {
                                            throw new \Exception(
                                                sprintf(
                                                    'Hook 注册表文件不存在，请先运行 php bin/w setup:upgrade 命令收集注册表信息。'
                                                )
                                            );
                                        }
                                        
                                        // 如果钩子没有规约，提示需要运行 setup:upgrade
                                        if (!CompiledExtensionRegistry::hookHasSpec($hook_name)) {
                                            // 重新检查
                                            if (!CompiledExtensionRegistry::hookHasSpec($hook_name)) {
                                                // 解析模块名
                                                $moduleName = '';
                                                if (str_contains($hook_name, '::')) {
                                                    // 新格式：ModuleName::area::type::component::position
                                                    $parts = explode('::', $hook_name);
                                                    $moduleName = $parts[0] ?? '';
                                                } else {
                                                    // 简单格式：尝试从注册表中查找所属模块
                                                    $hookModule = CompiledExtensionRegistry::hookModule($hook_name);
                                                    if ($hookModule) {
                                                        $moduleName = $hookModule;
                                                    } else {
                                                        // 如果找不到，提示用户需要定义规约
                                                        $moduleName = '相关模块';
                                                    }
                                                }
                                                
                                                // 在开发环境下抛出异常
                                                throw new \Exception(
                                                    sprintf(
                                                        'Hook 未定义规约：%s。请在模块 %s 的 hook.php 文件中定义此 hook 的规约。',
                                                        $hook_name,
                                                        $moduleName
                                                    )
                                                );
                                            }
                                        }
                                    } catch (\Throwable $e) {
                                        // 如果是我们主动抛出的异常（hook 未定义规约），继续抛出
                                        if (str_contains($e->getMessage(), 'Hook 未定义规约')) {
                                            throw $e;
                                        }
                                        // 如果 HookRegistry 不可用，记录错误但继续执行
                                    }
                                    
                                    // 在开发模式下，获取 hook 实现文件列表并添加注释
                                    try {
                                        // 使用缓存的 HookReader 实例
                                        $hookReader = \Weline\Framework\Manager\ObjectManager::make(\Weline\Framework\Hook\Config\HookReader::class);
                                        $hookReader->setPath($hook_name);
                                        // 获取原始文件列表（不使用 callback，获取绝对路径）
                                        $hook_files_raw = $hookReader->getFileList(function($modules_files) {
                                            return $modules_files; // 返回原始格式
                                        });
                                        
                                        if (!empty($hook_files_raw)) {
                                            $hook_comment = "<!-- Hook: {$hook_name} -->\n";
                                            $hook_comment .= "<!-- Hook 实现来源（开发模式显示）:\n";
                                            foreach ($hook_files_raw as $module => $file) {
                                                // 提取相对路径（相对于项目根目录）
                                                if (strpos($file, BP) === 0) {
                                                    $relativePath = str_replace(BP, '', $file);
                                                    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
                                                } else {
                                                    // 如果已经是相对路径格式（Module::path），直接使用
                                                    $relativePath = str_replace($module . '::', '', $file);
                                                }
                                                
                                                $hook_comment .= "  - 模块: {$module}\n";
                                                $hook_comment .= "    文件: {$relativePath}\n";
                                                
                                                // 检查是否有 hover 相关的 CSS 类
                                                $cssClass = str_replace(['::', '-'], ['-', '-'], $hook_name);
                                                $hook_comment .= "    CSS 类: .{$cssClass}, .header-{$cssClass}\n";
                                            }
                                            $hook_comment .= "  Hover 展开: 检查 CSS 中是否有 .header-{$hook_name}:hover 或相关 hover 样式\n";
                                            $hook_comment .= "-->\n";
                                            
                                            if (!$has_else) {
                                                return self::emitCompiledHookPhp($hook_name, $attributes, $hook_comment);
                                            }
                                        }
                                    } catch (\Throwable $e) {
                                        // 如果获取文件列表失败，继续执行但不添加注释
                                    }
                                }

                                // Production bake: inline contributor com PHP (never HTML snapshots).
                                $baked = HookCompiledPhpInliner::tryEmit($hook_name, $attributes);
                                if ($baked !== null) {
                                    return $hook_comment . $baked;
                                }

                                // 有实现文件且声明了 <else/>：运行时 opt-in fallback（structured HookResult；非 debug 触发）
                                if ($has_else) {
                                    return $hook_comment
                                        . self::PHP_OPEN_TAG
                                        . 'php $__w_hr=method_exists($this,\'getHookResult\')?$this->getHookResult(\'' . $hook_name . '\', false, true):null;'
                                        . ' if(!$__w_hr instanceof \\Weline\\Framework\\Hook\\HookRenderResult || $__w_hr->shouldUseFallback()): '
                                        . self::PHP_CLOSE_TAG
                                        . $else_content
                                        . self::PHP_OPEN_TAG
                                        . 'php else: echo $__w_hr->html; endif; '
                                        . self::PHP_CLOSE_TAG;
                                }
                                
                                return self::emitCompiledHookPhp($hook_name, $attributes);
                            } else {
                                // hook 不存在或没有实现文件，返回 else 内容
                                // 注意：<else/> 在 hook 标签中只用作切分，不需要转换为 PHP else
                                // 返回的 else_content 中不包含用于切分的 <else/> 标签
                                // 如果 else_content 中有其他 <else/>，由 tagReplace 的后续处理来处理
                                return $else_content;
                            }
                        } else {
                            // 单标签情况：支持 @hook()、@hook{}，以及 <w:hook name="Module::..."/>（自闭合时 rawContent 为空，名称在属性上）
                            if ($tag_key === 'tag-self-close-with-attrs' && isset($attributes['name']) && (string)$attributes['name'] !== '') {
                                $hook_name = trim((string)$attributes['name']);
                                $hook_name = preg_replace('/<[^>]+>/', '', $hook_name);
                                $hook_name = preg_replace('/<\?[^?]+\?>/', '', $hook_name);
                                $hook_name = preg_replace('/[^a-zA-Z0-9_.\-:].*$/', '', $hook_name);
                                $hook_name = trim($hook_name);
                            } elseif ($tag_key === '@tag()' || $tag_key === '@tag{}') {
                                $hook_name = trim($tag_data[1] ?? '');
                                
                                // 对于 @hook() 或 @hook{} 格式，括号/花括号内的内容应该就是 hook 名称
                                // 但是可能包含后续内容（如另一个 @hook() 调用），需要清理
                                
                                // 先检查是否包含后续的 @hook( 或 @hook{ 或其他标签调用
                                // 如果包含，只保留第一个 hook 名称部分（在遇到后续 hook 调用之前截断）
                                $next_hook_pos = strpos($hook_name, '@hook(');
                                if ($next_hook_pos === false) {
                                    $next_hook_pos = strpos($hook_name, '@hook{');
                                }
                                if ($next_hook_pos !== false) {
                                    $hook_name = trim(substr($hook_name, 0, $next_hook_pos));
                                }
                                
                                // 移除可能混入的 PHP 代码标签和 HTML 标签
                                $hook_name = preg_replace('/<\?php\s*else\s*:?\s*\?>/i', '', $hook_name);
                                $hook_name = preg_replace('/<\?=\s*else\s*\?>/i', '', $hook_name);
                                // 移除可能混入的 HTML 标签
                                $hook_name = preg_replace('/<[^>]+>/', '', $hook_name);
                                // 移除可能混入的 PHP 代码
                                $hook_name = preg_replace('/<\?[^?]+\?>/', '', $hook_name);
                                
                                // 只保留 hook 名称（在遇到非合法字符前停止）
                                // hook 名称允许字母、数字、下划线、点号、连字符、冒号。
                                // 遇到空格、括号等字符时，应该截断
                                $hook_name = preg_replace('/[^a-zA-Z0-9_.\-:].*$/', '', $hook_name);
                                $hook_name = trim($hook_name);
                                
                                // 在开发环境下，检查 hook 是否有规约（在 hook.php 中定义）
                                // 统一要求所有 hook 都必须定义规约
                                // 再次清理 hook 名称，确保没有混入其他内容
                                $hook_name = preg_replace('/<[^>]+>/', '', $hook_name); // 移除 HTML 标签
                                $hook_name = preg_replace('/<\?[^?]+\?>/', '', $hook_name); // 移除 PHP 代码
                                // 只保留 hook 名称（在遇到非合法字符前停止，防止包含后续内容）
                                $hook_name = preg_replace('/[^a-zA-Z0-9_.\-:].*$/', '', $hook_name);
                                $hook_name = trim($hook_name);
                            } else {
                                // 其他格式（向后兼容）
                                $hook_name = trim($tag_data[1] ?? '');
                                $hook_name = preg_replace('/[^a-zA-Z0-9_.\-:].*$/', '', $hook_name);
                                $hook_name = trim($hook_name);
                            }
                            
                            // 自闭合元素形态与 V3 编译器契约一致：无规约也保留运行期
                            // getHook（HookTag.php「自闭合/name 属性形态...不能静默空串」）。
                            if (defined('DEV') && DEV
                                && $tag_key !== 'tag-self-close'
                                && $tag_key !== 'tag-self-close-with-attrs'
                            ) {
                                try {
                                    // 在开发环境下，如果 generated/hooks.php 不存在，提示需要运行 setup:upgrade
                                    $registryFile = BP . 'generated' . DIRECTORY_SEPARATOR . 'hooks.php';
                                    if (!file_exists($registryFile)) {
                                        throw new \Exception(
                                            sprintf(
                                                'Hook 注册表文件不存在，请先运行 php bin/w setup:upgrade 命令收集注册表信息。'
                                            )
                                        );
                                    }
                                    
                                    if (!CompiledExtensionRegistry::hookHasSpec($hook_name)) {
                                        // 解析模块名
                                        $moduleName = '';
                                        if (str_contains($hook_name, '::')) {
                                            // 新格式：ModuleName::area::type::component::position
                                            $parts = explode('::', $hook_name);
                                            $moduleName = $parts[0] ?? '';
                                        } else {
                                            // 简单格式：尝试从注册表中查找所属模块
                                            $hookModule = CompiledExtensionRegistry::hookModule($hook_name);
                                            if ($hookModule) {
                                                $moduleName = $hookModule;
                                            } else {
                                                // 如果找不到，提示用户需要定义规约
                                                $moduleName = '相关模块';
                                            }
                                        }
                                        
                                        // 在开发环境下抛出异常
                                        throw new \Exception(
                                            sprintf(
                                                'Hook 未定义规约：%s。请在模块 %s 的 hook.php 文件中定义此 hook 的规约。',
                                                $hook_name,
                                                $moduleName
                                            )
                                        );
                                    }
                                } catch (\Throwable $e) {
                                    // 如果是我们主动抛出的异常（hook 未定义规约），继续抛出
                                    if (str_contains($e->getMessage(), 'Hook 未定义规约')) {
                                        throw $e;
                                    }
                                    // 如果 HookRegistry 不可用，记录错误但继续执行
                                    // 这样可以在运行时处理
                                }
                            }
                        
                        // 在编译阶段尝试检查 hook 是否有实现文件（用于开发模式注释）
                        // 但即使没有找到文件，也生成 getHook() 调用，让运行时处理
                        $hook_files = [];
                        try {
                            // 使用缓存的 HookReader 实例
                            $hookReader = \Weline\Framework\Manager\ObjectManager::make(\Weline\Framework\Hook\Config\HookReader::class);
                            $hookReader->setPath($hook_name);
                            $hook_files = $hookReader->getFileList();
                        } catch (\Throwable $e) {
                            // 如果检查失败（例如 Hook 模块未安装或 HookReader 不可用），继续生成 PHP 代码
                            // 这样可以在运行时处理
                        }
                        
                        // 在开发模式下，如果有实现文件，添加 hook 实现来源注释
                        if (defined('DEV') && DEV && !empty($hook_files)) {
                            $hook_comment = "<!-- Hook: {$hook_name} -->\n";
                            $hook_comment .= "<!-- Hook 实现来源（开发模式显示）:\n";
                            foreach ($hook_files as $module => $file) {
                                // 提取相对路径
                                if (strpos($file, BP) === 0) {
                                    $relativePath = str_replace(BP, '', $file);
                                    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
                                } else {
                                    // 如果已经是相对路径格式（Module::path），直接使用
                                    $relativePath = str_replace($module . '::', '', $file);
                                }
                                
                                $hook_comment .= "  - 模块: {$module}\n";
                                $hook_comment .= "    文件: {$relativePath}\n";
                                
                                // 检查是否有 hover 相关的 CSS 类
                                $cssClass = str_replace(['::', '-'], ['-', '-'], $hook_name);
                                $hook_comment .= "    CSS 类: .{$cssClass}, .header-{$cssClass}\n";
                            }
                            $hook_comment .= "  Hover 展开: 检查 CSS 中是否有 .header-{$hook_name}:hover 或相关 hover 样式\n";
                            $hook_comment .= "-->\n";
                            
                            return self::emitCompiledHookPhp($hook_name, $attributes, $hook_comment);
                        }
                        
                        // 始终生成 PHP 代码，让运行时处理 hook 文件查找
                        // 即使编译时没有找到文件，运行时可能能找到（因为缓存可能已更新）
                        // Production may bake include() of contributor com PHP instead of getHook().
                        return self::emitCompiledHookPhp($hook_name, $attributes);
                        }
                    }
            ],
            'if' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'attr' => ['condition' => 1],
                'callback' => function ($tag_key, $config, $tag_data, $attributes) {
                    $result = '';
                    switch ($tag_key) {
                        // @if{$a === 1=><li><var>$a</var></li>|$a===2=><li><var>$a</var></li>}
                        case '@tag{}':
                        case '@tag()':
                            $content_arr = explode('|', $tag_data[1]);
                            foreach ($content_arr as $key => $item) {
                                $content_arr[$key] = explode('=>', $item);
                            }
                            if (1 === count($content_arr)) {
                                $condition = $this->varParser($content_arr[0][0]);
                                $result = self::PHP_OPEN_TAG . 'php if(' . $condition . '):echo ' . $content_arr[0][1] . ';endif;' . self::PHP_CLOSE_TAG;
                            } else {
                                foreach ($content_arr as $key => $data) {
                                    // 统一转成数组，避免在 count() / 下标访问时出现字符串类型
                                    $dataArray = (array)$data;
                                    if (0 === $key) {
                                        $condition = $this->varParser($dataArray[0]);
                                        $result = self::PHP_OPEN_TAG . 'php if(' . $condition . '):echo ' . $dataArray[1] . ';';
                                    } else {
                                        if (count($dataArray) > 1) {
                                            $condition = $this->varParser($dataArray[0]);
                                            $result .= " elseif($condition):echo " . $dataArray[1] . ';';
                                        } else {
                                            $result .= ' else: echo ' . $dataArray[0] . ';';
                                        }
                                    }
                                    if (end($content_arr) === $data) {
                                        $result .= ' endif;' . self::PHP_CLOSE_TAG;
                                    }
                                }
                            }
                            break;
                        case 'tag-self-close-with-attrs':
                            $template_html = htmlentities($tag_data[0]);
                            throw new TemplateException(__("if没有自闭合标签:[{$template_html}]。示例：%{1}", htmlentities('<if condition="$a>$b"><var>a</var><elseif condition="$b>$a"/><var>b</var><else/><var>a</var><var>b</var></if>')));
                        case 'tag-start':
                            # 排除非if和属性标签的情况
                            if (str_starts_with($tag_data[0], '<if ') || str_starts_with($tag_data[0], '<w:if ')) {
                                if (!isset($attributes['condition'])) {
                                    if (str_starts_with($tag_data[0], '<if ')) {
                                        $template_html = htmlentities($tag_data[0]);
                                        throw new TemplateException(__("if标签缺少condition条件属性:[{$template_html}]，示例：%{1}", htmlentities('<if condition="$a>$b"><var>a</var><elseif condition="$b>$a"/><var>b</var><else/><var>a</var><var>b</var></if>')));
                                    }
                                }
                                $condition = $this->varParser($attributes['condition']);
                                $result = self::PHP_OPEN_TAG . 'php if(' . $condition . '):' . self::PHP_CLOSE_TAG;
                                break;
                            }
                            $result = $tag_data[0];
                            break;
                        case 'tag-end':
                            $result = self::PHP_OPEN_TAG . 'php endif;' . self::PHP_CLOSE_TAG;
                            break;
                        default:
                    }
                    return $result;
                }
            ],
            'elseif' => [
                'attr' => ['condition' => 1],
                'tag-self-close-with-attrs' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        $result = '';
                        switch ($tag_key) {
                            // @if{$a === 1=><li><var>$a</var></li>|$a===2=><li><var>$a</var></li>}
                            case '@tag{}':
                            case '@tag()':
                                $template_html = htmlentities($tag_data[0]);
                                throw new TemplateException(__("elseif没有@elseif()和@elseif{}用法:[{$template_html}]。示例：%{1}", htmlentities('<if condition="$a>$b"><var>a</var><elseif condition="$b>$a"/><var>b</var><else/><var>a</var><var>b</var></if>')));
                            case 'tag-self-close-with-attrs':
                                $condition = $this->varParser($this->checkVar($attributes['condition']));
                                $result = self::PHP_OPEN_TAG . 'php elseif(' . $condition . '):' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                        }
                        return $result;
                    }],
            'else' => [
                'tag-self-close' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        $result = '';
                        switch ($tag_key) {
                            // @if{$a === 1=><li><var>$a</var></li>|$a===2=><li><var>$a</var></li>}
                            case '@tag{}':
                            case '@tag()':
                                $template_html = htmlentities($tag_data[0]);
                                throw new TemplateException(__("elseif没有@elseif()和@elseif{}用法:[{$template_html}]。示例：%{1}", htmlentities('<if condition="$a>$b"><var>a</var><elseif condition="$b>$a"/><var>b</var><else/><var>a</var><var>b</var></if>')));
                            // <else/> - 支持自闭合和非自闭合形式
                            case 'tag-self-close':
                                // 如果有子内容（标签被错误识别为非自闭合时），也一起输出
                                $content = $tag_data[2] ?? '';
                                $result = self::PHP_OPEN_TAG . 'php else:' . self::PHP_CLOSE_TAG . $content;
                                break;
                            default:
                        }
                        return $result;
                    }],
            'empty' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' => function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                    switch ($tag_key) {
                        // @empty{$name|<li>空的</li>}
                        case '@tag{}':
                        case '@tag()':
                            $content_arr = explode('|', $tag_data[1]);
                            $name = $this->varParser($this->checkVar($content_arr[0]));
                            return self::PHP_OPEN_TAG . 'php if(empty(' . $name . '))echo \'' . $template->tmp_replace(trim($content_arr[1] ?? '')) . '\'' . self::PHP_CLOSE_TAG;
                        case 'tag-start':
                            if (!isset($attributes['name'])) {
                                $template_html = htmlentities($tag_data[0]);
                                throw new TemplateException(__("empty标签需要设置name属性:[{$template_html}] 例如：%{1}", htmlentities('<empty name="catalogs"><li>没有数据</li></empty>')));
                            }
                            $name = $this->varParser($this->checkVar($attributes['name']));
                            return self::PHP_OPEN_TAG . 'php if(empty(' . $name . ')): ' . self::PHP_CLOSE_TAG;
                        case 'tag-end':
                            return self::PHP_OPEN_TAG . 'php endif; ' . self::PHP_CLOSE_TAG;
                        default:
                            return '';
                    }
                }
            ],
            'notempty' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' => function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                    switch ($tag_key) {
                        // @empty{$name|<li>空的</li>}
                        case '@tag{}':
                        case '@tag()':
                            $content_arr = explode('|', $tag_data[1]);
                            $name = $this->varParser($this->checkVar($content_arr[0]));
                            return self::PHP_OPEN_TAG . 'php if(!empty(' . $name . '))echo \'' . $template->tmp_replace(trim($content_arr[1] ?? '')) . '\'' . self::PHP_CLOSE_TAG;
                        case 'tag-start':
                            if (!isset($attributes['name'])) {
                                $template_html = htmlentities($tag_data[0]);
                                throw new TemplateException(__("empty标签需要设置name属性:[$template_html]例如：%{1}", htmlentities('<empty name="catalogs"><li>没有数据</li></empty>')));
                            }
                            $name = $this->varParser($this->checkVar($attributes['name']));
                            return self::PHP_OPEN_TAG . 'php if(!empty(' . $name . ') ): ' . self::PHP_CLOSE_TAG;
                        case 'tag-end':
                            return self::PHP_OPEN_TAG . 'php endif; ' . self::PHP_CLOSE_TAG;
                        default:
                            return '';
                    }
                }
            ],
            'has' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' => function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                    switch ($tag_key) {
                        // @empty{$name|<li>空的</li>}
                        case '@tag{}':
                        case '@tag()':
                            $content_arr = explode('|', $tag_data[1]);
                            foreach ($content_arr as $key => $item) {
                                $content_arr[$key] = explode('=>', $item);
                            }
                            if (1 === count($content_arr)) {
                                $name = $this->varParser($content_arr[0][0]);
                                $result = self::PHP_OPEN_TAG . 'php if(!empty(' . $name . ')):echo ' . $content_arr[0][1] . ';endif;' . self::PHP_CLOSE_TAG;
                            } else {
                                $result = '';
                                foreach ($content_arr as $key => $data) {
                                    // 统一转为数组，避免 count()/下标访问时类型为 string
                                    $dataArray = (array)$data;
                                    if (0 === $key) {
                                        $name = $this->varParser($dataArray[0]);
                                        $result = self::PHP_OPEN_TAG . 'php if(!empty(' . $name . ')):echo ' . $dataArray[1] . ';';
                                    } else {
                                        if (count($dataArray) > 1) {
                                            $name = $this->varParser($dataArray[0]);
                                            $result .= ' elseif(!empty(' . $name . ')):echo ' . $dataArray[1] . ';';
                                        } else {
                                            $result .= ' else: echo ' . $dataArray[0] . ';';
                                        }
                                    }
                                    if (end($content_arr) === $data) {
                                        $result .= ' endif;' . self::PHP_CLOSE_TAG;
                                    }
                                }
                            }
                            return $result;
                        //                            $content_arr = explode('|', $tag_data[1]);
                        //                            $name        = $this->varParser($this->checkVar($content_arr[0]));
                        /*                            return $phpOpen . 'php if(!empty(' . $name . '))echo \'' . $template->tmp_replace(trim($content_arr[1] ?? '')) . '\'' . $phpClose;*/
                        case 'tag-start':
                            if (!isset($attributes['name'])) {
                                $template_html = htmlentities($tag_data[0]);
                                throw new TemplateException(__("has标签需要设置name属性:[$template_html]例如：%{1}", htmlentities('<has name="catalogs"><li>有数据</li><else/>没数据</has>')));
                            }
                            $name = $this->varParser($this->checkVar($attributes['name']));
                            return self::PHP_OPEN_TAG . 'php if(!empty(' . $name . ') ): ' . self::PHP_CLOSE_TAG;
                        case 'tag-end':
                            return self::PHP_OPEN_TAG . 'php endif; ' . self::PHP_CLOSE_TAG;
                        default:
                            return '';
                    }
                }
            ],
            'block' => [
                'doc' => '@block{Vendor\Module\Block\Demo|Vendor_Module::block/demo.phtml}或者@block(Vendor\Module\Block\Demo|Vendor_Module::block/demo.phtml)或者' . htmlentities('<block class="Vendor\Module\Block\Demo" template="Vendor_Module::block/demo.phtml"/>') . '或者' . htmlentities('<block>Vendor\Module\Block\Demo|Vendor_Module::block/demo.phtml</block>'),
                'tag' => 1,
                'attr' => ['class' => 0, 'template' => 0, 'cache' => 0],
                'tag-self-close' => 1,
                'tag-self-close-with-attrs' => 1,
                // AST CodeGenerator 对动态属性 block 会走 renderRuntimeTag；必须直接执行而非再吐 PHP 源码。
                'runtime_callback' => static function (
                    Template $template,
                    string $tagKey,
                    array $attributes,
                    string $content,
                ): string {
                    if ($tagKey !== 'tag-self-close' && $tagKey !== 'tag-self-close-with-attrs') {
                        return '';
                    }
                    if ((!isset($attributes['class']) || !$attributes['class']) && isset($attributes['value']) && $attributes['value']) {
                        $attributes['class'] = $attributes['value'];
                        unset($attributes['value']);
                    }
                    if (!isset($attributes['class']) || !$attributes['class']) {
                        return '';
                    }
                    $vars = [];
                    if (!empty($attributes['vars'])) {
                        foreach (explode(',', (string)$attributes['vars']) as $varName) {
                            $varName = trim($varName);
                            if ($varName === '') {
                                continue;
                            }
                            $value = $template->getData($varName);
                            if ($value === null) {
                                $value = w_env('template.' . $varName);
                            }
                            if ($value === null && isset($GLOBALS[$varName])) {
                                $value = $GLOBALS[$varName];
                            }
                            $vars[$varName] = $value;
                        }
                    }
                    try {
                        return framework_view_process_block($attributes, $vars);
                    } catch (\Throwable $e) {
                        return '';
                    }
                },
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        // 属性里的 __PHP_N__ 只能由本次编译的 extractor 还原。
                        $compileExtractor = $config[self::COMPILE_EXTRACTOR_KEY] ?? null;
                        // 防止非预期 tag_key 分支未赋值就 return：避免 Undefined variable warning。
                        $result = '';
                        switch ($tag_key) {
                            //<block>Vendor\Module\Block\Demo|template=Vendor_Module::block/demo.phtml|cache=300</block>
                            case 'tag':
                                $data = explode('|', $tag_data[2]);
                                $data = array_merge($data, $attributes);
                                $result = self::PHP_OPEN_TAG . 'php echo framework_view_process_block(' . $this->exportBlockProcessAttributes($data, $compileExtractor) . ');' . self::PHP_CLOSE_TAG;
                                break;
                            // @block{Vendor\Module\Block\Demo|Vendor_Module::block/demo.phtml}
                            case '@tag{}':
                            case '@tag()':
                                $data = explode('|', $tag_data[1]);
                                if (!isset($data[0]) || !$data[0]) {
                                    $template_html = htmlentities($tag_data[0]);
                                    throw new TemplateException(
                                        __(
                                            "@block标签语法使用错误：未指定block类:[{$template_html}]。示例：%{1}或者%{2}",
                                            [htmlentities('@block(Vendor\Module\Block\Demo|template=Vendor_Module::block/demo.phtml)'), htmlentities('@block{Vendor\Module\Block\Demo|template=Vendor_Module::block/demo.phtml}')]
                                        )
                                    );
                                }
                                $result = self::PHP_OPEN_TAG . 'php echo framework_view_process_block(' . $this->exportBlockProcessAttributes($data, $compileExtractor) . ');' . self::PHP_CLOSE_TAG;
                                break;
                            // <block class='Vendor\Module\Block\Demo' template='Vendor_Module::templates/demo.phtml'/>
                            // AST 自闭合使用 tag-self-close；旧解析器用 tag-self-close-with-attrs。
                            case 'tag-self-close':
                            case 'tag-self-close-with-attrs':
                                // 支持内联格式：@block(ClassName) 会设置 value 属性
                                // 将 value 属性作为 class 的备选
                                if ((!isset($attributes['class']) || !$attributes['class']) && isset($attributes['value']) && $attributes['value']) {
                                    $attributes['class'] = $attributes['value'];
                                    unset($attributes['value']);
                                }
                                
                                if (!isset($attributes['class']) || !$attributes['class']) {
                                    $template_html = htmlentities($tag_data[0]);
                                    throw new TemplateException(__("block标签语法使用错误:[{$template_html}]：未指定block类。示例：%{1}", htmlentities("<block class='Vendor\Module\Block\Demo' template='Vendor_Module::templates/demo.phtml' vars='item|pageSize|page'/>")));
                                }
                                // 变量导入
                                $vars_string = '[';
                                if (isset($attributes['vars'])) {
                                    $vars = explode(',', $attributes['vars']);
                                    foreach ($vars as $key => $var) {
                                        $var_name = trim($var);
                                        $var = '$' . $var_name;
                                        $vars_string .= "'$var_name'=>&$var,";
                                    }
                                }
                                $vars_string .= ']';
                                $result = self::PHP_OPEN_TAG . 'php echo framework_view_process_block(' . $this->exportBlockProcessAttributes($attributes, $compileExtractor) . ',$vars=' . $vars_string . ');' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                        }
                        return $result;
                    }
            ],
            'foreach' => [
                'attr' => ['name' => 1, 'key' => 0, 'item' => 0],
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' => function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                    switch ($tag_key) {
                        // @foreach{$name as $key=>$v|<li><var>$k</var>:<var>$v</var></li>}
                        case '@tag{}':
                        case '@tag()':
                            $content_arr = explode('|', $tag_data[1]);
                            $foreach_str = $this->varParser($this->checkVar($content_arr[0]));
                            return self::PHP_OPEN_TAG . 'php
                        foreach(' . $foreach_str . '){
                        ' . self::PHP_CLOSE_TAG . '
                            ' . $template->tmp_replace($content_arr[1] ?? '') . '
                            ' . self::PHP_OPEN_TAG . 'php
                        }
                        ' . self::PHP_CLOSE_TAG;
                        case 'tag-self-close-with-attrs':
                            $template_html = htmlentities($tag_data[0]);
                            throw new TemplateException(__("foreach没有自闭合标签:[{$template_html}]。示例：%{1}", htmlentities('<foreach name="catalogs" key="key" item="v"><li><var>name</var></li></foreach>')));
                        case 'tag-start':
                            if (!isset($attributes['item'])) {
                                $attributes['item'] = 'v';
                            }
                            if (!isset($attributes['name'])) {
                                $template_html = htmlentities($tag_data[0]);
                                throw new TemplateException(__("foreach标签需要指定要循环的变量name属性:[{$template_html}]。例如：需要循环catalogs变量则%{1}", htmlentities('<foreach name="catalogs" key="key" item="v"><li><var>name</var></li></foreach>')));
                            }
                            foreach ($attributes as $key => $attribute) {
                                $attributes[$key] = $this->checkVar($attribute);
                            }
                            $vars = $this->varParser($this->checkVar($attributes['name']));
                            $k_i = isset($attributes['key']) ? $attributes['key'] . ' => ' . $attributes['item'] : $attributes['item'];
                            return self::PHP_OPEN_TAG . 'php foreach(' . $vars . ' as ' . $k_i . '):' . self::PHP_CLOSE_TAG;
                        case 'tag-end':
                            return self::PHP_OPEN_TAG . 'php endforeach;' . self::PHP_CLOSE_TAG;
                        default:
                            return '';
                    }
                }
            ],
            // 内置控制流标签，由 CodeGenerator 处理
            'while' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'attr' => ['condition' => 1],
            ],
            'switch' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'attr' => ['value' => 1],
            ],
            'case' => [
                'tag-start' => 1,
                'tag-end' => 1,
                'tag-self-close' => 1,
                'attr' => ['value' => 1],
            ],
            'static' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        // 编译期 tag_data[1]=路径；运行时 tag_data[1]=rawAttributes、tag_data[2]=路径
                        $path = trim($tag_data[1] ?? '') ?: trim($tag_data[2] ?? '');
                        return match ($tag_key) {
                            'tag' => $template->fetchTagSource('statics', $path),
                            default => $template->fetchTagSource('statics', $path)
                        };
                    }
            ],
            'template' => [
                'tag' => 1,
                'attr' => ['enable' => 0, 'name' => 0],
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $enable = $attributes['enable'] ?? 1;
                        if (!$enable or ($enable === 'false')) {
                            $template_string = $tag_data[0] ?? '';
                            $target_template = $tag_data[2] ?? $attributes['name'] ?? '';
                            return "<!-- 模块被禁用：{$target_template} 原始模板：{$template_string}-->";
                        }
                        // 优先从 name 属性获取模板路径，然后从 tag_data 或 content 获取
                        // tag_data 结构：[0] = 原始标签HTML, [1] = rawAttributes, [2] = content（子内容）
                        $templatePath = '';
                        if ($tag_key === 'tag' || $tag_key === 'tag-self-close' || $tag_key === 'tag-start') {
                            // <w:template name="..."/> 或 <template>path</template> 或 <w:template>path</w:template>
                            // 优先使用 name 属性，然后使用标签内容（tag_data[2]）
                            $templatePath = $attributes['name'] ?? trim($tag_data[2] ?? '');
                        } else {
                            // @template(...) 格式
                            $templatePath = $tag_data[1] ?? '';
                        }
                        
                        $templatePath = trim($templatePath);
                        if (empty($templatePath)) {
                            return "<!-- 警告：template 标签缺少模板路径 -->";
                        }
                        
                        return file_get_contents($template->fetchTagSource(\Weline\Framework\View\Data\DataInterface::dir_type_TEMPLATE, $templatePath));
                    }
            ],
            // <w:partial-once path="Module::…/card.phtml" var="$_w_card"/>
            // Emits a one-time resolve(); loop bodies should $this->include($var, $data).
            'partial-once' => [
                'tag' => 1,
                'tag-self-close' => 1,
                'attr' => ['path' => 1, 'var' => 0],
                'callback' =>
                    static function ($tag_key, $config, $tag_data, $attributes): string {
                        $path = \trim((string)($attributes['path'] ?? ''));
                        if ($path === '') {
                            $path = \trim((string)($tag_data[2] ?? $tag_data[1] ?? ''));
                        }
                        if ($path === '') {
                            return '<!-- warning: partial-once missing path -->';
                        }
                        $var = \trim((string)($attributes['var'] ?? '$_weline_partial_once_path'));
                        if (!\preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $var)) {
                            return '<!-- warning: partial-once var must be a simple $identifier -->';
                        }
                        $pathExport = \var_export($path, true);

                        return self::PHP_OPEN_TAG . 'php ' . $var . ' = $this->resolve(' . $pathExport . ');' . self::PHP_CLOSE_TAG;
                    }
            ],
            'js' => [
                'tag' => 1,
                'attr' => ['type' => 0, 'async' => 0, 'defer' => 0, 'crossorigin' => 0, 'integrity' => 0, 'nomodule' => 0, 'id' => 0, 'class' => 0, 'data-*' => 0],
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $raw1 = trim((string)($tag_data[1] ?? ''));
                        $raw2 = trim((string)($tag_data[2] ?? ''));
                        // 若 [1] 是路径（含 :: 或 /），不能当 HTML 属性；属性优先用 $attributes
                        $looksLikePath = $raw1 !== '' && (str_contains($raw1, '::') || str_contains($raw1, '/'));
                        $filteredAttrs = '';
                        if (!$looksLikePath && $raw1 !== '') {
                            $filteredAttrs = preg_replace('/[a-zA-Z_][\w]*::[^\s>]*/u', '', $raw1);
                            $filteredAttrs = trim((string)$filteredAttrs);
                        }
                        if ($filteredAttrs === '' && is_array($attributes) && $attributes !== []) {
                            $parts = [];
                            foreach ($attributes as $attrName => $attrValue) {
                                $name = trim((string)$attrName);
                                if ($name === '' || !preg_match('/^[a-zA-Z_:][\w:.-]*$/', $name)) {
                                    continue;
                                }
                                if ($attrValue === true || $attrValue === '' || $attrValue === null) {
                                    $parts[] = $name;
                                    continue;
                                }
                                $parts[] = $name . '="' . htmlspecialchars((string)$attrValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                            }
                            $filteredAttrs = implode(' ', $parts);
                        }
                        if ($filteredAttrs !== '') {
                            $filteredAttrs = ' ' . $filteredAttrs;
                        }
                        // 成对标签：编译期 [1]=路径或属性，[2]=内容路径；取有路径语义的一方
                        $path = ($looksLikePath ? $raw1 : '') ?: ($raw2 !== '' ? $raw2 : $raw1);
                        $path = trim($path);
                        if ($path === '' && defined('DEV') && DEV) {
                            throw new \Weline\Framework\View\Exception\TemplateException(__('<js> 标签路径不能为空，示例：%{1}', ['<js type="module">Vendor_Module::assets/js/app.js</js>']));
                        }
                        $url = $template->fetchTagSource(\Weline\Framework\View\Data\DataInterface::dir_type_STATICS, $path);
                        if (defined('DEV') && DEV && preg_match('#/view/statics/\s*[\'"]?\s*$#', $url)) {
                            throw new \Weline\Framework\View\Exception\TemplateException(__('<js> 标签解析后 URL 无文件名，路径：%{1}，请检查模块与路径是否正确', [$path]));
                        }
                        return "<script{$filteredAttrs} src='{$url}'></script>";
                    }
            ],
            // 注意：本项为内置 css 标签（仅处理 STATICS：<css>Module::statics/.../file.css</css>）。
            'css' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $raw1 = trim((string)($tag_data[1] ?? ''));
                        $raw2 = trim((string)($tag_data[2] ?? ''));
                        // 若 [1] 被误解析为路径串（含 :: 或 /），不当作 HTML 属性输出，仅作 href 来源
                        $looksLikePath = $raw1 !== '' && (str_contains($raw1, '::') || str_contains($raw1, '/'));
                        $filteredAttrs = '';
                        if (!empty($raw1) && !$looksLikePath) {
                            $filteredAttrs = preg_replace('/[a-zA-Z_][\w]*::[^\s>]*/u', '', $raw1);
                            $filteredAttrs = trim($filteredAttrs);
                            if ($filteredAttrs !== '') {
                                $filteredAttrs = ' ' . $filteredAttrs;
                            }
                        }
                        // 成对标签 <css>path</css>：编译期 raw1=路径；运行时 raw1=rawAttributes、raw2=路径，取有路径语义的一方
                        $path = ($raw1 !== '' && (str_contains($raw1, '::') || str_contains($raw1, '/'))) ? $raw1 : ($raw2 !== '' ? $raw2 : $raw1);
                        $nonblocking = str_contains($raw1, 'nonblocking')
                            || str_contains($raw2, 'nonblocking')
                            || (\is_array($attributes) && \array_key_exists('nonblocking', $attributes))
                            || str_contains((string)($tag_data[0] ?? ''), 'nonblocking');
                        if ($nonblocking) {
                            $filteredAttrs = trim((string)preg_replace('/\b(?:data-)?nonblocking\b/', '', $filteredAttrs));
                            $filteredAttrs = $filteredAttrs !== '' ? ' ' . $filteredAttrs : '';
                        }
                        $href = $template->fetchTagSource(\Weline\Framework\View\Data\DataInterface::dir_type_STATICS, trim($path));
                        if ($nonblocking) {
                            $safe = htmlspecialchars((string)$href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                            return "<link rel=\"preload\" as=\"style\" href='{$safe}'{$filteredAttrs} onload=\"this.onload=null;this.rel='stylesheet'\"/><noscript><link rel=\"stylesheet\" href='{$safe}'{$filteredAttrs}/></noscript>";
                        }
                        return "<link{$filteredAttrs} href='{$href}' rel=\"stylesheet\" type=\"text/css\"/>";
                    }
            ],
            // lang/trans：一律运行期输出（点译会话可包标记；禁止编译期烤死单语译文）
            'lang' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        $emit = static function (string $word, bool $forAttribute = false): string {
                            $word = \trim($word);
                            $exported = \var_export($word, true);
                            $flag = $forAttribute ? 'true' : 'false';
                            if (\class_exists(\Weline\I18n\Service\InlineEdit\InlinePhraseMarker::class)) {
                                return self::PHP_OPEN_TAG
                                    . '=\\Weline\\I18n\\Service\\InlineEdit\\InlinePhraseMarker::emit('
                                    . $exported . ', ' . $flag . ')'
                                    . self::PHP_CLOSE_TAG;
                            }

                            return self::PHP_OPEN_TAG . '=__(' . $exported . ')' . self::PHP_CLOSE_TAG;
                        };

                        if ($tag_key === '@tag()' || $tag_key === '@tag{}') {
                            $content = trim($tag_data[1] ?? '');
                            $word = $content;

                            if (preg_match('/^([^,]+?)\s*,\s*(.+)$/', $content, $matches)) {
                                $word = trim($matches[1]);
                                $word = trim($word, '\'"');
                                return self::PHP_OPEN_TAG . '=__(\'' . addslashes($word) . '\', ' . trim($matches[2]) . ')' . self::PHP_CLOSE_TAG;
                            }

                            $word = trim($content);
                            if (preg_match('/^([\'"])(.*)\1$/', $word, $matches)) {
                                return $emit($matches[2], false);
                            }
                            $isPhpExpression = preg_match('/^\$/', $word)
                                || strpos($word, '->') !== false
                                || strpos($word, '::') !== false
                                || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\s*\(/', $word);
                            if ($isPhpExpression) {
                                return self::PHP_OPEN_TAG . '=__(' . $content . ')' . self::PHP_CLOSE_TAG;
                            }
                            return $emit($word, false);
                        }

                        $word = match ($tag_key) {
                            'tag' => $tag_data[2] ?? '',
                            default => $tag_data[1] ?? ''
                        };
                        $word = trim($word);
                        if (isset($attributes['args']) && !empty($attributes['args'])) {
                            return self::PHP_OPEN_TAG . '=__(\'' . addslashes($word) . '\', ' . $attributes['args'] . ')' . self::PHP_CLOSE_TAG;
                        }
                        return $emit($word, false);
                    }
            ],
            'url' => [
                'tag' => 1,
                'tag-start' => 1,
                'tag-end' => 1,
                'tag-self-close-with-attrs' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $baked = $this->tryBakeUrlFamily($template, 'getUrl', (string)$tag_key, $tag_data, $attributes);
                        if ($baked !== null) {
                            return $baked;
                        }
                        $result = '';
                        switch ($tag_key) {
                            case 'tag':
                            case 'tag-self-close-with-attrs':
                                $pathAttr = isset($attributes['path']) ? trim((string)$attributes['path']) : '';
                                if ($pathAttr !== '' && !str_contains($pathAttr, '<?') && !str_starts_with($pathAttr, '$')) {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getUrl(\'' . addslashes($pathAttr) . '\')' . self::PHP_CLOSE_TAG;
                                    break;
                                }
                                $data = explode('|', (string)($tag_data[2] ?? ''));
                                $var = $data[0] ?? '';
                                $var = trim($var, "'\"");
                                $var = str_replace(' ', '', $var);
                                if (isset($data[1]) && $arr_str = $data[1]) {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getUrl(\'' . $var . '\',' . $arr_str . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getUrl(\'' . $var . '\')' . self::PHP_CLOSE_TAG;
                                }
                                break;
                            case  'tag-start':
                                $result .= self::PHP_OPEN_TAG . '=$this->getUrl(';
                                break;
                            case 'tag-end':
                                $result .= ')' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                                // @url{'path'} / @url{'path'|['k'=>$v]} / @url{$route}
                                // Pipe params must become getUrl($path, $params), never bitwise OR.
                                $raw = str_replace(' ', '', (string)($tag_data[1] ?? ''));
                                $parts = explode('|', $raw, 2);
                                $pathExpr = $parts[0] ?? '';
                                $paramsExpr = isset($parts[1]) ? trim($parts[1]) : '';
                                if ($pathExpr === '') {
                                    break;
                                }
                                if ($paramsExpr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getUrl(' . $pathExpr . ',' . $paramsExpr . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getUrl(' . $pathExpr . ')' . self::PHP_CLOSE_TAG;
                                }
                        };
                        return $result;
                    }
            ],
            'frontend-url' => [
                'tag' => 1,
                'tag-start' => 1,
                'tag-end' => 1,
                'tag-self-close-with-attrs' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $baked = $this->tryBakeUrlFamily($template, 'getFrontendUrl', (string)$tag_key, $tag_data, $attributes);
                        if ($baked !== null) {
                            return $baked;
                        }
                        $result = '';
                        switch ($tag_key) {
                            case 'tag':
                            case 'tag-self-close-with-attrs':
                                $pathAttr = isset($attributes['path']) ? trim((string)$attributes['path']) : '';
                                if ($pathAttr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getFrontendUrl(\'' . addslashes($pathAttr) . '\')' . self::PHP_CLOSE_TAG;
                                    break;
                                }
                                $data = explode('|', $tag_data[2]);
                                $var = $data[0] ?? '';
                                $var = trim($var, "'\"");
                                $var = str_replace(' ', '', $var);
                                if (isset($data[1]) && $arr_str = $data[1]) {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getFrontendUrl(\'' . $var . '\',' . $arr_str . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getFrontendUrl(\'' . $var . '\')' . self::PHP_CLOSE_TAG;
                                }
                                break;
                            case  'tag-start':
                                $result .= self::PHP_OPEN_TAG . '=$this->getFrontendUrl(';
                                break;
                            case 'tag-end':
                                $result .= ')' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                                $raw = str_replace(' ', '', (string)($tag_data[1] ?? ''));
                                $parts = explode('|', $raw, 2);
                                $pathExpr = $parts[0] ?? '';
                                $paramsExpr = isset($parts[1]) ? trim($parts[1]) : '';
                                if ($pathExpr === '') {
                                    break;
                                }
                                if ($paramsExpr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getFrontendUrl(' . $pathExpr . ',' . $paramsExpr . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getFrontendUrl(' . $pathExpr . ')' . self::PHP_CLOSE_TAG;
                                }
                        };
                        return $result;
                    }
            ],
            'api' => [
                'tag' => 1,
                'tag-start' => 1,
                'tag-end' => 1,
                'tag-self-close-with-attrs' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $baked = $this->tryBakeUrlFamily($template, 'getApi', (string)$tag_key, $tag_data, $attributes);
                        if ($baked !== null) {
                            return $baked;
                        }
                        $result = '';
                        switch ($tag_key) {
                            case 'tag':
                            case 'tag-self-close-with-attrs':
                                $pathAttr = isset($attributes['path']) ? trim((string)$attributes['path']) : '';
                                if ($pathAttr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getApi(\'' . addslashes($pathAttr) . '\')' . self::PHP_CLOSE_TAG;
                                    break;
                                }
                                $data = explode('|', $tag_data[2]);
                                $var = $data[0] ?? '';
                                $var = trim($var, "'\"");
                                $var = str_replace(' ', '', $var);
                                if (isset($data[1]) && $arr_str = $data[1]) {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getApi(\'' . $var . '\',' . $arr_str . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getApi(\'' . $var . '\')' . self::PHP_CLOSE_TAG;
                                }
                                break;
                            case  'tag-start':
                                $result .= self::PHP_OPEN_TAG . '=$this->getApi(';
                                break;
                            case 'tag-end':
                                $result .= ')' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                                $raw = str_replace(' ', '', (string)($tag_data[1] ?? ''));
                                $parts = explode('|', $raw, 2);
                                $pathExpr = $parts[0] ?? '';
                                $paramsExpr = isset($parts[1]) ? trim($parts[1]) : '';
                                if ($pathExpr === '') {
                                    break;
                                }
                                if ($paramsExpr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getApi(' . $pathExpr . ',' . $paramsExpr . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getApi(' . $pathExpr . ')' . self::PHP_CLOSE_TAG;
                                }
                        };
                        return $result;
                    }
            ],
            'admin-url' => [
                'tag' => 1,
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $result = '';
                        switch ($tag_key) {
                            case 'tag':
                                $data = explode('|', $tag_data[2]);
                                $var = $data[0] ?? '';
                                $var = trim($var, "'\"");
                                $var = str_replace(' ', '', $var);
                                if (isset($data[1]) && $arr_str = $data[1]) {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(\'' . $var . '\',' . $arr_str . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(\'' . $var . '\')' . self::PHP_CLOSE_TAG;
                                }
                                break;
                            case 'tag-start':
                                $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(';
                                break;
                            case 'tag-end':
                                $result .= ')' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                                // @admin-url{'path'|['k'=>$v]} must become getBackendUrl(path, params), never bitwise OR.
                                $raw = str_replace(' ', '', (string)($tag_data[1] ?? ''));
                                $parts = explode('|', $raw, 2);
                                $pathExpr = $parts[0] ?? '';
                                $paramsExpr = isset($parts[1]) ? trim($parts[1]) : '';
                                if ($pathExpr === '') {
                                    break;
                                }
                                if ($paramsExpr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(' . $pathExpr . ',' . $paramsExpr . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(' . $pathExpr . ')' . self::PHP_CLOSE_TAG;
                                }
                        };
                        return $result;
                    }
            ],
            'backend-url' => [
                'tag' => 1,
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $result = '';
                        switch ($tag_key) {
                            case 'tag':
                                $data = explode('|', $tag_data[2]);
                                $var = $data[0] ?? '';
                                $var = trim($var, "'\"");
                                $var = str_replace(' ', '', $var);
                                if (isset($data[1]) && $arr_str = $data[1]) {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(\'' . $var . '\',' . $arr_str . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(\'' . $var . '\')' . self::PHP_CLOSE_TAG;
                                }
                                break;
                            case 'tag-start':
                                $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(';
                                break;
                            case 'tag-end':
                                $result .= ')' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                                // @backend-url{'path'|['k'=>$v]} must become getBackendUrl(path, params), never bitwise OR.
                                $raw = str_replace(' ', '', (string)($tag_data[1] ?? ''));
                                $parts = explode('|', $raw, 2);
                                $pathExpr = $parts[0] ?? '';
                                $paramsExpr = isset($parts[1]) ? trim($parts[1]) : '';
                                if ($pathExpr === '') {
                                    break;
                                }
                                if ($paramsExpr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(' . $pathExpr . ',' . $paramsExpr . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendUrl(' . $pathExpr . ')' . self::PHP_CLOSE_TAG;
                                }
                        };
                        return $result;
                    }
            ],
            'backend-api' => [
                'tag' => 1,
                'tag-start' => 1,
                'tag-end' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes, Template $template) {
                        $result = '';
                        switch ($tag_key) {
                            case 'tag':
                                $data = explode('|', $tag_data[2]);
                                $var = $data[0] ?? '';
                                $var = trim($var, "'\"");
                                $var = str_replace(' ', '', $var);
                                if (isset($data[1]) && $arr_str = $data[1]) {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendApi(\'' . $var . '\',' . $arr_str . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendApi(\'' . $var . '\')' . self::PHP_CLOSE_TAG;
                                }
                                break;
                            case 'tag-start':
                                $result .= self::PHP_OPEN_TAG . '=$this->getBackendApi(';
                                break;
                            case 'tag-end':
                                $result .= ')' . self::PHP_CLOSE_TAG;
                                break;
                            default:
                                // @backend-api{'path'|['k'=>$v]} must become getBackendApi(path, params), never bitwise OR.
                                $raw = str_replace(' ', '', (string)($tag_data[1] ?? ''));
                                $parts = explode('|', $raw, 2);
                                $pathExpr = $parts[0] ?? '';
                                $paramsExpr = isset($parts[1]) ? trim($parts[1]) : '';
                                if ($pathExpr === '') {
                                    break;
                                }
                                if ($paramsExpr !== '') {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendApi(' . $pathExpr . ',' . $paramsExpr . ')' . self::PHP_CLOSE_TAG;
                                } else {
                                    $result .= self::PHP_OPEN_TAG . '=$this->getBackendApi(' . $pathExpr . ')' . self::PHP_CLOSE_TAG;
                                }
                        };
                        return $result;
                    }
            ],
            'string' => [
                'tag' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        switch ($tag_key) {
                            case 'tag':
                                $string = $tag_data[2];
                                $str_arr = explode('|', $string);
                                $str_var = $this->varParser($this->checkVar(array_shift($str_arr)));
                                $str_len = intval(array_shift($str_arr));
                                return self::PHP_OPEN_TAG . 'php if(!empty(' . $str_var . ')&&' . $str_len . '>0 && strlen(' . $str_var . ')>' . $str_len . '){
                                    echo mb_substr(' . $str_var . ',0,' . $str_len . ',\'UTF8\').\'...\';
                                }else{
                                echo ' . $str_var . ';
                                }' . self::PHP_CLOSE_TAG;
                            default:
                                $string = $tag_data[1];
                                $str_arr = explode('|', $string);
                                $str_var = $this->checkVar(array_shift($str_arr));
                                $str_len = intval(array_shift($str_arr));
                                return self::PHP_OPEN_TAG . 'php if(' . $str_len . '>0 && strlen(' . $str_var . ')>' . $str_len . '){
                                    echo mb_substr(' . $str_var . ',0,' . $str_len . ',\'UTF8\').\'...\';
                                }else{
                                echo ' . $str_var . ';
                                }' . self::PHP_CLOSE_TAG;
                        }
                    }
            ],
            'csrf' => [
                'tag' => 1,
                'doc' => '@csrf{demo}或者@csrf(demo)或者' . htmlentities('<csrf name="demo"/>') . '或者' . htmlentities('<csrf>demo</csrf>') . ' 协助在form表单中设置csrf令牌，防止跨站请求伪造（CSRF）攻击',
                'tag' => 1,
                'attr' => [],
                'tag-self-close-with-attrs' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        switch ($tag_key) {
                            case 'tag':
                                $name = $tag_data[2] ?? '';
                            // no break
                            case 'tag-self-close-with-attrs':
                                $name = $attributes['name'] ?? '';
                            // no break
                            default:
                                if (empty($name)) {
                                    $name = $tag_data[1] ?? 'csrf';
                                }
                                /**@var Csrf $csrf */
                                $csrf = ObjectManager::getInstance(Csrf::class);
                                return $csrf->render($name);
                        }
                    }
            ],
            'message' => [
                'tag' => 1,
                'doc' => '@message{}或者@message()或者' . htmlentities('<message/>') . '或者' . htmlentities('<message></message>') . ' 显示消息提示：有来自后端渲染型消息会提示到此处！',
                'tag' => 1,
                'attr' => [],
                'tag-self-close-with-attrs' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        return ObjectManager::getInstance(\Weline\Framework\Manager\MessageManager::class)->__toString();
                    }
            ],
            'msg' => [
                'tag' => 1,
                'doc' => '@msg{}或者@msg()或者' . htmlentities('<msg/>') . '或者' . htmlentities('<msg></msg>') . ' 显示消息提示：有来自后端渲染型消息会提示到此处！',
                'tag' => 1,
                'attr' => [],
                'tag-self-close-with-attrs' => 1,
                'callback' =>
                    function ($tag_key, $config, $tag_data, $attributes) {
                        return ObjectManager::getInstance(\Weline\Framework\Manager\MessageManager::class)->__toString();
                    }
            ],
        ];
        # 兼容自定义tag
        /**@var EventsManager $event */
        $event = ObjectManager::getInstance(EventsManager::class);
        $data = (new DataObject(['template' => $template, 'tags' => $tags, 'Taglib' => $this]));
        $event->dispatch('Weline_Framework_Template::after_tags_config', $data);
        $tags = $data->getData('tags') ?: $tags;
        
        # 构造w:tag，确保w:标签紧挨着原始标签且优先处理
        $reordered_tags = [];
        foreach ($tags as $tag => $tag_data) {
            $reordered_tags["w:$tag"] = $tag_data;  // w:标签优先
            if (!empty($tag_data['w_only'])) {
                continue;
            }
            $reordered_tags[$tag] = $tag_data;      // 原始标签紧随其后
        }
        $tags = $reordered_tags;
        
        // 为内置标签添加 w: 前缀别名（支持 <w:hook> 等写法）
        $builtinTagsWithAlias = ['hook', 'if', 'else', 'elseif', 'foreach', 'for', 'switch', 'case', 'var', 'lang', 'block', 'template', 'partial-once'];
        foreach ($builtinTagsWithAlias as $tagName) {
            if (isset($tags[$tagName]) && !isset($tags['w:' . $tagName])) {
                $tags['w:' . $tagName] = $tags[$tagName];
            }
        }
        
        // 缓存结果，避免同一请求内重复收集
        self::setCachedTagsValue($tags);
        
        return $tags;
    }

    private function removeHtmlComments(string $content): string
    {
        $result = '';
        $len = strlen($content);
        $i = 0;
        while ($i < $len) {
            if ($content[$i] === '<' && substr($content, $i, 4) === '<!--') {
                $end = strpos($content, '-->', $i + 4);
                if ($end === false) {
                    break;
                }
                $i = $end + 3;
                continue;
            }
            $result .= $content[$i];
            $i++;
        }
        return $result;
    }

    private function advancePosition(string $text, int &$line, int &$column): void
    {
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            if ($text[$i] === "\n") {
                $line++;
                $column = 1;
            } else {
                $column++;
            }
        }
    }

    /**
     * 使用 PHP tokenizer 查找 PHP 块的真正结束位置
     * 正确处理字符串和注释中的 PHP_CLOSE_TAG 序列
     * 
     * @param string $content 完整模板内容
     * @param int $start PHP 块开始位置（指向 '<'）
     * @return int|false PHP_CLOSE_TAG 中第一个字符的位置，或 false 表示未找到
     */
    private function findPhpBlockEnd(string $content, int $start): int|false
    {
        // 从 PHP 块开始位置提取剩余内容进行 tokenize
        $phpContent = substr($content, $start);
        
        // 使用 PHP tokenizer 解析
        $tokens = @token_get_all($phpContent);
        
        $position = 0;
        foreach ($tokens as $token) {
            if (is_array($token)) {
                // [token_id, text, line]
                $tokenText = $token[1];
                $tokenId = $token[0];
                
                // T_CLOSE_TAG 是 PHP 关闭标签
                if ($tokenId === T_CLOSE_TAG) {
                    // 返回 PHP_CLOSE_TAG 中第一个字符的绝对位置
                    return $start + $position;
                }
                
                $position += strlen($tokenText);
            } else {
                // 单字符 token
                $position += strlen($token);
            }
        }
        
        // 没有找到关闭标签
        return false;
    }

    /**
     * @return AstToken[]
     * @throws TemplateException
     */
    private function tokenizeTemplate(string $content): array
    {
        $tokens = [];
        $len = strlen($content);
        $i = 0;
        $line = 1;
        $column = 1;
        $buffer = '';
        $bufferLine = 1;
        $bufferColumn = 1;

        $flushText = function () use (&$buffer, &$tokens, &$bufferLine, &$bufferColumn) {
            if ($buffer !== '') {
                $tokens[] = new AstToken('TEXT', $buffer, $bufferLine, $bufferColumn);
                $buffer = '';
            }
        };

        while ($i < $len) {
            $char = $content[$i];
            $next = $i + 1 < $len ? $content[$i + 1] : '';

            if ($char === '<' && $next === '?') {
                $flushText();
                $startLine = $line;
                $startColumn = $column;
                $end = $this->findPhpBlockEnd($content, $i);
                if ($end === false) {
                    // 没有找到闭合，整个剩余内容作为 PHP 块
                    $phpBlock = substr($content, $i);
                    $tokens[] = new AstToken('PHP_BLOCK', $phpBlock, $startLine, $startColumn);
                    $this->advancePosition($phpBlock, $line, $column);
                    break;
                }
                $phpBlock = substr($content, $i, $end - $i + 2);
                $tokens[] = new AstToken('PHP_BLOCK', $phpBlock, $startLine, $startColumn);
                $this->advancePosition($phpBlock, $line, $column);
                $i = $end + 2;
                continue;
            }

            if ($char === '@') {
                $tagToken = $this->tryParseInlineTagToken($content, $i, $line, $column);
                if ($tagToken instanceof AstToken) {
                    $flushText();
                    $tokens[] = $tagToken;
                    $raw = $tagToken->value;
                    $this->advancePosition($raw, $line, $column);
                    $i += strlen($raw);
                    continue;
                }
            }

            if ($char === '<' && $next !== '?') {
                if (substr($content, $i, 4) === '<!--') {
                    $flushText();
                    $startLine = $line;
                    $startColumn = $column;
                    $end = strpos($content, '-->', $i + 4);
                    if ($end === false) {
                        $comment = substr($content, $i);
                        $tokens[] = new AstToken('TEXT', $comment, $startLine, $startColumn);
                        $this->advancePosition($comment, $line, $column);
                        break;
                    }
                    $comment = substr($content, $i, $end - $i + 3);
                    $tokens[] = new AstToken('TEXT', $comment, $startLine, $startColumn);
                    $this->advancePosition($comment, $line, $column);
                    $i = $end + 3;
                    continue;
                }

                $flushText();
                $startLine = $line;
                $startColumn = $column;
                if ($next === '/') {
                    $nameStart = $i + 2;
                    $nameEnd = $nameStart;
                    while ($nameEnd < $len && preg_match('/[A-Za-z0-9:_-]/', $content[$nameEnd])) {
                        $nameEnd++;
                    }
                    $tagName = substr($content, $nameStart, $nameEnd - $nameStart);
                    
                    // 验证这是一个有效的闭合标签：标签名后应直接跟 > 或只有空白后跟 >
                    // 如果标签名后面是其他字符（如 , 在 JavaScript 正则中 /</g, ），则不是有效闭合标签
                    $afterName = $nameEnd < $len ? $content[$nameEnd] : '';
                    $isValidClose = false;
                    if ($afterName === '>') {
                        $isValidClose = true;
                    } elseif (ctype_space($afterName)) {
                        // 跳过空白找 >
                        $checkPos = $nameEnd;
                        while ($checkPos < $len && ctype_space($content[$checkPos])) {
                            $checkPos++;
                        }
                        if ($checkPos < $len && $content[$checkPos] === '>') {
                            $isValidClose = true;
                        }
                    }
                    
                    if (!$isValidClose || $tagName === '') {
                        // 不是有效的闭合标签，把 < 当作普通文本
                        $bufferLine = $line;
                        $bufferColumn = $column;
                        $buffer .= $char;
                        $this->advancePosition($char, $line, $column);
                        $i++;
                        continue;
                    }
                    
                    $end = strpos($content, '>', $nameEnd);
                    if ($end === false) {
                        throw new TemplateException(__('Tag close not found.'));
                    }
                    $raw = substr($content, $i, $end - $i + 1);
                    $tokens[] = new AstToken('TAG_CLOSE', $tagName, $startLine, $startColumn, ['raw' => $raw]);
                    $this->advancePosition($raw, $line, $column);
                    $i = $end + 1;
                    continue;
                }

                $nameStart = $i + 1;
                $nameEnd = $nameStart;
                while ($nameEnd < $len && preg_match('/[A-Za-z0-9:_-]/', $content[$nameEnd])) {
                    $nameEnd++;
                }
                $tagName = substr($content, $nameStart, $nameEnd - $nameStart);
                if ($tagName === '') {
                    $bufferLine = $line;
                    $bufferColumn = $column;
                    $buffer .= $char;
                    $this->advancePosition($char, $line, $column);
                    $i++;
                    continue;
                }

                $attrStart = $nameEnd;
                $inQuote = false;
                $quoteChar = '';
                $inPhp = false;
                $pos = $attrStart;
                $selfClosing = false;
                $voidTag = in_array(strtolower($tagName), self::HTML_VOID_TAGS, true);
                // JavaScript 模板字符串 ${...} 跟踪
                $jsTemplateBraceDepth = 0;
                while ($pos < $len) {
                    $c = $content[$pos];
                    $n = $pos + 1 < $len ? $content[$pos + 1] : '';
                    
                    if (!$inQuote && !$inPhp && $c === '/' && $n === '>') {
                        $selfClosing = true;
                        break;
                    }
                    if (!$inQuote && !$inPhp && $c === '>') {
                        break;
                    }
                    if (!$inQuote && $c === '<' && $n === '?') {
                        $inPhp = true;
                        $pos += 2;
                        continue;
                    }
                    if ($inPhp && $c === '?' && $n === '>') {
                        $inPhp = false;
                        $pos += 2;
                        continue;
                    }
                    
                    // 检测 JavaScript 模板字符串 ${...}
                    if ($inQuote && !$inPhp && $c === '$' && $n === '{') {
                        $jsTemplateBraceDepth++;
                        $pos += 2;
                        continue;
                    }
                    // 在 ${...} 内部跟踪嵌套大括号
                    if ($jsTemplateBraceDepth > 0) {
                        if ($c === '{') {
                            $jsTemplateBraceDepth++;
                        } elseif ($c === '}') {
                            $jsTemplateBraceDepth--;
                        }
                        // 在 ${...} 内部，跳过所有其他处理
                        $pos++;
                        continue;
                    }
                    
                    if (!$inPhp && ($c === '"' || $c === "'")) {
                        if (!$inQuote) {
                            $inQuote = true;
                            $quoteChar = $c;
                        } elseif ($quoteChar === $c) {
                            $inQuote = false;
                            $quoteChar = '';
                        }
                    }
                    $pos++;
                }
                if ($pos >= $len) {
                    // 提取标签周围的内容用于调试
                    $contextStart = max(0, $i - 20);
                    $contextEnd = min($len, $i + 100);
                    $context = substr($content, $contextStart, $contextEnd - $contextStart);
                    $context = str_replace(["\r\n", "\r", "\n"], ' ', $context); // 替换换行符
                    $context = htmlentities($context);
                    throw new TemplateException(__('标签未闭合（缺少 ">"）。标签名: <%{1}>，起始行: %{2}，起始列: %{3}。上下文: ...%{4}...', $tagName, $startLine, $startColumn, $context));
                }
                $attrEnd = $pos;
                $rawAttributes = substr($content, $attrStart, $attrEnd - $attrStart);
                if ($voidTag && !$selfClosing) {
                    $selfClosing = true;
                }
                $end = $selfClosing && $content[$pos] === '/' ? $pos + 1 : $pos;
                $raw = substr($content, $i, $end - $i + 1);
                $tokens[] = new AstToken('TAG_OPEN', $tagName, $startLine, $startColumn, [
                    'raw' => $raw,
                    'rawAttributes' => $rawAttributes,
                    'selfClosing' => $selfClosing,
                ]);
                if ($selfClosing) {
                    $tokens[] = new AstToken('TAG_SELF_CLOSE', '/>', $startLine, $startColumn);
                }
                $this->advancePosition(substr($content, $i, $end - $i + 1), $line, $column);
                $i = $end + 1;
                
                // 对于 <script> 和 <style> 标签，跳过其内容直到找到闭合标签
                // 这些标签内的内容不应该被当作 HTML 解析
                if (!$selfClosing && in_array(strtolower($tagName), ['script', 'style'], true)) {
                    $closeTag = '</' . strtolower($tagName);
                    $closeTagPos = stripos($content, $closeTag, $i);
                    if ($closeTagPos !== false) {
                        // 将 script/style 内容作为文本节点
                        $scriptContent = substr($content, $i, $closeTagPos - $i);
                        if ($scriptContent !== '') {
                            $tokens[] = new AstToken('TEXT', $scriptContent, $line, $column);
                            $this->advancePosition($scriptContent, $line, $column);
                        }
                        $i = $closeTagPos;
                    }
                }
                continue;
            }

            if ($buffer === '') {
                $bufferLine = $line;
                $bufferColumn = $column;
            }
            $buffer .= $char;
            $this->advancePosition($char, $line, $column);
            $i++;
        }
        $flushText();
        $tokens[] = new AstToken('EOF', '', $line, $column);
        return $tokens;
    }

    private function tryParseInlineTagToken(string $content, int $offset, int $line, int $column): ?AstToken
    {
        $len = strlen($content);
        $pos = $offset + 1;
        $name = '';
        while ($pos < $len && preg_match('/[A-Za-z0-9:_-]/', $content[$pos])) {
            $name .= $content[$pos];
            $pos++;
        }
        if ($name === '') {
            return null;
        }
        $brace = $pos < $len ? $content[$pos] : '';
        if ($brace !== '(' && $brace !== '{') {
            return null;
        }
        $close = $brace === '(' ? ')' : '}';
        $pos++;
        $depth = 1;
        $valueStart = $pos;
        $inString = false;
        $stringChar = '';
        while ($pos < $len) {
            $char = $content[$pos];
            // 处理字符串内的内容（不计算括号深度）
            if ($inString) {
                if ($char === $stringChar && ($pos === 0 || $content[$pos - 1] !== '\\')) {
                    $inString = false;
                }
                $pos++;
                continue;
            }
            // 检测字符串开始
            if ($char === '"' || $char === "'") {
                $inString = true;
                $stringChar = $char;
                $pos++;
                continue;
            }
            // 处理嵌套括号
            if ($char === $brace) {
                $depth++;
            } elseif ($char === $close) {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $pos++;
        }
        if ($pos >= $len) {
            return null;
        }
        $value = substr($content, $valueStart, $pos - $valueStart);
        $raw = substr($content, $offset, $pos - $offset + 1);
        return new AstToken('EXPR', $raw, $line, $column, [
            'name' => $name,
            'inlineKey' => $brace === '(' ? '@tag()' : '@tag{}',
            'value' => $value,
            'raw' => $raw,
        ]);
    }

    private function parseTextNodes(string $text, int $line): array
    {
        $nodes = [];
        $len = strlen($text);
        $i = 0;
        $buffer = '';
        while ($i < $len) {
            if ($text[$i] === '{' && $i + 1 < $len && $text[$i + 1] === '{') {
                if ($buffer !== '') {
                    $nodes[] = new TextNode($line, $buffer);
                    $buffer = '';
                }
                $end = strpos($text, '}}', $i + 2);
                if ($end === false) {
                    $buffer .= '{{';
                    $i += 2;
                    continue;
                }
                $varPath = substr($text, $i + 2, $end - $i - 2);
                $parsedValue = $this->varParser(trim($varPath));
                $raw = self::PHP_ECHO_TAG . $parsedValue . ';' . self::PHP_CLOSE_TAG;
                $nodes[] = new PhpNode($line, $raw, trim($parsedValue));
                $i = $end + 2;
                continue;
            }
            if ($text[$i] === '@') {
                $tagToken = $this->tryParseInlineTagToken($text, $i, $line, 1);
                if ($tagToken instanceof AstToken) {
                    if ($buffer !== '') {
                        $nodes[] = new TextNode($line, $buffer);
                        $buffer = '';
                    }
                    $tag = new TagNode($line, $tagToken->meta['name'] ?? '', []);
                    $tag->tagKey = $tagToken->meta['inlineKey'] ?? '@tag()';
                    $tag->inlineContent = $tagToken->meta['value'] ?? '';
                    $tag->raw = $tagToken->meta['raw'] ?? $tagToken->value;
                    $nodes[] = $tag;
                    $i += strlen($tagToken->value);
                    continue;
                }
            }
            $buffer .= $text[$i];
            $i++;
        }
        if ($buffer !== '') {
            $nodes[] = new TextNode($line, $buffer);
        }
        return $nodes;
    }

    /**
     * 解析文本中的内联标签（@tag() 和 @tag{} 格式）
     * 用于处理非框架 HTML 标签中可能包含的内联标签
     */
    private function parseTextWithInlineTags(string $text, int $line): array
    {
        $nodes = [];
        $len = strlen($text);
        $i = 0;
        $buffer = '';
        
        while ($i < $len) {
            if ($text[$i] === '@') {
                $tagToken = $this->tryParseInlineTagToken($text, $i, $line, 1);
                if ($tagToken instanceof AstToken) {
                    if ($buffer !== '') {
                        // 递归处理 buffer 中可能的 {{}} 变量
                        $nodes = array_merge($nodes, $this->parseTextNodes($buffer, $line));
                        $buffer = '';
                    }
                    // 创建内联标签节点
                    $tag = new TagNode($line, $tagToken->meta['name'] ?? '', []);
                    $tag->tagKey = $tagToken->meta['inlineKey'] ?? '@tag()';
                    $tag->inlineContent = $tagToken->meta['value'] ?? '';
                    $tag->raw = $tagToken->meta['raw'] ?? $tagToken->value;
                    $nodes[] = $tag;
                    $i += strlen($tagToken->value);
                    continue;
                }
            }
            $buffer .= $text[$i];
            $i++;
        }
        
        if ($buffer !== '') {
            // 递归处理 buffer 中可能的 {{}} 变量
            $nodes = array_merge($nodes, $this->parseTextNodes($buffer, $line));
        }
        
        return $nodes;
    }
    
    /**
     * 解析非框架标签的完整标记，处理其属性值中可能包含的框架标签
     * 例如：<input placeholder="<lang>搜索商品...</lang>">
     */
    private function parseNonFrameworkTagMarkup(string $markup, int $line, array $frameworkTags): array
    {
        // 解析标签的属性
        if (!preg_match('/^<([A-Za-z0-9:_-]+)(.*)$/s', $markup, $tagMatch)) {
            // 不是有效的标签格式，直接返回文本节点
            return [new TextNode($line, $markup)];
        }
        
        $tagName = $tagMatch[1];
        $rest = $tagMatch[2];
        
        // 检查是否自闭合
        $selfClosing = false;
        if (preg_match('/\/>$/', $rest)) {
            $selfClosing = true;
            $attrPart = preg_replace('/\s*\/>$/', '', $rest);
        } elseif (preg_match('/>$/', $rest)) {
            $attrPart = preg_replace('/\s*>$/', '', $rest);
        } else {
            // 格式不对，直接返回
            return [new TextNode($line, $markup)];
        }
        
        // 解析属性
        $attrPart = trim($attrPart);
        if ($attrPart === '') {
            // 没有属性，直接返回原标记
            return $this->parseTextWithInlineTags($markup, $line);
        }
        
        // 使用属性解析器解析属性
        $attrMap = $this->parseAttributesWithTokenizer($attrPart);
        
        // 获取 data-skip-parse 属性，确定哪些属性不需要解析
        $skipParseAttrs = [];
        if (isset($attrMap['data-skip-parse'])) {
            $skipParseAttrs = array_map('trim', explode(',', $attrMap['data-skip-parse']));
        }
        
        // 检查是否有属性值包含框架标签或内联标签
        $hasFrameworkTagInAttr = false;
        $hasInlineTagInAttr = false;
        foreach ($attrMap as $attrName => $attrValue) {
            // 如果属性在跳过列表中，不检查其内容
            if (in_array($attrName, $skipParseAttrs)) {
                continue;
            }
            // 检查是否包含框架标签（<tag> 格式）
            if (strpos($attrValue, '<') !== false && strpos($attrValue, '>') !== false) {
                foreach ($frameworkTags as $ftName => $ftConfig) {
                    if (strpos($attrValue, '<' . $ftName) !== false || strpos($attrValue, '<' . $ftName . '>') !== false) {
                        $hasFrameworkTagInAttr = true;
                        break 2;
                    }
                }
            }
            // 检查是否包含内联标签（@tag() 或 @tag{} 格式）
            if (strpos($attrValue, '@') !== false) {
                // 尝试解析内联标签以确认
                $testToken = $this->tryParseInlineTagToken($attrValue, strpos($attrValue, '@'), $line, 1);
                if ($testToken instanceof AstToken) {
                    $hasInlineTagInAttr = true;
                    break;
                }
            }
        }
        
        if (!$hasFrameworkTagInAttr && !$hasInlineTagInAttr) {
            // 没有框架标签或内联标签在属性值中，使用原来的处理方式
            return $this->parseTextWithInlineTags($markup, $line);
        }
        
        // 有框架标签或内联标签在属性值中，需要特殊处理
        // 构建新的标记，编译属性值中的标签
        $result = [];
        $result[] = new TextNode($line, '<' . $tagName);
        
        foreach ($attrMap as $attrName => $attrValue) {
            // 跳过 data-skip-parse 属性本身，不输出到结果中
            if ($attrName === 'data-skip-parse') {
                continue;
            }
            
            // 如果属性在跳过列表中，直接输出原始值，不进行解析
            if (in_array($attrName, $skipParseAttrs)) {
                $result[] = new TextNode($line, ' ' . $attrName . '="' . $attrValue . '"');
                continue;
            }
            
            // 检查属性值是否包含框架标签或内联标签
            $hasTag = false;
            $hasInlineTag = false;
            
            // 检查框架标签
            foreach ($frameworkTags as $ftName => $ftConfig) {
                if (strpos($attrValue, '<' . $ftName) !== false) {
                    $hasTag = true;
                    break;
                }
            }
            
            // 检查内联标签
            if (strpos($attrValue, '@') !== false) {
                $testToken = $this->tryParseInlineTagToken($attrValue, strpos($attrValue, '@'), $line, 1);
                if ($testToken instanceof AstToken) {
                    $hasInlineTag = true;
                }
            }
            
            if ($hasTag || $hasInlineTag) {
                // 属性值包含框架标签或内联标签，解析并编译
                $attrNodes = $this->parseAttributeValueNodes($attrValue, $line, $frameworkTags);
                $result[] = new TextNode($line, ' ' . $attrName . '="');
                $result = array_merge($result, $attrNodes);
                $result[] = new TextNode($line, '"');
            } else {
                // 普通属性值
                $result[] = new TextNode($line, ' ' . $attrName . '="' . $attrValue . '"');
            }
        }
        
        $result[] = new TextNode($line, $selfClosing ? '/>' : '>');
        
        return $result;
    }

    private function parseAttributeValueNodes(string $value, int $line, array $frameworkTags = []): array
    {
        $nodes = [];
        $segments = $this->splitPhpBlocks($value);
        foreach ($segments as $segment) {
            if ($segment['type'] === 'php') {
                $parsed = self::parsePhpCodeToken($segment['value']);
                $nodes[] = new PhpNode($line, $segment['value'], $parsed['expression']);
            } else {
                // 检查是否包含标签（<tag>...</tag> 格式）
                $text = $segment['value'];
                if (!empty($frameworkTags) && strpos($text, '<') !== false && strpos($text, '>') !== false) {
                    // 尝试解析属性值中的标签
                    $nodes = array_merge($nodes, $this->parseAttributeValueWithTags($text, $line, $frameworkTags));
                } else {
                    $nodes = array_merge($nodes, $this->parseTextNodes($text, $line));
                }
            }
        }
        return $nodes;
    }
    
    /**
     * 解析属性值中的标签
     * 例如：placeholder="<lang>搜索商品...</lang>"
     */
    private function parseAttributeValueWithTags(string $text, int $line, array $frameworkTags): array
    {
        $nodes = [];
        $len = strlen($text);
        $i = 0;
        $buffer = '';
        
        while ($i < $len) {
            // 检测标签开始
            if ($text[$i] === '<' && $i + 1 < $len && $text[$i + 1] !== '?' && $text[$i + 1] !== '!') {
                // 可能是标签，尝试解析
                $tagMatch = $this->tryParseTagInAttributeValue($text, $i, $line, $frameworkTags);
                if ($tagMatch !== null) {
                    // 先保存之前的文本
                    if ($buffer !== '') {
                        $nodes = array_merge($nodes, $this->parseTextNodes($buffer, $line));
                        $buffer = '';
                    }
                    // 添加解析到的标签节点
                    $nodes[] = $tagMatch['node'];
                    $i = $tagMatch['endPos'];
                    continue;
                }
            }
            
            // 检测 {{variable}} 变量
            if ($text[$i] === '{' && $i + 1 < $len && $text[$i + 1] === '{') {
                if ($buffer !== '') {
                    $nodes[] = new TextNode($line, $buffer);
                    $buffer = '';
                }
                $end = strpos($text, '}}', $i + 2);
                if ($end === false) {
                    $buffer .= '{{';
                    $i += 2;
                    continue;
                }
                $varPath = substr($text, $i + 2, $end - $i - 2);
                $parsedValue = $this->varParser(trim($varPath));
                $raw = self::PHP_ECHO_TAG . $parsedValue . ';' . self::PHP_CLOSE_TAG;
                $nodes[] = new PhpNode($line, $raw, trim($parsedValue));
                $i = $end + 2;
                continue;
            }
            
            // 检测 @static() 等内联标签
            if ($text[$i] === '@') {
                $tagToken = $this->tryParseInlineTagToken($text, $i, $line, 1);
                if ($tagToken instanceof AstToken) {
                    // 先保存之前的文本
                    if ($buffer !== '') {
                        $nodes = array_merge($nodes, $this->parseTextNodes($buffer, $line));
                        $buffer = '';
                    }
                    // 创建内联标签节点
                    $tag = new TagNode($line, $tagToken->meta['name'] ?? '', []);
                    $tag->tagKey = $tagToken->meta['inlineKey'] ?? '@tag()';
                    $tag->inlineContent = $tagToken->meta['value'] ?? '';
                    $tag->raw = $tagToken->meta['raw'] ?? $tagToken->value;
                    $nodes[] = $tag;
                    $i += strlen($tagToken->value);
                    continue;
                }
            }
            
            $buffer .= $text[$i];
            $i++;
        }
        
        if ($buffer !== '') {
            $nodes[] = new TextNode($line, $buffer);
        }
        
        return $nodes;
    }
    
    /**
     * 尝试解析属性值中的标签
     */
    private function tryParseTagInAttributeValue(string $text, int $offset, int $line, array $frameworkTags): ?array
    {
        $len = strlen($text);
        $pos = $offset + 1;
        
        // 检查是否是闭合标签
        $isCloseTag = ($pos < $len && $text[$pos] === '/');
        if ($isCloseTag) {
            return null; // 闭合标签不单独处理
        }
        
        // 读取标签名
        $nameStart = $pos;
        while ($pos < $len && preg_match('/[A-Za-z0-9:_-]/', $text[$pos])) {
            $pos++;
        }
        $tagName = substr($text, $nameStart, $pos - $nameStart);
        
        if ($tagName === '' || !isset($frameworkTags[$tagName])) {
            return null; // 不是框架标签
        }
        
        // 跳过空白
        while ($pos < $len && ctype_space($text[$pos])) {
            $pos++;
        }
        
        // 读取属性（如果有）
        $attrStart = $pos;
        $selfClosing = false;
        while ($pos < $len) {
            if ($text[$pos] === '/' && $pos + 1 < $len && $text[$pos + 1] === '>') {
                $selfClosing = true;
                $pos += 2;
                break;
            }
            if ($text[$pos] === '>') {
                $pos++;
                break;
            }
            $pos++;
        }
        
        $rawAttributes = trim(substr($text, $attrStart, $pos - $attrStart - ($selfClosing ? 2 : 1)));
        
        if ($selfClosing) {
            // 自闭合标签
            $tag = new TagNode($line, $tagName, []);
            $tag->selfClosing = true;
            $tag->rawAttributes = $rawAttributes;
            return ['node' => $tag, 'endPos' => $pos];
        }
        
        // 非自闭合标签，需要找到闭合标签
        $closeTag = '</' . $tagName . '>';
        $closePos = strpos($text, $closeTag, $pos);
        if ($closePos === false) {
            return null; // 找不到闭合标签
        }
        
        $content = substr($text, $pos, $closePos - $pos);
        $endPos = $closePos + strlen($closeTag);
        
        // 创建标签节点
        $tag = new TagNode($line, $tagName, []);
        $tag->selfClosing = false;
        $tag->rawAttributes = $rawAttributes;
        // 递归解析内容中的标签
        $tag->children = $this->parseAttributeValueWithTags($content, $line, $frameworkTags);
        
        return ['node' => $tag, 'endPos' => $endPos];
    }

    private function splitPhpBlocks(string $text): array
    {
        $result = [];
        $len = strlen($text);
        $i = 0;
        $buffer = '';
        while ($i < $len) {
            if ($text[$i] === '<' && $i + 1 < $len && $text[$i + 1] === '?') {
                if ($buffer !== '') {
                    $result[] = ['type' => 'text', 'value' => $buffer];
                    $buffer = '';
                }
                $end = strpos($text, self::PHP_CLOSE_TAG, $i + 2);
                if ($end === false) {
                    $buffer .= substr($text, $i);
                    break;
                }
                $php = substr($text, $i, $end - $i + 2);
                $result[] = ['type' => 'php', 'value' => $php];
                $i = $end + 2;
                continue;
            }
            $buffer .= $text[$i];
            $i++;
        }
        if ($buffer !== '') {
            $result[] = ['type' => 'text', 'value' => $buffer];
        }
        return $result;
    }

    /**
     * @param AstToken[] $tokens
     * @param array $frameworkTags 框架标签名称列表，用于区分框架标签和 HTML 标签
     * @return ProgramNode
     */
    private function parseTokensToAst(array $tokens, array $frameworkTags = []): ProgramNode
    {
        $root = new ProgramNode(1);
        $stack = [$root];
        
        foreach ($tokens as $token) {
            $current = $stack[count($stack) - 1];
            switch ($token->type) {
                case 'TEXT':
                    foreach ($this->parseTextNodes($token->value, $token->line) as $node) {
                        $current->children[] = $node;
                    }
                    break;
                case 'PHP_BLOCK':
                    $current->children[] = new PhpNode($token->line, $token->value, null);
                    break;
                case 'EXPR':
                    $tag = new TagNode($token->line, $token->meta['name'] ?? '', []);
                    $tag->tagKey = $token->meta['inlineKey'] ?? '@tag()';
                    $tag->inlineContent = $token->meta['value'] ?? '';
                    $tag->raw = $token->meta['raw'] ?? $token->value;
                    $current->children[] = $tag;
                    break;
                case 'TAG_OPEN':
                    $tagName = $token->value;
                    $rawAttributes = $token->meta['rawAttributes'] ?? '';
                    $rawMarkup = $token->meta['raw'] ?? '';
                    $selfClosing = (bool)($token->meta['selfClosing'] ?? false);
                    
                    // 判断是否为框架标签（需要严格嵌套）
                    $isFrameworkTag = isset($frameworkTags[$tagName]) || isset($frameworkTags['w:' . $tagName]);
                    
                    if (!$isFrameworkTag) {
                        // 非框架标签：解析其中可能存在的内联标签（如 @static()）和属性值中的框架标签
                        $parsedNodes = $this->parseNonFrameworkTagMarkup($rawMarkup, $token->line, $frameworkTags);
                        foreach ($parsedNodes as $pnode) {
                            $current->children[] = $pnode;
                        }
                        break;
                    }
                    
                    // 框架标签：创建 TagNode
                    $attrMap = $this->parseAttributesWithTokenizer($rawAttributes);
                    $attrNodes = [];
                    foreach ($attrMap as $name => $value) {
                        $attrNodes[] = new AttrNode($token->line, $name, $this->parseAttributeValueNodes($value, $token->line, $frameworkTags));
                    }
                    $tag = new TagNode($token->line, $tagName, $attrNodes);
                    
                    // 获取标签配置
                    $tagConfig = $frameworkTags[$tagName] ?? $frameworkTags['w:' . $tagName] ?? [];
                    
                    // 对于只定义了 tag-self-close 的标签（如 <else/>），即使 token 中没有正确识别为自闭合，
                    // 也应该强制将其视为自闭合标签
                    $isSelfCloseOnlyTag = !empty($tagConfig['tag-self-close']) 
                        && empty($tagConfig['tag']) 
                        && empty($tagConfig['tag-start']) 
                        && empty($tagConfig['tag-end']);
                    
                    $tag->selfClosing = $selfClosing || $isSelfCloseOnlyTag;
                    $tag->rawAttributes = $rawAttributes;
                    $tag->raw = $rawMarkup;
                    
                    if ($tag->selfClosing) {
                        $current->children[] = $tag;
                    } else {
                        $stack[] = $tag;
                    }
                    break;
                case 'TAG_CLOSE':
                    $name = $token->value;
                    $isFrameworkTag = isset($frameworkTags[$name]) || isset($frameworkTags['w:' . $name]);
                    
                    if (!$isFrameworkTag) {
                        // 非框架标签的闭合标签，直接作为文本输出（无需解析内联标签）
                        $current->children[] = new TextNode($token->line, '</' . $name . '>');
                        break;
                    }
                    
                    // 框架标签：在栈中查找匹配的开标签
                    $foundIndex = -1;
                    for ($i = count($stack) - 1; $i >= 1; $i--) {
                        if ($stack[$i] instanceof TagNode && $stack[$i]->name === $name) {
                            $foundIndex = $i;
                            break;
                        }
                    }
                    
                    if ($foundIndex === -1) {
                        // 未找到匹配的开标签，作为文本输出
                        $current->children[] = new TextNode($token->line, '</' . $name . '>');
                        break;
                    }
                    
                    // 自动闭合中间的所有标签
                    while (count($stack) > $foundIndex) {
                        $closed = array_pop($stack);
                        if ($closed instanceof TagNode) {
                            $parent = $stack[count($stack) - 1];
                            $parent->children[] = $closed;
                        }
                    }
                    break;
                case 'EOF':
                    break;
                default:
                    break;
            }
        }
        
        // 自动闭合所有未闭合的标签（宽松模式）
        while (count($stack) > 1) {
            $unclosed = array_pop($stack);
            if ($unclosed instanceof TagNode) {
                $parent = $stack[count($stack) - 1];
                $parent->children[] = $unclosed;
            }
        }
        
        return $root;
    }

    private function buildAttributesFromRaw(string $rawAttributes): array
    {
        $formatedAttributes = $this->parseAttributesWithTokenizer($rawAttributes);
        foreach ($formatedAttributes as $key => $value) {
            if ($value === '') {
                continue;
            }
            $nodes = $this->parseAttributeValueNodes($value, 0);
            $stringValue = $this->buildStringFromNodes($nodes);
            $formatedAttributes[$key] = $stringValue;
        }

        foreach ($formatedAttributes as $key => $value) {
            if ($value === '') {
                continue;
            }
            $parsed = self::parsePhpCodeToken($value);
            if ($parsed['is_php']) {
                $formatedAttributes[$key] = $parsed['expression'];
                $formatedAttributes['__php_' . $key] = $value;
            }
        }
        return $formatedAttributes;
    }

    private function buildStringFromNodes(array $nodes): string
    {
        $result = '';
        foreach ($nodes as $node) {
            if ($node instanceof AstTextNode || $node instanceof TextNode) {
                $result .= $node->value;
            } elseif ($node instanceof AstPhpNode || $node instanceof PhpNode) {
                $result .= $node->code;
            } elseif ($node instanceof AstPhpPlaceholder) {
                $result .= $node->placeholder;
            } elseif ($node instanceof AstTagNode || $node instanceof TagNode) {
                $result .= $this->buildOriginalTagMarkup($node);
            }
        }
        return $result;
    }

    private function isNodesDynamic(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof AstPhpNode || $node instanceof PhpNode || $node instanceof AstPhpPlaceholder) {
                return true;
            }
            if ($node instanceof AstTagNode || $node instanceof TagNode) {
                return true;
            }
        }
        return false;
    }

    private function isAttributesDynamic(array $attributes): bool
    {
        foreach ($attributes as $attr) {
            if (!$attr instanceof AttrNode && !$attr instanceof AstAttrNode) {
                continue;
            }
            if ($this->isNodesDynamic($attr->value)) {
                return true;
            }
        }
        return false;
    }

    private function isInlineContentDynamic(?string $content): bool
    {
        if ($content === null) {
            return false;
        }
        $trimmed = trim($content);
        if ($trimmed === '') {
            return false;
        }
        if (str_contains($trimmed, '<' . '?') || str_contains($trimmed, '{{')) {
            return true;
        }
        if (preg_match('/^([\'"])(.*)\1$/', $trimmed)) {
            return false;
        }
        // 静态路径字符：字母、数字、下划线、点、冒号、短横线、斜杠
        if (preg_match('/^[A-Za-z0-9_.:\-\/]+$/', $trimmed)) {
            return false;
        }
        return true;
    }

    /**
     * 控制流标签 - 这些标签不应该被作为独立框架标签处理，
     * 而是输出为原始 HTML 标记，由父标签（如 hook, if）在其内容中解析处理
     * 
     * 注意：else 和 elseif 需要保持原样，因为：
     * 1. 在 <w:hook> 标签中，<else/> 用作分隔符，由 hook 回调函数解析
     * 2. 在 <if> 标签中，内容会被 tmp_replace 重新处理，<else/> 会被正确编译
     */
    private const PASSTHROUGH_TAGS = ['else', 'elseif', 'w:else', 'w:elseif'];

    private function determineTagStage(TagNode $node): string
    {
        // 编译时标签候选列表（包含 w: 前缀版本）
        $compileCandidates = [
            'css', 'js', 'url', 'frontend-url', 'backend-url', 'backend-api', 'api',
            'template', 'include', 'static', 'theme:css', 'theme:js', 'theme:template',
            // w: 前缀版本
            'w:css', 'w:js', 'w:url', 'w:frontend-url', 'w:backend-url', 'w:backend-api', 'w:api',
            'w:template', 'w:include', 'w:static', 'w:theme:css', 'w:theme:js', 'w:theme:template'
        ];
        
        // 强制运行时执行的标签（避免编译时递归）
        $runtimeOnlyTags = ['acl', 'w:acl'];
        if (in_array($node->name, $runtimeOnlyTags, true)) {
            return self::STAGE_RUNTIME;
        }
        
        $hasDynamicAttrs = $this->isAttributesDynamic($node->attributes);
        // 对于 template/include 标签，子内容（模板路径）应该被视为静态
        // 只检查属性是否动态，不检查子内容
        $isTemplateTag = in_array($node->name, ['template', 'w:template', 'include', 'w:include'], true);
        $hasDynamicChildren = $isTemplateTag ? false : $this->isNodesDynamic($node->children);
        $hasDynamicInline = ($node->tagKey === '@tag()' || $node->tagKey === '@tag{}')
            ? $this->isInlineContentDynamic($node->inlineContent)
            : false;
        $isDynamic = $hasDynamicAttrs || $hasDynamicChildren || $hasDynamicInline;

        if ($node->name === 'lang' || $node->name === 'w:lang') {
            return $isDynamic ? self::STAGE_RUNTIME : self::STAGE_COMPILE_TIME;
        }

        if (in_array($node->name, $compileCandidates, true)) {
            return $isDynamic ? self::STAGE_RUNTIME : self::STAGE_COMPILE_TIME;
        }

        return self::STAGE_COMPILE_TIME;
    }

    private function compileAst(ProgramNode $root, array $tags, Template $template, string $fileName): ProgramNode
    {
        $root->children = $this->compileNodes($root->children, $tags, $template, $fileName);
        return $root;
    }

    private function compileNodes(array $nodes, array $tags, Template $template, string $fileName): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if ($node instanceof TagNode) {
                // 控制流标签（else, elseif）直接输出为原始标记，由父标签（如 hook, if）在其内容中解析处理
                if (in_array($node->name, self::PASSTHROUGH_TAGS, true)) {
                    // 获取标签配置，检查是否只定义了 tag-self-close
                    $tagConfig = $tags[$node->name] ?? $tags['w:' . $node->name] ?? [];
                    $isSelfCloseOnlyTag = !empty($tagConfig['tag-self-close']) 
                        && empty($tagConfig['tag']) 
                        && empty($tagConfig['tag-start']) 
                        && empty($tagConfig['tag-end']);
                    
                    // 对于只定义了 tag-self-close 的标签，强制输出自闭合形式
                    if ($isSelfCloseOnlyTag) {
                        $attrs = $node->rawAttributes ?? '';
                        $result[] = new TextNode($node->line, '<' . $node->name . $attrs . '/>');
                    } else {
                        $result[] = new TextNode($node->line, $this->buildOriginalTagMarkup($node));
                    }
                    continue;
                }
                
                // 编译属性值中的标签节点
                foreach ($node->attributes as $attr) {
                    if ($attr instanceof AttrNode && is_array($attr->value)) {
                        $attr->value = $this->compileAttributeValueNodes($attr->value, $tags, $template, $fileName);
                    }
                }
                
                // 对于 hook/w:hook 标签，不递归编译子节点，因为回调函数需要原始的 <else/> 来分割内容
                $isHookTag = ($node->name === 'hook' || $node->name === 'w:hook');
                $isSlotTag = ($node->name === 'slot' || $node->name === 'w:slot');
                if ($isSlotTag) {
                    $node->children = $this->selectSlotElseFallbackNodes($node->children);
                }
                if (!$isHookTag) {
                    $node->children = $this->compileNodes($node->children, $tags, $template, $fileName);
                }
                // 规范化标签名（w:template -> template）
                $normalizedName = str_starts_with($node->name, 'w:') 
                    ? substr($node->name, 2) 
                    : $node->name;
                $tagKey = $tags[$node->name] ?? $tags[$normalizedName] ?? null;
                
                if ($tagKey !== null) {
                    $node->executionStage = $this->determineTagStage($node);
                    if ($node->executionStage === self::STAGE_COMPILE_TIME) {
                        // 使用规范化名称查找回调
                        $tagsForRender = $tags;
                        if (!isset($tags[$node->name]) && isset($tags[$normalizedName])) {
                            $tagsForRender[$node->name] = $tags[$normalizedName];
                        }
                        $rendered = $this->renderTagNode($node, $tagsForRender, $template, $fileName);
                        if ($isHookTag) {
                            $rendered = $this->stripLeakedHookFallbackDelimiter($rendered);
                        }
                        $result = array_merge($result, $this->compileStringToNodes($rendered, $tags, $template, $fileName));
                        continue;
                    }
                }
            }
            $result[] = $node;
        }
        return $result;
    }
    
    /**
     * 编译属性值中的节点（递归处理标签节点）
     */
    private function selectSlotElseFallbackNodes(array $children): array
    {
        foreach ($children as $index => $child) {
            if (($child instanceof TagNode || $child instanceof AstTagNode)
                && ($child->name === 'else' || $child->name === 'w:else')
            ) {
                return array_slice($children, $index + 1);
            }
        }

        return $children;
    }

    private function compileAttributeValueNodes(array $nodes, array $tags, Template $template, string $fileName): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if ($node instanceof TagNode) {
                // 递归编译属性值中的标签的属性
                foreach ($node->attributes as $attr) {
                    if ($attr instanceof AttrNode && is_array($attr->value)) {
                        $attr->value = $this->compileAttributeValueNodes($attr->value, $tags, $template, $fileName);
                    }
                }
                // 递归编译子节点
                $node->children = $this->compileNodes($node->children, $tags, $template, $fileName);
                
                if (isset($tags[$node->name])) {
                    $node->executionStage = $this->determineTagStage($node);
                    if ($node->executionStage === self::STAGE_COMPILE_TIME) {
                        // 编译期执行的标签，将其渲染结果转换为节点
                        $rendered = $this->renderTagNode($node, $tags, $template, $fileName);
                        // 渲染结果直接作为文本节点
                        if ($rendered !== '') {
                            $result[] = new TextNode($node->line, $rendered);
                        }
                        continue;
                    }
                }
            }
            $result[] = $node;
        }
        return $result;
    }

    private function compileStringToNodes(string $content, array $tags, Template $template, string $fileName): array
    {
        if ($content === '') {
            return [];
        }
        $tokens = $this->tokenizeTemplate($content);
        $ast = $this->parseTokensToAst($tokens, $tags);
        $ast = $this->compileAst($ast, $tags, $template, $fileName);
        $ast = $this->optimizeAst($ast);
        return $ast->children;
    }

    private function stripLeakedHookFallbackDelimiter(string $content): string
    {
        $patterns = [
            '/<(?:w:)?else\s*\/?>/i',
            '/<\?php\s*else\s*:?\s*\?>/i',
        ];

        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $delimiter = $matches[0][0];
            $delimiterOffset = (int)$matches[0][1];
            $candidateHookName = preg_replace('/\s+/', '', substr($content, 0, $delimiterOffset));
            if (!is_string($candidateHookName)
                || $candidateHookName === ''
                || !preg_match('/^[A-Za-z0-9_.\-:]+$/', $candidateHookName)
            ) {
                continue;
            }

            return substr($content, $delimiterOffset + strlen($delimiter));
        }

        return $content;
    }

    private function optimizeAst(ProgramNode $root): ProgramNode
    {
        $optimized = [];
        foreach ($root->children as $node) {
            if ($node instanceof TextNode && $node->value === '') {
                continue;
            }
            if ($node instanceof TextNode && !empty($optimized)) {
                $last = $optimized[count($optimized) - 1];
                if ($last instanceof TextNode) {
                    $last->value .= $node->value;
                    continue;
                }
            }
            $optimized[] = $node;
        }
        $root->children = $optimized;
        return $root;
    }

    private function resolveTagKey(TagNode $node, array $tagConfig): string
    {
        if ($node->tagKey) {
            return $node->tagKey;
        }
        if ($node->selfClosing) {
            if (!empty($tagConfig['tag-self-close-with-attrs']) && trim($node->rawAttributes ?? '') !== '') {
                return 'tag-self-close-with-attrs';
            }
            if (!empty($tagConfig['tag-self-close'])) {
                return 'tag-self-close';
            }
        }
        if (!empty($tagConfig['tag'])) {
            return 'tag';
        }
        if (!empty($tagConfig['tag-start']) && !empty($tagConfig['tag-end'])) {
            return 'tag-start';
        }
        // 如果标签只定义了 tag-self-close（如 <else/>），但没有被识别为自闭合标签，
        // 仍然应该使用 tag-self-close 类型，而不是默认的 'tag'
        if (!empty($tagConfig['tag-self-close'])) {
            return 'tag-self-close';
        }
        return 'tag';
    }

    private function renderTagNode(TagNode $node, array $tags, Template $template, string $fileName): string
    {
        $config = $tags[$node->name] ?? null;
        if ($config === null) {
            return $this->buildOriginalTagMarkup($node);
        }
        $config = $this->enrichTagConfigWithSource($config, $fileName, $node->line ?? 0);
        $tagKey = $this->resolveTagKey($node, $config);
        $rawAttributes = $node->rawAttributes ?? '';
        
        // 对于 hook/w:hook 标签，使用原始内容而不是 generatePhpFromNodes
        $isHookTag = ($node->name === 'hook' || $node->name === 'w:hook');
        if ($isHookTag) {
            $content = $this->buildOriginalChildrenContent($node->children);
        } elseif (!$this->isNodesDynamic($node->children)) {
            // 子节点全为静态时用字面内容，避免依赖 generatePhpFromNodes 的节点类型
            $content = $this->buildStringFromNodes($node->children);
        } else {
            $content = $this->generatePhpFromNodes($node->children, $tags, $template, $fileName);
        }
        $rawContent = $node->rawContent ?? '';
        if ($content === '' && str_starts_with($rawContent, '__STATIC_CHILDREN__')) {
            $content = substr($rawContent, 19);
        }
        $tagData = $this->buildTagData($node, $content);
        $attributes = $this->buildAttributesFromRaw($rawAttributes);
        if ($tagKey === 'tag-start' && !empty($config['tag-end'])) {
            $start = $config['callback']('tag-start', $config, $tagData, $attributes, $template);
            $end = $config['callback']('tag-end', $config, $tagData, $attributes, $template);
            
            // 对于 if 标签，需要将内容中的 <else/> 和 <elseif .../> 转换为 PHP 代码
            if ($node->name === 'if' || $node->name === 'w:if') {
                // 处理 <elseif condition="..."/>
                $content = preg_replace_callback(
                    '/<(?:w:)?elseif\s+condition\s*=\s*["\']([^"\']+)["\']\s*\/?>/i',
                    function ($matches) {
                        $condition = $this->varParser($this->checkVar($matches[1]));
                        return self::PHP_OPEN_TAG . 'php elseif(' . $condition . '):' . self::PHP_CLOSE_TAG;
                    },
                    $content
                );
                // 处理 <else/> 和 <else />
                $content = preg_replace('/<(?:w:)?else\s*\/?>/i', self::PHP_OPEN_TAG . 'php else:' . self::PHP_CLOSE_TAG, $content);
            }
            
            return $start . $content . $end;
        }

        return $config['callback']($tagKey, $config, $tagData, $attributes, $template);
    }

    private function buildTagData(TagNode $node, string $content): array
    {
        if ($node->tagKey && ($node->tagKey === '@tag()' || $node->tagKey === '@tag{}')) {
            return [$node->raw ?? '', $node->inlineContent ?? ''];
        }
        return [$node->raw ?? $this->buildOriginalTagMarkup($node), $node->rawAttributes ?? '', $content];
    }

    private function buildOriginalTagMarkup(AstTagNode|TagNode $node): string
    {
        $attrs = $node->rawAttributes ?? '';
        
        if ($node->selfClosing) {
            return '<' . $node->name . $attrs . '/>';
        }
        $content = $this->buildStringFromNodes($node->children);
        return '<' . $node->name . $attrs . '>' . $content . '</' . $node->name . '>';
    }

    /**
     * 构建原始子节点内容，保留标签形式（不执行回调）
     * 用于 hook 标签，需要保留 <else/> 等标签让回调函数处理
     */
    private function buildOriginalChildrenContent(array $children): string
    {
        $content = '';
        foreach ($children as $idx => $child) {
            $added = '';
            if ($child instanceof AstTextNode) {
                $added = $child->value;
            } elseif ($child instanceof AstPhpNode) {
                $added = $child->code;
            } elseif ($child instanceof AstPhpPlaceholder) {
                $added = $child->placeholder;
            } elseif ($child instanceof AstTagNode) {
                $added = $this->buildOriginalTagMarkup($child);
            }
            
            $content .= $added;
        }
        
        return $content;
    }

    private function generatePhpFromAst(ProgramNode $root, array $tags, Template $template, string $fileName): string
    {
        return $this->generatePhpFromNodes($root->children, $tags, $template, $fileName);
    }

    private function generatePhpFromNodes(array $nodes, array $tags, Template $template, string $fileName): string
    {
        $output = '';
        foreach ($nodes as $node) {
            if ($node instanceof TextNode) {
                $output .= $node->value;
            } elseif ($node instanceof PhpNode) {
                $output .= $node->code;
            } elseif ($node instanceof TagNode) {
                $config = $tags[$node->name] ?? null;
                if ($config === null) {
                    $output .= $this->buildOriginalTagMarkup($node);
                    continue;
                }
                $tagKey = $this->resolveTagKey($node, $config);
                $attrsExpr = $this->buildRuntimeAttributesExpression($node->attributes);
                $contentExpr = $this->buildChildrenBufferExpression($node->children, $tags, $template, $fileName);
                $rawAttrs = addslashes($node->rawAttributes ?? '');
                $inlineContent = addslashes($node->inlineContent ?? '');
                // 将 $this 赋值给 $_template 变量，以便在闭包中使用
                $output .= self::PHP_OPEN_TAG . 'php $_template = $this; echo $this->getTaglib()->renderRuntimeTag($this, \'' .
                    addslashes($node->name) . '\', \'' . $tagKey . '\', ' . $attrsExpr . ', ' . $contentExpr .
                    ', ' . var_export($fileName, true) . ', \'' . $rawAttrs . '\', \'' . $inlineContent . '\');' .
                    self::PHP_CLOSE_TAG;
            }
        }
        return $output;
    }

    private function buildRuntimeAttributesExpression(array $attributes): string
    {
        if (empty($attributes)) {
            return '[]';
        }
        $parts = [];
        foreach ($attributes as $attr) {
            if (!$attr instanceof AttrNode) {
                continue;
            }
            $expr = $this->buildNodesExpression($attr->value);
            $parts[] = '\'' . addslashes($attr->name) . '\' => ' . $expr;
        }
        return '[' . implode(', ', $parts) . ']';
    }

    private function buildNodesExpression($nodes): string
    {
        if ($nodes instanceof AstNode) {
            $nodes = [$nodes];
        }
        $parts = [];
        foreach ($nodes as $node) {
            if ($node instanceof TextNode) {
                $parts[] = '\'' . addslashes($node->value) . '\'';
            } elseif ($node instanceof PhpNode) {
                $parts[] = $node->expression !== null ? '(' . $node->expression . ')' : '\'\'';
            }
        }
        if (empty($parts)) {
            return '\'\'';
        }
        return implode(' . ', $parts);
    }

    private function buildChildrenBufferExpression(array $children, array $tags, Template $template, string $fileName): string
    {
        $childPhp = $this->generatePhpFromNodes($children, $tags, $template, $fileName);
        // 在闭包内部提取模板数据和当前作用域的局部变量，使变量可在闭包中访问
        // 使用 $_template 变量（在调用 renderRuntimeTag 之前已赋值），因为不能使用 use ($this)
        // 使用 get_defined_vars() 捕获当前作用域的所有变量（包括 foreach 循环变量如 $page, $index 等）
        // 注意：先提取模板数据，再提取局部变量（EXTR_SKIP 确保模板数据优先不被覆盖）
        // 过滤掉可能导致问题的特殊变量（如 $this, $_template 等）
        return '(function($_local_vars) use ($_template) { ' .
            '$_excluded = [\'this\', \'_template\', \'_local_vars\']; ' .
            '$_local_vars = array_diff_key($_local_vars, array_flip($_excluded)); ' .
            'extract($_template->getData(), EXTR_SKIP); ' .
            'extract($_local_vars, EXTR_SKIP); ' .
            '\\Weline\\Framework\\Runtime\\FiberOutputBuffer::beginCapture(); try { '
            . self::PHP_CLOSE_TAG . $childPhp . self::PHP_OPEN_TAG
            . 'php return \\Weline\\Framework\\Runtime\\FiberOutputBuffer::endCapture();'
            . ' } catch (\\Throwable $__weline_children_e) {'
            . ' \\Weline\\Framework\\Runtime\\FiberOutputBuffer::discardCapture();'
            . ' throw $__weline_children_e; } })(get_defined_vars())';
    }

    public function renderRuntimeTag(
        Template $template,
        string $tagName,
        string $tagKey,
        array $attributes,
        string $content = '',
        string $fileName = '',
        string $rawAttributes = '',
        string $inlineContent = ''
    ): string {
        $tags = $this->getTags($template, $fileName, $content);
        $config = $tags[$tagName] ?? null;
        if ($config === null) {
            return $content;
        }
        $config = $this->enrichTagConfigWithSource($config, $fileName);
        $config[self::RENDER_PHASE_KEY] = self::RENDER_PHASE_RUNTIME;
        $tagData = ($tagKey === '@tag()' || $tagKey === '@tag{}')
            ? [$inlineContent, $inlineContent]
            : [$this->buildRuntimeRawTag($tagName, $rawAttributes, $content, $tagKey), $rawAttributes, $content];

        if (isset($config['runtime_callback']) && \is_callable($config['runtime_callback'])) {
            $result = $config['runtime_callback']($template, $tagKey, $attributes, $content, $tagData);
            // 保证严格返回类型为 string：运行期标签回调偶发返回 null 会导致 500 TypeError。
            if ($result === null) {
                return '';
            }
            return \is_string($result) ? $result : (string)$result;
        }

        if ($tagKey === 'tag-start' && !empty($config['tag-end']) && isset($config['callback']) && \is_callable($config['callback'])) {
            $start = $config['callback']('tag-start', $config, $tagData, $attributes, $template);
            $end = $config['callback']('tag-end', $config, $tagData, $attributes, $template);
            $start = \is_string($start) ? $start : (string)$start;
            $end = \is_string($end) ? $end : (string)$end;

            return $start . $content . $end;
        }

        $result = $config['callback']($tagKey, $config, $tagData, $attributes, $template);
        if ($result === null) {
            return '';
        }
        if (!\is_string($result)) {
            return (string)$result;
        }
        // 自定义标签（file-manager 等）的 callback 契约是「返回可拼进编译产物的 PHP」。
        // 属性里一旦有 @lang / {{ }}，StageResolver 会改走本方法并把返回值 echo 成 HTML。
        // 浏览器把 `<?` 当成处理指令，在 `=>` 的第一个 `>` 处截断，属性源码就漏到页面上。
        // 这里只认 framework_view_process_block(...) 这一条拼接形态，在模板数据作用域里执行。
        $realized = $this->realizeSplicedBlockEcho($template, $result);
        if ($realized !== null) {
            return $realized;
        }

        return $result;
    }

    /**
     * {@see \Weline\Framework\Taglib\OwnsChildCompilationInterface} 标签处理自身子源码的唯一入口。
     *
     * 编译期：返回可拼进编译产物的 PHP。
     * 运行期：回调返回值会被直接输出，所以把可信的子模板源码编译成按渲染维度分目录的文件，
     * 在当前模板作用域执行后只返回 HTML；运行期属性值永远不进入编译或 eval。
     *
     * $contextDigest 是子源码编译结果所依赖的父标签上下文摘要（由调用方声明），两个阶段都进入缓存身份。
     */
    public function processOwnedChildren(Template $template, string $source, array $config, string $contextDigest = ''): string
    {
        if (($config[self::RENDER_PHASE_KEY] ?? '') !== self::RENDER_PHASE_RUNTIME) {
            return (string)$this->compile($template, $source, (string)($config['file'] ?? ''), $contextDigest);
        }
        if (\trim($source) === '') {
            return '';
        }
        $identity = \hash('xxh3', $source . "\0" . $contextDigest);

        return $template->fetchSourceHtml(
            'taglib-owned-children.phtml',
            $source,
            'taglib-owned-children/' . $identity . '.phtml',
            $identity
        );
    }

    /**
     * 把编译期拼接用的 `<?php echo framework_view_process_block(...);?>` 在当前模板数据上执行。
     *
     * 只接受整段就是这一次调用的字符串。其它 PHP 片段保持原样返回，避免把任意回调输出送进 eval。
     * `$vars=['name'=>&$name]` 依赖 extract 后的模板数据；控制器 assign 的变量因此可见。
     */
    private function realizeSplicedBlockEcho(Template $template, string $php): ?string
    {
        $trimmed = \trim($php);
        if (\preg_match(
            '/^<\?(?:php|=)\s*echo\s+(framework_view_process_block\s*\(.*\))\s*;\s*\?>$/s',
            $trimmed,
            $matches
        ) !== 1) {
            return null;
        }

        $expression = $matches[1];
        if (!$this->isSafeLiteralExpression($expression, true, 'framework_view_process_block')) {
            return null;
        }
        $data = $template->getData();
        if (!\is_array($data)) {
            $data = [];
        }
        if (\preg_match_all('/&\$([A-Za-z_][A-Za-z0-9_]*)/', $expression, $names) > 0) {
            foreach ($names[1] as $name) {
                if (!\array_key_exists($name, $data)) {
                    $data[$name] = null;
                }
            }
        }

        $result = (static function (array $__weline_tpl_data, string $__weline_expr): mixed {
            \extract($__weline_tpl_data, EXTR_SKIP);

            return eval('return ' . $__weline_expr . ';');
        })($data, $expression);

        return \is_string($result) ? $result : (string)$result;
    }

    private function enrichTagConfigWithSource(array $config, string $fileName, int $line = 0): array
    {
        if ($fileName !== '') {
            $config['file'] = $fileName;
        }
        if ($line > 0) {
            $config['line'] = $line;
        }

        return $config;
    }

    private function buildRuntimeRawTag(string $tagName, string $rawAttributes, string $content, string $tagKey): string
    {
        if ($tagKey === 'tag-self-close' || $tagKey === 'tag-self-close-with-attrs') {
            return '<' . $tagName . $rawAttributes . '/>';
        }
        return '<' . $tagName . $rawAttributes . '>' . $content . '</' . $tagName . '>';
    }

    /**
     * 标签替换（v1 API，已废弃）
     * 
     * @deprecated 请使用 compile() 方法
     */
    public function tagReplace(Template &$template, string &$content, string &$fileName = ''): array|string
    {
        // 调用新的 compile 方法
        $content = $this->compile($template, $content, $fileName);
        return $content;
    }
    public function parse(Template &$template, string $fileName = '', string $content = ''): string
    {
        return $this->compile($template, $content, $fileName);
    }
}

class AstToken
{
    public string $type;
    public string $value;
    public int $line;
    public int $column;
    public array $meta;

    public function __construct(string $type, string $value, int $line, int $column, array $meta = [])
    {
        $this->type = $type;
        $this->value = $value;
        $this->line = $line;
        $this->column = $column;
        $this->meta = $meta;
    }
}

abstract class AstNode
{
    public int $line;

    public function __construct(int $line)
    {
        $this->line = $line;
    }
}

class ProgramNode extends AstNode
{
    public array $children = [];
}

class FragmentNode extends AstNode
{
    public array $children = [];
}

class TextNode extends AstNode
{
    public string $value;

    public function __construct(int $line, string $value)
    {
        parent::__construct($line);
        $this->value = $value;
    }
}

class PhpNode extends AstNode
{
    public string $code;
    public ?string $expression;

    public function __construct(int $line, string $code, ?string $expression)
    {
        parent::__construct($line);
        $this->code = $code;
        $this->expression = $expression;
    }
}

class TagNode extends AstNode
{
    public string $name;
    public array $attributes = [];
    public array $children = [];
    public bool $selfClosing = false;
    public ?string $tagKey = null;
    public ?string $rawAttributes = null;
    public ?string $inlineContent = null;
    public ?string $executionStage = null;
    public $handler = null;
    public ?string $raw = null;

    public function __construct(int $line, string $name, array $attributes)
    {
        parent::__construct($line);
        $this->name = $name;
        $this->attributes = $attributes;
    }
}

class AttrNode extends AstNode
{
    public string $name;
    public array $value;

    public function __construct(int $line, string $name, array $value)
    {
        parent::__construct($line);
        $this->name = $name;
        $this->value = $value;
    }
}
