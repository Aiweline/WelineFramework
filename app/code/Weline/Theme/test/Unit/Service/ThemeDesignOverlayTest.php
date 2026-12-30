<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeDesignOverlay;

final class ThemeDesignOverlayTest extends TestCase
{
    private string $root = '';
    private string $previous = '';

    protected function setUp(): void
    {
        $this->previous = (string)(\getenv(ThemeDesignOverlay::ENV) ?: '');
        $this->root = \sys_get_temp_dir() . '/theme-overlay-' . \bin2hex(\random_bytes(4));
        \mkdir($this->root . '/Weline/hanfu', 0775, true);
        \putenv(ThemeDesignOverlay::ENV . '=' . $this->root);
    }

    protected function tearDown(): void
    {
        if ($this->previous === '') {
            \putenv(ThemeDesignOverlay::ENV);
        } else {
            \putenv(ThemeDesignOverlay::ENV . '=' . $this->previous);
        }
        if ($this->root !== '' && \is_dir($this->root . '/Weline/hanfu')) {
            @\rmdir($this->root . '/Weline/hanfu');
            @\rmdir($this->root . '/Weline');
            @\rmdir($this->root);
        }
    }

    public function testResolveRelativeUsesOverlayDirectory(): void
    {
        self::assertSame(
            \str_replace('\\', '/', $this->root) . '/Weline/hanfu',
            ThemeDesignOverlay::resolveRelative('Weline/hanfu')
        );
        self::assertSame('', ThemeDesignOverlay::resolveRelative('../etc'));
    }

    public function testCanonicalDesignRelativeKeepsDigestKey(): void
    {
        self::assertSame(
            'app/design/Weline/hanfu',
            ThemeDesignOverlay::canonicalDesignRelative($this->root . '/Weline/hanfu')
        );
    }
}
