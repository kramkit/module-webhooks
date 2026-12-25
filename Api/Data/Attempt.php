<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api\Data;

use Magento\Framework\Api\AbstractSimpleObject;
use SensitiveParameter;

/** @api */
class Attempt extends AbstractSimpleObject
{
    /**
     * Initialize the public fields from the delivery-attempt record.
     *
     * @param array<string,mixed> $row
     */
    public function __construct(#[SensitiveParameter] array $row)
    {
        parent::__construct([
            'attempt_no' => (int)($row['attempt_no'] ?? 0),
            'http_status' => (int)($row['http_status'] ?? 0),
            'error_code' => (string)($row['error_code'] ?? ''),
            'duration_ms' => (int)($row['duration_ms'] ?? 0),
            'created_at' => (string)($row['created_at'] ?? ''),
        ]);
    }

    /**
     * Delivery attempt number.
     *
     * @return int
     */
    public function getAttemptNo(): int
    {
        return $this->_get('attempt_no') ?? 0;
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
     * Attempt duration in milliseconds.
     *
     * @return int
     */
    public function getDurationMs(): int
    {
        return $this->_get('duration_ms') ?? 0;
    }

    /**
     * UTC attempt time.
     *
     * @return string
     */
    public function getCreatedAt(): string
    {
        return $this->_get('created_at') ?? '';
    }
}
