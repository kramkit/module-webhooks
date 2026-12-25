<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use KramKit\Webhooks\Model\Design\Designer;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\StoreManagerInterface;

class Router
{
    /**
     * Initialize the Router services.
     *
     * @param Storage $storage Injected Storage service.
     * @param StoreManagerInterface $stores Injected StoreManagerInterface service.
     * @param Designer $designer Injected Designer service.
     * @param EncryptorInterface $crypt Injected EncryptorInterface service.
     * @param Settings $settings Injected Settings service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly StoreManagerInterface $stores,
        private readonly Designer $designer,
        private readonly EncryptorInterface $crypt,
        private readonly Settings $settings
    ) {
    }

    /**
     * Decrypt the stored endpoint design.
     *
     * @param array $row Stored endpoint row.
     * @return array
     */
    public function design(array $row): array
    {
        return empty($row['design'])
            ? []
            : json_decode($this->crypt->decrypt($row['design']), true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * Stop at the first matching subscription without fetching endpoint definitions.
     *
     * @param string[] $topics Event topics to match.
     * @param ?int $storeId Store view identifier or null for all scopes.
     * @return bool
     */
    public function hasSubscribers(array $topics, ?int $storeId): bool
    {
        $query = $this->subscriptions($topics, $storeId, ['endpoint_id'])->limit(1);
        return (bool)$this->storage->db()->fetchOne($query);
    }

    /**
     * Match complete, case-sensitive topic names even on case-insensitive store databases.
     *
     * @param string[] $topics Event topics to match.
     * @param ?int $storeId Store view identifier or null for all scopes.
     * @param string[] $columns Endpoint fields to return.
     * @return Select
     */
    private function subscriptions(array $topics, ?int $storeId, array $columns): Select
    {
        $db = $this->storage->db();
        $query = $db->select()->from($this->storage->endpoints, $columns)->where('enabled = 1');
        if ($storeId !== null) {
            $query->where('store_id IN (?)', [0, $storeId]);
        }
        $matches = [];
        foreach ($topics as $topic) {
            $matches[] = $db->quoteInto('FIND_IN_SET(CAST(? AS BINARY), topics)', $topic);
        }
        return $query->where($matches ? implode(' OR ', $matches) : '1 = 0');
    }

    /**
     * Find enabled endpoints subscribed in the store scope.
     *
     * @param array $topics Event topics to match.
     * @param int $storeId Store view identifier.
     * @param ?int $only Optional endpoint identifier to restrict processing.
     * @return array
     */
    public function targets(array $topics, int $storeId, ?int $only = null): array
    {
        $db = $this->storage->db();
        $q = $this->subscriptions($topics, $storeId, [
            'endpoint_id', 'topics', 'route_version', 'policy', 'store_id', 'design', 'enabled', 'revision',
        ]);
        if ($only !== null) {
            $q->where('endpoint_id = ?', $only);
        }
        $rows = [];
        foreach ($db->fetchAll($q) as $row) {
            $row['subscriptions'] = array_fill_keys(explode(',', $row['topics']), true);
            $row['definition'] = $this->design($row);
            $row['resolved_policy'] = $this->settings->read($row);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Evaluate routing rules and construct the delivery payload.
     *
     * @param array $row Stored endpoint row.
     * @param array $event Event envelope.
     * @param bool $test Whether this is a test delivery.
     * @param bool $preview Whether to return preview results.
     * @return array
     */
    public function decision(array $row, array $event, bool $test = false, bool $preview = false): array
    {
        $store = $event['store_id'];
        $topic = $event['event'];
        $data = $event['data'];
        $reason = $this->exclusion($row, $topic, $store, $data);
        if (!$test && $reason !== null && (!$preview || !in_array($topic, explode(',', $row['topics']), true))) {
            return ['matched' => false, 'reason' => $reason, 'payload' => []];
        }
        $design = $row['definition'] ?? $this->design($row);
        $result = $this->designer->evaluate($design, $topic, $store, $data, $event, $preview);
        if (!$preview && !$result['matched']) {
            return ['matched' => false, 'reason' => $result['reason'], 'payload' => []];
        }
        $event['data'] = $result['data'];
        $payload = $result['payload'] ?? $event;
        return [
            'matched' => ($test || !$reason) && $result['matched'],
            'reason' => $reason ?? $result['reason'], 'checks' => $result['checks'],
            'payload' => $preview ? (object)$payload : $payload,
        ];
    }

    /**
     * Explain why an endpoint excludes an event.
     *
     * @param array $row Stored endpoint row.
     * @param string $topic Webhook event topic.
     * @param int $store Store view identifier.
     * @param array $data Event data fields.
     * @return ?string
     */
    private function exclusion(array $row, string $topic, int $store, array $data): ?string
    {
        if (empty($row['enabled'])) {
            return (string)__('Endpoint paused');
        }
        if (!isset($row['subscriptions'][$topic]) && !in_array($topic, explode(',', $row['topics']), true)) {
            return (string)__('Event not selected');
        }
        if ((int)$row['store_id'] && (int)$row['store_id'] !== $store) {
            return (string)__('Different store view');
        }
        $settings = $row['resolved_policy'] ?? $this->settings->read($row);
        if ($settings['website_id']) {
            $website = $store > 0
                ? (int)$this->stores->getStore($store)->getWebsiteId()
                : (int)($data['website_id'] ?? 0);
            if ($settings['website_id'] !== $website) {
                return (string)__('Global event or different website');
            }
        }
        foreach (['source_code', 'stock_id'] as $key) {
            if ((string)$settings[$key] !== ($key === 'stock_id' ? '0' : '')
                && (string)$settings[$key] !== (string)($data[$key] ?? '')) {
                return (string)__('Missing or different inventory field %1', $key);
            }
        }
        return null;
    }

    /**
     * Create the event envelope for a delivery.
     *
     * @param string $topic Webhook event topic.
     * @param int $storeId Store view identifier.
     * @param array $data Event data fields.
     * @param string $eventId Source event identifier.
     * @return array
     */
    public function envelope(string $topic, int $storeId, array $data, string $eventId): array
    {
        return [
            'version' => 1, 'event_id' => $eventId, 'delivery_id' => bin2hex(random_bytes(16)),
            'event' => $topic, 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'), 'store_id' => $storeId, 'data' => $data,
        ];
    }

    /**
     * Evaluate an event against all saved endpoints.
     *
     * @param string $topic Webhook event topic.
     * @param int $storeId Store view identifier.
     * @param array $data Event data fields.
     * @return array
     */
    public function preview(string $topic, int $storeId, array $data): array
    {
        $db = $this->storage->db();
        $result = [];
        $id = bin2hex(random_bytes(16));
        foreach ($db->fetchAll($db->select()->from($this->storage->endpoints)) as $row) {
            $result[] = [
                'endpoint_id' => (int)$row['endpoint_id'], 'name' => $row['name'],
                'host' => $row['host'], 'enabled' => (bool)$row['enabled'],
            ] + $this->decision($row, $this->envelope($topic, $storeId, $data, $id), false, true);
        }
        return $result;
    }
}
