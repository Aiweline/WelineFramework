<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\I18n\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\I18n\Api\Translation\TranslationCollectorInterface;
use Weline\I18n\Service\DictionaryAreaPolicy;

/**
 * 翻译字符串收集服务
 * 统一的翻译字符串提取服务，供模块管理器、主题创建和i18n收集命令使用
 */
class TranslationCollector implements TranslationCollectorInterface
{
    /**
     * 从指定目录或模块收集翻译字符串（数组版本，向后兼容）
     * 需要完整数组时使用（如 array_keys、count 等操作）
     * @param string|null $modulePath 模块路径，如果为null则收集所有模块
     * @param string|null $moduleName 模块名称（用于显示），如果为null则从路径推断
     * @return array [原文 => ['file' => 文件路径, 'context' => 上下文]]
     */
    public function collect(?string $modulePath = null, ?string $moduleName = null): array
    {
        return iterator_to_array($this->collectLazy($modulePath, $moduleName));
    }

    private function yieldFiberCheckpoint(int $processedFiles): void
    {
        if ($processedFiles % self::FIBER_CHECKPOINT_INTERVAL !== 0) {
            return;
        }

        // WLS SSE/HTTP Fiber 必须走 SchedulerSystem；裸 Fiber::suspend 不会被调度器唤醒。
        if (class_exists(SchedulerSystem::class)) {
            SchedulerSystem::yield();

            return;
        }

        if (class_exists(\Fiber::class) && \Fiber::getCurrent() !== null) {
            // Exempt from the request-Fiber cancellation invariant: this
            // branch is only reachable when SchedulerSystem does not exist
            // (standalone extraction). Without the framework runtime there is
            // no WLS request Fiber, no retirement path and no cancellation
            // mark, so a bare suspend cannot lose a cancellation wakeup.
            \Fiber::suspend();
        }
    }

    /**
     * 从指定目录或模块收集翻译字符串（惰性 Generator 版本）
     * 逐条产出翻译字符串，不在内存中累积完整数组，适合大规模扫描场景
     * @param string|null $modulePath 模块路径，如果为null则收集所有模块
     * @param string|null $moduleName 模块名称（用于显示），如果为null则从路径推断
     * @return \Generator<string, array{file: string, context: string, module: string, area: string}>
     */
    public function collectLazy(?string $modulePath = null, ?string $moduleName = null): \Generator
    {
        if ($modulePath === null) {
            // 收集所有模块
            $appCodePath = Env::path_CODE;
            if (is_dir($appCodePath)) {
                $dirIterator = new \RecursiveDirectoryIterator($appCodePath, \RecursiveDirectoryIterator::SKIP_DOTS);
                $iterator = new \RecursiveIteratorIterator($dirIterator, \RecursiveIteratorIterator::SELF_FIRST);
                
                foreach ($iterator as $file) {
                    if ($file->isDir()) {
                        $depth = $iterator->getDepth();
                        if ($depth === 1) {
                            $modPath = $file->getPathname();
                            $pathParts = explode(DS, str_replace($appCodePath, '', $modPath));
                            $pathParts = array_filter($pathParts);
                            $pathParts = array_values($pathParts);
                            
                            if (count($pathParts) === 2) {
                                $modName = $pathParts[0] . '_' . $pathParts[1];
                                // yield from 直接透传子生成器，无中间数组
                                yield from $this->yieldFromDirectory($modPath, $modName);
                            }
                        }
                    }
                }
            }
        } else {
            if (!is_dir($modulePath)) {
                return;
            }
            
            if ($moduleName === null) {
                $pathParts = explode(DS, trim($modulePath, DS));
                if (count($pathParts) >= 2) {
                    $moduleName = $pathParts[count($pathParts) - 2] . '_' . $pathParts[count($pathParts) - 1];
                } else {
                    $moduleName = basename($modulePath);
                }
            }
            
            yield from $this->yieldFromDirectory($modulePath, $moduleName);
        }
    }
    
    /**
     * 需要排除的目录名（这些目录不包含需要翻译的源码）
     */
    private const EXCLUDED_DIRS = [
        'node_modules' => true,
        'vendor' => true,
        'dist' => true,
        'build' => true,
        '.git' => true,
        '.svn' => true,
        'cache' => true,
        'generated' => true,
        'var' => true,
        'pub' => true,
        'doc' => true,
        'docs' => true,
        'test' => true,
        'tests' => true,
        'coverage' => true,
        'tmp' => true,
        'temp' => true,
        'log' => true,
        'logs' => true,
        'wasm' => true,
        'lib' => true,
        'libs' => true,
        'third-party' => true,
        'third_party' => true,
        'thirdparty' => true,
        'browser-extension' => true,
        'browser-extension-backup' => true,
        'weline-browser-mcp' => true,
        'bower_components' => true,
        '.idea' => true,
        '.vscode' => true,
        '.cursor' => true,
    ];

    private const SCAN_FILE_EXTENSIONS = [
        'php' => true,
        'phtml' => true,
        'js' => true,
    ];

    private const FIBER_CHECKPOINT_INTERVAL = 8;

    /**
     * 读取文件的最大大小（字节），超过此大小的文件跳过（512KB）
     * 正常的翻译源文件不会超过这个大小，大文件通常是打包产物
     */
    private const MAX_FILE_SIZE = 524288;

    private const CODE_PATTERNS = [
        '/\$[a-zA-Z_][a-zA-Z0-9_]*/',
        '/->[a-zA-Z_][a-zA-Z0-9_]*\s*\(/',
        '/::[a-zA-Z_][a-zA-Z0-9_]*/',
        '/\[.*?\$.*?\]/',
        '/\(.*?\$.*?\)/',
        '/function\s*\(/',
        '/return\s+/',
        '/if\s*\(/',
        '/else\s*\{/',
        '/foreach\s*\(/',
        '/while\s*\(/',
        '/for\s*\(/',
        '/class\s+/',
        '/namespace\s+/',
        '/use\s+/',
        '/extends\s+/',
        '/implements\s+/',
        '/getMessageManager\(\)/',
        '/getData\(/',
        '/addWarning\(/',
        '/fields_[A-Z_]+/',
        '/php\s+bin/',
        '/translate:model/',
        '/i18n:collect/',
        '/\$this->/',
        '/\]\)/',
        '/\)\)/',
        '/\'\s*,\s*\[/',
        '/\'\s*\)/',
        '/\$this->countries/',
        '/\$this->localeNames/',
        '/Name::fields/',
    ];

    /**
     * 从指定目录提取翻译字符串（Generator 版本）
     * 逐文件读取、逐条产出，内存中同时只持有一个文件的内容
     * @param string $directory 目录路径
     * @param string $moduleName 模块名称
     * @return \Generator<string, array{file: string, context: string, module: string, area: string}>
     */
    private function yieldFromDirectory(string $directory, string $moduleName): \Generator
    {
        if (!is_dir($directory)) {
            return;
        }
        
        try {
            $dirIterator = new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS);
            $filterIterator = new \RecursiveCallbackFilterIterator($dirIterator, function ($current, $key, $iterator) {
                if ($current->isDir() && isset(self::EXCLUDED_DIRS[strtolower($current->getFilename())])) {
                    return false;
                }
                return true;
            });
            $iterator = new \RecursiveIteratorIterator($filterIterator);
            $processedFiles = 0;
            $directoryPrefixLength = strlen(rtrim($directory, '/\\'));
            
            foreach ($iterator as $file) {
                $ext = strtolower($file->getExtension());
                if (!$file->isFile() || !isset(self::SCAN_FILE_EXTENSIONS[$ext])) {
                    continue;
                }
                // 跳过超大文件（打包产物、minified JS 等）
                $fileSize = $file->getSize();
                if ($fileSize > self::MAX_FILE_SIZE || $fileSize === 0) {
                    continue;
                }
                
                $pathname = $file->getPathname();
                $content = file_get_contents($pathname);
                if ($content === false) {
                    continue;
                }
                $processedFiles++;
                if (!$this->hasTranslationMarkers($content)) {
                    unset($content);
                    $this->yieldFiberCheckpoint($processedFiles);
                    continue;
                }
                $relativePath = substr($pathname, $directoryPrefixLength) ?: $pathname;
                
                // 1. 匹配 <lang>...</lang> 标签
                if (preg_match_all('/<lang>(.*?)<\/lang>/s', $content, $matches)) {
                    foreach ($matches[1] as $match) {
                        $match = trim($match);
                        if (!empty($match) && $this->isValidTranslationString($match)) {
                            yield $match => ['file' => $relativePath, 'context' => 'Template', 'module' => $moduleName, 'area' => DictionaryAreaPolicy::evidenceFromPath($pathname)];
                        }
                    }
                }
                
                // 2. 匹配 @lang(...) 格式（只匹配字符串字面量）
                if (preg_match_all('/@lang\s*\(\s*(["\'])((?:[^\\\\\1\n\r]|\\\\.)*?)\1\s*\)/s', $content, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[2] as $index => $matchData) {
                        $match = str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $matchData[0]);
                        $match = trim($match);
                        if (!empty($match) && $this->isValidTranslationString($match)) {
                            yield $match => ['file' => $relativePath, 'context' => 'Template', 'module' => $moduleName, 'area' => DictionaryAreaPolicy::evidenceFromPath($pathname)];
                        }
                    }
                }
                
                // 3. 匹配 @lang{...} 格式（与运行时一致：剥离包裹引号）
                if (preg_match_all('/@lang\{(.*?)}/s', $content, $matches)) {
                    foreach ($matches[1] as $match) {
                        $match = trim($match);
                        if (preg_match('/^([\'"])(.*)\1$/', $match, $quoted)) {
                            $match = $quoted[2];
                        } elseif (preg_match('/^([^,]+?)\s*,\s*(.+)$/', $match, $parts)) {
                            // @lang{源文, $args}：只收集源文
                            $match = trim($parts[1], " \t\n\r\0\x0B'\"");
                        }
                        $match = trim($match);
                        if (!empty($match) && $this->isValidTranslationString($match)) {
                            yield $match => ['file' => $relativePath, 'context' => 'Template', 'module' => $moduleName, 'area' => DictionaryAreaPolicy::evidenceFromPath($pathname)];
                        }
                    }
                }
                
                // 4. 匹配 __('...') 或 __("...") 格式 - 单行
                $context = ($ext === 'php') ? 'PHP' : 'Template';
                if (preg_match_all('/__\s*\(\s*(["\'])((?:[^\\\\\1\n\r]|\\\\.)*?)\1\s*([,\\)])/', $content, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[2] as $index => $matchData) {
                        $match = $matchData[0];
                        $quoteChar = $matches[1][$index][0];
                        
                        $escapedQuote = '\\' . $quoteChar;
                        if ((substr_count($match, $quoteChar) - substr_count($match, $escapedQuote)) > 0) {
                            continue;
                        }
                        
                        $match = str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $match);
                        $match = trim($match);
                        if (!empty($match) && $this->isValidTranslationString($match)) {
                            yield $match => ['file' => $relativePath, 'context' => $context, 'module' => $moduleName, 'area' => DictionaryAreaPolicy::evidenceFromPath($pathname)];
                        }
                    }
                }
                
                // 5. 匹配 __(...) 多行（限制长度和复杂度）
                if (preg_match_all('/__\s*\(\s*(["\'])((?:(?<!\\\\)(?:\\\\\\\\)*\\\\\1|(?!\1).)*?)\1\s*([,\\)])/s', $content, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[2] as $index => $matchData) {
                        $match = $matchData[0];
                        $quoteChar = $matches[1][$index][0];
                        
                        $escapedQuote = '\\' . $quoteChar;
                        if ((substr_count($match, $quoteChar) - substr_count($match, $escapedQuote)) > 0) {
                            continue;
                        }
                        
                        $match = str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $match);
                        $match = trim($match);
                        
                        if (strpos($match, "\n") !== false && preg_match('/\$[a-zA-Z_]|->|::|\[.*\$|\(.*\$/', $match)) {
                            continue;
                        }
                        
                        if (!empty($match) && strlen($match) <= 200 && $this->isValidTranslationString($match)) {
                            yield $match => ['file' => $relativePath, 'context' => $context, 'module' => $moduleName, 'area' => DictionaryAreaPolicy::evidenceFromPath($pathname)];
                        }
                    }
                }

                // 6. #[Acl(...)] / #[\Weline\Framework\Acl\Acl(...)] 属性字面量
                // Acl 构造时会对 source_name / document 调用 __()，但属性参数本身不是 __('...')，
                // 若不单独提取，setup:upgrade / i18n:collect 整表重写会丢掉这些 ACL 文案。
                if ($ext === 'php') {
                    yield from $this->yieldFromAclAttributes($content, $relativePath, $pathname, $moduleName);
                }

                // 7. WidgetI18n::label/html/prefetchLabels 字面量（R4，2026-12-04 汉服战役 P0-B）
                // 生产实证：checkout-delivery-context `WidgetI18n::label('国家/地区')` 是 checkout
                // 国家选择器 label 的唯一 frontend 使用点，采集缺失 → `国家/地区` 被 backend
                // 证据钉死 → 全 locale 店面 widget 裸出中文。全仓 179 个 frontend WidgetI18n
                // 键中 135 个靠其他证据幸存，7 个纯 backend 钉死，37 个从未注册。
                yield from $this->yieldFromWidgetI18n($content, $relativePath, $pathname, $moduleName);
                
                // Generator 自然释放：$content 在下次循环迭代时被覆盖
                // 显式 unset 确保大文件立即释放
                unset($content);
                $this->yieldFiberCheckpoint($processedFiles);
            }
        } catch (\Exception $e) {
            // 静默处理错误，避免中断收集过程
        }
    }

    /**
     * @return \Generator<string, array{file: string, context: string, module: string}>
     */
    private function yieldFromAclAttributes(string $content, string $relativePath, string $absolutePath, string $moduleName): \Generator
    {
        if (!str_contains($content, '#[Acl') && !str_contains($content, 'Framework\\Acl\\Acl')) {
            return;
        }

        if (!preg_match_all(
            '/#\[\s*(?:\\\\Weline\\\\Framework\\\\Acl\\\\Acl|Weline\\\\Framework\\\\Acl\\\\Acl|Acl)\s*\((.*?)\)\s*\]/s',
            $content,
            $aclMatches
        )) {
            return;
        }

        foreach ($aclMatches[1] as $argsBlob) {
            if (!preg_match_all('/(["\'])((?:\\\\.|(?!\1).)*?)\1/s', $argsBlob, $strMatches)) {
                continue;
            }
            foreach ($strMatches[2] as $raw) {
                $match = str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $raw);
                $match = trim($match);
                if ($match === '' || str_starts_with($match, 'mdi-')) {
                    continue;
                }
                // source_id / parent_source 含 ::，isValidTranslationString 会过滤；图标已跳过
                if (!$this->isValidTranslationString($match)) {
                    continue;
                }
                yield $match => [
                    'file' => $relativePath,
                    'context' => 'Acl',
                    'module' => $moduleName,
                    'area' => DictionaryAreaPolicy::evidenceFromPath($absolutePath),
                ];
            }
        }
    }

    private function hasTranslationMarkers(string $content): bool
    {
        return str_contains($content, '__')
            || str_contains($content, '@lang')
            || str_contains($content, '<lang')
            || str_contains($content, '#[Acl')
            || str_contains($content, 'Framework\\Acl\\Acl')
            || str_contains($content, 'WidgetI18n::');
    }

    /**
     * WidgetI18n::label/html/prefetchLabels 字面量提取（R4）。
     *
     * 覆盖形态：
     * - WidgetI18n::label('键') / ::label('键', '默认')   → 取第一参数字面量
     * - WidgetI18n::label('', '默认源文')                  → 第一参数为空字面量时取第二参数
     *   （与运行时 label() 的 configuredTitle !== '' ? configuredTitle : defaultSource 语义一致）
     * - WidgetI18n::html('键')                             → 取字面量
     * - WidgetI18n::prefetchLabels(['键1','键2'])          → 数组内全部字面量
     *
     * 不覆盖（静态不可判定，且有注释钉住边界）：
     * - label($expr, '默认') / label(trim(...), '默认') 等变量/表达式第一参数形态——
     *   运行时 configuredTitle 非空才用第一参数，静态无法判断表达式是否为空串，
     *   若把第二参数也收了会注册实际永不作为键查袋的伪词（宁缺毋滥）。
     * - html($var) / prefetchLabels($var)——数组构造在别处的，字面量会在其定义处被其他形态捕获或属配置键。
     *
     * @return \Generator<string, array{file: string, context: string, module: string, area: string}>
     */
    private function yieldFromWidgetI18n(string $content, string $relativePath, string $absolutePath, string $moduleName): \Generator
    {
        if (!str_contains($content, 'WidgetI18n::')) {
            return;
        }
        $area = DictionaryAreaPolicy::evidenceFromPath($absolutePath);
        $meta = static function () use ($relativePath, $moduleName, $area): array {
            return ['file' => $relativePath, 'context' => 'WidgetI18n', 'module' => $moduleName, 'area' => $area];
        };

        // label / html 第一参数为字面量的形态（空串首参时回落第二参数字面量）
        if (preg_match_all(
            '/WidgetI18n::(?:label|html)\s*\(\s*(["\'])((?:[^\\\\\1\n\r]|\\\\.)*?)\1(\s*,\s*(["\'])((?:[^\\\\\4\n\r]|\\\\.)*?)\4)?/s',
            $content,
            $matches,
            PREG_SET_ORDER
        )) {
            foreach ($matches as $m) {
                $first = str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $m[2]);
                $second = isset($m[5]) ? str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $m[5]) : '';
                $match = trim($first) !== '' ? trim($first) : trim($second);
                if ($match !== '' && $this->isValidTranslationString($match)) {
                    yield $match => $meta();
                }
            }
        }

        // prefetchLabels([...]) 数组字面量内的全部字符串
        if (preg_match_all(
            '/WidgetI18n::prefetchLabels\s*\(\s*\[(.*?)\]\s*\)/s',
            $content,
            $calls
        )) {
            foreach ($calls[1] as $arrayBlob) {
                if (!preg_match_all('/(["\'])((?:[^\\\\\1\n\r]|\\\\.)*?)\1/s', $arrayBlob, $strMatches)) {
                    continue;
                }
                foreach ($strMatches[2] as $raw) {
                    $match = trim(str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $raw));
                    if ($match !== '' && $this->isValidTranslationString($match)) {
                        yield $match => $meta();
                    }
                }
            }
        }
    }
    
    /**
     * 验证字符串是否为有效的翻译字符串
     * 过滤掉代码片段和不合理的内容
     * @param string $str
     * @return bool
     */
    public function isValidTranslationString(string $str): bool
    {
        // 空字符串或只包含空白字符
        if (empty(trim($str))) {
            return false;
        }
        
        // 过滤包含代码特征的内容
        foreach (self::CODE_PATTERNS as $pattern) {
            if (preg_match($pattern, $str)) {
                return false;
            }
        }
        
        // 过滤包含多个连续特殊字符的（可能是代码）
        if (preg_match('/[{};]{2,}/', $str)) {
            return false;
        }
        
        // 过滤包含未闭合括号的（可能是代码片段）
        $openParens = substr_count($str, '(');
        $closeParens = substr_count($str, ')');
        if ($openParens > 0 && $openParens !== $closeParens) {
            // 允许占位符 %{1} 等，但不允许不匹配的括号
            $placeholderParens = preg_match_all('/%\{[^}]+\}/', $str);
            $realOpenParens = $openParens - $placeholderParens;
            $realCloseParens = $closeParens - $placeholderParens;
            if ($realOpenParens !== $realCloseParens) {
                return false;
            }
        }
        
        // 过滤包含多个连续空格或制表符的（可能是代码缩进）
        if (preg_match('/[ \t]{4,}/', $str)) {
            return false;
        }
        
        // 过滤以引号开头或结尾但中间包含代码的
        if (preg_match('/^["\'].*[,\[\]\$].*["\']$/', $str)) {
            // 检查是否包含代码特征
            if (preg_match('/\$|->|::|\[.*\$|\(.*\$/', $str)) {
                return false;
            }
        }
        
        // 过滤包含换行符且长度过长的（可能是多行代码片段）
        if (strpos($str, "\n") !== false && strlen($str) > 100) {
            return false;
        }
        
        // 过滤包含数组参数标记的（如 ', [' 或 ',['）
        if (preg_match('/["\']\s*,\s*\[/', $str)) {
            return false;
        }
        
        // 过滤包含方法调用参数的（如 '...', [$var 或 '...', $var）
        if (preg_match('/["\']\s*,\s*\$/', $str)) {
            return false;
        }
        
        // 过滤包含未闭合引号的（可能是代码片段的一部分）
        $singleQuotes = substr_count($str, "'") - substr_count($str, "\\'");
        $doubleQuotes = substr_count($str, '"') - substr_count($str, '\\"');
        if (($singleQuotes % 2 !== 0 && strpos($str, "'") !== false) || 
            ($doubleQuotes % 2 !== 0 && strpos($str, '"') !== false)) {
            // 允许占位符中的引号，但检查是否有未闭合的引号
            if (preg_match('/["\'].*[^\\\]$/', $str) && !preg_match('/%\{[^}]*["\']/', $str)) {
                return false;
            }
        }
        
        return true;
    }
}
