<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Framework\Http\Fpc\OfflineBake\FpcOfflineBakeImporter;
use Weline\Framework\Http\Fpc\OfflineBake\FpcOfflineBakeSchema;
use Weline\Framework\Manager\ObjectManager;

/**
 * 线上侧（被协助方）：把收到的烤包导入 staging 世代 → 版本/完整性断言 → promote 原子切换
 * → 回写「已预热」标记 → 恢复线上预热池。
 */
final class FpcWarmReceiverService
{
    /** 分片协助：同一 deploy 的 staging 复用标记（activate 后清除）。 */
    private const STAGING_DEPLOY_MARKER = 'staging-deploy.txt';

    /**
     * 导入到 staging（对边缘不可见），返回可激活的世代信息。
     *
     * 分片协助：同一 deploy_id 的后续分片复用同一个 staging 世代（不重新 begin），
     * 逐片累积；不同 deploy 或首次分片才新开 staging（从 live 硬链接播种）。
     *
     * @return array{ok:bool,reason?:string,generation?:string,imported?:int,reused?:bool}
     */
    public function stage(string $packageDir): array
    {
        $manifest = $this->readManifest($packageDir);
        if ($manifest === null) {
            return ['ok' => false, 'reason' => 'manifest_missing_or_invalid'];
        }
        $websiteCode = (string)$manifest['website_code'];
        $origin = (string)$manifest['primary_origin'];
        $deployId = (string)($manifest['deploy_id'] ?? '');

        $markerPath = $this->stagingMarkerPath();
        $activeDeploy = \is_file($markerPath) ? \trim((string)@\file_get_contents($markerPath)) : '';
        $reused = $deployId !== ''
            && $activeDeploy === $deployId
            && FpcHtmlDiskStore::stagingGenerationId() !== null;

        // 主题先于暂存世代对齐：编译会推进本站主题代次/页代，必须在导入前完成，
        // 否则导入的叶子会落在即将作废的页代桶里。同一 deploy 的后续分片已编译过。
        $expectedBatches = (array)($manifest['theme_batches'] ?? []);
        if ($expectedBatches !== []) {
            $aligned = $this->adoptThemeBatches($websiteCode, $expectedBatches);
            if (empty($aligned['ok'])) {
                return ['ok' => false, 'reason' => (string)$aligned['reason']];
            }
        } elseif (!$reused) {
            /** @var \Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService $compiler */
            $compiler = ObjectManager::getInstance(\Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService::class);
            $compiled = $compiler->compileForWebsite($websiteCode);
            if (empty($compiled['ok'])) {
                return ['ok' => false, 'reason' => (string)($compiled['reason'] ?? 'theme_compile_failed')];
            }
        }

        $packageCheck = $this->validatePackageForOnlineTarget($packageDir, $origin);
        if ($packageCheck !== null) {
            return ['ok' => false, 'reason' => $packageCheck];
        }

        $deps = new FpcWarmStaticDependencies();
        $staticRoot = \Weline\Framework\Deploy\DeployStagingSession::staticRoot();
        $installed = $deps->install($packageDir, $staticRoot);
        if (empty($installed['ok'])) {
            return ['ok' => false, 'reason' => (string)$installed['reason']];
        }
        $verified = $deps->verify($packageDir, $staticRoot);
        if (empty($verified['ok'])) {
            return ['ok' => false, 'reason' => (string)$verified['reason']];
        }

        if ($this->streamingEnabled()) {
            // 流式落地（2027-01-01）：直接写 live **current 指向的页桶**，推一片生效一片。
            // 1）不建 staging、不做整代原子切换；
            // 2）不重指 pg/current —— 未推送到的 URL 继续由 Nginx 直出旧叶（零 PHP 参与），
            //    推到的 URL 立刻换成新叶，这就是「推送了谁就用谁」；
            // 3）每片叶发布时由 FpcHtmlDiskStore::publish() 顺带删同 URL 的旧叶。
            if (FpcHtmlDiskStore::stagingGenerationId() !== null) {
                // 残留 staging 会让写基准停在不可见的世代树上——流式模式下必须清掉。
                FpcHtmlDiskStore::abandonStagingGeneration();
                @\unlink($markerPath);
            }
            $genId = FpcHtmlDiskStore::currentGenerationId();
            $packageHost = \strtolower((string)(\parse_url($origin, \PHP_URL_HOST) ?: ''));
            $currentSlot = $packageHost !== '' ? FpcHtmlDiskStore::currentLiveSlotToken($packageHost) : '';
            if ($currentSlot !== '') {
                FpcHtmlDiskStore::forceWriteSlot($currentSlot);
            }
        } elseif ($reused) {
            $genId = (string)FpcHtmlDiskStore::stagingGenerationId();
        } else {
            if (FpcHtmlDiskStore::stagingGenerationId() !== null) {
                // 上一位协助方的暂存作废，避免把两个 deploy 的页混进同一世代。
                FpcHtmlDiskStore::abandonStagingGeneration();
            }
            try {
                $genId = FpcHtmlDiskStore::beginStagingGeneration(true);
            } catch (\Throwable $e) {
                return ['ok' => false, 'reason' => 'staging_begin_failed:' . $e->getMessage()];
            }
            $dir = \dirname($markerPath);
            if (!\is_dir($dir)) {
                @\mkdir($dir, 0775, true);
            }
            @\file_put_contents($markerPath, $deployId . "\n", \LOCK_EX);
            // 新 staging 世代：已预热清单从零开始（与世代内容保持一致）
            if ($deployId !== '') {
                @\unlink($this->warmedUrlsPath($deployId));
            }
        }

        /** @var FpcOfflineBakeImporter $importer */
        $importer = ObjectManager::getInstance(FpcOfflineBakeImporter::class);
        try {
            $result = $importer->import($packageDir, $websiteCode, $origin, false);
        } finally {
            // 写路径锁只覆盖本次导入，异常/中途退出也必须复位。
            FpcHtmlDiskStore::forceWriteSlot(null);
        }
        if (empty($result['ok'])) {
            if (!$reused && !$this->streamingEnabled()) {
                FpcHtmlDiskStore::abandonStagingGeneration();
                @\unlink($markerPath);
            }

            return ['ok' => false, 'reason' => 'import_failed:' . (string)($result['reason'] ?? '')];
        }
        // 完整性判定：并发 purge 竞态跳过的叶（publish_lost_to_purge）不算缺失——
        // 那些 URL 正在被编辑作废，语义上本就该留给重新渲染，不该让整个 deploy 陪葬
        //（2026-12-13 长安汉服实测：密集编辑期同包同命令连败/连赢不定）。
        $skipped = (int)($result['skipped_missing'] ?? 0);
        if ((int)($result['imported'] ?? 0) + $skipped < (int)($manifest['entry_count'] ?? 0)) {
            if (!$reused && !$this->streamingEnabled()) {
                FpcHtmlDiskStore::abandonStagingGeneration();
                @\unlink($markerPath);
            }

            return ['ok' => false, 'reason' => 'import_incomplete'];
        }

        // 叶子按当前页代 token 落桶；从 live 播种来的 pg/current 可能仍指旧 token
        //（页代含静态构建号，部署换构建即换 token），不重指则激活后整批叶不可见。
        // 流式模式下叶就直接写在 current 桶里，重指反而会把整站指针挪到别的桶。
        if (!$this->streamingEnabled()) {
            FpcHtmlDiskStore::alignWriteBaseToCurrentPageGeneration();
        }

        // 累积已导入 URL，activate 时回写 fpc_warm 元数据
        $this->appendWarmedUrls($deployId, $packageDir);

        return ['ok' => true, 'generation' => $genId, 'imported' => (int)$result['imported'], 'reused' => $reused];
    }

    /**
     * 包里的页面烘焙于协助方的主题代次（批次号 + 店面世代编码 `.e{epoch}` + 构建输入摘要）。
     * 本站沿用同一代次后才允许导入：已是该代次 → 零编译；本站恰好落后一代且输入一致 →
     * 用同一批次号增量构建并切换；其余（超前、跳代、源码/内容不一致）一律拒绝。
     * 世代对不上时导入的页会让前端一直提示「主题已发布新版本」。
     *
     * @param array<mixed> $expected theme_id => {batch_id, epoch, source_digest}
     * @return array{ok:bool,reason:string}
     */
    /**
     * 推送落盘前硬性核验（防本地域名/串站页/epoch 不一致页污染线上 FPC）：
     * 1) origin 与叶子 canonical host 必须是在线域名且互相匹配（绝不允许本地/内部域名）；
     * 2) 叶子烘焙的世代编码 `.e{epoch}` 必须等于主题代次对齐后线上真实生效的 epoch。
     * 在开启 staging 世代与导入之前拒绝，失败包绝不进入 promote 流程。
     */
    private function validatePackageForOnlineTarget(string $packageDir, string $origin): ?string
    {
        $originHost = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        if ($originHost === '' || \Weline\Framework\View\Helper\HtmlCacheAdmission::isLocalOrLoopbackHost($originHost)) {
            return 'origin_host_not_online_domain';
        }
        $entries = $this->readEntries($packageDir);
        if ($entries === []) {
            return null;
        }
        $total = \count($entries);
        $sampleCount = \min($total, 120);
        $step = $total / $sampleCount;
        $epochsByTheme = [];
        $checked = 0;
        for ($i = 0; $i < $sampleCount; $i++) {
            $entry = $entries[(int)\floor($i * $step)];
            if (!\is_array($entry)) {
                continue;
            }
            $rel = (string)($entry['body_relpath'] ?? '');
            if ($rel === '' || \str_contains($rel, '..')) {
                continue;
            }
            $file = \rtrim($packageDir, '/\\') . \DIRECTORY_SEPARATOR . $rel;
            if (!\is_file($file)) {
                continue;
            }
            $raw = (string)@\file_get_contents($file);
            if ($raw === '') {
                continue;
            }
            if (($entry['encoding'] ?? '') === 'br' && \function_exists('brotli_uncompress')) {
                $decoded = @\brotli_uncompress($raw);
                $html = \is_string($decoded) ? $decoded : '';
            } else {
                $html = $raw;
            }
            if ($html === '') {
                continue;
            }
            $checked++;
            if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitHost($html, (string)($entry['full_uri'] ?? $origin))) {
                return 'package_leaf_host_mismatch';
            }
            if (\preg_match('/\bt(\d+)\.frontend\.[A-Za-z0-9._:+-]+\.[a-f0-9]{12}\.v(\d+)\.e(\d+)\b/', $html, $m) === 1) {
                $tid = (int)$m[1];
                $ep = (int)$m[3];
                if (isset($epochsByTheme[$tid]) && $epochsByTheme[$tid] !== $ep) {
                    return 'package_mixed_theme_epochs';
                }
                $epochsByTheme[$tid] = $ep;
            }
        }
        if ($checked === 0) {
            return null;
        }
        foreach ($epochsByTheme as $themeId => $bakedEpoch) {
            if ($bakedEpoch <= 0) {
                continue;
            }
            try {
                $onlineEpoch = \Weline\Theme\Service\ThemeUpdate\ThemeUpdateRuntime::epochForTheme((int)$themeId);
            } catch (\Throwable) {
                $onlineEpoch = 0;
            }
            if ($onlineEpoch > 0 && $onlineEpoch !== $bakedEpoch) {
                return 'theme_epoch_mismatch:baked_e' . $bakedEpoch . '_online_e' . $onlineEpoch;
            }
        }

        return null;
    }

    private function adoptThemeBatches(string $websiteCode, array $expected): array
    {
        /** @var \Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService $compiler */
        $compiler = ObjectManager::getInstance(\Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService::class);
        $adopted = $compiler->adoptForWebsite($websiteCode, $expected);
        if (empty($adopted['ok'])) {
            return ['ok' => false, 'reason' => 'theme_batch_mismatch:' . (string)($adopted['reason'] ?? 'unknown')];
        }

        return ['ok' => true, 'reason' => 'theme_batch_aligned'];
    }

    private function stagingMarkerPath(): string
    {
        return \rtrim((string)\BP, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR
            . 'fpc-warm' . \DIRECTORY_SEPARATOR . self::STAGING_DEPLOY_MARKER;
    }

    private function warmedUrlsPath(string $deployId): string
    {
        $safe = (string)\preg_replace('/[^A-Za-z0-9._-]/', '_', $deployId);

        return \rtrim((string)\BP, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR
            . 'fpc-warm' . \DIRECTORY_SEPARATOR . 'warmed-' . $safe . '.jsonl';
    }

    /** 把本分片包的 full_uri 追加到 deploy 的已预热清单（去重）。 */
    private function appendWarmedUrls(string $deployId, string $packageDir): void
    {
        if ($deployId === '') {
            return;
        }
        $path = $this->warmedUrlsPath($deployId);
        $seen = [];
        if (\is_file($path)) {
            foreach ((array)\file($path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) as $line) {
                $seen[(string)$line] = true;
            }
        }
        $fh = @\fopen($path, 'ab');
        if ($fh === false) {
            return;
        }
        foreach ($this->readEntries($packageDir) as $e) {
            $url = (string)($e['full_uri'] ?? '');
            if ($url === '' || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            \fwrite($fh, $url . "\n");
        }
        \fclose($fh);
    }

    /**
     * 激活：三断言（commit / theme_build_id / 站点身份）通过才 promote。
     *
     * @param array{code_commit:string,theme_build_id:string,website_code:string,origin:string} $expected 线上当前值
     * @return array{ok:bool,reason?:string}
     */
    public function activate(string $packageDir, array $expected): array
    {
        $manifest = $this->readManifest($packageDir);
        if ($manifest === null) {
            return ['ok' => false, 'reason' => 'manifest_missing_or_invalid'];
        }

        $force = !empty($expected['force']);
        // 版本断言的基准必须是「本机（线上）当前真实版本」，不能只拿调用方传来的 expected
        // 与包内 manifest 互比——CLI / SSH 通道把发送方自己的 commit/theme_build_id 传进
        // expected 时，旧包与旧 expected 永远相等，过期包会被照样 promote 上线。
        $serverCommit = $this->currentCommit();
        if (!$force && $serverCommit !== '' && (string)($manifest['code_commit'] ?? '') !== ''
            && (string)$manifest['code_commit'] !== $serverCommit
        ) {
            return ['ok' => false, 'reason' => 'version_mismatch:code_commit'];
        }
        $serverThemeBuild = $this->currentThemeBuildId();
        if (!$force && $serverThemeBuild !== '' && (string)($manifest['theme_build_id'] ?? '') !== ''
            && (string)$manifest['theme_build_id'] !== $serverThemeBuild
        ) {
            return ['ok' => false, 'reason' => 'version_mismatch:theme_build_id'];
        }
        if ((string)($expected['code_commit'] ?? '') !== ''
            && (string)($manifest['code_commit'] ?? '') !== (string)$expected['code_commit']) {
            return ['ok' => false, 'reason' => 'version_mismatch:code_commit'];
        }
        if ((string)($expected['theme_build_id'] ?? '') !== ''
            && (string)($manifest['theme_build_id'] ?? '') !== (string)$expected['theme_build_id']) {
            return ['ok' => false, 'reason' => 'version_mismatch:theme_build_id'];
        }
        if ((string)($expected['website_code'] ?? '') !== ''
            && (string)($manifest['website_code'] ?? '') !== (string)$expected['website_code']) {
            return ['ok' => false, 'reason' => 'identity_mismatch'];
        }
        if ((string)($expected['origin'] ?? '') !== ''
            && (string)($manifest['primary_origin'] ?? '') !== (string)$expected['origin']) {
            return ['ok' => false, 'reason' => 'identity_mismatch'];
        }

        // 流式落地模式下叶在 stage 阶段已直接写 live，不再要求存在 staging 世代。
        if (FpcHtmlDiskStore::stagingGenerationId() === null && !$this->streamingEnabled()) {
            return ['ok' => false, 'reason' => 'no_staging_generation'];
        }
        // 激活前复验主题代次：stage 到 activate 之间可能隔了多个分片/长时间，线上指针若已漂移，
        // 必须重新对齐或拒绝激活，不能把旧 epoch 页面推进 live。
        $websiteCode = (string)$manifest['website_code'];
        $expectedBatches = (array)($manifest['theme_batches'] ?? []);
        if ($expectedBatches !== []) {
            $aligned = $this->adoptThemeBatches($websiteCode, $expectedBatches);
            if (empty($aligned['ok'])) {
                return ['ok' => false, 'reason' => (string)$aligned['reason']];
            }
        }
        // 流式模式下叶已在 stage 阶段直接落 live（推一片生效一片），这里不再整代切换。
        if (!$this->streamingEnabled() && !FpcHtmlDiskStore::promoteStagingGeneration()) {
            return ['ok' => false, 'reason' => 'promote_failed'];
        }

        // 已激活：回写预热事实 + 推进线上预热池账本（池子续跑不重复）
        $this->writeWarmMetadata($packageDir, $manifest);
        $this->resumeWarmPool($websiteCode);

        // 主题代次已在 stage 导入叶子前对齐；promote 后禁止再编译主题推高 epoch（后台残留
        // dirty 标记会让刚 promote 的叶子瞬间脱离当前页代/世代桶，FPC 全量 miss 冷渲染）。
        $themeCompile = [
            'ok' => true,
            'reason' => 'aligned_in_stage',
            'themes' => [],
        ];

        $urls = [];
        foreach ($this->readEntries($packageDir) as $e) {
            $u = (string)($e['full_uri'] ?? '');
            if ($u !== '') {
                $urls[] = $u;
            }
        }
        $cdn = $this->purgeCdnForUrls($websiteCode, $urls);

        return [
            'ok' => true,
            'generation' => (string)FpcHtmlDiskStore::currentGenerationId(),
            'theme_compile' => $themeCompile,
            'cdn_purge' => $cdn,
        ];
    }

    /**
     * 按 deploy 激活（分片协助）：断言线上当前版本与协助方出发时钉住的值一致，
     * 再 promote staging → 回写 fpc_warm → 恢复预热池。
     *
     * @param array{code_commit:string,theme_build_id:string,website_code:string,origin:string,expected_count?:int} $expected
     * @return array{ok:bool,reason?:string,generation?:string,warmed?:int}
     */
    public function activateDeploy(string $deployId, array $expected): array
    {
        $markerPath = $this->stagingMarkerPath();
        $activeDeploy = \is_file($markerPath) ? \trim((string)@\file_get_contents($markerPath)) : '';
        if ($deployId === '' || $activeDeploy !== $deployId) {
            return ['ok' => false, 'reason' => 'no_staging_for_deploy'];
        }

        // 版本断言：线上当前值必须等于协助方出发时钉住的值（按线上的版本来）
        // 强制预热窗口内跳过断言：协助方已显式确认「以本次烘焙为准」。
        $force = !empty($expected['force']);
        $currentCommit = $this->currentCommit();
        if (!$force && $currentCommit !== '' && (string)($expected['code_commit'] ?? '') !== ''
            && $currentCommit !== (string)$expected['code_commit']) {
            return ['ok' => false, 'reason' => 'version_mismatch:code_commit'];
        }
        $currentTheme = $this->currentThemeBuildId();
        if (!$force && $currentTheme !== '' && (string)($expected['theme_build_id'] ?? '') !== ''
            && $currentTheme !== (string)$expected['theme_build_id']) {
            return ['ok' => false, 'reason' => 'version_mismatch:theme_build_id'];
        }

        $urls = $this->warmedUrls($deployId);
        $expectedCount = (int)($expected['expected_count'] ?? 0);
        if (!$force && $expectedCount > 0 && \count($urls) < $expectedCount) {
            return ['ok' => false, 'reason' => 'incomplete:' . \count($urls) . '/' . $expectedCount];
        }

        // 流式落地模式下叶在 stage 阶段已直接写 live，不再要求存在 staging 世代。
        if (FpcHtmlDiskStore::stagingGenerationId() === null && !$this->streamingEnabled()) {
            return ['ok' => false, 'reason' => 'no_staging_generation'];
        }
        // 分片激活前同样复验主题代次（若调用方携带了主题批次身份）。
        $deployBatches = (array)($expected['theme_batches'] ?? []);
        if ($deployBatches !== []) {
            $deployWebsite = (string)($expected['website_code'] ?? '');
            $aligned = $this->adoptThemeBatches($deployWebsite, $deployBatches);
            if (empty($aligned['ok'])) {
                return ['ok' => false, 'reason' => (string)$aligned['reason']];
            }
        }
        // 流式模式下叶已在 stage 阶段直接落 live（推一片生效一片），这里不再整代切换。
        if (!$this->streamingEnabled() && !FpcHtmlDiskStore::promoteStagingGeneration()) {
            return ['ok' => false, 'reason' => 'promote_failed'];
        }

        $urlSet = [];
        foreach ($urls as $u) {
            $urlSet[$u] = true;
        }
        $this->writeWarmMetadataForUrls(
            $urlSet,
            $deployId,
            (string)($expected['website_code'] ?? ''),
            (string)($expected['code_commit'] ?? ''),
            (string)($expected['theme_build_id'] ?? '')
        );
        $websiteCode = (string)($expected['website_code'] ?? '');
        $this->resumeWarmPool($websiteCode);
        @\unlink($markerPath);

        // 同 activate：主题代次已在 stage 对齐并据此烘焙导入，此处禁止再次编译推高 epoch。
        $themeCompile = [
            'ok' => true,
            'reason' => 'aligned_in_stage',
            'themes' => [],
        ];

        $cdn = $this->purgeCdnForUrls($websiteCode, $urls);

        return [
            'ok' => true,
            'generation' => (string)FpcHtmlDiskStore::currentGenerationId(),
            'warmed' => \count($urls),
            'theme_compile' => $themeCompile,
            'cdn_purge' => $cdn,
        ];
    }

    /** @return list<string> */
    private function warmedUrls(string $deployId): array
    {
        $path = $this->warmedUrlsPath($deployId);
        if (!\is_file($path)) {
            return [];
        }
        $out = [];
        foreach ((array)\file($path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) as $line) {
            $line = \trim((string)$line);
            if ($line !== '') {
                $out[$line] = true;
            }
        }

        return \array_keys($out);
    }

    private function currentCommit(): string
    {
        try {
            $svc = ObjectManager::getInstance(\Weline\Deploy\Service\DeployGitMetadataService::class);

            return (string)$svc->getShortCommit();
        } catch (\Throwable) {
            return '';
        }
    }

    private function currentThemeBuildId(): string
    {
        try {
            return (string)\Weline\Framework\Deploy\StaticBuildId::current();
        } catch (\Throwable) {
            return '';
        }
    }

    public function rollback(): array
    {
        FpcHtmlDiskStore::abandonStagingGeneration();
        $ok = FpcHtmlDiskStore::rollbackToPrevious();

        return ['ok' => $ok, 'reason' => $ok ? '' : 'no_previous_generation'];
    }

    /**
     * promote 完成后、CDN 清理前收敛线上该站主题（无变更走消费侧校验，有脏标记构建并切换）。
     *
     * @return array{ok:bool,reason:string,themes:list<array{theme_id:int,outcome:string,reason:string,batch_id:string}>}
     */
    private function compileThemeBeforeCdnPurge(string $websiteCode): array
    {
        try {
            /** @var \Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService $compiler */
            $compiler = ObjectManager::getInstance(\Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService::class);
            $compiled = (array)$compiler->compileForWebsite($websiteCode);
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => 'exception:' . $e->getMessage(), 'themes' => []];
        }

        $themes = [];
        foreach ((array)($compiled['themes'] ?? []) as $t) {
            $themes[] = [
                'theme_id' => (int)($t['theme_id'] ?? 0),
                'outcome' => (string)($t['outcome'] ?? ''),
                'reason' => (string)($t['reason'] ?? ''),
                'batch_id' => (string)($t['batch_id'] ?? ''),
            ];
        }

        return [
            'ok' => !empty($compiled['ok']),
            'reason' => (string)($compiled['reason'] ?? ''),
            'themes' => $themes,
        ];
    }

    /**
     * 世代激活后立即清理 CDN（按 URL 小批次）。
     * CDN 未配置时降级为 skipped，不影响激活结果。
     *
     * @param list<string> $urls
     * @return array{ok:bool,batches:int,purged:int,skipped?:bool,errors:list<string>}
     */
    public function purgeCdnForUrls(string $websiteCode, array $urls, int $batchSize = 50): array
    {
        $websiteCode = \trim($websiteCode);
        $batchSize = \max(1, \min(50, $batchSize));
        $normalized = [];
        foreach ($urls as $url) {
            $url = \trim((string)$url);
            if ($url !== '' && \preg_match('#^https?://#i', $url) === 1) {
                $normalized[$url] = $url;
            }
        }
        $urls = \array_values($normalized);
        if ($websiteCode === '' || $urls === []) {
            return ['ok' => true, 'batches' => 0, 'purged' => 0, 'skipped' => true, 'errors' => []];
        }

        $websiteId = $this->websiteIdByCode($websiteCode);
        if ($websiteId < 0) {
            return ['ok' => true, 'batches' => 0, 'purged' => 0, 'skipped' => true, 'errors' => ['website_not_found:' . $websiteCode]];
        }

        $errors = [];
        $batches = 0;
        $purged = 0;
        try {
            /** @var \Weline\Cdn\Service\CachePurger $purger */
            $purger = ObjectManager::getInstance(\Weline\Cdn\Service\CachePurger::class);
            foreach (\array_chunk($urls, $batchSize) as $chunk) {
                $batches++;
                try {
                    $result = (array)$purger->purgeWebsiteScope($websiteId, $chunk);
                    if (($result['success'] ?? false) === true) {
                        $purged += \count($chunk);
                    } else {
                        $errors[] = (string)($result['message'] ?? 'purge_failed');
                    }
                    if (!empty($result['skipped'])) {
                        // 未绑定 CDN 域名：记录但不视为失败
                        return [
                            'ok' => true,
                            'batches' => $batches,
                            'purged' => 0,
                            'skipped' => true,
                            'errors' => $errors,
                        ];
                    }
                } catch (\Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } catch (\Throwable $e) {
            $errors[] = $e->getMessage();
        }

        return [
            'ok' => $errors === [],
            'batches' => $batches,
            'purged' => $purged,
            'errors' => \array_slice($errors, 0, 10),
        ];
    }

    /** @return array<string,mixed>|null */
    private function readManifest(string $packageDir): ?array
    {
        $path = \rtrim($packageDir, '\\/') . \DIRECTORY_SEPARATOR . FpcOfflineBakeSchema::MANIFEST_FILE;
        if (!\is_file($path)) {
            return null;
        }
        $raw = (string)@\file_get_contents($path);
        $manifest = \json_decode($raw, true);
        if (!\is_array($manifest) || FpcOfflineBakeSchema::validateManifest($manifest) !== []) {
            return null;
        }

        return $manifest;
    }

    /** 回写 weline_sitemap_url.metadata.fpc_warm（不新增列）。 */
    private function writeWarmMetadata(string $packageDir, array $manifest): void
    {
        $urls = [];
        foreach ($this->readEntries($packageDir) as $e) {
            $url = (string)($e['full_uri'] ?? '');
            if ($url !== '') {
                $urls[$url] = true;
            }
        }
        $this->writeWarmMetadataForUrls(
            $urls,
            (string)($manifest['deploy_id'] ?? ''),
            (string)($manifest['website_code'] ?? ''),
            (string)($manifest['code_commit'] ?? ''),
            (string)($manifest['theme_build_id'] ?? '')
        );
    }

    /** @param array<string,true> $urls */
    private function writeWarmMetadataForUrls(array $urls, string $deployId, string $websiteCode, string $codeCommit, string $themeBuildId): void
    {
        if ($urls === []) {
            return;
        }
        $fp = $this->fingerprint($websiteCode, $codeCommit, $themeBuildId);
        $payload = \json_encode([
            'deploy_id' => $deployId,
            'fingerprint' => $fp,
            'warmed_at' => \date('c'),
            'warmed_by' => 'assist',
            'http_status' => 200,
        ], \JSON_UNESCAPED_SLASHES);
        try {
            // 走 SitemapUrl 模型自己的连接（站点数据同一条连接），而不是 DbManager 默认连接——
            // 实测两者不是同一个库：ORM 能看到 sitemap 行，裸连接查同一 website_id 为 0 行。
            // 另：ORM 的 where(field, array) 不生成 IN，按站点一次取全量再在 PHP 侧按 URL 匹配。
            /** @var \Weline\Seo\Model\SitemapUrl $model */
            $model = ObjectManager::getInstance(\Weline\Seo\Model\SitemapUrl::class);
            $websiteId = $this->websiteIdByCode($websiteCode);
            // website_id=0 是合法的默认站，只有「查不到站」(-1) 才跳过。
            if ($websiteId < 0) {
                return;
            }
            $rows = $model->reset()
                ->where(\Weline\Seo\Model\SitemapUrl::schema_fields_WEBSITE_ID, $websiteId)
                ->where(\Weline\Seo\Model\SitemapUrl::schema_fields_STATUS, 1)
                ->select()
                ->fetchArray();
            $warm = \json_decode($payload, true);
            foreach ((array)$rows as $row) {
                $url = (string)($row[\Weline\Seo\Model\SitemapUrl::schema_fields_URL] ?? '');
                if ($url === '' || !isset($urls[$url])) {
                    continue;
                }
                $id = (int)($row[\Weline\Seo\Model\SitemapUrl::schema_fields_ID] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $meta = (string)($row[\Weline\Seo\Model\SitemapUrl::schema_fields_METADATA] ?? '');
                $decoded = $meta !== '' ? \json_decode($meta, true) : [];
                $decoded = \is_array($decoded) ? $decoded : [];
                $decoded['fpc_warm'] = $warm;
                $model->reset()->load($id)
                    ->setData(\Weline\Seo\Model\SitemapUrl::schema_fields_METADATA, \json_encode($decoded, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE))
                    ->save();
            }
        } catch (\Throwable) {
            // 回写失败不影响已激活世代；预热池兜底走指纹检查
        }
    }

    private function websiteIdByCode(string $code): int
    {
        $code = \trim($code);
        if ($code === '') {
            return 0;
        }
        try {
            $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class);
            $row = $website->reset()
                ->where(\Weline\Websites\Model\Website::schema_fields_CODE, $code)
                ->limit(1)
                ->select()
                ->fetchArray();

            return (int)($row[0][\Weline\Websites\Model\Website::schema_fields_ID] ?? -1);
        } catch (\Throwable) {
            return -1;
        }
    }

    /** @return list<array<string,mixed>> */
    private function readEntries(string $packageDir): array
    {
        if ($packageDir === '') {
            return [];
        }
        $path = $packageDir . \DIRECTORY_SEPARATOR . FpcOfflineBakeSchema::ENTRIES_FILE;
        if (!\is_file($path)) {
            return [];
        }
        $lines = \file($path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $e = \json_decode((string)$line, true);
            if (\is_array($e)) {
                $out[] = $e;
            }
        }

        return $out;
    }

    /** 线上预热池恢复：清 assist_pause，让 runSlice 下一 tick 自然继续。 */
    private function resumeWarmPool(string $websiteCode): void
    {
        (new FpcWarmPoolGate())->resume($websiteCode);
    }

    public function fingerprint(string $websiteCode, string $commit, string $themeBuildId): string
    {
        return \hash('sha256', $themeBuildId . '|' . $commit . '|' . $websiteCode);
    }

    /**
     * 流式落地开关：接片即写 live current 页桶（推一片生效一片），不再 staging + 整代 promote。
     *
     * 默认开启（2027-01-01 用户指定：「本地流式推送不是一次性切换，推送了谁就用谁」）。
     * 前提是旧静态构建产物在推送窗口内仍可访问：未推送到的 URL 仍由上一份叶渲染，
     * 那些叶引用的是旧构建的 /static/... 路径；静态产物按 `StaticBuildGc`
     * （keepLast=2 + 7 天）保留，推送窗口内安全。
     */
    private function streamingEnabled(): bool
    {
        return (bool)Env::get('wls.performance.fpc_warm_streaming', true);
    }
}
