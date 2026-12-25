<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Validation;

use KramKit\Webhooks\Model\Validation\Snapshot;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class SnapshotTest extends TestCase
{
    public function testCartReadsOnlyAllowlistedValuesAndLeavesInputDataIntact(): void
    {
        $line = $this->line('Échantillon-東京', '1.25');
        $quote = $this->quote([$line]);
        $quote->expects(self::never())->method('getAllShippingAddresses');
        $product = $this->product('CORD-藍');
        $request = new DataObject([
            'qty' => '2.50',
            'options' => ['engraving' => 'Private message'],
            'super_attribute' => ['colour' => 'blue'],
            'form_key' => 'private-token',
        ]);
        $quoteData = $quote->getData();
        $lineData = $line->getData();
        $productData = $product->getData();
        $requestData = $request->getData();

        self::assertSame([
            'currency' => 'EUR',
            'customer_is_guest' => true,
            'customer_group_id' => 0,
            'items' => [['sku' => 'Échantillon-東京', 'qty' => 1.25]],
            'requested_sku' => 'CORD-藍',
            'requested_qty' => 2.5,
        ], (new Snapshot())->cart($quote, $product, $request));
        self::assertSame($quoteData, $quote->getData());
        self::assertSame($lineData, $line->getData());
        self::assertSame($productData, $product->getData());
        self::assertSame($requestData, $request->getData());
    }

    public function testOrderReadsOnlyAllowlistedValuesAndPreservesConfigurableSelection(): void
    {
        $parent = $this->line('SHIRTS', '2.0000', 'configurable');
        $child = $this->line('SHIRT-M', '1.0000');
        $child->setParentItem($parent);
        $deletedChild = $this->line('SHIRT-L', 1);
        $deletedChild->setParentItem($parent)->isDeleted(true);
        $quote = $this->quote([$parent, $this->line('CORD', 1)]);
        $quote->addData([
            'customer_is_guest' => '0',
            'customer_group_id' => '7',
            'grand_total' => '1234567890123456.2300',
        ]);
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods(['getStreet'])
            ->getMock();
        $address->expects(self::never())->method('getStreet');
        $address->setData([
            'country_id' => 'NL',
            'shipping_method' => 'flatrate_flatrate',
            'street' => ['Private street'],
            'postcode' => '1234AB',
            'telephone' => '000-000-000',
        ]);
        $quote->expects(self::once())->method('getAllShippingAddresses')->willReturn([$address]);
        $quoteData = $quote->getData();
        $addressData = $address->getData();
        $parentData = $parent->getData();
        $childData = $child->getData();

        self::assertSame([
            'currency' => 'EUR',
            'customer_is_guest' => false,
            'customer_group_id' => 7,
            'items' => [
                ['sku' => 'SHIRTS', 'qty' => 2.0, 'selected_skus' => ['SHIRT-M']],
                ['sku' => 'CORD', 'qty' => 1.0],
            ],
            'grand_total' => '1234567890123456.2300',
            'shipping_country' => 'NL',
            'shipping_method' => 'flatrate_flatrate',
        ], (new Snapshot())->order($quote));
        self::assertSame($quoteData, $quote->getData());
        self::assertSame($addressData, $address->getData());
        self::assertSame($parentData, $parent->getData());
        self::assertSame($childData, $child->getData());
    }

    public function testFirstCartUsesCurrentStoreCurrencyAndNullRequestDefaultsToOne(): void
    {
        $quote = $this->quote([]);
        $quote->unsetData('quote_currency_code')->unsetData('customer_is_guest')->unsetData('customer_group_id');
        $store = $this->createMock(Store::class);
        $store->expects(self::once())->method('getCurrentCurrencyCode')->willReturn('JPY');
        $quote->expects(self::once())->method('getStore')->willReturn($store);
        $quote->expects(self::never())->method('getAllShippingAddresses');

        self::assertSame([
            'currency' => 'JPY',
            'customer_is_guest' => true,
            'customer_group_id' => 0,
            'items' => [],
            'requested_sku' => 'TOKYO',
            'requested_qty' => 1.0,
        ], (new Snapshot())->cart($quote, $this->product('TOKYO'), null));
    }

    public function testVirtualOrderHasNoShippingFieldsAndRendersAFloatAsDecimal(): void
    {
        $quote = $this->quote([]);
        $quote->addData(['is_virtual' => '1', 'grand_total' => 1.25e-7]);
        $quote->expects(self::never())->method('getAllShippingAddresses');

        $data = (new Snapshot())->order($quote);

        self::assertSame('0.000000125', $data['grand_total']);
        self::assertNull($data['shipping_country']);
        self::assertNull($data['shipping_method']);
    }

    public function testShippingFieldsAreNullWithoutAnExistingAddress(): void
    {
        $quote = $this->quote([]);
        $quote->expects(self::once())->method('getAllShippingAddresses')->willReturn([]);

        $data = (new Snapshot())->order($quote);

        self::assertNull($data['shipping_country']);
        self::assertNull($data['shipping_method']);
    }

    public function testVisibleItemLimitAcceptsExactlyOneHundred(): void
    {
        $quote = $this->quote(array_fill(0, 100, $this->line('CORD', 1)));
        $data = (new Snapshot())->cart($quote, $this->product('MORE'), 3.25);

        self::assertCount(100, $data['items']);
        self::assertSame(3.25, $data['requested_qty']);
    }

    public function testVisibleItemLimitRejectsOverLimitQuotes(): void
    {
        $quote = $this->quote(array_fill(0, 101, $this->line('CORD', 1)));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('100 visible items');
        (new Snapshot())->cart($quote, $this->product('MORE'), null);
    }

    #[DataProvider('invalidRequests')]
    public function testCartRejectsInvalidQuantities(mixed $request): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('quantity');
        (new Snapshot())->cart($this->quote([]), $this->product('CORD'), $request);
    }

    /**
     * Provide invalid or non-finite quantities in Magento's cart request shapes.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidRequests(): array
    {
        return [
            'infinity' => [INF],
            'nan' => [NAN],
            'numeric overflow' => ['1e999'],
            'boolean' => [true],
            'non-positive quantity' => ['0'],
            'array request' => [['qty' => 1]],
            'arbitrary object value' => [new DataObject(['qty' => new \stdClass()])],
        ];
    }

    public function testCartRejectsSkuOverflow(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('SKU');
        (new Snapshot())->cart($this->quote([]), $this->product(str_repeat('É', 256)), 1);
    }

    public function testOrderRejectsMissingPreexistingTotals(): void
    {
        $quote = $this->quote([]);
        $quote->unsetData('grand_total');
        $quote->expects(self::never())->method('getAllShippingAddresses');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('grand total');
        (new Snapshot())->order($quote);
    }

    public function testOrderRejectsConfigurableItemWithoutItsSelection(): void
    {
        $quote = $this->quote([$this->line('SHIRTS', 1, 'configurable')]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('missing a selected SKU');
        (new Snapshot())->order($quote);
    }

    /**
     * Stub collection operations and detect reads that would load or create unnecessary quote data.
     *
     * @param Item[] $items
     * @return Quote&MockObject
     */
    private function quote(array $items): Quote&MockObject
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods([
            'getAllVisibleItems',
            'getAllShippingAddresses',
            'getStore',
            'getCustomer',
            'getBillingAddress',
            'getShippingAddress',
            'collectTotals',
        ])->getMock();
        $quote->expects(self::once())->method('getAllVisibleItems')->willReturn($items);
        foreach (['getCustomer', 'getBillingAddress', 'getShippingAddress', 'collectTotals'] as $method) {
            $quote->expects(self::never())->method($method);
        }
        $quote->setData([
            'quote_currency_code' => 'EUR',
            'customer_is_guest' => '1',
            'customer_group_id' => '0',
            'grand_total' => '0.0000',
            'customer_email' => 'private@example.test',
            'customer_firstname' => 'Private',
            'entity_id' => 123,
            'reserved_order_id' => '000000034',
        ]);
        return $quote;
    }

    /**
     * Provide a model with real data access and detect an option-derived SKU lookup.
     *
     * @param string $sku
     * @return Product
     */
    private function product(string $sku): Product
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['getSku'])
            ->getMock();
        $product->expects(self::never())->method('getSku');
        $product->setData(['sku' => $sku, 'name' => 'Private product data']);
        return $product;
    }

    /**
     * Provide an attached product and detect a quote item's side-effectful product getter.
     *
     * @param string $sku
     * @param int|string $quantity
     * @param string $type
     * @return Item
     */
    private function line(string $sku, int|string $quantity, string $type = 'simple'): Item
    {
        $item = $this->getMockBuilder(Item::class)->disableOriginalConstructor()->onlyMethods(['getProduct'])
            ->getMock();
        $item->expects(self::never())->method('getProduct');
        $item->setData([
            'product' => $this->product($sku),
            'product_type' => $type,
            'sku' => 'option-derived-sku',
            'qty' => $quantity,
            'custom_options' => ['private'],
        ]);
        return $item;
    }
}
