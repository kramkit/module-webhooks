<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

class Audit
{
    /**
     * Initialize the Audit services.
     *
     * @param Storage $storage Injected Storage service.
     * @param UserContextInterface $context Injected UserContextInterface service.
     * @param EncryptorInterface $crypt Injected EncryptorInterface service.
     * @param Router $router Injected Router service.
     * @param Settings $settings Injected Settings service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly UserContextInterface $context,
        private readonly EncryptorInterface $crypt,
        private readonly Router $router,
        private readonly Settings $settings
    ) {
    }

    /**
     * Record an administrative action in the audit log.
     *
     * @param string $action Administrative action name.
     * @param int $endpoint Endpoint identifier.
     * @param string $reference Action reference for the audit log.
     * @param int $count Number of affected records.
     */
    public function record(string $action, int $endpoint = 0, string $reference = '', int $count = 1): void
    {
        $type = match ($this->context->getUserType()) {
            UserContextInterface::USER_TYPE_ADMIN => 'admin',
            UserContextInterface::USER_TYPE_INTEGRATION => 'integration',
            default => PHP_SAPI === 'cli' ? 'cli' : 'system',
        };
        $this->storage->db()->insert($this->storage->audit, [
            'actor' => $type . '/' . (int)$this->context->getUserId(),
            'action' => $action, 'endpoint_id' => $endpoint, 'reference' => $reference,
            'affected' => $count, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Extract a portable endpoint definition without credentials.
     *
     * @param array $endpoint Stored endpoint row.
     * @return array
     */
    public function definition(array $endpoint): array
    {
        return [
            'format' => 1, 'name' => $endpoint['name'], 'store_id' => (int)$endpoint['store_id'],
            'topics' => explode(',', $endpoint['topics']), 'settings' => $this->settings->read($endpoint),
            'design' => $this->router->design($endpoint),
        ];
    }

    /**
     * Store the encrypted endpoint revision.
     *
     * @param array $endpoint Stored endpoint row.
     */
    public function version(array $endpoint): void
    {
        $this->storage->db()->insertOnDuplicate($this->storage->revisions, [
            'endpoint_id' => $endpoint['endpoint_id'], 'revision' => $endpoint['revision'],
            'definition' => $this->crypt->encrypt(json_encode($this->definition($endpoint), JSON_THROW_ON_ERROR)),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ], ['revision']);
    }

    /**
     * Export the current or a saved endpoint revision.
     *
     * @param int $id Record identifier.
     * @param int $revision Endpoint revision number.
     * @return array
     */
    public function export(int $id, int $revision = 0): array
    {
        if (!$revision && ($row = $this->storage->endpoint($id))) {
            $definition = $this->definition($row);
        } else {
            $db = $this->storage->db();
            $value = $db->fetchOne($db->select()->from($this->storage->revisions, 'definition')
                ->where('endpoint_id = ?', $id)->where('revision = ?', $revision));
            if (!$value) {
                throw new LocalizedException(__('Select an existing endpoint revision.'));
            }
            $definition = json_decode($this->crypt->decrypt($value), true, 64, JSON_THROW_ON_ERROR);
        }
        $definition['settings'] += $this->settings->read([]);
        $this->record('export', $id, (string)$revision);
        return $definition;
    }

    /**
     * Retrieve recent audit entries.
     *
     * @param int $id Record identifier.
     * @return array
     */
    public function recent(int $id = 0): array
    {
        $db = $this->storage->db();
        $q = $db->select()->from($this->storage->audit)->order('id DESC')->limit(50);
        if ($id) {
            $q->where('endpoint_id = ?', $id);
        }
        return $db->fetchAll($q);
    }

    /**
     * List saved endpoint revisions.
     *
     * @param int $id Record identifier.
     * @return array
     */
    public function versions(int $id): array
    {
        $db = $this->storage->db();
        return $db->fetchAll($db->select()->from($this->storage->revisions, ['revision', 'created_at'])
            ->where('endpoint_id = ?', $id)->order('revision DESC')->limit(100));
    }
}
