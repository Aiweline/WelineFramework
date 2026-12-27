<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service\InlineEdit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

    public function testPanelStartRejectsInvalidPagePath(): void
    {
        $provider = new I18nPanelQueryProvider();
        $result = $provider->execute('start', ['page_path' => '//evil.example/']);

        self::assertFalse($result['success']);
        self::assertSame('', $result['jump_url']);
    }

    public function testPanelDescriptorExposesStartAndStopProtectedByPierce(): void
    {
        $provider = new I18nPanelQueryProvider();
        $descriptor = $provider->getDescriptor();

        self::assertSame('i18n_panel', $descriptor['provider']);
        self::assertSame('Weline_I18n', $descriptor['module']);
        $operations = [];
        foreach ($descriptor['operations'] as $op) {
            $operations[$op['name']] = $op;
        }
        self::assertArrayHasKey('start', $operations);
        self::assertArrayHasKey('stop', $operations);
        foreach (['start', 'stop'] as $name) {
            self::assertTrue($operations[$name]['frontend']);
            self::assertFalse($operations[$name]['external']);
            self::assertSame('write', $operations[$name]['mode']);
            $paramNames = array_column($operations[$name]['params'], 'name');
            self::assertContains('w_fpc_pierce', $paramNames);
        }
    }

    public function testPanelRejectsUnknownOperation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new I18nPanelQueryProvider())->execute('unknown-op', []);
    }

    private function launcher(): InlineEditLaunchService
    {
        return new InlineEditLaunchService(new InlineEditSession());
    }
}
