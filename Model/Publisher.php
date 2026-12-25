<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use KramKit\Webhooks\Model\Event\Catalog;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

class Publisher
{
    /**
     * Initialize the Publisher services.
     *
     * @param Storage $storage Injected Storage service.
     * @param EncryptorInterface $encryptor Injected EncryptorInterface service.
     * @param Catalog $catalog Injected Catalog service.
     * @param Router $router Injected Router service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly EncryptorInterface $encryptor,
        private readonly Catalog $catalog,
        private readonly Router $router
    ) {
    }

    /**
     * Check whether enabled endpoints subscribe to the topics.
     *
     * @param array $topics Event topics to match.
     * @param ?int $storeId Store view identifier.
     * @return bool
     */
    public function hasSubscribers(array $topics, ?int $storeId): bool
    {
        return $this->router->hasSubscribers($topics, $storeId);
    }

    /**
     * Publish a single event snapshot.
     *
     * @param string $topic Webhook event topic.
     * @param int $storeId Store view identifier.
     * @param array $data Event data fields.
     */
    public function publish(string $topic, int $storeId, array $data): void
    {
        $this->publishBatch($topic, $storeId, [$data]);
    }

    /**
     * Publish a batch of event snapshots.
     *
     * @param string $topic Webhook event topic.
     * @param int $storeId Store view identifier.
     * @param array $snapshots Order or event snapshots.
     */
    public function publishBatch(string $topic, int $storeId, array $snapshots): void
    {
        $this->write($topic, $storeId, $snapshots);
    }

    /**
     * Write matching event deliveries to the transactional outbox.
     *
     * @param string $topic Webhook event topic.
     * @param int $storeId Store view identifier.
     * @param array $snapshots Order or event snapshots.
     * @param ?int $only Optional endpoint identifier to restrict processing.
     * @return int
     */
    public function write(string $topic, int $storeId, array $snapshots, ?int $only = null): int
    {
        return $this->writeGroups($storeId, [$topic => $snapshots], $only);
    }

    /**
     * Route several different topics from a single save in one subscription lookup.
     *
     * @param int $storeId
     * @param array<string,array> $snapshots One snapshot per topic.
     * @return void
     */
    public function publishRelated(int $storeId, array $snapshots): void
    {
        $groups = array_map(static fn (array $data): array => [$data], $snapshots);
        $this->writeGroups($storeId, $groups);
    }

    /**
     * Resolve and decrypt each destination once while keeping independent event and delivery IDs.
     *
     * @param int $storeId
     * @param array<string,array> $groups
     * @param int|null $only
     * @return int
     */
    private function writeGroups(int $storeId, array $groups, ?int $only = null): int
    {
        if ($storeId < 0 || array_diff_key($groups, $this->catalog->topics())) {
            throw new \InvalidArgumentException('Unsupported webhook topic or store.');
        }
        $groups = array_filter($groups);
        if (!$groups) {
            return 0;
        }
        $routes = [];
        foreach ($this->router->targets(array_keys($groups), $storeId, $only) as $target) {
            foreach (array_intersect_key($groups, $target['subscriptions']) as $topic => $items) {
                $routes[$topic][] = $target;
            }
        }
        if (!$routes) {
            return 0;
        }
        $insert = function () use ($groups, $storeId, $routes): int {
            $rows = [];
            $count = 0;
            foreach (array_intersect_key($groups, $routes) as $topic => $snapshots) {
                foreach ($snapshots as $data) {
                    $eventId = bin2hex(random_bytes(16));
                    foreach ($routes[$topic] as $target) {
                        $event = $this->router->envelope($topic, $storeId, $data, $eventId);
                        $decision = $this->router->decision($target, $event);
                        if (!$decision['matched']) {
                            continue;
                        }
                        $rows[] = $this->message($target, $event, $decision['payload']);
                        if (count($rows) >= 100) {
                            $count += $this->flush($rows);
                            $rows = [];
                        }
                    }
                }
            }
            return $count + $this->flush($rows);
        };
        return $this->storage->db()->getTransactionLevel() ? $insert() : $this->storage->atomic($insert);
    }

    /**
     * Insert a batch of delivery rows.
     *
     * @param array $rows Selected database rows.
     * @return int
     */
    private function flush(array $rows): int
    {
        return $rows
            ? (int)$this->storage->db()->insertOnDuplicate($this->storage->deliveries, $rows, ['creation_key'])
            : 0;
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
        $endpoint = $this->storage->endpoint($endpointId);
        if (empty($endpoint['enabled'])) {
            throw new LocalizedException(__('Choose an enabled endpoint before sending a test.'));
        }
        $generic = $topic === 'webhook.test';
        if (!$generic && (!isset($this->catalog->topics()[$topic])
            || !in_array($topic, explode(',', $endpoint['topics']), true))) {
            throw new LocalizedException(__('Choose an event from the saved subscription.'));
        }
        $data = $generic ? ['message' => 'Test delivery from KramKit Webhooks'] : $this->catalog->sample($topic);
        $event = $this->router->envelope($topic, (int)$endpoint['store_id'], $data, bin2hex(random_bytes(16)));
        $event['test'] = true;
        $result = $generic
            ? ['matched' => true, 'payload' => $event]
            : $this->router->decision($endpoint, $event, true);
        if (!$result['matched']) {
            throw new LocalizedException(
                __('The sample does not match this endpoint. Check the rules in the simulator.')
            );
        }
        $row = $this->message($endpoint, $event, $result['payload'], true);
        $this->storage->db()->insert($this->storage->deliveries, $row);
        return $row['delivery_id'];
    }

    /**
     * Build an encrypted delivery row.
     *
     * @param array $endpoint Stored endpoint row.
     * @param array $event Event envelope.
     * @param array $payload Mapped event payload.
     * @param bool $test Whether this is a test delivery.
     * @return array
     */
    private function message(array $endpoint, array $event, array $payload, bool $test = false): array
    {
        $topic = $event['event'];
        $entity = $test ? 0 : (int)($event['data']['entity_id'] ?? 0);
        $created = str_ends_with($topic, '.created') || in_array($topic, [
            'payment.authorized', 'payment.captured', 'payment.refunded', 'payment.voided',
            'shipment.tracking_added', 'order.status_recorded',
        ], true);
        $key = $created && $entity > 0 ? $topic . ':' . $entity : null;
        $body = json_encode((object)$payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $date = gmdate('Y-m-d H:i:s');
        return [
            'delivery_id' => $event['delivery_id'], 'event_id' => $event['event_id'],
            'source_id' => $entity > 0 ? $entity : null, 'synthetic' => (int)$test,
            'endpoint_id' => $endpoint['endpoint_id'], 'route_version' => $endpoint['route_version'],
            'topic' => $topic, 'store_id' => $event['store_id'], 'creation_key' => $key,
            'payload' => $this->encryptor->encrypt($body), 'status' => 'pending', 'error_code' => '',
            'available_at' => $date, 'created_at' => $date, 'updated_at' => $date,
        ];
    }
}
