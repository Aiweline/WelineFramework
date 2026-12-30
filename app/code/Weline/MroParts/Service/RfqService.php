<?php

declare(strict_types=1);

namespace Weline\MroParts\Service;

use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\MroParts\Model\RfqBatch;
use Weline\Product\Api\ProductQuoteRequestSubmitInterface;
use Weline\Product\Repository\OfferRepository;
use Weline\Product\Service\NoopProductSearchProjectionMutationCoordinator;
use Weline\Product\Service\ProductShardProvisioner;

/**
 * MRO 批量/定制 RFQ 提交服务：
 * - 校验联系人、明细行与上传附件（白名单扩展名 + 大小上限 + 随机文件名）；
 * - 每一行通过官方 ProductQuoteRequestSubmitInterface 落官方询价单（原生后台可见/可流转状态）；
 * - 批次与完整多行明细、附件 URL 写入模块 mro_rfq_batch 表，按 batch_no 串联。
 */
class RfqService
{
    private const ALLOWED_UPLOAD_EXT = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
    private const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;
    private const MAX_UPLOAD_COUNT = 5;
    private const MAX_LINES = 30;

    /**
     * @return string 生成的 batch_no
     */
    public function submitForWebsite(int $websiteId, Request $request): string
    {
        if ($websiteId <= 0) {
            throw new \InvalidArgumentException('Store context unavailable.');
        }
        $params = $request->getParams();
        if (!is_array($params)) {
            $params = [];
        }

        // Honeypot：与官方 ProductQuoteRequestService 同字段，机器人静默吞掉
        if (trim((string)($params['company_website'] ?? '')) !== '') {
            return 'RFQIGNORED00000000';
        }

        $contactName = mb_substr(trim((string)($params['contact_name'] ?? '')), 0, 128);
        $email = mb_substr(trim((string)($params['email'] ?? '')), 0, 255);
        $phone = mb_substr(trim((string)($params['phone'] ?? '')), 0, 64);
        $company = mb_substr(trim((string)($params['company'] ?? '')), 0, 128);
        $country = mb_substr(trim((string)($params['country'] ?? ($params['country_code'] ?? ''))), 0, 64);
        $notes = mb_substr(trim((string)($params['notes'] ?? '')), 0, 1500);
        $sourceUrl = mb_substr(trim((string)($params['source_url'] ?? '')), 0, 512);

        if ($contactName === '') {
            throw new \InvalidArgumentException('Please enter your contact name.');
        }
        if ($email === '' && $phone === '') {
            throw new \InvalidArgumentException('Please provide an email address or phone number.');
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid email address format.');
        }

        $items = $this->parseLineItems($params);
        $attachments = $this->storeAttachments($request);

        if ($items === []) {
            if ($attachments !== []) {
                $items[] = [
                    'part_no' => 'CUSTOM-BY-DRAWING',
                    'model' => '',
                    'system' => '',
                    'position' => '',
                    'qty' => 1,
                ];
            } else {
                throw new \InvalidArgumentException('Please provide at least one part number (or upload a drawing/photo).');
            }
        }

        $batchNo = 'RFQ' . strtoupper(bin2hex(random_bytes(6)));
        $repo = ObjectManager::getInstance(PartRepository::class);
        $offers = $this->offerRepository();

        /** @var ProductQuoteRequestSubmitInterface $quoteService */
        $quoteService = ObjectManager::getInstance(ProductQuoteRequestSubmitInterface::class);

        $fallbackPart = $repo->findByOem($websiteId, 'CUSTOM-RFQ');
        $officialIds = [];
        $enrichedItems = [];

        // 先解析所有明细行并匹配库内零件/兜底商品（不重复调用官方 submit，避免一次性验证码 token 多行复用失败）
        foreach ($items as $index => $item) {
            $partNo = (string)$item['part_no'];
            $part = $repo->findByOem($websiteId, $partNo);
            $target = $part ?? $fallbackPart;
            if ($target === null) {
                throw new \RuntimeException('RFQ catalog is not initialized yet.');
            }
            $item['matched_oem'] = $part !== null ? (string)$part['oem_no'] : '';
            $item['product_id'] = (int)$target['product_id'];
            $item['offer_id'] = (int)$target['offer_id'];
            $enrichedItems[] = $item;
        }

        $firstItem = $enrichedItems[0];
        $firstPart = $repo->findByOem($websiteId, (string)$firstItem['part_no']);
        $offerRow = $this->resolveOfferRow(
            $offers,
            $websiteId,
            (int)$firstItem['product_id'],
            (int)$firstItem['offer_id']
        );
        if ($offerRow === null) {
            throw new \RuntimeException('RFQ offer is unavailable.');
        }

        $selection = [
            'oem_number' => (string)$firstItem['part_no'],
            'rfq_batch_no' => $batchNo,
            'line_count' => (string)count($enrichedItems),
        ];
        foreach (['model' => 'equipment_model', 'system' => 'system', 'position' => 'position_no'] as $src => $dst) {
            if (trim((string)($firstItem[$src] ?? '')) !== '') {
                $selection[$dst] = (string)$firstItem[$src];
            }
        }

        $summaryLines = ['RFQ Batch: ' . $batchNo . ' (' . count($enrichedItems) . ' line(s))'];
        foreach ($enrichedItems as $i => $row) {
            $summaryLines[] = sprintf(
                '#%d Part: %s%s | Model: %s | System: %s | Pos: %s | Qty: %d',
                $i + 1,
                (string)$row['part_no'],
                ($row['matched_oem'] !== '' && strcasecmp($row['matched_oem'], (string)$row['part_no']) !== 0)
                    ? ' -> ' . $row['matched_oem']
                    : '',
                (string)$row['model'],
                (string)$row['system'],
                (string)$row['position'],
                (int)$row['qty']
            );
        }
        if ($company !== '') {
            $summaryLines[] = 'Company: ' . $company;
        }
        if ($country !== '') {
            $summaryLines[] = 'Country: ' . $country;
        }
        if ($attachments !== []) {
            $summaryLines[] = 'Attachments: ' . implode(', ', $attachments);
        }
        if ($notes !== '') {
            $summaryLines[] = 'Notes: ' . $notes;
        }

        $payload = [
            'product_id' => (int)$firstItem['product_id'],
            'sku' => (string)$offerRow['sku'],
            'global_offer_uuid' => (string)($offerRow['global_offer_uuid'] ?? ''),
            'selection' => $selection,
            'contact_name' => $contactName,
            'email' => $email,
            'phone' => $phone,
            'quantity' => max(1, min(9999, (int)$firstItem['qty'])),
            'currency' => 'USD',
            'product_url' => $firstPart !== null ? ('/parts/' . $firstPart['oem_no']) : '/rfq',
            'message' => mb_substr(implode("\n", $summaryLines), 0, 2000),
            'idempotency_key' => substr(hash('sha256', $batchNo . '|batch'), 0, 40),
            'locale' => 'en_US',
            'company_website' => '',
            'captcha_provider' => (string)($params['captcha_provider'] ?? ''),
        ];
        foreach ($params as $k => $v) {
            if (str_starts_with((string)$k, 'captcha') && $k !== 'captcha_provider' && is_scalar($v)) {
                $payload[(string)$k] = (string)$v;
            }
        }

        $result = $quoteService->submit($payload);
        $qid = (int)($result['quote_request_id'] ?? 0);
        if ($qid > 0) {
            $officialIds[] = $qid;
        }
        foreach ($enrichedItems as &$rowRef) {
            $rowRef['quote_request_id'] = $qid;
        }
        unset($rowRef);

        $model = ObjectManager::getInstance(RfqBatch::class);
        $model->reset()->clearData()->setData([
            RfqBatch::schema_fields_BATCH_NO => $batchNo,
            RfqBatch::schema_fields_WEBSITE_ID => $websiteId,
            RfqBatch::schema_fields_CONTACT_NAME => $contactName,
            RfqBatch::schema_fields_EMAIL => $email,
            RfqBatch::schema_fields_PHONE => $phone,
            RfqBatch::schema_fields_COMPANY => $company,
            RfqBatch::schema_fields_COUNTRY => $country,
            RfqBatch::schema_fields_QUOTE_REQUEST_IDS_JSON => json_encode($officialIds, JSON_UNESCAPED_UNICODE),
            RfqBatch::schema_fields_ITEMS_JSON => json_encode($enrichedItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            RfqBatch::schema_fields_ATTACHMENTS_JSON => json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            RfqBatch::schema_fields_SOURCE_URL => $sourceUrl,
            RfqBatch::schema_fields_CREATED_AT => date('Y-m-d H:i:s'),
        ])->save();

        return $batchNo;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function parseLineItems(array $params): array
    {
        $partList = $params['item_part'] ?? null;
        $modelList = $params['item_model'] ?? [];
        $systemList = $params['item_system'] ?? [];
        $posList = $params['item_position'] ?? [];
        $qtyList = $params['item_qty'] ?? [];

        $items = [];
        if (is_array($partList)) {
            foreach ($partList as $i => $rawPart) {
                if (count($items) >= self::MAX_LINES) {
                    break;
                }
                $partNo = mb_substr(trim((string)$rawPart), 0, 64);
                if ($partNo === '') {
                    continue;
                }
                $items[] = [
                    'part_no' => $partNo,
                    'model' => mb_substr(trim((string)($modelList[$i] ?? '')), 0, 64),
                    'system' => mb_substr(trim((string)($systemList[$i] ?? '')), 0, 64),
                    'position' => mb_substr(trim((string)($posList[$i] ?? '')), 0, 32),
                    'qty' => max(1, min(99999, (int)($qtyList[$i] ?? 10))),
                ];
            }
        } elseif (isset($params['part_no']) && trim((string)$params['part_no']) !== '') {
            $items[] = [
                'part_no' => mb_substr(trim((string)$params['part_no']), 0, 64),
                'model' => mb_substr(trim((string)($params['model'] ?? '')), 0, 64),
                'system' => mb_substr(trim((string)($params['system'] ?? '')), 0, 64),
                'position' => mb_substr(trim((string)($params['position'] ?? '')), 0, 32),
                'qty' => max(1, min(99999, (int)($params['qty'] ?? 10))),
            ];
        }

        return $items;
    }

    /** @return list<string> 公开可访问的相对 URL 列表 */
    private function storeAttachments(Request $request): array
    {
        // WlsRequest 重写了 getFile/getFiles 读取解析后的请求体文件（不依赖 PHP-FPM $_FILES）
        $files = method_exists($request, 'getFiles') ? ($request->getFile('attachments') ?? null) : null;
        if (!is_array($files) || $files === []) {
            $all = method_exists($request, 'getFiles') ? $request->getFiles() : [];
            foreach ((array)$all as $k => $v) {
                if (is_array($v) && preg_match('/^attachments(?:\[\d*\])?$/', (string)$k) === 1) {
                    $files = isset($v['name']) ? [$v] : $v;
                    break;
                }
            }
        }
        if (!is_array($files) || $files === []) {
            return [];
        }
        // 兼容单文件关联数组与多文件列表两种结构
        $list = isset($files['name']) ? [$files] : $files;

        $baseDir = rtrim((string)(defined('BP') ? BP : dirname(__DIR__, 5)), '/\\')
            . '/pub/media/mro-rfq/' . date('Y') . '/' . date('m');
        if (!is_dir($baseDir)) {
            @mkdir($baseDir, 0755, true);
        }

        $out = [];
        foreach ($list as $file) {
            if (count($out) >= self::MAX_UPLOAD_COUNT || !is_array($file)) {
                break;
            }
            $error = (int)($file['error'] ?? UPLOAD_ERR_OK);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException('One of the uploaded files failed to upload.');
            }
            $tmp = (string)($file['tmp_name'] ?? '');
            if ($tmp === '' || !is_file($tmp)) {
                throw new \InvalidArgumentException('Invalid uploaded file source.');
            }
            $size = (int)($file['size'] ?? filesize($tmp));
            if ($size <= 0 || $size > self::MAX_UPLOAD_BYTES) {
                throw new \InvalidArgumentException('Each attachment must be 5 MB or smaller.');
            }
            $origName = (string)($file['name'] ?? '');
            $ext = strtolower((string)pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, self::ALLOWED_UPLOAD_EXT, true)) {
                throw new \InvalidArgumentException('Only JPG, PNG, WebP or PDF files are allowed.');
            }
            $targetName = bin2hex(random_bytes(12)) . '.' . $ext;
            $targetPath = $baseDir . '/' . $targetName;
            $moved = false;
            if (is_uploaded_file($tmp)) {
                $moved = move_uploaded_file($tmp, $targetPath);
            }
            if (!$moved) {
                $moved = rename($tmp, $targetPath);
            }
            if (!$moved) {
                throw new \RuntimeException('Unable to store uploaded attachment.');
            }
            $out[] = '/media/mro-rfq/' . date('Y') . '/' . date('m') . '/' . $targetName;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function resolveOfferRow(OfferRepository $offers, int $websiteId, int $productId, int $offerId): ?array
    {
        foreach ($offers->listByProductIds($websiteId, [$productId]) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($offerId > 0 && (int)($row['offer_id'] ?? 0) === $offerId) {
                return $row;
            }
        }
        foreach ($offers->listByProductIds($websiteId, [$productId]) as $row) {
            if (is_array($row) && ($row['status'] ?? '') === 'published') {
                return $row;
            }
        }

        return null;
    }

    private function offerRepository(): OfferRepository
    {
        $shardProvisioner = ObjectManager::getInstance(ProductShardProvisioner::class);

        return new OfferRepository(
            $shardProvisioner,
            null,
            null,
            new NoopProductSearchProjectionMutationCoordinator()
        );
    }
}
