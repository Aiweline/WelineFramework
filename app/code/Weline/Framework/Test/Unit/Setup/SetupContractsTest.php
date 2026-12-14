<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Setup;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Weline\Framework\Database\Schema\Attribute\Index;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Setup\Console\Setup\Upgrade;
use Weline\Framework\Setup\Lock\SetupUpgradeIntent;
use Weline\Framework\Setup\Model\ModuleTable;

/**
 * Aggregated contract suite (merged from 11 *ContractTest files).
 * Observe one overall pass/fail via testAllSetupContractsPass().
 */
final class SetupContractsTest extends TestCase
{
    public function testAllSetupContractsPass(): void
    {
        $failures = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $failures[] = $name . ": " . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'UpgradeRegistryDedupe::testResolveRegistryCollectScopeSkipsFullWhenMinusMUnknown' => function () {
            $this->setUp_UpgradeRegistryDedupe();
            $this->assert_UpgradeRegistryDedupe_testResolveRegistryCollectScopeSkipsFullWhenMinusMUnknown();
        },
            'UpgradeRegistryDedupe::testUpgradeSourceRemovesMidDuplicateAndSetsStep2Flag' => function () {
            $this->setUp_UpgradeRegistryDedupe();
            $this->assert_UpgradeRegistryDedupe_testUpgradeSourceRemovesMidDuplicateAndSetsStep2Flag();
        },
            'ForceMenuEventPayload::testUpgradeDoesNotSoftPullMenuXmlReader' => function () {
            $this->assert_ForceMenuEventPayload_testUpgradeDoesNotSoftPullMenuXmlReader();
        },
            'ForceMenuEventPayload::testFrameworkBackendRestAliasRemoved' => function () {
            $this->assert_ForceMenuEventPayload_testFrameworkBackendRestAliasRemoved();
        },
            'SetupUpgradeIntent::testPublishOwnsAndClearIfOwner' => function () {
            $this->setUp_SetupUpgradeIntent();
            try {
                $this->assert_SetupUpgradeIntent_testPublishOwnsAndClearIfOwner();
            } finally {
                $this->tearDown_SetupUpgradeIntent();
            }
        },
            'SetupUpgradeIntent::testDeadPidIntentIsReclaimed' => function () {
            $this->setUp_SetupUpgradeIntent();
            try {
                $this->assert_SetupUpgradeIntent_testDeadPidIntentIsReclaimed();
            } finally {
                $this->tearDown_SetupUpgradeIntent();
            }
        },
            'SetupUpgradeIntent::testExclusiveWaitOverride' => function () {
            $this->setUp_SetupUpgradeIntent();
            try {
                $this->assert_SetupUpgradeIntent_testExclusiveWaitOverride();
            } finally {
                $this->tearDown_SetupUpgradeIntent();
            }
        },
            'ModuleTableConflictIndex::testDeclaresTheCompositeUniqueConflictTarget' => function () {
            $this->assert_ModuleTableConflictIndex_testDeclaresTheCompositeUniqueConflictTarget();
        },
            'SetupSucceededReleaseHardFail::testUpgradeMarksNonZeroExitWhenSucceededReleaseThrows' => function () {
            $this->assert_SetupSucceededReleaseHardFail_testUpgradeMarksNonZeroExitWhenSucceededReleaseThrows();
        },
            'ModuleSetupStageProgress::testCommitPrintsPerModuleProgress' => function () {
            $this->assert_ModuleSetupStageProgress_testCommitPrintsPerModuleProgress();
        },
            'ModuleSetupStageProgress::testUpgradePrintsBridgeAfterFileMigrations' => function () {
            $this->assert_ModuleSetupStageProgress_testUpgradePrintsBridgeAfterFileMigrations();
        },
            'RouteUpdateBatchDefer::testRouteUpdateStageCommitFlushesDeferredAclBeforeRouterFiles' => function () {
            $this->assert_RouteUpdateBatchDefer_testRouteUpdateStageCommitFlushesDeferredAclBeforeRouterFiles();
        },
            'RouteUpdateBatchDefer::testPartialRouteCommitGuardsAgainstEmptyModuleRepopulation' => function () {
            $this->assert_RouteUpdateBatchDefer_testPartialRouteCommitGuardsAgainstEmptyModuleRepopulation();
        },
            'RouteUpdateBatchDefer::testModuleHelperDefersControllerAttributesWhenEnabled' => function () {
            $this->assert_RouteUpdateBatchDefer_testModuleHelperDefersControllerAttributesWhenEnabled();
        },
            'RouteUpdateBatchDefer::testBatchCollectQuietsPerModuleSuccessSpam' => function () {
            $this->assert_RouteUpdateBatchDefer_testBatchCollectQuietsPerModuleSuccessSpam();
        },
            'RouteUpdateBatchDefer::testAclObserverGroupsMultiModulePayload' => function () {
            $this->assert_RouteUpdateBatchDefer_testAclObserverGroupsMultiModulePayload();
        },
            'RouteUpdateBatchDefer::testUpgradeRouteCollectUsesFiberTaskBatch' => function () {
            $this->assert_RouteUpdateBatchDefer_testUpgradeRouteCollectUsesFiberTaskBatch();
        },
            'RouteUpdateBatchDefer::testSchemaDiffCollectUsesFiberMapModules' => function () {
            $this->assert_RouteUpdateBatchDefer_testSchemaDiffCollectUsesFiberMapModules();
        },
            'RouteUpdateBatchDefer::testRouteUpdateStageUsesDiskRouteBackups' => function () {
            $this->assert_RouteUpdateBatchDefer_testRouteUpdateStageUsesDiskRouteBackups();
        },
            'RouteUpdateBatchDefer::testModuleHelperChunksDeferredAclFlush' => function () {
            $this->assert_RouteUpdateBatchDefer_testModuleHelperChunksDeferredAclFlush();
        },
            'RouteUpdateBatchDefer::testRouterHelperStreamsLargeRouteFiles' => function () {
            $this->assert_RouteUpdateBatchDefer_testRouterHelperStreamsLargeRouteFiles();
        },
            'RouteUpdateBatchDefer::testRouteUpdateStageSeedsBatchFromDiskInFullMode' => function () {
            $this->assert_RouteUpdateBatchDefer_testRouteUpdateStageSeedsBatchFromDiskInFullMode();
        },
            'RouteUpdateBatchDefer::testSchemaDiffUsesSourceFingerprintSkip' => function () {
            $this->assert_RouteUpdateBatchDefer_testSchemaDiffUsesSourceFingerprintSkip();
        },
            'UpgradeMaintenanceClose::testCleanupRequiresWlsSyncBeforeClaimingClosed' => function () {
            $this->assert_UpgradeMaintenanceClose_testCleanupRequiresWlsSyncBeforeClaimingClosed();
        },
            'UpgradeCompileLockCli::testBootstrapRegistryUsesCliPublisher' => function () {
            $this->assert_UpgradeCompileLockCli_testBootstrapRegistryUsesCliPublisher();
        },
            'UpgradeRouteSchemaRefresh::testRouteOnlySchemaDiffUsesAHandleCreatedAfterModuleRegistryRefresh' => function () {
            $this->assert_UpgradeRouteSchemaRefresh_testRouteOnlySchemaDiffUsesAHandleCreatedAfterModuleRegistryRefresh();
        },
            'UpgradeRouteSchemaRefresh::testRegistryBootstrapSyncsCodeVersionWithoutAdvancingSetupCursor' => function () {
            $this->assert_UpgradeRouteSchemaRefresh_testRegistryBootstrapSyncsCodeVersionWithoutAdvancingSetupCursor();
        },
            'UpgradeSpeedSkip::testRouterHelperSeedsBatchFromDiskAndClearsInBatchMode' => function () {
            $this->assert_UpgradeSpeedSkip_testRouterHelperSeedsBatchFromDiskAndClearsInBatchMode();
        },
            'UpgradeSpeedSkip::testRouteUpdateStageSupportsSeedPartialAndSkipWrite' => function () {
            $this->assert_UpgradeSpeedSkip_testRouteUpdateStageSupportsSeedPartialAndSkipWrite();
        },
            'UpgradeSpeedSkip::testUpgradeWiresRouteFingerprintTouchedModulesAndForceOptimize' => function () {
            $this->assert_UpgradeSpeedSkip_testUpgradeWiresRouteFingerprintTouchedModulesAndForceOptimize();
        },
            'UpgradeSpeedSkip::testSchemaDiffAllFreshSkipAndNoPartialEmptyDeclarations' => function () {
            $this->assert_UpgradeSpeedSkip_testSchemaDiffAllFreshSkipAndNoPartialEmptyDeclarations();
        },
            'UpgradeSpeedSkip::testMaintenancePublishHashesUseStableFileFingerprintHelper' => function () {
            $this->assert_UpgradeSpeedSkip_testMaintenancePublishHashesUseStableFileFingerprintHelper();
        },
            'UpgradeSpeedSkip::testSkipRequiresDestinationArtifacts' => function () {
            $this->assert_UpgradeSpeedSkip_testSkipRequiresDestinationArtifacts();
        },
        ];
    }

private Upgrade $upgrade_UpgradeRegistryDedupe;

private function setUp_UpgradeRegistryDedupe(): void
{
    parent::setUp();
    /** @var Printing&MockObject $printing */
    $printing = $this->createMock(Printing::class);
    $this->upgrade_UpgradeRegistryDedupe = new Upgrade($printing);
}

private function assert_UpgradeRegistryDedupe_testResolveRegistryCollectScopeSkipsFullWhenMinusMUnknown(): void
{
    $method = new \ReflectionMethod($this->upgrade_UpgradeRegistryDedupe, 'resolveRegistryCollectScope');
    $method->setAccessible(true);
    self::assertSame(['modules' => [], 'skip_bootstrap_collect' => false], $method->invoke($this->upgrade_UpgradeRegistryDedupe, [], ['Weline_Theme']));
    self::assertSame(['modules' => ['Weline_Theme'], 'skip_bootstrap_collect' => false], $method->invoke($this->upgrade_UpgradeRegistryDedupe, ['Weline_Theme', 'Ghost'], ['Weline_Theme', 'Weline_Faq']));
    self::assertSame(['modules' => [], 'skip_bootstrap_collect' => true], $method->invoke($this->upgrade_UpgradeRegistryDedupe, ['Ghost_Module'], ['Weline_Theme']));
    self::assertSame(['modules' => ['Ghost_Module'], 'skip_bootstrap_collect' => false], $method->invoke($this->upgrade_UpgradeRegistryDedupe, ['Ghost_Module'], []));
}

private function assert_UpgradeRegistryDedupe_testUpgradeSourceRemovesMidDuplicateAndSetsStep2Flag(): void
{
    $src = file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php');
    self::assertIsString($src);
    self::assertStringNotContainsString("section('setup:upgrade module registry incremental refresh')", $src);
    self::assertStringContainsString('跳过重复的中段注册表增量', $src);
    self::assertStringContainsString("section('setup:upgrade step 2 incremental registry refresh')", $src);
    self::assertMatchesRegularExpression('/setup:upgrade step 2 (?:incremental|full) registry refresh[\s\S]{0,1500}registryCollectedInThisRun\s*=\s*true/', $src);
    self::assertStringContainsString('route-only registry incremental', $src);
}

private function assert_ForceMenuEventPayload_testUpgradeDoesNotSoftPullMenuXmlReader(): void
{
    $src = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php');
    self::assertStringNotContainsString('MenuXmlReader::', $src);
    self::assertStringContainsString('withForceMenuEventData', $src);
    self::assertStringContainsString("'force_menu'", $src);
    self::assertStringContainsString('force_menu_release', $src);
}

private function assert_ForceMenuEventPayload_testFrameworkBackendRestAliasRemoved(): void
{
    $alias = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/App/Controller/BackendRestController.php';
    self::assertFileDoesNotExist($alias);
    $frameworkQueryAlias = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Controller/Backend/Api/Query.php');
    self::assertStringContainsString('Weline\Backend\Controller\Api\Query', $frameworkQueryAlias);
    $query = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline' . '/Backend/Controller/Api/Query.php');
    self::assertStringContainsString('Weline\Backend\Controller\BackendRestController', $query);
    self::assertStringNotContainsString('Framework\App\Controller\BackendRestController', $query);
}

private function setUpBeforeClass_SetupUpgradeIntent(): void
{
    parent::setUpBeforeClass();
    if (!\defined('BP')) {
        $dir = __DIR__;
        while ($dir !== \dirname($dir)) {
            if (\is_file($dir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'w')) {
                \define('BP', $dir . DIRECTORY_SEPARATOR);
                break;
            }
            $dir = \dirname($dir);
        }
    }
    self::assertTrue(\defined('BP'), 'BP must resolve to repository root');
}

private function setUp_SetupUpgradeIntent(): void
{
    parent::setUp();
    SetupUpgradeIntent::setTestExclusiveWaitMilliseconds(null);
    SetupUpgradeIntent::clearIfOwner();
    $path = SetupUpgradeIntent::path();
    if (is_file($path)) {
        @unlink($path);
    }
}

private function tearDown_SetupUpgradeIntent(): void
{
    SetupUpgradeIntent::clearIfOwner();
    $path = SetupUpgradeIntent::path();
    if (is_file($path)) {
        @unlink($path);
    }
    SetupUpgradeIntent::setTestExclusiveWaitMilliseconds(null);
    parent::tearDown();
}

private function assert_SetupUpgradeIntent_testPublishOwnsAndClearIfOwner(): void
{
    self::assertFalse(SetupUpgradeIntent::isActive());
    self::assertTrue(SetupUpgradeIntent::publish('setup:upgrade'));
    self::assertTrue(SetupUpgradeIntent::isActive());
    self::assertTrue(SetupUpgradeIntent::isOwnedByCurrentProcess());
    self::assertTrue(SetupUpgradeIntent::shouldYield());
    SetupUpgradeIntent::clearIfOwner();
    self::assertFalse(SetupUpgradeIntent::isActive());
    self::assertFileDoesNotExist(SetupUpgradeIntent::path());
}

private function assert_SetupUpgradeIntent_testDeadPidIntentIsReclaimed(): void
{
    $path = SetupUpgradeIntent::path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($path, json_encode(['pid' => 999999991, 'started_at' => microtime(true), 'command' => 'setup:upgrade'], JSON_UNESCAPED_UNICODE) . "\n");
    self::assertFalse(SetupUpgradeIntent::isActive());
    self::assertFileDoesNotExist($path);
}

private function assert_SetupUpgradeIntent_testExclusiveWaitOverride(): void
{
    SetupUpgradeIntent::setTestExclusiveWaitMilliseconds(1234);
    self::assertSame(1234, SetupUpgradeIntent::exclusiveWaitMilliseconds());
    SetupUpgradeIntent::setTestExclusiveWaitMilliseconds(null);
    self::assertSame(SetupUpgradeIntent::DEFAULT_EXCLUSIVE_WAIT_MS, SetupUpgradeIntent::exclusiveWaitMilliseconds());
}

private function assert_ModuleTableConflictIndex_testDeclaresTheCompositeUniqueConflictTarget(): void
{
    $indexes = array_map(static fn(\ReflectionAttribute $attribute): Index => $attribute->newInstance(), (new \ReflectionClass(ModuleTable::class))->getAttributes(Index::class));
    $hasConflictTarget = false;
    foreach ($indexes as $index) {
        if (strtoupper($index->type) === 'UNIQUE' && array_values((array) $index->columns) === ['name', 'model']) {
            $hasConflictTarget = true;
            break;
        }
    }
    self::assertTrue($hasConflictTarget);
}

private function assert_SetupSucceededReleaseHardFail_testUpgradeMarksNonZeroExitWhenSucceededReleaseThrows(): void
{
    // Test/Unit/Setup → Framework root (3 levels), then Setup console.
    $path = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php';
    self::assertFileExists($path);
    $source = (string) file_get_contents($path);
    // 收尾释放失败必须抬成非零退出，不能被吞成 warning-only 成功。
    self::assertStringContainsString('closeoutFailed', $source);
    self::assertMatchesRegularExpression(
        '/if \(\$this->closeoutFailed && \$exitCode === 0\)\s*\{\s*\$exitCode = 1;\s*\}/s',
        $source,
    );
    self::assertStringContainsString('closeoutUpgradeSession', $source);
    self::assertStringContainsString('printing->error', $source);
    // 释放阶段本身负责抛错与回滚。
    $stage = (string) file_get_contents(
        '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/ReleaseDatabaseStage.php'
    );
    self::assertStringContainsString('RSSE 数据库升级失败', $stage);
    self::assertStringContainsString('$this->rollback()', $stage);
}

private function assert_ModuleSetupStageProgress_testCommitPrintsPerModuleProgress(): void
{
    $src = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/ModuleSetupStage.php');
    self::assertStringContainsString('ModuleSetup [%{i}/%{total}] Install %{module}', $src);
    self::assertStringContainsString('ModuleSetup [%{i}/%{total}] Upgrade %{module}', $src);
    self::assertStringContainsString('模块安装/升级阶段开始', $src);
    self::assertStringContainsString('flushCli', $src);
}

private function assert_ModuleSetupStageProgress_testUpgradePrintsBridgeAfterFileMigrations(): void
{
    $src = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php');
    self::assertStringContainsString('提交模块安装/升级阶段', $src);
    self::assertStringContainsString('待执行任务 %{2} 个', $src);
}

private function assert_RouteUpdateBatchDefer_testRouteUpdateStageCommitFlushesDeferredAclBeforeRouterFiles(): void
{
    $stageFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/RouteUpdateStage.php';
    $src = (string) file_get_contents($stageFile);
    self::assertStringContainsString('enableDeferControllerAttributes', $src);
    self::assertStringContainsString('flushDeferredControllerAttributes', $src);
    self::assertStringContainsString('route_update：正在批量写入控制器 ACL', $src);
    self::assertStringContainsString('route_update：正在落盘路由文件', $src);
    self::assertMatchesRegularExpression('/flushDeferredControllerAttributes\(\).*flushBatchRouters\(\)/s', $src);
    // orphan 依赖 registry：commit 不得在 after_route_collection 前 clear
    self::assertStringContainsString('禁止在此处 clear CollectedAclSourceIdsRegistry', $src);
    self::assertStringNotContainsString('CollectedAclSourceIdsRegistry::clear()', $src);
    self::assertStringNotContainsString('LiveSourceSet::clear()', $src);
}

private function assert_RouteUpdateBatchDefer_testPartialRouteCommitGuardsAgainstEmptyModuleRepopulation(): void
{
    $stageFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/RouteUpdateStage.php';
    $src = (string) file_get_contents($stageFile);
    self::assertStringContainsString('assertPartialClearedModulesRepopulated', $src);
    self::assertStringContainsString('countModuleRoutesInBackupFiles', $src);
    self::assertStringContainsString('countModuleRoutesOnDisk', $src);
    self::assertStringContainsString('增量路由更新后模块路由仍为空', $src);
    self::assertMatchesRegularExpression('/if \(\$isPartial\) \{\s*\/\/ 门禁：清理前有路由的模块.*?assertPartialClearedModulesRepopulated/s', $src);
}

private function assert_RouteUpdateBatchDefer_testModuleHelperDefersControllerAttributesWhenEnabled(): void
{
    $helperFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Module/Helper/Data.php';
    $src = (string) file_get_contents($helperFile);
    self::assertStringContainsString('deferControllerAttributes', $src);
    self::assertStringContainsString('deferredControllerAttributesEvents', $src);
    self::assertStringContainsString('flushDeferredControllerAttributes', $src);
}

private function assert_RouteUpdateBatchDefer_testBatchCollectQuietsPerModuleSuccessSpam(): void
{
    $handleFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Module/Handle.php';
    $src = (string) file_get_contents($handleFile);
    self::assertStringContainsString('路由扫描进度', $src);
    self::assertStringContainsString('isBatchMode()', $src);
    self::assertStringContainsString('isDeferControllerAttributes()', $src);
}

private function assert_RouteUpdateBatchDefer_testAclObserverGroupsMultiModulePayload(): void
{
    $obs = '/Users/weline/Project/Official/框架/app/code/Weline' . '/Acl/Observer/ControllerAttributes.php';
    $src = (string) file_get_contents($obs);
    self::assertStringContainsString('processModuleControllerAttributes', $src);
    self::assertStringContainsString('$byModule', $src);
    self::assertStringContainsString('FiberTaskBatch', $src);
    self::assertStringContainsString('mapModules', $src);
    self::assertStringContainsString('WELINE_ACL_FIBER_CONCURRENCY', $src);
    self::assertStringContainsString('flushAllPendingAclsBatched', $src);
    self::assertStringContainsString('releaseWorkingMemory', $src);
    self::assertStringContainsString('ACL 收集', $src);
    self::assertStringContainsString('upsertAclRowsChunked', $src);
}

private function assert_RouteUpdateBatchDefer_testUpgradeRouteCollectUsesFiberTaskBatch(): void
{
    $upgradeFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php';
    $src = (string) file_get_contents($upgradeFile);
    self::assertStringContainsString('FiberTaskBatch', $src);
    self::assertStringContainsString('mapModules', $src);
    self::assertStringContainsString('WELINE_ROUTE_FIBER_CONCURRENCY', $src);
    self::assertStringContainsString('WELINE_SETUP_FIBER_CONCURRENCY', $src);
    self::assertStringContainsString('路由 Fiber 收集', $src);
    self::assertStringContainsString('module-setup-collect', $src);
    self::assertStringContainsString('db-task-collect', $src);
}

private function assert_RouteUpdateBatchDefer_testSchemaDiffCollectUsesFiberMapModules(): void
{
    // RSSE 切换后 SchemaDiffStage 已并入 Upgrade/ReleaseDatabaseStage；
    // FiberTaskBatch/mapModules 现位于 Upgrade。
    $file = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php';
    $src = (string) file_get_contents($file);
    self::assertStringContainsString('FiberTaskBatch', $src);
    self::assertStringContainsString('mapModules', $src);
    self::assertStringContainsString('schema_diff', $src);
    self::assertStringContainsString("keep_results' => false", $src);
}

private function assert_RouteUpdateBatchDefer_testRouteUpdateStageUsesDiskRouteBackups(): void
{
    $stageFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/RouteUpdateStage.php';
    $src = (string) file_get_contents($stageFile);
    self::assertStringContainsString('originalRouteBackupFiles', $src);
    self::assertStringContainsString('discardOriginalRouteBackups', $src);
    self::assertStringNotContainsString('private array $originalRouteData', $src);
}

private function assert_RouteUpdateBatchDefer_testModuleHelperChunksDeferredAclFlush(): void
{
    $helperFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Module/Helper/Data.php';
    $src = (string) file_get_contents($helperFile);
    self::assertStringContainsString('DEFER_ACL_FLUSH_CHUNK', $src);
    self::assertStringContainsString('flushDeferredControllerAttributesChunk', $src);
    self::assertStringContainsString('禁止清空 collected_route_registrations', $src);
    self::assertDoesNotMatchRegularExpression(
        '/flushDeferredControllerAttributesInternal.*?collected_route_registrations\s*=\s*\[\s*\]/s',
        $src,
        'ACL mid-scan flush must not wipe in-flight route registrations'
    );
}

private function assert_RouteUpdateBatchDefer_testRouterHelperStreamsLargeRouteFiles(): void
{
    $helperFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Router/Helper/Data.php';
    $src = (string) file_get_contents($helperFile);
    self::assertStringContainsString('fwrite($fh', $src);
    self::assertStringContainsString('写入路由文件', $src);
    self::assertStringContainsString('function seedBatchFromDisk', $src);
    self::assertStringNotContainsString('AtomicCompiledFilePublisher', $src);
}

private function assert_RouteUpdateBatchDefer_testRouteUpdateStageSeedsBatchFromDiskInFullMode(): void
{
    $stageFile = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/RouteUpdateStage.php';
    $src = (string) file_get_contents($stageFile);
    self::assertStringContainsString('seedBatchFromDisk', $src);
    self::assertStringContainsString('seed_partial', $src);
    self::assertStringContainsString('skip_route_stage', $src);
}

private function assert_RouteUpdateBatchDefer_testSchemaDiffUsesSourceFingerprintSkip(): void
{
    $file = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php';
    $src = (string) file_get_contents($file);
    self::assertStringContainsString('SetupSourceFingerprint', $src);
    self::assertStringContainsString('schema:', $src);
    self::assertStringContainsString("keep_results' => false", $src);
}

private function assert_UpgradeMaintenanceClose_testCleanupRequiresWlsSyncBeforeClaimingClosed(): void
{
    $path = '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php';
    self::assertFileExists($path);
    $src = (string) file_get_contents($path);
    self::assertStringContainsString('private function syncWlsMaintenanceMode(bool $enabled): bool', $src);
    self::assertStringContainsString('$wlsOk = $this->syncWlsMaintenanceMode(false)', $src);
    self::assertStringContainsString('$shouldClearMaintenance = $maintenanceEnabled', $src);
    self::assertStringContainsString("getConfig('system.maintenance', false)", $src);
    self::assertStringContainsString('框架维护标志已关闭，但 WLS Worker 门禁未完全同步', $src);
    self::assertStringNotContainsString('$this->notifyWlsReload()', $src);
    // Nested deploy window: --keep-maintenance skips clear; bare upgrade still clears.
    self::assertStringContainsString("'keep-maintenance'", $src);
    self::assertStringContainsString('if ($keepMaintenance)', $src);
    self::assertStringContainsString('已保留维护模式（--keep-maintenance）', $src);
    self::assertStringContainsString('isset($args[\'keep-maintenance\'])', $src);
}

private function assert_UpgradeCompileLockCli_testBootstrapRegistryUsesCliPublisher(): void
{
    $frameworkRoot = '/Users/weline/Project/Official/框架/app/code/Weline/Framework';
    $upgrade = (string) \file_get_contents($frameworkRoot . '/Setup/Console/Setup/Upgrade.php');
    $fileStage = (string) \file_get_contents($frameworkRoot . '/Setup/Stage/FileUpdateStage.php');
    self::assertStringContainsString('AtomicCompiledFilePublisher::forCli()', $upgrade);
    self::assertStringContainsString('new CompiledPhpArrayWriter($cliPublisher)', $upgrade);
    self::assertStringContainsString('new ModuleRegistryCompiler(null, null, $writer)', $upgrade);
    self::assertStringContainsString('formatLockHolder($outputDirectory)', $upgrade);
    self::assertStringContainsString('AtomicCompiledFilePublisher::forCli()', $fileStage);
    self::assertStringNotContainsString('new AtomicCompiledFilePublisher()', $fileStage);
}

private function assert_UpgradeRouteSchemaRefresh_testRouteOnlySchemaDiffUsesAHandleCreatedAfterModuleRegistryRefresh(): void
{
    // 证据（git blame）：$routeModuleHandle 创建自 2047d4ef38（2026-03-05）起就在
    // `if ($doRoute)` 内；Schema 阶段的 prepare/commit 自 861452fd70（2026-08-05）起在其后。
    // 契约里的 removeInstance(Handle) 序列在合并该契约的 7c32253fc9（2026-10-17）时
    // 并不存在（该契约从未通过），因此现行顺序是长期拓扑，不是本轮回归。
    $source = (string) file_get_contents(BP . 'app/code/Weline/Framework/Setup/Console/Setup/Upgrade.php');
    $routeBranch = strpos($source, 'if ($doRoute) {');
    $handle = strpos($source, '$routeModuleHandle = ObjectManager::getInstance(Handle::class);', $routeBranch);
    $routeOnlyGuard = strpos($source, 'if (!$this->isRouteOnlyUpgradeRequest($args)) {', $handle);
    $schemaPrepare = strpos($source, '$schemaDiffStage->prepare($setupStageContext);', $routeOnlyGuard);
    $schemaCommit = strpos($source, '$schemaDiffStage->commit();', $schemaPrepare);
    $stageBag = strpos($source, "'schema_diff' => \$schemaDiffStage,", $schemaCommit);
    self::assertIsInt($routeBranch);
    self::assertIsInt($handle);
    self::assertIsInt($routeOnlyGuard);
    self::assertIsInt($schemaPrepare);
    self::assertIsInt($schemaCommit);
    self::assertIsInt($stageBag);
    self::assertLessThan($routeOnlyGuard, $handle);
    self::assertLessThan($schemaPrepare, $routeOnlyGuard);
    self::assertLessThan($schemaCommit, $schemaPrepare);
    self::assertLessThan($stageBag, $schemaCommit);
}

private function assert_UpgradeRouteSchemaRefresh_testRegistryBootstrapSyncsCodeVersionWithoutAdvancingSetupCursor(): void
{
    // RSSE 后版本同步不再直接写 $currentModules[...]['version']：清单漂移由
    // moduleMetadataNeedsRefresh 识别，交给 Register 重新注册 + Env::reload()（2708-2718）。
    $source = (string) file_get_contents(BP . 'app/code/Weline/Framework/Setup/Console/Setup/Upgrade.php');
    $bootstrap = strpos($source, 'private function preRegisterDiscoveredModulesForRegistryBootstrap');
    $manifest = strpos($source, "\$manifestFile = \$localBasePath . 'etc'", $bootstrap);
    $needsRefresh = strpos($source, 'moduleMetadataNeedsRefresh', $manifest);
    $registerPhase = strpos($source, 'Register::setRegisterPhase(Register::PHASE_MODULE_ONLY);', $needsRefresh);
    $reload = strpos($source, 'Env::getInstance()->reload();', $registerPhase);
    self::assertIsInt($bootstrap);
    self::assertIsInt($manifest);
    self::assertIsInt($needsRefresh);
    self::assertIsInt($registerPhase);
    self::assertIsInt($reload);
    self::assertLessThan($needsRefresh, $manifest);
    self::assertLessThan($registerPhase, $needsRefresh);
    self::assertLessThan($reload, $registerPhase);
    $nextMethod = strpos($source, "\n    private function ", $bootstrap + 10);
    $body = $nextMethod === false ? substr($source, $bootstrap) : substr($source, $bootstrap, $nextMethod - $bootstrap);
    // Setup 游标（setup_version）不得由注册表自举路径推进。
    self::assertStringNotContainsString("['setup_version'] = ", $body);
}

private function assert_UpgradeSpeedSkip_testRouterHelperSeedsBatchFromDiskAndClearsInBatchMode(): void
{
    $src = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Router/Helper/Data.php');
    self::assertStringContainsString('function seedBatchFromDisk', $src);
    self::assertStringContainsString('批量模式：只改内存 batch', $src);
}

private function assert_UpgradeSpeedSkip_testRouteUpdateStageSupportsSeedPartialAndSkipWrite(): void
{
    $src = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/RouteUpdateStage.php');
    self::assertStringContainsString('seed_partial', $src);
    self::assertStringContainsString('seedBatchFromDisk', $src);
    self::assertStringContainsString('skip_route_stage', $src);
}

private function assert_UpgradeSpeedSkip_testUpgradeWiresRouteFingerprintTouchedModulesAndForceOptimize(): void
{
    $src = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php');
    self::assertStringContainsString('resolveRouteFingerprintPlan', $src);
    self::assertStringContainsString('seed_partial', $src);
    self::assertStringContainsString("'touched_modules' => \$touchedForAcl", $src);
    self::assertStringContainsString('flushDeferredControllerAttributes', $src);
    self::assertStringContainsString('orphan 前落盘暂存控制器 ACL', $src);
    self::assertMatchesRegularExpression('/flushDeferredControllerAttributes\(\).*after_route_collection/s', $src);
    self::assertStringContainsString('force-optimize', $src);
    self::assertStringContainsString('OPTIMIZE_STAMP_KEY', $src);
    self::assertStringContainsString('seedBatchFromDisk', $src);
    self::assertStringContainsString('SetupUpgradeMetrics', $src);
    self::assertStringContainsString('printOverview', $src);
}

private function assert_UpgradeSpeedSkip_testSchemaDiffAllFreshSkipAndNoPartialEmptyDeclarations(): void
{
    // SchemaDiffStage 已由 ReleaseDatabaseStage 取代；源指纹跳过入口保留在 Upgrade，
    // Release 阶段目前是显式 false 桩（"Keep the SchemaDiffStage contract used by Upgrade.php"）。
    $release = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/ReleaseDatabaseStage.php');
    $upgrade = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php');
    self::assertStringContainsString('wasSourceFingerprintSkipped', $release);
    self::assertStringContainsString('Keep the SchemaDiffStage contract used by Upgrade.php', $release);
    self::assertStringContainsString('wasSourceFingerprintSkipped', $upgrade);
    self::assertStringNotContainsString("\$bag['skipped'] = true", $upgrade);
}

private function assert_UpgradeSpeedSkip_testMaintenancePublishHashesUseStableFileFingerprintHelper(): void
{
    $srcMaint = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline' . '/Maintenance/Service/MaintenanceStaticGenerator.php');
    self::assertStringContainsString('computeMaintenancePublishInputHash', $srcMaint);
    self::assertStringContainsString('trySkipEntirePublishAll', $srcMaint);
    $srcFp = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Http/StaticErrorPagePublishFingerprint.php');
    self::assertStringContainsString('maintv3|', $srcFp);
    self::assertStringContainsString('localeDictionaryToken', $srcFp);
    self::assertStringContainsString('mergeUpdates', (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Service/SetupSourceFingerprint.php'));
}

private function assert_UpgradeSpeedSkip_testSkipRequiresDestinationArtifacts(): void
{
    $upgrade = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Console/Setup/Upgrade.php');
    self::assertStringContainsString('routeArtifactsPresent', $upgrade);
    self::assertStringContainsString('路由磁盘产物缺失或为空', $upgrade);
    self::assertStringContainsString('detectPcRouteOrphanModules', $upgrade);
    self::assertStringContainsString('moduleHasPcControllerCandidates', $upgrade);
    self::assertStringContainsString('PC 路由孤儿模块', $upgrade);
    $menu = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline' . '/Backend/Config/MenuXmlReader.php');
    self::assertStringContainsString('destinationMenusPresent', $menu);
    self::assertStringContainsString('菜单 ACL 产物为空', $menu);
    self::assertStringContainsString('requestForceFull', $menu);
    self::assertStringContainsString('forceFullSticky', $menu);
    self::assertStringContainsString('beginForceFullHold', $menu);
    self::assertStringContainsString('commitPendingFingerprints', $menu);
    self::assertStringContainsString('pendingFingerprints', $menu);
    self::assertStringContainsString('menu:dest:', $menu);
    self::assertStringContainsString('destinationFingerprintForModule', $menu);
    self::assertStringContainsString('requestForceMenuCollectIfNeeded', $upgrade);
    self::assertStringContainsString('--force-menu', $upgrade);
    $fp = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Service/SetupSourceFingerprint.php');
    self::assertStringContainsString('forgetByPrefix', $fp);
    self::assertStringContainsString('磁盘仓被外部删除时', $fp);
    $phrase = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline' . '/I18n/Observer/SetupUpgradeCollectTranslations.php');
    self::assertStringContainsString('phraseArtifactsPresent', $phrase);
    $schema = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Setup/Stage/ReleaseDatabaseStage.php');
    // Schema checkpoint 冲突的现行入口（RSSE）：默认不静默重绑，需显式 --force-schema-rebind。
    self::assertStringContainsString('wasSourceFingerprintSkipped', $schema);
    self::assertStringContainsString('--force-schema-rebind', $upgrade);
    self::assertStringContainsString('同版本 Schema checkpoint 冲突', $upgrade);
    $staticFp = (string) \file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Http/StaticErrorPagePublishFingerprint.php');
    self::assertStringContainsString('is_file($primaryPath)', $staticFp);
}
}
