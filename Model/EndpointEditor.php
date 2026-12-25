<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use KramKit\Webhooks\Model\Design\Designer;
use KramKit\Webhooks\Model\Event\Catalog;
use KramKit\Webhooks\Model\Http\AuthConfig;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class EndpointEditor
{
    /**
     * Initialize the EndpointEditor services.
     *
     * @param Storage $storage Injected Storage service.
     * @param StoreManagerInterface $stores Injected StoreManagerInterface service.
     * @param EndpointPolicy $policy Injected EndpointPolicy service.
     * @param EncryptorInterface $encryptor Injected EncryptorInterface service.
     * @param Settings $settings Injected Settings service.
     * @param AuthConfig $auth Injected AuthConfig service.
     * @param Catalog $catalog Injected Catalog service.
     * @param Router $router Injected Router service.
     * @param Designer $designer Injected Designer service.
     * @param Audit $audit Injected Audit service.
     * @param ResourceConnection $resource Injected ResourceConnection service.
     * @param Queue $queue Injected Queue service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly StoreManagerInterface $stores,
        private readonly EndpointPolicy $policy,
        private readonly EncryptorInterface $encryptor,
        private readonly Settings $settings,
        private readonly AuthConfig $auth,
        private readonly Catalog $catalog,
        private readonly Router $router,
        private readonly Designer $designer,
        private readonly Audit $audit,
        private readonly ResourceConnection $resource,
        private readonly Queue $queue
    ) {
    }

    /**
     * Validate and save an endpoint.
     *
     * @param array $input Submitted field values.
     * @return int
     */
    public function save(#[\SensitiveParameter] array $input): int
    {
        foreach (['endpoint_id','revision','store_id','name','url','secret','enabled'] as $key) {
            if (isset($input[$key]) && !is_scalar($input[$key])) {
                throw new LocalizedException(__('Check the endpoint fields.'));
            }
        }
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120 || preg_match('/[\x00-\x1f\x7f]/u', $name) !== 0) {
            throw new LocalizedException(__('Enter a name of up to 120 characters.'));
        }
        $topics = $input['topics'] ?? [];
        $catalog = $this->catalog->topics();
        if (!is_array($topics) || !$topics || count($topics) > 500) {
            throw new LocalizedException(__('Select at least one event and at most 500.'));
        }
        foreach ($topics as $topic) {
            if (!is_string($topic) || !isset($catalog[$topic]) || strlen($topic) > 120) {
                throw new LocalizedException(__('Select an event from the list.'));
            }
        }
        $topics = array_unique($topics);
        sort($topics);
        $store = $this->number($input['store_id'] ?? null);
        if ($store && !isset($this->stores->getStores()[$store])) {
            throw new LocalizedException(__('Select an existing store view.'));
        }
        $id = $this->number($input['endpoint_id'] ?? 0);
        $revision = $this->number($input['revision'] ?? 0);
        $record = [
            'name' => $name, 'topics' => implode(',', $topics), 'store_id' => $store,
            'enabled' => (int)((string)($input['enabled'] ?? 0) === '1'),
        ];
        return $this->storage->atomic(function (AdapterInterface $db) use ($id, $revision, $record, $input, $topics) {
            $old = $id ? $this->storage->endpoint($id, true) : null;
            if ($id && (!$old || (int)$old['revision'] !== $revision)) {
                throw new LocalizedException(__('This endpoint changed. Reload the page and try again.'));
            }
            $previous = $old ? $this->decode($old['connection']) : [];
            $url = (string)($input['url'] ?? '');
            $secret = (string)($input['secret'] ?? '');
            if ($secret === '') {
                $secret = $previous['secret'] ?? '';
            }
            if (!preg_match('/\A[\x21-\x7e]{32,128}\z/', $secret)) {
                throw new LocalizedException(
                    __('Enter 32 to 128 printable ASCII characters without spaces for the signing secret.')
                );
            }
            try {
                $target = $this->policy->parse($url === '' ? ($previous['url'] ?? '') : $url);
            } catch (\InvalidArgumentException) {
                throw new LocalizedException(
                    __('Enter a public HTTPS URL on port 443 without credentials or a fragment.')
                );
            }
            $changedUrl = $old && $previous['url'] !== $target['url'];
            if ($changedUrl && $secret === $previous['secret']) {
                throw new LocalizedException(__('Enter a new signing secret when changing the delivery URL.'));
            }
            $config = $this->auth->merge($input, $previous, $changedUrl);
            $record['connection'] = $this->seal(['url' => $target['url'], 'secret' => $secret] + $config);
            $record['host'] = $target['host'];
            $record['has_bearer'] = (int)!empty($config['bearer']);
            $oldPolicy = $this->settings->read($old ?? []);
            $policy = $this->settings->normalize(
                $this->decodeArray($input['settings'] ?? []) + $oldPolicy,
                $record['store_id']
            );
            $record['policy'] = json_encode($policy, JSON_THROW_ON_ERROR);
            $oldDesign = $this->router->design($old ?? []);
            $design = $this->designer->normalize(
                $this->decodeArray($input['design_json'] ?? $input['design'] ?? $oldDesign),
                $topics
            );
            $record['design'] = $design ? $this->seal($design) : null;
            $reroute = !$old || $changedUrl || $record['store_id'] !== (int)$old['store_id']
                || $record['topics'] !== $old['topics']
                || $this->settings->scope($policy) !== $this->settings->scope($oldPolicy)
                || $policy['http_method'] !== $oldPolicy['http_method']
                || $policy['payload_format'] !== $oldPolicy['payload_format']
                || $design !== $oldDesign;
            if ($reroute || ($record['enabled'] && !$old['enabled'])
                || ($policy['auto_reconcile'] && !$oldPolicy['auto_reconcile'])) {
                $record['start_order_id'] = (int)$db->fetchOne(
                    $db->select()->from($this->resource->getTableName('sales_order'), 'MAX(entity_id)')
                );
                $record['scan_cursor'] = $record['start_order_id'];
            }
            if (!$old) {
                $db->insert($this->storage->endpoints, $record);
                $id = (int)$db->fetchOne('SELECT LAST_INSERT_ID()');
            } else {
                $this->audit->version($old);
                $record['revision'] = $revision + 1;
                $record['route_version'] = (int)$old['route_version'] + (int)$reroute;
                if ($reroute || !$old['enabled'] || !$policy['threshold']
                    || $previous !== $this->decode($record['connection'])) {
                    $record += ['failures' => 0, 'blocked_until' => null, 'last_alert' => null];
                }
                if ($reroute) {
                    $record['retry_after_until'] = null;
                }
                $db->update($this->storage->endpoints, $record, ['endpoint_id = ?' => $id]);
                if ($reroute || $policy['replay_hours'] < $oldPolicy['replay_hours']) {
                    $this->queue->restrictReplay($id, $reroute ? 0 : (int)$policy['replay_hours']);
                }
                if ($reroute) {
                    $count = $db->update($this->storage->deliveries, $this->queue->cancellation('route_changed'), [
                        'endpoint_id = ?' => $id, 'status IN (?)' => ['pending', 'retry', 'failed'],
                    ]);
                    $this->audit->record('route_changed', $id, 'revision/' . ($revision + 1), (int)$count);
                }
            }
            $this->audit->version($this->storage->endpoint($id));
            $this->audit->record($old ? 'update' : 'create', $id, 'revision/' . ($old ? $revision + 1 : 1));
            return $id;
        });
    }

    /**
     * Return a credential-free authentication summary.
     *
     * @param array $row Stored endpoint row.
     * @return array
     */
    public function authSummary(array $row): array
    {
        return $this->auth->summary($this->decode($row['connection']));
    }

    /**
     * Encrypt connection or design data.
     *
     * @param array $values Values to encrypt.
     * @return string
     */
    private function seal(#[\SensitiveParameter] array $values): string
    {
        return $this->encryptor->encrypt(json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * Decrypt and validate a connection configuration.
     *
     * @param string $encrypted Encrypted connection data.
     * @return array
     */
    public function decode(#[\SensitiveParameter] string $encrypted): array
    {
        $values = json_decode((string)$this->encryptor->decrypt($encrypted), true, 16, JSON_THROW_ON_ERROR);
        if (!isset($values['url'], $values['secret'])) {
            throw new \UnexpectedValueException('Invalid webhook connection data.');
        }
        return $values;
    }

    /**
     * Decode a settings or design object.
     *
     * @param mixed $value Value to validate or decode.
     * @return array
     */
    private function decodeArray(mixed $value): array
    {
        if (is_string($value) && strlen($value) <= 100000) {
            $value = json_decode($value, true, 64);
        }
        if (!is_array($value)) {
            throw new LocalizedException(__('Supply valid JSON for the design and delivery settings.'));
        }
        return $value;
    }

    /**
     * Validate a nonnegative integer field.
     *
     * @param mixed $value Value to validate or decode.
     * @return int
     */
    private function number(mixed $value): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($number === false) {
            throw new LocalizedException(__('Check the endpoint, revision and store view.'));
        }
        return $number;
    }
}
