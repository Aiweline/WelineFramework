<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Framework\Manager\ObjectManager;

/**
 * 模型上下文窗口感知（OPS modelctx.py 对齐版）
 *
 * 解析链（先命中先用）：
 *   1. 模型名显式标注（128k / 1m / 200K …）
 *   2. 家族启发表（claude/gemini/gpt/deepseek/qwen …）
 *   3. 默认值 DEFAULT_CTX_TOKENS
 *
 * 框架侧 AiModel.max_tokens 语义混杂（输出上限/上下文窗口因供应商而异），
 * 不作为上下文依据；供应商 /models 元数据未持久化 context_window，故不取。
 *
 * 估算口径：estTokens() 对中英文混排按 CJK≈1 token/字、其余≈4 字符/token，
 * 只用于阈值判断（偏保守方向），不追求精确。
 */
class ModelContextService
{
    /** 历史上下文最多占模型上下文的比例；剩余留作本轮输入+输出+工具结果的工作空间 */
    public const CTX_WORK_RESERVE = 0.5;
    /** 自动压缩触发阈值（会话估算 tokens 超过 ctx×该值就先摘要化） */
    public const AUTO_COMPACT_RATIO = 0.6;
    /** 无任何信息时的兜底上下文（多数现代模型 ≥128k；宁可少报不可误报过大） */
    public const DEFAULT_CTX_TOKENS = 128_000;
    /** 会话消息数低于该值不做自动压缩（与 OPS len(engine_msgs)>12 对齐） */
    public const AUTO_COMPACT_MIN_MESSAGES = 12;

    /** 名称显式标注：128k / 1m / 200K（数字直接跟 k/m，避免误吃 4.1 / 8b / m2.1） */
    private const SIZE_HINT_PATTERN = '/(\d+(?:\.\d+)?)([kKmM])(?![0-9a-zA-Z.])/';

    /** 家族启发（按顺序匹配，先具体后宽泛）。值为估计 tokens。 */
    private const FAMILY_CTX = [
        ['claude', 200_000],
        ['gemini', 1_000_000],
        ['gpt-4\\.1', 1_000_000],
        ['gpt-[56]|codex|o1|o3|o4', 256_000],
        ['gpt-4|chatgpt', 128_000],
        ['gpt|openai', 128_000],
        ['deepseek', 128_000],
        ['glm|chatglm', 128_000],
        ['qwen|qwq', 128_000],
        ['kimi', 256_000],
        ['minimax|abab', 200_000],
        ['llama', 128_000],
        ['mistral|mixtral|codestral|pixtral', 128_000],
        ['grok', 256_000],
        ['command', 128_000],
        ['phi', 32_000],
        ['nemotron', 128_000],
        ['step', 128_000],
        ['doubao', 256_000],
        ['hunyuan', 256_000],
        ['yi', 32_000],
        ['jamba', 256_000],
        ['solar', 32_000],
    ];

    /** CJK/全角区间（与 OPS _CJK_RE 同范围） */
    private const CJK_PATTERN = '/[\x{2E80}-\x{9FFF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}\x{3000}-\x{303F}]/u';

    /**
     * 模型名 → 上下文窗口 tokens（估计）。永远返回 int（兜底 DEFAULT_CTX_TOKENS）。
     */
    public function contextTokens(string $modelCode, string $modelName = ''): int
    {
        $haystack = mb_strtolower(trim($modelCode . ' ' . $modelName));
        if ($haystack === '') {
            return self::DEFAULT_CTX_TOKENS;
        }
        if (preg_match(self::SIZE_HINT_PATTERN, $haystack, $m) === 1) {
            $n = (float)$m[1];
            return (int)($n * ($m[2] === 'm' || $m[2] === 'M' ? 1_000_000 : 1_000));
        }
        foreach (self::FAMILY_CTX as [$pattern, $tokens]) {
            if (preg_match('/' . $pattern . '/i', $haystack) === 1) {
                return $tokens;
            }
        }
        return self::DEFAULT_CTX_TOKENS;
    }

    /** 文本 → 估算 tokens。CJK/全角≈1 token/字，其余≈4 字符/token。 */
    public function estTokens(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $cjk = preg_match_all(self::CJK_PATTERN, $text);
        $other = max(0, mb_strlen($text) - (int)$cjk);
        return (int)ceil((int)$cjk + $other / 4);
    }

    /**
     * OpenAI 格式消息列表 → 估算 tokens（content 为 string 或 multimodal parts 时只数文本段；
     * 图片等附件不计）。
     */
    public function estMessagesTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $m) {
            if (!is_array($m)) {
                continue;
            }
            $content = $m['content'] ?? '';
            if (is_array($content)) {
                foreach ($content as $part) {
                    if (is_array($part) && ($part['type'] ?? '') === 'text') {
                        $total += $this->estTokens((string)($part['text'] ?? ''));
                    }
                }
                continue;
            }
            $total += $this->estTokens((string)$content);
        }
        return $total;
    }

    /** 历史消息行（AgentChatMessage）→ 估算 tokens */
    public function estHistoryTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $m) {
            if (!is_object($m) || !method_exists($m, 'getData')) {
                continue;
            }
            $total += $this->estTokens((string)$m->getData(\Weline\Agent\Model\AgentChatMessage::schema_fields_CONTENT));
        }
        return $total;
    }

    /** tokens → 展示串：1048576→1.04858M，200000→200K，32768→32.768K（对齐 OPS f"{v:g}" 6 位有效数字） */
    public function fmtCtx(int $n): string
    {
        if ($n >= 1_000_000) {
            return sprintf('%.6G', $n / 1_000_000) . 'M';
        }
        if ($n >= 1_000) {
            return sprintf('%.6G', $n / 1_000) . 'K';
        }
        return (string)$n;
    }
}
