<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Model;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-02/D-FW-03 收口契约：主题行写入必须主动失效继承链与目录解析缓存。
 *
 * 背景：theme_chain_v2_<id> 键 TTL 7 天（cache_TIME），cache:flush 只清过期件
 * 碰不到它；weline_theme_area_directories durable 热池同病。主题行 save/delete
 * 若不主动失效，链/目录解析最长按旧事实供一周——2026-11-27 实测污染标本
 * theme_chain_v2_3 = [Default 全行, []] 即靠此通道长期存活。
 */
final class ThemeChainCacheInvalidationContractTest extends TestCase
{
    private function modelSource(): string
    {
        return (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/Model/WelineTheme.php'
        );
    }

    private function cleanerSource(): string
    {
        return (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/Service/ThemeRuntimeCacheCleaner.php'
        );
    }

    public function testSaveAfterInvalidatesChainCaches(): void
    {
        $src = $this->modelSource();
        $savePos = \strpos($src, 'public function save_after()');
        self::assertNotFalse($savePos);
        $deletePos = \strpos($src, 'public function delete_after()', $savePos);
        self::assertNotFalse($deletePos);
        $saveBody = \substr($src, $savePos, $deletePos - $savePos);
        // save_after 必须在早退（无 id）之后的有效路径上调用链失效。
        self::assertStringContainsString('$this->invalidateChainCaches((int)$this->getId());', $saveBody);
        // 早退必须位于失效调用之前（无 id 行无链可失效）。
        $earlyPos = \strpos($saveBody, 'if (!$this->getId())');
        $invalPos = \strpos($saveBody, 'invalidateChainCaches');
        self::assertNotFalse($earlyPos);
        self::assertLessThan($invalPos, $earlyPos);
    }

    public function testDeleteAfterInvalidatesChainCachesBeforeParentDelete(): void
    {
        $src = $this->modelSource();
        $deletePos = \strpos($src, 'public function delete_after()');
        self::assertNotFalse($deletePos);
        $body = \substr($src, $deletePos, 1200);
        // 必须在 parent::delete_after()（行消失）之前按旧目录失效子孙链键。
        $invalPos = \strpos($body, 'invalidateChainCaches');
        $parentPos = \strpos($body, 'parent::delete_after()');
        self::assertNotFalse($invalPos);
        self::assertNotFalse($parentPos);
        self::assertLessThan($parentPos, $invalPos);
    }

    public function testInvalidateChainCachesCoversSelfDescendantsParentKeyAndPools(): void
    {
        $src = $this->modelSource();
        $mPos = \strpos($src, 'private function invalidateChainCaches(int $themeId)');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 3200);
        // 子孙链：按 parent_id 走 BFS（子孙链含本行，不能只删自身）。
        self::assertStringContainsString('fetchCatalogRows()', $body);
        self::assertStringContainsString('schema_fields_PARENT_ID', $body);
        self::assertStringContainsString('theme_chain_v2_', $body);
        // 直子缓存的父主题行键（键以 parentId 命名，删自身 id 即可覆盖所有直子）。
        self::assertStringContainsString("'theme_parent_' . \$themeId", $body);
        // D-FW-03：目录解析热池必须走同一收口。
        self::assertStringContainsString('purgeThemePathDirectoryHotCachePools', $body);
        // 全链路 best-effort：缓存失效失败绝不阻断主题写入。
        self::assertStringContainsString('catch (\Throwable)', $body);
    }

    public function testPurgePoolsIsPublicForModelReuse(): void
    {
        $src = $this->cleanerSource();
        self::assertStringContainsString('public static function purgeThemePathDirectoryHotCachePools()', $src);
        // 不得退回私有——模型层唯一可达路径。
        self::assertStringNotContainsString('private static function purgeThemePathDirectoryHotCachePools', $src);
    }

    public function testWriteSideGuardStillRejectsIncompleteChainRows(): void
    {
        // 回归锚：写侧守卫（缺 id/path 行整条链不入缓存）不得被本次失效改动破坏。
        $src = $this->modelSource();
        self::assertStringContainsString('$chainComplete = false;', $src);
        self::assertStringContainsString('if ($chainComplete && $chainData !== [])', $src);
        // 读侧自包含不变量（缺自身的链按污染处理）同样保留。
        self::assertStringContainsString('$containsSelf = false;', $src);
        self::assertStringContainsString('if ($chain !== [] && $containsSelf)', $src);
    }

    public function testChainKeysCarryCatalogGenerationFingerprint(): void
    {
        // D-FW-02 最后一层闭环：链键/父键必须经 chainCacheKeySuffix() 携带目录代次指纹。
        // 指纹入键后，任何主题写入（save_after 先 bump 代次）使旧键自然无人命中——
        // 跨 Worker / 跨缓存适配器层（含 WLS 内存劫持层）都不依赖显式 delete 可见性。
        $src = $this->modelSource();
        self::assertStringContainsString('private function chainCacheKeySuffix(): string', $src);
        self::assertStringContainsString('catalogGeneration()', $src);
        // 链键与父键都必须挂后缀；空串（代次不可得）回退裸键由 save_after 显式删除兜底。
        self::assertStringContainsString("'theme_chain_v2_' . \$this->getId() . \$this->chainCacheKeySuffix()", $src);
        self::assertStringContainsString("'theme_parent_' . \$parentId . \$this->chainCacheKeySuffix()", $src);
    }

    public function testInvalidateChainCachesOnlyDeletesBareKeys(): void
    {
        // 显式删除只覆盖裸键形状：带指纹的旧代次键 bump 后无从得知、也无读者，
        // 若再把 suffix 拼进删除键反而是「删当代新键」的死代码（实测证实）。
        $src = $this->modelSource();
        $mPos = \strpos($src, 'private function invalidateChainCaches(int $themeId)');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 3200);
        self::assertStringNotContainsString("chainCacheKeySuffix()", $body);
    }
}
