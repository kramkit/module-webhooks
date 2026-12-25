<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Observer;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\CatalogImportExport\Model\Import\Product;
use Magento\CatalogImportExport\Model\Import\Product\SkuStorage;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\ObjectManagerInterface;

class ProductImport implements ObserverInterface
{
    private const BATCH_SIZE = 100;

    /**
     * Initialize the capture service and optional Magento SKU storage lookup.
     *
     * @param OutboxCapture $capture
     * @param ObjectManagerInterface $objects
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly ObjectManagerInterface $objects
    ) {
    }

    /**
     * Publish batches of saved or deleted product IDs and SKUs from Magento import.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $adapter = $event->getData('adapter');
        if (!$adapter instanceof Product) {
            return;
        }
        $deleted = $event->getName() === 'catalog_product_import_bunch_delete_commit_before';
        $topic = $deleted ? 'import.products_deleted' : 'import.products_saved';
        if (!$this->capture->hasSubscribers([$topic], 0)) {
            return;
        }

        $products = [];
        $ids = $deleted ? array_fill_keys(array_map('intval', (array) $event->getData('ids_to_delete')), true) : [];
        $oldSkus = $deleted && class_exists(SkuStorage::class) ? $this->objects->get(SkuStorage::class) : null;
        foreach ((array) $event->getData('bunch') as $rowNumber => $row) {
            $sku = $row['sku'] ?? null;
            if (!is_string($sku) || $sku === '' || $adapter->getErrorAggregator()->isRowInvalid($rowNumber)) {
                continue;
            }
            $entry = $deleted ? $oldSkus?->get($sku) : $adapter->getNewSku($sku);
            $id = (int) ($entry['entity_id'] ?? 0);
            if ($id && (!$deleted || isset($ids[$id]))) {
                $products[$id] = ['entity_id' => $id, 'sku' => $sku];
            }
        }
        foreach (array_diff_key($ids, $products) as $id => $exists) {
            // The delete event supplies exact Magento IDs even when a customized adapter cannot map a SKU.
            $products[$id] = ['entity_id' => $id, 'sku' => null];
        }
        if (!$products) {
            return;
        }
        $batches = array_map(
            static fn (array $chunk): array => ['count' => count($chunk), 'products' => $chunk],
            array_chunk(array_values($products), self::BATCH_SIZE)
        );
        $this->capture->transaction(
            fn () => $this->capture->batch($topic, 0, $batches),
            $adapter->getConnection()
        );
    }
}
