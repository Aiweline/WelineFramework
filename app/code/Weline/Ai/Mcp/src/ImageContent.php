<?php

declare(strict_types=1);

namespace LearningMcp;

/**
 * Local image → size-capped MCP image content.
 *
 * Hard caps exist because image bytes in the request body are what once blew the
 * gateway limit: longest edge is clamped, pixels are re-encoded to WebP (JPEG
 * fallback), and the
 * result must fit under a byte budget before it is ever handed to the model.
 */
final class ImageContent
{
    public const DEFAULT_MAX_DIMENSION = 1024;
    public const MAX_DIMENSION = 2048;
    public const DEFAULT_MAX_BYTES = 120_000;
    public const HARD_MAX_BYTES = 200_000;

    /** @var array<string,string> */
    public const ALLOWED_MIME = [
        'image/png' => 'png',
        'image/jpeg' => 'jpeg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /**
     * @return array{mimeType:string,data:string,width:int,height:int,byte_size:int,source_mime:string}
     */
    public static function prepare(
        string $path,
        int $maxDimension = self::DEFAULT_MAX_DIMENSION,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
    ): array {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('image_not_readable');
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new \RuntimeException('image_empty');
        }
        $info = @getimagesizefromstring($raw);
        if (!is_array($info) || !isset($info['mime'], $info[0], $info[1])) {
            throw new \RuntimeException('image_unsupported');
        }
        $sourceMime = strtolower((string) $info['mime']);
        if (!isset(self::ALLOWED_MIME[$sourceMime])) {
            throw new \RuntimeException('image_unsupported_mime');
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('gd_unavailable');
        }
        $image = @imagecreatefromstring($raw);
        if ($image === false) {
            throw new \RuntimeException('image_decode_failed');
        }

        $maxDimension = max(64, min($maxDimension, self::MAX_DIMENSION));
        $maxBytes = max(8_192, min($maxBytes, self::HARD_MAX_BYTES));
        $srcW = imagesx($image);
        $srcH = imagesy($image);
        $scale = min(1.0, $maxDimension / max($srcW, $srcH));
        $encoded = '';
        $outMime = 'image/jpeg';
        $webp = function_exists('imagewebp');
        $outW = $srcW;
        $outH = $srcH;

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $outW = max(1, (int) round($srcW * $scale));
            $outH = max(1, (int) round($srcH * $scale));
            $canvas = imagecreatetruecolor($outW, $outH);
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefilledrectangle($canvas, 0, 0, $outW, $outH, $white);
            imagecopyresampled($canvas, $image, 0, 0, 0, 0, $outW, $outH, $srcW, $srcH);
            for ($quality = 82; $quality >= 45; $quality -= 8) {
                $candidates = [];
                if ($webp) {
                    ob_start();
                    imagewebp($canvas, null, $quality);
                    $candidates['image/webp'] = (string) ob_get_clean();
                }
                ob_start();
                imagejpeg($canvas, null, $quality);
                $candidates['image/jpeg'] = (string) ob_get_clean();
                asort($candidates, SORT_NUMERIC);
                foreach ($candidates as $mime => $bytes) {
                    if (strlen($bytes) <= $maxBytes) {
                        $encoded = $bytes;
                        $outMime = $mime;
                        break 2;
                    }
                }
            }
            imagedestroy($canvas);
            $scale *= 0.82;
            if ($outW <= 1 || $outH <= 1) {
                break;
            }
        }
        imagedestroy($image);

        if ($encoded === '' || strlen($encoded) > $maxBytes) {
            throw new \RuntimeException('image_too_large');
        }

        return [
            'mimeType' => $outMime,
            'data' => base64_encode($encoded),
            'width' => $outW,
            'height' => $outH,
            'byte_size' => strlen($encoded),
            'source_mime' => $sourceMime,
        ];
    }
}
