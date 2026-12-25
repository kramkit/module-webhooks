<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Cart;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Policy
{
    public const ENABLED = 'kramkit_webhooks/cart/enabled';
    public const INACTIVITY_MINUTES = 'kramkit_webhooks/cart/inactivity_minutes';
    public const ABANDONED = 'cart.abandoned';
    public const RECOVERED = 'cart.recovered';
    public const RETENTION_SECONDS = 30 * 86400;

    /**
     * Initialize store settings and the outbox subscription check.
     *
     * @param ScopeConfigInterface $config
     * @param OutboxCapture $capture
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly OutboxCapture $capture
    ) {
    }

    /**
     * Resolve the inactivity period for a store with cart tracking and a subscription.
     *
     * @param int $storeId
     * @return int|null Inactivity period in seconds.
     */
    public function delay(int $storeId): ?int
    {
        if ($storeId <= 0 || !$this->config->isSetFlag(self::ENABLED, ScopeInterface::SCOPE_STORE, $storeId)
            || !$this->capture->hasSubscribers([self::ABANDONED, self::RECOVERED], $storeId)
        ) {
            return null;
        }
        $minutes = filter_var(
            $this->config->getValue(self::INACTIVITY_MINUTES, ScopeInterface::SCOPE_STORE, $storeId),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 10080]]
        );
        return ($minutes === false ? 60 : $minutes) * 60;
    }

    /**
     * Format a stored UTC timestamp for an event payload.
     *
     * @param string $date
     * @return string
     */
    public function eventTime(string $date): string
    {
        return str_replace(' ', 'T', $date) . 'Z';
    }
}
