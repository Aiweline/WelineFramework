<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Inventory\Observer;

use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Inventory\Model\Reservation;
use Weline\Inventory\Service\InventoryService;
use Weline\Order\Model\Order;
use Weline\Order\Model\OrderItem;

/**
 * Order lifecycle → inventory reservation lifecycle bridge.
 *
 * checkout submit reserves stock without a lease (CheckoutGroupSubmitService);
 * payment success commits it, order cancellation releases it. Without this
 * observer every reservation stayed `reserved` forever (lease_version=0 rows
 * are invisible to ReservationExpiry).
 *
 * Per-line failures are logged and swallowed: a payment/cancel transition must
 * never be broken by inventory bookkeeping. Reconciliation is via logs + the
 * unleased-expiry sweep in ReservationExpiry.
 */
final class OrderReservationObserver implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        $name = (string)$event->getName();
        $commit = $name === 'Weline_Order::order_paid';
        if (!$commit && $name !== 'Weline_Order::order_cancelled') {
            return;
        }

        $data = $event->getData();
        $order = $data['order'] ?? null;
        if (!$order instanceof Order) {
            return;
        }
        $orderUuid = trim((string)$order->getData(Order::schema_fields_ORDER_UUID));
        $orderId = (int)$order->getId();
        if ($orderUuid === '' || $orderId <= 0) {
            return;
        }

        try {
            $items = $this->loadOrderItems($orderId);
        } catch (\Throwable $e) {
            w_log_error(
                'OrderReservationObserver load items failed: ' . $e->getMessage(),
                ['order_uuid' => $orderUuid, 'order_id' => $orderId],
                'inventory',
            );
            return;
        }

        /** @var InventoryService $inventory */
        $inventory = ObjectManager::getInstance(InventoryService::class);
        foreach ($items as $item) {
            $reservationUuid = $this->reservationUuidOf($item);
            if ($reservationUuid === '') {
                continue;
            }
            try {
                $reservation = $inventory->getReservation($reservationUuid);
                if (!is_array($reservation)
                    || (string)($reservation['state'] ?? '') !== Reservation::STATE_RESERVED
                ) {
                    continue;
                }
                if ($commit) {
                    $key = 'order_paid_commit:' . $orderUuid . ':' . $reservationUuid;
                    $inventory->commit($reservationUuid, $key, hash('sha256', $key));
                } else {
                    $inventory->release($reservationUuid);
                }
            } catch (\Throwable $e) {
                w_log_error(
                    'OrderReservationObserver ' . ($commit ? 'commit' : 'release')
                        . ' failed: ' . $e->getMessage(),
                    [
                        'order_uuid' => $orderUuid,
                        'reservation_uuid' => $reservationUuid,
                    ],
                    'inventory',
                );
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadOrderItems(int $orderId): array
    {
        /** @var OrderItem $model */
        $model = ObjectManager::getInstance(OrderItem::class);
        $rows = $model->clear()
            ->where(OrderItem::schema_fields_ORDER_ID, $orderId)
            ->select()
            ->fetchArray();
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<string, mixed> $itemRow
     */
    private function reservationUuidOf(array $itemRow): string
    {
        $raw = $itemRow[OrderItem::schema_fields_CATALOG_LINE_SNAPSHOT_JSON] ?? null;
        if (!is_string($raw) || $raw === '') {
            return '';
        }
        $snapshot = json_decode($raw, true);
        if (!is_array($snapshot)) {
            return '';
        }
        return trim((string)($snapshot['reservation_uuid'] ?? ''));
    }
}
