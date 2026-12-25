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
    /** @var string Controlled decision. */
    public string $reply = 'allow';

    /** @var array Captured test requests. */
    public array $calls = [];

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
        $this->calls[] = [$config['url'], $topic, $timeoutMs, $config['resolved_addresses'], $body];
        $reply = ['request_id' => $requestId, 'decision' => $this->reply];
        return match ($this->reply) {
            'timeout' => ['status' => 0, 'error' => 'timeout', 'retry_after' => 0],
            'limited' => ['status' => 429, 'error' => 'http_error', 'retry_after' => 600],
            'malformed' => ['status' => 200, 'error' => '', 'body' => 'private-provider-text', 'retry_after' => 0],
            default => [
                'status' => 200, 'error' => '', 'retry_after' => 0, 'body' => json_encode($reply, JSON_THROW_ON_ERROR),
            ],
        };
    }
};
$maintenance = $om->create(Maintenance::class, ['dns' => $dns]);
$rules = $om->create(Rules::class, ['maintenance' => $maintenance]);
$gate = $om->create(Gate::class, ['sender' => $sender, 'rules' => $rules]);
if (!$store || $rules->all() || $rules->bypassed() || $rules->history()) {
    throw new RuntimeException('Use an empty validation installation with a storefront and no emergency bypass.');
}
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed validation check ' . $label);
    }
    ++$checks;
};
$denied = static function (callable $run, string $label) use ($check): void {
    try {
        $run();
    } catch (LocalizedException $e) {
        $check(!str_contains($e->getMessage(), 'private'), $label);
        return;
    }
    $check(false, $label);
};
$input = [
    'name' => 'Paris inventory', 'mode' => 'observe', 'event' => 'cart.add', 'position' => 1,
    'url' => 'https://checks.example.org/private-path', 'secret' => bin2hex(random_bytes(32)),
    'bearer' => bin2hex(random_bytes(16)), 'store_id' => 0, 'timeout_ms' => 2000, 'sku_prefix' => 'ABC-',
];
$built = 0;
$build = static function () use (&$built): array {
    ++$built;
    return ['requested_sku' => 'ABC-1', 'requested_qty' => 2, 'items' => []];
};
$run = static fn () => $gate->check('cart.add', $store, $build, 'ABC-1');
$db->beginTransaction();
try {
    $run();
    $check(!$built && !$sender->calls, 'no rule, no payload or network');
    $selects = static fn (): int => (int)$db->fetchRow("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
    $before = $selects();
    for ($i = 0; $i < 50; ++$i) {
        $run();
    }
    $check($selects() === $before, 'empty scope adds no further queries in this request');
    $rules->_resetState();
    $run();
    $check($selects() === $before + 1, 'next request reloads configuration');
    $invalid = ['position' => 4, 'store_id' => -1, 'mode' => 'bypass', 'timeout_ms' => 2001, 'event' => 'custom'];
    foreach ($invalid as $key => $value) {
        $denied(fn () => $rules->save([$key => $value] + $input), 'reject ' . $key);
    }
    $dns->answers[] = '127.0.0.1';
    $denied(fn () => $rules->save($input), 'mixed DNS answer rejected');
    $dns->answers = ['8.8.8.8'];
    $id = $rules->save($input);
    $edit = ['validator_id' => $id, 'revision' => 1, 'url' => '', 'secret' => '', 'bearer' => ''] + $input;
    $denied(fn () => $rules->save(['url' => 'https://new.example.org/'] + $edit), 'fresh credentials required');
    $gate->check('cart.add', $store, $build, 'OTHER-1');
    $check(!$built && !$sender->calls, 'skip unrelated SKU before snapshot');
    $sender->reply = 'deny';
    $count = $dns->calls;
    $run();
    $check($rules->history($id)[0]['outcome'] === 'would_deny', 'observation never blocks');
    $check($dns->calls === $count && $sender->calls[0][3] === ['8.8.8.8'], 'checkout uses DNS snapshot');
    $check($sender->calls[0][2] <= 1500 && $sender->calls[0][2] > 0, 'action budget caps rule timeout');
    $rules->save(['mode' => 'open'] + $edit);
    $denied(fn () => $rules->save($edit), 'stale revision');
    $denied($run, 'binding rejection with fail open');
    $sender->reply = 'malformed';
    $run();
    $check($rules->history($id)[0]['outcome'] === 'fail_open', 'technical failure can proceed');
    $rules->save(['revision' => 2, 'mode' => 'closed'] + $edit);
    $sender->reply = 'timeout';
    for ($i = 0; $i < 3; ++$i) {
        $denied($run, 'timeout fails closed');
    }
    $sent = count($sender->calls);
    $denied($run, 'paused fail closed');
    $check(count($sender->calls) === $sent && $rules->history($id)[0]['reason'] === 'paused', 'breaker skips HTTPS');
    $where = ['validator_id = ?' => $id];
    $db->update($storage->validators, ['blocked_until' => '2001-01-01 00:00:00'], $where);
    $sender->reply = 'allow';
    $run();
    $check(!(int)$rules->all()[0]['failures'] && !$rules->all()[0]['blocked_until'], 'successful probe resumes');
    $sender->reply = 'limited';
    $denied($run, 'rate limited');
    $delay = strtotime($rules->all()[0]['blocked_until'] . ' UTC') - time();
    $check($delay >= 295 && $delay <= 300, 'receiver pause cap');
    $db->update($storage->validators, ['expires_at' => '2001-01-01 00:00:00', 'blocked_until' => null], $where);
    $sent = count($sender->calls);
    $denied($run, 'expired DNS');
    $check(count($sender->calls) === $sent && $rules->history($id)[0]['reason'] === 'dns_expired', 'no stale pins');
    $maintenance->execute();
    $sender->reply = 'allow';
    $run();
    $check(count($sender->calls) === $sent + 1, 'cron refreshed the addresses');
    $local = $rules->save(['store_id' => $store, 'mode' => 'open', 'url' => 'https://local.example.org/'] + $input);
    $built = 0;
    $sender->calls = [];
    $run();
    $check($built === 1 && count($sender->calls) === 2, 'one snapshot shared by global and local rules');
    $check($sender->calls[0][0] === 'https://local.example.org/', 'store rule wins equal priority');
    $check(count($rules->active('cart.add', 0)) === 1, 'store scope isolation');
    $rules->save(['mode' => 'observe', 'validator_id' => $local, 'revision' => 1, 'store_id' => $store] + $edit);
    $sender->calls = [];
    $sender->reply = 'deny';
    $denied($run, 'enforcement before observation');
    $check(count($sender->calls) === 1 && $sender->calls[0][0] === $input['url'], 'stop after first denial');
    $safe = json_encode([$rules->all(), $rules->history()], JSON_THROW_ON_ERROR);
    $private = [$input['secret'], $input['bearer'], 'private-path', 'private-provider-text', 'ABC-1', '8.8.8.8'];
    foreach ($private as $text) {
        $check(!str_contains($safe, $text), 'no sensitive data in operator output');
    }
    $denied(fn () => $gate->test($id, 3), 'synthetic test requires a disabled rule');
    $sender->reply = 'allow';
    $denied(
        fn () => $gate->check('cart.add', $store, static fn () => throw new RuntimeException('private'), 'ABC-2'),
        'closed mode rejects unavailable snapshots'
    );
    $check($rules->history($id)[0]['reason'] === 'snapshot', 'invalid snapshot has a fixed reason');
    $rules->disable($local, 2);
    $rules->disable($id, 3);
    $check(!$rules->active('cart.add', $store), 'emergency stop');
    $denied(fn () => $gate->test($id, 3), 'synthetic test rejects stale revisions');
    $sender->calls = [];
    $sender->reply = 'deny';
    $check($gate->test($id, 4) === 'test_deny', 'synthetic denial');
    $sample = json_decode($sender->calls[0][4], true, 8, JSON_THROW_ON_ERROR);
    $check($sample['test'] === true && $sample['data']['requested_qty'] === 1, 'explicit test marker');
    $sender->reply = 'allow';
    $check($gate->test($id, 4) === 'test_allow', 'synthetic approval');
    $sender->reply = 'limited';
    $check($gate->test($id, 4) === 'test_error', 'synthetic transport error');
    $check(!$rules->all()[0]['blocked_until'] && !$rules->active('cart.add', $store), 'test cannot promote a rule');
    $db->update($storage->decisions, ['created_at' => '2001-01-01 00:00:00'], $where);
    $maintenance->execute();
    $check(!$rules->history($id) && $rules->history($local), 'targeted retention');
} finally {
    $db->rollBack();
}
$check(!$rules->all() && !$rules->history(), 'rollback');
$id = $rules->save(['mode' => 'closed'] + $input);
try {
    $sender->reply = 'timeout';
    $sender->calls = [];
    for ($attempt = 1; $attempt <= 4; ++$attempt) {
        $gate->_resetState();
        $db->beginTransaction();
        try {
            $denied($run, 'transactional cart rejection');
        } finally {
            $db->rollBack();
        }
        $history = $rules->history($id);
        $reason = $attempt === 4 ? 'paused' : 'timeout';
        $check(count($history) === $attempt && $history[0]['reason'] === $reason, 'decision survives cart rollback');
        $check((int)$rules->all()[0]['failures'] === min(3, $attempt), 'failure counter survives cart rollback');
    }
    $check(count($sender->calls) === 3, 'fourth cart request skips the failing receiver');
} finally {
    $db->delete($storage->decisions, ['validator_id = ?' => $id]);
    $db->delete($storage->validators, ['validator_id = ?' => $id]);
    $db->delete($storage->audit, ['reference LIKE ?' => 'validator/' . $id . '/%']);
}
$check(!$rules->all() && !$rules->history(), 'committed fixture cleanup');
fwrite(STDOUT, "$checks synchronous validation checks passed.\n");
