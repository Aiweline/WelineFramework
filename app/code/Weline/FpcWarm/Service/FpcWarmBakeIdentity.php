<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * 协助烤包身份：登记时记下的 commit / theme_build_id 必须跟上目标站当前值。
 * 目标站主题或静态代次已经前进时，继续整包重传只会在 stage/activate 被拒，
 * 不能靠重试把旧页送上去。
 */
final class FpcWarmBakeIdentity
{
    public static function handshakeDrift(
        string $savedCommit,
        string $savedThemeBuildId,
        string $liveCommit,
        string $liveThemeBuildId
    ): bool {
        $savedCommit = \trim($savedCommit);
        $savedThemeBuildId = \trim($savedThemeBuildId);
        $liveCommit = \trim($liveCommit);
        $liveThemeBuildId = \trim($liveThemeBuildId);
        if ($liveCommit !== '' && $savedCommit !== '' && $liveCommit !== $savedCommit) {
            return true;
        }
        if ($liveThemeBuildId !== '' && $savedThemeBuildId !== '' && $liveThemeBuildId !== $savedThemeBuildId) {
            return true;
        }

        return false;
    }

    /**
     * 当前烤包（登记值或 warm-state 里的烘焙身份）是否已经离开目标站现场身份。
     */
    public static function bakeDrift(
        string $bakedCommit,
        string $bakedThemeBuildId,
        string $liveCommit,
        string $liveThemeBuildId
    ): bool {
        return self::handshakeDrift($bakedCommit, $bakedThemeBuildId, $liveCommit, $liveThemeBuildId);
    }

    /**
     * 目标站主题批次/epoch 已前进，但静态 theme_build_id 可能尚未换号。
     *
     * @param array<string,array{batch_id?:string,epoch?:int}> $liveEpochs status.theme_epochs
     */
    public static function themeBatchDrift(string $bakedThemeBatchesJson, array $liveEpochs): bool
    {
        $bakedThemeBatchesJson = \trim($bakedThemeBatchesJson);
        if ($bakedThemeBatchesJson === '' || $liveEpochs === []) {
            return false;
        }
        $baked = \json_decode($bakedThemeBatchesJson, true);
        if (!\is_array($baked) || $baked === []) {
            return false;
        }
        foreach ($baked as $themeId => $batch) {
            if ((int)$themeId < 1 || !\is_array($batch)) {
                continue;
            }
            $key = (string)(int)$themeId;
            $live = $liveEpochs[$key] ?? null;
            if (!\is_array($live)) {
                return true;
            }
            $bakedBatch = \trim((string)($batch['batch_id'] ?? ''));
            $liveBatch = \trim((string)($live['batch_id'] ?? ''));
            $bakedEpoch = \max(0, (int)($batch['epoch'] ?? 0));
            $liveEpoch = \max(0, (int)($live['epoch'] ?? 0));
            if ($bakedEpoch > 0 && $liveEpoch > 0) {
                // 同代：批次号必须一致（同 epoch 不同批次=又重编过，旧包已过期）。
                if ($bakedEpoch === $liveEpoch) {
                    if ($bakedBatch !== '' && $liveBatch !== '' && $bakedBatch !== $liveBatch) {
                        return true;
                    }
                    continue;
                }
                // 恰好领先一代：新批次随包上送，接收端 adoptThemeBatches 以 CAS 推进一代。
                // 其余偏差（落后 / 超前多代）stage 必拒，按漂移处理。
                if ($bakedEpoch === $liveEpoch + 1) {
                    continue;
                }

                return true;
            }
            if ($bakedBatch !== '' && $liveBatch !== '' && $bakedBatch !== $liveBatch) {
                return true;
            }
        }

        return false;
    }

    public static function isStalePushReason(string $reason): bool
    {
        $reason = \strtolower($reason);
        if ($reason === '') {
            return false;
        }
        // 输入摘要不一致或主题编译失败不是目标站世代前进：--fresh 重烤解决不了，
        // 再传同一包也只会继续被 stage 拒绝。
        if (\str_contains($reason, 'source_mismatch')) {
            return false;
        }
        if (\str_contains($reason, 'theme_compile_failed')
            && !\str_contains($reason, 'epoch_gap')
            && !\str_contains($reason, 'version_mismatch')
            && !\str_contains($reason, 'theme_epoch_mismatch')
        ) {
            return false;
        }
        foreach ([
            'theme_batch_mismatch',
            'version_mismatch',
            'epoch_gap',
            'identity_stale',
            'theme_epoch_mismatch',
        ] as $needle) {
            if (\str_contains($reason, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 目标站拒绝了这份烤包。再传同一包只会继续被 stage 拒绝。
     * `source_mismatch`：先对齐目标站主题源再 `--fresh`。
     * `package_mixed_theme_epochs`：同一包混了新旧 epoch，必须 `--fresh` 重烤。
     */
    public static function isRejectedPackReason(string $reason): bool
    {
        $reason = \strtolower($reason);
        if ($reason === '') {
            return false;
        }

        return \str_contains($reason, 'source_mismatch')
            || \str_contains($reason, 'package_mixed_theme_epochs');
    }
}
