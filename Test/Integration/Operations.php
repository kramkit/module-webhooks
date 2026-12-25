<?php

declare(strict_types=1);

use KramKit\Webhooks\Block\Adminhtml\Dashboard;
use KramKit\Webhooks\Block\Adminhtml\Delivery;
use KramKit\Webhooks\Model\Audit;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Monitor;
use KramKit\Webhooks\Model\Publisher;
use KramKit\Webhooks\Model\Queue;
use KramKit\Webhooks\Model\Recovery;
use KramKit\Webhooks\Model\Router;
use KramKit\Webhooks\Model\Storage;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store with stopped workers and cron.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$management = $om->get(Management::class);
$storage = $om->get(Storage::class);
$db = $storage->db();
$queue = $om->get(Queue::class);
$monitor = $om->get(Monitor::class);
$audit = $om->get(Audit::class);
$recovery = $om->get(Recovery::class);
$publisher = $om->get(Publisher::class);
$router = $om->get(Router::class);
$inbox = $om->get(ResourceConnection::class)->getTableName('adminnotification_inbox');
if (!$store || $management->endpoints() || $db->getTransactionLevel()) {
    throw new RuntimeException('Start with an empty Webhooks installation and at least one store view.');
}
$checks = 0;
$check = static function (bool $result, string $label) use (&$checks): void {
    if (!$result) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$invalid = static function (callable $operation, string $label) use ($check): void {
    try {
        $operation();
    } catch (LocalizedException) {
        $check(true, $label);
        return;
    }
    $check(false, $label);
};
$config = [
    'name' => 'Atelier · 倉庫', 'store_id' => 0, 'enabled' => 1, 'topics' => ['stock.updated', 'order.created'],
    'url' => 'https://receiver.example.org/' . bin2hex(random_bytes(20)),
    'secret' => bin2hex(random_bytes(32)), 'bearer' => bin2hex(random_bytes(24)),
];
$storeId = (int)$store->getId();
$failure = ['status' => 401, 'error' => 'http_error', 'retry_after' => 0];
$success = ['status' => 204, 'error' => '', 'retry_after' => 0];
$db->beginTransaction();
try {
    $id = $management->save(['settings' => ['threshold' => 2, 'parallel' => 1]] + $config);
    $other = $management->save(['name' => 'Second receiver', 'settings' => ['rate' => 1, 'alert' => 0]] + $config);
    foreach ([$id, $other] as $endpointId) {
        $management->test($endpointId, 'order.created');
        $management->test($endpointId, 'stock.updated');
    }
    $first = $queue->claim($id);
    $check($first && !$queue->claim($id), 'endpoint concurrency cap');
    $check($queue->finish($first, $failure, 340), 'first HTTP failure');
    $check($queue->finish($queue->claim($id), $failure, 470), 'second HTTP failure');
    $management->test($id);
    $check(!$queue->claim($id) && $storage->endpoint($id)['blocked_until'] > gmdate('Y-m-d H:i:s'), 'automatic pause');
    $check($queue->finish($queue->claim($other), $success, 115), 'unaffected destination');
    $check(!$queue->claim($other), 'shared minute limit');
    $db->update($storage->endpoints, ['rate_window' => 0], ['endpoint_id = ?' => $other]);
    $check($queue->finish($queue->claim($other), $success, 95), 'quota reset');
    $metrics = $monitor->analytics($id);
    $check($metrics['total'] === 2 && $metrics['p95'] === 470 && !$metrics['rate'], 'latency and success statistics');
    $dashboard = $om->create(Dashboard::class);
    $today = time();
    $oldDay = gmdate('Y-m-d', $today - 13 * 86400);
    $firstAttempt = ['delivery_row_id = ?' => $first['id']];
    $db->update($storage->attempts, ['created_at' => $oldDay . ' 00:00:00'], $firstAttempt);
    $expected = [1 => 1, 7 => 1, 14 => 2, 30 => 2];
    foreach ($expected as $days => $total) {
        $metrics = $dashboard->getAnalytics($id, $days);
        $dates = array_keys($metrics['days']);
        $check(
            count($dates) === $days && reset($dates) === gmdate('Y-m-d', $today - ($days - 1) * 86400)
                && end($dates) === gmdate('Y-m-d', $today) && $metrics['total'] === $total
                && $metrics['p95'] === 470 && $metrics['max'] === 1,
            $days . '-day UTC chart and selected-endpoint totals'
        );
    }
    $oldDay = gmdate('Y-m-d', $today - 29 * 86400);
    $db->update($storage->attempts, ['created_at' => $oldDay . ' 00:00:00'], $firstAttempt);
    $check(
        $dashboard->getAnalytics($id, 30)['total'] === 2 && $dashboard->getAnalytics($id, 14)['total'] === 1,
        '30-day window includes earlier attempts at its UTC boundary'
    );
    $recent = $dashboard->getAnalytics($id);
    $check(
        count($recent['days']) === 7 && $recent['days'][gmdate('Y-m-d', $today - 86400)] === ['total' => 0, 'ok' => 0],
        'default UTC window includes empty days'
    );
    $request = $dashboard->getRequest();
    $request->setParams(['analytics_days' => ['30']]);
    $check($dashboard->getHistoryFilters()['analytics_days'] === 7, 'malformed window falls back to seven days');
    $request->setParams(['endpoint_id' => (string)$id, 'status' => 'retry', 'page' => '2', 'analytics_days' => '30']);
    $expectedFilters = ['endpoint_id' => $id, 'status' => 'retry', 'page' => 2, 'analytics_days' => 30];
    $check(
        $dashboard->getHistoryFilters() === $expectedFilters
            && $om->create(Delivery::class)->getHistoryFilters() === $expectedFilters,
        'history and delivery details preserve the analytics window and filters'
    );
    $request->setParams(array_fill_keys(array_keys($expectedFilters), null));
    $count = static fn (): int => (int)$db->fetchOne($db->select()->from($inbox, 'COUNT(*)'));
    $before = $count();
    $monitor->notify();
    $monitor->notify();
    $check($count() === $before + 1, 'one Admin inbox warning during cooldown');
    $criteria = ['endpoint_id' => $id, 'store_id' => 0, 'topic' => 'order.created', 'ids' => (string)$first['id']];
    $batch = $recovery->run($criteria);
    $check(count($batch['rows']) === 1 && $batch['queued'] === 0, 'filtered dry run');
    $check(!$recovery->run(['store_id' => $storeId] + $criteria)['rows'], 'store filter');
    $check(!$recovery->run(['to' => gmdate('Y-m-d', time() - 86400)] + $criteria)['rows'], 'date filter');
    $check($recovery->run($criteria, $batch['confirm'])['queued'] === 1, 'confirm exact selection');
    $check(count($management->attempts((int)$first['id'])) === 1, 'attempt history retained');
    $new = $management->delivery((int)$first['id']);
    $check($new['status'] === 'pending' && $new['delivery_id'] === $first['delivery_id'], 'retry identity');
    $db->update($storage->endpoints, ['blocked_until' => null], ['endpoint_id = ?' => $id]);
    $check(
        $queue->finish($queue->claim($id), $success, 85) && !$storage->endpoint($id)['failures'],
        'successful probe resets breaker'
    );

    $profile = $audit->export($id);
    foreach (['url', 'bearer', 'secret'] as $field) {
        $check(
            !str_contains(json_encode($profile, JSON_THROW_ON_ERROR), $config[$field]),
            'portable profile excludes ' . $field
        );
    }
    $copy = $management->portable($profile);
    $check(!$copy['endpoint_id'] && !$copy['enabled'], 'paused import draft');
    $invalid(fn () => $management->portable(['url' => $config['url']] + $profile), 'blocked connection in profile');
    $invalid(fn () => $management->portable(['topics' => [['unexpected']]] + $profile), 'malformed topic rejected');
    $management->save(['name' => 'Revised'] + $management->edit($id));
    $management->restore($id, 1, 2);
    $restored = $management->edit($id);
    $check(
        $restored['name'] === $profile['name'] && !$restored['enabled'] && $restored['revision'] === 3,
        'restore new paused revision'
    );
    $check(count($audit->versions($id)) === 3 && count($audit->recent($id)) >= 7, 'audit and revision history');
    $stock = ['sku' => 'Café-01', 'source_code' => 'default', 'qty' => 5, 'status' => 1];
    $source = $management->save(['name' => 'Source', 'settings' => ['source_code' => 'default']] + $config);
    $check($publisher->write('stock.updated', 0, [$stock], $source) === 1, 'source match');
    $check(!$publisher->write('stock.updated', 0, [['source_code' => 'other'] + $stock], $source), 'source exclusion');
    $stockId = $management->save([
        'name' => 'Stock',
        'topics' => ['stock.reservation_placed'],
        'settings' => ['stock_id' => 2],
    ] + $config);
    $check(!$publisher->write('stock.reservation_placed', 0, [['stock_id' => 1]], $stockId), 'stock exclusion');
    $website = $management->save([
        'name' => 'Site',
        'settings' => ['website_id' => (int)$store->getWebsiteId()],
    ] + $config);
    $check(
        !$publisher->write('order.created', 0, [['entity_id' => 88]], $website),
        'global event excluded from website'
    );
    $check($publisher->write('order.created', $storeId, [['entity_id' => 88]], $website) === 1, 'website match');
    $before = $management->counts();
    $preview = $router->preview('order.created', $storeId, ['customer_id' => 8675309, 'email' => 'secret@example.org']);
    $json = json_encode($preview, JSON_THROW_ON_ERROR);
    $check(!str_contains($json, '8675309') && !str_contains($json, 'secret@example.org'), 'masked simulation');
    $check($before === $management->counts(), 'simulation is read-only');
    $check(
        count(array_filter($preview, static fn (array $row): bool => !$row['matched'])) >= 3,
        'scope and pause explanations'
    );
    // The stale confirmation deliberately aborts the transaction. It is the last operation in this fixture.
    $invalid(fn () => $recovery->run($criteria, $batch['confirm']), 'stale recovery rejected');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $db->rollBack();
    }
}
$check(!$management->endpoints(), 'rollback cleanup');
fwrite(STDOUT, "$checks operations integration checks passed.\n");
