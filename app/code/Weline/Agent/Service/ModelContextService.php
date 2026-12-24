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
    /**
     * 自动压缩绝对天花（est tokens）——触发线 = min(ctx×RATIO, 本值）。
     *
     * BUG-131（2026-11-30 立法）：纯比例线对实例会话是永不触发的废纸——
     * group/never-stuck 等组模型无家族命中拿 DEFAULT 128k×0.6=76.8k 线，
     * 实例会话 2192 实测 28 次调用 47k-100k prompt tokens 零压缩零事件
     * （est 口径 28k 永远贴线下方漫游）。单回合成本随会话年龄二次增长
     * 与任务轻重完全脱钩（76k 换「收到」两字），是经济学缺陷不是上下文
     * 窗口防御。压缩语义本身就是「摘要换体积」，成本视角的绝对天花与
     * 窗口视角的比例线取更紧者：24k 之上继续携带原文历史没有经济理由
     * （摘要完整保留决策/事实/未完成事项，KEEP_RECENT 12 条原文保工作面）。
     */
    public const AUTO_COMPACT_TOKEN_CEILING = 24_000;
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

    /** @var array<string,int>|null 进程内缓存：model_id => context tokens（来自 magpie /v1/models 实时目录） */
    private static ?array $liveCatalogCtx = null;
    private static int $liveCatalogFetchedAt = 0;
    private const LIVE_CATALOG_TTL = 60;

    /**
     * 模型名 → 上下文窗口 tokens。
     * 优先实时目录（magpie /v1/models，60s 进程缓存，模型列表变化可自动跟随），
     * 再回退名称/家族启发式；永远返回 int（兜底 DEFAULT_CTX_TOKENS）。
     */
    public function contextTokens(string $modelCode, string $modelName = ''): int
    {
        $code = trim($modelCode);
        $live = $this->liveContextTokens($code);
        if ($live > 0) {
            return $live;
        }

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

    /**
     * 实时从 magpie /v1/models 取模型上下文窗口（进程内缓存 60s）。
     * 返回 0 表示未知（调用方回退到启发式）。
     */
    public function liveContextTokens(string $modelCode): int
    {
        $code = trim($modelCode);
        if ($code === '') {
            return 0;
        }
        $catalog = $this->getLiveCatalogCtx();
        if (isset($catalog[$code])) {
            return (int)$catalog[$code];
        }
        return 0;
    }

    /** @return array<string,int> */
    private function getLiveCatalogCtx(): array
    {
        $now = time();
        if (self::$liveCatalogCtx !== null && ($now - self::$liveCatalogFetchedAt) < self::LIVE_CATALOG_TTL) {
            return self::$liveCatalogCtx;
        }
        $map = [];
        try {
            $base = (string)(getenv('MAGPIE_BASE_URL') ?: (getenv('AGENT_MAGPIE_BASE_URL') ?: 'http://127.0.0.1:3425'));
            $base = rtrim($base, '/');
            if ($base !== '') {
                $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true], 'https' => ['timeout' => 2, 'ignore_errors' => true]]);
                $raw = @file_get_contents($base . '/v1/models', false, $ctx);
                if (is_string($raw) && $raw !== '') {
                    $data = json_decode($raw, true);
                    $items = is_array($data['data'] ?? null) ? $data['data'] : (is_array($data) ? $data : []);
                    foreach ($items as $m) {
                        if (!is_array($m)) {
                            continue;
                        }
                        $id = trim((string)($m['id'] ?? $m['model'] ?? ''));
                        if ($id === '') {
                            continue;
                        }
                        $ctxLen = (int)($m['context_length'] ?? $m['context_window'] ?? $m['max_input_tokens'] ?? 0);
                        if ($ctxLen > 0) {
                            $map[$id] = $ctxLen;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // 实时目录不可用时保持空表，回退启发式
        }
        self::$liveCatalogCtx = $map;
        self::$liveCatalogFetchedAt = $now;
        return self::$liveCatalogCtx;
    }

    /**
     * 是否「自动路由」模型（上下文跟随实际被路由到的模型，无法在目录里给出单一数值）。
     */
    public function isAutoContext(string $modelCode, string $modelName = ''): bool
    {
        $code = mb_strtolower(trim($modelCode));
        $name = mb_strtolower(trim($modelName));
        return str_starts_with($code, 'auto/')
            || str_starts_with($code, 'group/')
            || str_contains($code, 'router')
            || str_contains($name, 'router') || str_contains($name, 'routing')
            || str_contains($name, '自动');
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
     *
     * BUG-104（2026-11-30）：assistant 消息的 tool_calls arguments 必须计入——
     * filesystem.write 整文/大脚本动辄数万字符全在 arguments 里（上游按全长计费），
     * 漏算导致压缩触发系统性迟到：生产实证 node_run 上下文 usage 口径涨到 118K
     * 才靠节点重试「意外」重置，0.6×128K=76.8K 压缩线从未真正生效。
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
            } else {
                $total += $this->estTokens((string)$content);
            }
            $toolCalls = $m['tool_calls'] ?? null;
            if (is_array($toolCalls)) {
                foreach ($toolCalls as $tc) {
                    if (!is_array($tc)) {
                        continue;
                    }
                    $args = $tc['arguments'] ?? ($tc['function']['arguments'] ?? '');
                    if (is_string($args) && $args !== '') {
                        $total += $this->estTokens($args);
                    } elseif (is_array($args)) {
                        $total += $this->estTokens((string)json_encode($args, JSON_UNESCAPED_UNICODE));
                    }
                }
            }
        }
        return $total;
    }

    /**
     * 历史消息行（AgentChatMessage）→ 估算 tokens
     *
     * BUG-108（2026-11-30）：assistant 行的 tool_calls 列（arguments 序列化文本）
     * 必须计入——DB 行 2781/3390 的 tool_calls 行 content 为空、质量全在
     * tool_calls 列（生产画像 args 列总量 2.9M 字符），只数 content 系统性低估
     * 10-20%，压缩触发（estHistoryTokens 驱动的 maybeAutoCompact 判定）与前端
     * est_tokens 展示（Chat.php:1145）双双失真。BUG-104 修了内存口径
     * （estMessagesTokens），本行是 DB 行口径的同族残余。
     */
    public function estHistoryTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $m) {
            if (!is_object($m) || !method_exists($m, 'getData')) {
                continue;
            }
            $total += $this->estTokens((string)$m->getData(\Weline\Agent\Model\AgentChatMessage::schema_fields_CONTENT));
            $total += $this->estTokens((string)$m->getData(\Weline\Agent\Model\AgentChatMessage::schema_fields_TOOL_CALLS));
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
