<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Framework\App\ResourceConnection;

class CheckoutFieldsBridge
{
    private const TOPIC = 'kramkit.checkout_fields_saved';

    /**
     * Initialize capture and the sales connection used by checkout answer storage.
     *
     * @param OutboxCapture $capture
     * @param ResourceConnection $resources
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly ResourceConnection $resources
    ) {
    }

    /**
     * Publish the saved answer count in the same transaction as checkout field changes.
     *
     * @param object $subject
     * @param callable $proceed
     * @param int $orderId
     * @param int $storeId
     * @param array<array-key,array<string,mixed>> $rows
     * @return void
     */
    public function aroundReplace(object $subject, callable $proceed, int $orderId, int $storeId, array $rows): void
    {
        if (!$this->capture->hasSubscribers([self::TOPIC], $storeId)) {
            $proceed($orderId, $storeId, $rows);
            return;
        }
        $this->capture->transaction(function () use ($proceed, $orderId, $storeId, $rows): void {
            $proceed($orderId, $storeId, $rows);
            $this->capture->publish(self::TOPIC, $storeId, [
                'entity_id' => $orderId, 'order_id' => $orderId, 'answer_count' => count($rows),
            ]);
        }, $this->resources->getConnection('sales'));
    }
}
