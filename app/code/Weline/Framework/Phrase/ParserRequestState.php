<?php

declare(strict_types=1);

namespace Weline\Framework\Phrase;

/**
 * Per-request Phrase bag (Fiber / RequestContext scoped).
 *
 * Process-static copies of these fields race under concurrent WLS Fibers and
 * cause cross-locale __() / document-title bleed (e.g. zh title → "Guide").
 */
final class ParserRequestState
{
    public ?string $wordsId = null;

    public ?string $wordsKey = null;

    public ?string $layeredWordsId = null;

    public ?string $layeredWordsKey = null;

    /** @var array<string, mixed>|null */
    public ?array $layeredWords = null;

    public ?string $layeredWordsSignature = null;

    /** @var array<string, string> */
    public array $translatedWords = [];

    /** @var array<string, string> */
    public array $usedWords = [];

    public bool $isLoadingWords = false;

    public ?string $loadedLang = null;

    /** @var array<string, array<string, true>> Successful module prefetches by locale. */
    public array $prefetchedGlobalModules = [];

    /**
     * BUG-291：本请求 pin 过的词典区（region => true）。
     *  pin 的是「本 Fiber 渲染中正在用的 locale 桶」，请求结束（Parser::reset 回调）
     *  统一 unpin——防止多 locale 预热并发时活跃渲染区被冷区驱逐/压扫逐出，
     *  造成「驱逐-重载」颠簸：每次重载都是一个 ~6-12MB 区词典的全新驻留副本，
     *  驱逐掉的旧副本在 Fiber 存活期内无法被 GC 回收，内存棘轮就此焊死。
     *
     * @var array<string, true>
     */
    public array $pinnedRegions = [];

    /**
     * D-FW-32：本请求已做过代次验证的区（region => true）。
     *  每请求每区至多验证一次；memo 随请求态袋重置，跨请求不传递。
     *
     * @var array<string, true>
     */
    public array $regionGenerationChecked = [];

    public function reset(): void
    {
        $this->wordsId = null;
        $this->wordsKey = null;
        $this->layeredWordsId = null;
        $this->layeredWordsKey = null;
        $this->layeredWords = null;
        $this->layeredWordsSignature = null;
        $this->translatedWords = [];
        $this->usedWords = [];
        $this->isLoadingWords = false;
        $this->loadedLang = null;
        $this->prefetchedGlobalModules = [];
        $this->pinnedRegions = [];
        $this->regionGenerationChecked = [];
    }
}
