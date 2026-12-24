<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Context;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\View\Helper\HtmlCacheAdmission;
use Weline\Framework\View\TemplateSourceMarker;

final class TemplateSourceMarkerTest extends TestCase
{
    private const SECRET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private ?Context $previousContext = null;

    protected function setUp(): void
    {
        $this->previousContext = Context::getCurrent();
        // 只写进程内 memo，不触碰安装级密钥文件。
        (new \ReflectionProperty(FpcPierceStamp::class, 'memoSecret'))->setValue(null, self::SECRET);
    }

    protected function tearDown(): void
    {
        FpcPierceStamp::clearMemo();
        if ($this->previousContext !== null) {
            Context::enter($this->previousContext);
        } else {
            Context::leave();
        }
    }

    public function testWrapsFragmentWithRelativeSourcePath(): void
    {
        $html = TemplateSourceMarker::wrap('<div>a</div>', BP . 'app/code/Weline/Theme/view/a--b.phtml');

        self::assertSame(1, \preg_match('#^<!--w-tpl:([0-9a-f]{8})\|([^>]*)--><div>a</div><!--/w-tpl:\1-->$#', $html, $m));
        self::assertStringNotContainsString('--', $m[2]);
        self::assertSame('app/code/Weline/Theme/view/a--b.phtml', \rawurldecode($m[2]));
    }

    #[DataProvider('nonHtmlOutputs')]
    public function testLeavesNonHtmlOutputUntouched(string $output): void
    {
        self::assertSame($output, TemplateSourceMarker::wrap($output, 'x.phtml'));
    }

    /** @return array<string, array{string}> */
    public static function nonHtmlOutputs(): array
    {
        return [
            'empty' => [''],
            'json' => ['{"html":"<b>x</b>"}'],
            'text' => ['plain'],
            'script body' => ['var a = 1 < 2;'],
            'xml declaration' => ['<?xml version="1.0"?><urlset/>'],
            'document without body' => ['<!doctype html><html><head></head>'],
        ];
    }

    public function testKeepsDocumentBoundariesIntact(): void
    {
        $html = TemplateSourceMarker::wrap("<!DOCTYPE html>\n<html><body class=\"a\"><p>1</p></body></html>", 'layout.phtml');

        self::assertStringStartsWith("<!DOCTYPE html>\n<html><body class=\"a\"><!--w-tpl:", $html);
        self::assertMatchesRegularExpression('#</p><!--/w-tpl:[0-9a-f]{8}--></body></html>$#', $html);
    }

    public function testSessionRejectsTamperedExpiredAndForeignValues(): void
    {
        $valid = TemplateSourceMarker::buildSessionValue(\time() + 60, true);
        $name = TemplateSourceMarker::COOKIE_NAME;

        self::assertTrue(TemplateSourceMarker::readSession("a=1; {$name}={$valid}")['owns_pierce'] ?? null);
        self::assertNotNull(TemplateSourceMarker::readSession("{$name}_w0={$valid}; b=2"));
        self::assertNull(TemplateSourceMarker::readSession("x{$name}={$valid}"));
        self::assertNull(TemplateSourceMarker::readSession("{$name}=" . \str_replace('.1.', '.0.', $valid)));
        self::assertNull(TemplateSourceMarker::readSession(
            "{$name}=" . TemplateSourceMarker::buildSessionValue(\time() - 1, true)
        ));
    }

    public function testActiveOnlyForReadRequestsWithSessionAndPierce(): void
    {
        $session = TemplateSourceMarker::COOKIE_NAME . '=' . TemplateSourceMarker::buildSessionValue(\time() + 60, true);
        $pierce = FpcPierceStamp::COOKIE_NAME . '=' . self::SECRET;

        self::assertTrue($this->isActiveFor('GET', "{$session}; {$pierce}"));
        self::assertFalse($this->isActiveFor('POST', "{$session}; {$pierce}"));
        self::assertFalse($this->isActiveFor('GET', $session));
        self::assertFalse($this->isActiveFor('GET', $pierce));
        self::assertFalse($this->isActiveFor('GET', ''));
    }

    public function testActiveMarkerSeparatesCacheKeysAndSuspends(): void
    {
        $this->isActiveFor('GET', '');
        $plain = KeyBuilder::environmentContext();
        self::assertArrayNotHasKey('template_source_marker', $plain);

        self::assertTrue($this->isActiveFor(
            'GET',
            TemplateSourceMarker::COOKIE_NAME . '=' . TemplateSourceMarker::buildSessionValue(\time() + 60, false)
            . '; ' . FpcPierceStamp::COOKIE_NAME . '=' . self::SECRET
        ));
        self::assertSame('1', KeyBuilder::environmentContext()['template_source_marker'] ?? null);
        self::assertFalse(TemplateSourceMarker::suspended(static fn(): bool => TemplateSourceMarker::isActive()));
        self::assertTrue(TemplateSourceMarker::isActive());
    }

    public function testMarkedDocumentsAreRejectedByFullPageCacheAdmission(): void
    {
        $document = '<!doctype html><html><body>' . \str_repeat('<p>x</p>', 200) . '</body></html>';
        $marked = TemplateSourceMarker::wrap($document, 'layout.phtml');

        self::assertTrue(HtmlCacheAdmission::admitDocument($document));
        self::assertFalse(HtmlCacheAdmission::admitDocument($marked));
        self::assertSame('', HtmlCacheAdmission::documentStructureIssue($document));
        self::assertSame('template_source_marker', HtmlCacheAdmission::documentStructureIssue($marked));
    }

    private function isActiveFor(string $method, string $cookieHeader): bool
    {
        Context::enter(new Context([
            'input' => [
                'method' => $method,
                'server' => ['HTTP_COOKIE' => $cookieHeader, 'REQUEST_METHOD' => $method],
            ],
        ]));
        RequestContext::set('test.boot', true);

        return TemplateSourceMarker::isActive();
    }
}
