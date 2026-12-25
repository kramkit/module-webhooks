<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Observer;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Item as StockResource;
use Magento\CatalogInventory\Model\Stock\Item;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Module\Manager;

class LegacyStockSave implements ObserverInterface
{
    /**
     * Initialize the capture service and the module check for MSI.
     *
     * @param OutboxCapture $capture
     * @param Manager $modules
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly Manager $modules
    ) {
    }

    /**
     * Publish the persisted stock values when the legacy inventory path handles the write.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        // MSI captures synchronized legacy writes through its source-item persistence layer.
        if ($this->modules->isEnabled('Magento_InventoryCatalog')
            || !$this->capture->hasSubscribers(['stock.updated'], 0)
        ) {
            return;
        }
        $item = $observer->getEvent()->getData('item');
        if (!$item instanceof Item || (int) $item->getId() <= 0 || !$item->getResource() instanceof StockResource) {
            return;
        }
        $resource = $item->getResource();
        // Legacy quantity corrections can be SQL expressions, so read the stored value.
        $connection = $resource->getConnection();
        $this->capture->assertSharedConnection($connection);
        $row = $connection->fetchRow(
            $connection->select()
                ->from($resource->getMainTable(), ['qty', 'is_in_stock'])
                ->where('item_id = ?', (int) $item->getId())
        );
        if (is_array($row)) {
            $this->capture->publish('stock.updated', 0, [
                'entity_id' => (int) $item->getId(),
                'product_id' => (int) $item->getProductId(),
                'stock_id' => (int) $item->getStockId(),
                'website_id' => (int) $item->getWebsiteId(),
                'qty' => $row['qty'] === null ? null : (float) $row['qty'],
                'status' => (int) $row['is_in_stock'],
            ]);
        }
    }
}
