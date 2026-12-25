<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use Magento\Framework\Phrase;

class Cancel extends DeliveryAction
{
    /**
     * Cancel the delivery and return the confirmation displayed to the operator.
     *
     * @param int $id
     * @return Phrase
     */
    protected function updateDelivery(int $id): Phrase
    {
        $this->management->cancel($id);
        return __('The webhook delivery was canceled.');
    }
}
