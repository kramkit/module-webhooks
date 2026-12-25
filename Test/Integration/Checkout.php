<?php

declare(strict_types=1);

use Egulias\EmailValidator\Validation\DNSGetRecordWrapper;
use KramKit\Webhooks\Model\Http\DnsResolver;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use KramKit\Webhooks\Model\Http\Sender;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Native\Bindings;
use KramKit\Webhooks\Model\Storage;
use KramKit\Webhooks\Model\Validation\Rules;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Indexer\Stock as StockIndexer;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DataObject;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\Config\Data as EventConfig;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManager\Config\Compiled;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\OfflinePayments\Model\Checkmo;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run this fixture from a disposable Magento root with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));

$testDns = new class (new DNSGetRecordWrapper()) extends DnsResolver {
    /**
     * Supply a fixed public address without resolving a real hostname.
     *
     * @param string $host
     * @return array
     */
    public function resolve(string $host): array
    {
        return ['8.8.8.8'];
    }
};
$testSender = new class (new EndpointPolicy(), $testDns) extends Sender {
    /** @var string */
    public string $decision = 'deny';

    /** @var array */
    public array $requests = [];

    /**
     * Capture the validation request and return an in-process receiver decision.
     *
     * @param array $config
     * @param string $requestId
     * @param string $topic
     * @param string $body
     * @param int $timeoutMs
     * @return array
     */
    public function validateAction(
        #[SensitiveParameter] array $config,
        string $requestId,
        string $topic,
        #[SensitiveParameter] string $body,
        int $timeoutMs
    ): array {
        $this->requests[] = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        $response = ['request_id' => $requestId, 'decision' => $this->decision];
        if ($this->decision === 'deny') {
            $response['code'] = 'stock';
        } elseif ($this->decision === 'modify') {
            $field = $topic === Rules::CART ? 'requested_qty' : 'fulfillment_route';
            $value = $topic === Rules::CART ? 2 : 'north';
            $message = "kramkit.modify.v1\n$requestId\n$topic\n$field\n$value";
            $response += [
                'field' => $field, 'value' => $value,
                'signature' => 'v1=' . hash_hmac('sha256', $message, $config['secret']),
            ];
        }
        return [
            'status' => 200, 'error' => '', 'retry_after' => 0, 'body' => json_encode($response, JSON_THROW_ON_ERROR),
        ];
    }
};
$doubleTypes = [Sender::class => $testSender::class, DnsResolver::class => $testDns::class];
// Compiled factories resolve dependency instance types from their constructor metadata.
$om->configure($om->get(ConfigInterface::class) instanceof Compiled
    ? ['instanceTypes' => $doubleTypes]
    : ['preferences' => $doubleTypes]);
$sender = $om->get(Sender::class);
if (!$sender instanceof $testSender || !$om->get(DnsResolver::class) instanceof $testDns) {
    throw new RuntimeException('The offline validation transports were not installed.');
}

$testObserver = new class implements ObserverInterface {
    /** @var array */
    public array $placements = [];

    /**
     * Record every native payment placement in this process.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $payment = $observer->getEvent()->getPayment();
        $this->placements[] = [(int)$payment->getOrder()->getQuoteId(), $payment->getMethod()];
    }
};
$paymentObserver = $om->get($testObserver::class);
$events = $om->get(EventConfig::class);
$events->get();
$events->merge([
    'sales_order_payment_place_start' => [
        'webhooks_checkout_fixture' => ['name' => 'webhooks_checkout_fixture', 'instance' => $testObserver::class],
    ],
    'sales_model_service_quote_submit_success' => [
        'sendEmail' => ['disabled' => true],
        'sendInvoiceEmail' => ['disabled' => true],
    ],
]);

$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$storage = $om->get(Storage::class);
$resources = $om->get(ResourceConnection::class);
$db = $storage->db();
$productResource = $om->get(ProductResource::class);
$quoteResource = $om->get(QuoteResource::class);
$orderResource = $om->get(OrderResource::class);
$rules = $om->get(Rules::class);
if (!$store || $db->getTransactionLevel() !== 0 || $rules->bypassed()
    || $db !== $productResource->getConnection() || $db !== $quoteResource->getConnection()
    || $db !== $orderResource->getConnection() || $db !== $resources->getConnection('sales')
    || $db->fetchOne($db->select()->from($storage->endpoints, 'COUNT(*)'))
    || $db->fetchOne($db->select()->from($storage->validators, 'COUNT(*)'))
) {
    throw new RuntimeException('Use a disposable storefront with a shared database and no webhook configuration.');
}
$storeId = (int)$store->getId();
$stores->setCurrentStore($storeId);
$token = bin2hex(random_bytes(10));
$sku = 'checkout-' . $token;
$email = $sku . '@example.invalid';
$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$denied = static function (callable $action): void {
    try {
        $action();
    } catch (LocalizedException $error) {
        if ($error->getMessage() !== (string)__('The requested quantity is unavailable. Please check your cart.')) {
            throw $error;
        }
        return;
    }
    throw new RuntimeException('Expected a receiver stock rejection.');
};
$rows = static fn (string $table, string $where, mixed $value): array => $db->fetchAll(
    $db->select()->from($resources->getTableName($table))->where($where, $value)
);
$product = $om->create(Product::class);
$quote = $om->create(Quote::class);
$placement = $om->get(QuoteManagement::class);
$hasInventory = $om->get(ModuleManager::class)->isEnabled('Magento_InventoryCatalog');
$ruleIds = [];
$orderId = 0;

$changes = ($argv[1] ?? '') === 'changes';
$bindings = $om->get(Bindings::class);
if ($bindings->all()) {
    throw new RuntimeException('This fixture requires an empty binding registry.');
}
$orderResource->beginTransaction();
try {
    if ($changes) {
        $binding = $bindings->create([
            'label' => 'Fulfillment handoff', 'alias' => 'handoff',
            'event_name' => 'sales_model_service_quote_submit_before', 'store_path' => 'order.store_id',
            'mapping' => 'route = order.kramkit_fulfillment_route : string',
        ]);
        $bindings->setMode($binding, 1, 'active');
        $om->get(Management::class)->save([
            'name' => 'Handoff', 'store_id' => $storeId, 'enabled' => 1,
            'topics' => ['magento.handoff', 'order.created'],
            'url' => 'https://example.org/handoff', 'secret' => bin2hex(random_bytes(32)),
        ]);
    }
    foreach ([Rules::CART, Rules::ORDER] as $event) {
        $ruleIds[] = $rules->save([
            'validator_id' => 0, 'revision' => 0, 'name' => $sku . ' ' . $event,
            'event' => $event, 'store_id' => 0, 'mode' => 'closed', 'sku_prefix' => '', 'position' => 1,
            'timeout_ms' => 800, 'url' => 'https://' . $sku . '.example.org/validate',
            'secret' => bin2hex(random_bytes(32)),
            'change_field' => $changes ? ($event === Rules::CART ? 'requested_qty' : 'fulfillment_route') : '',
            'route_codes' => $changes && $event === Rules::ORDER ? 'north,south' : '',
        ]);
    }
    $product->setStoreId(0)->setWebsiteIds([(int)$store->getWebsiteId()])
        ->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('virtual')->setSku($sku)
        ->setName('Checkout fixture product')->setPrice(15)->setStatus(1)->setVisibility(4)->setTaxClassId(0)
        ->setStockData(['qty' => 25, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1]);
    $productResource->save($product);
    if ($hasInventory) {
        $sourceItem = $om->get(SourceItemInterfaceFactory::class)->create();
        $sourceItem->setSourceCode($om->get(DefaultSourceProviderInterface::class)->getCode());
        $sourceItem->setSku($sku);
        $sourceItem->setQuantity(25);
        $sourceItem->setStatus(SourceItemInterface::STATUS_IN_STOCK);
        $om->get(SourceItemsSaveInterface::class)->execute([$sourceItem]);
    }
    $om->get(StockIndexer::class)->executeRow((int)$product->getId());
    $storeProduct = $om->get(ProductRepositoryInterface::class)->get($sku, false, $storeId, true);
    $check($storeProduct->isSalable(), 'native stock index marks the fixture product salable');
    $quote->setStore($store)->setIsActive(true)->setCustomerIsGuest(true)->setCustomerGroupId(0)
        ->setCheckoutMethod('guest')->setCustomerEmail($email)->setCustomerFirstname('Jean')
        ->setCustomerLastname('Example');

    $denied(static fn () => $quote->addProduct($storeProduct, 2));
    $check($quote->getAllItems() === [], 'denied cart add leaves the empty quote untouched');
    $sender->decision = $changes ? 'modify' : 'allow';
    $request = new DataObject(['qty' => 4]);
    $item = $quote->addProduct($storeProduct, $changes ? $request : 2);
    if ($changes) {
        $check($request->getQty() === 4 && $sender->requests[1]['data']['requested_qty'] === 4, 'original preserved');
    }
    $check(
        $item instanceof Item && $item->getSku() === $sku && (float)$item->getQty() === 2.0,
        'allowed cart add creates the native virtual quote line'
    );
    $quote->getBillingAddress()->addData([
        'firstname' => 'Jean', 'lastname' => 'Example', 'street' => ['100 Example Street'],
        'city' => 'San Francisco', 'postcode' => '94105', 'region' => 'California', 'region_id' => 12,
        'country_id' => 'US', 'telephone' => '4155550100', 'email' => $email,
    ]);
    $quotePayment = $quote->getPayment();
    $quotePayment->setQuote($quote)->importData(['method' => 'checkmo']);
    $paymentMethod = $quotePayment->getMethodInstance();
    $check($paymentMethod instanceof Checkmo && !$paymentMethod->getConfigPaymentAction(), 'native offline payment');
    $quoteResource->save($quote->collectTotals());
    $quoteId = (int)$quote->getId();
    $quoteRows = $rows('quote', 'entity_id = ?', $quoteId);
    $itemRows = $rows('quote_item', 'quote_id = ?', $quoteId);
    $paymentRows = $rows('quote_payment', 'quote_id = ?', $quoteId);
    $check($quoteId > 0 && count($itemRows) === 1 && count($paymentRows) === 1
        && $quote->isVirtual() && (float)$quote->getGrandTotal() > 0, 'complete persisted guest quote');

    $sender->decision = 'deny';
    $denied(static fn () => $quote->addProduct($storeProduct, 1));
    $check($quote->getAllVisibleItems() === [$item] && (float)$item->getQty() === 2.0
        && $rows('quote_item', 'quote_id = ?', $quoteId) === $itemRows, 'denied add preserves the existing line');
    $reserved = $quote->getReservedOrderId();
    $denied(static fn () => $placement->submit($quote));
    $check($quote->getIsActive() && $quote->getReservedOrderId() === $reserved
        && $rows('quote', 'entity_id = ?', $quoteId) === $quoteRows, 'denied submission preserves the active quote');
    $check(
        $rows('sales_order', 'quote_id = ?', $quoteId) === [] && $paymentObserver->placements === []
        && $rows('quote_payment', 'quote_id = ?', $quoteId) === $paymentRows,
        'denied submission creates no order and never starts native payment'
    );

    $sender->decision = $changes ? 'modify' : 'allow';
    $order = $placement->submit($quote);
    $orderId = $order instanceof Order ? (int)$order->getEntityId() : 0;
    $orders = $rows('sales_order', 'quote_id = ?', $quoteId);
    $payments = $rows('sales_order_payment', 'parent_id = ?', $orderId);
    $check(
        $orderId > 0 && count($orders) === 1 && (int)$orders[0]['entity_id'] === $orderId
        && (bool)$orders[0]['customer_is_guest'] && (bool)$orders[0]['is_virtual'],
        'allowed submission creates one native virtual guest order'
    );
    if ($changes) {
        $check($orders[0]['kramkit_fulfillment_route'] === 'north', 'route is persisted with the new order');
        $check((float)$orders[0]['grand_total'] === (float)$quote->getGrandTotal(), 'native amount retained');
        $bodies = $db->fetchPairs($db->select()->from($storage->deliveries, ['topic', 'payload']));
        $crypt = $om->get(EncryptorInterface::class);
        $read = static fn (string $topic): array => json_decode(
            $crypt->decrypt($bodies[$topic]),
            true,
            32,
            JSON_THROW_ON_ERROR
        )['data'];
        $check(count($bodies) === 2, 'native order and mapped event deliveries');
        $check($read('magento.handoff') === ['route' => 'north'], 'only projected native event fields leave Magento');
        $check($read('order.created')['fulfillment_route'] === 'north', 'standard order webhook contains route');
    }
    $check(count($payments) === 1 && $payments[0]['method'] === 'checkmo'
        && $paymentObserver->placements === [[$quoteId, 'checkmo']], 'allowed submission places one offline payment');
    $check(
        !$quote->getIsActive() && (int)$rows('quote', 'entity_id = ?', $quoteId)[0]['is_active'] === 0,
        'allowed submission deactivates the native quote'
    );
    $check(
        array_column($sender->requests, 'event') === [Rules::CART, Rules::CART, Rules::CART, Rules::ORDER, Rules::ORDER]
        && $sender->requests[0]['data']['items'] === []
        && $sender->requests[2]['data']['items'] === [['sku' => $sku, 'qty' => 2]]
        && $sender->requests[3]['data']['items'] === [['sku' => $sku, 'qty' => 2]],
        'native validators receive the quote lines before the requested action'
    );
    $check($db->getTransactionLevel() === 1, 'all native writes are inside the fixture transaction');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $orderResource->rollBack();
    }
    $check(
        $rows('catalog_product_entity', 'sku = ?', $sku) === []
        && $rows('quote', 'customer_email = ?', $email) === []
        && $rows('sales_order', 'customer_email = ?', $email) === [],
        'product, quote, and order fixture data rolled back'
    );
    foreach ($ruleIds as $ruleId) {
        $check(
            $rows($storage->validators, 'validator_id = ?', $ruleId) === []
            && $rows($storage->decisions, 'validator_id = ?', $ruleId) === []
            && $rows($storage->audit, 'reference = ?', 'validator/' . $ruleId . '/1') === [],
            'validation rules and related diagnostics rolled back'
        );
    }
    if ($changes) {
        $check(
            !$bindings->all() && !$db->fetchOne($db->select()->from($storage->deliveries, 'COUNT(*)')),
            'event binding and outbox rolled back with order'
        );
    }
    if ($orderId) {
        $check($rows('sales_order_payment', 'parent_id = ?', $orderId) === [], 'native payment rolled back');
    }
    if ($hasInventory) {
        $check(
            $rows('inventory_source_item', 'sku = ?', $sku) === []
            && $rows('inventory_reservation', 'sku = ?', $sku) === [],
            'inventory fixture data rolled back'
        );
    }
}

fwrite(STDOUT, "$checks checkout integration checks passed.\n");
