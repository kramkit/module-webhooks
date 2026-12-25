<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api\Data;

use Magento\Framework\Api\AbstractSimpleObject;
use SensitiveParameter;

/** @api */
class Endpoint extends AbstractSimpleObject
{
    /**
     * Initialize the public fields from the endpoint record.
     *
     * @param array<string,mixed> $row
     */
    public function __construct(#[SensitiveParameter] array $row)
    {
        parent::__construct([
            'endpoint_id' => (int)($row['endpoint_id'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'host' => (string)($row['host'] ?? ''),
            'store_id' => (int)($row['store_id'] ?? 0),
            'topics' => array_values($row['topics'] ?? []),
            'enabled' => (bool)($row['enabled'] ?? false),
            'revision' => (int)($row['revision'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'failed' => (int)($row['failed'] ?? 0),
        ]);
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
     * Endpoint name.
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->_get('name') ?? '';
    }

    /**
     * Receiver hostname.
     *
     * @return string
     */
    public function getHost(): string
    {
        return $this->_get('host') ?? '';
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
     * Subscribed event names.
     *
     * @return string[]
     */
    public function getTopics(): array
    {
        return $this->_get('topics') ?? [];
    }

    /**
     * Whether the endpoint is enabled.
     *
     * @return bool
     */
    public function getEnabled(): bool
    {
        return $this->_get('enabled') ?? false;
    }

    /**
     * Current endpoint revision.
     *
     * @return int
     */
    public function getRevision(): int
    {
        return $this->_get('revision') ?? 0;
    }

    /**
     * Outstanding delivery count.
     *
     * @return int
     */
    public function getPending(): int
    {
        return $this->_get('pending') ?? 0;
    }

    /**
     * Failed delivery count.
     *
     * @return int
     */
    public function getFailed(): int
    {
        return $this->_get('failed') ?? 0;
    }
}
