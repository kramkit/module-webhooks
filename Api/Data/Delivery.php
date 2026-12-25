<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api\Data;

use Magento\Framework\Api\AbstractSimpleObject;
use SensitiveParameter;

/** @api */
class Delivery extends AbstractSimpleObject
{
    /**
     * Initialize the public fields from the delivery record.
     *
     * @param array<string,mixed> $row
     */
    public function __construct(#[SensitiveParameter] array $row)
    {
        parent::__construct([
            'id' => (string)($row['id'] ?? ''),
            'delivery_id' => (string)($row['delivery_id'] ?? ''),
            'endpoint_id' => (int)($row['endpoint_id'] ?? 0),
            'topic' => (string)($row['topic'] ?? ''),
            'store_id' => (int)($row['store_id'] ?? 0),
            'synthetic' => (bool)($row['synthetic'] ?? false),
            'status' => (string)($row['status'] ?? ''),
            'attempts' => (int)($row['attempts'] ?? 0),
            'http_status' => (int)($row['http_status'] ?? 0),
            'error_code' => (string)($row['error_code'] ?? ''),
            'created_at' => (string)($row['created_at'] ?? ''),
            'available_at' => (string)($row['available_at'] ?? ''),
            'updated_at' => (string)($row['updated_at'] ?? ''),
        ]);
    }

    /**
     * Delivery row identifier.
     *
     * @return string
     */
    public function getId(): string
    {
        return $this->_get('id') ?? '';
    }

    /**
     * Stable delivery identifier.
     *
     * @return string
     */
    public function getDeliveryId(): string
    {
        return $this->_get('delivery_id') ?? '';
    }

    /**
     * Endpoint identifier.
     *
     * @return int
     */
    public function getEndpointId(): int
    {
        return $this->_get('endpoint_id') ?? 0;
    }

    /**
     * Event name.
     *
     * @return string
     */
    public function getTopic(): string
    {
        return $this->_get('topic') ?? '';
    }

    /**
     * Store view identifier.
     *
     * @return int
     */
    public function getStoreId(): int
    {
        return $this->_get('store_id') ?? 0;
    }

    /**
     * Whether the delivery contains a synthetic event.
     *
     * @return bool
     */
    public function getSynthetic(): bool
    {
        return $this->_get('synthetic') ?? false;
    }

    /**
     * Current delivery status.
     *
     * @return string
     */
    public function getStatus(): string
    {
        return $this->_get('status') ?? '';
    }

    /**
     * Attempt count.
     *
     * @return int
     */
    public function getAttempts(): int
    {
        return $this->_get('attempts') ?? 0;
    }

    /**
     * Receiver HTTP status, or zero if unavailable.
     *
     * @return int
     */
    public function getHttpStatus(): int
    {
        return $this->_get('http_status') ?? 0;
    }

    /**
     * Fixed delivery error code.
     *
     * @return string
     */
    public function getErrorCode(): string
    {
        return $this->_get('error_code') ?? '';
    }

    /**
     * UTC creation time.
     *
     * @return string
     */
    public function getCreatedAt(): string
    {
        return $this->_get('created_at') ?? '';
    }

    /**
     * UTC time at which the next attempt becomes eligible.
     *
     * @return string
     */
    public function getAvailableAt(): string
    {
        return $this->_get('available_at') ?? '';
    }

    /**
     * UTC time of the last update.
     *
     * @return string
     */
    public function getUpdatedAt(): string
    {
        return $this->_get('updated_at') ?? '';
    }
}
