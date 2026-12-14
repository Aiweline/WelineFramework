<?php
declare(strict_types=1);

namespace Weline\Agent\Service\Detached;

/**
 * 脱壳协议 v1 编解码（纯逻辑，无 IO）
 *
 * 帧 = {"f":"帧名","s":序号,"d":{载荷}}；方向由帧名决定（worker→server / server→worker）。
 * 规则：未知帧拒绝；必填字段缺失拒绝；hello 协议版本不匹配拒绝；序号单调递增。
 */
final class DetachedProtocol
{
    public const VERSION = '1';
    public const DIR_W2S = 'w2s';
    public const DIR_S2W = 's2w';

    /** 帧定义：方向 + 必填载荷字段 */
    public const FRAMES = [
        'hello' => ['dir' => self::DIR_W2S, 'required' => ['proto', 'worker_id']],
        'hello.ok' => ['dir' => self::DIR_S2W, 'required' => ['session_token', 'server_time']],
        'attach' => ['dir' => self::DIR_W2S, 'required' => ['session_id']],
        'context' => ['dir' => self::DIR_S2W, 'required' => []],
        'turn.start' => ['dir' => self::DIR_W2S, 'required' => ['turn_id', 'input']],
        'model.delta' => ['dir' => self::DIR_W2S, 'required' => ['turn_id', 'seq']],
        'model.done' => ['dir' => self::DIR_W2S, 'required' => ['turn_id']],
        'tool.call' => ['dir' => self::DIR_W2S, 'required' => ['turn_id', 'call_id', 'tool']],
        'tool.result' => ['dir' => self::DIR_S2W, 'required' => ['call_id', 'ok']],
        'checkpoint' => ['dir' => self::DIR_W2S, 'required' => ['turn_id', 'seq']],
        'control' => ['dir' => self::DIR_S2W, 'required' => ['action']],
        'work.request' => ['dir' => self::DIR_W2S, 'required' => []],
        'turn.done' => ['dir' => self::DIR_W2S, 'required' => ['turn_id']],
        'turn.fail' => ['dir' => self::DIR_W2S, 'required' => ['turn_id', 'error']],
        'lease.renew' => ['dir' => self::DIR_W2S, 'required' => ['lease_id', 'nonce']],
        'lease.renewed' => ['dir' => self::DIR_S2W, 'required' => ['lease_id', 'expires_at']],
        'error' => ['dir' => self::DIR_S2W, 'required' => ['code']],
    ];

    public static function encode(string $frame, array $payload, int $seq = 0): string
    {
        self::validatePayload($frame, $payload);
        return (string)json_encode(
            ['f' => $frame, 's' => max(0, $seq), 'd' => $payload],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * @return array{f:string,s:int,d:array<string,mixed>}
     * @throws \InvalidArgumentException 非法 JSON / 未知帧 / 缺必填字段 / 版本不匹配
     */
    public static function decode(string $raw): array
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException(__('帧不是合法 JSON'));
        }
        $frame = (string)($data['f'] ?? '');
        $payload = is_array($data['d'] ?? null) ? $data['d'] : [];
        self::validatePayload($frame, $payload);
        return ['f' => $frame, 's' => (int)($data['s'] ?? 0), 'd' => $payload];
    }

    public static function isKnown(string $frame): bool
    {
        return isset(self::FRAMES[$frame]);
    }

    public static function directionOf(string $frame): ?string
    {
        return self::FRAMES[$frame]['dir'] ?? null;
    }

    public static function assertFrame(string $frame): void
    {
        if (!self::isKnown($frame)) {
            throw new \InvalidArgumentException(__('未知帧：%{1}', [$frame]));
        }
    }

    public static function validatePayload(string $frame, array $payload): void
    {
        self::assertFrame($frame);
        foreach (self::FRAMES[$frame]['required'] as $field) {
            if (!array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
                throw new \InvalidArgumentException(__('帧 %{1} 缺少必填字段：%{2}', [$frame, $field]));
            }
        }
        if ($frame === 'hello' && (string)($payload['proto'] ?? '') !== self::VERSION) {
            throw new \InvalidArgumentException(__('协议版本不匹配：%{1}', [(string)($payload['proto'] ?? '')]));
        }
    }

    /** 序号必须严格递增（防重放/乱序）。 */
    public static function isNextSeq(int $lastSeq, int $seq): bool
    {
        return $seq > $lastSeq;
    }
}
