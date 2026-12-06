<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Phrase;


use Weline\Framework\Env\WelineEnv;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Weline\Framework\Context;
use Weline\Framework\Phrase\Parser;

final class ParserReentrancyGuardTest extends TestCase
{
    private const CONTEXT_KEY = 'phrase.translation_resolution_depth';

    protected function tearDown(): void
    {
        $this->setCliGuardDepth(0);
        if (Context::hasCurrent()) {
            Context::leave();
        }

        parent::tearDown();
    }

    public function testNestedContextTranslationReturnsSourcePhraseWithArgumentsApplied(): void
    {
        $context = new Context();
        Context::enter($context);
        $context->set(self::CONTEXT_KEY, 1);

        $phrase = 'Database driver %{1} is unavailable';

        self::assertSame(
            'Database driver pgsql is unavailable',
            Parser::parse($phrase, ['pgsql']),
        );
        self::assertSame(1, $context->get(self::CONTEXT_KEY));
    }

    public function testNestedCliTranslationUsesBootstrapFallbackGuard(): void
    {
        $this->setCliGuardDepth(1);
        $phrase = 'Database driver %{1} is unavailable';

        self::assertSame(
            'Database driver pgsql is unavailable',
            Parser::parse($phrase, ['pgsql']),
        );
        self::assertSame(1, $this->cliGuardDepth());
    }

    public function testWordsLoaderChecksTheReentrancyFenceBeforeResolvingLanguage(): void
    {
        $source = file_get_contents((new \ReflectionClass(Parser::class))->getFileName());
        self::assertIsString($source);
        // 松散针头：BUG-252/253 后签名带 (?string $lang, ?string $area) 参数。
        $methodStart = strpos($source, 'public static function getWords(');
        $loaderStart = strpos($source, 'private static function loadWords(', $methodStart ?: 0);
        self::assertIsInt($methodStart);
        self::assertIsInt($loaderStart);

        $entry = substr($source, $methodStart, $loaderStart - $methodStart);
        self::assertStringContainsString('self::translationResolutionDepth() > 0', $entry);
        self::assertStringNotContainsString('WelineEnv::getLangLocal()', $entry);
        self::assertStringNotContainsString('self::resolveRequestModules()', $entry);
    }

    public function testProcessWordsGuardsReentrantDictionaryLoading(): void
    {
        // a102cc6546 区域热路径设计：processWords 不再进出 enter/leaveTranslationResolution
        // ——深度栅栏保留在 getWords/prefetchWords 等冷路径调用方；热路径重入防护是
        // isLoadingWords 短路（词典加载自身调 __() 永不重入）+ lazyLoadRegion 加载闩锁。
        $reflection = new \ReflectionMethod(Parser::class, 'processWords');
        $file = (string) $reflection->getFileName();
        $lines = file($file);
        self::assertIsArray($lines);
        $body = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
        self::assertStringContainsString('isLoadingWords', $body);
        self::assertStringContainsString('lazyLoadRegion', $body);

        // 加载闩锁：region 每进程只尝试一次，失败/空区不重试（反射懒加载体取证）。
        $lazy = new \ReflectionMethod(Parser::class, 'lazyLoadRegion');
        $lazyBody = implode('', array_slice($lines, $lazy->getStartLine() - 1, $lazy->getEndLine() - $lazy->getStartLine() + 1));
        self::assertStringContainsString('regionLoadAttempted', $lazyBody);
    }

    private function setCliGuardDepth(int $depth): void
    {
        $property = new ReflectionProperty(Parser::class, 'translationResolutionDepth');
        $property->setValue(null, $depth);
    }

    private function cliGuardDepth(): int
    {
        $property = new ReflectionProperty(Parser::class, 'translationResolutionDepth');
        return (int)$property->getValue();
    }
}
