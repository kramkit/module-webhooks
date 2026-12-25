<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\Http\DnsResolver;
use KramKit\Webhooks\Model\Http\Sender;
use KramKit\Webhooks\Model\Storage;
use KramKit\Webhooks\Model\Validation\Gate;
use KramKit\Webhooks\Model\Validation\Maintenance;
use KramKit\Webhooks\Model\Validation\Rules;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run on a disposable Magento store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$store = (int)array_key_first($om->get(StoreManagerInterface::class)->getStores());
$storage = $om->get(Storage::class);
$db = $storage->db();
$dns = new class extends DnsResolver {
    /** @var string[] Public addresses for this fixture. */
    public array $answers = ['8.8.8.8'];

    /** @var int Host lookups. */
    public int $calls = 0;

    public function __construct()
    {
    }

    public function resolve(string $host): array
    {
        ++$this->calls;
        return $this->answers;
    }
};
$sender = new class extends Sender {
    /** @var array */
    public array $replies = [];

    /** @var array */
    public array $received = [];

    public function __construct()
    {
    }

    public function validateAction(
        array $config,
        string $requestId,
        string $topic,
        string $body,
        int $timeoutMs
    ): array {
        $this->received[] = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        $value = array_shift($this->replies);
        $field = $topic === Rules::CART ? 'requested_qty' : 'fulfillment_route';
        $signature = hash_hmac('sha256', "kramkit.modify.v1\n$requestId\n$topic\n$field\n$value", $config['secret']);
        $reply = ['request_id' => $requestId, 'decision' => 'modify', 'field' => $field,
            'value' => $value, 'signature' => $value === 'invalid' ? 'invalid' : 'v1=' . $signature];
        if ($value === 'deny') {
            $reply = ['request_id' => $requestId, 'decision' => 'deny'];
        }
        return [
            'status' => 200, 'error' => '', 'retry_after' => 0, 'body' => json_encode($reply, JSON_THROW_ON_ERROR),
        ];
    }
};
$maintenance = $om->create(Maintenance::class, ['dns' => $dns]);
$rules = $om->create(Rules::class, ['maintenance' => $maintenance]);
$gate = $om->create(Gate::class, ['sender' => $sender, 'rules' => $rules]);
if (!$store || $rules->all() || $rules->bypassed() || $rules->history()) {
    throw new RuntimeException('Start with an empty validation installation.');
}
$count = 0;
$check = static function (bool $result, string $label) use (&$count): void {
    if (!$result) {
        throw new RuntimeException('Failed response change check ' . $label);
    }
    ++$count;
};
$reject = static function (callable $call) use ($check): void {
    try {
        $call();
    } catch (LocalizedException) {
        $check(true, 'rejected');
        return;
    }
    $check(false, 'unexpected approval');
};
$config = [
    'name' => 'Allocation', 'url' => 'https://example.org/allocate', 'secret' => bin2hex(random_bytes(32)),
    'mode' => 'disabled', 'store_id' => $store, 'position' => 1, 'timeout_ms' => 900,
];
$cart = ['event' => Rules::CART, 'change_field' => 'requested_qty'] + $config;
$order = ['event' => Rules::ORDER, 'change_field' => 'fulfillment_route', 'route_codes' => 'north, south, invalid']
    + $config;
foreach ([
    ['change_field' => 'price'] + $cart, ['route_codes' => 'west'] + $cart,
    ['change_field' => 'requested_qty'] + $order,
    ['route_codes' => 'north,north'] + $order, ['route_codes' => ''] + $order, ['route_codes' => 'a,<b>'] + $order,
] as $invalid) {
    $reject(fn () => $rules->save($invalid));
}
$run = static fn (bool $eligible = true) => $gate->check(
    Rules::CART,
    $store,
    static fn () => ['requested_qty' => 10, 'requested_sku' => 'MUG', 'items' => []],
    'MUG',
    $eligible
);
$submit = static fn () => $gate->check(Rules::ORDER, $store, static fn () => ['items' => []]);
$db->beginTransaction();
try {
    $id = $rules->save($cart);
    $sender->replies = [1];
    $check($gate->test($id, 1) === 'test_modify' && !$run(), 'disabled synthetic test');
    $check($sender->received[0]['change_field'] === 'requested_qty', 'permission advertised');
    $edit = ['validator_id' => $id] + $cart;
    $rules->save(['revision' => 1, 'mode' => 'observe'] + $edit);
    $sender->replies = [4];
    $check(!$run() && $rules->history($id)[0]['outcome'] === 'would_modify', 'observation');
    $rules->save(['revision' => 2, 'mode' => 'open'] + $edit);
    $sender->replies = [4];
    $check(!$run(false) && $rules->history($id)[0]['outcome'] === 'fail_open', 'unsupported addition');
    $check(!isset($sender->received[2]['change_field']), 'unsupported additions advertise no writable field');
    $rules->save(['position' => 2, 'mode' => 'closed'] + $cart);
    $sender->replies = [7, 3];
    $check($run() === ['requested_qty' => 3], 'strictest reduction');
    $sender->replies = [3, 7];
    $check($run() === ['requested_qty' => 3], 'independent of priority');
    $check(
        array_unique(array_column(array_column($sender->received, 'data'), 'requested_qty')) === [3, 10],
        'every enforcing rule receives original data'
    );
    $sender->replies = [3, 'deny'];
    $reject($run);
    $sender->replies = [5, 20];
    $reject($run);
    $orderId = $rules->save(['mode' => 'open'] + $order);
    $sender->replies = ['invalid'];
    $check(!$submit() && $rules->history($orderId)[0]['reason'] === 'bad_signature', 'bad signature ignored');
    $rules->save(['position' => 2, 'mode' => 'open'] + $order);
    $sender->replies = ['north', 'north'];
    $check($submit() === ['fulfillment_route' => 'north'], 'route agreement');
    $sender->replies = ['south', 'north'];
    $reject($submit);
    $check($rules->history()[0]['reason'] === 'route_conflict', 'conflict blocks even with fail open');
    $history = json_encode($rules->history(), JSON_THROW_ON_ERROR);
    $check(!str_contains($history, 'north') && !str_contains($history, 'MUG')
        && !str_contains($history, $config['secret']), 'journal never stores responses or values');
} finally {
    $db->rollBack();
}
$check(!$rules->all() && !$rules->history(), 'transactional cleanup');
fwrite(STDOUT, "$count controlled response checks passed.\n");
