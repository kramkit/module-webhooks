<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Framework\App\ResourceConnection;

class CaptureSourceDeletion
{
    private const TOPIC = 'stock.source_deleted';

    /**
     * Initialize capture and the resource used to read source inventory before deletion.
     *
     * @param OutboxCapture $capture
     * @param ResourceConnection $resources
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly ResourceConnection $resources
    ) {
    }

    /**
     * Lock and capture existing source inventory records in the deletion transaction.
     *
     * @param object $subject
     * @param callable $proceed
     * @param \Magento\InventoryApi\Api\Data\SourceItemInterface[] $sourceItems
     * @return mixed
     */
    public function aroundExecute(object $subject, callable $proceed, array $sourceItems): mixed
    {
        if (!$sourceItems || !$this->capture->hasSubscribers([self::TOPIC], 0)) {
            return $proceed($sourceItems);
        }
        return $this->capture->transaction(function () use ($proceed, $sourceItems): mixed {
            $db = $this->resources->getConnection();
            $table = $this->resources->getTableName('inventory_source_item');
            $bySource = [];
            foreach ($sourceItems as $item) {
                $bySource[(string) $item->getSourceCode()][] = (string) $item->getSku();
            }
            $snapshots = [];
            ksort($bySource, SORT_STRING);
            foreach ($bySource as $source => $skus) {
                foreach (array_chunk(array_unique($skus), 500) as $chunk) {
                    $select = $db->select()->from($table, ['sku', 'source_code'])
                        ->where('source_code = ?', (string) $source)->where('sku IN (?)', $chunk)->forUpdate();
                    array_push($snapshots, ...$db->fetchAll($select));
                }
            }
            $result = $proceed($sourceItems);
            $this->capture->batch(self::TOPIC, 0, $snapshots);
            return $result;
        });
    }
}
