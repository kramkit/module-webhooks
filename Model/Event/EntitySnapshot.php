<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Event;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\Group;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\Order\Status\History;

class EntitySnapshot
{
    /**
     * Initialize the helper for order payloads and shared sales metadata.
     *
     * @param OrderSnapshot $orders
     */
    public function __construct(private readonly OrderSnapshot $orders)
    {
    }

    /**
     * Build a webhook snapshot for a supported Magento entity.
     *
     * @param AbstractModel $entity
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public function data(AbstractModel $entity): array
    {
        return ['entity_id' => (int) $entity->getId()] + match (true) {
            $entity instanceof Order => $this->orders->data($entity),
            $entity instanceof Invoice, $entity instanceof Creditmemo, $entity instanceof Shipment =>
                $this->document($entity),
            $entity instanceof Transaction => [
                'order_id' => (int) $entity->getOrderId(),
                'payment_id' => (int) $entity->getPaymentId(),
                'payment_method' => $entity->getOrder() instanceof OrderInterface
                    ? $entity->getOrder()->getPayment()?->getMethod() : null,
                'transaction_type' => (string) $entity->getTxnType(),
                'is_closed' => (bool) $entity->getIsClosed(),
            ],
            $entity instanceof Track => [
                'shipment_id' => (int) $entity->getParentId(),
                'order_id' => (int) $entity->getOrderId(),
                'carrier_code' => (string) $entity->getCarrierCode(),
                'tracking_number' => (string) $entity->getTrackNumber(),
            ],
            $entity instanceof History => [
                'order_id' => (int) $entity->getParentId(),
                'status' => (string) $entity->getStatus(),
                'visible_on_front' => (bool) $entity->getIsVisibleOnFront(),
                'customer_notified' => (bool) $entity->getIsCustomerNotified(),
            ],
            $entity instanceof Customer => [
                'website_id' => (int) $entity->getWebsiteId(),
                'group_id' => (int) $entity->getGroupId(),
                'customer_group_id' => (int) $entity->getGroupId(),
            ],
            $entity instanceof Group => ['tax_class_id' => (int) $entity->getData('tax_class_id')],
            $entity instanceof Product => $this->product($entity),
            $entity instanceof Category => [
                'parent_id' => (int) $entity->getParentId(),
                'is_active' => (bool) $entity->getIsActive(),
                'position' => (int) $entity->getPosition(),
            ],
            default => throw new \InvalidArgumentException('Unsupported webhook model snapshot.'),
        };
    }

    /**
     * Build the product fields using supplied category IDs or looking them up.
     *
     * @param Product $product
     * @param int[]|null $categoryIds
     * @return array<string, mixed>
     */
    public function product(Product $product, ?array $categoryIds = null): array
    {
        $id = (int) $product->getId();
        return [
            'sku' => (string) $product->getData('sku'),
            'type_id' => (string) $product->getTypeId(),
            'status' => (int) $product->getStatus(),
            'visibility' => (int) $product->getVisibility(),
            'price' => $product->getData('price') === null ? null : (string) $product->getData('price'),
            'special_price' => $product->getData('special_price') === null
                ? null
                : (string) $product->getData('special_price'),
            'category_ids' => $categoryIds ?? ($this->orders->categoryIds([$id])[$id] ?? []),
        ];
    }

    /**
     * Build a sales document snapshot with line items and order context.
     *
     * @param Invoice|Creditmemo|Shipment $document
     * @return array<string, mixed>
     */
    private function document(Invoice|Creditmemo|Shipment $document): array
    {
        $order = $document->getOrder();
        $data = [
            'increment_id' => (string) $document->getIncrementId(),
            'order_id' => (int) $document->getOrderId(),
            'items' => array_map(
                static fn (AbstractModel $item): array => [
                    'item_id' => (int) $item->getId(),
                    'order_item_id' => (int) $item->getData('order_item_id'),
                    'product_id' => (int) $item->getData('product_id'),
                    'sku' => (string) $item->getData('sku'),
                    'qty' => (float) $item->getData('qty'),
                    'row_total' => $item->getData('row_total') === null ? null : (string) $item->getData('row_total'),
                ],
                array_values($document->getAllItems())
            ),
        ];
        if ($document instanceof Shipment) {
            return $data + ['total_qty' => (float) $document->getTotalQty()] + $this->orders->context($order);
        }
        if ($document instanceof Creditmemo) {
            $data['invoice_id'] = (int) $document->getInvoiceId() ?: null;
        }
        return $data + [
            'currency' => (string) $document->getOrderCurrencyCode(),
            'grand_total' => (string) $document->getGrandTotal(),
            'state' => (int) $document->getState(),
        ] + $this->orders->context($order);
    }
}
