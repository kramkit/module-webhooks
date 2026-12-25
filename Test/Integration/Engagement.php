<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Storage;
use KramKit\Webhooks\Observer\Engagement;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Newsletter\Model\ResourceModel\Subscriber as SubscriberResource;
use Magento\Newsletter\Model\Subscriber;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Wishlist\Model\Item;
use Magento\Wishlist\Model\ResourceModel\Item as ItemResource;
use Magento\Wishlist\Model\ResourceModel\Wishlist as WishlistResource;
use Magento\Wishlist\Model\Wishlist;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run this fixture from a disposable Magento root with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$modules = $om->get(Manager::class);
if (!$modules->isEnabled('Magento_Newsletter') || !$modules->isEnabled('Magento_Wishlist')) {
    throw new RuntimeException('Enable Magento Newsletter and Wishlist in the disposable storefront.');
}
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$storage = $om->get(Storage::class);
$db = $storage->db();
$newsletter = $om->get(SubscriberResource::class);
$items = $om->get(ItemResource::class);
$wishlists = $om->get(WishlistResource::class);
$customers = $om->get(CustomerResource::class);
$products = $om->get(ProductResource::class);
if (!$store || $db->getTransactionLevel() !== 0 || $db !== $newsletter->getConnection()
    || $db !== $customers->getConnection() || $db !== $products->getConnection()
    || $db !== $wishlists->getConnection() || $db !== $items->getConnection()
    || $db->fetchOne($db->select()->from($storage->endpoints, 'COUNT(*)'))
) {
    throw new RuntimeException('Use a disposable storefront with a shared database and no endpoints.');
}
$storeId = (int) $store->getId();
$stores->setCurrentStore($storeId);
$token = bin2hex(random_bytes(12));
$email = $token . '@example.invalid';
$subscriberCode = bin2hex(random_bytes(16));
$encryptor = $om->get(EncryptorInterface::class);
$topicList = [Engagement::SUBSCRIBED, Engagement::UNSUBSCRIBED, Engagement::ITEM_ADDED, Engagement::ITEM_REMOVED];
$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$events = static function (string $topic) use ($db, $storage, $encryptor): array {
    $rows = $db->fetchAll($db->select()->from($storage->deliveries)
        ->where('topic = ?', $topic)->order('id ASC'));
    return array_map(static fn (array $row): array => json_decode(
        $encryptor->decrypt($row['payload']),
        true,
        32,
        JSON_THROW_ON_ERROR
    ), $rows);
};
$makeSubscriber = static fn (string $address, int $scope, int $status): Subscriber => $om->create(Subscriber::class)
    ->setStoreId($scope)->setSubscriberEmail($address)->setSubscriberConfirmCode($subscriberCode)
    ->setStatus($status)->setImportMode(true);

$newsletter->beginTransaction();
try {
    $noListener = $makeSubscriber('unrouted-' . $email, $storeId, Subscriber::STATUS_SUBSCRIBED);
    $newsletter->save($noListener);
    $check(!$events(Engagement::SUBSCRIBED), 'unsubscribed topic skips the outbox');

    $om->get(Management::class)->save([
        'name' => 'Engagement fixture ' . $token,
        'store_id' => $storeId,
        'topics' => $topicList,
        'enabled' => 1,
        'url' => 'https://' . $token . '.example.org/engagement',
        'secret' => bin2hex(random_bytes(32)),
        'settings' => ['alert' => 0],
    ]);
    $pending = $makeSubscriber($email, $storeId, Subscriber::STATUS_NOT_ACTIVE);
    $newsletter->save($pending);
    $check(!$events(Engagement::SUBSCRIBED), 'pending double opt-in has no subscribed delivery');
    $stale = $om->create(Subscriber::class);
    $newsletter->load($stale, (int) $pending->getId());
    $stale->setImportMode(true);

    $check(!$pending->confirm('invalid'), 'invalid confirmation is denied by Magento');
    $check($pending->confirm($subscriberCode), 'valid confirmation uses the native subscriber path');
    $check($stale->confirm($subscriberCode), 'stale confirmation uses the same persisted subscription');
    $confirmed = $events(Engagement::SUBSCRIBED);
    $check(
        count($confirmed) === 1 && (int) $confirmed[0]['store_id'] === $storeId
        && $confirmed[0]['data'] === ['status' => 'subscribed'],
        'native confirmation queues one private scoped event'
    );

    $pending->setCheckCode($subscriberCode)->unsubscribe();
    $pending->unsubscribe();
    $unsubscribed = $events(Engagement::UNSUBSCRIBED);
    $check(
        count($unsubscribed) === 1 && (int) $unsubscribed[0]['store_id'] === $storeId
        && $unsubscribed[0]['data'] === ['status' => 'unsubscribed'],
        'native unsubscribe queues one scoped transition'
    );
    $unconfirmed = $makeSubscriber('unconfirmed-' . $email, $storeId, Subscriber::STATUS_NOT_ACTIVE);
    $newsletter->save($unconfirmed);
    $unconfirmed->setCheckCode($subscriberCode)->unsubscribe();
    $check(count($events(Engagement::UNSUBSCRIBED)) === 1, 'pending contacts have no unsubscribe transition');

    $direct = $makeSubscriber('direct-' . $email, $storeId, Subscriber::STATUS_SUBSCRIBED);
    $newsletter->save($direct);
    $admin = $makeSubscriber('admin-' . $email, 0, Subscriber::STATUS_SUBSCRIBED);
    $newsletter->save($admin);
    $check(count($events(Engagement::SUBSCRIBED)) === 2, 'direct opt-in qualifies but the Admin store is not routed');

    $customer = $om->create(Customer::class)->setWebsiteId((int) $store->getWebsiteId())->setStoreId($storeId)
        ->setEmail($email)->setFirstname('Jean')->setLastname('Example')->setGroupId(1);
    $customers->save($customer);
    $product = $om->create(Product::class);
    $product->setStoreId(0)->setWebsiteIds([(int) $store->getWebsiteId()])
        ->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('simple')
        ->setSku('engagement-' . $token)->setName('Wishlist Fixture')
        ->setPrice(15)->setStatus(1)->setVisibility(4)->setTaxClassId(0);
    $products->save($product);
    $wishlist = $om->create(Wishlist::class)->setCustomerId((int) $customer->getId());
    $wishlists->save($wishlist);
    $productId = (int) $product->getId();
    $entry = $om->create(Item::class)->setWishlistId((int) $wishlist->getId())->setProductId($productId)
        ->setDescription('Private gift note')->setQty(2);
    $items->save($entry);
    $entry->setQty(3)->setDescription('Private updated note');
    $items->save($entry);
    $added = $events(Engagement::ITEM_ADDED);
    $check(
        count($added) === 1 && (int) $added[0]['store_id'] === $storeId
        && array_keys($added[0]['data']) === ['product_id', 'qty']
        && (int) $added[0]['data']['product_id'] === $productId && (float) $added[0]['data']['qty'] === 2.0,
        'native wishlist addition uses native store and excludes private identifiers and comments'
    );
    $detached = $om->create(Item::class)->setId((int) $entry->getId());
    $items->delete($detached);
    $items->delete($entry);
    $removed = $events(Engagement::ITEM_REMOVED);
    $check(
        count($removed) === 1 && (int) $removed[0]['store_id'] === $storeId
        && array_keys($removed[0]['data']) === ['product_id', 'qty']
        && (int) $removed[0]['data']['product_id'] === $productId && (float) $removed[0]['data']['qty'] === 3.0,
        'native wishlist deletion captures saved product and quantity once from a detached model'
    );
    $check($db->getTransactionLevel() === 1, 'native model writes share the fixture transaction');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $newsletter->rollBack();
    }
    foreach ($topicList as $topic) {
        $check(!$events($topic), 'rolled back outbox for ' . $topic);
    }
    $check(
        !$db->fetchOne($db->select()->from($newsletter->getMainTable(), 'subscriber_id')
            ->where('subscriber_email LIKE ?', '%' . $email))
        && !$db->fetchOne($db->select()->from($customers->getEntityTable(), 'entity_id')->where('email = ?', $email)),
        'rolled back newsletter and customer fixtures'
    );
}
fwrite(STDOUT, "$checks engagement integration checks passed.\n");
