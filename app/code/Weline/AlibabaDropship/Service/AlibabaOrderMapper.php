<?php

declare(strict_types=1);

namespace Weline\AlibabaDropship\Service;

/**
 * 1688 推单字段映射（壳 standard command → 1688 订单报文）。
 *
 * 里程碑 M2：仅骨架占位。1688 下单接口（分销/一件代发链路）待 M4 API 调研后填实，
 * 当前实现保证「形状合法 + 字段穿透」供契约测试与 M4 增量开发。
 */
final class AlibabaOrderMapper
{
    /**
     * 壳 createFulfillment command → 1688 下单报文（占位结构）。
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public static function mapCreateOrderPayload(array $command): array
    {
        $shipping = (array)($command['shipping'] ?? []);
        $products = [];
        foreach ((array)($command['lines'] ?? []) as $line) {
            if (!is_array($line)) {
                continue;
            }
            $products[] = [
                // TODO(M4): 核实 1688 分销下单 sku 标识键（offerId/specId/skuId 等）。
                'external_spu' => (string)($line['external_spu'] ?? ''),
                'external_sku' => (string)($line['external_sku'] ?? $line['sku'] ?? ''),
                'quantity' => max(1, (int)($line['qty'] ?? 1)),
                'line_key' => (string)($line['line_key'] ?? ''),
            ];
        }

        return [
            'order_uuid' => (string)($command['order_uuid'] ?? ''),
            'products' => $products,
            'shipping' => [
                'country_code' => strtoupper(trim((string)($shipping['country_code'] ?? $shipping['country'] ?? ''))),
                'province' => (string)($shipping['province'] ?? $shipping['region'] ?? ''),
                'city' => (string)($shipping['city'] ?? ''),
                'address' => (string)($shipping['street'] ?? $shipping['address'] ?? ''),
                'name' => (string)($shipping['name'] ?? $shipping['firstname'] ?? ''),
                'phone' => (string)($shipping['phone'] ?? $shipping['telephone'] ?? ''),
                'postcode' => (string)($shipping['postcode'] ?? $shipping['zip'] ?? ''),
            ],
            'logistics_solution_id' => trim((string)($command['logistics_solution_id'] ?? '')),
        ];
    }

    /**
     * 壳 standard freight request → 1688 运费试算报文（占位结构）。
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function mapFreightRequest(array $request): array
    {
        $end = strtoupper(trim((string)($request['end_country_code'] ?? '')));
        if ($end === '') {
            $address = is_array($request['address'] ?? null) ? $request['address'] : [];
            $end = strtoupper(trim((string)($address['country_code'] ?? $address['country'] ?? '')));
        }
        $products = [];
        foreach ((array)($request['products'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sku = trim((string)($row['external_sku'] ?? $row['sku'] ?? ''));
            if ($sku === '') {
                continue;
            }
            $products[] = [
                'external_sku' => $sku,
                'quantity' => max(1, (int)($row['quantity'] ?? $row['qty'] ?? 1)),
            ];
        }

        return [
            'start_country_code' => strtoupper(trim((string)($request['start_country_code'] ?? 'CN'))) ?: 'CN',
            'end_country_code' => $end,
            'products' => $products,
        ];
    }
}
