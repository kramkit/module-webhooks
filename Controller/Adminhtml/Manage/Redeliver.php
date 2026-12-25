<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class Redeliver extends DeliveryAction
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::redeliver';

    /**
     * Require an explicit confirmation of a retained success before queueing one more attempt.
     *
     * @param int $id
     * @return Phrase
     * @throws LocalizedException When confirmation is missing or invalid.
     */
    protected function updateDelivery(int $id): Phrase
    {
        $post = $this->postData();
        $formKey = $post['form_key'] ?? null;
        if (!is_string($formKey) || $this->getRequest()->getParam('form_key') !== $formKey
            || !$this->_formKeyValidator->validate($this->getRequest())
            || ($post['confirm'] ?? null) !== '1') {
            throw new LocalizedException(__('Confirm the redelivery on the delivery page.'));
        }
        $this->management->redeliver(
            $id,
            $this->readId($post['attempts'] ?? null) ?? 0,
            $this->readId($post['revision'] ?? null) ?? 0
        );
        return __('One redelivery was queued with the original delivery ID.');
    }
}
