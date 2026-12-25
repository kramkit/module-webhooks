<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api\Data;

/** @api */
interface EndpointInputInterface
{
    /**
     * Endpoint name.
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Set the endpoint display name.
     *
     * @param string $value
     * @return void
     */
    public function setName(string $value): void;

    /**
     * Subscribed event names.
     *
     * @return string[]
     */
    public function getTopics(): array;

    /**
     * Set the subscribed event names.
     *
     * @param string[] $value
     * @return void
     */
    public function setTopics(array $value): void;

    /**
     * Endpoint identifier, or zero to create an endpoint.
     *
     * @return int
     */
    public function getEndpointId(): int;

    /**
     * Set the endpoint identifier, using zero for a new endpoint.
     *
     * @param int $value
     * @return void
     */
    public function setEndpointId(int $value): void;

    /**
     * Current endpoint revision, or zero for a new endpoint.
     *
     * @return int
     */
    public function getRevision(): int;

    /**
     * Set the revision to check when saving an edit.
     *
     * @param int $value
     * @return void
     */
    public function setRevision(int $value): void;

    /**
     * Store view identifier, or zero for all configured views.
     *
     * @return int
     */
    public function getStoreId(): int;

    /**
     * Set the store view identifier, using zero for all configured views.
     *
     * @param int $value
     * @return void
     */
    public function setStoreId(int $value): void;

    /**
     * Whether to enable the endpoint.
     *
     * @return bool
     */
    public function getEnabled(): bool;

    /**
     * Set whether the endpoint can receive events.
     *
     * @param bool $value
     * @return void
     */
    public function setEnabled(bool $value): void;

    /**
     * Write-only JSON containing connection and optional design or delivery settings.
     *
     * @return string
     */
    public function getConfigurationJson(): string;

    /**
     * Set the write-only connection, design and delivery configuration.
     *
     * @param string $value
     * @return void
     */
    public function setConfigurationJson(#[\SensitiveParameter] string $value): void;
}
