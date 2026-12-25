<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Api;

/** Queue a data snapshot for a custom topic registered by a Magento integration. */
interface EventPublisherInterface
{
    /**
     * Queue a validated snapshot for a registered custom topic.
     *
     * @param string $topic Registered event name.
     * @param int $storeId Store view identifier, or zero for a store-independent event.
     * @param array<string,mixed> $data Fields must match the topic's declared payload shape.
     * @return void
     * @throws \InvalidArgumentException If the topic, scope or data is invalid.
     */
    public function publish(string $topic, int $storeId, array $data): void;
}
