<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Validation;

use KramKit\Webhooks\Model\Audit;
use KramKit\Webhooks\Model\Http\AuthConfig;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use KramKit\Webhooks\Model\Storage;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Store\Model\StoreManagerInterface;

class Rules implements ResetAfterRequestInterface
{
    public const CART = 'cart.add';
    public const ORDER = 'order.place';
    public const MODES = ['disabled', 'observe', 'open', 'closed'];

    /** @var array<string, bool> Store and event pairs with no active rules in the current request. */
    private array $emptyScopes = [];

    /**
     * Discard negative lookups between requests and on configuration writes.
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->emptyScopes = [];
    }

    /**
     * Keep blocking validator settings independent of asynchronous subscriptions.
     *
     * @param Storage $storage
     * @param EncryptorInterface $crypt
     * @param EndpointPolicy $policy
     * @param AuthConfig $auth
     * @param StoreManagerInterface $stores
     * @param Maintenance $maintenance
     * @param Audit $audit
     * @param DeploymentConfig $deployment
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly EncryptorInterface $crypt,
        private readonly EndpointPolicy $policy,
        private readonly AuthConfig $auth,
        private readonly StoreManagerInterface $stores,
        private readonly Maintenance $maintenance,
        private readonly Audit $audit,
        private readonly DeploymentConfig $deployment
    ) {
    }

    /**
     * Check the operational emergency switch without a database query.
     *
     * @return bool
     */
    public function bypassed(): bool
    {
        return in_array($this->deployment->get('kramkit_webhooks/disable_validation'), [true, 1, '1'], true);
    }

    /**
     * Return at most three checks per scope, placing observations after enforcing rules.
     *
     * @param string $event
     * @param int $storeId
     * @return array
     */
    public function active(string $event, int $storeId): array
    {
        $key = $event . '/' . $storeId;
        if (isset($this->emptyScopes[$key]) || $this->bypassed()) {
            return [];
        }
        $db = $this->storage->db();
        $rows = $db->fetchAll($db->select()->from($this->storage->validators, [
            'validator_id', 'revision', 'mode', 'sku_prefix', 'timeout_ms', 'connection', 'host',
            'change_field', 'route_codes',
            'addresses', 'expires_at', 'failures', 'blocked_until',
        ])->where('event = ?', $event)->where('store_id IN (?)', [0, $storeId])
            ->where('mode <> ?', 'disabled')->order(['position ASC', 'store_id DESC']));
        if (!$rows) {
            $this->emptyScopes[$key] = true;
            return [];
        }
        $enforce = [];
        $observe = [];
        foreach ($rows as $row) {
            if ($row['mode'] === 'observe') {
                $observe[] = $row;
            } else {
                $enforce[] = $row;
            }
        }
        return array_merge($enforce, $observe);
    }

    /**
     * Return only safe fields to the operator.
     *
     * @return array
     */
    public function all(): array
    {
        $db = $this->storage->db();
        return $db->fetchAll($db->select()->from($this->storage->validators, [
            'validator_id', 'revision', 'name', 'event', 'mode', 'sku_prefix', 'store_id', 'position',
            'timeout_ms', 'host', 'expires_at', 'failures', 'blocked_until', 'change_field', 'route_codes',
        ])->order(['event ASC', 'position ASC', 'store_id DESC']));
    }

    /**
     * Return recent decisions, optionally restricted to one validator.
     *
     * @param int $id
     * @return array
     */
    public function history(int $id = 0): array
    {
        $db = $this->storage->db();
        $select = $db->select()->from($this->storage->decisions)->order('id DESC')->limit(50);
        if ($id > 0) {
            $select->where('validator_id = ?', $id);
        }
        return $db->fetchAll($select);
    }

    /**
     * Open credentials only for a selected rule with a matching hostname.
     *
     * @param array $row
     * @return array
     */
    public function connection(#[\SensitiveParameter] array $row): array
    {
        $config = json_decode($this->crypt->decrypt($row['connection']), true, 8, JSON_THROW_ON_ERROR);
        if ($this->policy->parse($config['url'])['host'] !== $row['host']) {
            throw new \UnexpectedValueException('Invalid validation destination.');
        }
        return $config;
    }

    /**
     * Validate a new revision and refresh DNS before opening the write transaction.
     *
     * @param array $input
     * @return int
     * @throws LocalizedException When settings are invalid or a concurrent edit won.
     */
    public function save(#[\SensitiveParameter] array $input): int
    {
        $this->_resetState();
        $id = $this->number($input['validator_id'] ?? 0, 0, 4294967295);
        $revision = $this->number($input['revision'] ?? 0, 0, 4294967294);
        $db = $this->storage->db();
        $table = $this->storage->validators;
        $old = $id ? $db->fetchRow($db->select()->from($table)->where('validator_id = ?', $id)) : null;
        if (($id && !$old) || (int)($old['revision'] ?? 0) !== $revision) {
            throw new LocalizedException(__('Reload the validator before saving changes.'));
        }
        $data = $this->settings($input) + $this->changes($input);
        $prior = $old ? $this->connection($old) : [];
        $data += $this->credentials($input, $prior);
        if ($data['mode'] !== 'disabled') {
            $data += $this->maintenance->resolve($data['host']);
            if (!$data['addresses']) {
                throw new LocalizedException(__('Check the public DNS records before enabling this validator.'));
            }
        } else {
            $data += ['addresses' => null, 'expires_at' => null];
        }
        $data += ['revision' => $revision + 1, 'failures' => 0, 'blocked_until' => null];
        try {
            return $this->storage->atomic(function () use ($db, $table, $data, $id, $revision) {
                if (!$id) {
                    $db->insert($table, $data);
                    $id = (int)$db->fetchOne('SELECT LAST_INSERT_ID()');
                } elseif (!$db->update($table, $data, ['validator_id = ?' => $id, 'revision = ?' => $revision])) {
                    throw new LocalizedException(__('Reload the validator before saving changes.'));
                }
                $this->audit->record('validator_save', 0, 'validator/' . $id . '/' . $data['revision']);
                return $id;
            });
        } catch (DuplicateException) {
            throw new LocalizedException(__('Choose a free position for this event and store view.'));
        }
    }

    /**
     * Authorize a synthetic request against an exact disabled revision without enabling it.
     *
     * @param int $id
     * @param int $revision
     * @return array
     * @throws LocalizedException When a test is unsafe or the revision changed.
     */
    public function testRule(int $id, int $revision): array
    {
        if ($this->bypassed()) {
            throw new LocalizedException(__('Validation tests are suspended by the emergency switch.'));
        }
        $db = $this->storage->db();
        $row = $db->fetchRow($db->select()->from($this->storage->validators)
            ->where('validator_id = ?', $id)->where('revision = ?', $revision)->where('mode = ?', 'disabled'));
        if (!$row) {
            throw new LocalizedException(__('Reload the rule and confirm that it is disabled before testing.'));
        }
        $this->audit->record('validator_test', 0, 'validator/' . $id . '/' . $revision);
        return $this->maintenance->resolve($row['host']) + $row;
    }

    /**
     * Stop validation even if the receiver is unavailable or credentials cannot be opened.
     *
     * @param int $id
     * @param int $revision
     * @return void
     */
    public function disable(int $id, int $revision): void
    {
        $this->_resetState();
        $this->storage->atomic(function () use ($id, $revision) {
            $updated = $this->storage->db()->update($this->storage->validators, [
                'mode' => 'disabled', 'revision' => $revision + 1, 'addresses' => null, 'expires_at' => null,
                'blocked_until' => null, 'failures' => 0,
            ], ['validator_id = ?' => $id, 'revision = ?' => $revision]);
            if (!$updated) {
                throw new LocalizedException(__('Reload the validator before saving changes.'));
            }
            $this->audit->record('validator_disable', 0, 'validator/' . $id . '/' . ($revision + 1));
        });
    }

    /**
     * Normalize fields that may be shown in Admin.
     *
     * @param array $input
     * @return array
     */
    private function settings(#[\SensitiveParameter] array $input): array
    {
        $name = $this->text($input['name'] ?? '');
        $event = $input['event'] ?? '';
        $mode = $input['mode'] ?? 'disabled';
        $prefix = $this->text($input['sku_prefix'] ?? '');
        $store = $this->number($input['store_id'] ?? null, 0, 65535);
        if ($name === '' || mb_strlen($name) > 100 || mb_strlen($prefix) > 64
            || !in_array($event, [self::CART, self::ORDER], true) || !in_array($mode, self::MODES, true)
            || ($store && !isset($this->stores->getStores()[$store]))) {
            throw new LocalizedException(__('Check the validator name, event, mode, SKU prefix and store view.'));
        }
        return [
            'event' => $event, 'store_id' => $store, 'name' => $name, 'mode' => $mode, 'sku_prefix' => $prefix,
            'position' => $this->number($input['position'] ?? null, 1, 3),
            'timeout_ms' => $this->number($input['timeout_ms'] ?? null, 100, 2000),
        ];
    }

    /**
     * Make each change capability specific to one action and a local allowlist.
     *
     * @param array $input
     * @return array
     */
    private function changes(array $input): array
    {
        $field = $input['change_field'] ?? '';
        $codes = $this->text($input['route_codes'] ?? '');
        if ($field === '' && $codes === '') {
            return ['change_field' => '', 'route_codes' => ''];
        }
        if ($input['event'] === self::CART && $field === 'requested_qty' && $codes === '') {
            return ['change_field' => $field, 'route_codes' => ''];
        }
        if ($input['event'] !== self::ORDER || $field !== 'fulfillment_route') {
            throw new LocalizedException(__('Choose a permitted response field for this action.'));
        }
        $routes = array_map('trim', explode(',', $codes));
        if (count($routes) > 20 || count(array_unique($routes)) !== count($routes)
            || preg_grep('/\A[a-z][a-z0-9_-]{0,31}\z/', $routes, PREG_GREP_INVERT)) {
            throw new LocalizedException(__('Enter 1–20 unique lowercase fulfillment route codes.'));
        }
        return ['change_field' => $field, 'route_codes' => implode(',', $routes)];
    }

    /**
     * Prevent credential reuse after a URL change.
     *
     * @param array $input
     * @param array $prior
     * @return array
     */
    private function credentials(#[\SensitiveParameter] array $input, #[\SensitiveParameter] array $prior): array
    {
        $url = $this->text($input['url'] ?? '');
        try {
            $target = $this->policy->parse($url === '' ? ($prior['url'] ?? '') : $url);
        } catch (\InvalidArgumentException) {
            throw new LocalizedException(__('Enter a public HTTPS URL on port 443 without credentials or a fragment.'));
        }
        $changed = $prior && $target['url'] !== $prior['url'];
        $secret = $input['secret'] ?? '';
        if ($secret === '') {
            $secret = $prior['secret'] ?? '';
        }
        if (!is_string($secret) || !preg_match('/\A[\x21-\x7e]{32,128}\z/', $secret)
            || ($changed && $secret === $prior['secret'])) {
            throw new LocalizedException(__('Enter a new signing secret of 32 to 128 printable characters.'));
        }
        $auth = $this->auth->merge(array_intersect_key($input, ['bearer' => 1, 'clear_bearer' => 1]), $prior, $changed);
        $config = ['url' => $target['url'], 'secret' => $secret] + $auth;
        return [
            'host' => $target['host'],
            'connection' => $this->crypt->encrypt(json_encode($config, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Check text before storage or parsing.
     *
     * @param mixed $value
     * @return string
     */
    private function text(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new LocalizedException(__('Enter plain text without control characters.'));
        }
        return trim($value);
    }

    /**
     * Parse an integer without casting invalid input to a valid default.
     *
     * @param mixed $value
     * @param int $min
     * @param int $max
     * @return int
     */
    private function number(mixed $value, int $min, int $max): int
    {
        $number = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($number === false || $number < $min || $number > $max) {
            throw new LocalizedException(__('Enter a whole number between %1 and %2.', $min, $max));
        }
        return $number;
    }
}
