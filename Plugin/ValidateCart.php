<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Validation\Gate;
use KramKit\Webhooks\Model\Validation\Rules;
use KramKit\Webhooks\Model\Validation\Snapshot;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;

class ValidateCart
{
    /**
     * Initialize cart checks.
     *
     * @param Gate $gate
     * @param Snapshot $snapshot
     */
    public function __construct(private readonly Gate $gate, private readonly Snapshot $snapshot)
    {
    }

    /**
     * Validate before product preparation can modify an existing quote item.
     *
     * @param Quote $subject
     * @param Product $product
     * @param mixed $request
     * @param mixed $options
     * @return array|null
     */
    public function beforeAddProduct(
        Quote $subject,
        Product $product,
        mixed $request = null,
        mixed ...$options
    ): ?array {
        $sku = $product->getData('sku');
        $changes = $this->gate->check(
            Rules::CART,
            (int)$subject->getStoreId(),
            fn () => $this->snapshot->cart($subject, $product, $request),
            is_string($sku) ? $sku : null,
            in_array($product->getData('type_id'), ['simple', 'virtual', 'configurable', 'downloadable'], true)
                && !($request instanceof DataObject && $request->getData('reset_count'))
        );
        if (!isset($changes['requested_qty'])) {
            return null;
        }
        $quantity = $changes['requested_qty'];
        if ($request instanceof DataObject) {
            $request = clone $request;
            $request->setData('qty', $quantity);
        } else {
            $request = $quantity;
        }
        return [$product, $request, ...$options];
    }
}
