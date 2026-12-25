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
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store with cron and all workers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$storage = $om->get(Storage::class);
$db = $storage->db();
$management = $om->get(Management::class);
$queue = $om->get(Queue::class);
$publisher = $om->get(Publisher::class);
if ($management->endpoints() || $db->getTransactionLevel()) {
    throw new RuntimeException('Use a fresh Webhooks installation.');
}
$sender = new class extends Sender {
    /** @var array Requests captured instead of sending them. */
    public array $calls = [];
    /** @var int Controlled receiver response. */
    public int $status = 204;

    public function __construct()
    {
    }

    public function sendConfigured(array $config, string $deliveryId, string $topic, string $body): array
    {
        $this->calls[] = [$deliveryId, $body, $config['redelivery'] ?? false];
        return ['status' => $this->status, 'error' => $this->status === 204 ? '' : 'http_error', 'retry_after' => 0];
    }
};
$worker = new Worker($queue, $om->get(EndpointEditor::class), $om->get(EncryptorInterface::class), $sender);
$checks = 0;
$check = static function (bool $result, string $label) use (&$checks): void {
    if (!$result) {
        throw new RuntimeException('Failed redelivery check ' . $label);
    }
    ++$checks;
};
$reject = static function (callable $action) use ($check): void {
    try {
        $action();
        $check(false, 'unsafe action accepted');
    } catch (LocalizedException) {
        $check(true, 'action rejected');
    }
};
$input = [
    'name' => 'Events', 'url' => 'https://example.org/hooks', 'store_id' => 0, 'enabled' => 1,
    'topics' => ['order.created', 'order.status_changed', 'order.state_changed'],
    'secret' => bin2hex(random_bytes(32)),
];
$read = static fn (int $id): array => $db->fetchRow(
    $db->select()->from($storage->deliveries)->where('id = ?', $id)
);
$fixtures = [];
try {
    $reject(fn () => $management->save(['settings' => ['replay_hours' => 169]] + $input));
    $reject(fn () => $management->save(['settings' => ['replay_hours' => true]] + $input));
    $endpoint = $fixtures[] = $management->save($input);
    $sample = static function () use ($endpoint, $management, $worker): int {
        $management->test($endpoint);
        $worker->run(1, 5, $endpoint);
        return (int)$management->history($endpoint, '', 1)['items'][0]['id'];
    };
    $default = $sample();
    $check(!$read($default)['payload'] && !$read($default)['replay_until'], 'default erasure');
    $reject(fn () => $management->redeliver($default, 1, 1));
    $edit = ['endpoint_id' => $endpoint, 'secret' => '', 'url' => ''] + $input;
    $management->test($endpoint);
    $lease = $queue->claim($endpoint);
    $management->save(['settings' => ['replay_hours' => 24], 'revision' => 1] + $edit);
    $queue->finish($lease, ['status' => 204, 'error' => '', 'retry_after' => 0], 1);
    $check(!$read((int)$lease['id'])['payload'], 'enabling retention cannot affect an in-flight delivery');
    $id = $sample();
    $original = $read($id);
    $check($original['payload'] && !str_contains($original['payload'], $sender->calls[1][1]), 'encrypted retention');
    $check(!isset($management->delivery($id)['payload']), 'no ciphertext in operator history');
    $reject(fn () => $management->redeliver($id, 1, 1));
    $reject(fn () => $management->redeliver($id, 2, 2));
    $management->redeliver($id, 1, 2);
    $reject(fn () => $management->redeliver($id, 1, 2));
    $check($worker->run(3, 5, $endpoint) === 1, 'single redelivery');
    $check($sender->calls[2] === [$original['delivery_id'], $sender->calls[1][1], true], 'identity and body');
    $check($read($id)['replay_until'] === $original['replay_until'], 'replay cannot extend retention');
    $reject(fn () => $management->redeliver($id, 1, 2));
    $management->redeliver($id, 2, 2);
    $sender->status = 503;
    $check($worker->run(3, 5, $endpoint) === 1, 'redelivery failure schedules no automatic retry');
    $attempts = $management->attempts($id);
    $check((int)$attempts[0]['http_status'] === 503 && (int)$attempts[0]['redelivery'] === 1
        && count($attempts) === 3 && !$attempts[2]['redelivery'], 'attempt history retains the original');
    $check($read($id)['status'] === 'delivered', 'original success preserved');
    $sender->status = 204;
    $management->save(['settings' => ['replay_hours' => 1], 'revision' => 2] + $edit);
    $shorter = $read($id)['replay_until'];
    $check($shorter < $original['replay_until'], 'retention reduction');
    $management->save(['settings' => ['replay_hours' => 48], 'revision' => 3] + $edit);
    $check($read($id)['replay_until'] === $shorter, 'a longer policy applies only to future deliveries');
    $management->redeliver($id, 3, 4);
    $past = ['replay_until' => '2020-01-01 00:00:00'];
    $db->update($storage->deliveries, $past, ['id = ?' => $id]);
    $check($queue->claim($endpoint) === null && !$read($id)['payload'], 'expiry rechecked before claims');
    $expiring = $sample();
    $db->update($storage->deliveries, $past, ['id = ?' => $expiring]);
    $reject(fn () => $management->redeliver($expiring, 1, 4));
    $check($queue->purgeReplays() === 1 && $queue->purgeReplays() === 0, 'bounded idempotent purge');
    $withdrawn = $sample();
    $management->redeliver($withdrawn, 1, 4);
    $management->cancel($withdrawn);
    $check($read($withdrawn)['status'] === 'delivered' && !$read($withdrawn)['payload']
        && $queue->claim($endpoint) === null, 'canceling a replay preserves the original success');
    $routing = $sample();
    $management->redeliver($routing, 1, 4);
    $management->save(['settings' => ['http_method' => 'PATCH'], 'revision' => 4] + $edit);
    $check(!$read($routing)['payload'] && $queue->claim($endpoint) === null, 'route change withdraws pending replay');
    $retained = $sample();
    $management->save(['settings' => ['replay_hours' => 0], 'revision' => 5] + $edit);
    $check(!$read($retained)['payload'] && !$read($retained)['replay_until'], 'opt-out erases prior ciphertext');
    $check((int)$db->fetchOne($db->select()->from($storage->audit, 'COUNT(*)')
        ->where('endpoint_id = ?', $endpoint)->where('action = ?', 'redeliver')) === 5, 'accepted audit count');
    $other = $fixtures[] = $management->save(['name' => 'Status only', 'topics' => ['order.status_changed']] + $input);
    $data = ['entity_id' => 123, 'status' => 'complete', 'state' => 'complete'];
    $selects = static fn (): int => (int)$db->fetchRow("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
    $before = $selects();
    $publisher->publishRelated(1, [
        'order.status_changed' => $data, 'order.state_changed' => $data, 'order.completed' => $data,
    ]);
    $check($selects() === $before + 1, 'one lookup for all simultaneous order topics');
    $rows = $db->fetchAll($db->select()->from($storage->deliveries)->where('synthetic = 0'));
    $check(count($rows) === 3 && count(array_unique(array_column($rows, 'delivery_id'))) === 3
        && count(array_unique(array_column($rows, 'event_id'))) === 2, 'distinct delivery and shared event identities');
    $check(count($management->history($other, '', 1)['items']) === 1, 'topic membership enforced');
} finally {
    if ($fixtures) {
        foreach ([$storage->revisions, $storage->audit, $storage->endpoints] as $table) {
            $db->delete($table, ['endpoint_id IN (?)' => $fixtures]);
        }
    }
}
$check(!$management->endpoints(), 'fixture cleanup');
fwrite(STDOUT, "$checks redelivery and routing checks passed.\n");
