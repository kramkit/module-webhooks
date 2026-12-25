<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Event;

use KramKit\Webhooks\Model\Event\Catalog;
use KramKit\Webhooks\Model\Event\CustomPublisher;
use KramKit\Webhooks\Model\Event\EntitySnapshot;
use KramKit\Webhooks\Model\Event\EntityTopics;
use KramKit\Webhooks\Model\Event\OrderSnapshot;
use KramKit\Webhooks\Model\Event\OutboxCapture;
use KramKit\Webhooks\Model\Publisher;
use KramKit\Webhooks\Observer\EntitySave;
use KramKit\Webhooks\Plugin\CaptureReservations;
use KramKit\Webhooks\Plugin\CaptureSourceItems;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Customer;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Module\Manager;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryReservationsApi\Model\ReservationInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

// Partial Magento models preserve real getters while bypassing their application-wide constructors.
#[AllowMockObjectsWithoutExpectations]
class CaptureTest extends TestCase
{
    /**
     * @var AdapterInterface Database adapter used by the capture transaction.
     */
    private AdapterInterface $db;

    /**
     * @var ResourceConnection Resource connection used by the test storage.
     */
    private ResourceConnection $resources;

    protected function setUp(): void
    {
        $this->db = $this->createMock(AdapterInterface::class);
        $this->resources = $this->createStub(ResourceConnection::class);
        $this->resources->method('getConnection')->willReturn($this->db);
        $this->resources->method('getTableName')->willReturnArgument(0);
    }

    public function testOrderSnapshotIsAllowlistedAndPublishedBeforeReturningFromSave(): void
    {
        $queries = $this->select();
        $this->db->expects(self::once())->method('select')->willReturn($queries);
        $this->db->expects(self::once())->method('fetchAll')->with($queries)
            ->willReturn([['product_id' => '52', 'category_id' => '18']]);
        $publisher = $this->publisher(['order.created']);
        $publisher->expects(self::once())->method('publish')->with(
            'order.created',
            3,
            self::callback(static function (array $data): bool {
                self::assertSame(42, $data['entity_id']);
                self::assertSame('000000042', $data['increment_id']);
                self::assertSame('38.8000', $data['grand_total']);
                self::assertSame('NL', $data['country_id']);
                self::assertSame('checkmo', $data['payment_method']);
                self::assertSame('flatrate_flatrate', $data['shipping_method']);
                self::assertSame('Échantillon-東京', $data['items'][0]['sku']);
                self::assertSame([18], $data['items'][0]['category_ids']);
                self::assertArrayNotHasKey('customer_email', $data);
                self::assertArrayNotHasKey('billing_address', $data);
                self::assertArrayNotHasKey('card_number', $data);
                self::assertArrayNotHasKey('name', $data['items'][0]);
                return true;
            })
        );
        $entity = $this->entity(Order::class, [
            'store_id' => 3, 'increment_id' => '000000042', 'status' => 'processing',
            'grand_total' => '38.8000', 'order_currency_code' => 'EUR', 'customer_email' => 'hidden@example.test',
            'shipping_method' => 'flatrate_flatrate',
        ], ['getItems', 'getShippingAddress', 'getPayment']);
        $line = $this->createStub(OrderItemInterface::class);
        $line->method('getSku')->willReturn('Échantillon-東京');
        $line->method('getProductId')->willReturn(52);
        $address = $this->createStub(OrderAddressInterface::class);
        $address->method('getCountryId')->willReturn('NL');
        $payment = $this->createStub(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn('checkmo');
        $entity->method('getItems')->willReturn([$line]);
        $entity->method('getShippingAddress')->willReturn($address);
        $entity->method('getPayment')->willReturn($payment);

        $observer = $this->observer($publisher);
        $this->dispatch($observer, $entity, 'sales_order_save_before');
        $entity->setId(42);
        $this->dispatch($observer, $entity, 'sales_order_save_after');
        $this->dispatch($observer, $entity, 'sales_order_save_after');
    }

    public function testOutboxFailurePropagatesToMagentoSave(): void
    {
        $publisher = $this->publisher(['product.created']);
        $publisher->expects(self::once())->method('publish')
            ->willThrowException(new \RuntimeException('Outbox unavailable'));
        $select = $this->select();
        $this->db->method('select')->willReturn($select);
        $this->db->method('fetchAll')->willReturn([]);

        $observer = $this->observer($publisher);
        $product = $this->entity(Product::class, ['store_id' => 0, 'sku' => 'DEMO-MUG', 'status' => 1]);
        $this->dispatch($observer, $product, 'catalog_product_save_before');
        $product->setId(52);
        $this->expectExceptionMessage('Outbox unavailable');
        $this->dispatch($observer, $product, 'catalog_product_save_after');
    }

    public function testUnsubscribedProductDoesNotLoadCategoryIdsOrWrite(): void
    {
        $this->db->expects(self::never())->method('select');
        $publisher = $this->publisher([]);
        $publisher->expects(self::never())->method('publish');
        $observer = $this->observer($publisher);
        $product = $this->entity(Product::class, ['store_id' => 0, 'sku' => 'DEMO-MUG', 'status' => 1]);
        $this->dispatch($observer, $product, 'catalog_product_save_before');
        $product->setId(52);
        $this->dispatch($observer, $product, 'catalog_product_save_after');
    }

    public function testProductTransitionsUsePreviousValuesAndSkipNumericFormattingChanges(): void
    {
        $product = $this->entity(Product::class, [
            'entity_id' => 52, 'sku' => 'NEW', 'status' => '2', 'visibility' => 1, 'price' => '16.0000',
        ]);
        $changes = (new EntityTopics())->resolve($product, false, [
            'sku' => 'OLD', 'status' => 1, 'visibility' => 4, 'price' => '16',
        ]);
        self::assertSame([
            'product.updated' => [],
            'product.status_changed' => ['previous_status' => 1],
            'product.disabled' => ['previous_status' => 1],
            'product.sku_changed' => ['previous_sku' => 'OLD'],
            'product.visibility_changed' => ['previous_visibility' => 4],
        ], $changes);
    }

    public function testOrderStateAndPaymentSignalsAreSeparateAndRequireAnIncrease(): void
    {
        $order = $this->entity(Order::class, [
            'entity_id' => 42, 'state' => 'complete', 'status' => 'ready_for_reconciliation',
            'total_paid' => '25.0000', 'total_refunded' => '19.4000',
        ]);
        $events = (new EntityTopics())->resolve($order, false, [
            'state' => 'processing', 'status' => 'processing', 'total_paid' => '25', 'total_refunded' => null,
        ]);
        self::assertSame([
            'order.status_changed', 'order.state_changed', 'order.completed', 'order.refund_recorded',
        ], array_keys($events));
    }

    public function testAdminCustomerUsesTheWebsiteDefaultStore(): void
    {
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getDefaultGroupId')->willReturn(4);
        $group = $this->createStub(GroupInterface::class);
        $group->method('getDefaultStoreId')->willReturn(5);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getWebsite')->with(2)->willReturn($website);
        $stores->expects(self::once())->method('getGroup')->with('4')->willReturn($group);

        $publisher = $this->publisher(['customer.created']);
        $publisher->expects(self::once())->method('publish')->with('customer.created', 5, [
            'entity_id' => 11, 'website_id' => 2, 'group_id' => 1, 'customer_group_id' => 1,
        ]);
        $observer = $this->observer($publisher, $stores);
        $customer = $this->entity(Customer::class, [
            'store_id' => 0, 'website_id' => 2, 'group_id' => 1, 'email' => 'hidden@example.test',
        ]);
        $this->dispatch($observer, $customer, 'customer_save_before');
        $customer->setId(11);
        $this->dispatch($observer, $customer, 'customer_save_after');
    }

    public function testMsiSnapshotsUseLastStatePerSourceAndSkuInNativeTransaction(): void
    {
        $this->db->expects(self::once())->method('getTransactionLevel')->willReturn(1);
        $this->db->expects(self::never())->method('beginTransaction');
        $this->db->expects(self::never())->method('commit');
        $items = [];
        foreach ([['default', 2.5, 1], ['default', 0.0, 0], ['north', 6.25, 1]] as [$source, $quantity, $status]) {
            $item = $this->createStub(SourceItemInterface::class);
            $item->method('getSourceCode')->willReturn($source);
            $item->method('getSku')->willReturn('2026');
            $item->method('getQuantity')->willReturn($quantity);
            $item->method('getStatus')->willReturn($status);
            $items[] = $item;
        }
        $publisher = $this->publisher(['stock.updated', 'stock.source_updated']);
        $seen = [];
        $publisher->expects(self::exactly(2))->method('publishBatch')->willReturnCallback(
            static function (string $topic, int $store, array $batch) use (&$seen): void {
                self::assertSame(['native-write'], $seen);
                self::assertSame(0, $store);
                self::assertContains($topic, ['stock.updated', 'stock.source_updated']);
                self::assertSame([
                    ['sku' => '2026', 'source_code' => 'default', 'qty' => 0.0, 'status' => 0],
                    ['sku' => '2026', 'source_code' => 'north', 'qty' => 6.25, 'status' => 1],
                ], $batch);
            }
        );
        $plugin = new CaptureSourceItems(new OutboxCapture($publisher, $this->resources));
        $plugin->aroundExecute(new \stdClass(), static function () use (&$seen): void {
            $seen[] = 'native-write';
        }, $items);
    }

    public function testMsiWriteRollsBackWhenOutboxCannotPersist(): void
    {
        $this->db->method('getTransactionLevel')->willReturn(0);
        $this->db->expects(self::once())->method('beginTransaction');
        $this->db->expects(self::once())->method('rollBack');
        $this->db->expects(self::never())->method('commit');
        $item = $this->createStub(SourceItemInterface::class);
        $item->method('getSourceCode')->willReturn('default');
        $item->method('getSku')->willReturn('DEMO-MUG');
        $publisher = $this->publisher(['stock.updated']);
        $publisher->expects(self::once())->method('publishBatch')
            ->willThrowException(new \RuntimeException('Outbox unavailable'));
        $this->expectExceptionMessage('Outbox unavailable');
        (new CaptureSourceItems(new OutboxCapture($publisher, $this->resources)))->aroundExecute(
            new \stdClass(),
            static function (): void {
            },
            [$item]
        );
    }

    public function testReservationsExposeDeltasWithoutMetadata(): void
    {
        $this->db->method('getTransactionLevel')->willReturn(1);
        $publisher = $this->publisher(['stock.reservation_placed']);
        $publisher->expects(self::once())->method('publishBatch')->with('stock.reservation_placed', 0, [[
            'stock_id' => 2, 'sku' => 'DEMO-MUG', 'quantity_delta' => -1.5, 'sales_event' => 'order_placed',
        ]]);
        $reservation = $this->createStub(ReservationInterface::class);
        $reservation->method('getStockId')->willReturn(2);
        $reservation->method('getSku')->willReturn('DEMO-MUG');
        $reservation->method('getQuantity')->willReturn(-1.5);
        $reservation->method('getMetadata')->willReturn('{"event_type":"order_placed","email":"hidden@example.test"}');
        (new CaptureReservations(new OutboxCapture($publisher, $this->resources)))->aroundExecute(
            new \stdClass(),
            static function (): void {
            },
            [$reservation]
        );
    }

    public function testEveryBuiltInTopicHasAnEncodableSyntheticSnapshot(): void
    {
        $catalog = new Catalog();
        self::assertGreaterThanOrEqual(40, count($catalog->topics()));
        foreach ($catalog->topics() as $topic => $label) {
            self::assertNotSame('', $label);
            self::assertNotEmpty($catalog->sample($topic));
            self::assertIsString(json_encode($catalog->sample($topic), JSON_THROW_ON_ERROR));
        }
    }

    public function testCustomXmlSampleKeepsNumbersAndBooleans(): void
    {
        $catalog = new Catalog(['erp.shipped' => [
            'label' => 'ERP package sent', 'sample' => '{"entity_id":42,"ready":true,"lines":[{"qty":1.25}]}',
        ]]);
        $data = ['entity_id' => 42, 'ready' => true, 'lines' => [['qty' => 1.25]]];
        self::assertSame($data, $catalog->sample('erp.shipped'));
        $catalog->validateCustomData('erp.shipped', $data);
        $this->expectException(\InvalidArgumentException::class);
        $catalog->validateCustomData('erp.shipped', ['entity_id' => '42']);
    }

    public function testCustomPublisherEnforcesNestedAllowlistAndKeepsDeclaredFields(): void
    {
        $catalog = new Catalog(['erp.fulfilled' => [
            'label' => 'ERP order fulfilled',
            'sample' => ['order_id' => 42, 'packages' => [['sku' => 'DEMO-MUG', 'qty' => 2]]],
        ]]);
        $publisher = $this->publisher(['erp.fulfilled']);
        $publisher->expects(self::once())->method('publish')->with('erp.fulfilled', 4, [
            'order_id' => 42, 'packages' => [['sku' => 'Échantillon-東京']],
        ]);
        $publisher = new CustomPublisher($catalog, $publisher);
        $publisher->publish('erp.fulfilled', 4, [
            'order_id' => 42, 'packages' => [['sku' => 'Échantillon-東京']],
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $publisher->publish('erp.fulfilled', 4, [
            'order_id' => 42, 'packages' => [['sku' => 'DEMO-MUG', 'note' => 'unexpected']],
        ]);
    }

    private function publisher(array $topics): Publisher
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->method('hasSubscribers')->willReturnCallback(
            static fn (array $candidates): bool => (bool) array_intersect($candidates, $topics)
        );
        return $publisher;
    }

    private function observer(Publisher $publisher, ?StoreManagerInterface $stores = null): EntitySave
    {
        return new EntitySave(
            new OutboxCapture($publisher, $this->resources),
            new EntityTopics(),
            new EntitySnapshot(new OrderSnapshot($this->resources)),
            $this->resources,
            $stores ?? $this->createStub(StoreManagerInterface::class),
            $this->createStub(Manager::class)
        );
    }

    private function entity(string $class, array $data, array $methods = []): AbstractModel
    {
        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn($this->db);
        $entity = $this->getMockBuilder($class)->disableOriginalConstructor()
            ->onlyMethods(['getResource', ...$methods])->getMock();
        $entity->method('getResource')->willReturn($resource);
        $entity->setIdFieldName('entity_id');
        $entity->setData($data);
        return $entity;
    }

    private function dispatch(EntitySave $observer, AbstractModel $entity, string $name): void
    {
        $event = new Event(['data_object' => $entity]);
        $event->setName($name);
        $observer->execute(new Observer(['event' => $event]));
    }

    private function select(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        return $select;
    }
}
