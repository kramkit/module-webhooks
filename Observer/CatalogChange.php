<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Observer;

use KramKit\Webhooks\Model\Event\EntitySnapshot;
use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Catalog\Model\Category;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class CatalogChange implements ObserverInterface
{
    /**
     * Initialize the catalog snapshot builder and the outbox capture service.
     *
     * @param OutboxCapture $capture
     * @param EntitySnapshot $snapshots
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly EntitySnapshot $snapshots
    ) {
    }

    /**
     * Capture category moves or changes to product assignments for subscribed endpoints.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $category = $event->getData('category');
        if (!$category instanceof Category || !(int) $category->getId()) {
            return;
        }
        $moved = $event->getName() === 'catalog_category_move_after';
        $topic = $moved ? 'category.moved' : 'category.products_changed';
        $storeId = (int) $category->getStoreId();
        if (!$this->capture->hasSubscribers([$topic], $storeId)) {
            return;
        }
        $this->capture->assertSharedConnection($category->getResource()->getConnection());
        $data = $moved ? [
            'parent_id' => (int) $event->getData('parent_id'),
            'previous_parent_id' => (int) $event->getData('prev_parent_id'),
        ] : ['product_ids' => array_values(array_unique(array_map('intval', (array) $event->getData('product_ids'))))];
        $this->capture->publish($topic, $storeId, $data + $this->snapshots->data($category));
    }
}
