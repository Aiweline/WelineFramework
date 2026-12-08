<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * OPC 流程模板 YAML 解析器（零依赖，纯 PHP）。
 *
 * 框架无 symfony/yaml 也无 yaml 扩展，故实现模板用到的 YAML 子集：
 *   - 缩进嵌套映射 (key: value) 与序列 (- item / - key: val / - {inline})
 *   - 行内流式映射 {a: 1, b: [x, y]} 与序列 [a, b, "c, d"]
 *   - 单/双引号标量（含冒号、逗号、# 等）
 *   - 行尾注释 # ...（引号外、且前面是空白）
 *   - 纯量类型推断：true/false/null/整数/浮点/字符串
 *
 * 不支持（模板不使用，且解析时直接报错而非静默错值）：
 *   - 块标量 (| / >)、锚点别名 (& / *)、多文档 (---)、复杂 key。
 *
 * 设计原则：宁可抛异常，也不返回错误结构——模板导入出错要能被单测/升级日志发现。
 */
final class OpcFlowTemplateYamlParser
{
    /** @var string[] */
    private array $lines = [];
    private int $pos = 0;
    private int $count = 0;

    /**
     * @return array<string,mixed>
     * @throws \RuntimeException 解析失败
     */
    public function parse(string $yaml): array
    {
        $this->lines = $this->prepareLines($yaml);
        $this->pos = 0;
        $this->count = count($this->lines);

        // 跳过文档起始 ---
        while ($this->pos < $this->count && $this->lines[$this->pos] === '---') {
            $this->pos++;
        }

        if ($this->pos >= $this->count) {
            return [];
        }

        $result = $this->parseBlock($this->indentOf($this->lines[$this->pos]));
        if (!is_array($result)) {
            throw new \RuntimeException('YAML 顶层不是映射');
        }
        return $result;
    }

    /**
     * 预处理：按行去空/注释，保留原始缩进；记录有效行。
     * 空行与纯注释行直接剔除（不影响结构），避免干扰游标。
     *
     * @return string[]
     */
    private function prepareLines(string $yaml): array
    {
        $raw = preg_split('/\r\n|\r|\n/', $yaml) ?: [];
        $out = [];
        foreach ($raw as $line) {
            $line = rtrim($line);
            $trimmed = ltrim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (str_starts_with($trimmed, '---')) {
                $out[] = '---';
                continue;
            }
            $out[] = $line;
        }
        return $out;
    }

    private function indentOf(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, ' '));
    }

    private function isSeqItem(string $line): bool
    {
        $t = ltrim($line, ' ');
        return $t === '-' || str_starts_with($t, '- ');
    }

    /**
     * 解析一个块：根据当前行是序列项还是 `key:` 映射分派。
     *
     * @return array<int|string,mixed>
     */
    private function parseBlock(int $indent): array
    {
        if ($this->pos >= $this->count) {
            return [];
        }
        $line = $this->lines[$this->pos];
        if ($this->isSeqItem($line)) {
            return $this->parseSeq($indent);
        }
        return $this->parseMap($indent);
    }

    /** @return array<int,mixed> */
    private function parseSeq(int $indent): array
    {
        $items = [];
        while ($this->pos < $this->count) {
            $line = $this->lines[$this->pos];
            if ($line === '---') {
                break;
            }
            $curIndent = $this->indentOf($line);
            if ($curIndent < $indent) {
                break;
            }
            if ($curIndent > $indent) {
                throw new \RuntimeException('序列缩进异常 @行' . ($this->pos + 1) . ': ' . $line);
            }
            if (!$this->isSeqItem($line)) {
                break;
            }

            $rest = ltrim(substr(ltrim($line, ' '), 1), ' '); // 去掉 "- " 前缀
            $restTrim = rtrim($rest);

            if ($restTrim === '') {
                // "- " 后换行 → 子块
                $this->pos++;
                $child = $this->parseBlock($this->indentOf($this->lines[$this->pos] ?? str_repeat(' ', $indent + 2)));
                $items[] = $child;
                continue;
            }

            // 行内流式集合：- {..} / - [..]
            if (($restTrim[0] ?? '') === '{' || ($restTrim[0] ?? '') === '[') {
                $items[] = $this->parseInline($restTrim);
                $this->pos++;
                continue;
            }

            // "- key: val" → 以该行剩余部分作为映射起始，缩进按 rest 处绝对列
            if ($this->looksLikeMapEntry($restTrim)) {
                $subIndent = strlen($line) - strlen($rest); // rest 在原始行中的绝对列
                // 用合成行重解析该映射块：把当前行替换成 rest 内容（同缩进）
                $this->lines[$this->pos] = str_repeat(' ', $subIndent) . $rest;
                $items[] = $this->parseMap($subIndent);
                continue;
            }

            // 普通标量项
            $items[] = $this->parseScalar($restTrim);
            $this->pos++;
        }
        return $items;
    }

    /** @return array<string,mixed> */
    private function parseMap(int $indent): array
    {
        $map = [];
        while ($this->pos < $this->count) {
            $line = $this->lines[$this->pos];
            if ($line === '---') {
                break;
            }
            $curIndent = $this->indentOf($line);
            if ($curIndent < $indent) {
                break;
            }
            if ($curIndent > $indent) {
                throw new \RuntimeException('映射缩进异常 @行' . ($this->pos + 1) . ': ' . $line);
            }
            if ($this->isSeqItem($line)) {
                break; // 序列由上级处理
            }

            [$key, $valueText] = $this->splitKeyValue($line);
            $this->pos++;

            if ($valueText === '') {
                // 看下一行：更深缩进 → 子块；否则空值
                if ($this->pos < $this->count && $this->lines[$this->pos] !== '---') {
                    $nextIndent = $this->indentOf($this->lines[$this->pos]);
                    if ($nextIndent > $indent) {
                        $map[$key] = $this->parseBlock($nextIndent);
                        continue;
                    }
                    if ($nextIndent === $indent && $this->isSeqItem($this->lines[$this->pos])) {
                        // 同级序列属于本 key（YAML 允许 key: 后接同级缩进的 - ）
                        $map[$key] = $this->parseSeq($nextIndent);
                        continue;
                    }
                }
                $map[$key] = null;
                continue;
            }

            // 行内流式集合
            if (($valueText[0] ?? '') === '{' || ($valueText[0] ?? '') === '[') {
                $map[$key] = $this->parseInline($valueText);
                continue;
            }

            $map[$key] = $this->parseScalar($valueText);
        }
        return $map;
    }

    private function looksLikeMapEntry(string $text): bool
    {
        // 引号外的第一个 ":" 且其后为空白/结尾 → 是映射 key
        $inQuote = null;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($inQuote !== null) {
                if ($c === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $inQuote = $c;
                continue;
            }
            if ($c === ':') {
                $next = $text[$i + 1] ?? '';
                return $next === '' || $next === ' ';
            }
        }
        return false;
    }

    /** @return array{0:string,1:string} [key, valueText(已去行尾注释)] */
    private function splitKeyValue(string $line): array
    {
        $content = ltrim($line, ' ');
        $inQuote = null;
        $len = strlen($content);
        for ($i = 0; $i < $len; $i++) {
            $c = $content[$i];
            if ($inQuote !== null) {
                if ($c === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $inQuote = $c;
                continue;
            }
            if ($c === ':') {
                $next = $content[$i + 1] ?? '';
                if ($next === ' ' || $next === '') {
                    $key = trim(substr($content, 0, $i));
                    $value = trim(substr($content, $i + 1));
                    return [$key, $this->stripInlineComment($value)];
                }
                // 形如 a:b 的裸标量里冒号（如 URL）——继续找
            }
        }
        throw new \RuntimeException('无法解析映射行: ' . $line);
    }

    /** 去掉引号外的行尾注释 " #..." */
    private function stripInlineComment(string $value): string
    {
        $inQuote = null;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($inQuote !== null) {
                if ($c === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $inQuote = $c;
                continue;
            }
            if ($c === '#' && ($i === 0 || $value[$i - 1] === ' ' || $value[$i - 1] === "\t")) {
                return rtrim(substr($value, 0, $i));
            }
        }
        return rtrim($value);
    }

    /**
     * 解析行内值：{..} 映射、[..] 序列、或标量。
     * @return mixed
     */
    private function parseInline(string $text)
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if ($text[0] === '{') {
            $inner = $this->unwrap($text, '{', '}');
            return $this->parseInlineMap($inner);
        }
        if ($text[0] === '[') {
            $inner = $this->unwrap($text, '[', ']');
            return $this->parseInlineSeq($inner);
        }
        return $this->parseScalar($text);
    }

    private function unwrap(string $text, string $open, string $close): string
    {
        $t = trim($text);
        if ($t === '' || $t[0] !== $open) {
            throw new \RuntimeException("期望 {$open} 开头: {$text}");
        }
        // 找到匹配的闭括号（计嵌套，忽略引号内）
        $depth = 0;
        $inQuote = null;
        $len = strlen($t);
        for ($i = 0; $i < $len; $i++) {
            $c = $t[$i];
            if ($inQuote !== null) {
                if ($c === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $inQuote = $c;
                continue;
            }
            if ($c === $open) {
                $depth++;
            } elseif ($c === $close) {
                $depth--;
                if ($depth === 0) {
                    return substr($t, 1, $i - 1);
                }
            }
        }
        // 容错：末尾没有闭括号（极少见）
        return substr($t, 1);
    }

    /** @return array<string,mixed> */
    private function parseInlineMap(string $inner): array
    {
        $map = [];
        foreach ($this->splitTopLevel($inner, ',') as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            [$key, $val] = $this->splitInlinePair($pair);
            $map[$key] = ($val === '') ? null : $this->parseInline($val);
        }
        return $map;
    }

    /** @return array<int,mixed> */
    private function parseInlineSeq(string $inner): array
    {
        $items = [];
        foreach ($this->splitTopLevel($inner, ',') as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $items[] = $this->parseInline($item);
        }
        return $items;
    }

    /** @return array{0:string,1:string} */
    private function splitInlinePair(string $pair): array
    {
        $inQuote = null;
        $len = strlen($pair);
        for ($i = 0; $i < $len; $i++) {
            $c = $pair[$i];
            if ($inQuote !== null) {
                if ($c === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $inQuote = $c;
                continue;
            }
            if ($c === ':') {
                return [trim(substr($pair, 0, $i)), trim(substr($pair, $i + 1))];
            }
        }
        return [trim($pair), ''];
    }

    /**
     * 按顶层分隔符切分（忽略引号内、嵌套 {} [] 内的分隔符）。
     * @return string[]
     */
    private function splitTopLevel(string $text, string $sep): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $inQuote = null;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($inQuote !== null) {
                $buf .= $c;
                if ($c === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $inQuote = $c;
                $buf .= $c;
                continue;
            }
            if ($c === '{' || $c === '[') {
                $depth++;
                $buf .= $c;
                continue;
            }
            if ($c === '}' || $c === ']') {
                $depth--;
                $buf .= $c;
                continue;
            }
            if ($c === $sep && $depth === 0) {
                $parts[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $parts[] = $buf;
        return $parts;
    }

    /** @return mixed 标量类型推断 */
    private function parseScalar(string $text)
    {
        $t = trim($text);
        if ($t === '') {
            return '';
        }
        // 引号标量：去引号，原样返回（不再推断类型）
        if (strlen($t) >= 2 && (($t[0] === '"' && $t[strlen($t) - 1] === '"') || ($t[0] === "'" && $t[strlen($t) - 1] === "'"))) {
            $q = $t[0];
            $inner = substr($t, 1, -1);
            if ($q === '"') {
                return stripcslashes($inner);
            }
            return str_replace("''", "'", $inner);
        }
        $lower = strtolower($t);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if ($lower === 'null' || $t === '~') {
            return null;
        }
        if (preg_match('/^-?\d+$/', $t)) {
            return (int) $t;
        }
        if (preg_match('/^-?\d+\.\d+$/', $t)) {
            return (float) $t;
        }
        return $t;
    }
}
