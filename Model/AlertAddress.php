<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\NoRFCWarningsValidation;

class AlertAddress
{
    /**
     * Validate and normalize a single mailbox. A blank value leaves the address unset.
     *
     * @param mixed $value Configuration value.
     * @return ?string
     */
    public function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $address = trim($value, ' ');
        if ($address === '') {
            return '';
        }
        if (preg_match('/[\x00-\x20\x7f]/', $address)
            || !(new EmailValidator())->isValid($address, new NoRFCWarningsValidation())) {
            return null;
        }
        return $address;
    }
}
