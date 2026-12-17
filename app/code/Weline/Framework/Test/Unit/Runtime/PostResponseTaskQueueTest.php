<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Runtime\PostResponseTaskQueue;

final class PostResponseTaskQueueTest extends TestCase
{
    private array $originalServer = [];
    private array $originalGet = [];
    private array $originalPost = [];
    private array $originalCookie = [];
    private array $originalFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        // drain() finalizes a request and detaches superglobals; a unit test must
        // put the process globals back for the next test file.
        $this->originalServer = \is_array($_SERVER ?? null) ? $_SERVER : [];
        $this->originalGet = \is_array($_GET ?? null) ? $_GET : [];
        $this->originalPost = \is_array($_POST ?? null) ? $_POST : [];
        $this->originalCookie = \is_array($_COOKIE ?? null) ? $_COOKIE : [];
        $this->originalFiles = \is_array($_FILES ?? null) ? $_FILES : [];
    }

    protected function tearDown(): void
    {
        while (PostResponseTaskQueue::pendingCount() > 0) {
            PostResponseTaskQueue::drain(100.0, 1000);
        }

        $_SERVER = $this->originalServer;
        $_GET = $this->originalGet;
        $_POST = $this->originalPost;
        $_COOKIE = $this->originalCookie;
        $_FILES = $this->originalFiles;

        parent::tearDown();
    }

    public function testDrainCanLimitTasksPerCall(): void
    {
        $processed = [];
        $drainingObserved = false;

        PostResponseTaskQueue::enqueue('unit-a', static function () use (&$processed, &$drainingObserved): void {
            $processed[] = 'a';
            $drainingObserved = PostResponseTaskQueue::isDraining();
        });
        PostResponseTaskQueue::enqueue('unit-b', static function () use (&$processed): void {
            $processed[] = 'b';
        });
        PostResponseTaskQueue::enqueue('unit-c', static function () use (&$processed): void {
            $processed[] = 'c';
        });

        self::assertSame(1, PostResponseTaskQueue::drain(100.0, 1));
        self::assertSame(['a'], $processed);
        self::assertTrue($drainingObserved);
        self::assertFalse(PostResponseTaskQueue::isDraining());
        self::assertSame(2, PostResponseTaskQueue::pendingCount());

        self::assertSame(2, PostResponseTaskQueue::drain(100.0, 10));
        self::assertSame(['a', 'b', 'c'], $processed);
        self::assertSame(0, PostResponseTaskQueue::pendingCount());
    }

    public function testDrainLeavesIdleGraceTasksUntilReady(): void
    {
        $processed = false;
        PostResponseTaskQueue::enqueue('delayed', static function () use (&$processed): void {
            $processed = true;
        }, \microtime(true) + 0.02);

        self::assertSame(0, PostResponseTaskQueue::drain(100.0, 10));
        self::assertFalse($processed);
        self::assertSame(1, PostResponseTaskQueue::pendingCount());

        \usleep(30000);
        self::assertSame(1, PostResponseTaskQueue::drain(100.0, 10));
        self::assertTrue($processed);
    }

    public function testDrainClearsParserRequestStaticsAfterTask(): void
    {
        // drain 在 worker 主循环（无 fiber）跑：任务内的 URL 解析落在 live statics
        // 上，cleanup 必须清掉，否则上一请求的语/币滞留到下一请求重建之前
        // （locale 篡位事故 R4 通路）。
        PostResponseTaskQueue::enqueue('parser-polluter', static function (): void {
            \Weline\Framework\Http\Url::$parserServer = [
                'WELINE_USER_LANG' => 'ar_SA',
                'WELINE_USER_CURRENCY' => 'USD',
                'WELINE_WEBSITE_ID' => '7',
            ];
        });

        PostResponseTaskQueue::drain(100.0, 10);

        self::assertSame([], \Weline\Framework\Http\Url::$parserServer);
    }
}
