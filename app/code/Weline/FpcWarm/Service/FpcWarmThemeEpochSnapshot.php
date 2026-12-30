<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBatchService;

/**
 * 目标站当前主题代次快照（只读 current.json），供协助 status 与世代巡检。
 *
 * @internal 协助同步面；不写指针、不触发编译。
 */
final class FpcWarmThemeEpochSnapshot
{
    /**
     * @return array<string,array{batch_id:string,epoch:int}>
     */
    public static function current(): array
    {
        $path = ThemeUpdateBatchService::pointerFile();
        if (!\is_file($path)) {
            return [];
        }
        $decoded = \json_decode((string)\file_get_contents($path), true);
        if (!\is_array($decoded)) {
            return [];
        }
        $globalEpoch = \max(0, (int)($decoded['epoch'] ?? 0));
        $map = \is_array($decoded['map'] ?? null) ? $decoded['map'] : [];
        $out = [];
        foreach ($map as $key => $row) {
            if (!\is_array($row)) {
                continue;
            }
            $themeId = (int)($row['theme_id'] ?? 0);
            if ($themeId < 1 && \is_string($key)) {
                $parts = \explode('|', $key);
                $themeId = (int)($parts[1] ?? 0);
            }
            if ($themeId < 1) {
                continue;
            }
            $batchId = \trim((string)($row['batch_id'] ?? ''));
            $epoch = \max(0, (int)($row['epoch'] ?? 0));
            if ($epoch < 1 && $globalEpoch > 0) {
                $epoch = $globalEpoch;
            }
            if ($batchId === '') {
                continue;
            }
            $out[(string)$themeId] = [
                'batch_id' => $batchId,
                'epoch' => $epoch,
            ];
        }
        \ksort($out);

        return $out;
    }
}