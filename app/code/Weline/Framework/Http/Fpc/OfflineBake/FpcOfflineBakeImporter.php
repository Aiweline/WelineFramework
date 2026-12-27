<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc\OfflineBake;

use Weline\Framework\Cache\CacheManager;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Framework\Manager\ObjectManager;

/**
 * Import offline bake package into URL-tree html-disk (+ optional Shared L2 pointers).
 * Does not write legacy router-fpc-payloads / FpcPayloadPathIndex remember.
 */
final class FpcOfflineBakeImporter
{
    /**
     * @return array{ok:bool,reason?:string,imported?:int,shared_seeded?:int,failed?:list<string>}
     */
    public function import(
        string $packageDir,
        string $websiteCode,
        string $primaryOrigin,
        bool $seedShared = true,
        int $sharedTtlSeconds = 86400,
    ): array {
        $packageDir = \rtrim($packageDir, '\\/');
        $manifestPath = $packageDir . \DIRECTORY_SEPARATOR . FpcOfflineBakeSchema::MANIFEST_FILE;
        if (!\is_file($manifestPath)) {
            return ['ok' => false, 'reason' => 'manifest_missing'];
        }
        $manifestRaw = \file_get_contents($manifestPath);
        if (!\is_string($manifestRaw) || $manifestRaw === '') {
            return ['ok' => false, 'reason' => 'manifest_empty'];
        }
        $manifest = \json_decode($manifestRaw, true);
        if (!\is_array($manifest)) {
            return ['ok' => false, 'reason' => 'manifest_json_invalid'];
        }
        $manifestErrors = FpcOfflineBakeSchema::validateManifest($manifest);
        if ($manifestErrors !== []) {
            return ['ok' => false, 'reason' => 'manifest_rejected:' . \implode(',', $manifestErrors)];
        }

        $manifestWebsite = \trim((string)($manifest['website_code'] ?? ''));
        if ($manifestWebsite !== $websiteCode) {
            return ['ok' => false, 'reason' => 'website_code_mismatch'];
        }
        $manifestOrigin = FpcOfflineBakeOrigin::normalize((string)($manifest['primary_origin'] ?? ''));
        $targetOrigin = FpcOfflineBakeOrigin::normalize($primaryOrigin);
        if ($manifestOrigin === '' || $targetOrigin === '' || !FpcOfflineBakeOrigin::equals($manifestOrigin, $targetOrigin)) {
            return ['ok' => false, 'reason' => 'origin_mismatch'];
        }

        $entriesPath = $packageDir . \DIRECTORY_SEPARATOR . FpcOfflineBakeSchema::ENTRIES_FILE;
        if (!\is_file($entriesPath)) {
            return ['ok' => false, 'reason' => 'entries_missing'];
        }
        $lines = \file($entriesPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (!\is_array($lines)) {
            return ['ok' => false, 'reason' => 'entries_unreadable'];
        }

        $entries = [];
        foreach ($lines as $i => $line) {
            $entry = \json_decode((string)$line, true);
            if (!\is_array($entry)) {
                return ['ok' => false, 'reason' => 'entry_json_invalid:' . $i];
            }
            $gate = FpcOfflineBakeSchema::validateEntry($entry, $websiteCode, $targetOrigin);
            if ($gate !== []) {
                return ['ok' => false, 'reason' => 'entry_rejected:' . \implode(',', $gate) . ':' . $i];
            }
            $entries[] = $entry;
        }

        $imported = 0;
        $sharedSeeded = 0;
        $skippedMissing = 0;
        $failed = [];
        foreach ($entries as $entry) {
            $rel = (string)$entry['body_relpath'];
            $src = $packageDir . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $rel);
            if (!\is_file($src)) {
                return ['ok' => false, 'reason' => 'payload_missing:' . $rel];
            }
            $raw = \file_get_contents($src);
            if (!\is_string($raw) || $raw === '') {
                return ['ok' => false, 'reason' => 'payload_empty:' . $rel];
            }
            $expectedSha = \trim((string)($entry['content_sha256'] ?? ''));
            if ($expectedSha !== '' && !\hash_equals($expectedSha, \hash('sha256', $raw))) {
                return ['ok' => false, 'reason' => 'payload_sha_mismatch:' . $rel];
            }
            $encoding = (string)$entry['encoding'];
            $indexKey = (string)$entry['index_key'];
            $lang = (string)$entry['lang'];
            $currency = (string)$entry['currency'];
            $pageUrl = (string)($entry['full_uri'] ?? $entry['url'] ?? $indexKey);
            if ($pageUrl === '' || \preg_match('#^https?://#i', $pageUrl) !== 1) {
                return ['ok' => false, 'reason' => 'page_url_invalid:' . $indexKey];
            }

            $bodyPath = '';
            $bodyBytes = 0;
            $bodyEncoding = 'identity';
            if ($encoding === 'br') {
                $plain = '';
                if (\function_exists('brotli_uncompress')) {
                    $decoded = @\brotli_uncompress($raw);
                    $plain = \is_string($decoded) ? $decoded : '';
                }
                if ($plain !== '') {
                    $generationReject = self::generationRejectionReason($plain, $indexKey);
                    if ($generationReject !== null) {
                        return ['ok' => false, 'reason' => $generationReject];
                    }
                }
                if (!FpcHtmlDiskStore::publish($pageUrl, $plain, $raw)) {
                    return ['ok' => false, 'reason' => 'html_disk_publish_failed:' . $indexKey];
                }
                // 验证 publish() 实际写入位置：staging 窗口写 staging 世代，live 窗口写 live 世代。
                // 不能用 logicalLiveBodyPath()——它恒指 live，staging 下必然找不到。
                $brPath = FpcHtmlDiskStore::brotliPath($pageUrl);
                $htmlPath = FpcHtmlDiskStore::htmlPath($pageUrl);
                if ($brPath !== null && \is_file($brPath)) {
                    $bodyPath = $brPath;
                    $bodyBytes = \strlen($raw);
                    $bodyEncoding = 'br';
                } elseif ($htmlPath !== null && \is_file($htmlPath)) {
                    $bodyPath = $htmlPath;
                    $bodyBytes = \strlen($plain);
                    $bodyEncoding = 'identity';
                } elseif ($this->republishAndVerify($pageUrl, $plain, $raw, $bodyPath, $bodyBytes, $bodyEncoding)) {
                    // 第一次 verify 落空可能是并发 purge 竞态（purgeSweepRoots 含 staging 世代，
                    // 密集编辑期叶子在 publish→verify 微秒窗口内被删——2026-12-13 长安汉服实测
                    // 同包同命令 2 连败后连续通过）。补写一次再验：仍然落空说明 purge 仍在进行，
                    // 语义上该 URL 内容已作废，跳过是正确的（它本该重新渲染）。
                } else {
                    $skippedMissing++;
                    $failed[] = $indexKey . ':publish_lost_to_purge';
                    continue;
                }
            } else {
                $generationReject = self::generationRejectionReason($raw, $indexKey);
                if ($generationReject !== null) {
                    return ['ok' => false, 'reason' => $generationReject];
                }
                if (!FpcHtmlDiskStore::publish($pageUrl, $raw, '')) {
                    return ['ok' => false, 'reason' => 'html_disk_publish_failed:' . $indexKey];
                }
                // publish() auto-compresses to .br when brotli is available.
                // 验证 publish() 实际写入位置：staging 窗口写 staging 世代，live 窗口写 live 世代。
                // 不能用 logicalLiveBodyPath()——它恒指 live，staging 下必然找不到。
                $brPath = FpcHtmlDiskStore::brotliPath($pageUrl);
                $htmlPath = FpcHtmlDiskStore::htmlPath($pageUrl);
                if ($brPath !== null && \is_file($brPath)) {
                    $bodyPath = $brPath;
                    $bodyBytes = (int)\filesize($brPath);
                    $bodyEncoding = 'br';
                } elseif ($htmlPath !== null && \is_file($htmlPath)) {
                    $bodyPath = $htmlPath;
                    $bodyBytes = \strlen($raw);
                    $bodyEncoding = 'identity';
                } elseif ($this->republishAndVerify($pageUrl, $raw, '', $bodyPath, $bodyBytes, $bodyEncoding)) {
                    // 同上：并发 purge 竞态补写重验一次。
                } else {
                    $skippedMissing++;
                    $failed[] = $indexKey . ':publish_lost_to_purge';
                    continue;
                }
            }
            $imported++;

            // Staging window: Shared must not point at gen/staging paths.
            if ($seedShared && FpcHtmlDiskStore::stagingGenerationId() === null) {
                try {
                    /** @var CacheManager $cm */
                    $cm = ObjectManager::getInstance(CacheManager::class);
                    $pool = $cm->pool('router');
                    $cacheKey = KeyBuilder::build(
                        'router',
                        'offline-bake-v1:'
                        . $indexKey
                        . ':lang=' . $lang
                        . ':currency=' . $currency
                        . ':website=' . $websiteCode
                    );
                    $payload = [
                        KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                        KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [
                            'Content-Type' => 'text/html; charset=utf-8',
                        ],
                        'fpc_body_file' => [
                            'path' => $bodyPath,
                            'bytes' => $bodyBytes,
                            'encoding' => $bodyEncoding,
                        ],
                        'fpc_variant' => [
                            'lang' => $lang,
                            'currency' => $currency,
                            'website' => $websiteCode,
                        ],
                        'offline_bake' => true,
                    ];
                    $pool->set($cacheKey, $payload, \max(60, $sharedTtlSeconds));
                    $sharedSeeded++;
                } catch (\Throwable $e) {
                    $failed[] = $indexKey . ':shared_seed_failed:' . $e->getMessage();
                }
            }
        }

        return [
            'ok' => true,
            'imported' => $imported,
            'shared_seeded' => $sharedSeeded,
            'skipped_missing' => $skippedMissing,
            'failed' => $failed,
        ];
    }

    /**
     * 导入 HTML 的主题世代门禁（与 QueryBin::assertClientThemeGenerationCurrent 同一判据）：
     * HTML 内烘焙了非空 themePublishedVersionId 时，必须属于目标机当前可接受的世代集合
     * （当前值 + 允许窗口内/同 Scope 已发布值）。否则把它原样写进本地当前页桶（w_pg）后，
     * 前端拿旧 epoch 握手必回 409「主题已发布新版本」，而点「更新到最新版本」导航回的
     * page_generation_token 又指向这同一个桶 → 永久提示更新。
     *
     * 无世代戳的文档（legacy / 无 stamp 壳）放行，与 QueryBin 对空 clientId 的跳过一致。
     */
    public static function generationRejectionReason(string $html, string $label = ''): ?string
    {
        $bakedId = '';
        foreach (['themePublishedVersionId', 'theme_published_version_id'] as $field) {
            if (\preg_match('/"' . $field . '"\s*:\s*"([^"]*)"/', $html, $m) === 1) {
                $candidate = \trim((string)$m[1]);
                if ($candidate !== '') {
                    $bakedId = $candidate;
                    break;
                }
            }
        }
        if ($bakedId === '') {
            return null;
        }
        if (!\class_exists(\Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class)) {
            return null;
        }
        try {
            /** @var \Weline\Theme\Service\ThemePublishedVersionRuntimeResolver $resolver */
            $resolver = ObjectManager::getInstance(
                \Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class
            );
            if ($resolver->isAcceptableStorefrontGenerationId($bakedId)) {
                return null;
            }
        } catch (\Throwable) {
            return 'generation_check_unavailable:' . $label;
        }

        return 'generation_mismatch:' . $label . ':baked=' . $bakedId;
    }

    /**
     * 并发 purge 竞态恢复（2026-12-13 长安汉服实测立法）：staging 世代在 purge 扫射集内，
     * 密集编辑期导入与 purgeUrls() 并发时，叶子可能在 publish→verify 微秒窗口内被物理删除。
     * 补写一次再验证：成功则说明只是竞态；再失败则放弃该叶（purge 仍在进行=内容已作废）。
     *
     * @param-out string $bodyPath
     * @param-out int $bodyBytes
     * @param-out string $bodyEncoding
     */
    private function republishAndVerify(string $pageUrl, string $html, string $brotli, mixed &$bodyPath, mixed &$bodyBytes, mixed &$bodyEncoding): bool
    {
        if (!FpcHtmlDiskStore::publish($pageUrl, $html, $brotli)) {
            return false;
        }
        $brPath = FpcHtmlDiskStore::brotliPath($pageUrl);
        $htmlPath = FpcHtmlDiskStore::htmlPath($pageUrl);
        if ($brPath !== null && \is_file($brPath)) {
            $bodyPath = $brPath;
            $bodyBytes = \max(1, (int)@\filesize($brPath));
            $bodyEncoding = 'br';

            return true;
        }
        if ($htmlPath !== null && \is_file($htmlPath)) {
            $bodyPath = $htmlPath;
            $bodyBytes = \strlen($html);
            $bodyEncoding = 'identity';

            return true;
        }

        return false;
    }

    /**
     * missing_after_publish 取证（2026-12-13 长安汉服 SSH 通道实测：同包同叶
     * 裸 bootstrap 全过、CLI stage 必败，错误文本无任何线索可查）：
     * 把「写入侧与验证侧是否同路径、文件此刻到底在不在」钉进失败原因。
     */
    private static function diagnoseMissingLeaf(string $pageUrl, ?string $brPath, ?string $htmlPath): string
    {
        \clearstatcache(true);
        $facts = [
            'br_exists' => \is_string($brPath) && \file_exists($brPath) ? 1 : 0,
            'html_exists' => \is_string($htmlPath) && \file_exists($htmlPath) ? 1 : 0,
            'br_path' => (string)$brPath,
            'staging' => (string)FpcHtmlDiskStore::stagingGenerationId(),
            'pgtoken' => FpcHtmlDiskStore::pageGenerationToken(),
        ];
        if (\is_string($brPath)) {
            $dir = \dirname($brPath);
            $facts['dir_exists'] = \is_dir($dir) ? 1 : 0;
            $facts['dir_files'] = \is_dir($dir) ? \count((array)@\scandir($dir)) - 2 : -1;
        }

        return '[' . \substr(\str_replace(['"', "\n", "\r"], ['', ' ', ' '], (string)\json_encode($facts, \JSON_UNESCAPED_SLASHES)), 0, 400) . ']';
    }
}
