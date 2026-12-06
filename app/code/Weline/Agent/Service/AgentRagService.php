<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Framework\Manager\ObjectManager;

/**
 * Agent 命名空间 RAG 门面（P2 框架收口：一行接入）
 *
 * 用法：
 *   rag()->use('my_agent')->indexContent('退货流程', '...');   // 写入
 *   rag()->use('my_agent')->indexFile('/path/doc.md');          // 写入文件
 *   rag()->use('my_agent')->search('怎么退货');                  // 混合检索
 *   rag()->use('my_agent')->buildContext('怎么退货');            // 拼注入文本
 *
 * 实现：复用 ProjectKnowledgeService 混合检索（稠密 embedding+稀疏 BM25），
 * chunk 以 project_id=0 + ref='agent:<code>' 命名空间隔离；
 * 检索经 refPrefix 过滤只命中本 agent 的知识，互不串味。
 */
class AgentRagService
{
    public const REF_PREFIX = 'agent:';

    private function __construct(
        private string $code,
        private ProjectKnowledgeService $knowledge
    ) {
    }

    /** 一行入口：rag()->use('code') */
    public static function use(string $code): self
    {
        $code = trim($code);
        if ($code === '' || !preg_match('/^[a-z0-9_\\-]+$/i', $code)) {
            throw new \InvalidArgumentException('rag code 非法: ' . $code);
        }
        return new self($code, ObjectManager::getInstance(ProjectKnowledgeService::class));
    }

    public function ref(): string
    {
        return self::REF_PREFIX . $this->code;
    }

    /** 索引一段知识；sopKey 非空时同 key 幂等更新 */
    public function indexContent(string $title, string $content, string $kind = 'note', string $sopKey = ''): int
    {
        return $this->knowledge->index(0, $kind, $title, $content, $this->ref(), $sopKey);
    }

    /** 索引文件（md/txt 等文本）；以路径 hash 为 sopKey 幂等 */
    public function indexFile(string $path, string $kind = 'note'): int
    {
        if (!is_file($path)) {
            return 0;
        }
        $content = (string)file_get_contents($path);
        $title = pathinfo($path, PATHINFO_FILENAME);
        return $this->indexContent($title, $content, $kind, 'file:' . md5($path));
    }

    /** 混合检索本 agent 命名空间 */
    public function search(string $query, int $limit = 5): array
    {
        return $this->knowledge->search(0, $query, $limit, [], $this->ref());
    }

    /** 检索并拼注入文本；无命中返回空串 */
    public function buildContext(string $query, int $limit = 5): string
    {
        return $this->knowledge->buildContext(0, $query, $limit, [], $this->ref(), '以下是本智能体的专有知识文档节选：');
    }

    /**
     * 双路检索合并（用户意图主导）：raw query 与 persona 增强 query 各跑一遍混合检索，
     * raw 命中排前（用户意图优先），增强路补漏召回（领域规范类文档与用户口语 zero-overlap 时
     * 靠人设词面进候选），按 chunk_id 去重截 limit。解决单路增强 query 人设噪声稀释用户信号、
     * 事实类知识被流程/规范文档压排名的问题。
     */
    public function buildContextMerged(string $userQuery, string $personaHint = '', int $limit = 4): string
    {
        $userQuery = trim($userQuery);
        if ($userQuery === '') {
            return '';
        }
        $rawHits = $this->search($userQuery, $limit);
        $enrichedHits = $personaHint !== ''
            ? $this->search($userQuery . "\n" . $personaHint, $limit)
            : [];
        $seen = [];
        $merged = [];
        foreach (array_merge($rawHits, $enrichedHits) as $hit) {
            $id = (int)($hit['chunk_id'] ?? 0);
            if ($id > 0 && isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $merged[] = $hit;
            if (count($merged) >= $limit) {
                break;
            }
        }
        if ($merged === []) {
            return '';
        }
        $lines = ['以下是本智能体的专有知识文档节选：'];
        foreach ($merged as $i => $hit) {
            $tag = strtoupper((string)($hit['kind'] ?? 'note'));
            $lines[] = ($i + 1) . ". [{$tag}] " . (string)($hit['title'] ?? '');
            $lines[] = '   ' . mb_substr(trim((string)($hit['content'] ?? '')), 0, 800);
        }
        return implode("\n", $lines);
    }
}

