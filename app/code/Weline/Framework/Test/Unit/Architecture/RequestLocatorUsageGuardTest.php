<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Architecture;

use PHPUnit\Framework\TestCase;

final class RequestLocatorUsageGuardTest extends TestCase
{
    /**
     * Transitional allowlist for request-path service locator usage while the
     * framework is still migrating toward explicit Context-driven dependencies.
     */
    private const ALLOWLIST = [
        'app/code/Weline/Framework/App/Controller/BackendController.php',
        'app/code/Weline/Backend/Controller/BackendRestController.php',
        'app/code/Weline/Framework/Controller/AbstractRestController.php',
        'app/code/Weline/Framework/Controller/Core.php',
        'app/code/Weline/Framework/Controller/PcController.php',
        'app/code/Weline/Framework/Http/Observer/ResultBridgeRedirect.php',
        'app/code/Weline/Framework/Http/Request.php',
        'app/code/Weline/Framework/Http/Request/RequestAbstract.php',
        'app/code/Weline/Framework/Http/Response.php',
        'app/code/Weline/Framework/Http/Url.php',
        'app/code/Weline/Framework/Router/CacheManager.php',
        'app/code/Weline/Framework/Router/Core.php',
        'app/code/Weline/Framework/Router/Handle.php',
        'app/code/Weline/Framework/Router/Observer/CheckFullPageCache.php',
        'app/code/Weline/Framework/Router/Service/RouteUpdateService.php',
        'app/code/Weline/Framework/Router/UrlProcessor.php',
        'app/code/Weline/Framework/Runtime/SchedulerSystem.php',
        'app/code/Weline/Framework/Runtime/StateManager.php',
        'app/code/Weline/Framework/Runtime/TelemetryBroadcaster.php',
        'app/code/Weline/Framework/Runtime/WlsFiberContext.php',
        'app/code/Weline/Server/Runtime/WlsRuntime.php',

        // 缓存键/策略路径：惰性解析避免容器构造递归（与 FullPageCacheCoordinator 同因）。
        'app/code/Weline/Framework/Controller/Extra/ExtraPolicyResolver.php',
        'app/code/Weline/Framework/Controller/Extra/ExtraCollector.php',
        // 动态 provider 注册表：类名来自模块 provides，无法静态注入。
        'app/code/Weline/Framework/Controller/Extra/ExtraTypeRegistry.php',
        'app/code/Weline/Framework/Http/Fpc/FpcStoreAdapterRegistry.php',
        'app/code/Weline/Framework/Http/Fpc/FpcBypassRuleRegistry.php',
        // 错误页/安全降级：容器可能不可用，必须 fail-safe。
        'app/code/Weline/Framework/Http/ErrorPageRenderer.php',
        'app/code/Weline/Framework/Http/Security/SecurityPolicyLkgGate.php',
        'app/code/Weline/Framework/Http/Security/SecurityHeaderPolicyService.php',
        // 静态 Cookie 工具：调用早于容器就绪，且被请求内外多处使用。
        'app/code/Weline/Framework/Http/CookieScope.php',
        // 编译期/Worker 快路径：可选 provider 必须容忍缺失。
        'app/code/Weline/Framework/Http/Fpc/FpcBypassCollector.php',
        'app/code/Weline/Framework/Http/Fpc/FpcBypassFactsBuilder.php',
        'app/code/Weline/Framework/Http/Fpc/QueryBinFpcDiskPublisher.php',
        'app/code/Weline/Framework/Http/Fpc/OfflineBake/FpcOfflineBakeImporter.php',
        // 出站收尾工具：身份 provider 可选，静态路径必须容忍缺失。
        'app/code/Weline/Framework/Http/StorefrontGenerationOutbound.php',
        // 传输边界：为一次解析创建非共享 Request 实例。
        'app/code/Weline/Framework/Http/WlsRequest.php',
        // FPC 协调器：缓存键/发布路径不得依赖容器构造顺序（ProcessShared 单例）。
        'app/code/Weline/Framework/Router/FullPageCacheCoordinator.php',
        // 路径认领静态门：请求极早期（容器就绪前）按观察者声明与重写表认领，fail-open 回退空集。
        'app/code/Weline/Framework/Router/StorefrontPathClaimRegistry.php',
        // 开发工具页面：非核心请求路径。
        'app/code/Weline/Framework/Controller/Backend/Test.php',

        // ── 结构性无可注入层（2026-12-11 owner 批准，逐文件理由如下）──
        // DI 工厂：容器生成委托实例，本身就是解析边界。
        'app/code/Weline/Framework/Runtime/Resumable/Runner/RuntimeRunnerExecutionDelegateInterfaceFactory.php',
        'app/code/Weline/Framework/Runtime/Resumable/Runner/RuntimeRunnerProcessLauncherInterfaceFactory.php',
        'app/code/Weline/Framework/Runtime/Resumable/Runner/RuntimeRunnerProcessSupervisorInterfaceFactory.php',
        'app/code/Weline/Framework/Runtime/Resumable/Runner/RuntimeRunnerStoreInterfaceFactory.php',
        'app/code/Weline/Framework/Runtime/Resumable/ResumableSystemTaskRuntimeInterfaceFactory.php',
        'app/code/Weline/Framework/Runtime/Resumable/ResumableSystemTaskStarterInterfaceFactory.php',
        'app/code/Weline/Framework/Runtime/Resumable/ResumableTaskRuntimeInterfaceFactory.php',
        'app/code/Weline/Framework/Runtime/Resumable/ResumableTaskStarterInterfaceFactory.php',
        // 预加载：发生在请求容器就绪之前。
        'app/code/Weline/Framework/Runtime/Preload/WorkerPreloadManager.php',
        'app/code/Weline/Framework/Runtime/Preload/Provider/ExtensionRegistryPreloadProvider.php',
        'app/code/Weline/Framework/Runtime/Preload/Provider/EventDescriptorPreloadProvider.php',
        'app/code/Weline/Framework/Runtime/Preload/Provider/CriticalRuntimeClassPreloadProvider.php',
        // provider 解析器自身：注入自己会递归。
        'app/code/Weline/Framework/Runtime/RuntimeProviderResolver.php',
        // 动态注册表：类名来自模块 provides。
        'app/code/Weline/Framework/Runtime/ModuleProcessCacheResetterRegistry.php',
        'app/code/Weline/Framework/Runtime/ModuleRequestResetterRegistry.php',
        'app/code/Weline/Framework/Runtime/StorefrontPagePrefetchContributionRegistry.php',
        // 进程共享单例：缓存/驻留路径不得依赖容器构造顺序。
        'app/code/Weline/Framework/Runtime/StorefrontProcessL1HydrateCoordinator.php',
        // 静态 trace / 输出缓冲工具：调用点遍布请求链。
        'app/code/Weline/Framework/Runtime/RequestLifecycleTrace.php',
        'app/code/Weline/Framework/Runtime/FiberOutputBuffer.php',
        'app/code/Weline/Framework/Runtime/TemplateRenderRouteTrace.php',
        // Context 门面：静态上下文读写口。
        'app/code/Weline/Framework/Runtime/StorefrontRenderContextReader.php',
        'app/code/Weline/Framework/Runtime/StorefrontRenderContextInstaller.php',
        // 跨模块 adapter 解析。
        'app/code/Weline/Framework/Runtime/WlsRuntimeAdapterResolver.php',
        // 静态访问策略门。
        'app/code/Weline/Framework/Runtime/DeveloperAccessPolicy.php',
        // 启动引导：容器未就绪。
        'app/code/Weline/Framework/Runtime/DevToolMemoryLimitBootstrap.php',
        // 诊断工具。
        'app/code/Weline/Framework/Runtime/MemDiag.php',
        // 路由辅助 / 注解规则收集。
        'app/code/Weline/Framework/Router/Helper/Data.php',
        'app/code/Weline/Framework/Router/Service/ControllerAnnotationRulesCollector.php',
        // 控制器基类：多参构造继承链，改变生命周期风险高，重构需独立立项。
        'app/code/Weline/Framework/App/Controller/BackendPageController.php',
        'app/code/Weline/Framework/App/Controller/FrontendController.php',
        // URL Guard 统计：静态计数/快照工具，无请求依赖注入面。
        'app/code/Weline/Framework/Router/Observer/UrlGuardOverflowTracker.php',
        // 模板热路径预取优化边界：三个依赖都是 fail-open（catch → 0），构造注入会把
        // 优化项变成渲染硬依赖，风险大于收益（调用点见 StorefrontWidgetRuntimeSchedule.php:154-199）。
        'app/code/Weline/Framework/Runtime/StorefrontWidgetRuntimeSchedule.php',
    ];

    public function testCriticalRequestPathDoesNotAddNewServiceLocatorUsageOutsideAllowlist(): void
    {
        $root = \dirname(__DIR__, 7);
        $targets = [
            $root . '/app/code/Weline/Framework/App/Controller',
            $root . '/app/code/Weline/Framework/Controller',
            $root . '/app/code/Weline/Framework/Http',
            $root . '/app/code/Weline/Framework/Router',
            $root . '/app/code/Weline/Framework/Runtime',
        ];

        $violations = [];

        foreach ($targets as $target) {
            $rii = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($target));
            foreach ($rii as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = \str_replace('\\', '/', $file->getPathname());
                if (\str_contains($path, '/Test/') || \str_contains($path, '/test/') || \str_contains($path, '/UnitTest/')) {
                    continue;
                }

                $relativePath = \str_replace('\\', '/', \substr($path, \strlen(\str_replace('\\', '/', $root)) + 1));
                if (\in_array($relativePath, self::ALLOWLIST, true)) {
                    continue;
                }

                $contents = \file_get_contents($path);
                if ($contents === false) {
                    continue;
                }

                if (\preg_match('/\bObjectManager::getInstance\s*\(|\bw_obj\s*\(/', $contents) === 1) {
                    $violations[] = $relativePath;
                }
            }
        }

        self::assertSame([], $violations, "New request-path service locator usage must not appear outside the explicit migration allowlist.\n" . \implode("\n", $violations));
    }
}
