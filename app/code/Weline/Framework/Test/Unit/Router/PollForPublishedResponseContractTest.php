<?php

declare(strict_types=1);

namespace Weline\Framework\Router\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\State;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\ScopeIdentity;

/**
 * A2（批后窗口）：pollForPublishedResponse 有界宽限契约。
 *
 * 钉死的核心语义（防回归）：
 * 1. 无任何发布、无锁占用（peer 死亡/从未存在）时绝不陪跑到死线——
 *    立即退出把重建权交还调用方；这是与「无条件 peer-wait」的本质区别；
 * 2. 畸形 timeoutMs（0/负数/超上限）不抛、立即裁决；
 * 3. no-peer-wait 的 waitForPublishedResponse 不受 A2 影响——单次读立即返回。
 *
 * 注：锁持续占满下的死线截断（min(15000) cap）依赖生产单飞锁池语义，
 * 由 A4 观测（wait_hit_grace/wait_timeout 逐条日志）在生产验证，
 * 单测环境模拟真实 CAS 锁池成本过高且脆（既有锁测试族环境性失败在先）。
 */
final class PollForPublishedResponseContractTest extends TestCase
{
    private array $originalServer = [];
    private array $originalIsolatedServices = [];

    protected function setUp(): void
    {
        $isolatedServices = [
            \Weline\Framework\Http\Security\SecurityHeaderPolicyOverrideProviderInterface::class
                => $this->createStub(\Weline\Framework\Http\Security\SecurityHeaderPolicyOverrideProviderInterface::class),
            \Weline\Framework\Event\EventsManager::class
                => $this->createStub(\Weline\Framework\Event\EventsManager::class),
        ];
        foreach ($isolatedServices as $class => $service) {
            $this->originalIsolatedServices[$class] = \Weline\Framework\Manager\ObjectManager::_getInstance($class);
            \Weline\Framework\Manager\ObjectManager::setInstance($class, $service);
        }

        $this->originalServer = $_SERVER;
        $_SERVER = [];
        if (Context::hasCurrent()) {
            Context::leave();
        }
        WelineEnv::getInstance()->reset();
        Runtime::setMode(Runtime::WLS);
        FullPageCacheCoordinator::clearProcessCache();
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('poll-published-contract-test');
        Context::current()->set('input.server.HTTP_HOST', 'example.test');
        Context::current()->set('input.server.SERVER_PORT', 443);
        Context::current()->set('input.host', 'example.test');
        RequestContext::installScopeIdentity(ScopeIdentity::channel(
            0,
            'default',
            'default',
            'default',
            ScopeIdentity::MODE_NORMAL,
        ));
        RequestContext::setWelineUserLang('zh_Hans_CN');
        RequestContext::setWelineUserCurrency('CNY');
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
            RequestContext::scopeIdentity(),
            'zh_Hans_CN',
            'CNY',
            str_repeat('b', 64),
            str_repeat('b', 64),
            true,
        ));
        WelineEnv::set('full_request_uri', 'https://example.test/category/x', 'unit-test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', 'https://example.test/category/x', 'unit-test');
        WelineEnv::set('request.uri', '/category/x', 'unit-test');
        WelineEnv::set('request.method', 'GET', 'unit-test');
        WelineEnv::set('is_backend', false, 'unit-test');
        WelineEnv::set('is_static_file', false, 'unit-test');
        WelineEnv::set('response.from_cache', false, 'unit-test');
    }

    protected function tearDown(): void
    {
        foreach ($this->originalIsolatedServices as $class => $service) {
            if ($service !== null) {
                \Weline\Framework\Manager\ObjectManager::setInstance($class, $service);
            } else {
                \Weline\Framework\Manager\ObjectManager::removeInstance($class);
            }
        }
        WelineEnv::getInstance()->reset();
        FullPageCacheCoordinator::clearProcessCache();
        Runtime::resetModeCache();
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testNoPublisherExitsImmediatelyNotAtDeadline(): void
    {
        $coordinator = new FullPageCacheCoordinator();
        $started = \microtime(true);
        $response = $coordinator->pollForPublishedResponse('GET', 8000);
        $elapsedMs = (\microtime(true) - $started) * 1000;

        self::assertNull($response, '无发布时宽限必须落空而归');
        // 锁从未被占有：第一轮 100ms 轮询后即判 peer 死亡退出，
        // 绝不消耗 8s 预算——有界宽限区别于无条件 peer-wait 的核心证据。
        self::assertLessThan(2000, $elapsedMs, '无锁占用时不得陪跑到死线（实测 ' . \round($elapsedMs) . 'ms）');
    }

    public function testDegenerateTimeoutsNeverThrow(): void
    {
        $coordinator = new FullPageCacheCoordinator();
        foreach ([0, -500, 1, 999999] as $timeoutMs) {
            $started = \microtime(true);
            $response = $coordinator->pollForPublishedResponse('GET', $timeoutMs);
            $elapsedMs = (\microtime(true) - $started) * 1000;
            self::assertNull($response);
            self::assertLessThan(2000, $elapsedMs, 'timeoutMs=' . $timeoutMs . ' 必须立即裁决');
        }
    }

    public function testNoPeerWaitSingleReadUnaffectedByGrace(): void
    {
        $coordinator = new FullPageCacheCoordinator();
        $started = \microtime(true);
        $response = $coordinator->waitForPublishedResponse('GET', 10000);
        $elapsedMs = (\microtime(true) - $started) * 1000;

        self::assertNull($response);
        // 单次读语义：连第一轮 100ms 轮询都不应出现（上限留足 CI 抖动余量）。
        self::assertLessThan(500, $elapsedMs, 'no-peer-wait 路径不得引入任何轮询（实测 ' . \round($elapsedMs) . 'ms）');
    }
}
