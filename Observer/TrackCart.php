<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Observer;

use KramKit\Webhooks\Model\Cart\Policy;
use KramKit\Webhooks\Model\Cart\Tracking;
use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use WeakMap;

class TrackCart implements ObserverInterface
{
    /** @var WeakMap<Order, true> */
    private WeakMap $newOrders;

    /**
     * Initialize the cart tracker and preserve new order state until its save completes.
     *
     * @param Policy $policy
     * @param Tracking $tracking
     * @param OutboxCapture $capture
     */
    public function __construct(
        private readonly Policy $policy,
        private readonly Tracking $tracking,
        private readonly OutboxCapture $capture
    ) {
        $this->newOrders = new WeakMap();
    }

    /**
     * Record storefront quote activity and complete tracked carts when an order is created.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $entity = $event->getData('data_object');
        if ($entity instanceof Quote) {
            $this->track($entity);
            return;
        }
        if (!$entity instanceof Order) {
            return;
        }
        if ($event->getName() === 'sales_order_save_before') {
            unset($this->newOrders[$entity]);
            if (!$entity->getId() && (int) $entity->getQuoteId() > 0) {
                $this->newOrders[$entity] = true;
            }
            return;
        }
        if (isset($this->newOrders[$entity])) {
            unset($this->newOrders[$entity]);
            $this->complete($entity);
        }
    }

    /**
     * Track an active nonempty quote in its own store scope.
     *
     * @param Quote $quote
     * @return void
     */
    private function track(Quote $quote): void
    {
        $quoteId = (int) $quote->getId();
        $storeId = (int) $quote->getData('store_id');
        if (!$quoteId || $this->policy->delay($storeId) === null) {
            return;
        }
        $this->capture->assertSharedConnection($quote->getResource()->getConnection());
        if (!$quote->getIsActive() || (int) $quote->getItemsCount() <= 0) {
            $this->tracking->remove($quoteId);
            return;
        }
        $this->tracking->touch($quoteId, $storeId, time());
    }

    /**
     * Consume the tracking record within the native order transaction.
     *
     * @param Order $order
     * @return void
     */
    private function complete(Order $order): void
    {
        $quoteId = (int) $order->getQuoteId();
        $storeId = (int) $order->getStoreId();
        if (!(int) $order->getId() || !$quoteId || $this->policy->delay($storeId) === null) {
            return;
        }
        $this->capture->transaction(function () use ($order, $quoteId, $storeId): void {
            $cart = $this->tracking->locked($quoteId);
            if (!$cart || (int) $cart['store_id'] !== $storeId) {
                return;
            }
            $date = gmdate('Y-m-d H:i:s');
            if ($cart['abandoned_at'] !== null && $cart['expires_at'] > $date
                && $order->getState() !== Order::STATE_CANCELED
            ) {
                $this->capture->publish(Policy::RECOVERED, $storeId, [
                    'cart_reference' => $cart['cart_reference'],
                    'abandoned_at' => $this->policy->eventTime($cart['abandoned_at']),
                    'recovered_at' => $this->policy->eventTime($date),
                    'currency' => (string) $order->getOrderCurrencyCode(),
                    'grand_total' => (string) $order->getGrandTotal(),
                ]);
            }
            $this->tracking->remove($quoteId);
        }, $order->getResource()->getConnection());
    }
}
