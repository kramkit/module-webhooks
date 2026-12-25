<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Native;

use KramKit\Webhooks\Model\Publisher;
use KramKit\Webhooks\Model\Storage;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Capture
{
    /**
     * Project reviewed scalar fields into the existing outbox.
     *
     * @param Projection $projection
     * @param Publisher $publisher
     * @param Storage $storage
     * @param StoreManagerInterface $stores
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Projection $projection,
        private readonly Publisher $publisher,
        private readonly Storage $storage,
        private readonly StoreManagerInterface $stores,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Isolate invalid dispatch data and avoid keeping it in operational diagnostics.
     *
     * @param array $bindings
     * @param array $data
     * @return void
     */
    public function dispatch(array $bindings, #[\SensitiveParameter] array $data): void
    {
        foreach ($bindings as $binding) {
            try {
                $result = $this->projection->project($binding['compiled'], $data, $binding['event_name']);
                if ($result && $result['store_id'] && !isset($this->stores->getStores()[$result['store_id']])) {
                    $result = null;
                }
                $save = fn () => $this->record($binding, $result);
                if ($this->storage->db()->getTransactionLevel()) {
                    $save();
                } else {
                    $this->storage->atomic($save);
                }
            } catch (\Throwable) {
                $this->logger->warning('Webhook event capture failed.', ['binding_id' => $binding['id']]);
            }
        }
    }

    /**
     * Fence stale in-memory definitions against the current revision before queueing.
     *
     * @param array $binding
     * @param array|null $result
     * @return void
     */
    private function record(array $binding, #[\SensitiveParameter] ?array $result): void
    {
        $db = $this->storage->db();
        $counter = $result ? 'matched' : 'skipped';
        $active = $binding['mode'] === 'active';
        $where = ['binding_id = ?' => $binding['id'], 'revision = ?' => $binding['revision'],
            'mode = ?' => $binding['mode']];
        $current = $db->update($this->storage->bindings, [
            'last_seen' => gmdate('Y-m-d H:i:s'),
            'last_result' => $result ? ($active ? 'queued' : 'observed') : 'invalid_data',
            $counter => new Expression($counter . ' + 1'),
        ], $where);
        if ($current && $active && $result) {
            $count = $this->publisher->write($binding['topic'], $result['store_id'], [$result['data']]);
            if (!$count) {
                $db->update($this->storage->bindings, ['last_result' => 'no_match'], $where);
            }
        }
    }
}
