<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Http;

use JsonException;
use Magento\Framework\Exception\LocalizedException;
use SensitiveParameter;
use stdClass;

class DeliveryOptions
{
    public const MAX_TIMEOUT_MS = 10000;
    public const METHODS = ['POST', 'PUT', 'PATCH'];
    public const DEFAULTS = ['http_method' => 'POST', 'payload_format' => 'json', 'timeout_ms' => self::MAX_TIMEOUT_MS];

    /**
     * Validate queued delivery settings from saved policy or editable input.
     *
     * @param array $input
     * @return array{http_method: string, payload_format: string, timeout_ms: int}
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Shared stateless policy validation.
    public static function normalize(array $input): array
    {
        $input += self::DEFAULTS;
        if (!in_array($input['http_method'], self::METHODS, true)) {
            throw new LocalizedException(__('Choose POST, PUT or PATCH for webhook delivery.'));
        }
        if (!in_array($input['payload_format'], ['json', 'form'], true)) {
            throw new LocalizedException(__('Choose JSON or form data for webhook delivery.'));
        }
        $timeout = $input['timeout_ms'];
        if (is_string($timeout) && preg_match('/\A[1-9][0-9]{0,4}\z/', $timeout)) {
            $timeout = (int)$timeout;
        }
        if (!is_int($timeout) || $timeout < 1 || $timeout > self::MAX_TIMEOUT_MS) {
            throw new LocalizedException(
                __('Enter a webhook timeout from 1 to %1 milliseconds.', self::MAX_TIMEOUT_MS)
            );
        }
        return [
            'http_method' => $input['http_method'],
            'payload_format' => $input['payload_format'],
            'timeout_ms' => $timeout,
        ];
    }

    /**
     * Encode each top-level payload field as a form field, using JSON for non-string values.
     *
     * @param string $body
     * @return string
     * @throws JsonException
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- The encoding has no service dependencies.
    public static function formBody(#[SensitiveParameter] string $body): string
    {
        $payload = json_decode($body, false, 128, JSON_THROW_ON_ERROR);
        if (!$payload instanceof stdClass) {
            throw new JsonException('Webhook form data requires a JSON object.');
        }
        $fields = [];
        foreach (get_object_vars($payload) as $key => $value) {
            $fields[$key] = is_string($value) ? $value : json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            );
        }
        return http_build_query($fields, '', '&', PHP_QUERY_RFC1738);
    }
}
