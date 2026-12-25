<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Api;

use KramKit\Webhooks\Api\Data\EndpointInputInterface;
use Magento\Framework\Api\AbstractSimpleObject;

class EndpointInput extends AbstractSimpleObject implements EndpointInputInterface
{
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
     * Set the endpoint display name.
     *
     * @param string $value
     * @return void
     */
    public function setName(string $value): void
    {
        $this->setData('name', $value);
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
     * Set the subscribed event names.
     *
     * @param string[] $value
     * @return void
     */
    public function setTopics(array $value): void
    {
        $this->setData('topics', $value);
    }

    /**
     * Endpoint identifier, or zero to create an endpoint.
     *
     * @return int
     */
    public function getEndpointId(): int
    {
        return $this->_get('endpoint_id') ?? 0;
    }

    /**
     * Set the endpoint identifier, using zero for a new endpoint.
     *
     * @param int $value
     * @return void
     */
    public function setEndpointId(int $value): void
    {
        $this->setData('endpoint_id', $value);
    }

    /**
     * Current endpoint revision, or zero for a new endpoint.
     *
     * @return int
     */
    public function getRevision(): int
    {
        return $this->_get('revision') ?? 0;
    }

    /**
     * Set the revision to check when saving an edit.
     *
     * @param int $value
     * @return void
     */
    public function setRevision(int $value): void
    {
        $this->setData('revision', $value);
    }

    /**
     * Store view identifier, or zero for all configured views.
     *
     * @return int
     */
    public function getStoreId(): int
    {
        return $this->_get('store_id') ?? 0;
    }

    /**
     * Set the store view identifier, using zero for all configured views.
     *
     * @param int $value
     * @return void
     */
    public function setStoreId(int $value): void
    {
        $this->setData('store_id', $value);
    }

    /**
     * Whether to enable the endpoint.
     *
     * @return bool
     */
    public function getEnabled(): bool
    {
        return $this->_get('enabled') ?? false;
    }

    /**
     * Set whether the endpoint can receive events.
     *
     * @param bool $value
     * @return void
     */
    public function setEnabled(bool $value): void
    {
        $this->setData('enabled', $value);
    }

    /**
     * Write-only JSON containing connection and optional design or delivery settings.
     *
     * @return string
     */
    public function getConfigurationJson(): string
    {
        return $this->_get('configuration_json') ?? '';
    }

    /**
     * Set the write-only connection, design and delivery configuration.
     *
     * @param string $value
     * @return void
     */
    public function setConfigurationJson(#[\SensitiveParameter] string $value): void
    {
        $this->setData('configuration_json', $value);
    }
}
