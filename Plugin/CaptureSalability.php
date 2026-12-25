<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;

class CaptureSalability
{
    private const TOPIC = 'stock.salability_updated';

    /**
     * Initialize capture and the optional MSI salable quantity lookup.
     *
     * @param OutboxCapture $capture
     * @param ObjectManagerInterface $objects
     * @param Manager $modules
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly ObjectManagerInterface $objects,
        private readonly Manager $modules
    ) {
    }

    /**
     * Capture indexed stock status and available quantities after the index update completes.
     *
     * @param \Magento\InventoryIndexer\Model\Queue\UpdateIndexSalabilityStatus\IndexProcessor $subject
     * @param callable $proceed
     * @param \Magento\InventoryIndexer\Model\Queue\ReservationData $reservationData
     * @return array<string, bool>
     */
    public function aroundExecute(object $subject, callable $proceed, object $reservationData): array
    {
        if (!$this->capture->hasSubscribers([self::TOPIC], 0)) {
            return $proceed($reservationData);
        }
        // The index processor can create missing tables. Leave its DDL and SQL boundaries intact.
        $statuses = $proceed($reservationData);
        $stockId = (int) $reservationData->getStock();
        $qty = $this->modules->isEnabled('Magento_InventorySales')
            && interface_exists(GetProductSalableQtyInterface::class)
            ? $this->objects->get(GetProductSalableQtyInterface::class)
            : null;
        $snapshots = [];
        foreach ($statuses as $sku => $isSalable) {
            $quantity = $qty === null ? null : $this->quantity($qty, (string) $sku, $stockId);
            $snapshots[] = ['stock_id' => $stockId, 'sku' => (string) $sku,
                'is_salable' => (bool) $isSalable, 'salable_qty' => $quantity];
        }
        $this->capture->transaction(fn () => $this->capture->batch(self::TOPIC, 0, $snapshots));
        return $statuses;
    }

    /**
     * Read the salable quantity when the SKU supports MSI quantity tracking.
     *
     * @param GetProductSalableQtyInterface $qty
     * @param string $sku
     * @param int $stockId
     * @return ?float
     */
    private function quantity(GetProductSalableQtyInterface $qty, string $sku, int $stockId): ?float
    {
        try {
            return $qty->execute($sku, $stockId);
        } catch (InputException|NoSuchEntityException) {
            // Magento defines no source-managed salable quantity for some catalog types.
            return null;
        }
    }
}
