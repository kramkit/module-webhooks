<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\EntitySnapshot;
use KramKit\Webhooks\Model\Event\OrderSnapshot;
use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Catalog\Model\ResourceModel\Product\Action;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;

class CaptureMassProduct
{
    private const TOPIC = 'product.mass_updated';
    private const ATTRIBUTES = ['status', 'visibility', 'price', 'special_price', 'tax_class_id', 'weight'];

    /**
     * Initialize the product collection, snapshot helpers and outbox capture.
     *
     * @param OutboxCapture $capture
     * @param OrderSnapshot $orders
     * @param EntitySnapshot $snapshots
     * @param CollectionFactory $products
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly OrderSnapshot $orders,
        private readonly EntitySnapshot $snapshots,
        private readonly CollectionFactory $products
    ) {
    }

    /**
     * Capture product snapshots in the same transaction as a subscribed mass update.
     *
     * @param Action $subject
     * @param callable $proceed
     * @param array<int|string> $ids
     * @param array<string,mixed> $attributes
     * @param int|string $storeId
     * @return mixed
     */
    public function aroundUpdateAttributes(Action $subject, callable $proceed, $ids, $attributes, $storeId): mixed
    {
        if (!$ids || !$this->capture->hasSubscribers([self::TOPIC], (int) $storeId)) {
            return $proceed($ids, $attributes, $storeId);
        }
        return $this->capture->transaction(function () use ($proceed, $ids, $attributes, $storeId): mixed {
            $result = $proceed($ids, $attributes, $storeId);
            $changed = array_values(array_intersect(self::ATTRIBUTES, array_keys($attributes)));
            foreach (array_chunk(array_unique(array_map('intval', $ids)), 200) as $chunk) {
                $categories = $this->orders->categoryIds($chunk);
                $products = $this->products->create();
                $products->setStoreId((int) $storeId)->addIdFilter($chunk)->addAttributeToSelect(self::ATTRIBUTES);
                $rows = [];
                foreach ($products as $product) {
                    $id = (int) $product->getId();
                    $rows[] = ['entity_id' => $id, 'attributes' => $changed]
                        + $this->snapshots->product($product, $categories[$id] ?? []);
                }
                $this->capture->batch(self::TOPIC, (int) $storeId, $rows);
            }
            return $result;
        }, $subject->getConnection());
    }
}
