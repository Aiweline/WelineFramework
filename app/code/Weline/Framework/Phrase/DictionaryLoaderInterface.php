<?php

declare(strict_types=1);

namespace Weline\Framework\Phrase;

/**
 * Optional merged area-dictionary loader supplied by the i18n module.
 */
interface DictionaryLoaderInterface
{
    /**
     * Shared bag + the given area's bag; a null area resolves the current request
     * area (frontend/backend) inside the provider. Never the legacy whole-locale
     * bag — BUG-253 retired union bags entirely.
     *
     * @return array<string, string>
     */
    public function loadMerged(string $lang, ?string $area = null): array;
}
