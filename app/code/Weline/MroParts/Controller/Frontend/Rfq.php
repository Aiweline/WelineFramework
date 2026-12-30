<?php

declare(strict_types=1);

namespace Weline\MroParts\Controller\Frontend;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Service\PartRepository;
use Weline\MroParts\Service\RfqService;
use Weline\Product\Service\ProductQuoteRequestCaptchaGuard;

/**
 * RFQ 批量/定制询价入口（/rfq 预填表单，/rfq/submit 提交）。
 *
 * 工具与表单页：canonical 统一指向干净 /rfq，robots 为 noindex,follow（不参与索引）。
 *
 * @Extra type=fpc enabled=false public_path_patterns=/rfq,/rfq/*
 */
class Rfq extends FrontendController
{
    use MroPageTrait;

    /** @Extra type=fpc enabled=false public_path_patterns=/rfq,/rfq/* */
    public function index(): string
    {
        $websiteId = $this->mroWebsiteId();
        $repo = ObjectManager::getInstance(PartRepository::class);
        $batch = null;
        if ($this->mroParam('submitted') === '1') {
            $batchNo = strtoupper($this->mroParam('batch'));
            if (preg_match('/^RFQ[A-Z0-9]{8,24}$/', $batchNo) === 1) {
                $found = $repo->rfqBatchByNo($batchNo);
                $batch = $found[0] ?? null;
            }
        }

        $prefill = [
            'part' => $this->mroParam('part'),
            'model' => $this->mroParam('model'),
            'system' => $this->mroParam('system'),
            'position' => $this->mroParam('position'),
            'qty' => $this->mroParam('qty') !== '' ? $this->mroParam('qty') : '10',
        ];
        if ($prefill['part'] === '') {
            $prefill['part'] = $this->mroParam('oem');
        }

        $captchaHtml = '';
        try {
            $captchaHtml = ObjectManager::getInstance(ProductQuoteRequestCaptchaGuard::class)->renderChallenge();
        } catch (\Throwable) {
            $captchaHtml = '';
        }

        return $this->renderMroPage(
            'rfq',
            'Request a Quote (RFQ) — OEM Part Numbers, Bulk & Custom Seals | SpecParts Supply',
            'Send OEM part numbers, cross references, equipment models, position numbers, quantities and drawings. Pre-filled RFQ with batch item rows and photo/PDF upload.',
            '/rfq',
            [
                'prefill' => $prefill,
                'idempotency_key' => bin2hex(random_bytes(16)),
                'captcha_html' => $captchaHtml,
                'error' => $this->mroParam('error'),
                'batch' => $batch,
            ],
            'noindex,follow'
        );
    }

    /** @Extra type=fpc enabled=false public_path_patterns=/rfq,/rfq/* */
    public function submit(): string
    {
        if (strtoupper((string)$this->request->getMethod()) !== 'POST') {
            $this->mroRedirect301('/rfq');
        }

        try {
            /** @var RfqService $service */
            $service = ObjectManager::getInstance(RfqService::class);
            $batchNo = $service->submitForWebsite($this->mroWebsiteId(), $this->request);
            throw new \Weline\Framework\Http\RedirectException('/rfq?submitted=1&batch=' . rawurlencode($batchNo), 302);
        } catch (\Weline\Framework\Http\RedirectException $redirect) {
            throw $redirect;
        } catch (\InvalidArgumentException $e) {
            throw new \Weline\Framework\Http\RedirectException('/rfq?error=' . rawurlencode($e->getMessage()), 302);
        } catch (\Throwable $e) {
            if (function_exists('w_log_error')) {
                w_log_error('MRO RFQ submit failed: ' . $e->getMessage(), [], 'mro_rfq');
            }
            throw new \Weline\Framework\Http\RedirectException('/rfq?error=' . rawurlencode('RFQ submission failed, please retry.'), 302);
        }
    }
}
