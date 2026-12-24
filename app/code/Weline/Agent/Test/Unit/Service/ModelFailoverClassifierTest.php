<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\ModelFailoverClassifier;
use Weline\Ai\Exception\AiBillingException;

final class ModelFailoverClassifierTest extends TestCase
{
    /* ---------- isQuotaError ---------- */

    public function testAiBillingExceptionIsQuota(): void
    {
        $this->assertTrue(ModelFailoverClassifier::isQuotaError(
            new AiBillingException('余额不足', AiBillingException::CODE_INSUFFICIENT_BALANCE)
        ));
        $this->assertTrue(ModelFailoverClassifier::isQuotaError(
            new AiBillingException('provider unavailable', AiBillingException::CODE_PROVIDER_UNAVAILABLE)
        ));
    }

    public function testQuotaHints(): void
    {
        foreach ([
            'Error 429: rate limit exceeded',
            'insufficient_quota for this key',
            'billing hard limit reached',
            'user quota exhausted',
            '账户余额不足，请充值',
            'API 额度不足',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isQuotaError(new \RuntimeException($msg)),
                "应判定为额度类: {$msg}"
            );
        }
    }

    public function testNonQuotaErrors(): void
    {
        foreach ([
            'Invalid API key provided',
            'model not found',
            'context length exceeded',
        ] as $msg) {
            $this->assertFalse(
                ModelFailoverClassifier::isQuotaError(new \RuntimeException($msg)),
                "不应判定为额度类: {$msg}"
            );
        }
    }

    /* ---------- isFailoverEligible ---------- */

    public function testConnErrorsEligible(): void
    {
        foreach ([
            'cURL error 28: Connection timed out',
            'HTTP 502 Bad Gateway',
            '连不上供应商',
            'Failed to connect to host',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
                "应判定可降级: {$msg}"
            );
        }
    }

    /**
     * BUG-211（2026-12-01 R97）：中文界面下 provider 超时错误本地化，
     * 英文 'timeout' 词表失配致 failover 级联从未生效——72h 失败聚类
     * 4/10 完工汇报 480s 超时直接判死实证。词表必须与真实产出对齐。
     */
    public function testChineseTimeoutErrorsEligible(): void
    {
        foreach ([
            'AI请求超时（已设置超时时间为 480 秒）。这可能是因为：1) 网络连接较慢；2) AI服务响应较慢；3) 请求内容较复杂。建议：1) 检查网络连接；2) 尝试增加超时时间设置；3) 简化请求内容；4) 稍后重试。',
            'AI请求超时。这可能是因为：1) 网络连接较慢',
            'API调用失败（已重试3次，URL: http://127.0.0.1:3425/v1/chat/completions）: AI请求超时（已设置超时时间为 480 秒）',
            '连接失败: curl 7',
            '无法连接本机服务',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
                "中文超时/连接错误应判定可降级: " . mb_substr($msg, 0, 40)
            );
        }
    }

    /**
     * 反向护栏：参数/模型错不 failover（中文错误泛化不得误吞）。
     */
    public function testChineseNonConnErrorsNotEligible(): void
    {
        foreach ([
            '模型不存在',
            '请求参数错误',
            '上下文长度超出限制',
        ] as $msg) {
            $this->assertFalse(
                ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
                "不应判定可降级: {$msg}"
            );
        }
    }

    public function testParamErrorsNotEligible(): void
    {
        foreach ([
            'Invalid request: max_tokens too large',
            'model xyz does not exist',
            'context length exceeded',   // 上下文超限不走降级重试
        ] as $msg) {
            $this->assertFalse(
                ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
                "不应判定可降级: {$msg}"
            );
        }
    }

    /* ---------- isCtxOverflow ---------- */

    public function testCtxOverflowHints(): void
    {
        foreach ([
            'This model\'s maximum context length is 8192 tokens',
            'context_length_exceeded',
            'prompt is too long: 150000 tokens',
            'reduce the length of the messages',
            '输入超出上下文长度限制',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isCtxOverflow(new \RuntimeException($msg)),
                "应判定上下文超限: {$msg}"
            );
        }
    }

    public function testNonCtxOverflow(): void
    {
        foreach ([
            '429 rate limit',
            '余额不足',
            'Invalid API key',
        ] as $msg) {
            $this->assertFalse(
                ModelFailoverClassifier::isCtxOverflow(new \RuntimeException($msg)),
                "不应判定上下文超限: {$msg}"
            );
        }
    }

    /**
     * BUG-234（2026-12-01 R124）：empty_budget 必须保有 failover 资格——
     * 本模型推理烧干 max_tokens 无救，但换模型（尤其链上非推理模型）正是出路。
     */
    public function testEmptyBudgetIsFailoverEligible(): void
    {
        $msg = 'empty_budget: provider returned HTTP success with empty content and zero tool calls'
            . ' (model: cline/nvidia/nemotron-3-ultra-550b-a55b:free, finish=length, reasoning_len=4102, max_tokens=4096)';
        $this->assertTrue(
            ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
            '预算烧干型必须保有 failover 资格（换模型是唯一出路）'
        );
    }

    /**
     * run#166（2026-12-08）：circuit_open 预检合成错误必须可级联——它靠
     * 消息中 'quota' 子串命中额度类判定进入级联换模型；若词表重构丢掉
     * 该隐性依赖，熔断期节点将直接判死（原词表无 circuit_open 字样）。
     */
    public function testCircuitOpenErrorIsFailoverEligible(): void
    {
        $msg = 'circuit_open quota: model grok/grok-4.7 is circuit-broken for 406s more (sticky failure memory, probe skipped)';
        $this->assertTrue(
            ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
            'circuit_open 必须可降级（熔断期链内换模型是唯一出路）'
        );
        $this->assertTrue(
            ModelFailoverClassifier::isQuotaError(new \RuntimeException($msg)),
            'circuit_open 应归额度类（quota 子串）'
        );
    }

    /* ---------- nextChainCandidate（链游标纯函数） ---------- */

    private const CHAIN9 = [
        'grok/grok-4.7',
        'cline/baidu/ernie-5.5-flash-preview:free',
        'cline/nvidia/nemotron-3.5-lightning:free',
        'cline/nvidia/nemotron-3-ultra-550b-a55b:free',
        'auto/free',
        'deepseek-v4.1-flash-sg',
        'qwen3.8-flash',
        'glm-5.3-flashx',
        'kimi-k3.1-pro-highspeed',
    ];

    public function testNextChainCandidateAdvancesFromCursor(): void
    {
        $this->assertSame(
            'cline/baidu/ernie-5.5-flash-preview:free',
            ModelFailoverClassifier::nextChainCandidate(self::CHAIN9, 'grok/grok-4.7', ['grok/grok-4.7'], []),
            '游标应从当前位置之后取下一位'
        );
    }

    public function testNextChainCandidateSkipsBrokenAndTried(): void
    {
        $this->assertSame(
            'cline/nvidia/nemotron-3-ultra-550b-a55b:free',
            ModelFailoverClassifier::nextChainCandidate(
                self::CHAIN9,
                'grok/grok-4.7',
                ['grok/grok-4.7', 'cline/baidu/ernie-5.5-flash-preview:free'],
                ['cline/nvidia/nemotron-3.5-lightning:free']
            ),
            '已试与熔断中的候选必须跳过'
        );
    }

    public function testNextChainCandidateReachesChainTail(): void
    {
        // run#166 场景：magpie 五连全灭时必须能摸到链尾 ai_work 兜底位
        $this->assertSame(
            'deepseek-v4.1-flash-sg',
            ModelFailoverClassifier::nextChainCandidate(
                self::CHAIN9,
                'grok/grok-4.7',
                ['grok/grok-4.7'],
                [
                    'cline/baidu/ernie-5.5-flash-preview:free',
                    'cline/nvidia/nemotron-3.5-lightning:free',
                    'cline/nvidia/nemotron-3-ultra-550b-a55b:free',
                    'auto/free',
                ]
            ),
            '链尾跨供应商兜底位必须可达'
        );
    }

    public function testNextChainCandidateFromHeadWhenCurrentNotInChain(): void
    {
        $this->assertSame(
            'grok/grok-4.7',
            ModelFailoverClassifier::nextChainCandidate(self::CHAIN9, 'some/db-only-model', ['some/db-only-model'], []),
            '当前不在链上时从链首取'
        );
        $this->assertSame(
            'cline/baidu/ernie-5.5-flash-preview:free',
            ModelFailoverClassifier::nextChainCandidate(self::CHAIN9, 'some/db-only-model', ['some/db-only-model', 'grok/grok-4.7'], []),
            '不在链上且链首已试时取下一位（防 DB 游标丢失原地打转）'
        );
    }

    public function testNextChainCandidateExhaustedReturnsNull(): void
    {
        $this->assertNull(
            ModelFailoverClassifier::nextChainCandidate(self::CHAIN9, 'kimi-k3.1-pro-highspeed', self::CHAIN9, []),
            '链上全已试必须返回 null 交棒 DB 兜底'
        );
        $this->assertNull(
            ModelFailoverClassifier::nextChainCandidate([], 'anything', [], []),
            '空链返回 null'
        );
    }

    /**
     * BUG-300（2026-12-02 R181）：上游会话续签/拒签族（sign-in）必须可降级——
     * 单上游粘性故障不传染链上其他上游。sess2714 实证：glm 烧穿 failover 到
     * grok 撞 sign-in 后 hop=1 即弃，链上四个健康位置从未被走过（6 例生产死亡）。
     * 注意 grok 变体无 401 字样，workbuddy 变体 "(401)" 括号紧贴不匹配 ' 401 '，
     * 必须靠 sign-in/signin 词命中。
     */
    public function testSignInErrorsEligible(): void
    {
        foreach ([
            'AI生成失败（供应商：magpie，模型：Grok 4.7 (grok/grok-4.7)）：API调用失败（已重试3次，URL: http://127.0.0.1:3425/v1/chat/completions）: API返回错误: Grok: Grok Build couldn\'t renew the sign-in (grok models ran and left the same to',
            'API返回错误: WorkBuddy: WorkBuddy refused this account\'s sign-in (401); it refused the refresh',
        ] as $msg) {
            $this->assertTrue(
                ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
                'sign-in 族应判定可降级: ' . mb_substr($msg, 0, 60)
            );
        }
    }

    /**
     * run#174-n5（2026-12-09）：路由组指向不存在的模型码——magpie 404
     * 「knows no model」。组配置错配/模型下架对单码粘性但对链上其他码零传染，
     * 判死等于把一个坏配置位升级成全节点死刑。防词表重构丢失该签名。
     */
    public function testUnknownModel404IsFailoverEligible(): void
    {
        $msg = 'AI生成失败（供应商：magpie，模型：GPT-OSS 120B (agy-cli/gpt-oss-120b)）：AI API 错误 (HTTP 404, not_found_error): magpie knows no model "agy-cli/gpt-oss-120b"';
        $this->assertTrue(
            ModelFailoverClassifier::isFailoverEligible(new \RuntimeException($msg)),
            'knows no model 404 必须可级联'
        );
    }

    /**
     * 2026-12-24 实测（run 256 n5）：pollinations 免费接口对超长提示词回
     * HTTP 413「Prompt too long for the free Classic API」——上下文超限语义，
     * 不应再向更小模型级联。
     */
    public function testHttp413PromptTooLongIsCtxOverflow(): void
    {
        $msg = 'AI生成失败（供应商：pollinations，模型：openai · openai-fast (openai-fast)）：AI API 错误 (HTTP 413, api_error): Prompt too long for the free Classic API: 16,000 characters max (about 4,000 tokens)';
        $this->assertTrue(
            ModelFailoverClassifier::isCtxOverflow(new \RuntimeException($msg)),
            'HTTP 413 prompt too long 应判定上下文超限'
        );
    }
}
