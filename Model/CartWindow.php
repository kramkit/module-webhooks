<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class CartWindow extends Value
{
    /**
     * Reject invalid inactivity windows on the server as well as in the form.
     *
     * @return $this
     * @throws LocalizedException When the value is outside the supported interval.
     */
    public function beforeSave()
    {
        $value = $this->getData('value');
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[1-9][0-9]{0,4}\z/', (string)$value)
            || (int)$value > 10080) {
            throw new LocalizedException(__('Enter an inactivity period of 1 to 10,080 minutes.'));
        }
        return parent::beforeSave();
    }
}
