<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use KramKit\Webhooks\Model\Http\Diagnostics;
use KramKit\Webhooks\Model\Management;
use Magento\Backend\Block\Template\Context;
use Magento\Store\Model\StoreManagerInterface;

class Delivery extends Console
{
    /**
     * Initialize the delivery detail block with its diagnostic formatter.
     *
     * @param Context $context
     * @param Management $management
     * @param StoreManagerInterface $storeManager
     * @param Diagnostics $diagnostics
     * @param array $data
     */
    public function __construct(
        Context $context,
        Management $management,
        StoreManagerInterface $storeManager,
        private readonly Diagnostics $diagnostics,
        array $data = []
    ) {
        parent::__construct($context, $management, $storeManager, $data);
    }

    /**
     * Describe the action a merchant can take for a delivery error or HTTP response.
     *
     * @param string $error
     * @param int $status
     * @return string
     */
    public function diagnostic(string $error, int $status): string
    {
        return $this->diagnostics->explain($error, $status);
    }

    /**
     * Return the delivery record loaded by the admin action.
     *
     * @return array
     */
    public function getDelivery(): array
    {
        return $this->getData('delivery');
    }

    /**
     * Return the recorded attempts for the displayed delivery.
     *
     * @return array
     */
    public function getAttempts(): array
    {
        return $this->management->attempts((int) $this->getDelivery()['id']);
    }

    /**
     * Check availability before offering a single redelivery of the original payload.
     *
     * @return bool
     */
    public function canRedeliver(): bool
    {
        $row = $this->getDelivery();
        return $row['status'] === 'delivered' && !empty($row['enabled'])
            && (string)($row['replay_until'] ?? '') > gmdate('Y-m-d H:i:s')
            && $this->getAuthorization()->isAllowed('KramKit_Webhooks::redeliver');
    }

    /**
     * Check permission and status before showing the cancel action.
     *
     * @param string $status
     * @return bool
     */
    public function canCancelDelivery(string $status): bool
    {
        return $this->canRetry() && in_array($status, ['pending', 'retry', 'failed'], true);
    }
}
