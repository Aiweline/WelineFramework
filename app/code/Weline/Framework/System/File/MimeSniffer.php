<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\System\File;

/**
 * 魔数（magic bytes）MIME 嗅探器。
 *
 * fileinfo 扩展是「推荐」而非「必需」组件（部分宝塔/自编译 PHP 未编译它）：
 * finfo 类缺失时所有 MIME 检测会静默退化成 application/octet-stream，
 * 导致上传白名单全灭（2026-12-14 fcdcmotor 生产实测：媒体库上传全部
 * 「MIME 类型不允许」）。本类提供与 libmagic 常见输出对齐的魔数回退。
 *
 * 只覆盖框架白名单内的格式（{@see \Weline\MediaManager\Helper\MimeTypes}）；
 * 未识别一律 application/octet-stream——宁窄勿宽，判定权交还给扩展名白名单。
 */
final class MimeSniffer
{
    /**
     * 文件路径嗅探：读文件头 512 字节判定。
     */
    public static function sniffFile(string $path): string
    {
        try {
            $handle = @\fopen($path, 'rb');
            if (!\is_resource($handle)) {
                return 'application/octet-stream';
            }
            $head = (string)\fread($handle, 512);
            \fclose($handle);
        } catch (\Throwable) {
            return 'application/octet-stream';
        }

        return self::sniffBytes($head);
    }

    /**
     * 字节串嗅探：只需文件头（>= 512 字节信息量最稳）。
     */
    public static function sniffBytes(string $bytes): string
    {
        $len = \strlen($bytes);
        if ($len < 4) {
            return 'application/octet-stream';
        }

        // ---------- 图片族 ----------
        if (\str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (\str_starts_with($bytes, "\x89PNG\x0D\x0A\x1A\x0A")) {
            return 'image/png';
        }
        if (\str_starts_with($bytes, 'GIF87a') || \str_starts_with($bytes, 'GIF89a')) {
            return 'image/gif';
        }
        if ($len >= 12 && \substr($bytes, 0, 4) === 'RIFF' && \substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (\str_starts_with($bytes, 'BM')) {
            return 'image/bmp';
        }
        if (\str_starts_with($bytes, "\x00\x00\x01\x00")) {
            return 'image/x-icon';
        }
        if (\str_starts_with($bytes, "II\x2A\x00") || \str_starts_with($bytes, "MM\x00\x2A")) {
            return 'image/tiff';
        }
        // ISO-BMFF 容器（ftyp 盒）：avif/mp4/mov/m4a 家族，按 major brand 区分
        if ($len >= 12 && \substr($bytes, 4, 4) === 'ftyp') {
            $brand = \substr($bytes, 8, 4);
            if ($brand === 'avif' || $brand === 'avis') {
                return 'image/avif';
            }
            if ($brand === 'qt  ') {
                return 'video/quicktime';
            }
            if ($brand === 'M4A ' || $brand === 'M4B ') {
                return 'audio/mp4';
            }
            // isom/mp41/mp42/mmp4/M4V 等一律按 video/mp4（与 libmagic 常见输出一致）
            return 'video/mp4';
        }

        // ---------- 文档/压缩族 ----------
        if (\str_starts_with($bytes, '%PDF')) {
            return 'application/pdf';
        }
        if (\str_starts_with($bytes, "PK\x03\x04") || \str_starts_with($bytes, "PK\x05\x06")) {
            // docx/xlsx/pptx 无法从魔数区分（同为 zip 容器），统一 application/zip——
            // 与 libmagic 的部分环境输出一致；扩展名白名单本就放行该映射
            return 'application/zip';
        }
        if (\str_starts_with($bytes, "\x1F\x8B")) {
            return 'application/gzip';
        }
        if (\str_starts_with($bytes, "Rar!\x1A\x07")) {
            return 'application/vnd.rar';
        }
        if (\str_starts_with($bytes, "7z\xBC\xAF\x27\x1C")) {
            return 'application/x-7z-compressed';
        }
        if ($len > 262 && \substr($bytes, 257, 5) === 'ustar') {
            return 'application/x-tar';
        }

        // ---------- 音视频族 ----------
        if (\str_starts_with($bytes, 'ID3')
            || ($len >= 2 && $bytes[0] === "\xFF" && (\ord($bytes[1]) & 0xE0) === 0xE0)
        ) {
            // ID3 标签头 或 MPEG 音频帧同步（0xFFEx）——与 libmagic 同口径
            return 'audio/mpeg';
        }
        if ($len >= 12 && \substr($bytes, 0, 4) === 'RIFF' && \substr($bytes, 8, 4) === 'WAVE') {
            return 'audio/wav';
        }
        if ($len >= 12 && \substr($bytes, 0, 4) === 'RIFF' && \substr($bytes, 8, 4) === 'AVI ') {
            return 'video/x-msvideo';
        }
        if (\str_starts_with($bytes, 'OggS')) {
            return 'application/ogg';
        }
        if (\str_starts_with($bytes, 'fLaC')) {
            return 'audio/flac';
        }
        if (\str_starts_with($bytes, "\x1A\x45\xDF\xA3")) {
            // EBML 头：webm 与 mkv 同容器，魔数不可分——按 webm（白名单更宽的一端）
            return 'video/webm';
        }
        if (\str_starts_with($bytes, "\x30\x26\xB2\x75\x8E\x66\xCF\x11")) {
            return 'video/x-ms-asf';
        }
        if (\str_starts_with($bytes, 'FLV')) {
            return 'video/x-flv';
        }

        // ---------- 字体族 ----------
        if (\str_starts_with($bytes, 'wOFF')) {
            return 'font/woff';
        }
        if (\str_starts_with($bytes, 'wOF2')) {
            return 'font/woff2';
        }
        if (\str_starts_with($bytes, 'OTTO')) {
            return 'font/otf';
        }
        if (\str_starts_with($bytes, "\x00\x01\x00\x00")) {
            return 'font/ttf';
        }

        // ---------- 纯文本兜底 ----------
        // UTF-8/ASCII 可打印比例足够高时按 text/plain（与 libmagic 近似），
        // 让 txt/csv/json 等文本上传在无 fileinfo 环境也能过 MIME 白名单。
        if (self::looksLikeText($bytes)) {
            return 'text/plain';
        }

        return 'application/octet-stream';
    }

    /**
     * 粗判文本：无 NUL 字节且控制字符占比极低。
     */
    private static function looksLikeText(string $bytes): bool
    {
        $len = \strlen($bytes);
        if ($len === 0 || \str_contains($bytes, "\x00")) {
            return false;
        }
        $sample = \substr($bytes, 0, 512);
        $sampleLen = \strlen($sample);
        $control = 0;
        for ($i = 0; $i < $sampleLen; $i++) {
            $ord = \ord($sample[$i]);
            // 允许的空白控制符：\t \n \r 以及 CSI 之前的可打印范围
            if ($ord < 0x20 && !\in_array($ord, [0x09, 0x0A, 0x0D], true)) {
                $control++;
            }
        }

        return $control === 0;
    }
}
