<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Cart;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;

class Tracking
{
    public const TABLE = 'kramkit_webhook_cart';
    private const PRUNE_LIMIT = 250;

    /**
     * Initialize the quote, order and tracking table resource.
     *
     * @param ResourceConnection $resources
     */
    public function __construct(private readonly ResourceConnection $resources)
    {
    }

    /**
     * Record quote activity. A store change or expired record starts a new lifecycle.
     *
     * @param int $quoteId
     * @param int $storeId
     * @param int $now UTC Unix timestamp.
     * @return void
     */
    public function touch(int $quoteId, int $storeId, int $now): void
    {
        $db = $this->connection();
        $same = 'store_id = VALUES(store_id) AND expires_at > VALUES(activity_at)';
        $db->insertOnDuplicate($this->table(), [
            'quote_id' => $quoteId,
            'store_id' => $storeId,
            'activity_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + Policy::RETENTION_SECONDS),
        ], [
            // Keep the expiry fixed when the same cart has already been abandoned.
            'cart_reference' => new Expression("IF($same, cart_reference, NULL)"),
            'abandoned_at' => new Expression("IF($same, abandoned_at, NULL)"),
            'expires_at' => new Expression('IF(abandoned_at IS NULL, VALUES(expires_at), expires_at)'),
            'activity_at',
            'store_id',
        ]);
    }

    /**
     * Remove tracking by the quote primary key.
     *
     * @param int $quoteId
     * @return void
     */
    public function remove(int $quoteId): void
    {
        $this->connection()->delete($this->table(), ['quote_id = ?' => $quoteId]);
    }

    /**
     * Select at most one bounded page of due candidates from the store's pending index.
     *
     * @param int $storeId
     * @param string $cutoff
     * @param int $limit
     * @return int[]
     */
    public function due(int $storeId, string $cutoff, int $limit): array
    {
        $db = $this->connection();
        $select = $db->select()->from($this->table(), 'quote_id')
            ->where('store_id = ?', $storeId)->where('abandoned_at IS NULL')->where('activity_at <= ?', $cutoff)
            ->order(['activity_at ASC', 'quote_id ASC'])->limit($limit);
        return array_map('intval', $db->fetchCol($select));
    }

    /**
     * Lock and read one tracking row inside the caller's transaction.
     *
     * @param int $quoteId
     * @return array<string, mixed>|false
     */
    public function locked(int $quoteId): array|false
    {
        $db = $this->connection();
        return $db->fetchRow($db->select()->from($this->table())->where('quote_id = ?', $quoteId)->forUpdate());
    }

    /**
     * Lock the quote before locking its tracker, in the same order as quote saves.
     *
     * @param int $quoteId
     * @return array<string, mixed>|false
     */
    public function lockQuote(int $quoteId): array|false
    {
        $db = $this->connection();
        $select = $db->select()->from($this->resources->getTableName('quote'), [
            'entity_id', 'store_id', 'is_active', 'updated_at', 'items_count', 'quote_currency_code', 'grand_total',
        ])->where('entity_id = ?', $quoteId)->forUpdate();
        return $db->fetchRow($select);
    }

    /**
     * Check indexed order history in case checkout committed before quote deactivation.
     *
     * @param int $quoteId
     * @return bool
     */
    public function hasOrder(int $quoteId): bool
    {
        $db = $this->connection();
        return (bool) $db->fetchOne($db->select()->from($this->resources->getTableName('sales_order'), 'entity_id')
            ->where('quote_id = ?', $quoteId)->limit(1));
    }

    /**
     * Mark a locked cart as abandoned and retain its reference for recovery.
     *
     * @param int $quoteId
     * @param string $reference
     * @param int $now UTC Unix timestamp.
     * @return void
     */
    public function markAbandoned(int $quoteId, string $reference, int $now): void
    {
        $this->connection()->update($this->table(), [
            'cart_reference' => $reference,
            'abandoned_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + Policy::RETENTION_SECONDS),
        ], ['quote_id = ?' => $quoteId]);
    }

    /**
     * Delete a bounded page of expired entries. Recheck expiry against concurrent cart activity.
     *
     * @param string $now
     * @return void
     */
    public function prune(string $now): void
    {
        $db = $this->connection();
        $table = $this->table();
        $select = $db->select()->from($table, 'quote_id')->where('expires_at <= ?', $now)
            ->order(['expires_at ASC', 'quote_id ASC'])->limit(self::PRUNE_LIMIT);
        $quoteIds = $db->fetchCol($select);
        if ($quoteIds) {
            $db->delete($table, ['quote_id IN (?)' => $quoteIds, 'expires_at <= ?' => $now]);
        }
    }

    /**
     * Return the default database adapter shared with the outbox.
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resources->getConnection();
    }

    /**
     * Return the prefixed tracking table name.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resources->getTableName(self::TABLE);
    }
}
