<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\I18n\Service\TranslationCollector;

/**
 * R4（2026-12-04，汉服战役 P0-B 深挖）：WidgetI18n::label/html/prefetchLabels
 * 字面量采集缺陷的行为钉。
 *
 * 生产实证链：checkout-delivery-context widget `WidgetI18n::label('国家/地区')`
 * 是 checkout 国家选择器 label 的唯一 frontend 使用点，但采集器正则只覆盖
 * <lang>/@lang/__() —— `国家/地区` 全仓仅 backend（Shipping 禁运表单）证据在册
 * → backend 袋钉死 → 全 locale 店面 widget 裸出中文。跨验证：全仓 179 个
 * frontend WidgetI18n 键中 135 个靠其他证据幸存 shared，7 个纯 backend 钉死。
 *
 * 本契约钉三种字面量形态：
 * 1) WidgetI18n::label('键') / ::label('键', '默认')
 * 2) WidgetI18n::prefetchLabels(['键1','键2']) 数组字面量
 * 3) WidgetI18n::html('键')
 * 反例：变量/表达式参数（$var、$this->getData()）不可静态采集，不得产生键。
 */
final class TranslationCollectorWidgetI18nContractTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/weline-i18n-widgeti18n-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testLabelLiteralCollected(): void
    {
        $phtml = <<<'PHTML'
        <?php
        use Weline\Theme\Helper\WidgetI18n;
        echo WidgetI18n::label('国家/地区');
        echo WidgetI18n::label('', '配送至');
        PHTML;
        file_put_contents($this->dir . '/sample.phtml', $phtml);

        $words = (new TranslationCollector())->collect($this->dir, 'Demo_Module');
        self::assertArrayHasKey('国家/地区', $words, 'WidgetI18n::label 字面量必须入词');
    }

    public function testPrefetchLabelsArrayLiteralsCollected(): void
    {
        $phtml = <<<'PHTML'
        <?php
        WidgetI18n::prefetchLabels([
            '我要推广',
            '分销面板',
            '进入分销中心需要登录。',
        ]);
        PHTML;
        file_put_contents($this->dir . '/prefetch.phtml', $phtml);

        $words = (new TranslationCollector())->collect($this->dir, 'Demo_Module');
        self::assertArrayHasKey('我要推广', $words);
        self::assertArrayHasKey('分销面板', $words);
        self::assertArrayHasKey('进入分销中心需要登录。', $words);
    }

    public function testHtmlLiteralCollectedAndVariablesSkipped(): void
    {
        $phtml = <<<'PHTML'
        <?php
        echo WidgetI18n::html('退款政策正文示例');
        echo WidgetI18n::html($section['body']);
        echo WidgetI18n::prefetchLabels($creditLabelSources);
        echo WidgetI18n::label(trim((string)($this->getData('title') ?? '')), '配送至');
        PHTML;
        file_put_contents($this->dir . '/mixed.phtml', $phtml);

        $words = (new TranslationCollector())->collect($this->dir, 'Demo_Module');
        self::assertArrayHasKey('退款政策正文示例', $words);
        // 变量形态不得产出伪键（$section、$creditLabelSources 本身不是词）
        foreach (array_keys($words) as $key) {
            self::assertStringNotContainsString('$section', $key);
            self::assertStringNotContainsString('$creditLabelSources', $key);
        }
    }

    public function testAreaEvidenceFlowedFromPath(): void
    {
        // frontend 路径形态下采集的 WidgetI18n 键必须携带 frontend 区证据
        $sub = $this->dir . '/view/templates/frontend';
        mkdir($sub, 0777, true);
        file_put_contents($sub . '/w.phtml', "<?php echo WidgetI18n::label('快捷入口');");
        try {
            $words = (new TranslationCollector())->collect($this->dir, 'Demo_Module');
            self::assertArrayHasKey('快捷入口', $words);
            self::assertSame('frontend', $words['快捷入口']['area'] ?? null);
        } finally {
            @unlink($sub . '/w.phtml');
            @rmdir($sub);
            @rmdir($this->dir . '/view/templates');
            @rmdir($this->dir . '/view');
        }
    }
}
