<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Validation;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use WeakMap;

class OrderRoute implements ObserverInterface
{
    /** @var WeakMap<Quote, string> Routes limited to a single synchronous submit call. */
    private WeakMap $routes;

    /**
     * Initialize request-local quote associations.
     */
    public function __construct()
    {
        $this->routes = new WeakMap();
    }

    /**
     * Restrict an approved route to this submission, even when order conversion fails.
     *
     * @param Quote $quote
     * @param string $route
     * @param callable $submit
     * @return mixed
     */
    public function submit(Quote $quote, string $route, callable $submit): mixed
    {
        if (isset($this->routes[$quote])) {
            throw new LocalizedException(__('This cart is already being submitted.'));
        }
        $this->routes[$quote] = $route;
        try {
            return $submit();
        } finally {
            unset($this->routes[$quote]);
        }
    }

    /**
     * Attach only the merchant-approved fulfillment tag to the converted order before payment.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $quote = $event->getData('quote');
        $order = $event->getData('order');
        if (!$quote instanceof Quote || !isset($this->routes[$quote])) {
            return;
        }
        $route = $this->routes[$quote];
        if (!$order instanceof Order || (int)$order->getQuoteId() !== (int)$quote->getId()
            || (int)$order->getStoreId() !== (int)$quote->getStoreId()
            || ($order->hasData('kramkit_fulfillment_route') && $order->getData('kramkit_fulfillment_route') !== $route)
        ) {
            throw new LocalizedException(__('The fulfillment route could not be confirmed. Please try again.'));
        }
        $order->setData('kramkit_fulfillment_route', $route);
    }
}
