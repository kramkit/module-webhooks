<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use KramKit\Webhooks\Model\Event\OrderSnapshot;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;

class Recovery
{
    /**
     * Initialize the Recovery services.
     *
     * @param Storage $storage Injected Storage service.
     * @param ResourceConnection $resource Injected ResourceConnection service.
     * @param OrderRepositoryInterface $orders Injected OrderRepositoryInterface service.
     * @param OrderSnapshot $snapshot Injected OrderSnapshot service.
     * @param Publisher $publisher Injected Publisher service.
     * @param Router $router Injected Router service.
     * @param Audit $audit Injected Audit service.
     * @param Monitor $monitor Injected Monitor service.
     * @param Settings $settings Injected Settings service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resource,
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderSnapshot $snapshot,
        private readonly Publisher $publisher,
        private readonly Router $router,
        private readonly Audit $audit,
        private readonly Monitor $monitor,
        private readonly Settings $settings
    ) {
    }

    /**
     * Preview or apply a bounded recovery selection.
     *
     * @param array $filter Recovery filter fields.
     * @param string $confirm Confirmation digest from the preview.
     * @return array
     */
    public function run(array $filter, string $confirm = ''): array
    {
        $criteria = $this->criteria($filter);
        return $this->storage->atomic(function () use ($criteria, $confirm) {
            $id = $criteria['endpoint_id'];
            $apply = $confirm !== '';
            $endpoint = $this->storage->endpoint($id, $apply);
            if (!$endpoint) {
                throw new LocalizedException(__('Select a saved endpoint.'));
            }
            $mode = $criteria['mode'];
            if ($mode === 'failed') {
                $rows = $this->failed($criteria, $apply);
                $more = count($rows) > 1000;
                $rows = array_slice($rows, 0, 1000);
                $cursor = $rows ? (int)end($rows)['id'] : 0;
                $snapshots = [];
            } else {
                [$rows, $snapshots, $cursor, $more] = $this->missing($endpoint, $criteria);
            }
            $digest = hash(
                'sha256',
                json_encode([$criteria, $endpoint['revision'], $rows, $snapshots], JSON_THROW_ON_ERROR)
            );
            $affected = 0;
            if ($apply) {
                if (!$rows || $mode === 'erp' || !hash_equals($digest, $confirm)) {
                    throw new LocalizedException(
                        __('The selection changed or is read-only. Preview again before queuing.')
                    );
                }
                $affected = $mode === 'failed' ? $this->retry($rows) : $this->capture($id, $snapshots);
                if ($affected !== count($rows)) {
                    throw new LocalizedException(__('The selection changed. Preview the batch again.'));
                }
                $this->audit->record('recover_' . $mode, $id, $digest, $affected);
            }
            return [
                'rows' => $rows, 'more' => $more, 'cursor' => $cursor, 'queued' => $affected,
                'confirm' => $rows && $mode !== 'erp' && !$apply ? $digest : '',
            ];
        });
    }

    /**
     * Validate and normalize recovery filters.
     *
     * @param array $filter Recovery filter fields.
     * @return array
     */
    private function criteria(array $filter): array
    {
        $defaults = [
            'mode' => 'failed', 'endpoint_id' => 0, 'store_id' => '', 'topic' => '', 'after' => 0,
            'from' => gmdate('Y-m-d', time() - 6 * 86400), 'to' => gmdate('Y-m-d'), 'ids' => '', 'received' => '',
        ];
        $data = array_intersect_key($filter, $defaults) + $defaults;
        foreach ($data as $value) {
            if (!is_string($value) && !is_int($value)) {
                throw new LocalizedException(__('Check the recovery filters.'));
            }
        }
        foreach (['from', 'to'] as $field) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$data[$field], new \DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d') !== $data[$field]) {
                throw new LocalizedException(__('Enter valid dates in YYYY-MM-DD format.'));
            }
        }
        if ($data['from'] > $data['to'] || $data['to'] > gmdate('Y-m-d')
            || $data['from'] < gmdate('Y-m-d', time() - 29 * 86400)) {
            throw new LocalizedException(__('Select dates within the last 30 UTC calendar days.'));
        }
        foreach (['endpoint_id', 'store_id', 'after'] as $field) {
            if ($field === 'store_id' && $data[$field] === '') {
                continue;
            }
            $number = filter_var($data[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($number === false) {
                throw new LocalizedException(__('Enter numeric IDs.'));
            }
            $data[$field] = $number;
        }
        if (!in_array($data['mode'], ['failed', 'missing', 'erp'], true)
            || ($data['mode'] !== 'failed' && !in_array($data['topic'], ['', 'order.created'], true))) {
            throw new LocalizedException(__('Choose a recovery mode and a compatible topic.'));
        }
        foreach (['ids', 'received'] as $key) {
            $items = preg_split('/[,\s]+/', (string)$data[$key], -1, PREG_SPLIT_NO_EMPTY);
            if (count($items) > ($key === 'ids' ? 1000 : 10000)) {
                throw new LocalizedException(__('Supply up to 1,000 IDs and 10,000 ERP order numbers per operation.'));
            }
            foreach ($items as $item) {
                if (!preg_match($key === 'ids' ? '/^[1-9][0-9]{0,9}$/D' : '/^[\w.-]{1,64}$/D', $item)) {
                    throw new LocalizedException(__('Check the IDs and ERP order numbers.'));
                }
            }
            $data[$key] = array_values(array_unique($items));
        }
        if ($data['mode'] !== 'erp' && $data['received']) {
            throw new LocalizedException(__('ERP receipts apply only to the read-only ERP comparison.'));
        }
        return $data;
    }

    /**
     * Select failed deliveries matching the filters.
     *
     * @param array $criteria Normalized recovery filters.
     * @param bool $lock Whether to lock selected rows.
     * @return array
     */
    private function failed(array $criteria, bool $lock): array
    {
        $db = $this->storage->db();
        $query = $db->select()->from($this->storage->deliveries, [
            'id', 'delivery_id', 'store_id', 'topic', 'status', 'attempts', 'updated_at', 'created_at',
        ])->where('endpoint_id = ?', $criteria['endpoint_id'])->where('status = ?', 'failed')
            ->where('created_at >= ?', $criteria['from'] . ' 00:00:00')
            ->where('created_at <= ?', $criteria['to'] . ' 23:59:59')
            ->where('id > ?', $criteria['after'])->order('id')->limit(1001);
        foreach (['topic', 'store_id'] as $field) {
            if ($criteria[$field] !== '') {
                $query->where($field . ' = ?', $criteria[$field]);
            }
        }
        if ($criteria['ids']) {
            $query->where('id IN (?)', $criteria['ids']);
        }
        return $db->fetchAll($query->forUpdate($lock));
    }

    /**
     * Requeue selected failed deliveries.
     *
     * @param array $rows Selected database rows.
     * @return int
     */
    private function retry(array $rows): int
    {
        $now = gmdate('Y-m-d H:i:s');
        return (int)$this->storage->db()->update($this->storage->deliveries, [
            'status' => 'pending', 'cycle_attempts' => 0, 'available_at' => $now,
            'updated_at' => $now, 'http_status' => 0, 'error_code' => '',
        ], ['id IN (?)' => array_column($rows, 'id'), 'status = ?' => 'failed']);
    }

    /**
     * Select orders with no recorded delivery or compare orders against supplied ERP receipts.
     *
     * @param array $endpoint Stored endpoint row.
     * @param array $criteria Normalized recovery filters.
     * @return array
     */
    private function missing(array $endpoint, array $criteria): array
    {
        if (!$endpoint['enabled'] || !in_array('order.created', explode(',', $endpoint['topics']), true)) {
            throw new LocalizedException(__('Choose an active endpoint subscribed to order.created.'));
        }
        $db = $this->storage->db();
        $query = $db->select()->from(['o' => $this->resource->getTableName('sales_order')], [
            'id' => 'entity_id', 'increment_id', 'store_id', 'created_at',
        ])->joinLeft(
            ['d' => $this->storage->deliveries],
            "d.creation_key = CONCAT('order.created:', o.entity_id)"
                . " AND d.endpoint_id = " . (int)$endpoint['endpoint_id'],
            ['status', 'delivery_id']
        )
            ->where('o.entity_id > ?', $criteria['after'])
            ->where('o.created_at >= ?', $criteria['from'] . ' 00:00:00')
            ->where('o.created_at <= ?', $criteria['to'] . ' 23:59:59')
            ->where('o.store_id IS NOT NULL')->order('o.entity_id ASC')->limit(101);
        if ($criteria['mode'] === 'missing') {
            $query->where('d.id IS NULL');
        } elseif ($criteria['received']) {
            $query->where('o.increment_id NOT IN (?)', $criteria['received']);
        }
        if ($criteria['ids']) {
            $query->where('o.entity_id IN (?)', $criteria['ids']);
        }
        if ($criteria['store_id'] !== '') {
            $query->where('o.store_id = ?', $criteria['store_id']);
        }
        if ($endpoint['store_id']) {
            $query->where('o.store_id = ?', $endpoint['store_id']);
        }
        $candidates = $db->fetchAll($query);
        $rows = $snapshots = [];
        $cursor = 0;
        foreach (array_slice($candidates, 0, 100) as $row) {
            $cursor = (int)$row['id'];
            $store = (int)$row['store_id'];
            $data = $this->snapshot->data($this->orders->get($cursor));
            $event = $this->router->envelope('order.created', $store, $data, '');
            if ($this->router->decision($endpoint, $event)['matched']) {
                $row['status'] ??= 'missing';
                $rows[] = $row;
                $snapshots[$store][] = $data;
            }
        }
        return [$rows, $snapshots, $cursor, count($candidates) > 100];
    }

    /**
     * Publish recovered order snapshots to the endpoint.
     *
     * @param int $id Record identifier.
     * @param array $snapshots Order or event snapshots.
     * @return int
     */
    private function capture(int $id, array $snapshots): int
    {
        $count = 0;
        foreach ($snapshots as $store => $batch) {
            $count += $this->publisher->write('order.created', (int)$store, $batch, $id);
        }
        return $count;
    }

    /**
     * Revisit the rolling order window to capture missed events.
     */
    public function scheduled(): void
    {
        $db = $this->storage->db();
        $errors = 0;
        foreach ($db->fetchAll($db->select()->from($this->storage->endpoints, ['endpoint_id', 'policy'])
            ->where('enabled = 1')) as $row) {
            if (!$this->settings->read($row)['auto_reconcile']) {
                continue;
            }
            $id = (int)$row['endpoint_id'];
            try {
                $this->storage->atomic(function () use ($db, $id) {
                    $endpoint = $this->storage->endpoint($id, true);
                    if (empty($endpoint['enabled']) || !$this->settings->read($endpoint)['auto_reconcile']
                        || !in_array('order.created', explode(',', $endpoint['topics']), true)) {
                        return;
                    }
                    $criteria = $this->criteria(['mode' => 'missing', 'after' => $endpoint['scan_cursor']]);
                    [, $snapshots, $cursor, $more] = $this->missing($endpoint, $criteria);
                    $count = $this->capture($id, $snapshots);
                    $db->update($this->storage->endpoints, [
                        'scan_cursor' => $more ? $cursor : $endpoint['start_order_id'],
                    ], ['endpoint_id = ?' => $id]);
                    if ($count) {
                        $this->audit->record('auto_reconcile', $id, (string)$cursor, $count);
                    }
                });
            } catch (\Throwable) {
                ++$errors;
                $this->audit->record('reconcile_failed', $id);
            }
        }
        $this->monitor->beat('reconcile', $errors ? 'scan_failed' : '');
    }
}
