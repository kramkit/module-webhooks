<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Event;

use KramKit\Webhooks\Api\EventPublisherInterface;
use KramKit\Webhooks\Model\Publisher;

class CustomPublisher implements EventPublisherInterface
{
    /**
     * Initialize the custom topic catalog and the outbox publisher.
     *
     * @param Catalog $catalog
     * @param Publisher $publisher
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Publisher $publisher
    ) {
    }

    /**
     * @inheritdoc
     */
    public function publish(string $topic, int $storeId, array $data): void
    {
        if ($storeId < 0) {
            throw new \InvalidArgumentException('Invalid webhook store.');
        }
        $this->catalog->validateCustomData($topic, $data);
        $this->publisher->publish($topic, $storeId, $data);
    }
}
