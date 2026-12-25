<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Monitor;
use KramKit\Webhooks\Model\Publisher;
use KramKit\Webhooks\Model\Queue;
use KramKit\Webhooks\Model\Storage;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run from a disposable Magento installation with all other workers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$storage = $om->get(Storage::class);
$db = $storage->db();
$management = $om->get(Management::class);
$queue = $om->get(Queue::class);
$monitor = $om->get(Monitor::class);
$publisher = $om->get(Publisher::class);
if ($management->endpoints()) {
    throw new RuntimeException('Use an empty Webhooks installation.');
}
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$input = [
    'name' => 'Primary', 'url' => 'https://primary.example.org/hooks', 'enabled' => 1, 'store_id' => 0,
    'topics' => ['order.created', 'stock.updated'], 'secret' => bin2hex(random_bytes(32)),
    'settings' => ['threshold' => 0, 'alert' => 0],
];
$success = ['status' => 204, 'error' => '', 'retry_after' => 0];
$busy = ['status' => 429, 'error' => 'http_error', 'retry_after' => 120];
$past = '2001-01-01 00:00:00';
$expire = static fn (array $job) => $db->update(
    $storage->deliveries,
    ['available_at' => $past],
    ['id = ?' => $job['id']]
);
$db->beginTransaction();
try {
    $id = $management->save($input);
    $other = $management->save(['name' => 'Secondary', 'url' => 'https://secondary.example.org/'] + $input);
    $check($publisher->hasSubscribers(['invoice.created', 'stock.updated'], null), 'multiple topics');
    $check(!$publisher->hasSubscribers([], 0), 'empty subscription query');
    $check(!$publisher->hasSubscribers(['order', 'ORDER.CREATED', 'stock.update'], 0), 'exact subscriptions');

    for ($i = 1; $i <= 20; $i++) {
        $management->test($id);
        $queue->finish($queue->claim($id), $success, $i);
    }
    $check($monitor->analytics()['p95'] === 19 && $monitor->analytics($id)['p95'] === 19, 'nearest rank at 20');
    for ($i = 0; $i < 5; $i++) {
        $management->test($id);
    }
    $first = $queue->claim($id);
    $late = $queue->claim($id);
    $shorter = $queue->claim($id);
    $expired = $queue->claim($id);
    $check(!$queue->claim($id), 'full concurrency budget');
    $check($queue->finish($first, $busy, 21), 'accept rate limit');
    $pause = $storage->endpoint($id)['retry_after_until'];
    $check($pause > gmdate('Y-m-d H:i:s', time() + 100), 'destination pause');
    $check($monitor->analytics()['p95'] === 20, 'nearest rank at 21');
    $queue->finish($shorter, ['status' => 503, 'retry_after' => 5] + $busy, 2);
    $queue->finish($late, $success, 1);
    $check($storage->endpoint($id)['retry_after_until'] === $pause, 'out-of-order responses preserve pause');
    $check(!$queue->claim($id) && !$queue->lanes($id), 'direct and global workers honor pause');
    $health = array_column($monitor->health(), 'issues', 'endpoint_id');
    $check(str_contains(implode(' ', $health[$id]), $pause), 'visible receiver deadline');
    $db->update($storage->deliveries, ['available_at' => $past], [
        'endpoint_id = ?' => $id, 'status = ?' => 'pending',
    ]);
    $check($monitor->oldestAge() === 0, 'receiver pause does not cause a false broker fallback');
    $management->test($other);
    $check($queue->lanes() === [$other], 'only the affected destination pauses');
    $active = $queue->claim();
    $check((int)$active['endpoint_id'] === $other && $queue->finish($active, $success, 1), 'healthy lane drains');
    $expire($expired);
    $check($monitor->oldestAge() > 180, 'overdue lease still counts during a receiver pause');
    $check($queue->lanes() === [$id] && !$queue->claim(), 'paused lane still reclaims expired leases');
    $check(!$queue->finish($expired, $success, 2), 'reject stale completion');
    $check($management->delivery((int)$expired['id'])['status'] === 'retry', 'expired send is retryable');

    $db->update($storage->endpoints, [
        'retry_after_until' => $past, 'last_queued' => gmdate('Y-m-d H:i:s'),
    ], ['endpoint_id = ?' => $id]);
    $check(!$queue->lanes(queuedBefore: $past) && $queue->lanes() === [$id], 'broker cutoff only');
    $lease = $queue->claim($id);
    $expire($lease);
    $management->test($id);
    $next = $queue->claim();
    $check($next && $next['id'] !== $lease['id'], 'expired lease does not stall ready work');
    $check(!$queue->finish($lease, $busy, 2), 'stale rate limit ignored');
    $check($queue->finish($next, $success, 1), 'complete after maintenance');
    $management->test($id);
    $management->test($id);
    $oldest = $db->fetchOne($db->select()->from($storage->deliveries, 'MIN(id)')
        ->where('endpoint_id = ?', $id)->where('status = ?', 'pending'));
    $db->update($storage->deliveries, ['route_version' => 0], ['id = ?' => $oldest]);
    $next = $queue->claim($id);
    $check($next && $management->delivery((int)$oldest)['status'] === 'canceled', 'stale route does not stall work');
    $queue->finish($next, ['status' => 503, 'retry_after' => 9000] + $busy, 2);
    $pause = strtotime($storage->endpoint($id)['retry_after_until'] . ' UTC');
    $check($pause <= time() + 3600 && $pause > time() + 3500, 'service pause capped at one hour');

    $edit = ['endpoint_id' => $id, 'revision' => 1, 'secret' => bin2hex(random_bytes(32)),
        'url' => 'https://replacement.example.org/'] + $input;
    $management->save($edit);
    $check(!$storage->endpoint($id)['retry_after_until'], 'new route has no old receiver pause');
    $management->test($id);
    $management->test($other);
    $db->update($storage->endpoints, ['last_claim' => 0], ['endpoint_id IN (?)' => [$id, $other]]);
    $one = $queue->claim();
    $management->test($id);
    $two = $queue->claim();
    $check((int)$one['endpoint_id'] === $id && (int)$two['endpoint_id'] === $other, 'fair global scheduling');
    $management->save(['revision' => 2, 'secret' => bin2hex(random_bytes(32)),
        'url' => 'https://third.example.org/'] + $edit);
    $queue->finish($one, $busy, 2);
    $check(!$storage->endpoint($id)['retry_after_until'], 'old route response cannot pause replacement');
    $queue->finish($two, $success, 2);
    $management->test($id);
    $management->test($id);
    $retry = $queue->claim($id);
    $queue->finish($retry, ['retry_after' => 0] + $busy, 1);
    $db->update($storage->deliveries, ['available_at' => $past], [
        'endpoint_id = ?' => $id, 'status IN (?)' => ['pending', 'retry'],
    ]);
    $check($queue->claim($id)['id'] === $retry['id'], 'retry wins equal timestamps');
} finally {
    $db->rollBack();
}
$check(!$management->endpoints(), 'fixture rolled back');
fwrite(STDOUT, "$checks resilience checks passed.\n");
