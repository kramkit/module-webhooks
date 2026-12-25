<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\Design\Fields;
use KramKit\Webhooks\Model\Event\Catalog;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Native\Bindings;
use KramKit\Webhooks\Model\Native\Capture;
use KramKit\Webhooks\Model\Native\Registry;
use KramKit\Webhooks\Model\Storage;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\DataObject;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable store with cron and workers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$storage = $om->get(Storage::class);
$db = $storage->db();
$bindings = $om->get(Bindings::class);
$events = $om->get(ManagerInterface::class);
$management = $om->get(Management::class);
$catalog = $om->get(Catalog::class);
$storeId = (int)array_key_first($om->get(StoreManagerInterface::class)->getStores());
if ($bindings->all() || $management->endpoints() || !$storeId || $db->getTransactionLevel()) {
    throw new RuntimeException('Use an empty Webhooks installation with a storefront.');
}
$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException('Failed event binding check ' . $label);
    }
    ++$count;
};
$reject = static function (callable $fn) use ($check): void {
    try {
        $fn();
    } catch (LocalizedException) {
        $check(true, 'invalid config rejected');
        return;
    }
    $check(false, 'unsafe configuration accepted');
};
$definition = [
    'event_name' => 'Warehouse_Pick_Ready', 'alias' => 'pick_ready', 'label' => 'Warehouse pick ready',
    'store_path' => 'item.store_id', 'mapping' => "sku = item.sku : string\ncount = item.qty : integer\n"
        . "processed = processed : boolean\nzone = warehouse.zone : string?",
];
$topic = 'magento.pick_ready';
$name = 'warehouse_pick_ready';
$sample = ['item' => ['store_id' => $storeId, 'sku' => 'Été 東京', 'qty' => '4', 'password' => 'never-send'],
    'processed' => '0', 'token' => 'never-send'];
$expected = ['sku' => 'Été 東京', 'count' => 4, 'processed' => false];
$preview = $bindings->preview($definition, json_encode($sample, JSON_THROW_ON_ERROR));
$check($preview === ['store_id' => $storeId, 'data' => $expected] && !$bindings->all(), 'preview stays local');
$reject(fn () => $bindings->preview($definition, '[]'));
$reject(fn () => $bindings->preview($definition, str_repeat(' ', 16384) . '{}'));
foreach ([
    ['event_name' => 'sales_*'], ['event_name' => '../private'], ['event_name' => 'a b'],
    ['alias' => 'order.created'], ['mapping' => 'sku = item.password : string'],
    ['mapping' => 'value = item.getData() : string'], ['store_path' => 'credentials.secret'],
] as $invalid) {
    $reject(fn () => $bindings->create($invalid + $definition));
}
$event = ['item' => new DataObject($sample['item'])] + $sample;
$rows = static fn (): array => $db->fetchAll($db->select()->from($storage->deliveries)->order('id ASC'));
$stats = static fn (): array => array_column($bindings->all(), null, 'topic')[$topic];
$selects = static fn (): int => (int)$db->fetchRow("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
$registry = $om->get(Registry::class);
$db->beginTransaction();
try {
    $id = $bindings->create($definition);
    $check($stats()['mode'] === 'disabled' && isset($management->topics()[$topic]), 'disabled but discoverable');
    $check(array_keys($catalog->sample($topic)) === ['sku', 'count', 'processed', 'zone'], 'catalog');
    $fields = $om->get(Fields::class)->list([$topic]);
    $check($fields['data.count']['type'] === 'number' && $fields['data.processed']['type'] === 'boolean', 'designer');
    $reject(fn () => $bindings->create($definition));
    $reject(fn () => $bindings->setMode($id, 1, 'unknown'));
    $events->dispatch($name, $event);
    $check(!$stats()['last_seen'], 'disabled means no capture');
    $bindings->setMode($id, 1, 'observe');
    $events->dispatch($name, $event);
    $check($stats()['last_result'] === 'observed' && !$rows(), 'dry observation');
    $bindings->setMode($id, 2, 'active');
    $events->dispatch(strtoupper($name), $event);
    $check($stats()['last_result'] === 'no_match' && !$rows(), 'no subscriber');
    $endpoint = $management->save([
        'name' => 'Picking', 'topics' => [$topic], 'store_id' => $storeId, 'enabled' => 1,
        'url' => 'https://example.org/warehouse', 'secret' => bin2hex(random_bytes(32)),
    ]);
    $registry->_resetState();
    $events->dispatch($name . '_other', $event);
    $before = $selects();
    for ($i = 0; $i < 1000; $i++) {
        $events->dispatch('another_event', $event);
    }
    $check($selects() === $before && !$rows(), 'unrelated dispatches do not read the database');
    $events->dispatch($name, ['processed' => 'invalid'] + $event);
    $events->dispatch($name, ['item' => ['store_id' => 0] + $sample['item']] + $event);
    $events->dispatch($name, ['item' => ['store_id' => 65535] + $sample['item']] + $event);
    $check((int)$stats()['skipped'] === 3 && !$rows(), 'invalid data and unknown stores stay local');
    $events->dispatch($name, $event);
    $deliveries = $rows();
    $check(count($deliveries) === 1 && $stats()['last_result'] === 'queued', 'one matching delivery');
    $decrypt = $om->get(EncryptorInterface::class);
    $body = $decrypt->decrypt($deliveries[0]['payload']);
    $eventData = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    $check($eventData['event'] === $topic && $eventData['store_id'] === $storeId
        && $eventData['data'] === $expected, 'scope and typed payload');
    $check(!str_contains($body, 'never-send') && !str_contains(json_encode($stats()), 'never-send'), 'privacy');
    $management->test($endpoint, $topic);
    $check(count($rows()) === 2 && (int)$rows()[1]['synthetic'] === 1, 'synthetic test');
    $empty = ['event_name' => 'sync_finished', 'label' => 'Sync', 'alias' => 'finished',
        'mapping' => 'source = @event : string'];
    $check($bindings->preview($empty, '{}')['data'] === ['source' => 'sync_finished'], 'empty event preview');
    $emptyId = $bindings->create($empty);
    $bindings->setMode($emptyId, 1, 'observe');
    $events->dispatch('sync_finished');
    $check((int)$bindings->all()[0]['matched'] === 1, 'empty Magento event observed');
    $old = $registry->matching($name);
    $bindings->setMode($id, 3, 'disabled');
    $om->get(Capture::class)->dispatch($old, $event);
    $events->dispatch($name, $event);
    $check(count($rows()) === 2 && (int)$stats()['matched'] === 3, 'revision fencing');
} finally {
    $db->rollBack();
    $registry->_resetState();
}
$check(!$rows() && !$bindings->all() && !isset($catalog->topics()[$topic]), 'transactional cleanup');
fwrite(STDOUT, "$count native event checks passed.\n");
