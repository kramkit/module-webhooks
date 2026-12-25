<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class AlertRecipient extends Value
{
    /**
     * Validate the saved configuration value.
     *
     * @return $this
     */
    public function beforeSave()
    {
        $recipient = (new AlertAddress())->normalize($this->getValue());
        if ($recipient === null) {
            throw new LocalizedException(__('Enter a single email address for Webhooks health alerts.'));
        }
        $this->setValue($recipient);
        return parent::beforeSave();
    }
}
