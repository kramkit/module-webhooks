<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Design;

use KramKit\Webhooks\Model\Event\Catalog;

/** A registered topic's sample declares the fields that may leave Magento. */
class Fields
{
    public const REDACTED = '[redacted]';

    private const META = [
        'version' => ['Envelope version', 'number'],
        'event_id' => ['Event ID', 'text'],
        'delivery_id' => ['Delivery ID', 'text'],
        'event' => ['Event topic', 'text'],
        'occurred_at' => ['Event time (UTC)', 'text'],
        'store_id' => ['Store view ID', 'number'],
    ];

    private const LABELS = [
        'increment_id' => 'Document number',
        'type_id' => 'Product type',
        'country_id' => 'Country code',
        'currency' => 'Currency code',
        'payment_method' => 'Payment method code',
        'shipping_method' => 'Shipping method code',
        'qty' => 'Quantity',
        'sku' => 'SKU',
        'items' => 'Line items',
    ];

    private const DECIMALS = [
        'grand_total', 'total_paid', 'previous_total_paid', 'total_refunded', 'previous_total_refunded',
        'row_total', 'price', 'previous_price', 'special_price', 'previous_special_price',
    ];

    private const PRIVATE_FIELDS = [
        'customer_id', 'tracking_number', 'previous_tracking_number',
        'email', 'customer_email', 'first_name', 'last_name', 'firstname', 'lastname',
        'telephone', 'phone', 'street', 'postcode', 'postal_code', 'ip_address',
    ];

    private const BLOCKED_FIELDS = [
        'password', 'password_hash', 'secret', 'token', 'api_key', 'access_token', 'refresh_token',
        'private_key', 'authorization', 'card_number', 'cvv', 'cvc', 'payment_details',
    ];

    /** @var array<string, array> */
    private array $schemas = [];

    /** @var array<string, array> Flattened field lists for repeated checks on the same registered topic. */
    private array $topicFields = [];

    /**
     * Initialize the topic catalog that supplies the field schemas.
     *
     * @param Catalog $catalog
     */
    public function __construct(private readonly Catalog $catalog)
    {
    }

    /**
     * List the envelope and data fields that are available for the selected topics.
     *
     * @param string[] $topics Empty to include all catalog topics.
     * @return array<string, array{label: string, type: string, private: bool}>
     */
    public function list(array $topics = []): array
    {
        $single = count($topics) === 1 ? reset($topics) : null;
        if (is_string($single) && isset($this->topicFields[$single])) {
            return $this->topicFields[$single];
        }
        $fields = [];
        foreach (self::META as $path => [$label, $type]) {
            $fields[$path] = ['label' => $label, 'type' => $type, 'private' => false];
        }
        $topics = $topics ?: array_keys($this->catalog->topics());
        foreach ($topics as $topic) {
            $native = str_starts_with($topic, 'magento.');
            foreach ($this->flatten($this->schema($topic), 'data', false, $native) as $path => $field) {
                if (isset($fields[$path]) && $fields[$path]['type'] !== $field['type']) {
                    $fields[$path]['type'] = 'text';
                } else {
                    $fields[$path] = $field;
                }
            }
        }
        if (is_string($single)) {
            $this->topicFields[$single] = $fields;
        }
        return $fields;
    }

    /**
     * Select fields that match the registered topic schema and are eligible for delivery.
     *
     * @param string $topic
     * @param array<string,mixed> $source
     * @return array<string, mixed>
     */
    public function data(string $topic, array $source): array
    {
        return $this->select($this->schema($topic), $source, str_starts_with($topic, 'magento.'));
    }

    /**
     * Apply field privacy settings and built-in masks to the selected payload.
     *
     * @param array<string,mixed> $source
     * @param array<string,string> $privacy
     * @return array<string, mixed>
     */
    public function mask(array $source, array $privacy): array
    {
        return $this->protect($source, $privacy, 'data');
    }

    /**
     * Resolve a dot-delimited path, returning null for an absent value.
     *
     * @param array<string,mixed> $event
     * @param string $path
     * @return mixed
     */
    public function value(array $event, string $path): mixed
    {
        $value = $event;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return $value;
    }

    /**
     * Gather scalar values at a path or across the members of a collection.
     *
     * @param array<string,mixed> $event
     * @param string $path
     * @return list<string|bool|int|float>
     */
    public function values(array $event, string $path): array
    {
        if (str_contains($path, '.*.')) {
            [$collection, $leaf] = explode('.*.', $path, 2);
            $values = [];
            foreach ((array)$this->value($event, $collection) as $item) {
                if (is_array($item)) {
                    $this->addValues($values, $this->value($item, $leaf));
                }
            }
            return $values;
        }

        $values = [];
        $this->addValues($values, $this->value($event, $path));
        return $values;
    }

    /**
     * Resolve and cache the sample shape for a topic.
     *
     * @param string $topic
     * @return array<string, mixed>
     */
    private function schema(string $topic): array
    {
        if (isset($this->schemas[$topic])) {
            return $this->schemas[$topic];
        }
        if ($topic === 'webhook.test') {
            return ['message' => 'Synthetic test'];
        }
        $sample = $this->catalog->sample($topic);
        if ($topic === 'stock.updated') {
            $sample += ['entity_id' => 38, 'product_id' => 52, 'stock_id' => 1, 'website_id' => 1];
        }
        return $this->schemas[$topic] = $sample;
    }

    /**
     * Describe selectable fields, including wildcard paths for collection entries.
     *
     * @param array<string,mixed> $sample
     * @param string $base
     * @param bool $inCollection
     * @param bool $native
     * @return array<string, array{label: string, type: string, private: bool}>
     */
    private function flatten(array $sample, string $base, bool $inCollection = false, bool $native = false): array
    {
        $fields = [];
        foreach ($sample as $key => $example) {
            if (in_array($key, self::BLOCKED_FIELDS, true)) {
                continue;
            }
            $path = $base . '.' . $key;
            if (is_array($example) && !array_is_list($example)) {
                $fields += $this->flatten($example, $path, $inCollection);
                continue;
            }
            $type = $this->type($example, $native ? '' : (string)$key);
            if ($type === 'collection' && $inCollection) {
                continue;
            }
            $fields[$path] = [
                'label' => self::LABELS[$key] ?? ucfirst(str_replace('_', ' ', (string)$key)),
                'type' => $type,
                'private' => in_array($key, self::PRIVATE_FIELDS, true),
            ];
            if ($type === 'collection') {
                $fields += $this->flatten($example[0], $path . '.*', true);
            }
        }
        return $fields;
    }

    /**
     * Recursively keep schema fields whose values have a supported structure.
     *
     * @param array<string,mixed> $schema
     * @param array<string,mixed> $source
     * @param bool $native
     * @return array<string, mixed>
     */
    private function select(array $schema, array $source, bool $native = false): array
    {
        $safe = [];
        foreach ($source as $key => $value) {
            if (!array_key_exists($key, $schema) || in_array($key, self::BLOCKED_FIELDS, true)) {
                continue;
            }
            $example = $schema[$key];
            if ($value === null) {
                $safe[$key] = null;
            } elseif (is_array($example) && is_array($value) && !array_is_list($example)) {
                $safe[$key] = $this->select($example, $value);
            } elseif (is_array($example) && is_array($value)) {
                $type = $this->type($example, $native ? '' : (string)$key);
                $safe[$key] = $this->selectList($example, $value, $type);
            } elseif (!is_array($example)) {
                $safe[$key] = $this->scalar($value, $this->type($example, $native ? '' : (string)$key));
            }
        }
        return $safe;
    }

    /**
     * Keep eligible scalar values or filter each record in a collection.
     *
     * @param list<mixed> $example
     * @param array<array-key,mixed> $source
     * @param string $type
     * @return list<mixed>
     */
    private function selectList(array $example, array $source, string $type): array
    {
        $safe = [];
        if (!$example) {
            return $safe;
        }
        foreach ($source as $value) {
            if ($type === 'collection') {
                if (is_array($value)) {
                    $safe[] = $this->select($example[0], $value);
                }
                continue;
            }
            $scalar = $this->scalar($value, $type === 'numbers' ? 'number' : 'text');
            if ($scalar !== null) {
                $safe[] = $scalar;
            }
        }
        return $safe;
    }

    /**
     * Infer the designer field type from the sample value and field name.
     *
     * @param mixed $example
     * @param string $key
     * @return string
     */
    private function type(mixed $example, string $key): string
    {
        if (is_array($example)) {
            $item = $example[0] ?? null;
            return match (true) {
                is_array($item) => 'collection',
                is_int($item), is_float($item) => 'numbers',
                default => 'strings',
            };
        }
        return match (true) {
            is_int($example), is_float($example), in_array($key, self::DECIMALS, true),
                $key === 'parent_item_id' => 'number',
            is_bool($example) => 'boolean',
            default => 'text',
        };
    }

    /**
     * Keep a supported scalar as supplied and return null for other values.
     *
     * @param mixed $value
     * @param string $type
     * @return mixed
     */
    private function scalar(mixed $value, string $type): mixed
    {
        $valid = match ($type) {
            'number' => (is_int($value) || is_float($value) || is_string($value)) && is_numeric($value)
                && is_finite((float)$value),
            'boolean' => is_bool($value) || in_array($value, [0, 1, '0', '1'], true),
            default => is_string($value) || is_int($value) || (is_float($value) && is_finite($value))
                || is_bool($value),
        };
        return $valid ? $value : null;
    }

    /**
     * Recursively apply masks and omissions using paths that account for list entries.
     *
     * @param array<array-key,mixed> $source
     * @param array<string,string> $privacy
     * @param string $base
     * @return array<array-key, mixed>
     */
    private function protect(array $source, array $privacy, string $base): array
    {
        foreach ($source as $key => $value) {
            $path = $base . '.' . (is_int($key) ? '*' : $key);
            $mode = $privacy[$path] ?? (in_array($key, self::PRIVATE_FIELDS, true) ? 'mask' : '');
            if ($mode === 'omit') {
                unset($source[$key]);
            } elseif ($mode === 'mask' && $value !== null) {
                $source[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $source[$key] = $this->protect($value, $privacy, $path);
            }
        }
        return $source;
    }

    /**
     * Append non-null scalar members for use in rule comparisons.
     *
     * @param list<string|bool|int|float> $values
     * @param mixed $value
     * @return void
     */
    private function addValues(array &$values, mixed $value): void
    {
        foreach (is_array($value) ? $value : [$value] as $scalar) {
            if ($scalar !== null && is_scalar($scalar)) {
                $values[] = $scalar;
            }
        }
    }
}
