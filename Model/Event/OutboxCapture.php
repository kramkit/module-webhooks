<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Event;

use KramKit\Webhooks\Model\Publisher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class OutboxCapture
{
    /**
     * Initialize the publisher and the database resource used by the outbox.
     *
     * @param Publisher $publisher
     * @param ResourceConnection $resources
     */
    public function __construct(
        private readonly Publisher $publisher,
        private readonly ResourceConnection $resources
    ) {
    }

    /**
     * Check whether any topic has matching subscribers in the given store scope.
     *
     * @param string[] $topics
     * @param int|null $storeId Store view identifier, or null to consider every scope.
     * @return bool
     */
    public function hasSubscribers(array $topics, ?int $storeId): bool
    {
        return $this->publisher->hasSubscribers($topics, $storeId);
    }

    /**
     * Queue one event snapshot for matching webhook endpoints.
     *
     * @param string $topic
     * @param int $storeId
     * @param array<string,mixed> $data
     * @return void
     */
    public function publish(string $topic, int $storeId, array $data): void
    {
        $this->publisher->publish($topic, $storeId, $data);
    }

    /**
     * Route the group of simultaneous changes from one entity save.
     *
     * @param int $storeId
     * @param array<string,array> $snapshots
     * @return void
     */
    public function related(int $storeId, array $snapshots): void
    {
        $this->publisher->publishRelated($storeId, $snapshots);
    }

    /**
     * Queue snapshots for one topic and store when the batch is nonempty.
     *
     * @param string $topic
     * @param int $storeId
     * @param list<array<string,mixed>> $snapshots
     * @return void
     */
    public function batch(string $topic, int $storeId, array $snapshots): void
    {
        if ($snapshots) {
            $this->publisher->publishBatch($topic, $storeId, $snapshots);
        }
    }

    /**
     * Require the Magento write and the outbox to use the same database adapter.
     *
     * @param AdapterInterface $connection
     * @return void
     * @throws \RuntimeException
     */
    public function assertSharedConnection(AdapterInterface $connection): void
    {
        if ($connection !== $this->resources->getConnection()) {
            throw new \RuntimeException(
                'Webhook capture requires Magento and the outbox to share a database connection.'
            );
        }
    }

    /**
     * Run the operation in the shared transaction, creating one when needed.
     *
     * @param callable $operation
     * @param AdapterInterface|null $connection Optional Magento write adapter to verify against the outbox.
     * @return mixed
     */
    public function transaction(callable $operation, ?AdapterInterface $connection = null): mixed
    {
        $connection ??= $this->resources->getConnection();
        $this->assertSharedConnection($connection);
        if ($connection->getTransactionLevel() > 0) {
            return $operation();
        }
        $connection->beginTransaction();
        try {
            $result = $operation();
            $connection->commit();
            return $result;
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }
    }
}
