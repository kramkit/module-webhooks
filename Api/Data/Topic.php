<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api\Data;

use Magento\Framework\Api\AbstractSimpleObject;
use SensitiveParameter;

/** @api */
class Topic extends AbstractSimpleObject
{
    /**
     * Initialize the public fields from the topic record.
     *
     * @param array<string,mixed> $row
     */
    public function __construct(#[SensitiveParameter] array $row)
    {
        parent::__construct([
            'code' => (string)($row['code'] ?? ''),
            'label' => (string)($row['label'] ?? ''),
        ]);
    }

    /**
     * Event identifier.
     *
     * @return string
     */
    public function getCode(): string
    {
        return $this->_get('code') ?? '';
    }

    /**
     * Display name.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return $this->_get('label') ?? '';
    }
}
