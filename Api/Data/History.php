<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api\Data;

use Magento\Framework\Api\AbstractSimpleObject;
use SensitiveParameter;

/** @api */
class History extends AbstractSimpleObject
{
    /**
     * Initialize the public fields from the delivery-history record.
     *
     * @param array<string,mixed> $row
     */
    public function __construct(#[SensitiveParameter] array $row)
    {
        parent::__construct([
            'total' => (int)($row['total'] ?? 0),
            'items' => array_values($row['items'] ?? []),
        ]);
    }

    /**
     * Number of deliveries matching the filters.
     *
     * @return int
     */
    public function getTotal(): int
    {
        return $this->_get('total') ?? 0;
    }

    /**
     * Deliveries on this page.
     *
     * @return \KramKit\Webhooks\Api\Data\Delivery[]
     */
    public function getItems(): array
    {
        return $this->_get('items') ?? [];
    }
}
