<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Storage
{
    /**
     * Endpoint table name.
     *
     * @var string
     */
    public readonly string $endpoints;

    /**
     * Delivery table name.
     *
     * @var string
     */
    public readonly string $deliveries;

    /**
     * Delivery attempt table name.
     *
     * @var string
     */
    public readonly string $attempts;

    /**
     * Audit log table name.
     *
     * @var string
     */
    public readonly string $audit;

    /**
     * Endpoint revision table name.
     *
     * @var string
     */
    public readonly string $revisions;

    /**
     * Task heartbeat table name.
     *
     * @var string
     */
    public readonly string $heartbeat;

    /** @var string Native event bindings and aggregate diagnostics. */
    public readonly string $bindings;

    /** @var string Synchronous validation configuration. */
    public readonly string $validators;

    /** @var string Credential-free validation history. */
    public readonly string $decisions;

    /**
     * Initialize the Storage services.
     *
     * @param ResourceConnection $resource Injected ResourceConnection service.
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
        $this->bindings = $resource->getTableName('kramkit_webhook_binding');
        $this->validators = $resource->getTableName('kramkit_webhook_validator');
        $this->decisions = $resource->getTableName('kramkit_webhook_decision');
        $this->endpoints = $resource->getTableName('kramkit_webhook_endpoint');
        $this->deliveries = $resource->getTableName('kramkit_webhook_delivery');
        $this->audit = $resource->getTableName('kramkit_webhook_audit');
        $this->revisions = $resource->getTableName('kramkit_webhook_revision');
        $this->heartbeat = $resource->getTableName('kramkit_webhook_heartbeat');
        $this->attempts = $resource->getTableName('kramkit_webhook_attempt');
    }

    /**
     * Return the webhook database connection.
     *
     * @return AdapterInterface
     */
    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Run an operation within a database transaction.
     *
     * @param callable $operation Database operation to execute.
     * @return mixed
     */
    public function atomic(callable $operation): mixed
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $result = $operation($db);
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Match destinations eligible for new attempts in queries using the endpoint alias e.
     *
     * @param string $date Current time in UTC.
     * @return string
     */
    public function dispatchCondition(string $date): string
    {
        return $this->db()->quoteInto(
            'e.enabled = 1 AND (e.blocked_until IS NULL OR e.blocked_until <= ?)'
            . ' AND (e.retry_after_until IS NULL OR e.retry_after_until <= ?)',
            $date
        );
    }

    /**
     * Find an endpoint, optionally locking its row.
     *
     * @param int $id Record identifier.
     * @param bool $lock Whether to lock selected rows.
     * @param string[] $columns Endpoint fields needed for the operation.
     * @return ?array
     */
    public function endpoint(int $id, bool $lock = false, array $columns = ['*']): ?array
    {
        $db = $this->db();
        return $db->fetchRow(
            $db->select()->from($this->endpoints, $columns)->where('endpoint_id = ?', $id)->forUpdate($lock)
        ) ?: null;
    }
}
