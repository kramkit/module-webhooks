<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Validation\Gate;
use KramKit\Webhooks\Model\Validation\OrderRoute;
use KramKit\Webhooks\Model\Validation\Rules;
use KramKit\Webhooks\Model\Validation\Snapshot;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;

class ValidateOrder
{
    /**
     * Initialize checkout checks.
     *
     * @param Gate $gate
     * @param Snapshot $snapshot
     * @param OrderRoute $routes
     */
    public function __construct(
        private readonly Gate $gate,
        private readonly Snapshot $snapshot,
        private readonly OrderRoute $routes
    ) {
    }

    /**
     * Stop denied orders before conversion and release route state on every exit path.
     *
     * @param QuoteManagement $subject
     * @param callable $proceed
     * @param Quote $quote
     * @param mixed $arguments
     * @return mixed
     */
    public function aroundSubmit(QuoteManagement $subject, callable $proceed, Quote $quote, mixed ...$arguments): mixed
    {
        $changes = $this->gate->check(Rules::ORDER, (int)$quote->getStoreId(), fn () => $this->snapshot->order($quote));
        if (!isset($changes['fulfillment_route'])) {
            return $proceed($quote, ...$arguments);
        }
        return $this->routes->submit(
            $quote,
            $changes['fulfillment_route'],
            static fn () => $proceed($quote, ...$arguments)
        );
    }
}
