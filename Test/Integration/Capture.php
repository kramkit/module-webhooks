<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Recovery;
use KramKit\Webhooks\Model\Storage;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Module\Manager;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\Sales\Api\Data\ShipmentExtensionFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\ShipmentFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Invoice as InvoiceResource;
use Magento\Sales\Model\ResourceModel\Order\Shipment as ShipmentResource;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run this fixture from a disposable Magento root with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$storage = $om->get(Storage::class);
$db = $storage->db();
$orderResource = $om->get(OrderResource::class);
if (!$store || $db->getTransactionLevel() !== 0 || $db !== $orderResource->getConnection()
    || (int) $db->fetchOne($db->select()->from($storage->endpoints, 'COUNT(*)')) !== 0
) {
    throw new RuntimeException('Use a disposable Magento store with a storefront, a shared database and no endpoints.');
}
$storeId = (int) $store->getId();
$management = $om->get(Management::class);
$encryptor = $om->get(EncryptorInterface::class);
$resources = $om->get(ResourceConnection::class);
$salesOrders = $resources->getTableName('sales_order');
$token = bin2hex(random_bytes(10));
$name = 'Capture fixture ' . $token;
$sku = 'capture-' . $token;
$committedIncrement = 'capture-c-' . $token;
$endpointId = 0;
$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$createEndpoint = static fn (): int => $management->save([
    'name' => $name,
    'store_id' => 0,
    'topics' => ['order.created', 'invoice.created', 'shipment.created', 'customer.created', 'product.created',
        'stock.source_updated', 'stock.reservation_placed', 'stock.reservation_released', 'product.mass_updated',
    ],
    'enabled' => 1,
    'url' => 'https://' . $token . '.example.org/capture',
    'secret' => bin2hex(random_bytes(32)),
    'settings' => ['auto_reconcile' => 1, 'alert' => 0],
]);
$deliveries = static function (string $topic, int $sourceId) use ($db, $storage, &$endpointId): array {
    return $db->fetchAll($db->select()->from($storage->deliveries)
        ->where('endpoint_id = ?', $endpointId)->where('topic = ?', $topic)->where('source_id = ?', $sourceId));
};
$onlyDelivery = static function (string $topic, int $sourceId) use ($deliveries, $check): array {
    $rows = $deliveries($topic, $sourceId);
    $check($sourceId > 0 && count($rows) === 1, 'one outbox row for ' . $topic);
    $row = $rows[0];
    $check($row['creation_key'] === $topic . ':' . $sourceId && $row['status'] === 'pending'
        && (int) $row['attempts'] === 0 && (int) $row['synthetic'] === 0, 'native pending delivery for ' . $topic);
    return $row;
};
$payload = static fn (array $row): array => json_decode(
    $encryptor->decrypt($row['payload']),
    true,
    32,
    JSON_THROW_ON_ERROR
);
$findOrder = static fn (string $increment): int => (int) $db->fetchOne(
    $db->select()->from($salesOrders, 'entity_id')
        ->where('increment_id = ?', $increment)->where('store_id = ?', $storeId)
);
$savedEntity = static fn (string $table, int $id): bool => (bool) $db->fetchOne(
    $db->select()->from($resources->getTableName($table), 'entity_id')->where('entity_id = ?', $id)
);
$makeOrder = static function (string $increment, ?Product $product = null) use ($om, $storeId, $sku, $token): Order {
    $virtual = $product === null;
    $amount = 15;
    $addressData = [
        'firstname' => 'Fixture', 'lastname' => 'Customer', 'street' => '10 Example Avenue',
        'city' => 'Example City', 'postcode' => '10001', 'region' => 'New York', 'region_id' => 43,
        'country_id' => 'US', 'telephone' => '2125550100', 'email' => $token . '@example.invalid',
    ];
    $billing = $om->create(Address::class, ['data' => $addressData])->setAddressType(Address::TYPE_BILLING);
    $payment = $om->create(Payment::class)->setMethod('checkmo');
    $item = $om->create(Item::class)
        ->setSku($product?->getSku() ?? $sku . '-virtual')->setName('Fixture item')
        ->setProductType($virtual ? 'virtual' : 'simple')->setIsVirtual($virtual)
        ->setQtyOrdered(1)->setPrice($amount)->setBasePrice($amount)->setRowTotal($amount)->setBaseRowTotal($amount);
    if ($product) {
        $item->setProduct($product)->setProductId($product->getId());
    }

    $order = $om->create(Order::class)
        ->setIncrementId($increment)->setStoreId($storeId)->setIsVirtual($virtual)
        ->setState(Order::STATE_PROCESSING)->setStatus('processing')->setCreatedAt(gmdate('Y-m-d H:i:s'))
        ->setCustomerIsGuest(true)->setCustomerGroupId(0)->setCustomerEmail($addressData['email'])
        ->setCustomerFirstname($addressData['firstname'])->setCustomerLastname($addressData['lastname'])
        ->setOrderCurrencyCode('USD')->setBaseCurrencyCode('USD')->setStoreCurrencyCode('USD')
        ->setSubtotal($amount)->setBaseSubtotal($amount)->setGrandTotal($amount)->setBaseGrandTotal($amount);
    $order->setBillingAddress($billing);
    $order->setPayment($payment);
    $order->addItem($item);
    if (!$virtual) {
        $shipping = $om->create(Address::class, ['data' => $addressData])->setAddressType(Address::TYPE_SHIPPING);
        $order->setShippingAddress($shipping)
            ->setShippingMethod('flatrate_flatrate')->setShippingDescription('Fixture shipping');
    }
    return $order;
};

try {
    $orderResource->beginTransaction();
    $endpointId = $createEndpoint();
    $rollbackIncrement = 'capture-r-' . $token;
    $rolledBackOrder = $makeOrder($rollbackIncrement);
    $orderResource->save($rolledBackOrder);
    $rolledBackId = (int) $rolledBackOrder->getId();
    $check(
        $db->getTransactionLevel() === 1 && $findOrder($rollbackIncrement) === $rolledBackId,
        'source order before commit'
    );
    $event = $payload($onlyDelivery('order.created', $rolledBackId));
    $check($event['data']['increment_id'] === $rollbackIncrement && $event['data']['payment_method'] === 'checkmo'
        && $event['data']['items'][0]['sku'] === $sku . '-virtual', 'order snapshot from native save');

    $customer = $om->create(Customer::class)->setWebsiteId((int) $store->getWebsiteId())->setStoreId($storeId)
        ->setFirstname('Fixture')->setLastname('Customer')->setEmail('customer-' . $token . '@example.invalid');
    $product = $om->create(Product::class);
    $product->setStoreId(0)->setWebsiteIds([(int) $store->getWebsiteId()])
        ->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('simple')
        ->setSku($sku)->setName('Fixture product ' . $token)->setPrice(15)->setWeight(1)
        ->setStatus(1)->setVisibility(1)->setTaxClassId(0);
    $customerResource = $om->get(CustomerResource::class);
    $productResource = $om->get(ProductResource::class);
    $check($customerResource->getConnection() === $db, 'fixture entities use the outer transaction');
    $customerResource->save($customer);
    $check($productResource->getConnection() === $db, 'fixture entities use the outer transaction');
    $productResource->save($product);
    $onlyDelivery('customer.created', (int) $customer->getId());
    $event = $payload($onlyDelivery('product.created', (int) $product->getId()));
    $check($event['data']['sku'] === $sku, 'product snapshot from native save');

    $om->get(\Magento\Catalog\Model\ResourceModel\Product\Action::class)
        ->updateAttributes([(int)$product->getId()], ['price' => 15.75], 0);
    $mass = $deliveries('product.mass_updated', (int)$product->getId());
    $check(count($mass) === 1 && (float)$payload($mass[0])['data']['price'] === 15.75, 'native mass attribute change');
    $sourceCode = null;
    if ($om->get(Manager::class)->isEnabled('Magento_InventoryShipping')) {
        $sourceCode = $om->get(DefaultSourceProviderInterface::class)->getCode();
        $sourceItem = $om->get(SourceItemInterfaceFactory::class)->create();
        $sourceItem->setSourceCode($sourceCode);
        $sourceItem->setSku($sku);
        $sourceItem->setQuantity(5);
        $sourceItem->setStatus(SourceItemInterface::STATUS_IN_STOCK);
        $om->get(SourceItemsSaveInterface::class)->execute([$sourceItem]);
        $latest = static function (string $topic) use ($db, $storage, $endpointId, $payload): array {
            $row = $db->fetchRow($db->select()->from($storage->deliveries)
                ->where('endpoint_id = ?', $endpointId)->where('topic = ?', $topic)->order('id DESC')->limit(1));
            return $row ? $payload($row)['data'] : [];
        };
        $source = $latest('stock.source_updated');
        $check(($source['sku'] ?? '') === $sku && (int)$source['qty'] === 5, 'native MSI source quantity');
        $reservations = [];
        foreach ([-1.0, 1.0] as $delta) {
            $metadata = json_encode(
                ['event_type' => $delta < 0 ? 'order_placed' : 'order_canceled'],
                JSON_THROW_ON_ERROR
            );
            $reservations[] = $om->create(\Magento\InventoryReservationsApi\Model\ReservationBuilderInterface::class)
                ->setStockId(1)->setSku($sku)->setQuantity($delta)
                ->setMetadata($metadata)
                ->build();
        }
        $om->get(\Magento\InventoryReservations\Model\ResourceModel\SaveMultiple::class)->execute($reservations);
        $check(($latest('stock.reservation_placed')['quantity_delta'] ?? 0) === -1, 'negative MSI reservation');
        $check(($latest('stock.reservation_released')['quantity_delta'] ?? 0) === 1, 'positive MSI compensation');
    }

    $physical = $makeOrder('capture-p-' . $token, $product);
    $orderResource->save($physical);
    $physicalId = (int) $physical->getId();
    $item = $physical->getAllItems()[0];
    $invoice = $om->get(InvoiceService::class)->prepareInvoice($physical);
    $invoice->setIncrementId('capture-i-' . $token)->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE)->register();
    $om->get(InvoiceResource::class)->save($invoice);
    $event = $payload($onlyDelivery('invoice.created', (int) $invoice->getId()));
    $check(
        $event['data']['order_id'] === $physicalId && $event['data']['items'][0]['sku'] === $sku,
        'native invoice snapshot'
    );

    $shipment = $om->get(ShipmentFactory::class)->create($physical, [$item->getId() => 1]);
    if ($sourceCode !== null) {
        $extension = $om->get(ShipmentExtensionFactory::class)->create();
        $extension->setSourceCode($sourceCode);
        $shipment->setExtensionAttributes($extension);
    }
    $shipment->setIncrementId('capture-s-' . $token)->register();
    $om->get(ShipmentResource::class)->save($shipment);
    $event = $payload($onlyDelivery('shipment.created', (int) $shipment->getId()));
    $check(
        $event['data']['order_id'] === $physicalId && $event['data']['items'][0]['sku'] === $sku,
        'native shipment snapshot'
    );

    $check($db->getTransactionLevel() === 1, 'native saves remain inside the outer transaction');
    $orderResource->rollBack();
    $check(
        $findOrder($rollbackIncrement) === 0 && !$deliveries('order.created', $rolledBackId),
        'order and outbox rolled back'
    );
    $check(
        $findOrder((string) $physical->getIncrementId()) === 0 && !$storage->endpoint($endpointId),
        'fixture order and endpoint rolled back'
    );
    $check(!$savedEntity('customer_entity', (int) $customer->getId()), 'customer rolled back');
    $check(!$savedEntity('catalog_product_entity', (int) $product->getId()), 'product rolled back');
    $check(!$savedEntity('sales_invoice', (int) $invoice->getId()), 'invoice rolled back');
    $check(!$savedEntity('sales_shipment', (int) $shipment->getId()), 'shipment rolled back');

    $orderResource->beginTransaction();
    $endpointId = $createEndpoint();
    $committed = $makeOrder($committedIncrement);
    $orderResource->save($committed);
    $committedId = (int) $committed->getId();
    $initial = $onlyDelivery('order.created', $committedId);
    // Keep the single committed delivery outside the worker's due window.
    $db->update($storage->deliveries, ['available_at' => '2099-01-01 00:00:00'], ['id = ?' => (int) $initial['id']]);
    $orderResource->commit();
    $check($findOrder($committedIncrement) === $committedId
        && $onlyDelivery('order.created', $committedId)['id'] === $initial['id'], 'order and outbox survive commit');

    $reloaded = $om->create(Order::class);
    $orderResource->load($reloaded, $committedId);
    $reloaded->setCustomerNote('Fixture resave ' . $token);
    $orderResource->save($reloaded);
    $check(
        $onlyDelivery('order.created', $committedId)['id'] === $initial['id'],
        'native resave preserves the original delivery'
    );

    // The scheduled recovery runs with its normal configuration. Roll back its data and heartbeat together.
    $orderResource->beginTransaction();
    $removed = (int) $db->delete($storage->deliveries, [
        'id = ?' => (int) $initial['id'], 'endpoint_id = ?' => $endpointId,
        'topic = ?' => 'order.created', 'source_id = ?' => $committedId,
    ]);
    $check(
        $removed === 1 && !$deliveries('order.created', $committedId),
        'simulate a missed capture for the fixture order'
    );
    $recovery = $om->get(Recovery::class);
    $criteria = ['endpoint_id' => $endpointId, 'mode' => 'missing', 'ids' => (string)$committedId];
    $preview = $recovery->run($criteria);
    $check(count($preview['rows']) === 1 && $preview['rows'][0]['status'] === 'missing', 'missing order preview');
    $orderData = $om->get(\KramKit\Webhooks\Model\Event\OrderSnapshot::class)->data($reloaded);
    $simulation = $om->get(\KramKit\Webhooks\Model\Router::class)->preview('order.created', $storeId, $orderData);
    $check($simulation[0]['matched'] && $simulation[0]['payload']->data['increment_id'] === $committedIncrement
        && !$deliveries('order.created', $committedId), 'real order preview matches without queueing');
    $recovery->scheduled();
    $replacement = $onlyDelivery('order.created', $committedId);
    $event = $payload($replacement);
    $check(
        $replacement['id'] !== $initial['id']
            && $event['data']['increment_id'] === $committedIncrement
            && $event['data']['items'][0]['sku'] === $sku . '-virtual',
        'scheduled reconciliation reconstructs the saved order'
    );
    $recovery->scheduled();
    $check(
        $onlyDelivery('order.created', $committedId)['id'] === $replacement['id'],
        'scheduled reconciliation is idempotent'
    );
    $check(!$recovery->run($criteria)['rows'], 'manual backfill excludes an existing delivery');
    $db->update($storage->deliveries, ['status' => 'delivered', 'payload' => null], ['id = ?' => $replacement['id']]);
    $erp = ['mode' => 'erp'] + $criteria;
    $difference = $recovery->run($erp);
    $check(count($difference['rows']) === 1 && $difference['rows'][0]['status'] === 'delivered'
        && !$difference['confirm'], 'ERP discrepancy even after HTTP success is read-only');
    $check(!$recovery->run(['received' => $committedIncrement] + $erp)['rows'], 'receipt closes ERP discrepancy');
    $db->delete($storage->deliveries, ['id = ?' => $replacement['id'], 'endpoint_id = ?' => $endpointId]);
    $fresh = $recovery->run($criteria);
    $check($recovery->run($criteria, $fresh['confirm'])['queued'] === 1, 'confirmed manual backfill');
    $check($db->getTransactionLevel() === 1, 'replacement delivery remains invisible to workers');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $orderResource->rollBack();
    }
    $storage->atomic(static function () use (
        $db,
        $storage,
        $resources,
        $salesOrders,
        $findOrder,
        $committedIncrement,
        $name
    ): void {
        $fixtureEndpoint = (int) $db->fetchOne(
            $db->select()->from($storage->endpoints, 'endpoint_id')->where('name = ?', $name)
        );
        if ($fixtureEndpoint) {
            $db->delete($storage->audit, ['endpoint_id = ?' => $fixtureEndpoint]);
            $db->delete($storage->revisions, ['endpoint_id = ?' => $fixtureEndpoint]);
            $db->delete($storage->endpoints, ['endpoint_id = ?' => $fixtureEndpoint, 'name = ?' => $name]);
        }
        $fixtureOrder = $findOrder($committedIncrement);
        if ($fixtureOrder) {
            $db->delete($resources->getTableName('sales_order_grid'), ['entity_id = ?' => $fixtureOrder]);
            $db->delete($salesOrders, ['entity_id = ?' => $fixtureOrder, 'increment_id = ?' => $committedIncrement]);
        }
    });
}

$check($findOrder($committedIncrement) === 0 && !$storage->endpoint($endpointId), 'committed fixture data cleaned up');
fwrite(STDOUT, "$checks capture integration checks passed.\n");
