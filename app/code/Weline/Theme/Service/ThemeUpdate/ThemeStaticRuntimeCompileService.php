<?php

declare(strict_types=1);

namespace Weline\Theme\Service\ThemeUpdate;

use Weline\Framework\Deploy\DeployStagingSession;
use Weline\Framework\Deploy\StaticIntegrityGuard;
use Weline\Framework\Deploy\WelineCoreBundle;

/**
 * Runtime/static compile for the theme update pipeline.
 *
 * `deploy:upgrade` never only touches theme assets: it also publishes module
 * statics, merges the four frontend boot files into `weline-core.js`, stamps a new
 * static build id and self-heals an incomplete build generation. `theme:update` used
 * to publish theme assets only, so a theme-only update left `pub/static` on the
 * previous generation — the page then loaded an old `weline-core.js` (or none),
 * `data-weline-load` never resolved, and every on-demand widget script (store music,
 * currency, cart …) silently stopped loading even though the theme itself compiled.
 *
 * Everything here is idempotent: unchanged inputs report "skipped" and no bytes move.
 */
final class ThemeStaticRuntimeCompileService
{
    /**
     * @param bool $forceBuild Run the build-id publish even when the core bundle was
     *                         already current (caller knows theme statics changed).
     * @return array{static_root:string,core_bundle:?string,core_changed:bool,build:string,healed:list<string>,errors:list<string>,skipped:string}
     */
    public function compile(bool $forceBuild = false): array
    {
        $report = [
            'static_root' => '',
            'core_bundle' => null,
            'core_changed' => false,
            'build' => '',
            'healed' => [],
            'errors' => [],
            'skipped' => '',
        ];

        try {
            $report['static_root'] = DeployStagingSession::staticRoot();
        } catch (\Throwable $error) {
            $report['errors'][] = 'static_root: ' . $error->getMessage();

            return $report;
        }
        if ($report['static_root'] === '' || !\is_dir($report['static_root'])) {
            $report['errors'][] = 'static_root_missing: ' . $report['static_root'];

            return $report;
        }

        // 1) Merge the four boot files into weline-core.js (header loads this in PROD).
        //    ~1ms and self-detecting, so it always runs: a `core:update` that replaced the
        //    runtime sources changes nothing in the theme, and a theme-change-only gate
        //    would leave the stale bundle in place forever.
        try {
            $bundle = WelineCoreBundle::publish($report['static_root']);
            $report['core_bundle'] = \is_string($bundle['path'] ?? null) ? $bundle['path'] : null;
            $report['core_changed'] = (bool)($bundle['changed'] ?? false);
        } catch (\Throwable $error) {
            $report['errors'][] = 'core_bundle: ' . $error->getMessage();
        }

        // Deriving the build id hashes the whole static tree (measured 124.6s on this
        // repo), so only pay it when something actually changed.
        if (!$forceBuild && !$report['core_changed']) {
            $report['skipped'] = 'no_static_change';

            return $report;
        }

        // NOTE: no new build id here, deliberately.
        //
        // The static namespace (`/static/{buildId}/…`) is baked into the compiled template
        // artifacts (generated/complicate/**), so minting a fresh id during a theme update
        // desyncs them: the tree moves to the new id while every compiled page still asks
        // for the old one — exactly the state playinginchina ended up in
        // (templates said 61f92dd0a5cc, .build.json said 7fe6ada1d9aa, and the page kept
        // loading the old namespace). Theme update therefore mirrors into the CURRENT
        // build namespace (ThemeUpdateBatchService resolves it via StaticBuildId::current()
        // when nothing is pinned) and only heals it. Minting a new generation stays the job
        // of `deploy:upgrade`, which recompiles templates in the same run.

        // 3) Self-heal an incomplete generation (staging publishes only changed files,
        //    which would otherwise 404 the rest of the tree).
        try {
            $integrity = StaticIntegrityGuard::healBuild($report['static_root']);
            if (!empty($integrity['rebuilt'])) {
                $report['healed'] = \is_array($integrity['missing'] ?? null) ? $integrity['missing'] : [];
                $report['build'] = (string)($integrity['build'] ?? $report['build']);
            }
        } catch (\Throwable $error) {
            $report['errors'][] = 'integrity: ' . $error->getMessage();
        }

        try {
            \Weline\Framework\Deploy\StaticBuildGc::prune($report['static_root']);
        } catch (\Throwable) {
        }

        return $report;
    }
}
