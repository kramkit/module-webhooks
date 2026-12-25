<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\Cart\Policy;
use KramKit\Webhooks\Model\Cart\Sweep;
use KramKit\Webhooks\Model\Cart\Tracking;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Storage;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Indexer\Stock as StockIndexer;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\Config\Data as EventConfig;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run this fixture from a disposable Magento root with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));
$events = $om->get(EventConfig::class);
$events->get();
$events->merge([
    'sales_model_service_quote_submit_success' => [
        'sendEmail' => ['disabled' => true],
        'sendInvoiceEmail' => ['disabled' => true],
    ],
]);

$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$resources = $om->get(ResourceConnection::class);
$storage = $om->get(Storage::class);
$db = $storage->db();
$table = $resources->getTableName(Tracking::TABLE);
$quoteTable = $resources->getTableName('quote');
$orderTable = $resources->getTableName('sales_order');
$productResource = $om->get(ProductResource::class);
$quoteResource = $om->get(QuoteResource::class);
$orderResource = $om->get(OrderResource::class);
$sweep = $om->get(Sweep::class);
if (!$store || !$store->getIsActive() || $db->getTransactionLevel() !== 0
    || $db !== $productResource->getConnection() || $db !== $quoteResource->getConnection()
    || $db !== $orderResource->getConnection() || $db !== $resources->getConnection('sales')
    || $db->fetchOne($db->select()->from($storage->endpoints, 'COUNT(*)'))
    || $db->fetchOne($db->select()->from($storage->validators, 'COUNT(*)'))
    || $db->fetchOne($db->select()->from($table, 'COUNT(*)'))
) {
    throw new RuntimeException('Use a disposable storefront with a shared database and no webhook configuration.');
}

$storeId = (int) $store->getId();
$stores->setCurrentStore($storeId);
$token = bin2hex(random_bytes(10));
$sku = 'cart-fixture-' . $token;
$email = $sku . '@example.invalid';
$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$config = $om->get(ScopeConfigInterface::class);
$setTracking = static function (bool $enabled) use ($config, $resources, $db, $storeId): void {
    $db->insertOnDuplicate($resources->getTableName('core_config_data'), [
        ['scope' => ScopeInterface::SCOPE_STORES, 'scope_id' => $storeId, 'path' => Policy::ENABLED,
            'value' => $enabled ? '1' : '0'],
        ['scope' => ScopeInterface::SCOPE_STORES, 'scope_id' => $storeId, 'path' => Policy::INACTIVITY_MINUTES,
            'value' => '2'],
    ], ['value']);
    $config->clean();
};
$tracker = static fn (Quote $quote): array|false => $db->fetchRow(
    $db->select()->from($table)->where('quote_id = ?', (int) $quote->getId())
);
$age = static function (Quote $quote, int $seconds) use ($db, $table, $quoteTable): void {
    $date = gmdate('Y-m-d H:i:s', time() - $seconds);
    $db->update($quoteTable, ['updated_at' => $date], ['entity_id = ?' => (int) $quote->getId()]);
    $db->update($table, ['activity_at' => $date], ['quote_id = ?' => (int) $quote->getId()]);
};

$encryptor = $om->get(EncryptorInterface::class);
$deliveries = static function (int $endpointId, string $topic) use ($db, $storage, $encryptor): array {
    $rows = $db->fetchAll($db->select()->from($storage->deliveries)
        ->where('endpoint_id = ?', $endpointId)->where('topic = ?', $topic));
    return array_map(static fn (array $row): array => json_decode(
        $encryptor->decrypt($row['payload']),
        true,
        32,
        JSON_THROW_ON_ERROR
    ), $rows);
};

$product = $om->create(Product::class);
$quotes = $om->get(CartRepositoryInterface::class);
$productId = 0;
$orderId = 0;
$endpointId = 0;

$orderResource->beginTransaction();
try {
    $product->setStoreId(0)->setWebsiteIds([(int) $store->getWebsiteId()])
        ->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('virtual')->setSku($sku)
        ->setName('Cart fixture product')->setPrice(15)->setStatus(1)->setVisibility(4)->setTaxClassId(0)
        ->setStockData(['qty' => 25, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1]);
    $productResource->save($product);
    $productId = (int) $product->getId();
    if ($om->get(ModuleManager::class)->isEnabled('Magento_InventoryCatalog')) {
        $sourceItem = $om->get(SourceItemInterfaceFactory::class)->create();
        $sourceItem->setSourceCode($om->get(DefaultSourceProviderInterface::class)->getCode());
        $sourceItem->setSku($sku);
        $sourceItem->setQuantity(25);
        $sourceItem->setStatus(SourceItemInterface::STATUS_IN_STOCK);
        $om->get(SourceItemsSaveInterface::class)->execute([$sourceItem]);
    }
    $om->get(StockIndexer::class)->executeRow($productId);
    $storeProduct = $om->get(ProductRepositoryInterface::class)->get($sku, false, $storeId, true);
    $makeCart = static function () use ($om, $store, $storeProduct, $quotes, $email): Quote {
        $quote = $om->create(Quote::class)->setStore($store)->setIsActive(true)
            ->setCustomerIsGuest(true)->setCustomerGroupId(0)->setCheckoutMethod('guest')
            ->setCustomerEmail($email)->setCustomerFirstname('Jean')->setCustomerLastname('Example');
        if (!$quote->addProduct($storeProduct, 2) instanceof Item) {
            throw new RuntimeException('The virtual fixture product could not be added to the quote.');
        }
        $quotes->save($quote);
        return $quote;
    };

    $setTracking(true);
    $unsubscribed = $makeCart();
    $check(!$tracker($unsubscribed), 'no tracking row without a matching subscriber');
    $management = $om->get(Management::class);
    $endpointId = $management->save([
        'name' => 'Cart fixture ' . $token,
        'store_id' => $storeId,
        'topics' => [Policy::ABANDONED, Policy::RECOVERED],
        'enabled' => 1,
        'url' => 'https://' . $token . '.example.org/carts',
        'secret' => bin2hex(random_bytes(32)),
        'settings' => ['alert' => 0],
    ]);

    $setTracking(false);
    $disabled = $makeCart();
    $check(!$tracker($disabled), 'no tracking row for an opted-out store even with a subscriber');
    $setTracking(true);
    $cart = $makeCart();
    $check($tracker($cart)['abandoned_at'] === null, 'native quote repository starts tracking');
    $sweep->execute();
    $check(!$deliveries($endpointId, Policy::ABANDONED), 'fresh cart stays pending');

    $age($cart, 300);
    $cart->getAllVisibleItems()[0]->setQty(3);
    $quotes->save($cart->setTotalsCollectedFlag(false));
    $sweep->execute();
    $check($tracker($cart)['activity_at'] > gmdate('Y-m-d H:i:s', time() - 120)
        && !$deliveries($endpointId, Policy::ABANDONED), 'a native quantity change restarts inactivity');

    $empty = $makeCart();
    $age($empty, 300);
    foreach ($empty->getAllVisibleItems() as $item) {
        $empty->removeItem($item->getId());
    }
    $quoteResource->save($empty->setTotalsCollectedFlag(false)->collectTotals());
    $check(!$tracker($empty), 'empty cart is removed from tracking');
    $inactive = $makeCart();
    $age($inactive, 300);
    $quotes->save($inactive->setIsActive(false));
    $check(!$tracker($inactive), 'inactive cart is removed from tracking');

    $stale = $makeCart();
    $age($stale, 300);
    $db->update($quoteTable, ['updated_at' => gmdate('Y-m-d H:i:s')], ['entity_id = ?' => (int) $stale->getId()]);
    $sweep->execute();
    $check($tracker($stale)['activity_at'] > gmdate('Y-m-d H:i:s', time() - 120)
        && !$deliveries($endpointId, Policy::ABANDONED), 'cron moves a changed persisted quote out of the due range');
    $db->update(
        $table,
        ['expires_at' => gmdate('Y-m-d H:i:s', time() - 5)],
        ['quote_id = ?' => (int) $stale->getId()]
    );
    $sweep->execute();
    $check(!$tracker($stale), 'expiry prunes the stale tracking row');

    $cart->getBillingAddress()->addData([
        'firstname' => 'Jean', 'lastname' => 'Example', 'street' => ['100 Example Street'],
        'city' => 'San Francisco', 'postcode' => '94105', 'region' => 'California', 'region_id' => 12,
        'country_id' => 'US', 'telephone' => '4155550100', 'email' => $email,
    ]);
    $cart->getPayment()->setQuote($cart)->importData(['method' => 'checkmo']);
    $quotes->save($cart->setTotalsCollectedFlag(false));
    $age($cart, 300);

    $sweep->execute();
    $sweep->execute();
    $abandoned = $deliveries($endpointId, Policy::ABANDONED);
    $check(count($abandoned) === 1 && (int) $abandoned[0]['store_id'] === $storeId, 'one scoped abandonment');
    $data = $abandoned[0]['data'];
    $check(
        array_keys($data) === [
            'cart_reference', 'last_activity_at', 'abandoned_at', 'items_count', 'currency', 'grand_total',
        ]
        && (bool) preg_match('/^[a-f0-9]{32}$/D', $data['cart_reference'])
        && $data['cart_reference'] === $tracker($cart)['cart_reference']
        && $data['last_activity_at'] < $data['abandoned_at']
        && $data['items_count'] === 1 && (float) $data['grand_total'] > 0,
        'abandonment payload has only the approved fields and opaque reference'
    );
    $check(!$deliveries($endpointId, Policy::RECOVERED), 'no recovery before order placement');
    $cart->getAllVisibleItems()[0]->setQty(2);
    $quotes->save($cart->setTotalsCollectedFlag(false));
    $check(
        $tracker($cart)['cart_reference'] === $data['cart_reference'],
        'cart edits preserve the abandoned reference'
    );
    $order = $om->get(QuoteManagement::class)->submit($cart);
    $orderId = $order instanceof Order ? (int) $order->getId() : 0;
    $check($orderId > 0 && !$tracker($cart), 'native order placement consumes the tracker');
    $order->setCustomerNote('Fixture order saved again');
    $orderResource->save($order);
    $sweep->execute();

    $recovered = $deliveries($endpointId, Policy::RECOVERED);
    $check(
        count($recovered) === 1 && (int) $recovered[0]['store_id'] === $storeId,
        'one scoped recovery after re-save'
    );
    $result = $recovered[0]['data'];
    $check(
        array_keys($result) === ['cart_reference', 'abandoned_at', 'recovered_at', 'currency', 'grand_total']
        && $result['cart_reference'] === $data['cart_reference']
        && $result['abandoned_at'] === $data['abandoned_at']
        && $result['recovered_at'] >= $data['abandoned_at']
        && (float) $result['grand_total'] === (float) $order->getGrandTotal(),
        'recovery has only approved fields and correlates to the original event'
    );
    $check($db->getTransactionLevel() === 1, 'all fixture writes are in one transaction');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $orderResource->rollBack();
    }
    $config->clean();
    $check(
        !$db->fetchOne($db->select()->from($quoteTable, 'entity_id')->where('customer_email = ?', $email))
        && !$db->fetchOne($db->select()->from($orderTable, 'entity_id')->where('entity_id = ?', $orderId))
        && !$db->fetchOne($db->select()->from($table, 'quote_id'))
        && !$deliveries($endpointId, Policy::ABANDONED) && !$deliveries($endpointId, Policy::RECOVERED),
        'cart, order, tracker, and outbox fixture data rolled back'
    );
}

fwrite(STDOUT, "$checks cart webhook integration checks passed.\n");
