<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Validation;

use Magento\Catalog\Model\Product;
use Magento\Directory\Model\Currency;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use UnexpectedValueException;

class Snapshot
{
    private const MAX_ITEMS = 100;

    /**
     * Snapshot the visible cart before the product request is applied.
     *
     * @param Quote $quote
     * @param Product $product
     * @param mixed $request
     * @return array<string, mixed>
     */
    public function cart(Quote $quote, Product $product, mixed $request): array
    {
        $requestedQuantity = $request instanceof DataObject ? $request->getData('qty') : $request;
        return $this->context($quote, false) + [
            'requested_sku' => $this->sku($product->getData('sku')),
            'requested_qty' => $this->quantity($requestedQuantity ?? 1),
        ];
    }

    /**
     * Snapshot the visible quote, selected configurable SKUs, and existing checkout totals.
     *
     * @param Quote $quote
     * @return array<string, mixed>
     */
    public function order(Quote $quote): array
    {
        return $this->context($quote, true) + [
            'grand_total' => $this->amount($quote->getData('grand_total')),
        ] + $this->shipping($quote);
    }

    /**
     * Read the fields common to both validation actions.
     *
     * @param Quote $quote
     * @param bool $order
     * @return array<string, mixed>
     */
    private function context(Quote $quote, bool $order): array
    {
        $currency = $quote->getData('quote_currency_code');
        if ($currency === null && !$order) {
            $forced = $quote->getData('forced_currency');
            $currency = $forced instanceof Currency ? $forced->getCode() : $quote->getStore()->getCurrentCurrencyCode();
        }

        $guest = $this->flag($quote->getCustomerIsGuest() ?? !$quote->getData('customer_id'));
        $group = $quote->getData('customer_group_id') ?? $quote->getCustomerGroupId();
        if ((!is_int($group) && !is_string($group))
            || preg_match('/\A[0-9]{1,10}\z/', (string) $group) !== 1
            || (int) $group > 4294967295
        ) {
            throw new UnexpectedValueException('The quote customer group is invalid.');
        }

        return [
            'currency' => $this->code($currency, '/\A[A-Z]{3}\z/', 'currency'),
            'customer_is_guest' => $guest,
            'customer_group_id' => (int) $group,
            'items' => $this->items($quote, $order),
        ];
    }

    /**
     * Read visible lines in quote order and keep configurable selections nested.
     *
     * @param Quote $quote
     * @param bool $order
     * @return list<array<string, mixed>>
     */
    private function items(Quote $quote, bool $order): array
    {
        $visible = $quote->getAllVisibleItems();
        if (count($visible) > self::MAX_ITEMS) {
            throw new UnexpectedValueException('The quote exceeds the validation limit of 100 visible items.');
        }

        $items = [];
        $selectedCount = 0;
        foreach ($visible as $item) {
            if (!$item instanceof Item) {
                throw new UnexpectedValueException('The quote contains an invalid item.');
            }

            $configurable = $order && $item->getRealProductType() === 'configurable';
            $line = ['sku' => $this->itemSku($item, $configurable), 'qty' => $this->quantity($item->getQty())];
            if ($configurable) {
                $line['selected_skus'] = $this->selectedSkus($item);
                $selectedCount += count($line['selected_skus']);
                if ($selectedCount > self::MAX_ITEMS) {
                    throw new UnexpectedValueException('The quote exceeds the validation limit of 100 selected SKUs.');
                }
            }
            $items[] = $line;
        }

        return $items;
    }

    /**
     * Read catalog SKU data without loading or reconfiguring an item's product.
     *
     * @param Item $item
     * @param bool $catalogRequired
     * @return string
     */
    private function itemSku(Item $item, bool $catalogRequired = false): string
    {
        $product = $item->getData('product');
        $sku = $product instanceof Product ? $product->getData('sku') : ($catalogRequired ? null : $item->getSku());
        return $this->sku($sku);
    }

    /**
     * Read the SKU of each active child already attached to a configurable item.
     *
     * @param Item $item
     * @return list<string>
     */
    private function selectedSkus(Item $item): array
    {
        $children = $item->getChildren();
        if (!is_array($children) || count($children) > self::MAX_ITEMS) {
            throw new UnexpectedValueException('The configurable quote item has invalid selections.');
        }

        $selected = [];
        foreach ($children as $child) {
            if (!$child instanceof Item) {
                throw new UnexpectedValueException('The configurable quote item contains an invalid selection.');
            }
            if (!$child->isDeleted()) {
                $selected[] = $this->itemSku($child);
            }
        }
        if ($selected === []) {
            throw new UnexpectedValueException('The configurable quote item is missing a selected SKU.');
        }

        return $selected;
    }

    /**
     * Read the country and method from a single existing shipping address.
     *
     * @param Quote $quote
     * @return array{shipping_country: ?string, shipping_method: ?string}
     */
    private function shipping(Quote $quote): array
    {
        $addresses = $this->flag($quote->getData('is_virtual') ?? false) ? [] : $quote->getAllShippingAddresses();
        if (count($addresses) > 1) {
            throw new UnexpectedValueException('The quote has more than one shipping address.');
        }
        $address = reset($addresses);
        if ($address !== false && !$address instanceof Address) {
            throw new UnexpectedValueException('The quote contains an invalid shipping address.');
        }
        $country = $address ? $address->getCountryId() : null;
        $method = $address ? $address->getShippingMethod() : null;

        return [
            'shipping_country' => $country === null || $country === ''
                ? null : $this->code($country, '/\A[A-Z]{2}\z/', 'shipping country'),
            'shipping_method' => $method === null || $method === ''
                ? null : $this->code($method, '/\A[A-Za-z0-9_.-]{1,120}\z/', 'shipping method'),
        ];
    }

    /**
     * Validate a Magento boolean field without coercing arbitrary data.
     *
     * @param mixed $value
     * @return bool
     */
    private function flag(mixed $value): bool
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => throw new UnexpectedValueException('A quote flag is invalid.'),
        };
    }

    /**
     * Validate a short, standardized quote or shipping code.
     *
     * @param mixed $value
     * @param string $pattern
     * @param string $field
     * @return string
     */
    private function code(mixed $value, string $pattern, string $field): string
    {
        if (!is_string($value) || strlen($value) > 120 || preg_match($pattern, $value) !== 1) {
            throw new UnexpectedValueException('The quote ' . $field . ' is invalid.');
        }
        return $value;
    }

    /**
     * Preserve valid Unicode SKU data up to the quote SKU column limit.
     *
     * @param mixed $value
     * @return string
     */
    private function sku(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 1020 || preg_match('/\A[^\p{Cc}]{1,255}\z/u', $value) !== 1
            || preg_match('/\S/u', $value) !== 1
        ) {
            throw new UnexpectedValueException('A product SKU is missing, invalid, or too long.');
        }
        return $value;
    }

    /**
     * Return a positive, finite quantity as a JSON number.
     *
     * @param mixed $value
     * @return float
     */
    private function quantity(mixed $value): float
    {
        if ((is_string($value) && strlen($value) > 64) || !is_numeric($value)) {
            throw new UnexpectedValueException('A validation quantity is invalid.');
        }
        $quantity = (float) $value;
        if (!is_finite($quantity) || $quantity <= 0.0) {
            throw new UnexpectedValueException('A validation quantity is invalid.');
        }
        return $quantity;
    }

    /**
     * Preserve decimal strings and render numeric totals as non-exponent decimal strings.
     *
     * @param mixed $value
     * @return string
     */
    private function amount(mixed $value): string
    {
        if (is_float($value) && is_finite($value)) {
            return $this->plainDecimal((string) json_encode($value, JSON_THROW_ON_ERROR));
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_string($value) || strlen($value) > 64 || preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', $value) !== 1) {
            throw new UnexpectedValueException('The quote grand total is missing or invalid.');
        }
        return $value;
    }

    /**
     * Expand a scientific-notation value emitted for an in-memory floating-point total.
     *
     * @param string $value
     * @return string
     */
    private function plainDecimal(string $value): string
    {
        if (preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?[eE]([+-]?[0-9]+)\z/', $value, $parts) !== 1) {
            return $value;
        }

        [, $sign, $whole, $fraction, $exponent] = $parts;
        $digits = $whole . $fraction;
        $point = strlen($whole) + (int) $exponent;
        if ($point <= 0) {
            return $sign . '0.' . str_repeat('0', -$point) . $digits;
        }
        if ($point >= strlen($digits)) {
            return $sign . str_pad($digits, $point, '0');
        }
        return $sign . substr($digits, 0, $point) . '.' . substr($digits, $point);
    }
}
