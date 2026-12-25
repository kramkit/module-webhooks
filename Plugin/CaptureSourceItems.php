<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;

class CaptureSourceItems
{
    private const TOPICS = ['stock.updated', 'stock.source_updated'];

    /**
     * Initialize the outbox capture for source inventory updates.
     *
     * @param OutboxCapture $capture
     */
    public function __construct(private readonly OutboxCapture $capture)
    {
    }

    /**
     * Save source inventory and capture the final supplied values for each source and SKU.
     *
     * @param object $subject
     * @param callable $proceed
     * @param \Magento\InventoryApi\Api\Data\SourceItemInterface[] $sourceItems
     * @return mixed
     */
    public function aroundExecute(object $subject, callable $proceed, array $sourceItems): mixed
    {
        if (!$sourceItems || !$this->capture->hasSubscribers(self::TOPICS, 0)) {
            return $proceed($sourceItems);
        }
        return $this->capture->transaction(function () use ($proceed, $sourceItems): mixed {
            $result = $proceed($sourceItems);
            $updates = [];
            foreach ($sourceItems as $item) {
                $sku = $item->getSku();
                $source = $item->getSourceCode();
                if (is_string($sku) && $sku !== '' && is_string($source) && $source !== '') {
                    $updates[$source . "\0" . $sku] = [
                        'sku' => $sku, 'source_code' => $source,
                        'qty' => $item->getQuantity(), 'status' => $item->getStatus(),
                    ];
                }
            }
            foreach (self::TOPICS as $topic) {
                $this->capture->batch($topic, 0, array_values($updates));
            }
            return $result;
        });
    }
}
