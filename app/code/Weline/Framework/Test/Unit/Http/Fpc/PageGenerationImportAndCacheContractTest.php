<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http\Fpc;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Framework\Http\Fpc\OfflineBake\FpcOfflineBakeImporter;
use Weline\Framework\Http\Response;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\FpcWarm\Service\FpcWarmReceiverService;

/**
 * 2026-12-27 specpartssupply「主题已发布新版本 / 更新到最新版本」无限循环回归契约：
 *  1. 协助预热/离线烘焙导入的 HTML 若烘焙了旧主题世代戳（如 .e86 而线上已 .e33），
 *     不得写进本地当前 w_pg 页桶（否则页桶名是 A 世代、正文戳是 B 世代，409 刷新永不收敛）。
 *  2. FPC 激活（单包 activate / 分片 activateDeploy）必须按服务端真实版本与主题代次复验后再 promote。
 *  3. 显式 w_pg 恢复 URL 出站禁止被边缘/CDN 缓存（含 cache_hit_response 装饰器之后）。
 */
final class PageGenerationImportAndCacheContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServerRequestUri = $_SERVER['REQUEST_URI'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->originalServerRequestUri === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $this->originalServerRequestUri;
        }
        parent::tearDown();
    }

    private mixed $originalServerRequestUri = null;

    public function testUnstampedHtmlPassesImporterGenerationGate(): void
    {
        self::assertNull(FpcOfflineBakeImporter::generationRejectionReason('<html><body>legacy shell</body></html>', 'u1'));
    }

    public function testImporterChecksGenerationBeforePublishingBothEncodings(): void
    {
        $body = $this->methodSource(FpcOfflineBakeImporter::class, 'import');
        $brPos = \strpos($body, "if (\$encoding === 'br')");
        self::assertNotFalse($brPos);
        $brBlock = \substr($body, $brPos);
        $gatePos = \strpos($brBlock, 'self::generationRejectionReason(');
        $publishPos = \strpos($brBlock, 'FpcHtmlDiskStore::publish(');
        self::assertNotFalse($gatePos);
        self::assertNotFalse($publishPos);
        self::assertLessThan($publishPos, $gatePos, 'br 分支必须先过世代门禁再 publish');

        $elsePos = \strpos($brBlock, '} else {');
        self::assertNotFalse($elsePos);
        $identityBlock = \substr($brBlock, $elsePos);
        self::assertLessThan(
            \strpos($identityBlock, 'FpcHtmlDiskStore::publish('),
            \strpos($identityBlock, 'self::generationRejectionReason('),
            'identity 分支同样必须先过世代门禁再 publish'
        );

        $gateSrc = $this->methodSource(FpcOfflineBakeImporter::class, 'generationRejectionReason');
        self::assertStringContainsString('themePublishedVersionId', $gateSrc);
        self::assertStringContainsString('isAcceptableStorefrontGenerationId', $gateSrc);
        self::assertStringContainsString('generation_mismatch:', $gateSrc);
    }

    public function testSingleActivateVerifiesServerVersionsAndBatchesBeforePromote(): void
    {
        $src = $this->methodSource(FpcWarmReceiverService::class, 'activate');
        $serverBuildPos = \strpos($src, '$this->currentThemeBuildId()');
        $promotePos = \strpos($src, 'promoteStagingGeneration()');
        self::assertNotFalse($serverBuildPos);
        self::assertNotFalse($promotePos);
        self::assertLessThan($promotePos, $serverBuildPos, 'promote 前必须校验服务端当前 theme_build_id');

        $adoptPos = \strpos($src, '$this->adoptThemeBatches(');
        self::assertNotFalse($adoptPos, 'activate 前必须复验包内 theme_batches');
        self::assertLessThan($promotePos, $adoptPos, 'theme_batches 复验必须先于 promote');

        $srcDeploy = $this->methodSource(FpcWarmReceiverService::class, 'activateDeploy');
        self::assertStringContainsString("\$deployBatches = (array)(\$expected['theme_batches'] ?? []);", $srcDeploy);
    }

    public function testWpgQueryResponsesAreNoStoreEvenAfterDecorators(): void
    {
        $coordinator = (new ReflectionClass(FullPageCacheCoordinator::class))->newInstanceWithoutConstructor();
        $enforce = new ReflectionMethod(FullPageCacheCoordinator::class, 'enforcePageGenerationQueryNoStore');

        $_SERVER['REQUEST_URI'] = 'https://www.example.test/product/a?foo=1&w_pg=8f2cf10c472c03cd';
        $response = Response::fromContent('<html>ok</html>', 200, 'text/html; charset=utf-8');
        $response->setHeader('Cache-Control', 'public, max-age=60, must-revalidate');
        $response->setHeader('CDN-Cache-Control', 'public, max-age=86400');
        $response->setHeader('Cloudflare-CDN-Cache-Control', 'public, max-age=86400');
        $enforce->invoke($coordinator, $response);

        self::assertSame('no-store', $response->getHeader('CDN-Cache-Control'));
        self::assertSame('no-store', $response->getHeader('Cloudflare-CDN-Cache-Control'));
        self::assertSame('private, no-store, max-age=0, must-revalidate', $response->getHeader('Cache-Control'));

        // WLS 场景：REQUEST_URI 被改写不含 query，但 Context/getGet 或 QUERY_STRING / $_GET 仍带 w_pg。
        $_SERVER['REQUEST_URI'] = '/product/a';
        $_SERVER['QUERY_STRING'] = 'foo=1&w_pg=8f2cf10c472c03cd';
        $rewritten = Response::fromContent('<html>ok</html>', 200, 'text/html; charset=utf-8');
        $rewritten->setHeader('CDN-Cache-Control', 'public, max-age=86400');
        $enforce->invoke($coordinator, $rewritten);
        self::assertSame('no-store', $rewritten->getHeader('CDN-Cache-Control'), 'REQUEST_URI 被改写时仍须识别 QUERY_STRING 里的 w_pg');
        unset($_SERVER['QUERY_STRING']);

        $_SERVER['REQUEST_URI'] = 'https://www.example.test/product/a?foo=1';
        $normal = Response::fromContent('<html>ok</html>', 200, 'text/html; charset=utf-8');
        $normal->setHeader('CDN-Cache-Control', 'public, max-age=300');
        $enforce->invoke($coordinator, $normal);
        self::assertSame('public, max-age=300', $normal->getHeader('CDN-Cache-Control'), '普通无 w_pg 页面不受影响');
    }

    public function testMarkCacheHitRunsFinalNoStoreGuardAfterDecoratorDispatch(): void
    {
        $src = $this->methodSource(FullPageCacheCoordinator::class, 'markCacheHit');
        $dispatchPos = \strpos($src, "dispatch('Weline_Framework_Fpc::cache_hit_response'");
        $guardPos = \strpos($src, '$this->enforcePageGenerationQueryNoStore(');
        self::assertNotFalse($dispatchPos);
        self::assertNotFalse($guardPos);
        self::assertLessThan($guardPos, $dispatchPos, 'no-store 最终闸必须在装饰器 dispatch 之后');
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
