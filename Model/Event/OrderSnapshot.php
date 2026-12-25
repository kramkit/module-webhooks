<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Event;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Model\Order;

class OrderSnapshot
{
    /**
     * Initialize the catalog database connection used for line-item categories.
     *
     * @param ResourceConnection $resources
     */
    public function __construct(private readonly ResourceConnection $resources)
    {
    }

    /**
     * Build the order snapshot with financial totals, line items and order context.
     *
     * @param OrderInterface $order
     * @return array<string, mixed>
     */
    public function data(OrderInterface $order): array
    {
        $items = array_values(array_filter(
            (array)$order->getItems(),
            static fn (mixed $item): bool => $item instanceof OrderItemInterface
        ));
        $categories = $this->categoryIds(array_map(
            static fn (OrderItemInterface $item): int => (int) $item->getProductId(),
            $items
        ));
        $route = $order instanceof Order ? $order->getData('kramkit_fulfillment_route') : null;
        return [
            'entity_id' => (int) $order->getEntityId(),
            'increment_id' => (string) $order->getIncrementId(),
            'status' => (string) $order->getStatus(),
            'state' => (string) $order->getState(),
            'currency' => (string) $order->getOrderCurrencyCode(),
            'grand_total' => (string) $order->getGrandTotal(),
            'customer_id' => $order->getCustomerId() === null ? null : (int) $order->getCustomerId(),
            'total_paid' => $order->getTotalPaid() === null ? null : (string) $order->getTotalPaid(),
            'total_refunded' => $order->getTotalRefunded() === null ? null : (string) $order->getTotalRefunded(),
            'items' => array_map(
                static fn (OrderItemInterface $item): array => [
                    'item_id' => (int) $item->getItemId(),
                    'parent_item_id' => (int) $item->getParentItemId() ?: null,
                    'product_id' => (int) $item->getProductId(),
                    'sku' => (string) $item->getSku(),
                    'product_type' => (string) $item->getProductType(),
                    'qty' => (float) $item->getQtyOrdered(),
                    'qty_invoiced' => (float) $item->getQtyInvoiced(),
                    'qty_shipped' => (float) $item->getQtyShipped(),
                    'qty_refunded' => (float) $item->getQtyRefunded(),
                    'qty_canceled' => (float) $item->getQtyCanceled(),
                    'row_total' => (string) $item->getRowTotal(),
                    'category_ids' => $categories[(int) $item->getProductId()] ?? [],
                ],
                $items
            ),
        ] + $this->context($order) + ($route !== null ? ['fulfillment_route' => $route] : []);
    }

    /**
     * Extract customer group, payment method, shipping method and country.
     *
     * @param OrderInterface $order
     * @return array<string, mixed>
     */
    public function context(OrderInterface $order): array
    {
        $payment = $order->getPayment();
        if ($order instanceof Order) {
            $address = $order->getShippingAddress();
            $method = $order->getShippingMethod();
        } else {
            $assignments = $order->getExtensionAttributes()?->getShippingAssignments() ?? [];
            $shipping = reset($assignments);
            $address = $shipping ? $shipping->getShipping()->getAddress() : null;
            $method = $shipping ? $shipping->getShipping()->getMethod() : null;
        }
        if (!$address instanceof OrderAddressInterface) {
            $address = $order->getBillingAddress();
        }
        $country = $address instanceof OrderAddressInterface ? $address->getCountryId() : null;
        return [
            'customer_group_id' => (int) $order->getCustomerGroupId(),
            'payment_method' => $payment instanceof OrderPaymentInterface ? $payment->getMethod() : null,
            'shipping_method' => $method ?: null,
            'country_id' => is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) ? $country : null,
        ];
    }

    /**
     * Load category IDs for the supplied products in ascending category order.
     *
     * @param int[] $productIds
     * @return array<int, list<int>>
     */
    public function categoryIds(array $productIds): array
    {
        $ids = array_unique(array_filter($productIds, static fn (int $id): bool => $id > 0));
        if (!$ids) {
            return [];
        }
        $db = $this->resources->getConnection();
        $result = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $select = $db->select()->from($this->resources->getTableName('catalog_category_product'), [
                'product_id', 'category_id',
            ])->where('product_id IN (?)', $chunk)->order('category_id');
            foreach ($db->fetchAll($select) as $row) {
                $result[(int) $row['product_id']][] = (int) $row['category_id'];
            }
        }
        return $result;
    }
}
