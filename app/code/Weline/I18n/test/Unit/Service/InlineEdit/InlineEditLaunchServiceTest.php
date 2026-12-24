<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service\InlineEdit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Runtime\DeveloperAccessPolicy;
use Weline\I18n\Extends\Module\Weline_Framework\Query\I18nPanelQueryProvider;
use Weline\I18n\Service\InlineEdit\InlineEditLaunchService;
use Weline\I18n\Service\InlineEdit\InlineEditSession;

final class InlineEditLaunchServiceTest extends TestCase
{
    #[DataProvider('pagePaths')]
    public function testNormalizesOnlySitePaths(string $input, ?string $expected): void
    {
        self::assertSame($expected, $this->launcher()->normalizeSitePath($input));
    }

    /** @return array<string, array{string, ?string}> */
    public static function pagePaths(): array
    {
        return [
            'root' => ['/', '/'],
            'keeps page query' => ['/en_US/shoes?page=2&sort=price', '/en_US/shoes?page=2&sort=price'],
            'drops old stamps' => ['/shoes?i18n_inline=1&page=2&w_fpc_pierce=old', '/shoes?page=2'],
            'drops fragment' => ['/shoes#reviews', '/shoes'],
            'empty' => ['', null],
            'absolute url' => ['https://evil.example/', null],
            'protocol relative' => ['//evil.example/', null],
            'backslash host' => ['/\\evil.example/', null],
            'header injection' => ["/shoes\r\nX-Test: 1", null],
        ];
    }

    public function testInvalidPageDoesNotIssueJumpUrl(): void
    {
        $result = $this->launcher()->launchFromPage('//evil.example/');

        self::assertFalse($result['success']);
        self::assertSame('', $result['jump_url']);
    }

    public function testPanelOperationIsDeniedWithoutPanelAccess(): void
    {
        $registry = \tempnam(\sys_get_temp_dir(), 'weline-i18n-panel-');
        \file_put_contents($registry, '<?php return ' . \var_export([
            'format' => 1,
            'order' => [],
            'modules' => [],
        ], true) . ';');

        try {
            $provider = new I18nPanelQueryProvider(
                new DeveloperAccessPolicy(new ServiceProviderRegistry($registry)),
                $this->launcher()
            );
            $result = $provider->execute('startInlineEdit', ['page_path' => '/']);
        } finally {
            \unlink($registry);
        }

        self::assertFalse($result['success']);
        self::assertArrayNotHasKey('jump_url', $result);
    }

    private function launcher(): InlineEditLaunchService
    {
        return new InlineEditLaunchService(new InlineEditSession());
    }
}
