<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service\Detached;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\Detached\DetachedProtocol;

/**
 * 脱壳协议 v1：编解码、必填字段、版本、方向、序号（纯逻辑）
 */
final class DetachedProtocolTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $raw = DetachedProtocol::encode('tool.call', ['turn_id' => 't1', 'call_id' => 'c1', 'tool' => 'org.route'], 7);
        $frame = DetachedProtocol::decode($raw);
        self::assertSame('tool.call', $frame['f']);
        self::assertSame(7, $frame['s']);
        self::assertSame('org.route', $frame['d']['tool']);
    }

    public function testUnknownFrameRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DetachedProtocol::decode('{"f":"evil.frame","s":1,"d":{}}');
    }

    public function testMissingRequiredFieldRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DetachedProtocol::encode('tool.call', ['turn_id' => 't1', 'tool' => 'org.route']);
    }

    public function testHelloVersionMismatchRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DetachedProtocol::decode('{"f":"hello","s":1,"d":{"proto":"999","worker_id":"w1"}}');
    }

    public function testHelloValid(): void
    {
        $frame = DetachedProtocol::decode(DetachedProtocol::encode('hello', ['proto' => DetachedProtocol::VERSION, 'worker_id' => 'w1']));
        self::assertSame('hello', $frame['f']);
    }

    public function testDirections(): void
    {
        self::assertSame(DetachedProtocol::DIR_W2S, DetachedProtocol::directionOf('tool.call'));
        self::assertSame(DetachedProtocol::DIR_S2W, DetachedProtocol::directionOf('tool.result'));
        self::assertNull(DetachedProtocol::directionOf('nope'));
    }

    public function testSeqMustIncrease(): void
    {
        self::assertTrue(DetachedProtocol::isNextSeq(1, 2));
        self::assertFalse(DetachedProtocol::isNextSeq(2, 2));
        self::assertFalse(DetachedProtocol::isNextSeq(2, 1));
    }

    public function testInvalidJsonRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DetachedProtocol::decode('not-json');
    }

    // ---- v1.1 扩展帧 ----

    public function testWorkRequestRoundTrip(): void
    {
        $frame = DetachedProtocol::decode(DetachedProtocol::encode('work.request', [], 3));
        self::assertSame('work.request', $frame['f']);
        self::assertSame(3, $frame['s']);
        self::assertSame([], $frame['d']);
    }

    public function testWorkRequestDirectionIsWorkerToServer(): void
    {
        self::assertSame(DetachedProtocol::DIR_W2S, DetachedProtocol::directionOf('work.request'));
    }

    public function testTurnDoneDirectionIsWorkerToServer(): void
    {
        self::assertSame(DetachedProtocol::DIR_W2S, DetachedProtocol::directionOf('turn.done'));
        self::assertSame(DetachedProtocol::DIR_W2S, DetachedProtocol::directionOf('attach'));
    }

    public function testTurnDoneRequiresTurnId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DetachedProtocol::encode('turn.done', []);
    }

    public function testAttachRequiresSessionId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DetachedProtocol::encode('attach', []);
    }

    public function testContextEmptyPayloadAllowed(): void
    {
        // context 帧无必填：服务端可空发（queue=empty 形态由业务层定义）
        $frame = DetachedProtocol::decode(DetachedProtocol::encode('context', ['queue' => 'empty']));
        self::assertSame('empty', $frame['d']['queue']);
    }
}
