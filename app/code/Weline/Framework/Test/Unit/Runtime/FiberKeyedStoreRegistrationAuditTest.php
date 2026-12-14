<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;

/**
 * Every Fiber-keyed WeakMap must register itself with FiberTeardown.
 *
 * A WeakMap alone is not enough in a persistent Worker: the Worker keeps a
 * terminated Fiber reachable (activeFibers, retry ledgers), so an
 * unregistered Fiber-keyed store pins the whole request graph until the
 * Worker drops the Fiber. This audit is static on purpose: it catches new
 * stores at the declaration site instead of waiting for a leak to surface.
 */
final class FiberKeyedStoreRegistrationAuditTest extends TestCase
{
    public function testEveryFiberKeyedWeakMapRegistersWithFiberTeardown(): void
    {
        $violations = [];
        $fiberProperties = 0;

        foreach ($this->phpSources() as $file => $source) {
            if (!\preg_match_all(
                '/(?:private|protected|public)\s+(?:static\s+)?\??\\\\?WeakMap\s+\$(\w+)/',
                $source,
                $matches,
                \PREG_OFFSET_CAPTURE
            )) {
                continue;
            }
            foreach ($matches[1] as [$property, $offset]) {
                $before = \substr($source, 0, $offset);
                $docEnd = \strrpos($before, '*/');
                $docblock = '';
                if ($docEnd !== false) {
                    $docStart = \strrpos(\substr($before, 0, $docEnd), '/**');
                    if ($docStart !== false) {
                        $docblock = \substr($before, $docStart, $docEnd - $docStart + 2);
                    }
                }
                $isFiberKeyed = \stripos($property, 'fiber') === 0
                    || \preg_match('/@var\s+\\\\?WeakMap<\s*\\\\?Fiber\b/', $docblock) === 1;
                if (!$isFiberKeyed) {
                    continue;
                }
                $fiberProperties++;
                $unregistered = \preg_match(
                    '/(?:self::|\$this->)\$' . \preg_quote($property, '/')
                    . '\s*(?:\?\?=|=)\s*new\s+\\\\?WeakMap\s*\(/',
                    $source
                );
                if ($unregistered === 1) {
                    $violations[] = $file . '::$' . $property;
                }
            }
        }

        self::assertGreaterThan(0, $fiberProperties, 'Audit found no Fiber-keyed WeakMap declarations; pattern drifted.');
        self::assertSame(
            [],
            $violations,
            "Fiber-keyed WeakMap stores must be created through FiberTeardown::registerStore():\n"
            . \implode("\n", $violations)
        );
    }

    /**
     * @return \Generator<string, string>
     */
    private function phpSources(): \Generator
    {
        $root = \rtrim(BP, '/') . '/app/code';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (\str_contains($path, '/Test/') || \str_contains($path, '/test/')) {
                continue;
            }
            yield \str_replace(\rtrim(BP, '/') . '/', '', $path) => (string)\file_get_contents($path);
        }
    }
}
