<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;

class Management
{
    private const STATUSES = ['pending', 'retry', 'sending', 'delivered', 'failed', 'canceled'];
    private const PAGE_SIZE = 20;

    /**
     * Initialize the Management services.
     *
     * @param Storage $storage Injected Storage service.
     * @param EndpointEditor $editor Injected EndpointEditor service.
     * @param Publisher $publisher Injected Publisher service.
     * @param Event\Catalog $catalog Injected Catalog service.
     * @param Audit $audit Injected Audit service.
     * @param Settings $settings Injected Settings service.
     * @param Design\Designer $designer Injected Designer service.
     * @param Queue $queue Injected Queue service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly EndpointEditor $editor,
        private readonly Publisher $publisher,
        private readonly Event\Catalog $catalog,
        private readonly Audit $audit,
        private readonly Settings $settings,
        private readonly Design\Designer $designer,
        private readonly Queue $queue
    ) {
    }

    /**
     * List available webhook event topics.
     *
     * @return array
     */
    public function topics(): array
    {
        return $this->catalog->topics();
    }

    /**
     * Validate and save an endpoint.
     *
     * @param array $input Submitted field values.
     * @return int
     */
    public function save(#[\SensitiveParameter] array $input): int
    {
        return $this->editor->save($input);
    }

    /**
     * Queue a test delivery for a saved endpoint.
     *
     * @param int $endpointId Endpoint identifier.
     * @param string $topic Webhook event topic.
     * @return string
     */
    public function test(int $endpointId, string $topic = 'webhook.test'): string
    {
        return $this->storage->atomic(function () use ($endpointId, $topic) {
            $this->storage->endpoint($endpointId, true);
            $delivery = $this->publisher->test($endpointId, $topic);
            $this->audit->record('test', $endpointId, $delivery);
            return $delivery;
        });
    }

    /**
     * Load an endpoint for editing without exposing credentials.
     *
     * @param int $id Record identifier.
     * @return array
     */
    public function edit(int $id): array
    {
        $row = $this->storage->endpoint($id);
        if (!$row) {
            throw new LocalizedException(__('The endpoint no longer exists.'));
        }
        return [
            'endpoint_id' => $id, 'revision' => (int)$row['revision'], 'enabled' => (int)$row['enabled'],
            'host' => $row['host'], 'has_bearer' => (bool)$row['has_bearer'],
            'auth' => $this->editor->authSummary($row),
        ] + $this->audit->definition($row);
    }

    /**
     * Validate a credential-free portable definition.
     *
     * @param array $definition Portable endpoint definition.
     * @return array
     */
    public function portable(array $definition): array
    {
        if (($definition['format'] ?? 0) !== 1 || !is_array($definition['topics'] ?? null)
            || !is_array($definition['design'] ?? null) || !is_array($definition['settings'] ?? null)
            || !is_string($definition['name'] ?? null) || !is_int($definition['store_id'] ?? null)
            || array_diff_key($definition, array_flip(['format','name','topics','store_id','design','settings']))) {
            throw new LocalizedException(__('Choose a Webhooks format 1 profile without credentials.'));
        }
        $topics = $definition['topics'];
        $catalog = $this->topics();
        if (!array_is_list($topics) || !$topics || count($topics) > 500 || $definition['store_id'] < 0
            || trim($definition['name']) === '' || mb_strlen($definition['name']) > 120
            || preg_match('/[\x00-\x1f\x7f]/u', $definition['name']) !== 0
            || array_diff_key($definition['settings'], $this->settings->read([]))
            || array_diff_key($definition['design'], array_flip(['rules', 'mapping', 'privacy']))) {
            throw new LocalizedException(__('Check the name, topics, scope and profile settings.'));
        }
        foreach ($topics as $topic) {
            if (!is_string($topic) || !isset($catalog[$topic])) {
                throw new LocalizedException(__('The profile uses an unavailable event.'));
            }
        }
        $definition['design'] = $this->designer->normalize($definition['design'], $topics);
        $definition['settings'] = $this->settings->normalize($definition['settings'], $definition['store_id']);
        return ['endpoint_id' => 0, 'revision' => 0, 'enabled' => 0, 'host' => '', 'has_bearer' => false, 'auth' => []]
            + $definition;
    }

    /**
     * Restore a saved endpoint revision in the disabled state.
     *
     * @param int $id Record identifier.
     * @param int $sourceRevision Revision to restore.
     * @param int $revision Endpoint revision number.
     * @return int
     */
    public function restore(int $id, int $sourceRevision, int $revision): int
    {
        if ($sourceRevision < 1 || $revision < 1) {
            throw new LocalizedException(__('Select a saved revision.'));
        }
        $record = $this->audit->export($id, $sourceRevision);
        $result = $this->save(['endpoint_id' => $id, 'revision' => $revision, 'enabled' => 0] + $record);
        $this->audit->record('restore', $id, (string)$sourceRevision);
        return $result;
    }

    /**
     * Reuse the original identity and encrypted payload for an explicitly confirmed success.
     *
     * @param int $id
     * @param int $attempts
     * @param int $revision
     * @return void
     * @throws LocalizedException When a stale or expired replay is requested.
     */
    public function redeliver(int $id, int $attempts, int $revision): void
    {
        $this->storage->atomic(function () use ($id, $attempts, $revision) {
            $db = $this->storage->db();
            $table = $this->storage->deliveries;
            $endpointId = (int)$db->fetchOne($db->select()->from($table, 'endpoint_id')->where('id = ?', $id));
            $endpoint = $this->storage->endpoint($endpointId, true, ['enabled', 'revision', 'route_version', 'policy']);
            if (empty($endpoint['enabled']) || (int)$endpoint['revision'] !== $revision
                || !$this->settings->read($endpoint)['replay_hours']) {
                throw new LocalizedException(__('Reload the delivery and check the endpoint settings.'));
            }
            $now = gmdate('Y-m-d H:i:s');
            $changed = $db->update($table, [
                'status' => 'pending', 'cycle_attempts' => 0, 'available_at' => $now, 'updated_at' => $now,
            ], [
                'id = ?' => $id, 'endpoint_id = ?' => $endpointId, 'route_version = ?' => $endpoint['route_version'],
                'status = ?' => 'delivered', 'attempts = ?' => $attempts, 'attempts > 0',
                'replay_until > ?' => $now, 'first_delivered_at IS NOT NULL', 'payload IS NOT NULL',
            ]);
            if (!$changed) {
                throw new LocalizedException(__('This delivery changed or the replay window expired.'));
            }
            $this->audit->record('redeliver', $endpointId, 'delivery/' . $id . '/' . $attempts);
        });
    }

    /**
     * Queue failed deliveries for another attempt.
     *
     * @param int $id Record identifier.
     */
    public function retry(int $id): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $updated = $this->storage->db()->update($this->storage->deliveries, [
            'status' => 'pending',
            'cycle_attempts' => 0,
            'available_at' => $now,
            'updated_at' => $now,
            'http_status' => 0,
            'error_code' => '',
        ], ['id = ?' => $id, 'status = ?' => 'failed']);
        if (!$updated) {
            throw new LocalizedException(__('Only failed deliveries can be queued again.'));
        }
        $this->audit->record('retry', (int)$this->delivery($id)['endpoint_id'], (string)$id);
    }

    /**
     * Cancel a pending, retrying or failed delivery.
     *
     * @param int $id Record identifier.
     */
    public function cancel(int $id): void
    {
        $updated = $this->storage->db()->update(
            $this->storage->deliveries,
            ['status' => new Expression("IF(first_delivered_at IS NULL, 'canceled', 'delivered')")]
                + $this->queue->cancellation('manual_cancel'),
            [
                'id = ?' => $id,
                'status IN (?)' => ['pending', 'retry', 'failed'],
            ]
        );
        if (!$updated) {
            throw new LocalizedException(__('Only pending, retrying or failed deliveries can be canceled.'));
        }
        $this->audit->record('cancel', (int)$this->delivery($id)['endpoint_id'], (string)$id);
    }

    /**
     * List endpoints with their delivery counts.
     *
     * @return array
     */
    public function endpoints(): array
    {
        $db = $this->storage->db();
        $items = $db->fetchAssoc(
            $db->select()->from($this->storage->endpoints, [
                'endpoint_id', 'name', 'host', 'store_id', 'topics', 'enabled', 'has_bearer', 'revision',
                'blocked_until', 'retry_after_until', 'failures', 'last_success',
            ])->order('endpoint_id DESC')
        );
        foreach ($items as $id => $item) {
            $items[$id] = [
                'endpoint_id' => (int)$id,
                'topics' => explode(',', $item['topics']),
                'enabled' => (int)$item['enabled'],
                'has_bearer' => (bool)$item['has_bearer'],
                'revision' => (int)$item['revision'],
                'store_id' => (int)$item['store_id'],
                'pending' => 0,
                'failed' => 0,
            ] + $item;
        }
        $counts = $db->fetchAll(
            $db->select()->from($this->storage->deliveries, ['endpoint_id', 'status', 'total' => 'COUNT(*)'])
                ->where('status IN (?)', ['pending', 'retry', 'sending', 'failed'])->group(['endpoint_id', 'status'])
        );
        foreach ($counts as $row) {
            if (isset($items[$row['endpoint_id']])) {
                $items[$row['endpoint_id']][$row['status'] === 'failed' ? 'failed' : 'pending'] += (int)$row['total'];
            }
        }
        return array_values($items);
    }

    /**
     * Count deliveries by status.
     *
     * @return array
     */
    public function counts(): array
    {
        $db = $this->storage->db();
        $counts = $db->fetchPairs(
            $db->select()->from($this->storage->deliveries, ['status', 'COUNT(*)'])->group('status')
        );
        return array_map('intval', $counts) + array_fill_keys(self::STATUSES, 0);
    }

    /**
     * Retrieve a page of filtered delivery history.
     *
     * @param int $endpointId Endpoint identifier.
     * @param string $status Delivery HTTP status or status filter.
     * @param int $page One-based history page.
     * @return array
     */
    public function history(int $endpointId, string $status, int $page): array
    {
        $db = $this->storage->db();
        $query = $this->rows();
        if ($endpointId > 0) {
            $query->where('d.endpoint_id = ?', $endpointId);
        }
        if ($status !== '') {
            $query->where('d.status = ?', $status);
        }
        $count = (clone $query)->reset(Select::COLUMNS)->columns('COUNT(*)');
        return [
            'total' => (int)$db->fetchOne($count),
            'items' => $db->fetchAll($query->order('d.id DESC')->limitPage(max(1, $page), self::PAGE_SIZE)),
        ];
    }

    /**
     * Find a delivery and its endpoint name.
     *
     * @param int $id Record identifier.
     * @return ?array
     */
    public function delivery(int $id): ?array
    {
        return $this->storage->db()->fetchRow($this->rows()->where('d.id = ?', $id)) ?: null;
    }

    /**
     * List attempts for a delivery.
     *
     * @param int $id Record identifier.
     * @return array
     */
    public function attempts(int $id): array
    {
        $db = $this->storage->db();
        return $db->fetchAll(
            $db->select()->from($this->storage->attempts, [
                'attempt_no', 'created_at', 'http_status', 'error_code', 'duration_ms', 'redelivery',
            ])->where('delivery_row_id = ?', $id)->order('attempt_no DESC')
        );
    }

    /**
     * Build the shared delivery history query.
     *
     * @return Select
     */
    private function rows(): Select
    {
        return $this->storage->db()->select()->from(['d' => $this->storage->deliveries], [
            'id', 'delivery_id', 'event_id', 'source_id', 'synthetic', 'endpoint_id', 'topic', 'store_id',
            'status', 'attempts', 'http_status', 'first_delivered_at', 'replay_until',
            'error_code', 'created_at', 'available_at', 'updated_at',
        ])->join(['e' => $this->storage->endpoints], 'e.endpoint_id = d.endpoint_id', [
            'name', 'enabled', 'revision',
        ]);
    }
}
