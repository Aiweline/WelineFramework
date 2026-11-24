<?php

declare(strict_types=1);

namespace Weline\UrlManager\Api\Rewrite;

use Weline\UrlManager\Model\UrlRewrite;

final class UrlRewriteDirectory implements UrlRewriteDirectoryInterface
{
    public function __construct(
        private readonly UrlRewrite $urlRewrite,
    ) {
    }

    public function listNonEmptyRewrites(): array
    {
        // w_url_rewrite 已超 3.5 万行，单发 fetchArray 会触发 QueryAst 的
        // 10000 行无分页护栏（seo_url_rewrite_submit_sync 每 5 分钟刷屏报错）。
        // 按主键稳定序分块拉取，直到短页为止。
        $records = [];
        $pageSize = 5000;
        for ($page = 1; ; $page++) {
            $rows = $this->urlRewrite->reset()
                ->where(UrlRewrite::schema_fields_REWRITE, '', '!=')
                ->order(UrlRewrite::schema_fields_ID, 'ASC')
                ->pagination($page, $pageSize, [], 10000)
                ->select()
                ->fetchArray();

            foreach ($rows as $row) {
                if (!\is_array($row)) {
                    continue;
                }

                $websiteIdSpecified = \array_key_exists(UrlRewrite::schema_fields_WEBSITE_ID, $row)
                    && $row[UrlRewrite::schema_fields_WEBSITE_ID] !== null;
                $rawWebsiteId = $websiteIdSpecified
                    ? $row[UrlRewrite::schema_fields_WEBSITE_ID]
                    : null;
                $websiteId = $websiteIdSpecified && \is_numeric($rawWebsiteId)
                    ? (int)$rawWebsiteId
                    : null;

                $records[] = new UrlRewriteRecord(
                    id: (int)($row[UrlRewrite::schema_fields_ID] ?? 0),
                    websiteId: $websiteId,
                    websiteIdSpecified: $websiteIdSpecified,
                    path: (string)($row[UrlRewrite::schema_fields_PATH] ?? ''),
                    rewrite: (string)($row[UrlRewrite::schema_fields_REWRITE] ?? ''),
                );
            }

            if (\count($rows) < $pageSize) {
                break;
            }
        }

        return $records;
    }

    public function findByPath(string $path, int $websiteId): ?UrlRewriteRecord
    {
        $path = ltrim(trim($path), '/');
        if ($path === '') {
            return null;
        }
        $row = $this->urlRewrite->findLatestByWebsiteAndPath($websiteId, $path);
        if ($row === null) {
            return null;
        }
        return new UrlRewriteRecord(
            id: (int)($row[UrlRewrite::schema_fields_ID] ?? 0),
            websiteId: (int)($row[UrlRewrite::schema_fields_WEBSITE_ID] ?? 0),
            websiteIdSpecified: true,
            path: (string)($row[UrlRewrite::schema_fields_PATH] ?? ''),
            rewrite: (string)($row[UrlRewrite::schema_fields_REWRITE] ?? ''),
        );
    }

    public function currentWebsiteId(): int
    {
        return UrlRewrite::getCurrentWebsiteId();
    }
}
