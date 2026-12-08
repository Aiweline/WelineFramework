<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * 流程模板变量解析器：提取/解析/校验 {var} 占位符
 */
class FlowTemplateVariableResolver
{
    /** 提取文本中的 {var} 占位符（只匹配合法变量名） */
    public function extractVariables(string $text): array
    {
        if ($text === '') {
            return [];
        }
        preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_.-]*)\}/', $text, $matches);
        return array_values(array_unique($matches[1] ?? []));
    }

    /**
     * 解析变量：用 context 中的值替换 {var} 占位符
     *
     * @param array<string,mixed> $vars 模板定义的变量（值可以是 {other_var} 引用）
     * @param array<string,mixed> $context 上下文值（project/domain/用户输入等）
     * @return array{resolved:bool,values:array<string,mixed>,missing:string[]}
     */
    public function resolve(array $vars, array $context): array
    {
        $resolved = [];
        $missing = [];
        $resolving = []; // 防循环引用

        foreach ($vars as $key => $value) {
            $this->resolveVar($key, $value, $context, $vars, $resolved, $missing, $resolving);
        }

        return [
            'resolved' => count($missing) === 0,
            'values' => $resolved,
            'missing' => array_values(array_unique($missing)),
        ];
    }

    /** 递归解析单个变量 */
    private function resolveVar(string $key, mixed $value, array $context, array $vars, array &$resolved, array &$missing, array &$resolving): void
    {
        if (isset($resolved[$key])) {
            return;
        }
        if (isset($resolving[$key])) {
            $missing[] = $key; // 循环引用
            return;
        }
        $resolving[$key] = true;

        if (is_string($value)) {
            // 如果整个值是 {var} 引用，直接取 context
            if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_.-]*)\}$/', $value, $m)) {
                $refKey = $m[1];
                if (isset($context[$refKey])) {
                    $resolved[$key] = $context[$refKey];
                } elseif (isset($vars[$refKey])) {
                    // 引用另一个模板变量，递归解析
                    $this->resolveVar($refKey, $vars[$refKey], $context, $vars, $resolved, $missing, $resolving);
                    if (isset($resolved[$refKey])) {
                        $resolved[$key] = $resolved[$refKey];
                    } else {
                        $missing[] = $key;
                    }
                } else {
                    $missing[] = $key;
                }
            } else {
                // 混合文本，替换所有 {var}
                $resolved[$key] = preg_replace_callback(
                    '/\{([a-zA-Z_][a-zA-Z0-9_.-]*)\}/',
                    function ($m) use ($context, &$missing) {
                        $varName = $m[1];
                        if (isset($context[$varName])) {
                            return (string) $context[$varName];
                        }
                        $missing[] = $varName;
                        return $m[0]; // 保留原样
                    },
                    $value
                );
            }
        } else {
            // 非字符串值直接使用
            $resolved[$key] = $value;
        }

        unset($resolving[$key]);
    }

    /**
     * 扫描 graph_json 中所有未解析的 {var} 占位符
     *
     * @param array<string,mixed> $graph
     * @return string[] 未解析的变量名列表
     */
    public function scanGraphForUnresolvedVars(array $graph, array $resolvedVars): array
    {
        $unresolved = [];
        $nodes = $graph['nodes'] ?? [];

        foreach ($nodes as $node) {
            $fields = ['prompt_override', 'output_contract', 'description', 'label'];
            foreach ($fields as $field) {
                $text = $node[$field] ?? '';
                if (!is_string($text) || $text === '') {
                    continue;
                }
                $vars = $this->extractVariables($text);
                foreach ($vars as $var) {
                    if (!isset($resolvedVars[$var])) {
                        $unresolved[] = $var;
                    }
                }
            }
        }

        return array_values(array_unique($unresolved));
    }
}
