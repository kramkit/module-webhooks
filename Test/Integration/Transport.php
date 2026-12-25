<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\EndpointEditor;
use KramKit\Webhooks\Model\Http\DeliveryOptions;
use KramKit\Webhooks\Model\Http\DnsResolver;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use KramKit\Webhooks\Model\Http\Sender;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Queue;
use KramKit\Webhooks\Model\Storage;
use KramKit\Webhooks\Model\Worker;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store with stopped workers and cron.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$storage = $om->get(Storage::class);
$db = $storage->db();
$management = $om->get(Management::class);
$queue = $om->get(Queue::class);
if ($management->endpoints() || $db->getTransactionLevel()) {
    throw new RuntimeException('Start with an empty Webhooks installation.');
}
$dns = new class extends DnsResolver {
    public function __construct()
    {
    }

    public function resolve(string $host): array
    {
        return ['8.8.8.8'];
    }
};
$sender = new class (new EndpointPolicy(), $dns) extends Sender {
    /** @var array[] Requests observed at the transport boundary without calling the network. */
    public array $requests = [];

    protected function execute(string $url, array $options): ?int
    {
        $this->requests[] = $options;
        $options[CURLOPT_HEADERFUNCTION](null, "HTTP/2 204\r\n");
        $options[CURLOPT_HEADERFUNCTION](null, "\r\n");
        return CURLE_WRITE_ERROR;
    }
};
$worker = new Worker($queue, $om->get(EndpointEditor::class), $om->get(EncryptorInterface::class), $sender);
$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$reject = static function (callable $operation, string $label) use ($check): void {
    try {
        $operation();
    } catch (LocalizedException) {
        $check(true, $label);
        return;
    }
    $check(false, $label);
};
$config = [
    'name' => 'Transport fixture', 'store_id' => 0, 'enabled' => 1, 'topics' => ['order.created'],
    'url' => 'https://receiver.example.org/hook', 'secret' => bin2hex(random_bytes(32)),
];
$reject(fn () => $management->save(['settings' => ['http_method' => 'DELETE']] + $config), 'invalid method');
$reject(fn () => $management->save(['settings' => ['payload_format' => 'xml']] + $config), 'invalid encoding');
$reject(fn () => $management->save(['settings' => ['timeout_ms' => 10001]] + $config), 'invalid timeout');
$check(!$management->endpoints(), 'invalid transport settings leave no endpoint');

$db->beginTransaction();
try {
    $id = $management->save($config);
    $endpoint = $storage->endpoint($id);
    $legacyPolicy = array_diff_key(
        json_decode($endpoint['policy'], true, 8, JSON_THROW_ON_ERROR),
        DeliveryOptions::DEFAULTS
    );
    $db->update(
        $storage->endpoints,
        ['policy' => json_encode($legacyPolicy, JSON_THROW_ON_ERROR)],
        ['endpoint_id = ?' => $id]
    );
    $readDelivery = static fn (string $deliveryId): array => $db->fetchRow(
        $db->select()->from($storage->deliveries)->where('delivery_id = ?', $deliveryId)
    );
    $save = static fn (array $settings): int => $management->save([
        'endpoint_id' => $id, 'revision' => (int)$storage->endpoint($id)['revision'],
        'url' => '', 'secret' => '', 'settings' => $settings,
    ] + $config);
    $route = (int)$endpoint['route_version'];

    $defaultId = $management->test($id);
    $check($worker->run(1, 10, $id) === 1 && $readDelivery($defaultId)['status'] === 'delivered', 'legacy delivery');
    $default = $sender->requests[0];
    $check(
        $default[CURLOPT_POST] && !isset($default[CURLOPT_CUSTOMREQUEST]) && $default[CURLOPT_TIMEOUT_MS] === 10000
            && in_array('Content-Type: application/json', $default[CURLOPT_HTTPHEADER], true),
        'legacy POST and JSON defaults'
    );

    $sameRouteId = $management->test($id);
    $save(['timeout_ms' => '1250']);
    $check((int)$storage->endpoint($id)['route_version'] === $route, 'timeout edit keeps the route');
    $check(
        $worker->run(1, 10, $id) === 1 && $readDelivery($sameRouteId)['status'] === 'delivered',
        'queued delivery preserved after timeout edit'
    );
    $check($sender->requests[1][CURLOPT_TIMEOUT_MS] === 1250, 'stored timeout reaches worker transport');

    $inFlightId = $management->test($id);
    $inFlight = $queue->claim($id);
    $methodId = $management->test($id);
    $save(['http_method' => 'PUT']);
    $check((int)$storage->endpoint($id)['route_version'] === $route + 1, 'method edit increments the route');
    $check($readDelivery($methodId)['error_code'] === 'route_changed' && !$queue->claim($id), 'old method fenced');
    $queue->finish($inFlight, ['status' => 503, 'error' => 'http_error', 'retry_after' => 0], 1);
    $check($readDelivery($inFlightId)['status'] === 'canceled', 'old in-flight attempt cannot retry');

    $formatId = $management->test($id);
    $save(['payload_format' => 'form']);
    $check((int)$storage->endpoint($id)['route_version'] === $route + 2, 'format edit increments the route');
    $check($readDelivery($formatId)['error_code'] === 'route_changed' && !$queue->claim($id), 'old format fenced');
    $formId = $management->test($id);
    $check($worker->run(1, 10, $id) === 1 && $readDelivery($formId)['status'] === 'delivered', 'new form delivery');
    $form = $sender->requests[2];
    parse_str($form[CURLOPT_POSTFIELDS], $fields);
    $check(
        $form[CURLOPT_CUSTOMREQUEST] === 'PUT' && $form[CURLOPT_TIMEOUT_MS] === 1250
            && in_array('Content-Type: application/x-www-form-urlencoded', $form[CURLOPT_HTTPHEADER], true)
            && $fields['delivery_id'] === $formId && $fields['event'] === 'webhook.test',
        'configured method, form and timeout reach worker transport'
    );

    // The rejected edit rolls back its nested scope and must be the last operation in the fixture.
    $reject(fn () => $management->save([
        'endpoint_id' => $id, 'revision' => (int)$storage->endpoint($id)['revision'],
        'url' => 'https://next.example.org/hook', 'secret' => '',
    ] + $config), 'replacement URL requires a different signing secret');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $db->rollBack();
    }
}
$check(!$management->endpoints(), 'rollback cleanup');
fwrite(STDOUT, "$checks transport integration checks passed.\n");
