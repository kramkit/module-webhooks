<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use KramKit\Webhooks\Model\Validation\Rules;
use Magento\Framework\Phrase;

class Validation extends Console
{
    /**
     * Return supported validation actions and their translated labels.
     *
     * @return array<string, Phrase>
     */
    public function getValidationEvents(): array
    {
        return [Rules::CART => __('Add to Cart'), Rules::ORDER => __('Place Order')];
    }

    /**
     * Return the translated enforcement mode labels.
     *
     * @return array<string, Phrase>
     */
    public function getValidationModes(): array
    {
        return [
            'disabled' => __('Disabled'),
            'observe' => __('Observe'),
            'open' => __('Fail Open'),
            'closed' => __('Fail Closed'),
        ];
    }

    /**
     * Restrict configuration of writable fields to trusted operators.
     *
     * @return bool
     */
    public function canModify(): bool
    {
        return $this->getAuthorization()->isAllowed('KramKit_Webhooks::modify');
    }

    /**
     * List the response contracts understood by checkout.
     *
     * @return array
     */
    public function changeOptions(): array
    {
        return [
            '' => __('Approve or deny only'),
            'requested_qty' => __('Add to Cart — Reduce the requested quantity'),
            'fulfillment_route' => __('Place Order — Assign a fulfillment route'),
        ];
    }

    /**
     * Return the translated labels for effective decisions.
     *
     * @return array<string, Phrase>
     */
    public function getDecisionOutcomes(): array
    {
        return [
            'test_allow' => __('Test Approved'),
            'test_deny' => __('Test Denied'),
            'test_error' => __('Test Error'),
            'test_modify' => __('Test Change Accepted'),
            'would_modify' => __('Would Change'),
            'change_ready' => __('Change Proposed'),
            'allow' => __('Allowed'),
            'deny' => __('Denied'),
            'observe_allow' => __('Observed Allow'),
            'would_deny' => __('Would Deny'),
            'observe_error' => __('Observed Error'),
            'fail_open' => __('Allowed on Error'),
            'fail_closed' => __('Blocked on Error'),
        ];
    }

    /**
     * Build a validation console URL with a rule, history filter or fragment.
     *
     * @param array $params
     * @return string
     */
    public function getValidationUrl(array $params = []): string
    {
        return $this->getUrl('kkwebhooks/manage/validation', $params);
    }
}
