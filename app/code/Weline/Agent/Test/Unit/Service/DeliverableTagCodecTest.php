<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\DeliverableTagCodec;

/**
 * 交付物标签编解码纯函数测试（无 DB）：
 * 字符串/对象输入归一、严重程度白名单、去重合并、JSON 往返、已发布标签识别。
 */
final class DeliverableTagCodecTest extends TestCase
{
    public function testNormalizeStringList(): void
    {
        $tags = DeliverableTagCodec::normalize('已发布, 待复核、发布部分');
        $this->assertSame([
            ['label' => '已发布', 'severity' => 'info'],
            ['label' => '待复核', 'severity' => 'info'],
            ['label' => '发布部分', 'severity' => 'info'],
        ], $tags);
    }

    public function testNormalizeObjectListAndInvalidSeverityFallsBackToInfo(): void
    {
        $tags = DeliverableTagCodec::normalize([
            ['label' => '发布失败', 'severity' => 'CRITICAL'],
            ['label' => '渠道缺失', 'severity' => 'nonsense'],
            ['name' => '已发布'],
        ]);
        $this->assertSame([
            ['label' => '发布失败', 'severity' => 'critical'],
            ['label' => '渠道缺失', 'severity' => 'info'],
            ['label' => '已发布', 'severity' => 'info'],
        ], $tags);
    }

    public function testNormalizeSingleObject(): void
    {
        $tags = DeliverableTagCodec::normalize(['label' => '已发布', 'severity' => 'info']);
        $this->assertSame([['label' => '已发布', 'severity' => 'info']], $tags);
    }

    public function testDuplicateLabelLastSeverityWins(): void
    {
        $tags = DeliverableTagCodec::normalize([
            ['label' => '发布失败', 'severity' => 'medium'],
            ['label' => '发布失败', 'severity' => 'critical'],
        ]);
        $this->assertSame([['label' => '发布失败', 'severity' => 'critical']], $tags);
    }

    public function testMergeKeepsExistingOrderAndOverridesSeverity(): void
    {
        $merged = DeliverableTagCodec::merge(
            [['label' => '已发布', 'severity' => 'info'], ['label' => 'YouTube', 'severity' => 'info']],
            [['label' => 'YouTube', 'severity' => 'high'], ['label' => 'TikTok', 'severity' => 'info']]
        );
        $this->assertSame([
            ['label' => '已发布', 'severity' => 'info'],
            ['label' => 'YouTube', 'severity' => 'high'],
            ['label' => 'TikTok', 'severity' => 'info'],
        ], $merged);
    }

    public function testMaxTagsAndLabelTruncation(): void
    {
        $raw = [];
        for ($i = 1; $i <= 20; $i++) {
            $raw[] = '标签' . $i;
        }
        $tags = DeliverableTagCodec::normalize($raw);
        $this->assertCount(DeliverableTagCodec::MAX_TAGS, $tags);
        $this->assertSame('标签1', $tags[0]['label']);

        $long = DeliverableTagCodec::normalize([str_repeat('长', 80)]);
        $this->assertSame(DeliverableTagCodec::MAX_LABEL_LENGTH, mb_strlen($long[0]['label']));
    }

    public function testEncodeDecodeRoundTripUnicode(): void
    {
        $tags = [
            ['label' => '已发布', 'severity' => 'info'],
            ['label' => '发布失败:Instagram', 'severity' => 'critical'],
        ];
        $encoded = DeliverableTagCodec::encode($tags);
        $this->assertStringContainsString('已发布', $encoded);
        $this->assertSame($tags, DeliverableTagCodec::decode($encoded));
    }

    public function testDecodeInvalidJsonDoesNotThrow(): void
    {
        $this->assertSame([], DeliverableTagCodec::decode('{not-json'));
        $this->assertSame([], DeliverableTagCodec::decode(''));
        $this->assertSame([], DeliverableTagCodec::decode(null));
    }

    public function testHasLabelIsCaseInsensitive(): void
    {
        $tags = [['label' => 'YouTube', 'severity' => 'info']];
        $this->assertTrue(DeliverableTagCodec::hasLabel($tags, 'youtube'));
        $this->assertFalse(DeliverableTagCodec::hasLabel($tags, 'TikTok'));
    }

    public function testExclusivePublishStateKeepsLastWritten(): void
    {
        // 待发布 → 已发布：不能同时挂两个状态标签
        $merged = DeliverableTagCodec::merge(
            [['label' => '待发布', 'severity' => 'medium'], ['label' => 'YouTube', 'severity' => 'info']],
            [['label' => '已发布', 'severity' => 'info']]
        );
        $this->assertSame([
            ['label' => 'YouTube', 'severity' => 'info'],
            ['label' => '已发布', 'severity' => 'info'],
        ], $merged);

        // 再追加渠道失败标签不影响已发布状态
        $merged2 = DeliverableTagCodec::merge($merged, [['label' => '发布失败:TikTok', 'severity' => 'high']]);
        $this->assertSame('已发布', $merged2[1]['label']);
        $this->assertCount(3, $merged2);
    }

    public function testEncodePrunesExclusiveStates(): void
    {
        $encoded = DeliverableTagCodec::encode([
            ['label' => '待发布', 'severity' => 'medium'],
            ['label' => '发布部分', 'severity' => 'medium'],
        ]);
        $this->assertSame([['label' => '发布部分', 'severity' => 'medium']], DeliverableTagCodec::decode($encoded));
    }

    public function testSeverityLabelAndColor(): void
    {
        $this->assertSame('严重', DeliverableTagCodec::severityLabel('critical'));
        $this->assertSame('#d93025', DeliverableTagCodec::severityColor('critical'));
        $this->assertSame('提示', DeliverableTagCodec::severityLabel('unknown'));
        $this->assertSame('#5f6368', DeliverableTagCodec::severityColor('unknown'));
    }
}
