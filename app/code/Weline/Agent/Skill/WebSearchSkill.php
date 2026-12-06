<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use GuzzleHttp\Client;

/**
 * Web 搜索技能（BUG-339，2026-12-03 R212 立法）
 *
 * 病灶：技能面无搜索通道，研究型任务（市场调研/尺码标准/竞品资讯）被迫用
 * http.request 裸抓 html.duckduckgo.com / lite.duckduckgo.com / bing——
 * sess2700 汉服尺码调研三连 cURL 28 超时实证：裸抓搜索引擎的意图与工具
 * 错配，原始 HTML 噪音还烧上下文。
 *
 * 设计：
 * - DuckDuckGo html 端点（无需 API key），结构化解析 title/url/snippet
 * - 结果即导航清单：正文阅读应接 http.request format=text 精读单条，
 *   而非把十条结果全文拉进对话
 * - 查询级熔断：同会话同 query 归一化后重复查询第 2 次拒绝（换关键词
 *   才是搜索的正确节奏，原样重试是迭代纯烧）
 */
class WebSearchSkill implements SkillInterface
{
    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

    /** @var array<string,int> 会话级重复查询熔断账（session|query_hash => count） */
    private static array $queryLedger = [];

    public function getCode(): string
    {
        return 'web.search';
    }

    public function getName(): string
    {
        return (string)__('Web 搜索');
    }

    public function getDescription(): string
    {
        return (string)__('搜索互联网：返回结构化结果清单（标题/链接/摘要）。调研、查资料、找答案首选——比 http.request 裸抓搜索引擎可靠且省上下文');
    }

    public function getCategory(): string
    {
        return 'web';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'description' => (string)__('搜索关键词（自然语言或关键词组合；中英文均可。想换结果请换关键词，不要原样重试同一 query）'),
                ],
                'max_results' => [
                    'type' => 'integer',
                    'default' => 8,
                    'description' => (string)__('返回条数上限（1-15，默认 8）'),
                ],
            ],
            'required' => ['query'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return ['http.request'];
    }

    public function isDangerous(): bool
    {
        return false;
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $query = trim((string)($params['query'] ?? ''));
        if ($query === '') {
            return SkillResult::error('缺少 query（搜索关键词）');
        }
        $maxResults = max(1, min(15, (int)($params['max_results'] ?? 8)));

        // 同会话同 query 重复熔断：搜索结果对同一 query 是静态的，
        // 原样重试零增量信息纯烧迭代（与 BUG-220 命令指纹熔断同构）。
        $sessionId = 0;
        try {
            $sessionId = (int)$context->getSession()->getId();
        } catch (\Throwable) {
        }
        $fp = $sessionId . '|' . md5(mb_strtolower(preg_replace('/\s+/', ' ', $query) ?? $query));
        $dupCount = (int)(self::$queryLedger[$fp] ?? 0);
        if ($dupCount >= 1) {
            return SkillResult::error(
                '重复查询熔断：同一会话内该 query 已搜过（结果是静态的，原样重试零增量）。'
                . '出路：换关键词/换角度重构 query（如加限定词、换同义词、缩小范围），'
                . '或直接用 http.request format=text 精读已得结果中的链接。'
            );
        }
        self::$queryLedger[$fp] = $dupCount + 1;
        if (count(self::$queryLedger) > 1000) {
            self::$queryLedger = [$fp => 1];
        }

        try {
            $client = new Client([
                'timeout' => 15,
                'connect_timeout' => 8,
                'headers' => [
                    'User-Agent' => self::UA,
                    'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.8',
                ],
            ]);
            $response = $client->request('GET', 'https://html.duckduckgo.com/html/', [
                'query' => ['q' => $query],
            ]);
            $html = (string)$response->getBody();
        } catch (\Throwable $e) {
            return SkillResult::error(
                '搜索请求失败：' . mb_substr($e->getMessage(), 0, 200)
                . '。搜索引擎端点当前不可达——不要立即重试同一 query；可稍后重试，'
                . '或改用已知站点直连（http.request）获取信息。'
            );
        }

        $results = $this->parseResults($html, $maxResults);
        if ($results === []) {
            return SkillResult::error(
                '未找到结果（可能 query 过窄、搜索引擎限流返回了验证页，或确实无匹配）。'
                . '先放宽/改写 query 重试一次；仍无结果则说明该角度信息稀缺，换信息源。'
            );
        }

        return SkillResult::success([
            'query' => $query,
            'count' => count($results),
            'results' => $results,
            'note' => '结果清单是纯导航形态（标题+链接+摘要）。需要精读某条用 http.request 带 format=text 抓该 url——'
                . 'text 模式自动剥离 HTML 标签/script/style 只回正文，比 raw 省 80%+ 上下文。'
                . '不要对同一 query 原样重搜（结果静态），想换结果请重构关键词。',
        ], '搜索完成：' . count($results) . ' 条结果');
    }

    /**
     * 解析 DuckDuckGo html 端点结果页。
     * 链接是 /l/?uddg=<urlencoded> 跳转壳——解码出真实目标 URL。
     *
     * @return list<array{title:string,url:string,snippet:string}>
     */
    private function parseResults(string $html, int $maxResults): array
    {
        if ($html === '') {
            return [];
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML($html);
        libxml_use_internal_errors($prev);
        $xp = new \DOMXPath($doc);

        $links = $xp->query('//a[contains(@class,"result__a")]');
        $snippets = $xp->query('//*[contains(@class,"result__snippet")]');
        if (!$links || $links->length === 0) {
            return [];
        }

        $out = [];
        for ($i = 0; $i < $links->length && count($out) < $maxResults; $i++) {
            $a = $links->item($i);
            if (!$a instanceof \DOMElement) {
                continue;
            }
            $title = trim((string)$a->textContent);
            $href = html_entity_decode($a->getAttribute('href'), ENT_QUOTES, 'UTF-8');
            $url = $this->unwrapDuckDuckGoRedirect($href);
            if ($title === '' || $url === '') {
                continue;
            }
            $snippet = '';
            if ($snippets && $snippets->length > $i) {
                $snippet = trim(preg_replace('/\s+/', ' ', (string)$snippets->item($i)->textContent) ?? '');
            }
            $out[] = [
                'title' => mb_substr($title, 0, 160),
                'url' => $url,
                'snippet' => mb_substr($snippet, 0, 300),
            ];
        }
        return $out;
    }

    /** duckduckgo.com/l/?uddg=... 跳转壳解码为真实 URL；非跳转壳原样返回 */
    private function unwrapDuckDuckGoRedirect(string $href): string
    {
        if ($href === '') {
            return '';
        }
        if (str_starts_with($href, '//')) {
            $href = 'https:' . $href;
        }
        if (!str_contains($href, 'duckduckgo.com/l/')) {
            return $href;
        }
        $query = (string)parse_url($href, PHP_URL_QUERY);
        parse_str($query, $qs);
        $uddg = (string)($qs['uddg'] ?? '');
        return $uddg !== '' ? $uddg : $href;
    }
}
