<?php

declare(strict_types=1);

namespace Weline\Framework\Console\Console\I18n;

use Weline\Framework\Console\CommandHelper;
use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Phrase\DictionaryCollectBusyException;
use Weline\Framework\Phrase\DictionaryCollectGate;
use Weline\Framework\Phrase\DictionaryCompiler;
use Weline\Framework\Runtime\RuntimeControlBroadcasterInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;

final class Collect implements CommandInterface
{
    public const ALIASES = ['i18n:collect'];

    public function __construct(
        private readonly DictionaryCompiler $compiler,
        private readonly Printing $printing,
        private readonly ?RuntimeControlBroadcasterInterface $broadcastService = null,
    ) {
    }

    public function execute(array $args = [], array $data = []): int
    {
        $moduleName = $args['module'] ?? $args['m'] ?? $args[1] ?? null;
        $moduleName = is_string($moduleName) ? trim($moduleName) : null;

        $pruneStale = !in_array('--no-prune-stale', $args, true)
            && (($data['no-prune-stale'] ?? false) !== true)
            && (($data['prune_stale'] ?? true) !== false);

        $republishAll = in_array('--republish-all', $args, true)
            || (($data['republish_all'] ?? false) === true);

        $rewriteCsv = !in_array('--no-rewrite-csv', $args, true)
            && (($data['no-rewrite-csv'] ?? false) !== true)
            && (($data['rewrite_csv'] ?? true) !== false);
        // 批量按模块增量收集时，每模块都清缓存+广播会让 N 个模块付 N 次等待；
        // 传 --no-cache-clear 由调用方在整批结束后统一调用 flushTranslationCaches() 一次。
        $deferCacheClear = in_array('--no-cache-clear', $args, true)
            || (($data['no-cache-clear'] ?? false) === true);

        if ($moduleName !== null && $moduleName !== '') {
            $this->printing->note(__('正在收集模块：%{1}', [$moduleName]));
            // 单模块永不剥离（避免误删其它模块原词）
            $pruneStale = false;
            if (!$republishAll) {
                $this->printing->note(__('单模块默认只导出源语+en_US；全量导出请加 --republish-all'));
            }
        } else {
            $this->printing->note(__('正在收集所有模块的翻译词...'));
            if (!$pruneStale) {
                $this->printing->note(__('已跳过短语冗余原词剥离（--no-prune-stale）'));
            }
            // 全量本身导出全部发布语种
            $republishAll = true;
        }

        if (!$rewriteCsv) {
            $this->printing->note(__('已跳过模块 CSV 回写（--no-rewrite-csv）'));
        }

        try {
            $this->compiler->compile(
                $moduleName !== '' ? $moduleName : null,
                false,
                $pruneStale,
                [
                    'republish_all' => $republishAll,
                    'rewrite_csv' => $rewriteCsv,
                ],
            );
            $this->printing->success(
                $moduleName
                    ? __('模块 %{1} 语言包收集成功！', [$moduleName])
                    : __('语言包收集成功！'),
            );
        } catch (DictionaryCollectBusyException $busy) {
            $this->printing->warning($busy->getMessage());

            return 75; // EX_TEMPFAIL — duplicate launch refused
        } catch (\Throwable $throwable) {
            if (DictionaryCollectGate::isBusy($throwable)) {
                $this->printing->warning($throwable->getMessage());

                return 75;
            }
            $this->printing->error(
                $moduleName
                    ? __('模块 %{1} 语言包收集失败：%{2}', [$moduleName, $throwable->getMessage()])
                    : __('语言包收集失败：%{1}', [$throwable->getMessage()]),
            );

            return 1;
        }

        if (!$deferCacheClear) {
            $this->flushTranslationCaches();
        }

        return 0;
    }

    /**
     * 清理翻译缓存并广播到运行中的 WLS 实例（等待完成）。
     *
     * 批量收集场景（--no-cache-clear）由调用方在所有模块收集完成后调用一次。
     */
    public function flushTranslationCaches(): void
    {
        $this->printing->note(__('正在清理翻译缓存...'));
        try {
            DictionaryCompiler::clearTranslationCaches();
            $broadcaster = $this->broadcastService
                ?? ObjectManager::getInstance(RuntimeProviderResolver::class)
                    ->resolve(RuntimeControlBroadcasterInterface::class);
            if ($broadcaster instanceof RuntimeControlBroadcasterInterface) {
                $result = $broadcaster->cacheClearAndWait(null, 12.0);
                if (($result['success'] ?? false) !== true || ($result['completed'] ?? false) !== true) {
                    throw new \RuntimeException((string)($result['message'] ?? __('未知错误')));
                }
            }
            $this->printing->success(__('翻译缓存清理成功！'));
        } catch (\Throwable $exception) {
            $this->printing->warning(
                __('翻译缓存清理失败：%{1}，但翻译收集已完成', [$exception->getMessage()]),
            );
        }
    }

    public function tip(): string
    {
        return __('收集翻译词');
    }

    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            '',
            $this->tip(),
            [
                '-h, --help' => __('显示帮助信息'),
                '--module, -m' => __('仅收集指定模块'),
                '--no-prune-stale' => __('全量收集后不剥离不在收集集中的短语冗余原词'),
                '--republish-all' => __('单模块收集时仍导出全部发布语种（默认仅源语+en_US）'),
                '--no-rewrite-csv' => __('源码扫描后不回写模块 i18n/*.csv'),
                '--no-cache-clear' => __('不立即清理/广播翻译缓存（批量收集后由调用方统一清理）'),
            ],
            [],
            [],
        );
    }
}
