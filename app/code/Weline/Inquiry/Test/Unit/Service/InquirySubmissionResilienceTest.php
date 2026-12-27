<?php

declare(strict_types=1);

namespace Weline\Inquiry\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Weline\Captcha\Service\LazyCaptchaClientRuntime;
use Weline\Inquiry\Service\InquiryRenderer;
use Weline\Inquiry\Service\SubmissionService;

final class InquirySubmissionResilienceTest extends TestCase
{
    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function invokeValidate(array $schema, array $values): array
    {
        $service = (new ReflectionClass(SubmissionService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(SubmissionService::class, 'validate');

        return $method->invoke($service, $schema, $values);
    }

    public function testFileAndMalformedFieldsNeverProduceArrayStringOrWarnings(): void
    {
        $schema = [
            'fields' => [
                ['key' => 'tech_package', 'type' => 'file', 'required' => false],
                ['key' => 'attachments_list', 'type' => 'file', 'required' => true],
                ['key' => 'message', 'type' => 'textarea', 'required' => false],
                ['key' => 'email', 'type' => 'email', 'required' => true],
                ['key' => 'buyer_type', 'type' => 'select', 'required' => false, 'options' => [['value' => 'dealer'], ['value' => 'oem']]],
            ],
        ];

        $previous = set_error_handler(static function (int $severity, string $message): bool {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            $clean = $this->invokeValidate($schema, [
                'tech_package' => [],
                'attachments_list' => ['spec.pdf', 'drawing.pdf'],
                'message' => ['malformed-array'],
                'email' => 'buyer@example.com',
                'buyer_type' => 'dealer',
            ]);
            self::assertSame([], $clean['tech_package']);
            self::assertSame(['spec.pdf', 'drawing.pdf'], $clean['attachments_list']);
            self::assertSame('', $clean['message'], 'Non-scalar text payload must not cast to "Array"');
            self::assertSame('buyer@example.com', $clean['email']);

            $cleanOptional = $this->invokeValidate($schema, [
                'attachments_list' => 'drawing.pdf',
                'email' => 'buyer@example.com',
            ]);
            self::assertSame('', $cleanOptional['tech_package']);
            self::assertSame('drawing.pdf', $cleanOptional['attachments_list']);
        } finally {
            if ($previous !== null) {
                set_error_handler($previous);
            } else {
                restore_error_handler();
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->invokeValidate($schema, [
            'tech_package' => [],
            'attachments_list' => [],
            'email' => 'buyer@example.com',
        ]);
    }

    public function testEmailAndSelectValidationStillRejectInvalidInput(): void
    {
        $schema = [
            'fields' => [
                ['key' => 'email', 'type' => 'email', 'required' => true],
                ['key' => 'buyer_type', 'type' => 'select', 'required' => false, 'options' => [['value' => 'dealer']]],
            ],
        ];
        try {
            $this->invokeValidate($schema, ['email' => 'not-an-email', 'buyer_type' => 'dealer']);
            self::fail('Invalid email should be rejected');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->invokeValidate($schema, ['email' => 'a@b.com', 'buyer_type' => 'not_allowed']);
    }

    public function testRendererUsesStableIdempotencyKeyAndRetryableCaptchaLoader(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/Service/InquiryRenderer.php');
        self::assertStringContainsString('var submitKey="",submitting=false;', $src);
        self::assertStringContainsString('if(!submitKey){submitKey=', $src);
        self::assertStringContainsString('idempotency_key:submitKey', $src);
        self::assertStringContainsString('submitKey="";', $src);
        self::assertStringContainsString('form.dataset.inquirySubmitting="1";', $src);
        self::assertStringContainsString('captchaModulePromise=null;', $src);
        self::assertStringContainsString('v instanceof File', $src);
        self::assertStringContainsString('ensureFallbackTrigger', $src);
        self::assertStringNotContainsString('var key=(window.crypto&&crypto.randomUUID)', $src);

        $renderer = (new ReflectionClass(InquiryRenderer::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(InquiryRenderer::class, 'normalizeTriggerSelector');
        self::assertSame('.ca-footer__inquiry-trigger', $method->invoke($renderer, '.ca-footer__inquiry-trigger'));
        self::assertSame('.a, .b[data-kind="quote"]', $method->invoke($renderer, '.a, .b[data-kind="quote"]'));
        self::assertSame('', $method->invoke($renderer, 'a<script>alert(1)</script>'));
        self::assertSame('', $method->invoke($renderer, str_repeat('.x', 120)));
    }

    public function testCaptchaLazyModuleExposesConsistentGlobalAndAssetBust(): void
    {
        $captchaRoot = dirname(__DIR__, 4) . '/Captcha';
        self::assertDirectoryExists($captchaRoot);

        $modulesJs = (string)file_get_contents($captchaRoot . '/view/statics/frontend/weline.modules.js');
        self::assertStringContainsString("globalVar: 'Weline.Captcha'", $modulesJs);
        self::assertStringContainsString('20261227-captcha-global1', $modulesJs);

        self::assertSame(
            'Weline_Captcha::js/captcha-lazy.js?v=20261227-captcha-global1',
            LazyCaptchaClientRuntime::SCRIPT_SOURCE,
        );

        $lazyJs = (string)file_get_contents($captchaRoot . '/view/statics/js/captcha-lazy.js');
        self::assertStringContainsString('w.WelineCaptchaLazyModule = api;', $lazyJs);
        self::assertStringContainsString('w.WelineCaptchaLazyModule = w.Weline.Captcha;', $lazyJs);
    }
}
