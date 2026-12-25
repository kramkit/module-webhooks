<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Cart;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class Sweep
{
    private const CANDIDATE_LIMIT = 100;

    /**
     * Initialize the services for the bounded cart scan.
     *
     * @param Tracking $tracking
     * @param Policy $policy
     * @param OutboxCapture $capture
     * @param StoreManagerInterface $stores
     * @param ResourceConnection $resources
     */
    public function __construct(
        private readonly Tracking $tracking,
        private readonly Policy $policy,
        private readonly OutboxCapture $capture,
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resources
    ) {
    }

    /**
     * Check a bounded number of due entries and remove an expired page.
     *
     * @return void
     */
    public function execute(): void
    {
        $now = time();
        $this->tracking->prune(gmdate('Y-m-d H:i:s', $now));
        $stores = array_values($this->stores->getStores());
        if (!$stores) {
            return;
        }
        // Rotate the first store to let other stores advance when one has a large backlog.
        $offset = intdiv($now, 60) % count($stores);
        $stores = array_merge(array_slice($stores, $offset), array_slice($stores, 0, $offset));
        $remaining = self::CANDIDATE_LIMIT;
        foreach ($stores as $store) {
            $storeId = (int) $store->getId();
            $delay = $store->getIsActive() ? $this->policy->delay($storeId) : null;
            if ($delay === null) {
                continue;
            }
            $cutoff = gmdate('Y-m-d H:i:s', $now - $delay);
            foreach ($this->tracking->due($storeId, $cutoff, $remaining) as $quoteId) {
                $this->capture->assertSharedConnection($this->resources->getConnection('checkout'));
                $this->capture->assertSharedConnection($this->resources->getConnection('sales'));
                $this->capture->transaction(fn () => $this->process($quoteId, $storeId, $cutoff, $now));
                if (--$remaining === 0) {
                    return;
                }
            }
        }
    }

    /**
     * Revalidate a candidate while holding the quote and tracker locks.
     *
     * @param int $quoteId
     * @param int $storeId
     * @param string $cutoff
     * @param int $now
     * @return void
     */
    private function process(int $quoteId, int $storeId, string $cutoff, int $now): void
    {
        $quote = $this->tracking->lockQuote($quoteId);
        $cart = $this->tracking->locked($quoteId);
        if (!$cart || (int) $cart['store_id'] !== $storeId || $cart['abandoned_at'] !== null
            || $cart['activity_at'] > $cutoff
        ) {
            return;
        }
        $date = gmdate('Y-m-d H:i:s', $now);
        if (!$quote || (int) $quote['store_id'] !== $storeId || !$quote['is_active']
            || !(int) $quote['items_count'] || $cart['expires_at'] <= $date || $this->tracking->hasOrder($quoteId)
        ) {
            $this->tracking->remove($quoteId);
            return;
        }
        if ($quote['updated_at'] > $cart['activity_at']) {
            $this->tracking->touch($quoteId, $storeId, strtotime($quote['updated_at'] . ' UTC'));
            return;
        }

        $reference = bin2hex(random_bytes(16));
        $this->tracking->markAbandoned($quoteId, $reference, $now);
        $this->capture->publish(Policy::ABANDONED, $storeId, [
            'cart_reference' => $reference,
            'last_activity_at' => $this->policy->eventTime($cart['activity_at']),
            'abandoned_at' => $this->policy->eventTime($date),
            'items_count' => (int) $quote['items_count'],
            'currency' => (string) $quote['quote_currency_code'],
            'grand_total' => (string) $quote['grand_total'],
        ]);
    }
}
