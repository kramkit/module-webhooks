<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Event;

use KramKit\Webhooks\Model\Native\Registry;

class Catalog
{
    private const LABELS = [
        'newsletter.subscribed' => 'Newsletter subscription confirmed',
        'newsletter.unsubscribed' => 'Newsletter subscription ended',
        'wishlist.item_added' => 'Wishlist item added',
        'wishlist.item_removed' => 'Wishlist item removed',
        'cart.abandoned' => 'Cart abandoned',
        'cart.recovered' => 'Cart recovered',
        'order.created' => 'Order created',
        'order.status_changed' => 'Order status changed',
        'order.state_changed' => 'Order state changed',
        'order.status_recorded' => 'Order status entry added',
        'order.completed' => 'Order completed',
        'order.canceled' => 'Order canceled',
        'order.closed' => 'Order closed',
        'order.held' => 'Order put on hold',
        'order.unheld' => 'Order released from hold',
        'order.payment_review' => 'Order moved to payment review',
        'order.payment_received' => 'Order paid total increased',
        'order.refund_recorded' => 'Order refunded total increased',
        'payment.authorized' => 'Payment authorization recorded',
        'payment.captured' => 'Payment capture recorded',
        'payment.refunded' => 'Payment refund transaction recorded',
        'payment.voided' => 'Payment void recorded',
        'invoice.created' => 'Invoice created',
        'invoice.paid' => 'Invoice paid',
        'invoice.canceled' => 'Invoice canceled',
        'invoice.state_changed' => 'Invoice state changed',
        'shipment.created' => 'Shipment created',
        'shipment.tracking_added' => 'Shipment tracking added',
        'shipment.tracking_updated' => 'Shipment tracking updated',
        'shipment.tracking_deleted' => 'Shipment tracking deleted',
        'creditmemo.created' => 'Credit memo created',
        'creditmemo.refunded' => 'Credit memo refunded',
        'creditmemo.canceled' => 'Credit memo canceled',
        'creditmemo.state_changed' => 'Credit memo state changed',
        'customer.created' => 'Customer created',
        'customer.updated' => 'Customer updated',
        'customer.deleted' => 'Customer deleted',
        'customer.group_changed' => 'Customer group changed',
        'customer_group.created' => 'Customer group created',
        'customer_group.updated' => 'Customer group updated',
        'customer_group.deleted' => 'Customer group deleted',
        'product.created' => 'Product created',
        'product.updated' => 'Product updated',
        'product.deleted' => 'Product deleted',
        'product.status_changed' => 'Product status changed',
        'product.enabled' => 'Product enabled',
        'product.disabled' => 'Product disabled',
        'product.price_changed' => 'Product base or special price changed',
        'product.sku_changed' => 'Product SKU changed',
        'product.visibility_changed' => 'Product visibility changed',
        'product.mass_updated' => 'Product bulk attributes updated',
        'category.created' => 'Category created',
        'category.updated' => 'Category updated',
        'category.deleted' => 'Category deleted',
        'category.moved' => 'Category moved',
        'category.products_changed' => 'Category product assignments or positions changed',
        'stock.updated' => 'Stock updated',
        'stock.source_updated' => 'MSI source quantity saved',
        'stock.source_deleted' => 'MSI source inventory removed',
        'stock.reservation_placed' => 'MSI quantity reserved',
        'stock.reservation_released' => 'MSI reservation compensated',
        'stock.salability_updated' => 'MSI indexed salability updated',
        'import.products_saved' => 'Product import batch saved',
        'import.products_deleted' => 'Product import batch deleted',
        'import.completed' => 'Magento import completed',
        'kramkit.order_export_queued' => 'KramKit Order Export run queued through the API',
        'kramkit.checkout_fields_saved' => 'KramKit Checkout Fields answers recorded',
        'kramkit.vat_decision_recorded' => 'KramKit EU VAT order decision recorded',
        'kramkit.feed_published' => 'KramKit Product Feed published',
        'kramkit.feed_attention' => 'KramKit Product Feed requires attention',
        'kramkit.health_scan_recorded' => 'KramKit Store Health scan recorded',
    ];

    /** @var array<string, array{label: string, sample: array}> */
    private readonly array $customTopics;

    /**
     * Validate and register custom topic labels and sample payloads.
     *
     * @param array<string,mixed> $customTopics
     * @param Registry|null $registry
     * @throws \InvalidArgumentException
     */
    public function __construct(array $customTopics = [], private readonly ?Registry $registry = null)
    {
        foreach ($customTopics as $topic => $definition) {
            // XML scalar arguments may arrive as strings. A JSON sample preserves numbers and lists.
            if (is_array($definition) && is_string($definition['sample'] ?? null)) {
                $definition['sample'] = json_decode($definition['sample'], true, 32);
                $customTopics[$topic] = $definition;
            }
            if (!is_string($topic) || strlen($topic) > 64
                || !preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $topic)
                || isset(self::LABELS[$topic]) || str_starts_with($topic, 'webhook.')
                || !is_array($definition) || !is_string($definition['label'] ?? null)
                || trim($definition['label']) === '' || !is_array($definition['sample'] ?? null)
                || !$definition['sample'] || array_is_list($definition['sample'])
            ) {
                throw new \InvalidArgumentException('Invalid custom webhook topic definition.');
            }
            $this->validateFields($definition['sample'], $definition['sample']);
        }
        $this->customTopics = $customTopics;
    }

    /**
     * List built-in and custom topics by code and display label.
     *
     * @return array<string, string>
     */
    public function topics(): array
    {
        return self::LABELS + array_map(
            static fn (array $definition): string => $definition['label'],
            $this->customTopics
        ) + ($this->registry?->topics() ?? []);
    }

    /**
     * Check a custom event snapshot against the registered topic's declared fields.
     *
     * @param string $topic
     * @param array<string,mixed> $data
     * @return void
     * @throws \InvalidArgumentException
     */
    public function validateCustomData(string $topic, array $data): void
    {
        if (!isset($this->customTopics[$topic])) {
            throw new \InvalidArgumentException('The topic must be registered as a custom webhook topic.');
        }
        $this->validateFields($data, $this->customTopics[$topic]['sample']);
    }

    /**
     * Check that a value and its sample have the same PHP type.
     *
     * @param mixed $value
     * @param mixed $example
     * @return bool
     */
    private function sameType(mixed $value, mixed $example): bool
    {
        return get_debug_type($value) === get_debug_type($example);
    }

    /**
     * Recursively check that payload values fit the sample's JSON structure and field types.
     *
     * @param mixed $value
     * @param mixed $example
     * @param int $depth
     * @return void
     * @throws \InvalidArgumentException
     */
    private function validateFields(mixed $value, mixed $example, int $depth = 0): void
    {
        if ($depth > 12 || !$this->sameType($value, $example)) {
            throw new \InvalidArgumentException('Custom webhook data must match its registered field types.');
        }
        if (is_array($value)) {
            if (array_is_list($example)) {
                if (!array_is_list($value) || count($example) > 1 || (!$example && $value)) {
                    throw new \InvalidArgumentException('Declare lists with one representative sample item.');
                }
                foreach ($value as $item) {
                    $this->validateFields($item, $example[0], $depth + 1);
                }
                return;
            }
            foreach ($value as $key => $item) {
                if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key)
                    || !array_key_exists($key, $example)
                ) {
                    throw new \InvalidArgumentException('Custom webhook data contains an undeclared field.');
                }
                $this->validateFields($item, $example[$key], $depth + 1);
            }
            return;
        }
        if ((!is_scalar($value) && $value !== null)
            || (is_float($value) && !is_finite($value))
            || (is_string($value) && !mb_check_encoding($value, 'UTF-8'))
        ) {
            throw new \InvalidArgumentException('Custom webhook data must use valid JSON scalar values.');
        }
    }

    /**
     * Get a representative event payload for the requested topic.
     *
     * @param string $topic
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public function sample(string $topic): array
    {
        if (isset($this->customTopics[$topic])) {
            return $this->customTopics[$topic]['sample'];
        }
        if (str_starts_with($topic, 'magento.')) {
            $sample = $this->registry?->sample($topic);
            if ($sample !== null) {
                return $sample;
            }
        }
        if (!isset(self::LABELS[$topic])) {
            throw new \InvalidArgumentException('Unknown webhook topic.');
        }

        $line = ['item_id' => 191, 'product_id' => 52, 'parent_item_id' => null, 'sku' => 'DEMO-MUG',
            'qty' => 2.0, 'category_ids' => [4, 18]];
        $order = ['entity_id' => 1042, 'increment_id' => '000001042', 'status' => 'processing',
            'state' => 'processing', 'currency' => 'EUR', 'grand_total' => '38.80',
            'customer_id' => 27, 'customer_group_id' => 1, 'payment_method' => 'checkmo',
            'country_id' => 'NL', 'shipping_method' => 'flatrate_flatrate',
            'total_paid' => '38.80', 'total_refunded' => '0.00', 'fulfillment_route' => 'north',
            'items' => [$line + ['product_type' => 'simple', 'qty_invoiced' => 2.0, 'qty_shipped' => 0.0,
                'qty_refunded' => 0.0, 'qty_canceled' => 0.0, 'row_total' => '32.00']]];
        $document = ['entity_id' => 71, 'increment_id' => '000000071', 'order_id' => 1042,
            'currency' => 'EUR', 'grand_total' => '38.80', 'payment_method' => 'checkmo',
            'country_id' => 'NL', 'customer_group_id' => 1, 'shipping_method' => 'flatrate_flatrate',
            'items' => [array_diff_key($line, ['category_ids' => true, 'parent_item_id' => true])
                + ['order_item_id' => 191, 'row_total' => '32.00']]];
        $customer = ['entity_id' => 27, 'website_id' => 1, 'group_id' => 1, 'customer_group_id' => 1];
        $product = ['entity_id' => 52, 'sku' => 'DEMO-MUG', 'type_id' => 'simple', 'status' => 1,
            'visibility' => 4, 'price' => '16.00', 'special_price' => null, 'category_ids' => [4, 18]];
        $category = ['entity_id' => 18, 'parent_id' => 4, 'is_active' => true, 'position' => 2];
        $track = ['entity_id' => 32, 'shipment_id' => 71, 'order_id' => 1042, 'carrier_code' => 'dhl',
            'tracking_number' => 'DEMO000000001'];
        $source = ['sku' => 'DEMO-MUG', 'source_code' => 'central', 'qty' => 28.0, 'status' => 1];
        $previousStates = ['order.completed' => 'processing', 'order.canceled' => 'pending',
            'order.closed' => 'complete', 'order.held' => 'processing', 'order.unheld' => 'holded',
            'order.payment_review' => 'pending_payment'];
        $states = ['order.completed' => 'complete', 'order.canceled' => 'canceled',
            'order.closed' => 'closed', 'order.held' => 'holded', 'order.unheld' => 'processing',
            'order.payment_review' => 'payment_review'];
        return match ($topic) {
            'newsletter.subscribed' => ['status' => 'subscribed'],
            'newsletter.unsubscribed' => ['status' => 'unsubscribed'],
            'wishlist.item_added', 'wishlist.item_removed' => ['product_id' => 42, 'qty' => 1.0],
            'cart.abandoned' => [
                'cart_reference' => '52bd0fdd00be62d4d530e0264b00752b', 'last_activity_at' => '2026-12-25T10:00:00Z',
                'abandoned_at' => '2026-12-25T11:00:00Z', 'items_count' => 2, 'currency' => 'USD',
                'grand_total' => '29.9900',
            ],
            'cart.recovered' => [
                'cart_reference' => '52bd0fdd00be62d4d530e0264b00752b', 'abandoned_at' => '2026-12-25T11:00:00Z',
                'recovered_at' => '2026-12-25T11:15:00Z', 'currency' => 'USD', 'grand_total' => '29.9900',
            ],
            'order.created' => $order,
            'order.status_changed', 'order.state_changed' => $order + [
                'previous_status' => 'pending', 'previous_state' => 'new',
            ],
            'order.status_recorded' => ['entity_id' => 291, 'order_id' => 1042,
                'status' => 'processing', 'visible_on_front' => false, 'customer_notified' => false],
            'order.completed', 'order.canceled', 'order.closed', 'order.held', 'order.unheld', 'order.payment_review'
                => ['state' => $states[$topic], 'status' => $states[$topic],
                    'previous_status' => $previousStates[$topic], 'previous_state' => $previousStates[$topic]] + $order,
            'order.payment_received' => $order + ['previous_total_paid' => '0.00'],
            'order.refund_recorded' => ['total_refunded' => '19.40', 'previous_total_refunded' => '0.00'] + $order,
            'payment.authorized', 'payment.captured', 'payment.refunded', 'payment.voided' => [
                'entity_id' => 103, 'order_id' => 1042, 'payment_id' => 88, 'payment_method' => 'checkmo',
                'transaction_type' => match ($topic) {
                    'payment.authorized' => 'authorization', 'payment.captured' => 'capture',
                    'payment.refunded' => 'refund', default => 'void',
                }, 'is_closed' => $topic === 'payment.voided',
            ],
            'invoice.created', 'invoice.paid' => ['state' => 2, 'previous_state' => null] + $document,
            'invoice.canceled' => ['state' => 3, 'previous_state' => 1] + $document,
            'invoice.state_changed' => ['state' => 2, 'previous_state' => 1] + $document,
            'shipment.created' => ['items' => [[
                'item_id' => 198, 'order_item_id' => 191, 'product_id' => 52, 'sku' => 'DEMO-MUG', 'qty' => 2.0,
                'row_total' => null,
            ]]] + array_diff_key($document, ['currency' => true, 'grand_total' => true]) + ['total_qty' => 2.0],
            'shipment.tracking_added', 'shipment.tracking_deleted' => $track,
            'shipment.tracking_updated' => $track + ['previous_tracking_number' => 'DEMO000000002',
                'previous_carrier_code' => 'dhl'],
            'creditmemo.created', 'creditmemo.refunded' => ['state' => 2, 'previous_state' => null,
                'invoice_id' => 70] + $document,
            'creditmemo.canceled' => ['state' => 3, 'previous_state' => 1, 'invoice_id' => 70] + $document,
            'creditmemo.state_changed' => ['state' => 2, 'previous_state' => 1, 'invoice_id' => 70] + $document,
            'customer.created', 'customer.updated', 'customer.deleted' => $customer,
            'customer.group_changed' => [
                'group_id' => 2,
                'customer_group_id' => 2,
                'previous_group_id' => 1,
            ] + $customer,
            'customer_group.created', 'customer_group.updated', 'customer_group.deleted' =>
                ['entity_id' => 11, 'tax_class_id' => 3],
            'product.created', 'product.updated', 'product.deleted' => $product,
            'product.status_changed', 'product.enabled' => $product + ['previous_status' => 2],
            'product.disabled' => ['status' => 2, 'previous_status' => 1] + $product,
            'product.price_changed' => $product + ['previous_price' => '15.00', 'previous_special_price' => null],
            'product.sku_changed' => $product + ['previous_sku' => 'PREVIOUS-DEMO-MUG'],
            'product.visibility_changed' => $product + ['previous_visibility' => 1],
            'product.mass_updated' => $product + ['attributes' => ['price', 'status']],
            'category.created', 'category.updated', 'category.deleted' => $category,
            'category.moved' => $category + ['previous_parent_id' => 3],
            'category.products_changed' => $category + ['product_ids' => [52, 72]],
            'stock.updated', 'stock.source_updated' => $source,
            'stock.source_deleted' => ['sku' => 'DEMO-MUG', 'source_code' => 'central'],
            'stock.reservation_placed', 'stock.reservation_released' => ['stock_id' => 2, 'sku' => 'DEMO-MUG',
                'quantity_delta' => $topic === 'stock.reservation_placed' ? -2.0 : 2.0,
                'sales_event' => $topic === 'stock.reservation_placed' ? 'order_placed' : 'order_canceled'],
            'stock.salability_updated' => [
                'stock_id' => 2,
                'sku' => 'DEMO-MUG',
                'is_salable' => true,
                'salable_qty' => 26.0,
            ],
            'import.products_saved', 'import.products_deleted' => ['count' => 2, 'products' => [
                ['entity_id' => 52, 'sku' => 'DEMO-MUG'], ['entity_id' => 54, 'sku' => 'DEMO-CUP'],
            ]],
            'import.completed' => ['entity' => 'catalog_product', 'behavior' => 'append', 'row_count' => 120,
                'entity_count' => 114, 'invalid_row_count' => 2, 'error_count' => 2],
            'kramkit.order_export_queued' => ['entity_id' => 17, 'profile_id' => 2, 'revision' => 3,
                'scope' => 'selected', 'selected_order_count' => 21],
            'kramkit.checkout_fields_saved' => ['entity_id' => 1042, 'order_id' => 1042, 'answer_count' => 2],
            'kramkit.vat_decision_recorded' => ['entity_id' => 1042, 'order_id' => 1042,
                'route' => 'union', 'status' => 'valid', 'applied' => true],
            'kramkit.feed_published', 'kramkit.feed_attention' => ['entity_id' => 21, 'profile_id' => 3,
                'status' => $topic === 'kramkit.feed_published' ? 'published' : 'blocked',
                'scanned' => 122, 'eligible' => 118],
            'kramkit.health_scan_recorded' => ['entity_id' => 83, 'origin' => 'cron',
                'critical' => 0, 'warning' => 2, 'unknown' => 1, 'passed' => 18],
        };
    }
}
