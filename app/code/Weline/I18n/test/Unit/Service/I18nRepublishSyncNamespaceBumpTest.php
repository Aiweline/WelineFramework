<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Weline\Framework\Cache\Namespace\NamespaceGenerationRepository;
use Weline\Framework\Cache\Namespace\NamespaceGenerationSnapshot;
use Weline\Framework\Cache\Namespace\NamespaceKeyDecorator;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Compilation\ModuleRegistryCompiler;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Database\Connection\Adapter\Sqlite\Connector;
use Weline\Framework\Database\Connection\Api\ConnectorInterface;
use Weline\Framework\Database\Connection\Api\Sql\QueryInterface;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\DbManager\ConfigProvider;
use Weline\Framework\Database\Transaction\TransactionCoordinator;
use Weline\Framework\Database\Transaction\TransactionCoordinatorInterface;
use Weline\Framework\Database\TransactionContext;
use Weline\Framework\Event\Changed\ChangedPipeline;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Event\ResourceChange\ResourceChange;
use Weline\Framework\Event\ResourceChange\ResourceChangeFactory;
use Weline\Framework\Event\ResourceChange\ResourceRevisionService;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Model\Cache\NamespaceVersion;
use Weline\Framework\Model\Event\ResourceRevision;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\RuntimeNamespaceInvalidationPublisherInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\I18n\Model\Locale\Dictionary as LocaleDictionary;
use Weline\I18n\Observer\ResourceChanged;
use Weline\I18n\Service\I18nResourceChangePublisher;
use Weline\I18n\Service\RuntimeCacheBroadcaster;

/**
 * D-FW-37 契约：republish 内建代次 bump。
 *
 * 缺陷原貌（b3w11 定罪一）：republish 链（publishLocaleFile）只有 opcache_invalidate
 * 写袋文件，代次 bump 只挂在 ResourceChanged async observer 链上——异步消费滞后/积压/
 * 不可用时 D-FW-32 验证链无变化可感知，译文不穿透，军规靠手动 bump 脚本补链。
 *
 * 修复契约：①发布事务内同步 bump content+叶命名空间（与文件原子发布同事务提交）；
 * ②unchanged（内容未变）零动作——不 bump 不发事件；③广播走 afterCommit 注册
 * （committed 语义，回滚不广播）；④事件 after 摘要袋打 namespaces_committed 标记，
 * observer 据此去重不双 bump；⑤fail-closed 原子性——bump 失败即发布失败、代次写
 * 随回滚一并撤销（代次权威与发布共用同一逻辑连接，fail-open 在框架事务语义下
 * 不存在：事务内任何语句异常即 rollback-only，且 PG 服务端直接中止整事务）。
 *
 * 夹具口径（与 AiTranslationPublisherAtomicPublicationTest 同源）：真实协作者链
 * ——真 TransactionCoordinator + 真 NamespaceGenerationRepository（sqlite 权威表）
 * + 真 ResourceRevisionService + 真 ResourceChangeFactory + 真 RuntimeCacheBroadcaster
 * （spy 运行时代理经 registry file 注入）。final 类不可继承，断言落 DB 行/间谍调用/
 * 事件载荷三处事实面——比 mock 更贴近生产语义。
 */
final class I18nRepublishSyncNamespaceBumpTest extends TestCase
{
    private array $instances;
    private mixed $manager;
    private string $file;
    private string $registryFile;
    private Connector $connector;
    private RepublishBumpFixtureConnection $connection;
    private TransactionCoordinator $transactions;
    private NamespaceGenerationRepository $repository;
    private SpyInvalidationPublisher $spy;
    private CapturingEventsManager $events;
    private I18nResourceChangePublisher $publisher;

    protected function setUp(): void
    {
        $this->instances = ObjectManager::getInstances();
        $property = new ReflectionProperty(ObjectManager::class, 'instance');
        $this->manager = $property->getValue();
        $property->setValue(null, (new ReflectionClass(ObjectManager::class))->newInstanceWithoutConstructor());

        RequestContext::init();
        TransactionContext::reset();

        $this->file = tempnam(sys_get_temp_dir(), 'weline-i18n-republish-');
        $config = new ConfigProvider(['type' => 'sqlite', 'database' => '', 'path' => $this->file, 'persistent' => false]);
        $this->connector = new Connector($config);
        $this->connection = new RepublishBumpFixtureConnection($this->connector);
        // 与 CommitCallbacksTest/probe 同源的表口径：代次权威表 + 修订表。
        $this->connector->query('CREATE TABLE namespace_versions (namespace_hash TEXT PRIMARY KEY, namespace TEXT NOT NULL, generation INTEGER NOT NULL, updated_at TEXT NOT NULL)')->fetch();
        $this->connector->query('CREATE TABLE revisions(resource_key TEXT PRIMARY KEY, resource_type TEXT NOT NULL, resource_id TEXT NOT NULL, revision INTEGER NOT NULL, updated_at TEXT NOT NULL)')->fetch();

        $this->transactions = new TransactionCoordinator();

        // 真 NamespaceGenerationRepository：model 走无构造注入 + setConnection（CommitCallbacksTest 实证链）。
        $versionModel = (new ReflectionClass(NamespaceVersion::class))->newInstanceWithoutConstructor();
        $versionModel->setConnection($this->connection);
        $versionModel->_primary_key = 'namespace_hash';
        $versionModel->origin_table_name = 'namespace_versions';
        $this->repository = new NamespaceGenerationRepository(
            $versionModel,
            new NamespacePath(),
            new NamespaceGenerationSnapshot(),
            new NamespaceKeyDecorator(),
            $this->transactions,
        );

        // 真 RuntimeCacheBroadcaster + spy 运行时代理：registry file 声明契约→实现，
        // ObjectManager 预置 spy 实例，resolver 经 getInstance 命中同一对象。
        $this->spy = new SpyInvalidationPublisher();
        ObjectManager::setInstance(SpyInvalidationPublisher::class, $this->spy);
        $this->registryFile = tempnam(sys_get_temp_dir(), 'weline-provider-registry-');
        file_put_contents($this->registryFile, '<?php return ' . var_export([
            'format' => ModuleRegistryCompiler::FORMAT_VERSION,
            'order' => ['Weline_I18n'],
            'modules' => [
                'Weline_I18n' => [
                    'provides' => [
                        RuntimeNamespaceInvalidationPublisherInterface::class => SpyInvalidationPublisher::class,
                    ],
                ],
            ],
        ], true) . ';');
        $broadcaster = new RuntimeCacheBroadcaster(new RuntimeProviderResolver(new ServiceProviderRegistry($this->registryFile)));

        $this->events = new CapturingEventsManager();

        ObjectManager::setInstance(TransactionCoordinatorInterface::class, $this->transactions);
        ObjectManager::setInstance(NamespaceGenerationRepository::class, $this->repository);
        ObjectManager::setInstance(RuntimeCacheBroadcaster::class, $broadcaster);
        ObjectManager::setInstance(EventsManager::class, $this->events);
        ObjectManager::setInstance(ChangedPipeline::class, $this->newPassthroughPipeline());

        $dictionary = new class extends LocaleDictionary {
            public ?ConnectionFactory $fixtureConnection = null;

            public function __construct()
            {
                // 测试替身：绕过 Model 构造链。
            }

            public function getConnection(): ConnectionFactory
            {
                return $this->fixtureConnection ?? throw new \LogicException('fixture connection unset');
            }
        };
        $dictionary->fixtureConnection = $this->connection;

        $this->publisher = new I18nResourceChangePublisher(
            $dictionary,
            new ResourceRevisionService(new RepublishBumpFixtureRevision($this->connection), $this->transactions),
            new ResourceChangeFactory(new \Weline\Framework\Event\Async\ContextSnapshot()),
            new NamespacePath(),
        );
    }

    protected function tearDown(): void
    {
        TransactionContext::reset();
        RequestContext::cleanup();
        (new ReflectionProperty(ObjectManager::class, 'instances'))->setValue(null, $this->instances);
        (new ReflectionProperty(ObjectManager::class, 'instance'))->setValue(null, $this->manager);
        if (isset($this->connector)) {
            $this->connector->close();
        }
        foreach ([$this->file ?? null, $this->registryFile ?? null] as $path) {
            if (is_string($path) && is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * 核心验收（军规替代）：内容变化的 republish 必须在发布事务内同步 bump
     * content+叶命名空间——不再依赖 async observer 链、不再需要手动 bump 脚本。
     * 断言落 sqlite 权威行（final repository 不可 mock，DB 事实面更贴近生产）。
     */
    public function testChangedPublishBumpsContentAndLeafNamespacesInTransaction(): void
    {
        $this->publishChanged('vi_VN');

        self::assertSame(
            ['global/i18n/content' => 1, 'global/i18n/vi_VN' => 1],
            $this->generationRows(),
            '同步 bump 必须覆盖 content+叶双命名空间（与军规手动 bump 口径一致）'
        );
        self::assertSame(1, $this->authorityClockRow(), '@clock 行必须同代推进');
        self::assertSame(1, $this->revisionRow('vi_VN'), '修订行必须推进到 1');
    }

    /** 广播 committed 语义：afterCommit 注册，向量必须就是同步 bump 的代次变更集。 */
    public function testBroadcastCarriesExactlyTheSynchronouslyCommittedVector(): void
    {
        $this->publishChanged('vi_VN');

        self::assertCount(1, $this->spy->calls, '真协调器 commit 后广播恰好一次');
        [$clock, $changes] = $this->spy->calls[0];
        self::assertGreaterThanOrEqual(1, $clock);
        self::assertSame(
            ['global/i18n/content' => 1, 'global/i18n/vi_VN' => 1],
            $changes,
            '广播向量必须就是同步 bump 的代次变更集'
        );
    }

    /** unchanged（内容未变）零动作：不 bump、不发事件、不广播。 */
    public function testUnchangedPublishDoesNothing(): void
    {
        $ok = $this->publisher->publishLocaleFile(
            'vi_VN',
            static fn(): array => ['unchanged' => true, 'content_sha256' => 'same'],
            static function (): void {
                throw new \LogicException('unchanged 不得触发 restore');
            },
        );

        self::assertTrue($ok);
        self::assertSame([], $this->generationRows(), 'unchanged 不得 bump');
        self::assertSame([], $this->events->dispatched, 'unchanged 不得发事件');
        self::assertSame([], $this->spy->calls, 'unchanged 不得广播');
        self::assertSame(0, $this->revisionRow('vi_VN'), 'unchanged 不得推进修订行');
    }

    /** 事件 after 摘要袋必须打 namespaces_committed=true 标记（observer 去重依据）。 */
    public function testEventCarriesNamespacesCommittedMarker(): void
    {
        $this->publishChanged('vi_VN');

        self::assertCount(1, $this->events->dispatched);
        $change = $this->events->dispatched[0]['data'];
        self::assertInstanceOf(ResourceChange::class, $change);
        $after = $change->toArray()['after'] ?? [];
        self::assertSame('dictionary-file-publish', $after['action'] ?? null);
        self::assertTrue(
            $after['namespaces_committed'] ?? false,
            '事件必须携带 namespaces_committed=true——缺失则 observer 双 bump'
        );
        // impact 命名空间契约不变（observer 原有消费路径不破坏）。
        $impact = $change->toArray()['impact']['namespaces'] ?? [];
        self::assertContains('global/i18n/vi_VN', $impact);
        self::assertContains('global/i18n/content', $impact);
    }

    /** observer 去重：带标记事件不再 bump（防双 bump 白重载）。 */
    public function testObserverDedupSkipsCommittedEvents(): void
    {
        $observer = (new ReflectionClass(ResourceChanged::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(ResourceChanged::class, 'affectedNamespaces');

        self::assertSame(
            [],
            $method->invoke($observer, $this->makeChange(true)),
            'namespaces_committed=true 的事件必须去重为空集——非空即双 bump'
        );
    }

    /** observer 对未带标记事件（其他动作/故障回退）保持原 bump 行为零变化。 */
    public function testObserverStillBumpsUnmarkedEvents(): void
    {
        $observer = (new ReflectionClass(ResourceChanged::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(ResourceChanged::class, 'affectedNamespaces');

        $unmarked = $method->invoke($observer, $this->makeChange(false));
        self::assertContains('global/i18n/vi_VN', $unmarked, '未标记事件必须照常 bump 叶命名空间');
        self::assertContains('global/i18n/content', $unmarked);
    }

    /**
     * 原子性验收（撕裂免疫）：bump 完成后事件派发失败 → 整事务回滚，
     * 代次行必须随业务写一并消失——绝不出现「文件回滚但代次已 bump」的撕裂。
     */
    public function testFailureAfterBumpRollsBackNamespaceGenerationsAtomically(): void
    {
        $this->events->failNextDispatch = true;
        $restored = false;
        try {
            $this->publisher->publishLocaleFile(
                'vi_VN',
                static fn(): array => ['content_sha256' => 'c', 'unchanged' => false],
                static function () use (&$restored): void {
                    $restored = true;
                },
            );
            self::fail('事件派发失败必须令发布抛出');
        } catch (\RuntimeException $e) {
            self::assertSame('dispatch_failure_probe', $e->getMessage());
        }

        self::assertTrue($restored, '失败必须执行文件恢复');
        self::assertSame([], $this->generationRows(), '回滚必须连代次写一并撤销——残留即撕裂复根');
        self::assertSame(0, $this->authorityClockRow(), '@clock 行不得残留');
        self::assertSame([], $this->spy->calls, '回滚不得有任何广播（committed 语义）');
    }

    /** 文件写盘即失败（bump 前）：恢复回调执行、零 bump、零广播。 */
    public function testPublishFileFailureRestoresAndDoesNothing(): void
    {
        $restored = false;
        try {
            $this->publisher->publishLocaleFile(
                'vi_VN',
                static function (): array {
                    throw new \RuntimeException('io failure mid-publish');
                },
                static function () use (&$restored): void {
                    $restored = true;
                },
            );
            self::fail('失败发布必须抛出');
        } catch (\RuntimeException $e) {
            self::assertSame('io failure mid-publish', $e->getMessage());
        }

        self::assertTrue($restored, '失败必须执行文件恢复');
        self::assertSame([], $this->generationRows(), '失败不得 bump');
        self::assertSame([], $this->spy->calls, '失败不得广播');
    }

    /**
     * fail-closed 原子性：代次通道故障（权威表缺席）必须令发布失败——
     * 文件恢复、修订行随事务回滚、零事件零广播。代次权威与发布共用同一逻辑
     * 连接，通道故障时发布 DML 同样必死，fail-open 无幸存场景；撕裂（文件发出去
     * 而代次静止=军规复原）比发布失败更恶。
     */
    public function testNamespaceChannelFailureFailsPublishAtomically(): void
    {
        // 代次权威表缺席 = 通道故障最简形态（insert 抛 no such table）。
        $this->connector->query('DROP TABLE namespace_versions')->fetch();
        $restored = false;

        try {
            $this->publisher->publishLocaleFile(
                'vi_VN',
                static fn(): array => ['content_sha256' => 'c', 'unchanged' => false],
                static function () use (&$restored): void {
                    $restored = true;
                },
            );
            self::fail('代次通道故障必须令发布失败（fail-closed 原子性）');
        } catch (\Throwable) {
            // 预期：bump insert 抛错 → 事务回滚。
        }

        self::assertTrue($restored, '发布失败必须执行文件恢复');
        self::assertSame(0, $this->revisionRow('vi_VN'), '修订行必须随事务回滚——残留即撕裂');
        self::assertSame([], $this->events->dispatched, '失败发布不得派发任何事件');
        self::assertSame([], $this->spy->calls, '失败发布不得广播');
    }

    /** 多 locale 连发各自独立 bump（afterCommit 键含命名空间集，不互覆）。 */
    public function testSequentialLocalesBumpIndependently(): void
    {
        $this->publishChanged('vi_VN');
        $this->publishChanged('th_TH');

        self::assertSame(
            ['global/i18n/content' => 2, 'global/i18n/th_TH' => 1, 'global/i18n/vi_VN' => 1],
            $this->generationRows(),
            'content 双 bump、叶各自独立——与连发军规口径一致'
        );
        self::assertCount(2, $this->spy->calls, '每 locale 一次独立广播');
        self::assertSame(
            ['global/i18n/content' => 1, 'global/i18n/vi_VN' => 1],
            $this->spy->calls[0][1],
            '第一次广播向量只含首 locale 本次 bump'
        );
        self::assertSame(
            ['global/i18n/content' => 2, 'global/i18n/th_TH' => 1],
            $this->spy->calls[1][1],
            '第二次广播向量只含次 locale 本次 bump（content 已推进到 2）'
        );
    }

    private function publishChanged(string $locale): bool
    {
        return $this->publisher->publishLocaleFile(
            $locale,
            static fn(): array => [
                'content_sha256' => hash('sha256', 'content-of-' . $locale),
                'unchanged' => false,
            ],
            static function (): void {
            },
        );
    }

    /** @return array<string,int> 权威表现存代次行（不含 @clock），按名排序。 */
    private function generationRows(): array
    {
        $rows = $this->connector->query('SELECT namespace, generation FROM namespace_versions')->fetch();
        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $namespace = (string)($row['namespace'] ?? '');
            if ($namespace === '' || $namespace === NamespacePath::AUTHORITY_CLOCK) {
                continue;
            }
            $result[$namespace] = (int)$row['generation'];
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    private function authorityClockRow(): int
    {
        $rows = $this->connector->query(
            "SELECT generation FROM namespace_versions WHERE namespace = '" . NamespacePath::AUTHORITY_CLOCK . "'"
        )->fetch();
        $row = is_array($rows) ? ($rows[0] ?? null) : null;
        return is_array($row) ? (int)$row['generation'] : 0;
    }

    private function revisionRow(string $locale): int
    {
        $key = hash('sha256', 'i18n_pack' . "\0" . $locale);
        $rows = $this->connector->query("SELECT revision FROM revisions WHERE resource_key = '" . $key . "'")->fetch();
        $row = is_array($rows) ? ($rows[0] ?? null) : null;
        return is_array($row) ? (int)$row['revision'] : 0;
    }

    private function makeChange(bool $committed): ResourceChange
    {
        return ResourceChange::fromArray([
            'schema_version' => ResourceChange::SCHEMA_VERSION,
            'event_id' => str_repeat('ab', 16),
            'event_name' => ResourceChange::EVENT_NAME,
            'occurred_at' => '2026-12-07T00:00:00.000000Z',
            'resource' => ['type' => 'i18n_pack', 'id' => 'vi_VN', 'action' => 'upsert', 'revision' => 1],
            'website' => ['id' => 0, 'code' => 'default', 'previous_code' => null, 'site_id' => 0],
            'impact' => [
                'namespaces' => ['global/i18n/content', 'global/i18n/vi_VN'],
                'previous_namespaces' => [],
                'urls' => [],
                'previous_urls' => [],
            ],
            'changed_fields' => ['action'],
            'before' => [],
            'after' => [
                'action' => 'dictionary-file-publish',
                'namespaces_committed' => $committed,
            ],
            'origin' => [
                'area' => 'backend',
                'entry' => 'i18n.admin.dictionary-file-publish',
                'request_id' => 'test',
                'instance' => 'test',
                'trigger_by' => ['type' => 'system', 'id' => null],
            ],
            'context' => [
                'website_id' => 0,
                'website_code' => 'default',
                'lang' => 'zh_Hans_CN',
                'currency' => 'CNY',
                'area' => 'backend',
                'timezone' => 'UTC',
                'user' => ['type' => 'system', 'id' => null],
            ],
        ]);
    }

    private function newPassthroughPipeline(): ChangedPipeline
    {
        return new class extends ChangedPipeline {
            public function __construct()
            {
            }

            public function process(ResourceChange $change): ResourceChange
            {
                return $change;
            }
        };
    }
}

final class RepublishBumpFixtureConnection extends ConnectionFactory
{
    public function __construct(private ConnectorInterface $fixtureConnector)
    {
    }

    public function getConnector(): ConnectorInterface
    {
        return $this->fixtureConnector;
    }

    public function getConfigProvider(): ConfigProvider
    {
        return $this->fixtureConnector->getConfigProvider();
    }
}

/** 与 i18n_file_publish_probe 同源：SQLite 当前 UPDATE 返回 false，按 QueryInterface 契约返真实 rowCount。 */
final class RepublishBumpFixtureRevisionQuery extends \Weline\Framework\Database\Connection\Adapter\Sqlite\Query
{
    public function __construct(private Connector $fixtureConnector)
    {
        $formatter = new \Weline\Framework\Database\Connection\Adapter\Sqlite\Dialect\SqliteIdentifierFormatter();
        parent::__construct($formatter, new \Weline\Framework\Database\Connection\Api\Sql\Dialect\DefaultTableNameStrategy($formatter, ''));
    }

    private ?array $fixtureInsert = null;

    public function insert(array $data, array|string $update_where_fields = [], string $update_fields = '', bool $ignore_primary_key = false): QueryInterface
    {
        $this->fixtureInsert = $data;
        return $this;
    }

    public function getLink(): \PDO
    {
        return $this->fixtureConnector->getLink();
    }

    public function getConnector(): ConnectorInterface
    {
        return $this->fixtureConnector;
    }

    public function fetch(string $model_class = ''): mixed
    {
        if ($this->fixtureInsert !== null) {
            $this->getLink()->exec('PRAGMA busy_timeout = 3000');
            $statement = $this->getLink()->prepare('INSERT INTO revisions(resource_key, resource_type, resource_id, revision, updated_at) VALUES (:resource_key, :resource_type, :resource_id, :revision, :updated_at) ON CONFLICT(resource_key) DO UPDATE SET resource_key = excluded.resource_key');
            $statement->execute($this->fixtureInsert);
            $this->fixtureInsert = null;
            return true;
        }
        if ($this->fetch_type === 'update') {
            $statement = $this->getLink()->prepare($this->sql);
            $statement->execute($this->bound_values);
            return $statement->rowCount();
        }
        return parent::fetch($model_class);
    }
}

final class RepublishBumpFixtureRevision extends ResourceRevision
{
    private array $row = [];
    private ?QueryInterface $fixtureQuery = null;

    public function __construct(private RepublishBumpFixtureConnection $fixtureConnection)
    {
    }

    public function getConnection()
    {
        return $this->fixtureConnection;
    }

    public function clearData(bool $with_query = true): static
    {
        $this->row = [];
        return $this;
    }

    public function getQuery(bool $keep_condition = true): QueryInterface
    {
        return $this->fixtureQuery ??= (new RepublishBumpFixtureRevisionQuery($this->fixtureConnection->getConnector()))
            ->table('revisions')->identity('resource_key');
    }

    public function getId(mixed $default = 0)
    {
        return $this->row['resource_key'] ?? $default;
    }

    public function getData(string $key = '', $index = null): mixed
    {
        return $key === '' ? $this->row : ($this->row[$key] ?? null);
    }

    public function __call($method, $args)
    {
        if ($method === 'clearQuery') {
            $this->fixtureQuery = null;
            return $this;
        }
        if ($method === 'find') {
            return $this;
        }
        if ($method === 'fetch') {
            $rows = $this->getQuery()->find()->fetch();
            $this->row = is_array($rows[0] ?? null) ? $rows[0] : (is_array($rows) ? $rows : []);
            return $this;
        }
        $this->getQuery()->$method(...$args);
        return $this;
    }
}

final class CapturingEventsManager extends EventsManager
{
    /** @var list<array{event:string,data:mixed}> */
    public array $dispatched = [];
    public bool $failNextDispatch = false;

    public function __construct()
    {
    }

    public function dispatch(string $eventName, mixed &$data = []): static
    {
        if ($this->failNextDispatch) {
            throw new \RuntimeException('dispatch_failure_probe');
        }
        $this->dispatched[] = ['event' => $eventName, 'data' => $data];
        return $this;
    }
}

/** 运行时广播间谍：实现契约，记录 publish 向量。 */
final class SpyInvalidationPublisher implements RuntimeNamespaceInvalidationPublisherInterface
{
    /** @var list<array{0:int,1:array<string,int>}> */
    public array $calls = [];

    public function publish(
        int $authorityClock,
        array $changes,
        ?string $instanceName = null,
        string $requestId = ''
    ): array {
        $this->calls[] = [$authorityClock, $changes];
        return [];
    }

    public function publishAndWait(
        int $authorityClock,
        array $changes,
        ?string $instanceName = null,
        string $requestId = '',
        float $timeout = 5.0
    ): array {
        $this->calls[] = [$authorityClock, $changes];
        return [];
    }
}
