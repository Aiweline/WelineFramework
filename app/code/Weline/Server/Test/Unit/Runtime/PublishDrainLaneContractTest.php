<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Framework\Runtime\PostResponseTaskQueue;

/**
 * D-FW-26 发布排水快车道契约：fpc_publish 豁免 defer-when-busy。
 *
 * 生产实证（2026-11-30 00:31-00:35 fpc-diag 探针，evidence/
 * dfw26-publish-drain-starvation-20261130.md）：publish 以 PostResponseTaskQueue
 * 异步化后，drain 首闸 defer-when-busy 在持续负载下整体跳过——入队到执行
 * 实测 25-63s（8 例，跨 6 个 worker），而执行本身 26/26 亚秒（p50 0ms）。
 * grace-wait follower 是悬挂活 fiber 计入 activeRequests 的「忙」——
 * follower 等待的发布被 follower 自己推迟（循环饿死）→ 超时 → meta-refresh
 * 重试 → 重复重建。修复：两个 worker entry 在 defer 短路之前先以
 * 'fpc_publish|' 前缀小预算 drain 一次；其余任务继续服从 defer 不变。
 */
final class PublishDrainLaneContractTest extends TestCase
{
    private array $originalTasks = [];
    /** @var array<string, mixed> */
    private array $envBackup = [];

    /**
     * 键 → 框架默认。备份以默认兜底：恢复「缺省」为默认值与缺席语义等价
     * （读取侧使用同一默认），避免哨兵值被字面写回后污染同进程其他套件
     * （如 '__unset__' 经 (float) 转换坍缩为 0 = 意外关闭车道）。
     */
    private const LANE_ENV_DEFAULTS = [
        'wls.post_response_task_defer_when_busy' => true,
        'wls.post_response_task_budget_ms' => 8,
        'wls.post_response_task_max_per_drain' => 8,
        'wls.post_response_task_publish_lane_budget_ms' => 8,
        'wls.post_response_task_publish_lane_max_tasks' => 4,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $property = new \ReflectionProperty(PostResponseTaskQueue::class, 'tasks');
        $this->originalTasks = $property->getValue();
        $property->setValue(null, []);
        (new \ReflectionProperty(PostResponseTaskQueue::class, 'draining'))->setValue(null, false);
        foreach (self::LANE_ENV_DEFAULTS as $key => $default) {
            $this->envBackup[$key] = Env::get($key, $default);
        }
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(PostResponseTaskQueue::class, 'tasks'))->setValue(null, $this->originalTasks);
        (new \ReflectionProperty(PostResponseTaskQueue::class, 'draining'))->setValue(null, false);
        foreach ($this->envBackup as $key => $value) {
            Env::set($key, $value);
        }
        $this->envBackup = [];
        parent::tearDown();
    }

    // ── drain() 键前缀过滤：队列级语义 ─────────────────────────────

    public function testPrefixFilterExecutesOnlyMatchingKeysAndKeepsRestPending(): void
    {
        $executed = [];
        PostResponseTaskQueue::enqueue('fpc_publish|aaa111', static function () use (&$executed): void {
            $executed[] = 'publish';
        });
        PostResponseTaskQueue::enqueue('solidify|zzz999', static function () use (&$executed): void {
            $executed[] = 'solidify';
        });

        $processed = PostResponseTaskQueue::drain(100.0, 10, 'fpc_publish|');

        self::assertSame(1, $processed, '前缀过滤 drain 只执行匹配键');
        self::assertSame(['publish'], $executed);
        self::assertSame(1, PostResponseTaskQueue::pendingCount(), '非匹配键必须保持挂起（不 unset）');
        self::assertTrue(PostResponseTaskQueue::hasPending('solidify|zzz999'));

        // 无前缀主 drain 照常消费剩余任务——快车道与主 drain 互不吞食。
        self::assertSame(1, PostResponseTaskQueue::drain(100.0, 10));
        self::assertSame(['publish', 'solidify'], $executed);
        self::assertSame(0, PostResponseTaskQueue::pendingCount());
    }

    public function testPrefixFilterHasZeroSideEffectsOnNonMatchingTasks(): void
    {
        $notBefore = \microtime(true) + 0.05;
        PostResponseTaskQueue::enqueue('delayed-keep', static function (): void {}, $notBefore);
        $before = PostResponseTaskQueue::debugPeekTask('delayed-keep');
        self::assertNotNull($before);

        // 队列里只有非匹配键：前缀 drain 必须零执行零副作用。
        $processed = PostResponseTaskQueue::drain(100.0, 10, 'fpc_publish|');
        self::assertSame(0, $processed);
        self::assertSame(1, PostResponseTaskQueue::pendingCount());

        $after = PostResponseTaskQueue::debugPeekTask('delayed-keep');
        self::assertNotNull($after);
        self::assertSame(
            $before['not_before'],
            $after['not_before'],
            '非匹配任务的 not_before 状态不得被前缀 drain 改变'
        );
    }

    public function testPrefixLaneCountsOnlyMatchingTasksTowardTaskLimit(): void
    {
        $executed = [];
        // 非匹配键交错在匹配键之间：若计数含跳过项，limit 会提前截断快车道。
        PostResponseTaskQueue::enqueue('fpc_publish|one', static function () use (&$executed): void {
            $executed[] = 'one';
        });
        PostResponseTaskQueue::enqueue('other|skip-a', static function () use (&$executed): void {
            $executed[] = 'skip-a';
        });
        PostResponseTaskQueue::enqueue('fpc_publish|two', static function () use (&$executed): void {
            $executed[] = 'two';
        });

        $processed = PostResponseTaskQueue::drain(100.0, 2, 'fpc_publish|');

        self::assertSame(2, $processed, '任务限额必须只量度实际执行的匹配任务');
        self::assertSame(['one', 'two'], $executed);
        self::assertTrue(PostResponseTaskQueue::hasPending('other|skip-a'));
    }

    // ── worker_ssl 快车道行为（verbatim 提取生产函数） ─────────────

    public function testSslLaneDrainsPublishUnderBusyWhileOtherTasksDefer(): void
    {
        $this->loadSslHelpers();
        Env::set('wls.post_response_task_defer_when_busy', true);
        Env::set('wls.post_response_task_publish_lane_budget_ms', 100);
        Env::set('wls.post_response_task_publish_lane_max_tasks', 4);

        $executed = [];
        PostResponseTaskQueue::enqueue('fpc_publish|lane1', static function () use (&$executed): void {
            $executed[] = 'publish';
        });
        PostResponseTaskQueue::enqueue('solidify|deferred', static function () use (&$executed): void {
            $executed[] = 'solidify';
        });

        // activeRequests=1 = 忙（grace-wait follower 是悬挂活 fiber 计入此值——
        // 这正是生产循环饿死的「忙」的形态）。defer-when-busy=true 下：
        // publish 必须照排（豁免），solidify 必须推迟（原语义不变）。
        \Weline\Server\Test\Unit\Runtime\PublishLane\wlsDrainPostResponseTasks(1, [], [], null, []);

        self::assertSame(['publish'], $executed, 'busy + defer=true 下 fpc_publish 必须豁免排水');
        self::assertFalse(PostResponseTaskQueue::hasPending('fpc_publish|lane1'));
        self::assertTrue(PostResponseTaskQueue::hasPending('solidify|deferred'), '非发布任务必须继续服从 defer-when-busy');

        // 空闲后主 drain 背兜剩余任务。
        \Weline\Server\Test\Unit\Runtime\PublishLane\wlsDrainPostResponseTasks(0, [], [], null, []);
        self::assertSame(['publish', 'solidify'], $executed);
        self::assertSame(0, PostResponseTaskQueue::pendingCount());
    }

    public function testSslLaneRespectsOwnMaxTasksDecoupledFromMainBudget(): void
    {
        $this->loadSslHelpers();
        Env::set('wls.post_response_task_defer_when_busy', true);
        Env::set('wls.post_response_task_publish_lane_budget_ms', 100000);
        Env::set('wls.post_response_task_publish_lane_max_tasks', 2);

        $executed = 0;
        for ($i = 1; $i <= 4; $i++) {
            PostResponseTaskQueue::enqueue('fpc_publish|lane' . $i, static function () use (&$executed): void {
                $executed++;
            });
        }

        \Weline\Server\Test\Unit\Runtime\PublishLane\wlsDrainPostResponseTasks(1, [], [], null, []);

        self::assertSame(2, $executed, '快车道每次调用最多执行 lane_max_tasks——超支有界');
        self::assertSame(2, PostResponseTaskQueue::pendingCount());

        \Weline\Server\Test\Unit\Runtime\PublishLane\wlsDrainPostResponseTasks(1, [], [], null, []);
        self::assertSame(4, $executed, '积压按每次调用 lane_max_tasks 收敛');
    }

    public function testSslLaneBudgetZeroIsOperatorKillSwitch(): void
    {
        $this->loadSslHelpers();
        Env::set('wls.post_response_task_defer_when_busy', true);
        Env::set('wls.post_response_task_publish_lane_budget_ms', 0);

        $executed = false;
        PostResponseTaskQueue::enqueue('fpc_publish|kill', static function () use (&$executed): void {
            $executed = true;
        });

        \Weline\Server\Test\Unit\Runtime\PublishLane\wlsDrainPostResponseTasks(1, [], [], null, []);

        self::assertFalse($executed, 'lane budget=0 必须显式关闭快车道（降级回纯 defer 语义）');
        self::assertTrue(PostResponseTaskQueue::hasPending('fpc_publish|kill'));

        // 非 busy 时主 drain 依然兜底——kill switch 只关快车道，不关发布本身。
        \Weline\Server\Test\Unit\Runtime\PublishLane\wlsDrainPostResponseTasks(0, [], [], null, []);
        self::assertTrue($executed);
    }

    // ── worker_runtime_common 快车道行为（verbatim 提取生产函数） ──

    public function testCommonLaneDrainsPublishUnderBusyWhileOtherTasksDefer(): void
    {
        $this->loadCommonHelpers();
        Env::set('wls.post_response_task_defer_when_busy', true);
        Env::set('wls.post_response_task_publish_lane_budget_ms', 100);
        Env::set('wls.post_response_task_publish_lane_max_tasks', 4);

        $executed = [];
        PostResponseTaskQueue::enqueue('fpc_publish|common1', static function () use (&$executed): void {
            $executed[] = 'publish';
        });
        PostResponseTaskQueue::enqueue('solidify|common-defer', static function () use (&$executed): void {
            $executed[] = 'solidify';
        });

        // 4 参签名（无 http2 参数）——worker.php/worker_ssl_event.php 入口形态。
        \Weline\Server\Test\Unit\Runtime\PublishLaneCommon\wlsDrainPostResponseTasks(1, [], [], null);

        self::assertSame(['publish'], $executed, 'common 入口 busy 下 fpc_publish 必须豁免排水');
        self::assertTrue(PostResponseTaskQueue::hasPending('solidify|common-defer'));

        \Weline\Server\Test\Unit\Runtime\PublishLaneCommon\wlsDrainPostResponseTasks(0, [], [], null);
        self::assertSame(['publish', 'solidify'], $executed);
    }

    // ── 双 entry 接线形态钉 ────────────────────────────────────────

    public function testDrainSignatureHasOptionalKeyPrefixThirdParam(): void
    {
        $method = new \ReflectionMethod(PostResponseTaskQueue::class, 'drain');
        $params = $method->getParameters();
        self::assertCount(3, $params, 'drain 必须恰好三参（预算/限额/前缀）');
        self::assertSame('keyPrefix', $params[2]->getName());
        self::assertTrue($params[2]->isDefaultValueAvailable());
        self::assertNull($params[2]->getDefaultValue(), '默认 null = 无前缀过滤，既有调用方零感知');

        $queueSrc = (string)\file_get_contents(
            (string)(new \ReflectionClass(PostResponseTaskQueue::class))->getFileName()
        );
        self::assertMatchesRegularExpression(
            '/if \(\$keyPrefix !== null && \$keyPrefix !== \'\' && !\\\\str_starts_with\(\$key, \$keyPrefix\)\) \{\s*continue;/',
            $queueSrc,
            '非匹配键必须 continue（保持挂起），不得 unset——unset 即吞掉主 drain 的任务'
        );
    }

    public function testBothWorkerEntriesWireLaneBeforeBusyGate(): void
    {
        foreach ([
            'worker_ssl.php',
            'worker_runtime_common.php',
        ] as $file) {
            $src = (string)\file_get_contents(BP . 'app/code/Weline/Server/bin/' . $file);
            $start = \strpos($src, 'function wlsDrainPostResponseTasks(');
            self::assertNotFalse($start, $file . ' 必须定义 wlsDrainPostResponseTasks');
            // 函数体边界：其后首个顶层 function/if(!function_exists 块起点。
            $endSsl = \strpos($src, "\nfunction ", $start + 1);
            $endGuard = \strpos($src, "\nif (!\\function_exists(", $start + 1);
            $candidates = \array_filter([$endSsl ?: null, $endGuard ?: null], static fn ($v) => $v !== null);
            $end = $candidates === [] ? \strlen($src) : \min($candidates);
            $body = \substr($src, $start, $end - $start);

            self::assertStringContainsString('fpc_publish|', $body, $file . ' 快车道必须以 fpc_publish| 前缀 drain');
            self::assertMatchesRegularExpression(
                '/PostResponseTaskQueue::drain\(\s*\$publishLaneBudget,\s*\$publishLaneMaxTasks,\s*\'fpc_publish\|\'\s*\)/',
                $body,
                $file . ' 快车道必须传前缀第三参'
            );
            $lanePos = \strpos($body, 'publish_lane_budget_ms');
            $busyPos = \strpos($body, 'wls.post_response_task_defer_when_busy');
            self::assertNotFalse($lanePos);
            self::assertNotFalse($busyPos);
            self::assertLessThan(
                $busyPos,
                $lanePos,
                $file . ' 快车道必须在 defer-when-busy 短路之前执行——在之后即豁免失效（饿死原形态）'
            );
            // 快车道逃逸不得吞掉主 drain：必须 try/catch 包裹。
            self::assertMatchesRegularExpression(
                '/try \{\s*\\\\Weline\\\\Framework\\\\Runtime\\\\PostResponseTaskQueue::drain\(\$publishLaneBudget/s',
                $body,
                $file . ' 快车道必须 try/catch 包裹——逃逸异常阻断主 drain 即新缺陷'
            );
        }
    }

    // ── 提取工具 ───────────────────────────────────────────────────

    private function loadSslHelpers(): void
    {
        if (\function_exists('Weline\\Server\\Test\\Unit\\Runtime\\PublishLane\\wlsDrainPostResponseTasks')) {
            return;
        }
        $source = (string)\file_get_contents(BP . 'app/code/Weline/Server/bin/worker_ssl.php');
        $start = \strpos($source, 'function wlsDrainPostResponseTasks(');
        $end = \strpos($source, 'function wlsHttp3SubmitResponse(', $start);
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        // worker_ssl 顶层无 function_exists 守卫，verbatim 提取即生产真身。
        eval('namespace Weline\\Server\\Test\\Unit\\Runtime\\PublishLane; ' . \substr($source, $start, $end - $start));
    }

    private function loadCommonHelpers(): void
    {
        if (\function_exists('Weline\\Server\\Test\\Unit\\Runtime\\PublishLaneCommon\\wlsDrainPostResponseTasks')) {
            return;
        }
        $source = (string)\file_get_contents(BP . 'app/code/Weline/Server/bin/worker_runtime_common.php');
        $extract = '';
        foreach (['wlsDrainPostResponseTasks', 'wlsWorkerHasPendingRequestWork'] as $fn) {
            $guard = 'if (!\\function_exists(\'' . $fn . '\')) {';
            $start = \strpos($source, $guard);
            self::assertNotFalse($start, 'common 文件必须含 ' . $fn . ' 守卫块');
            // 下一个守卫块起点即本块边界。
            $next = \strpos($source, "\nif (!\\function_exists(", $start + \strlen($guard));
            self::assertNotFalse($next);
            $block = \substr($source, $start, $next + 1 - $start);
            // 剥守卫：测试命名空间内重定义安全（不会与全局冲突）；
            // 若进程内已有测试 require 过全局定义，eval 命名空间内重定义
            // 仍隔离。守卫语义对本测试无意义，函数体逐字节保真。
            $block = \str_replace($guard, 'if (true) {', $block);
            $extract .= $block . "\n";
        }
        eval('namespace Weline\\Server\\Test\\Unit\\Runtime\\PublishLaneCommon; ' . $extract);
    }
}
