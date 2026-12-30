<?php

declare(strict_types=1);

namespace Weline\Product\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;

final class ProductQuoteRequestDispatchByReferenceTest extends TestCase
{
    public function testSubmitDispatchesQuoteRequestSubmittedWithBoundVariable(): void
    {
        $source = (string)file_get_contents(
            dirname(__DIR__, 3) . '/Service/ProductQuoteRequestService.php'
        );
        self::assertStringContainsString('Weline_Product::quote_request_submitted', $source);
        // 禁止把数组字面量直接传给按引用传递的 dispatch 第二参数
        self::assertStringNotContainsString("dispatch('Weline_Product::quote_request_submitted', [", $source);
        self::assertStringContainsString('dispatch(\'Weline_Product::quote_request_submitted\', $quoteRequestEventData)', $source);
    }

    public function testFrameworkDispatchAcceptsVariablePayloadWithoutThrowing(): void
    {
        /** @var EventsManager $em */
        $em = ObjectManager::getInstance(EventsManager::class);
        $payload = [
            'quote_request_id' => 0,
            'status' => 'new',
        ];
        // 未注册监听器的事件直接返回，不抛 by-reference 错误
        $em->dispatch('Weline_Product::unit_test_quote_request_payload_probe', $payload);
        self::assertSame('new', $payload['status']);
    }
}
