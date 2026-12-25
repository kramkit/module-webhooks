<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api;

use KramKit\Webhooks\Api\Data\Delivery;
use KramKit\Webhooks\Api\Data\EndpointInputInterface;
use KramKit\Webhooks\Api\Data\History;
use SensitiveParameter;

/** @api */
interface ManagementInterface
{
    /**
     * List delivery endpoints with public hostnames and operational metadata.
     *
     * @return \KramKit\Webhooks\Api\Data\Endpoint[]
     */
    public function endpoints(): array;

    /**
     * List supported and registered topics.
     *
     * @return \KramKit\Webhooks\Api\Data\Topic[]
     */
    public function topics(): array;

    /**
     * List deliveries on a requested page, with optional endpoint and status filters.
     *
     * @param int $endpointId
     * @param string $status
     * @param int $page
     * @return \KramKit\Webhooks\Api\Data\History
     */
    public function history(int $endpointId = 0, string $status = '', int $page = 1): History;

    /**
     * Read a delivery by its history row identifier.
     *
     * @param string $id
     * @return \KramKit\Webhooks\Api\Data\Delivery
     */
    public function delivery(string $id): Delivery;

    /**
     * Read the attempts for a delivery by its history row identifier.
     *
     * @param string $id
     * @return \KramKit\Webhooks\Api\Data\Attempt[]
     */
    public function attempts(string $id): array;

    /**
     * Create an endpoint or save an edit against its current revision.
     *
     * @param \KramKit\Webhooks\Api\Data\EndpointInputInterface $endpoint
     * @return int
     */
    public function save(#[SensitiveParameter] EndpointInputInterface $endpoint): int;

    /**
     * Queue a synthetic event and return its stable delivery identifier.
     *
     * @param int $endpointId
     * @param string $topic
     * @return string
     */
    public function test(int $endpointId, string $topic = 'webhook.test'): string;

    /**
     * Queue a failed delivery again.
     *
     * @param string $id
     * @return bool
     */
    public function retry(string $id): bool;

    /**
     * Cancel a pending, retrying or failed delivery.
     *
     * @param string $id
     * @return bool
     */
    public function cancel(string $id): bool;
}
