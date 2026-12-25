<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;

class CaptureReservations
{
    private const TOPICS = ['stock.reservation_placed', 'stock.reservation_released'];
    private const SALES_EVENTS = [
        'order_placed', 'order_canceled', 'order_place_failed', 'shipment_created', 'creditmemo_created',
        'invoice_created', 'manual_compensation',
    ];

    /**
     * Initialize the outbox capture for inventory reservations.
     *
     * @param OutboxCapture $capture
     */
    public function __construct(private readonly OutboxCapture $capture)
    {
    }

    /**
     * Save and capture nonzero MSI reservations and compensations in one transaction.
     *
     * @param object $subject
     * @param callable $proceed
     * @param \Magento\InventoryReservationsApi\Model\ReservationInterface[] $reservations
     * @return mixed
     */
    public function aroundExecute(object $subject, callable $proceed, array $reservations): mixed
    {
        if (!$reservations || !$this->capture->hasSubscribers(self::TOPICS, 0)) {
            return $proceed($reservations);
        }
        return $this->capture->transaction(function () use ($proceed, $reservations): mixed {
            $result = $proceed($reservations);
            $batches = [];
            foreach ($reservations as $reservation) {
                $quantity = (float) $reservation->getQuantity();
                if ($quantity === 0.0) {
                    continue;
                }
                $type = $quantity < 0 ? self::TOPICS[0] : self::TOPICS[1];
                $metadata = json_decode((string) $reservation->getMetadata(), true, 8);
                $event = $metadata['event_type'] ?? null;
                $batches[$type][] = [
                    'stock_id' => (int) $reservation->getStockId(),
                    'sku' => (string) $reservation->getSku(),
                    'quantity_delta' => $quantity,
                    'sales_event' => in_array($event, self::SALES_EVENTS, true) ? $event : null,
                ];
            }
            foreach ($batches as $topic => $snapshots) {
                $this->capture->batch($topic, 0, $snapshots);
            }
            return $result;
        });
    }
}
