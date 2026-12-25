<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Observer;

use KramKit\Webhooks\Model\Event\OutboxCapture;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Newsletter\Model\Subscriber;
use Magento\Wishlist\Model\Item;
use WeakMap;

class Engagement implements ObserverInterface
{
    public const SUBSCRIBED = 'newsletter.subscribed';
    public const UNSUBSCRIBED = 'newsletter.unsubscribed';
    public const ITEM_ADDED = 'wishlist.item_added';
    public const ITEM_REMOVED = 'wishlist.item_removed';

    /** @var WeakMap<AbstractModel, array{topic: string, snapshot?: array<string, mixed>}> */
    private WeakMap $pending;

    /**
     * Initialize transactional engagement capture.
     *
     * @param OutboxCapture $capture
     */
    public function __construct(private readonly OutboxCapture $capture)
    {
        $this->pending = new WeakMap();
    }

    /**
     * Observe the native save and delete phases for newsletter and wishlist changes.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $entity = $event->getData('data_object');
        if ($entity instanceof Subscriber) {
            if ($event->getName() === 'newsletter_subscriber_save_before') {
                $this->beforeSubscriberSave($entity);
            } else {
                $this->afterSubscriberSave($entity);
            }
        } elseif ($entity instanceof Item) {
            $this->wishlistItem($entity, $event->getName());
        }
    }

    /**
     * Compare newsletter status with the locked persisted row to avoid concurrent duplicate transitions.
     *
     * @param Subscriber $subscriber
     * @return void
     */
    private function beforeSubscriberSave(Subscriber $subscriber): void
    {
        unset($this->pending[$subscriber]);
        if (!$subscriber->dataHasChangedFor('subscriber_status')) {
            return;
        }
        $topic = match ((int) $subscriber->getStatus()) {
            Subscriber::STATUS_SUBSCRIBED => self::SUBSCRIBED,
            Subscriber::STATUS_UNSUBSCRIBED => self::UNSUBSCRIBED,
            default => null,
        };
        $storeId = $subscriber->getData('store_id');
        if ($topic === null || ($storeId !== null && (int) $storeId <= 0)
            || !$this->capture->hasSubscribers([$topic], $storeId === null ? null : (int) $storeId)
        ) {
            return;
        }

        $current = $subscriber->getId() ? $this->row($subscriber, ['subscriber_status'], true) : false;
        $wasSubscribed = $current && (int) $current['subscriber_status'] === Subscriber::STATUS_SUBSCRIBED;
        if (($topic === self::SUBSCRIBED && !$wasSubscribed) || ($topic === self::UNSUBSCRIBED && $wasSubscribed)) {
            $this->pending[$subscriber] = ['topic' => $topic];
        }
    }

    /**
     * Publish the saved status and store while the native transaction is open.
     *
     * @param Subscriber $subscriber
     * @return void
     */
    private function afterSubscriberSave(Subscriber $subscriber): void
    {
        $pending = $this->take($subscriber);
        if (!$pending || !$subscriber->getId()) {
            return;
        }
        $row = $this->row($subscriber, ['store_id', 'subscriber_status']);
        $subscribed = $pending['topic'] === self::SUBSCRIBED;
        $expected = $subscribed ? Subscriber::STATUS_SUBSCRIBED : Subscriber::STATUS_UNSUBSCRIBED;
        if ($row && (int) $row['subscriber_status'] === $expected && (int) $row['store_id'] > 0) {
            $this->publish($subscriber, $pending['topic'], (int) $row['store_id'], [
                'status' => $subscribed ? 'subscribed' : 'unsubscribed',
            ]);
        }
    }

    /**
     * Detect new wishlist rows and snapshot the stored product data before deletion.
     *
     * @param Item $item
     * @param string $event
     * @return void
     */
    private function wishlistItem(Item $item, string $event): void
    {
        if ($event === 'wishlist_item_save_before') {
            unset($this->pending[$item]);
            $storeId = $item->getData('store_id');
            if (!$item->getId() && ($storeId === null || (int) $storeId > 0)
                && $this->capture->hasSubscribers([self::ITEM_ADDED], $storeId === null ? null : (int) $storeId)
            ) {
                $this->pending[$item] = ['topic' => self::ITEM_ADDED];
            }
            return;
        }
        if ($event === 'wishlist_item_delete_before') {
            unset($this->pending[$item]);
            if ($item->getId() && $this->capture->hasSubscribers([self::ITEM_REMOVED], null)) {
                $row = $this->row($item, ['store_id', 'product_id', 'qty'], true);
                if ($row && (int) $row['store_id'] > 0) {
                    $this->pending[$item] = ['topic' => self::ITEM_REMOVED, 'snapshot' => $row];
                }
            }
            return;
        }

        $pending = $this->take($item);
        if ($pending && $item->getId()) {
            $data = $pending['snapshot'] ?? [
                'store_id' => $item->getData('store_id'),
                'product_id' => $item->getProductId(),
                'qty' => $item->getData('qty'),
            ];
            $storeId = (int) ($data['store_id'] ?? 0);
            $productId = (int) ($data['product_id'] ?? 0);
            if ($storeId > 0 && $productId > 0) {
                $this->publish($item, $pending['topic'], $storeId, [
                    'product_id' => $productId,
                    'qty' => (float) $data['qty'],
                ]);
            }
        }
    }

    /**
     * Select only the required columns of the entity primary-key row.
     *
     * @param AbstractModel $entity
     * @param string[] $columns
     * @param bool $lock
     * @return array<string, mixed>|false
     */
    private function row(AbstractModel $entity, array $columns, bool $lock = false): array|false
    {
        $resource = $entity->getResource();
        $db = $resource->getConnection();
        $select = $db->select()->from($resource->getMainTable(), $columns)
            ->where($entity->getIdFieldName() . ' = ?', (int) $entity->getId())->forUpdate($lock);
        return $db->fetchRow($select);
    }

    /**
     * Consume the recorded state so repeated saves or delete callbacks cannot replay it.
     *
     * @param AbstractModel $entity
     * @return array{topic: string, snapshot?: array<string, mixed>}|null
     */
    private function take(AbstractModel $entity): ?array
    {
        $pending = $this->pending[$entity] ?? null;
        unset($this->pending[$entity]);
        return $pending;
    }

    /**
     * Queue the allowed engagement fields on the native transaction's shared connection.
     *
     * @param AbstractModel $entity
     * @param string $topic
     * @param int $storeId
     * @param array $data
     * @return void
     */
    private function publish(AbstractModel $entity, string $topic, int $storeId, array $data): void
    {
        if ($this->capture->hasSubscribers([$topic], $storeId)) {
            $this->capture->assertSharedConnection($entity->getResource()->getConnection());
            $this->capture->publish($topic, $storeId, $data);
        }
    }
}
