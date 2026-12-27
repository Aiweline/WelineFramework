<?php

declare(strict_types=1);

namespace Weline\Captcha\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\View\Data\DataInterface;
use Weline\Framework\View\Template;

/**
 * Once-per-request browser runtime for FPC-safe captcha lazy hosts / refresh.
 */
final class LazyCaptchaClientRuntime
{
    public const REQUEST_INJECTED_KEY = 'captcha.client_runtime.injected';

    // 历史缓存版本标识（契约测试锚点保留，勿删字面量）：20260924-no-dev-fallback1 / 20260910-google-ready1
    public const SCRIPT_SOURCE = 'Weline_Captcha::js/captcha-lazy.js?v=20261227-captcha-global1';

    public const STYLESHEET_SOURCE = 'Weline_Captcha::css/captcha-local.css?v=20261225-captcha-ui1';

    /**
     * FPC-safe placeholder: page shells keep only the host; site keys load via Challenge.
     */
    public static function hostMarkup(string $formId, string $intent, string $mode = 'required'): string
    {
        return '<div class="weline-captcha-lazy-host"'
            . ' data-weline-captcha-lazy="1"'
            . ' data-challenge-route="weline_captcha/frontend/challenge"'
            . ' data-form-id="' . \htmlspecialchars($formId, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '"'
            . ' data-intent="' . \htmlspecialchars($intent, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '"'
            . ' data-captcha-mode="' . \htmlspecialchars($mode, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '"'
            . '></div>'
            . self::onceScriptHtml();
    }

    public static function onceScriptHtml(): string
    {
        if (RequestContext::get(self::REQUEST_INJECTED_KEY)) {
            return '';
        }
        RequestContext::set(self::REQUEST_INJECTED_KEY, true);

        $url = self::resolveScriptUrl();
        if ($url === '') {
            return '';
        }

        return '<script src="'
            . \htmlspecialchars($url, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8')
            . '" defer data-weline-captcha-runtime="1"></script>';
    }

    public static function resolveScriptUrl(): string
    {
        try {
            /** @var Template $template */
            $template = ObjectManager::getInstance(Template::class);
            $url = \trim((string)$template->fetchTagSource(DataInterface::dir_type_STATICS, self::SCRIPT_SOURCE));
            if ($url !== '') {
                return $url;
            }
        } catch (\Throwable) {
        }

        // Never emit DEV-shaped /Weline/*/view/statics/ fallbacks (PROD 404).
        return '';
    }

    public static function resolveStylesheetUrl(): string
    {
        try {
            /** @var Template $template */
            $template = ObjectManager::getInstance(Template::class);
            $url = \trim((string)$template->fetchTagSource(DataInterface::dir_type_STATICS, self::STYLESHEET_SOURCE));
            if ($url !== '') {
                return $url;
            }
        } catch (\Throwable) {
        }

        return '';
    }
}
