<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Native;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use WeakMap;

/**
 * Compile a bounded list of typed fields and read only those fields from an event.
 *
 * @phpstan-type Field array{path: list<string>, type: string, optional: bool}
 * @phpstan-type Definition array{store_path: list<string>, fields: array<string, Field>}
 */
class Projection
{
    private const MAX_FIELDS = 24;
    private const MAX_MAPPING_BYTES = 4096;
    private const MAX_STRING_BYTES = 1024;
    private const MAX_SAFE_NUMBER = 9007199254740991;
    private const SAMPLE = ['string' => 'Example', 'integer' => 1, 'number' => 1.5, 'boolean' => true];
    private const BLOCKED_KEYS = [
        'globals', 'server', 'env', 'environment', 'get', 'post', 'files', 'request', 'response',
        'config', 'configuration', 'constructor', 'prototype', 'class', 'method', 'callable',
        'headers', 'key', 'ip', 'ipv4', 'ipv6', 'cc', 'pan', 'pin', 'dob', 'ssn', 'pwd',
        'jwt', 'otp', 'totp', 'salt', 'nonce', 'raw',
    ];
    private const WRAPPER_KEYS = ['context', 'data', 'body', 'payload'];
    private const SENSITIVE_KEY = '/(?:auth|password|passwd|passphrase|secret|token|credential|bearer'
        . '|privatekey|apikey|accesskey|encryptionkey|session|cookie|csrf|formkey|hmac|signature'
        . '|protectcode|confirmation|resetcode|payment|card|ccnumber|ccexp|cvv|cvc|bank|iban|billing'
        . '|customer|subscriber|email|phone|contact|street|address|postcode|postalcode|zipcode'
        . '|firstname|middlename|lastname|fullname|surname|username|taxid|vatid|birth|passport'
        . '|remoteip|ipaddress|forwardedfor|useragent|trackingnumber|nationalid|socialsecurity)/';

    /**
     * Compile field declarations and an optional store ID path without reading live data.
     *
     * @param string $mapping
     * @param string $storePath
     * @return array
     * @phpstan-return Definition
     * @throws LocalizedException When a field declaration or path is invalid.
     */
    public function compile(#[\SensitiveParameter] string $mapping, string $storePath): array
    {
        if (strlen($mapping) > self::MAX_MAPPING_BYTES) {
            throw new LocalizedException(__('The event field declarations are too long.'));
        }
        $pattern = '/\A([a-z][a-z0-9_]{0,63})[ \t]*=[ \t]*([^:]+):[ \t]*'
            . '(string|integer|number|boolean)(\??)\z/';
        $fields = [];
        foreach (preg_split('/\r\n|\n|\r/', $mapping) ?: [] as $line) {
            $line = trim($line, " \t");
            if ($line === '') {
                continue;
            }
            if (!preg_match($pattern, $line, $parts) || isset($fields[$parts[1]])
                || !$this->allowed($parts[1])) {
                throw new LocalizedException(__('Use a unique, allowed field name, path and type on each line.'));
            }
            $path = trim($parts[2], " \t");
            $metadata = $path === '@event' && $parts[3] === 'string';
            $fields[$parts[1]] = [
                'path' => $metadata ? ['@event'] : $this->path($path),
                'type' => $parts[3],
                'optional' => $parts[4] === '?',
            ];
            if (count($fields) > self::MAX_FIELDS) {
                throw new LocalizedException(__('Declare at most %1 event fields.', self::MAX_FIELDS));
            }
        }
        if (!$fields) {
            throw new LocalizedException(__('Declare at least one event field.'));
        }
        $storePath = trim($storePath, " \t");
        return ['store_path' => $storePath === '' ? [] : $this->path($storePath), 'fields' => $fields];
    }

    /**
     * Build a synthetic payload for the event catalog and designer.
     *
     * @param array $compiled
     * @phpstan-param Definition $compiled
     * @return array<string, string|int|float|bool>
     */
    public function sample(array $compiled): array
    {
        return array_map(static fn (array $field) => self::SAMPLE[$field['type']], $compiled['fields']);
    }

    /**
     * Read the store ID and allowlisted scalars. Omit absent optional paths and reject any bad value.
     *
     * @param array $compiled
     * @phpstan-param Definition $compiled
     * @param array $data
     * @param string $eventName
     * @return array{store_id: int, data: array<string, string|int|float|bool>}|null
     */
    public function project(
        array $compiled,
        #[\SensitiveParameter] array $data,
        string $eventName = ''
    ): ?array {
        /** @var WeakMap<DataObject, array|false> $objects */
        $objects = new WeakMap();
        $storeId = 0;
        if ($compiled['store_path']) {
            [, $store] = $this->read($data, $compiled['store_path'], $objects);
            $storeId = $this->integer($store);
            if ($storeId === null || $storeId < 1 || $storeId > 65535) {
                return null;
            }
        }
        $payload = [];
        foreach ($compiled['fields'] as $alias => $field) {
            if ($field['path'] === ['@event']) {
                if ($eventName === '') {
                    return null;
                }
                $payload[$alias] = $eventName;
                continue;
            }
            [$present, $value] = $this->read($data, $field['path'], $objects);
            if (!$present && $field['optional']) {
                continue;
            }
            $scalar = $this->scalar($value, $field['type']);
            if ($scalar === null) {
                return null;
            }
            $payload[$alias] = $scalar;
        }
        return $payload ? ['store_id' => $storeId, 'data' => $payload] : null;
    }

    /**
     * Restrict a path to simple keys with a bounded depth and optional numeric indices.
     *
     * @param string $path
     * @return list<string>
     * @throws LocalizedException When a path is invalid.
     */
    private function path(string $path): array
    {
        $parts = explode('.', $path, 7);
        if (count($parts) > 6) {
            throw new LocalizedException(__('Use up to six keys in an event field path.'));
        }
        $last = count($parts) - 1;
        foreach ($parts as $i => $part) {
            if (!preg_match('/\A(?:[a-zA-Z][a-zA-Z0-9_]{0,63}|0|[1-9][0-9]{0,3})\z/', $part)
                || !$this->allowed($part, $i === $last)) {
                throw new LocalizedException(__('Use allowed keys in event field paths.'));
            }
        }
        return $parts;
    }

    /**
     * Reject sensitive keys independent of spelling with underscores and camel case.
     *
     * @param string $key
     * @param bool $terminal
     * @return bool
     */
    private function allowed(string $key, bool $terminal = true): bool
    {
        $normalized = strtolower(str_replace('_', '', $key));
        return !in_array($normalized, self::BLOCKED_KEYS, true)
            && (!$terminal || !in_array($normalized, self::WRAPPER_KEYS, true))
            && !preg_match(self::SENSITIVE_KEY, $normalized);
    }

    /**
     * Read a literal field path from arrays or the backed data of a Magento DataObject.
     *
     * @param array $data
     * @param list<string> $path
     * @param WeakMap $objects
     * @phpstan-param WeakMap<DataObject, array|false> $objects
     * @return array{bool, mixed}
     */
    private function read(#[\SensitiveParameter] array $data, array $path, WeakMap $objects): array
    {
        $value = $data;
        foreach ($path as $key) {
            if ($value instanceof DataObject) {
                // Inspect backed data without invoking overrides, interceptors or lazy initialization.
                if (!isset($objects[$value])) {
                    $stored = get_mangled_object_vars($value)["\0*\0_data"] ?? null;
                    $objects[$value] = is_array($stored) ? $stored : false;
                }
                $value = $objects[$value];
            }
            if (!is_array($value)) {
                return [true, null];
            }
            if (!array_key_exists($key, $value)) {
                return [false, null];
            }
            $value = $value[$key];
        }
        return [true, $value];
    }

    /**
     * Convert wire values conservatively and preserve the declared scalar type.
     *
     * @param mixed $value
     * @param string $type
     * @return string|int|float|bool|null
     */
    private function scalar(#[\SensitiveParameter] mixed $value, string $type): string|int|float|bool|null
    {
        return match ($type) {
            'string' => is_string($value) && strlen($value) <= self::MAX_STRING_BYTES
                && mb_check_encoding($value, 'UTF-8') && preg_match('/\p{Cc}/u', $value) === 0 ? $value : null,
            'integer' => $this->integer($value),
            'number' => $this->number($value),
            'boolean' => match ($value) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => null,
            },
            default => null,
        };
    }

    /**
     * Accept an integer or a canonical signed integer string within the JSON safe integer range.
     *
     * @param mixed $value
     * @return int|null
     */
    private function integer(#[\SensitiveParameter] mixed $value): ?int
    {
        if (is_string($value) && preg_match('/\A(?:0|-?[1-9][0-9]{0,15})\z/', $value)) {
            $value = (int)$value;
        }
        return is_int($value) && $value >= -self::MAX_SAFE_NUMBER && $value <= self::MAX_SAFE_NUMBER ? $value : null;
    }

    /**
     * Accept finite numbers or plain decimal strings of bounded length and magnitude.
     *
     * @param mixed $value
     * @return float|null
     */
    private function number(#[\SensitiveParameter] mixed $value): ?float
    {
        if (is_string($value) && preg_match('/\A-?(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,16})?\z/', $value)) {
            $value = (float)$value;
        }
        return (is_int($value) || is_float($value)) && is_finite((float)$value)
            && abs($value) <= self::MAX_SAFE_NUMBER ? (float)$value : null;
    }
}
