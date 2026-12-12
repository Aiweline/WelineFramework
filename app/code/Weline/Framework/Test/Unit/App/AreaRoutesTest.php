<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\AreaRoutes;

/**
 * 区域路由解析的职责契约：
 * - prefix/areaByPrefix 精确匹配，isPathSegment 大小写不敏感；
 * - api 别名跟随 rest_frontend 配置；
 * - 同一实例只建一次前缀索引，实例间通过静态计数体现重建。
 */
final class AreaRoutesTest extends TestCase
{
    private function routes(): array
    {
        return [
            'backend' => ['prefix' => 'Admin'],
            'rest_frontend' => ['prefix' => 'api123'],
            'rest_backend' => ['prefix' => 'admin_api'],
        ];
    }

    public function testPrefixReturnsConfiguredPrefixOrNull(): void
    {
        $routes = new AreaRoutes($this->routes());

        self::assertSame('Admin', $routes->prefix('backend'));
        self::assertSame('api123', $routes->prefix('rest_frontend'));
        self::assertNull($routes->prefix('missing'));
    }

    public function testAreaByPrefixIsExactAndCaseSensitive(): void
    {
        $routes = new AreaRoutes($this->routes());

        self::assertSame('backend', $routes->areaByPrefix('Admin'));
        self::assertNull($routes->areaByPrefix('admin'));
        self::assertNull($routes->areaByPrefix('Admi'));
        self::assertTrue($routes->isPrefix('api123'));
        self::assertFalse($routes->isPrefix('API123'));
    }

    public function testAreaByPrefixKeepsFirstMatchWhenPrefixesDuplicate(): void
    {
        $routes = new AreaRoutes([
            'first' => ['prefix' => 'dup'],
            'second' => ['prefix' => 'dup'],
        ]);

        self::assertSame('first', $routes->areaByPrefix('dup'));
    }

    public function testPathSegmentIsTrimmedAndCaseInsensitive(): void
    {
        $routes = new AreaRoutes($this->routes());

        self::assertTrue($routes->isPathSegment('ADMIN'));
        self::assertTrue($routes->isPathSegment('  api123  '));
        self::assertFalse($routes->isPathSegment(''));
        self::assertFalse($routes->isPathSegment('   '));
        self::assertFalse($routes->isPathSegment('USD'));
    }

    public function testApiAliasOnlyWhenRestFrontendHasPrefix(): void
    {
        self::assertTrue((new AreaRoutes(['rest_frontend' => ['prefix' => 'api123']]))->isPathSegment('api'));
        self::assertTrue((new AreaRoutes(['rest_frontend' => ['prefix' => 'api123']]))->isPathSegment('API'));
        self::assertFalse((new AreaRoutes([]))->isPathSegment('api'));
        self::assertFalse((new AreaRoutes(['rest_frontend' => []]))->isPathSegment('api'));
    }

    public function testFrontendQueryBinPathFollowsRestFrontendPrefix(): void
    {
        self::assertSame(
            '/api123/framework/query-bin',
            (new AreaRoutes(['rest_frontend' => ['prefix' => 'api123']]))->frontendQueryBinPath()
        );
        self::assertSame(
            '/api/framework/query-bin',
            (new AreaRoutes([]))->frontendQueryBinPath()
        );
        self::assertSame(
            '/api/framework/query-bin',
            (new AreaRoutes(['rest_frontend' => ['prefix' => '']]))->frontendQueryBinPath()
        );
        self::assertSame(
            '/v2/framework/query-bin',
            (new AreaRoutes(['rest_frontend' => ['prefix' => '/V2/']]))->frontendQueryBinPath()
        );
    }

    public function testMemoStatsBuildOnceAndCountDistinctNormalizedPrefixes(): void
    {
        $routes = new AreaRoutes([
            'a' => ['prefix' => 'One'],
            'b' => ['prefix' => 'one'],
            'c' => ['prefix' => ''],
            'd' => [],
        ]);

        $before = $routes->memoStats();
        self::assertSame(0, $before['size'], '未使用时不得建索引');
        self::assertSame(AreaRoutes::indexBuilds(), $before['builds']);

        $routes->isPathSegment('one');
        $after = $routes->memoStats();
        self::assertSame(1, $after['size'], '前缀去重且忽略空前缀');
        self::assertSame($before['builds'] + 1, $after['builds']);

        for ($i = 0; $i < 50; $i++) {
            $routes->isPathSegment('one');
        }
        self::assertSame($after, $routes->memoStats(), '同一实例不得重复建索引');
    }

    public function testNewInstanceRebuildsIndexAndIncrementsBuilds(): void
    {
        $first = new AreaRoutes(['backend' => ['prefix' => 'admin']]);
        $first->isPathSegment('admin');
        $builds = $first->memoStats()['builds'];

        $second = new AreaRoutes(['backend' => ['prefix' => 'admin']]);
        $second->isPathSegment('admin');

        self::assertSame($builds + 1, $second->memoStats()['builds']);
    }
}
