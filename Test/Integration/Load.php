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

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store with stopped workers and cron.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$management = $om->get(Management::class);
$storage = $om->get(Storage::class);
$db = $storage->db();
$mode = $argv[1] ?? '';
$label = 'Local throughput fixture';
$total = match ($argv[2] ?? 'full') {
    'full' => 100000,
    'sample' => 5000,
    default => throw new RuntimeException('Choose full or sample.'),
};
$start = hrtime(true);
if ($mode === 'seed') {
    if ($management->endpoints()) {
        throw new RuntimeException('Start with an empty Webhooks installation.');
    }
    $id = $management->save([
        'name' => $label, 'url' => 'https://load.example.org/fixture', 'secret' => bin2hex(random_bytes(32)),
        'store_id' => 0, 'enabled' => 1, 'topics' => ['stock.updated'], 'settings' => ['alert' => 0],
    ]);
    $publisher = $om->get(Publisher::class);
    $batches = intdiv($total, 1000);
    for ($batch = 0; $batch < $batches; ++$batch) {
        $data = [];
        for ($index = 0; $index < 1000; ++$index) {
            $data[] = [
                'sku' => 'LOAD-' . ($batch * 1000 + $index), 'qty' => $index, 'source_code' => 'default', 'status' => 1,
            ];
        }
        if ($publisher->write('stock.updated', 0, $data, $id) !== count($data)) {
            throw new RuntimeException('Unexpected outbox write count.');
        }
    }
    printf("Queued %d deliveries in %.3f seconds.\n", $total, (hrtime(true) - $start) / 1e9);
    return;
}
$endpoints = $management->endpoints();
if (count($endpoints) !== 1 || $endpoints[0]['name'] !== $label || $endpoints[0]['host'] !== 'load.example.org') {
    throw new RuntimeException('Seed the disposable load fixture first.');
}
$id = (int)$endpoints[0]['endpoint_id'];
if ($mode === 'drain') {
    $sender = new class extends Sender {
        public function __construct()
        {
        }

        public function sendConfigured(array $config, string $deliveryId, string $topic, string $body): array
        {
            $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if ($event['delivery_id'] !== $deliveryId || $topic !== 'stock.updated'
                || !str_starts_with($event['data']['sku'], 'LOAD-')
            ) {
                throw new RuntimeException('Unexpected delivery body.');
            }
            return ['status' => 204, 'error' => '', 'retry_after' => 0];
        }
    };
    $worker = new Worker(
        $om->get(Queue::class),
        $om->get(EndpointEditor::class),
        $om->get(EncryptorInterface::class),
        $sender
    );
    $counters = static fn () => $db->fetchPairs(
        "SHOW SESSION STATUS WHERE Variable_name IN ('Bytes_sent', 'Com_select', 'Questions')"
    );
    $before = $counters();
    $start = hrtime(true);
    $processed = 0;
    do {
        $current = $worker->run(1000, 120, $id);
        $processed += $current;
    } while ($current);
    $elapsed = (hrtime(true) - $start) / 1e9;
    $after = $counters();
    printf("Processed %d attempts in %.3f seconds.\n", $processed, $elapsed);
    foreach ($before as $key => $value) {
        printf("Session %s delta %d\n", $key, $after[$key] - $value);
    }
    return;
}
if ($mode !== 'verify') {
    throw new RuntimeException('Choose seed, drain or verify.');
}
$totals = $db->fetchRow($db->select()->from($storage->deliveries, [
    'total' => 'COUNT(*)', 'deliveries' => 'COUNT(DISTINCT delivery_id)', 'events' => 'COUNT(DISTINCT event_id)',
    'sent' => "SUM(status = 'delivered')", 'attempts' => 'SUM(attempts)', 'bodies' => 'COUNT(payload)',
])->where('endpoint_id = ?', $id));
$attempts = (int)$db->fetchOne($db->select()->from(['a' => $storage->attempts], 'COUNT(*)')
    ->join(['d' => $storage->deliveries], 'a.delivery_row_id = d.id', [])
    ->where('d.endpoint_id = ?', $id)->where('a.http_status = ?', 204)->where('a.attempt_no = ?', 1));
$expectedTotals = [$total, $total, $total, $total, $total, 0];
if (array_map('intval', array_values($totals)) !== $expectedTotals || $attempts !== $total) {
    throw new RuntimeException('Load verification failed. Inspect the disposable queue before retrying.');
}
$storage->atomic(static function () use ($db, $storage, $id, $label): void {
    $db->delete($storage->audit, ['endpoint_id = ?' => $id]);
    $db->delete($storage->revisions, ['endpoint_id = ?' => $id]);
    $db->delete($storage->endpoints, ['endpoint_id = ?' => $id, 'name = ?' => $label]);
});
fwrite(
    STDOUT,
    "Verified $total distinct events, distinct deliveries and single successful attempts. No bodies remain.\n"
);
