<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Skill;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Skill\HttpSkill;

/**
 * BUG-263：http.request 命中本地文件路径必须是矫正性错误而非裸「Invalid URL」。
 * 生产实证（file:// 簇 3 例跨会话，最新 2026-12-01 22:29）模型把 spills/项目资产
 * 等本地路径本能喂给 http.request，零出路换拼法空转。契约：
 * ①错误而非吞没成功；②文案指明 filesystem.read 是正确动作；
 * ③file:// 与裸绝对路径两形态都拦截；④非 http(s) 协议（ftp 等）也给矫正；
 * ⑤合法 http/https URL 不被误伤（走到网络层而非提前拒绝）。
 */
class HttpLocalPathCorrectiveTest extends TestCase
{
    private function invokeExecute(string $url): \Weline\Agent\Service\SkillResult
    {
        $skill = (new \ReflectionClass(HttpSkill::class))->newInstanceWithoutConstructor();
        $context = (new \ReflectionClass(SkillContext::class))->newInstanceWithoutConstructor();
        return $skill->execute(['url' => $url], $context);
    }

    public function testFileSchemeRejectedWithCorrectiveMessage(): void
    {
        $result = $this->invokeExecute('file:///Users/weline/dev/agent-work/pj_x/artifacts/spill/result.txt');
        self::assertFalse($result->isSuccess(), 'file:// 必须失败而非吞没');
        $message = (string)$result->error;
        self::assertStringContainsString('filesystem.read', $message, '文案必须指明正确动作');
        self::assertStringContainsString('本地', $message, '文案必须点明本地路径语义');
        self::assertStringNotContainsString('Invalid URL', $message, '不得退化回裸故障文案');
    }

    public function testBareAbsolutePathRejected(): void
    {
        $result = $this->invokeExecute('/Users/weline/Project/Official/框架/dev/agent-work/pj_hanfu/assets/video.mp4');
        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('filesystem.read', (string)$result->error);
    }

    public function testWindowsStylePathRejected(): void
    {
        $result = $this->invokeExecute('C:\\Users\\demo\\file.txt');
        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('filesystem.read', (string)$result->error);
    }

    public function testNonHttpSchemeRejectedWithSchemeNamed(): void
    {
        $result = $this->invokeExecute('ftp://example.com/file.txt');
        self::assertFalse($result->isSuccess());
        $message = (string)$result->error;
        self::assertStringContainsString('ftp://', $message, '文案必须点名被拒绝的协议');
        self::assertStringContainsString('filesystem.read', $message);
    }

    public function testMalformedUrlStillRejectedButWithGuidance(): void
    {
        // 畸形 URL（非本地路径、非合法协议形态）仍拒绝，但文案带 filesystem.read 指引
        $result = $this->invokeExecute('http://');
        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('filesystem.read', (string)$result->error);
    }

    public function testValidHttpUrlNotRejectedEarly(): void
    {
        // 合法 URL 不得在矫正闸被误杀——要么走到网络层失败（cURL/DNS），要么成功；
        // 关键是否定断言：错误文案不含「本地路径」矫正语（那是 file/path 专属）
        $result = $this->invokeExecute('https://nonexistent-host-invalid.example.com/x');
        $message = (string)($result->error ?? '');
        self::assertStringNotContainsString('是本地路径', $message, '合法 http URL 不得被误判为本地路径');
    }
}
