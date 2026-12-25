<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Http\Fpc\OfflineBake\FpcOfflineBakeSchema;

/**
 * 把渲染出的页面打成 fpc-offline-bake 包（manifest + entries.jsonl + payloads/）。
 *
 * 包格式与线上 fpc:bake-import 完全同构——线上只认包，不关心包是回环烤的还是协助烤的。
 * 协助预热的额外信息（warm_mode/deploy_id/code_commit/theme_build_id）写进 manifest。
 */
final class FpcWarmPackageBuilder
{
    public function __construct(
        private readonly string $packageDir,
        private readonly string $websiteCode,
        private readonly string $primaryOrigin,
        private readonly string $defaultLang = 'en_US',
        private readonly string $defaultCurrency = 'CNY',
        private readonly ?string $staticRoot = null,
    ) {
    }

    /**
     * @param iterable<array{path:string,html:string,lang:string,currency:string}> $leaves
     * @param array{warm_mode?:string,deploy_id?:string,code_commit?:string,theme_build_id?:string,theme_batches?:array<string,array{batch_id:string,epoch:int,source_digest:string}>} $meta
     * @return array{ok:bool,reason?:string,package_dir?:string,entry_count?:int,failed?:list<string>}
     */
    public function build(iterable $leaves, array $meta = []): array
    {
        $dir = \rtrim($this->packageDir, '\\/');
        if ($dir === '') {
            return ['ok' => false, 'reason' => 'package_dir_empty'];
        }
        $payloadRoot = $dir . \DIRECTORY_SEPARATOR . FpcOfflineBakeSchema::PAYLOADS_DIR;
        if (!\is_dir($payloadRoot) && !@\mkdir($payloadRoot, 0775, true) && !\is_dir($payloadRoot)) {
            return ['ok' => false, 'reason' => 'payloads_dir_create_failed'];
        }

        $entries = [];
        $failed = [];
        $staticRefs = [];
        foreach ($leaves as $leaf) {
            $path = (string)($leaf['path'] ?? '');
            $html = (string)($leaf['html'] ?? '');
            if ($path === '' || $html === '') {
                $failed[] = $path . ':empty';
                continue;
            }
            foreach (FpcWarmStaticDependencies::extractRefs($html) as $ref) {
                $staticRefs[$ref] = true;
            }
            $fullUri = $this->origin() . '/' . \ltrim($path, '/');
            $sha = \hash('sha256', $html);
            $rel = FpcOfflineBakeSchema::PAYLOADS_DIR . '/' . \substr($sha, 0, 2) . '/' . $sha . '.html';
            $dest = $dir . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $rel);
            $destDir = \dirname($dest);
            if (!\is_dir($destDir) && !@\mkdir($destDir, 0775, true) && !\is_dir($destDir)) {
                $failed[] = $path . ':payload_mkdir_failed';
                continue;
            }
            if (!\is_file($dest) && @\file_put_contents($dest, $html) === false) {
                $failed[] = $path . ':payload_write_failed';
                continue;
            }
            $lang = \trim((string)($leaf['lang'] ?? '')) ?: $this->defaultLang;
            $currency = \trim((string)($leaf['currency'] ?? '')) ?: $this->defaultCurrency;
            $entries[] = [
                'full_uri' => $fullUri,
                'index_key' => $fullUri,
                'website_code' => $this->websiteCode,
                'lang' => $lang,
                'currency' => $currency,
                'variant' => ['lang' => $lang, 'currency' => $currency, 'website' => $this->websiteCode],
                'body_relpath' => $rel,
                'encoding' => 'identity',
                'bytes' => \strlen($html),
                'content_sha256' => $sha,
                'source_cache_key' => '',
            ];
        }

        if ($entries === []) {
            return ['ok' => false, 'reason' => 'no_entries', 'failed' => $failed];
        }

        $deps = (new FpcWarmStaticDependencies())->collect($dir, $staticRefs, $this->staticRoot());
        if (empty($deps['ok'])) {
            return ['ok' => false, 'reason' => (string)$deps['reason'], 'failed' => $failed];
        }

        $manifest = [
            'schema' => FpcOfflineBakeSchema::SCHEMA,
            'website_code' => $this->websiteCode,
            'primary_origin' => $this->origin(),
            'created_at' => \gmdate('c'),
            'entry_count' => \count($entries),
            'tool_version' => 'fpc-warm-1',
        ] + $meta;
        $manifestErrors = FpcOfflineBakeSchema::validateManifest($manifest);
        if ($manifestErrors !== []) {
            return ['ok' => false, 'reason' => 'manifest_invalid:' . \implode(',', $manifestErrors)];
        }

        $fh = \fopen($dir . \DIRECTORY_SEPARATOR . FpcOfflineBakeSchema::ENTRIES_FILE, 'wb');
        if ($fh === false) {
            return ['ok' => false, 'reason' => 'entries_write_failed'];
        }
        foreach ($entries as $entry) {
            $gate = FpcOfflineBakeSchema::validateEntry($entry, $this->websiteCode, $this->origin());
            if ($gate !== []) {
                \fclose($fh);

                return ['ok' => false, 'reason' => 'entry_invalid:' . \implode(',', $gate)];
            }
            \fwrite($fh, \json_encode($entry, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n");
        }
        \fclose($fh);

        if (@\file_put_contents(
            $dir . \DIRECTORY_SEPARATOR . FpcOfflineBakeSchema::MANIFEST_FILE,
            \json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n"
        ) === false) {
            return ['ok' => false, 'reason' => 'manifest_write_failed'];
        }

        return ['ok' => true, 'package_dir' => $dir, 'entry_count' => \count($entries), 'failed' => $failed];
    }

    private function origin(): string
    {
        return \rtrim($this->primaryOrigin, '/');
    }

    private function staticRoot(): string
    {
        return $this->staticRoot ?? \Weline\Framework\Deploy\DeployStagingSession::staticRoot();
    }
}
