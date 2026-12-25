<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\EndpointEditor;
use KramKit\Webhooks\Model\Http\Sender;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Publisher;
use KramKit\Webhooks\Model\Queue;
use KramKit\Webhooks\Model\Storage;
use KramKit\Webhooks\Model\Worker;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run this fixture only from the root of a disposable Magento store.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
$storage = $om->get(Storage::class);
$db = $storage->db();
$management = $om->get(Management::class);
$queue = $om->get(Queue::class);
$publisher = $om->get(Publisher::class);
$encryptor = $om->get(EncryptorInterface::class);
$store = (int)array_key_first($om->get(StoreManagerInterface::class)->getStores());
if (!$store || $management->endpoints()) {
    throw new RuntimeException('Use an empty Webhooks installation with at least one storefront and stop its workers.');
}
$sender = new class extends Sender {
    /**
     * @var array[] Requests captured by the fake transport.
     */
    public array $requests = [];

    /**
     * @var int HTTP response status the fake transport returns.
     */
    public int $status = 503;

    public function __construct()
    {
    }
    public function send(
        string $url,
        string $secret,
        string $bearer,
        string $deliveryId,
        string $topic,
        string $body
    ): array {
        $this->requests[] = compact('url', 'secret', 'bearer', 'deliveryId', 'topic', 'body');
        return [
            'status' => $this->status,
            'error' => $this->status === 204 ? '' : 'http_error',
            'retry_after' => 0,
        ];
    }
};
$worker = new Worker($queue, $om->get(EndpointEditor::class), $encryptor, $sender);
$checks = 0;
$check = static function (bool $success, string $label) use (&$checks): void {
    if (!$success) {
        throw new RuntimeException('Failed check ' . $label);
    }
    $checks++;
};
$reject = static function (callable $action) use ($check): void {
    try {
        $action();
        $check(false, 'invalid operation was accepted');
    } catch (LocalizedException) {
        $check(true, 'operation rejected');
    }
};
$input = [
    'name' => 'Entrepôt 東京',
    'store_id' => $store,
    'topics' => ['order.created', 'stock.updated'],
    'enabled' => 1,
    'url' => 'https://hooks.example.org/private-path?ref=hidden',
    'secret' => bin2hex(random_bytes(32)),
    'bearer' => bin2hex(random_bytes(18)),
];
$fixtures = [];
try {
    $reject(fn () => $management->save(['url' => 'http://localhost'] + $input));
    $reject(fn () => $management->save(['store_id' => 'invalid'] + $input));
    $reject(fn () => $management->save(['secret' => 'short'] + $input));
    $reject(fn () => $management->save(['bearer' => "a\nb"] + $input));
    $reject(fn () => $management->save(['topics' => ['webhook.test']] + $input));
    $id = $fixtures[] = $management->save($input);
    $edit = ['endpoint_id' => $id, 'revision' => 1, 'url' => '', 'secret' => '', 'bearer' => ''] + $input;
    $reject(fn () => $management->save(['url' => 'https://other.example.org/'] + $edit));
    $all = $fixtures[] = $management->save(['store_id' => 0, 'name' => 'Global'] + $input);
    $stored = json_encode([$storage->endpoint($id), $management->endpoints()], JSON_THROW_ON_ERROR);
    foreach (['private-path', $input['secret'], $input['bearer']] as $secret) {
        $check(!str_contains($stored, $secret), 'connection privacy');
    }
    $publisher->publish('stock.updated', 0, ['sku' => 'CAFÉ-57']);
    $publisher->publish('invoice.created', $store, ['entity_id' => 11]);
    $publisher->publish('order.created', $store, ['entity_id' => 12]);
    $publisher->publish('order.created', $store, ['entity_id' => 12]);
    $check($management->history($all, '', 1)['total'] === 2, 'all stores and deduplication');
    $history = $management->history($id, 'pending', 1);
    $check($history['total'] === 1 && !isset($history['items'][0]['payload']), 'exact store and private history');
    $check($management->endpoints()[0]['pending'] === 2, 'endpoint counts');
    $rowId = (int)$history['items'][0]['id'];
    foreach ($management->history($all, '', 1)['items'] as $other) {
        $management->cancel((int)$other['id']);
    }
    $management->save(['enabled' => 0] + $edit);
    $reject(fn () => $management->save($edit));
    $reject(fn () => $management->test($id));
    $publisher->publish('order.created', $store, ['entity_id' => 13]);
    $check($management->history($id, '', 1)['total'] === 1, 'pause suppresses new messages');
    $management->cancel((int)$management->history($all, 'pending', 1)['items'][0]['id']);
    $check($queue->claim() === null, 'paused backlog');
    $management->save(['revision' => 2] + $edit);
    $check($worker->run(3) === 1, 'one due job and delayed retry');
    $check($management->delivery($rowId)['status'] === 'retry', 'server error scheduled');
    $check(
        $sender->requests[0]['secret'] === $input['secret'] && $sender->requests[0]['bearer'] === $input['bearer'],
        'preserved credentials'
    );
    $reject(fn () => $management->retry($rowId));
    $due = static fn () => $db->update(
        $storage->deliveries,
        ['available_at' => '2001-01-01 00:00:00'],
        ['id = ?' => $rowId]
    );
    for ($i = 2; $i <= 5; $i++) {
        $due();
        $check($worker->run(1) === 1, 'automatic retries');
    }
    $check($management->delivery($rowId)['status'] === 'failed', 'retry limit');
    $management->retry($rowId);
    $sender->status = 204;
    $worker->run();
    $check($management->delivery($rowId)['status'] === 'delivered', 'manual recovery');
    $check(count($management->attempts($rowId)) === 6, 'retained attempt history');
    $check(count(array_unique(array_column($sender->requests, 'body'))) === 1, 'immutable body');
    $check(count(array_unique(array_column($sender->requests, 'deliveryId'))) === 1, 'stable delivery id');
    $check(
        $db->fetchOne($db->select()->from($storage->deliveries, 'payload')->where('id = ?', $rowId)) === null,
        'body erased'
    );
    $reject(fn () => $management->cancel($rowId));
    $management->test($id);
    $lease = $queue->claim();
    $check($lease['topic'] === 'webhook.test' && $queue->claim() === null, 'exclusive lease');
    $db->update($storage->deliveries, ['available_at' => '2001-01-01 00:00:00'], ['id = ?' => $lease['id']]);
    $check($queue->claim() === null && $management->counts()['retry'] === 1, 'interrupted delivery recovered');
    $check(
        !$queue->finish($lease, ['status' => 204, 'error' => '', 'retry_after' => 0], 1),
        'stale completion rejected'
    );
    $management->test($id);
    $sender->status = 401;
    $worker->run();
    $check($management->counts()['failed'] === 1, 'permanent failure');
    $management->test($id);
    $inFlight = $queue->claim();
    $management->test($id);
    $management->save(['revision' => 3, 'clear_bearer' => 1, 'secret' => bin2hex(random_bytes(32)),
        'url' => 'https://next.example.org/'] + $edit);
    $queue->finish($inFlight, ['status' => 500, 'error' => 'http_error', 'retry_after' => 0], 10);
    $check($management->counts()['canceled'] === 7 && $queue->claim() === null, 'route change fencing');
    $db->update($storage->deliveries, ['updated_at' => '2001-01-01 00:00:00'], ['id = ?' => $rowId]);
    $check($queue->clean() === 1 && !$management->attempts($rowId), 'retention and cascade');
    $publisher->publishBatch('stock.updated', 0, array_fill(0, 205, ['sku' => 'TÉ-3', 'qty' => 7]));
    $check($management->history($all, 'pending', 1)['total'] === 205, 'chunked stock batch');
    $check(count($management->history($all, 'pending', 11)['items']) === 5, 'last page');
    $check($management->history($id, 'pending', 1)['total'] === 0, 'global stock excluded from store view');
    fwrite(STDOUT, "$checks integration checks passed.\n");
} finally {
    if ($fixtures) {
        $db->delete($storage->endpoints, ['endpoint_id IN (?)' => $fixtures]);
    }
}
