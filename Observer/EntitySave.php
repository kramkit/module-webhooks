<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Observer;

use KramKit\Webhooks\Model\Event\EntitySnapshot;
use KramKit\Webhooks\Model\Event\EntityTopics;
use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Customer;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Module\Manager;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\Order\Status\History;
use Magento\Store\Model\StoreManagerInterface;
use WeakMap;

class EntitySave implements ObserverInterface
{
    /** @var WeakMap<AbstractModel, array{bool, array<string, mixed>}> */
    private WeakMap $before;

    /** @var WeakMap<AbstractModel, array<string, mixed>> */
    private WeakMap $deleted;

    /**
     * Initialize the model capture services and per-entity snapshots.
     *
     * @param OutboxCapture $capture
     * @param EntityTopics $topics
     * @param EntitySnapshot $snapshots
     * @param ResourceConnection $resources
     * @param StoreManagerInterface $stores
     * @param Manager $modules
     */
    public function __construct(
        private readonly OutboxCapture $capture,
        private readonly EntityTopics $topics,
        private readonly EntitySnapshot $snapshots,
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores,
        private readonly Manager $modules
    ) {
        $this->before = new WeakMap();
        $this->deleted = new WeakMap();
    }

    /**
     * Route Magento model save and delete events to the matching capture phase.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $entity = $event->getData('data_object');
        if (!$entity instanceof AbstractModel) {
            return;
        }
        $eventName = $event->getName();
        if (str_ends_with($eventName, '_delete_before') || str_ends_with($eventName, '_delete_after')) {
            $this->delete($entity, str_ends_with($eventName, '_delete_before'));
            return;
        }
        if (str_ends_with($eventName, '_save_before')) {
            $this->beforeSave($entity);
            return;
        }
        $this->afterSave($entity);
    }

    /**
     * Record whether the entity is new and capture prior values needed for comparisons.
     *
     * @param AbstractModel $entity
     * @return void
     */
    private function beforeSave(AbstractModel $entity): void
    {
        unset($this->before[$entity]);
        if (!$entity->getId()) {
            // Use the pre-save ID because resources do not consistently reset isObjectNew().
            if (!$entity instanceof Transaction || !$entity->isFailsafe()
                || ($this->capture->hasSubscribers($this->topics->candidates($entity), null)
                    && !$this->existingTransaction($entity))
            ) {
                $this->before[$entity] = [true, []];
            }
            return;
        }
        $topics = $this->topics->candidates($entity);
        if (!$topics || !$this->capture->hasSubscribers($topics, null)
            || !$this->capture->hasSubscribers($topics, $this->storeId($entity))
        ) {
            return;
        }
        $this->before[$entity] = [false, $this->baseline($entity)];
    }

    /**
     * Resolve and publish subscribed topics using the saved model and its recorded baseline.
     *
     * @param AbstractModel $entity
     * @return void
     */
    private function afterSave(AbstractModel $entity): void
    {
        $before = $this->before[$entity] ?? null;
        unset($this->before[$entity]);
        if ($before === null || !(int) $entity->getId()) {
            return;
        }
        [$created, $previous] = $before;
        $events = $this->topics->resolve($entity, $created, $previous);
        $vat = $created && $entity instanceof Order && $entity->getData('kramkit_vat_decision');
        $topics = array_keys($events);
        if ($vat) {
            $topics[] = 'kramkit.vat_decision_recorded';
        }
        if (!$topics || !$this->capture->hasSubscribers($topics, null)) {
            return;
        }
        $storeId = $this->storeId($entity);
        if ($vat) {
            $this->captureVat($entity, $storeId);
        }
        if (!$events || !$this->capture->hasSubscribers(array_keys($events), $storeId)) {
            return;
        }
        $this->capture->assertSharedConnection($entity->getResource()->getConnection());
        $data = $this->snapshots->data($entity);
        if (count($events) === 1) {
            $this->capture->publish(array_key_first($events), $storeId, $data + reset($events));
            return;
        }
        $this->capture->related($storeId, array_map(static fn (array $fields): array => $data + $fields, $events));
    }

    /**
     * Check whether Magento can resolve this gateway retry to an existing transaction.
     *
     * @param Transaction $entity
     * @return bool
     */
    private function existingTransaction(Transaction $entity): bool
    {
        // Magento can turn a gateway retry with the same transaction key into an update.
        $resource = $entity->getResource();
        $db = $resource->getConnection();
        return (bool) $db->fetchOne($db->select()->from($resource->getMainTable(), [$entity->getIdFieldName()])
            ->where('order_id = ?', (int) $entity->getOrderId())
            ->where('payment_id = ?', (int) $entity->getPaymentId())
            ->where('txn_id = ?', (string) $entity->getTxnId()));
    }

    /**
     * Read prior fields from the model and fill missing values from persisted records when supported.
     *
     * @param AbstractModel $entity
     * @return array<string, mixed>
     */
    private function baseline(AbstractModel $entity): array
    {
        $columns = $this->topics->baselineFields($entity);
        if (!$columns) {
            return [];
        }
        $fields = array_fill_keys($columns, true);
        $prior = array_intersect_key($entity->getStoredData() + (array) $entity->getOrigData(), $fields);
        if (count($prior) < count($columns) && !$entity instanceof Product) {
            // Detached Magento customer and sales writes may carry an ID without having loaded the model.
            $resource = $entity->getResource();
            $db = $resource->getConnection();
            $prior = (array) $db->fetchRow($db->select()->from($resource->getMainTable(), $columns)
                ->where($entity->getIdFieldName() . ' = ?', (int) $entity->getId())) + $prior;
        }
        return $prior;
    }

    /**
     * Capture a snapshot before deletion and publish it after the resource deletes the entity.
     *
     * @param AbstractModel $entity
     * @param bool $before
     * @return void
     */
    private function delete(AbstractModel $entity, bool $before): void
    {
        $topic = $this->topics->deleteTopic($entity);
        if ($topic === null || !(int) $entity->getId() || !$this->capture->hasSubscribers([$topic], null)) {
            return;
        }
        $storeId = $this->storeId($entity);
        if ($before) {
            unset($this->deleted[$entity]);
            if ($this->capture->hasSubscribers([$topic], $storeId)) {
                $this->deleted[$entity] = $this->snapshots->data($entity);
            }
            return;
        }
        $data = $this->deleted[$entity] ?? null;
        unset($this->deleted[$entity]);
        if ($this->capture->hasSubscribers([$topic], $storeId)) {
            $this->capture->assertSharedConnection($entity->getResource()->getConnection());
            $this->capture->publish($topic, $storeId, $data ?? $this->snapshots->data($entity));
        }
    }

    /**
     * Resolve the event store from the model, its parent order or the customer's website.
     *
     * @param AbstractModel $entity
     * @return int
     */
    private function storeId(AbstractModel $entity): int
    {
        if ($entity instanceof Transaction || $entity instanceof Track || $entity instanceof History) {
            return $this->childStoreId($entity);
        }
        $storeId = (int) (method_exists($entity, 'getStoreId') ? $entity->getStoreId() : $entity->getData('store_id'));
        if ($entity instanceof Customer && $storeId === 0 && (int) $entity->getWebsiteId() > 0) {
            $website = $this->stores->getWebsite((int) $entity->getWebsiteId());
            return (int) $this->stores->getGroup((string) $website->getDefaultGroupId())->getDefaultStoreId();
        }
        return $storeId;
    }

    /**
     * Resolve a child sales entity's store from the associated order or shipment.
     *
     * @param Transaction|Track|History $entity
     * @return int
     */
    private function childStoreId(Transaction|Track|History $entity): int
    {
        if ($entity instanceof Track) {
            $orderId = (int) $entity->getOrderId();
            if (!$orderId && $entity->getParentId()) {
                return (int) $entity->getShipment()->getStoreId();
            }
        } elseif ($entity instanceof History) {
            $orderId = (int) $entity->getParentId();
        } else {
            $orderId = (int) $entity->getOrderId();
        }
        if (!$orderId) {
            return 0;
        }
        $db = $this->resources->getConnection('sales');
        return (int) $db->fetchOne($db->select()->from($this->resources->getTableName('sales_order'), ['store_id'])
            ->where('entity_id = ?', $orderId));
    }

    /**
     * Publish supported VAT decision fields for a new order when subscribed.
     *
     * @param Order $order
     * @param int $storeId
     * @return void
     */
    private function captureVat(Order $order, int $storeId): void
    {
        $topic = 'kramkit.vat_decision_recorded';
        if (!$this->modules->isEnabled('KramKit_EuVat') || !$this->capture->hasSubscribers([$topic], $storeId)) {
            return;
        }
        $decision = json_decode((string) $order->getData('kramkit_vat_decision'), true, 12);
        if (!is_array($decision) || !in_array($decision['route'] ?? null, [
            'native', 'corridor', 'registered_foreign', 'invalid', 'outage', 'territory', 'review',
            'domestic', 'union', 'digital', 'uk_low', 'uk_high', 'ioss_low', 'ioss_high', 'consumer', 'foreign',
        ], true) || !in_array($decision['status'] ?? null, [
            'empty', 'valid', 'invalid', 'mismatch', 'malformed', 'unsupported', 'unavailable', 'limited', 'unchecked',
        ], true)) {
            return;
        }
        $this->capture->assertSharedConnection($order->getResource()->getConnection());
        $this->capture->publish($topic, $storeId, [
            'entity_id' => (int) $order->getId(), 'order_id' => (int) $order->getId(),
            'route' => $decision['route'],
            'status' => $decision['status'],
            'applied' => ($decision['applied'] ?? false) === true,
        ]);
    }
}
