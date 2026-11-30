<?php
declare(strict_types=1);

namespace Weline\Theme\Service\LayoutEntity;

/**
 * Persists expected injection fingerprint after a successful async solidify.
 *
 * D-FW-25-D1（2026-12-01）：stamp 增记 bake_outcome。闸门的 derived_missing 抑制
 * 本意是「null-intent 槽位（设计无产出）bake 完成后不再重入队」，但旧语义把
 * 「以当前 fp 完成过 bake」当成「缺失合法」——null-intent 缺失（合法）与
 * 产出丢失/从未写出/purge 抹除（不合法）在 stamp 上不可区分，intent-bearing
 * 槽位产出丢失后会被永久抑制、固化层静默丢失且零告警（诊断件
 * dev/team/hanfu-redesign/evidence/dfw25-stamp-shield-diagnosis-20261130.md §五）。
 * 修复：抑制只能依据 outcome=null_intent；无 outcome 字段的存量 stamp 一律视为
 * baked（保守）——抑制自动失效，存量缺失槽位获得一次自愈重 bake，
 * 成功后的新 stamp 携带真实 outcome 使系统收敛（自带迁移路径，零运维动作）。
 */
final class ThemeLayoutEntitySolidifyStampStore
{
    /** Bake 产出实体文件（含字节级 skip 前的重写场景）。 */
    public const OUTCOME_BAKED = 'baked';
    /** 槽位设计性无产出（无编辑器意图/无注入/无 design override/无节点）——唯一合法的抑制依据。 */
    public const OUTCOME_NULL_INTENT = 'null_intent';
    /** 重建字节与现存逐字节相同（BatchPublisher skip）——产出在场且新鲜。 */
    public const OUTCOME_SKIPPED_IDENTICAL = 'skipped_identical';

    public function __construct(
        private readonly ThemeLayoutEntityPaths $paths,
    ) {
    }

    public function read(ThemeLayoutEntitySolidifySerialKey $key): ?string
    {
        $data = $this->readPayload($key);
        if ($data === null) {
            return null;
        }
        $fp = trim((string)($data['injection_fingerprint'] ?? ''));

        return $fp !== '' ? $fp : null;
    }

    /**
     * Full stamp payload for suppression/circuit decisions. Hot-path reads should
     * prefer {@see read()} — the payload parse is identical, but callers that only
     * need the fingerprint must not grow outcome-coupling by accident.
     *
     * @return array<string, mixed>|null
     */
    public function readPayload(ThemeLayoutEntitySolidifySerialKey $key): ?array
    {
        $path = $this->pathFor($key);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Suppression legitimacy verdict: true only when this stamp testifies the slot
     * is DESIGNED to have no output (null-intent bake). Missing outcome (legacy
     * stamps written before D-FW-25-D1) is conservative `baked` — never suppresses,
     * so a slot whose output is missing gets exactly one self-healing rebake.
     *
     * @param array<string, mixed>|null $payload
     */
    public static function payloadIsNullIntent(?array $payload): bool
    {
        if (!is_array($payload)) {
            return false;
        }

        return (string)($payload['bake_outcome'] ?? '') === self::OUTCOME_NULL_INTENT;
    }

    /**
     * @param array{bake_outcome?:string,output_path?:string,baked_version_id?:int,baked_content_revision?:int} $meta
     */
    public function write(ThemeLayoutEntitySolidifySerialKey $key, string $injectionFingerprint, array $meta = []): void
    {
        $fp = trim($injectionFingerprint);
        if ($fp === '') {
            return;
        }
        $outcome = (string)($meta['bake_outcome'] ?? '');
        if (!in_array($outcome, [self::OUTCOME_BAKED, self::OUTCOME_NULL_INTENT, self::OUTCOME_SKIPPED_IDENTICAL], true)) {
            // 无 outcome 写入=退回 outcome-blind 旧语义（闸门按 baked 保守解读），
            // 新写入必须三态齐全——缺省按 baked 计而不是拒绝写，保持 stamp 可用性优先。
            $outcome = self::OUTCOME_BAKED;
        }
        $path = $this->pathFor($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('theme_layout_solidify_stamp_dir_failed');
        }
        $payload = json_encode([
            'injection_fingerprint' => $fp,
            'serial_key' => $key->toString(),
            'written_at' => gmdate('c'),
            'bake_outcome' => $outcome,
            'output_path' => (string)($meta['output_path'] ?? ''),
            'baked_version_id' => (int)($meta['baked_version_id'] ?? 0),
            'baked_content_revision' => (int)($meta['baked_content_revision'] ?? 0),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $payload) === false) {
            throw new \RuntimeException('theme_layout_solidify_stamp_write_failed');
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('theme_layout_solidify_stamp_rename_failed');
        }
    }

    private function pathFor(ThemeLayoutEntitySolidifySerialKey $key): string
    {
        return rtrim($this->paths->stateRoot(), '/\\')
            . DIRECTORY_SEPARATOR . (string)$key->themeId
            . DIRECTORY_SEPARATOR . '.solidify-stamps'
            . DIRECTORY_SEPARATOR . $key->slotHash() . '.json';
    }
}
