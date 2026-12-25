<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Event;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\Group;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\Order\Status\History;

class EntityTopics
{
    private const ORDER_STATES = [
        Order::STATE_COMPLETE => 'order.completed',
        Order::STATE_CANCELED => 'order.canceled',
        Order::STATE_CLOSED => 'order.closed',
        Order::STATE_HOLDED => 'order.held',
        Order::STATE_PAYMENT_REVIEW => 'order.payment_review',
    ];

    /**
     * List the topics that may apply to a save of this entity type.
     *
     * @param AbstractModel $entity
     * @return list<string>
     */
    public function candidates(AbstractModel $entity): array
    {
        return match (true) {
            $entity instanceof Order => [
                'order.created', 'kramkit.vat_decision_recorded', 'order.status_changed', 'order.state_changed',
                'order.unheld', 'order.payment_received', 'order.refund_recorded', ...array_values(self::ORDER_STATES),
            ],
            $entity instanceof Invoice => [
                'invoice.created', 'invoice.paid', 'invoice.canceled', 'invoice.state_changed',
            ],
            $entity instanceof Creditmemo => [
                'creditmemo.created', 'creditmemo.refunded', 'creditmemo.canceled', 'creditmemo.state_changed',
            ],
            $entity instanceof Shipment => ['shipment.created'],
            $entity instanceof Track => ['shipment.tracking_added', 'shipment.tracking_updated'],
            $entity instanceof History => ['order.status_recorded'],
            $entity instanceof Transaction => [
                'payment.authorized', 'payment.captured', 'payment.refunded', 'payment.voided',
            ],
            $entity instanceof Customer => ['customer.created', 'customer.updated', 'customer.group_changed'],
            $entity instanceof Group => ['customer_group.created', 'customer_group.updated'],
            $entity instanceof Product => [
                'product.created', 'product.updated', 'product.status_changed', 'product.enabled', 'product.disabled',
                'product.price_changed', 'product.sku_changed', 'product.visibility_changed',
            ],
            $entity instanceof Category => ['category.created', 'category.updated'],
            default => [],
        };
    }

    /**
     * Get the deletion topic supported for this entity type.
     *
     * @param AbstractModel $entity
     * @return ?string
     */
    public function deleteTopic(AbstractModel $entity): ?string
    {
        return match (true) {
            $entity instanceof Product => 'product.deleted',
            $entity instanceof Customer => 'customer.deleted',
            $entity instanceof Group => 'customer_group.deleted',
            $entity instanceof Category => 'category.deleted',
            $entity instanceof Track => 'shipment.tracking_deleted',
            default => null,
        };
    }

    /**
     * List fields whose prior values are needed to detect transitions.
     *
     * @param AbstractModel $entity
     * @return list<string>
     */
    public function baselineFields(AbstractModel $entity): array
    {
        return match (true) {
            $entity instanceof Order => ['state', 'status', 'total_paid', 'total_refunded'],
            $entity instanceof Invoice, $entity instanceof Creditmemo => ['state'],
            $entity instanceof Track => ['track_number', 'carrier_code'],
            $entity instanceof Customer => ['group_id'],
            $entity instanceof Product => ['sku', 'status', 'price', 'special_price', 'visibility'],
            default => [],
        };
    }

    /**
     * Get the topics and additional payload fields for the completed save.
     *
     * @param AbstractModel $entity
     * @param bool $created
     * @param array<string,mixed> $old
     * @return array<string, array<string, mixed>>
     */
    public function resolve(AbstractModel $entity, bool $created, array $old): array
    {
        return match (true) {
            $entity instanceof Order => $this->order($entity, $created, $old),
            $entity instanceof Invoice => $this->document(
                $entity,
                $created,
                $old,
                'invoice',
                [Invoice::STATE_PAID => 'paid', Invoice::STATE_CANCELED => 'canceled']
            ),
            $entity instanceof Creditmemo => $this->document(
                $entity,
                $created,
                $old,
                'creditmemo',
                [Creditmemo::STATE_REFUNDED => 'refunded', Creditmemo::STATE_CANCELED => 'canceled']
            ),
            $entity instanceof Shipment => $created ? ['shipment.created' => []] : [],
            $entity instanceof Track => $this->tracking($entity, $created, $old),
            $entity instanceof History => $created ? ['order.status_recorded' => []] : [],
            $entity instanceof Transaction => $this->payment($entity, $created),
            $entity instanceof Customer => $this->customer($entity, $created, $old),
            $entity instanceof Group => [$created ? 'customer_group.created' : 'customer_group.updated' => []],
            $entity instanceof Product => $this->product($entity, $created, $old),
            $entity instanceof Category => [$created ? 'category.created' : 'category.updated' => []],
            default => [],
        };
    }

    /**
     * Compare a captured field with its current value using numeric or string semantics.
     *
     * @param AbstractModel $entity
     * @param array<string,mixed> $old
     * @param string $field
     * @param bool $number
     * @return bool
     */
    private function changed(AbstractModel $entity, array $old, string $field, bool $number = false): bool
    {
        if (!array_key_exists($field, $old) || !array_key_exists($field, $entity->getData())) {
            return false;
        }
        $current = $entity->getData($field);
        if ($old[$field] === null || $current === null) {
            return $old[$field] !== $current;
        }
        return $number ? (float) $old[$field] !== (float) $current : (string) $old[$field] !== (string) $current;
    }

    /**
     * Detect new orders, order transitions and increases in payment or refund totals.
     *
     * @param Order $order
     * @param bool $created
     * @param array<string,mixed> $old
     * @return array<string, array<string, mixed>>
     */
    private function order(Order $order, bool $created, array $old): array
    {
        if ($created) {
            return ['order.created' => []];
        }
        $events = [];
        $previous = ['previous_status' => $old['status'] ?? null, 'previous_state' => $old['state'] ?? null];
        if ($this->changed($order, $old, 'status')) {
            $events['order.status_changed'] = $previous;
        }
        if ($this->changed($order, $old, 'state')) {
            $events['order.state_changed'] = $previous;
            $next = self::ORDER_STATES[(string) $order->getState()] ?? null;
            if ($next !== null) {
                $events[$next] = $previous;
            }
            if ($old['state'] === Order::STATE_HOLDED) {
                $events['order.unheld'] = $previous;
            }
        }
        if (array_key_exists('total_paid', $old)
            && (float) $order->getTotalPaid() > (float) ($old['total_paid'] ?? 0)
        ) {
            $events['order.payment_received'] = ['previous_total_paid' => $old['total_paid'] ?? null];
        }
        if (array_key_exists('total_refunded', $old)
            && (float) $order->getTotalRefunded() > (float) ($old['total_refunded'] ?? 0)
        ) {
            $events['order.refund_recorded'] = ['previous_total_refunded' => $old['total_refunded'] ?? null];
        }
        return $events;
    }

    /**
     * Detect invoice or credit memo creation and state changes.
     *
     * @param Invoice|Creditmemo $document
     * @param bool $created
     * @param array<string,mixed> $old
     * @param string $family Topic prefix for this document type.
     * @param array<int,string> $states Topic suffixes indexed by document state.
     * @return array<string, array<string, mixed>>
     */
    private function document(
        Invoice|Creditmemo $document,
        bool $created,
        array $old,
        string $family,
        array $states
    ): array {
        $previous = ['previous_state' => isset($old['state']) ? (int) $old['state'] : null];
        $stateTopic = $states[(int) $document->getState()] ?? null;
        $events = [];
        if ($created) {
            $events[$family . '.created'] = $previous;
        } elseif ($this->changed($document, $old, 'state', true)) {
            $events[$family . '.state_changed'] = $previous;
        }
        if ($events && $stateTopic !== null) {
            $events[$family . '.' . $stateTopic] = $previous;
        }
        return $events;
    }

    /**
     * Detect new tracking entries and changes to tracking numbers or carriers.
     *
     * @param Track $track
     * @param bool $created
     * @param array<string,mixed> $old
     * @return array<string, array<string, mixed>>
     */
    private function tracking(Track $track, bool $created, array $old): array
    {
        if ($created) {
            return ['shipment.tracking_added' => []];
        }
        if ($this->changed($track, $old, 'track_number') || $this->changed($track, $old, 'carrier_code')) {
            return ['shipment.tracking_updated' => [
                'previous_tracking_number' => $old['track_number'] ?? null,
                'previous_carrier_code' => $old['carrier_code'] ?? null,
            ]];
        }
        return [];
    }

    /**
     * Select the event topic for a newly recorded payment transaction.
     *
     * @param Transaction $transaction
     * @param bool $created
     * @return array<string, array>
     */
    private function payment(Transaction $transaction, bool $created): array
    {
        if (!$created) {
            return [];
        }
        $topic = match ($transaction->getTxnType()) {
            Transaction::TYPE_AUTH => 'payment.authorized',
            Transaction::TYPE_CAPTURE => 'payment.captured',
            Transaction::TYPE_REFUND => 'payment.refunded',
            Transaction::TYPE_VOID => 'payment.voided',
            default => null,
        };
        return $topic === null ? [] : [$topic => []];
    }

    /**
     * Report customer saves and group membership transitions.
     *
     * @param Customer $customer
     * @param bool $created
     * @param array<string,mixed> $old
     * @return array<string, array<string, mixed>>
     */
    private function customer(Customer $customer, bool $created, array $old): array
    {
        if ($created) {
            return ['customer.created' => []];
        }
        $topics = ['customer.updated' => []];
        if ($this->changed($customer, $old, 'group_id', true)) {
            $topics['customer.group_changed'] = ['previous_group_id' => (int) $old['group_id']];
        }
        return $topics;
    }

    /**
     * Report product saves and changes to status, pricing, SKU or visibility.
     *
     * @param Product $product
     * @param bool $created
     * @param array<string,mixed> $old
     * @return array<string, array<string, mixed>>
     */
    private function product(Product $product, bool $created, array $old): array
    {
        if ($created) {
            return ['product.created' => []];
        }
        $topics = ['product.updated' => []];
        if ($this->changed($product, $old, 'status', true)) {
            $previous = ['previous_status' => (int) $old['status']];
            $topics['product.status_changed'] = $previous;
            $next = match ((int) $product->getStatus()) {
                1 => 'product.enabled',
                2 => 'product.disabled',
                default => null,
            };
            if ($next !== null) {
                $topics[$next] = $previous;
            }
        }
        if ($this->changed($product, $old, 'price', true) || $this->changed($product, $old, 'special_price', true)) {
            $topics['product.price_changed'] = [
                'previous_price' => isset($old['price']) ? (string) $old['price'] : null,
                'previous_special_price' => isset($old['special_price']) ? (string) $old['special_price'] : null,
            ];
        }
        if ($this->changed($product, $old, 'sku')) {
            $topics['product.sku_changed'] = ['previous_sku' => (string) $old['sku']];
        }
        if ($this->changed($product, $old, 'visibility', true)) {
            $topics['product.visibility_changed'] = ['previous_visibility' => (int) $old['visibility']];
        }
        return $topics;
    }
}
