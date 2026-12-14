<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\System\File;

use Weline\Framework\Test\TestCore;

/**
 * 魔数嗅探器单测：保障 fileinfo 缺失环境下的 MIME 判定与 libmagic 常见输出对齐。
 */
class MimeSnifferTest extends TestCore
{
    public function testJpeg(): void
    {
        self::assertSame('image/jpeg', MimeSniffer::sniffBytes("\xFF\xD8\xFF\xE0" . str_repeat("\x00", 100)));
    }

    public function testPng(): void
    {
        self::assertSame('image/png', MimeSniffer::sniffBytes("\x89PNG\x0D\x0A\x1A\x0A" . str_repeat("\x00", 100)));
    }

    public function testGif(): void
    {
        self::assertSame('image/gif', MimeSniffer::sniffBytes('GIF89a' . str_repeat("\x00", 100)));
    }

    public function testWebp(): void
    {
        // RIFF....WEBPVP8 标准 webp 头
        $head = 'RIFF' . pack('V', 100) . 'WEBP' . 'VP8 ' . str_repeat("\x00", 80);
        self::assertSame('image/webp', MimeSniffer::sniffBytes($head));
    }

    public function testBmp(): void
    {
        self::assertSame('image/bmp', MimeSniffer::sniffBytes('BM' . str_repeat("\x00", 100)));
    }

    public function testMp4ByFtyp(): void
    {
        $head = pack('V', 24) . 'ftyp' . 'isom' . str_repeat("\x00", 100);
        self::assertSame('video/mp4', MimeSniffer::sniffBytes($head));
    }

    public function testM4aByFtyp(): void
    {
        $head = pack('V', 24) . 'ftyp' . 'M4A ' . str_repeat("\x00", 100);
        self::assertSame('audio/mp4', MimeSniffer::sniffBytes($head));
    }

    public function testMovByFtyp(): void
    {
        $head = pack('V', 24) . 'ftyp' . 'qt  ' . str_repeat("\x00", 100);
        self::assertSame('video/quicktime', MimeSniffer::sniffBytes($head));
    }

    public function testPdf(): void
    {
        self::assertSame('application/pdf', MimeSniffer::sniffBytes('%PDF-1.7' . str_repeat("\x00", 100)));
    }

    public function testZip(): void
    {
        self::assertSame('application/zip', MimeSniffer::sniffBytes("PK\x03\x04" . str_repeat("\x00", 100)));
    }

    public function testMp3Id3(): void
    {
        self::assertSame('audio/mpeg', MimeSniffer::sniffBytes('ID3' . str_repeat("\x00", 100)));
    }

    public function testMp3FrameSync(): void
    {
        self::assertSame('audio/mpeg', MimeSniffer::sniffBytes("\xFF\xFB" . str_repeat("\x90", 100)));
    }

    public function testWav(): void
    {
        $head = 'RIFF' . pack('V', 100) . 'WAVE' . str_repeat("\x00", 80);
        self::assertSame('audio/wav', MimeSniffer::sniffBytes($head));
    }

    public function testFlac(): void
    {
        self::assertSame('audio/flac', MimeSniffer::sniffBytes('fLaC' . str_repeat("\x00", 100)));
    }

    public function testWebmEbml(): void
    {
        self::assertSame('video/webm', MimeSniffer::sniffBytes("\x1A\x45\xDF\xA3" . str_repeat("\x00", 100)));
    }

    public function testWoff(): void
    {
        self::assertSame('font/woff', MimeSniffer::sniffBytes('wOFF' . str_repeat("\x00", 100)));
    }

    public function testWoff2(): void
    {
        self::assertSame('font/woff2', MimeSniffer::sniffBytes('wOF2' . str_repeat("\x00", 100)));
    }

    public function testPlainText(): void
    {
        self::assertSame('text/plain', MimeSniffer::sniffBytes("hello world\nthis is plain text\n"));
    }

    public function testBinaryUnknown(): void
    {
        self::assertSame('application/octet-stream', MimeSniffer::sniffBytes("\x00\x01\x02\x03\x04\x05\x06\x07\x08" . str_repeat("\x99", 100)));
    }

    public function testTooShort(): void
    {
        self::assertSame('application/octet-stream', MimeSniffer::sniffBytes('ab'));
    }

    public function testSniffFileOnTempFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mime-sniff-');
        file_put_contents($tmp, "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 100));
        self::assertSame('image/jpeg', MimeSniffer::sniffFile($tmp));
        unlink($tmp);
    }

    public function testSniffFileMissing(): void
    {
        self::assertSame('application/octet-stream', MimeSniffer::sniffFile('/nonexistent-path/no-such-file.bin'));
    }
}
