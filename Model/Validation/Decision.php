<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Validation;

use Magento\Framework\Phrase;

class Decision
{
    private const REASONS = ['stock', 'region', 'limit', 'policy'];
    private const ERRORS = [
        'timeout', 'invalid_request', 'blocked_address', 'dns_failure', 'network_error',
        'tls_error', 'unsupported_auth', 'transport_unavailable', 'response_too_large', 'http_error',
    ];

    /**
     * Accept only a complete, unambiguous decision for this request. Never reflect response text.
     *
     * @param array $response
     * @param string $id
     * @return string
     */
    public function parse(#[\SensitiveParameter] array $response, string $id): string
    {
        $result = $this->decode($response, $id);
        return is_string($result) ? $result : 'invalid_response';
    }

    /**
     * Accept signed changes only for the configured field and this exact action.
     *
     * @param array $response
     * @param string $id
     * @param string $event
     * @param array $rule
     * @param array $data
     * @param string $secret
     * @return array{string, array}
     */
    public function review(
        #[\SensitiveParameter] array $response,
        string $id,
        string $event,
        #[\SensitiveParameter] array $rule,
        #[\SensitiveParameter] array $data,
        #[\SensitiveParameter] string $secret
    ): array {
        $result = $this->decode($response, $id);
        if (is_string($result)) {
            return [$result, []];
        }
        $field = $result['field'];
        $value = $result['value'];
        if ($field !== ($rule['change_field'] ?? '') || !$this->permitted($event, $field, $value, $rule, $data)) {
            return ['change_forbidden', []];
        }
        $message = implode("\n", ['kramkit.modify.v1', $id, $event, $field, (string)$value]);
        $expected = 'v1=' . hash_hmac('sha256', $message, $secret);
        if (!hash_equals($expected, $result['signature'])) {
            return ['bad_signature', []];
        }
        return ['modify', [$field => $value]];
    }

    /**
     * A change can only reduce a requested whole-unit addition or select a local routing code.
     *
     * @param string $event
     * @param string $field
     * @param mixed $value
     * @param array $rule
     * @param array $data
     * @return bool
     */
    private function permitted(string $event, string $field, mixed $value, array $rule, array $data): bool
    {
        if ($event === Rules::CART && $field === 'requested_qty') {
            $qty = $data['requested_qty'] ?? 0;
            return is_int($value) && $value > 0 && $value < $qty && $qty <= 100000000 && (int)$qty == $qty;
        }
        return $event === Rules::ORDER && $field === 'fulfillment_route' && is_string($value)
            && preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $value)
            && in_array($value, explode(',', $rule['route_codes'] ?? ''), true);
    }

    /**
     * Decode the body once and keep untrusted tokens out of the journal.
     *
     * @param array $response
     * @param string $id
     * @return string|array
     */
    private function decode(#[\SensitiveParameter] array $response, string $id): string|array
    {
        if (($response['error'] ?? '') !== '' || ($response['status'] ?? 0) !== 200) {
            return in_array($response['error'] ?? '', self::ERRORS, true) ? $response['error'] : 'http_error';
        }
        $body = $response['body'] ?? null;
        if (!is_string($body) || strlen($body) > 4096 || str_contains($body, '\\')) {
            return 'invalid_response';
        }
        try {
            $value = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'invalid_response';
        }
        // All keys and values are fixed ASCII tokens. Reject duplicate keys before using the decoded object.
        if (!is_array($value) || substr_count($body, ':') !== count($value)
            || ($value['request_id'] ?? null) !== $id) {
            return 'invalid_response';
        }
        if (($value['decision'] ?? null) === 'modify' && count($value) === 5
            && is_string($value['field'] ?? null) && is_string($value['signature'] ?? null)
            && isset($value['value'])) {
            return $value;
        }
        if (array_diff_key($value, ['request_id' => 1, 'decision' => 1, 'code' => 1])) {
            return 'invalid_response';
        }
        if (($value['decision'] ?? null) === 'allow' && count($value) === 2) {
            return 'allow';
        }
        if (($value['decision'] ?? null) === 'deny') {
            $code = array_key_exists('code', $value) ? $value['code'] : 'policy';
            if (in_array($code, self::REASONS, true)) {
                return $code;
            }
        }
        return 'invalid_response';
    }

    /**
     * Separate an explicit business rejection from an infrastructure problem.
     *
     * @param string $mode
     * @param string $reason
     * @return string
     */
    public function outcome(string $mode, string $reason): string
    {
        if ($reason === 'modify') {
            return $mode === 'observe' ? 'would_modify' : 'change_ready';
        }
        if ($reason === 'route_conflict') {
            return 'deny';
        }
        if ($reason === 'allow') {
            return $mode === 'observe' ? 'observe_allow' : 'allow';
        }
        if (in_array($reason, self::REASONS, true)) {
            return $mode === 'observe' ? 'would_deny' : 'deny';
        }
        return match ($mode) {
            'observe' => 'observe_error',
            'open' => 'fail_open',
            default => 'fail_closed',
        };
    }

    /**
     * Choose a local, translatable shopper message.
     *
     * @param string $reason
     * @return Phrase
     */
    public function message(string $reason): Phrase
    {
        return match ($reason) {
            'stock' => __('The requested quantity is unavailable. Please check your cart.'),
            'region' => __('An item is unavailable for this destination. Please review your shipping address.'),
            'limit' => __('This purchase exceeds an allowed limit. Please review your cart.'),
            'policy' => __('This purchase could not be approved. Please contact the store.'),
            default => __('We could not validate your cart right now. Please try again shortly.'),
        };
    }
}
