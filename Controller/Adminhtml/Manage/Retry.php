<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use Magento\Framework\Phrase;

class Retry extends DeliveryAction
{
    /**
     * Queue the delivery for retry and return the operator confirmation.
     *
     * @param int $id
     * @return Phrase
     */
    protected function updateDelivery(int $id): Phrase
    {
        $this->management->retry($id);
        return __('The webhook delivery was queued for retry.');
    }
}
