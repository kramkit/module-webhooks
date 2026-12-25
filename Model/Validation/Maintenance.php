<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Validation;

use KramKit\Webhooks\Model\Http\DnsResolver;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use KramKit\Webhooks\Model\Storage;

class Maintenance
{
    /**
     * Prepare validation destinations outside shopper requests.
     *
     * @param Storage $storage
     * @param DnsResolver $dns
     * @param EndpointPolicy $policy
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly DnsResolver $dns,
        private readonly EndpointPolicy $policy
    ) {
    }

    /**
     * Invalidate the entire snapshot on a lookup failure or a single unsafe answer.
     *
     * @param string $host Validated public hostname.
     * @return array
     */
    public function resolve(string $host): array
    {
        $empty = ['addresses' => null, 'expires_at' => null];
        try {
            $addresses = array_values(array_unique($this->dns->resolve($host)));
            if (!$addresses || count($addresses) > 32) {
                return $empty;
            }
            foreach ($addresses as $address) {
                if (!$this->policy->isPublicAddress($address)) {
                    return $empty;
                }
            }
            return [
                'addresses' => json_encode($addresses, JSON_THROW_ON_ERROR),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + 180),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Refresh each host once per run and remove expired diagnostic records in bounded batches.
     *
     * @return void
     */
    public function execute(): void
    {
        $db = $this->storage->db();
        $table = $this->storage->validators;
        $rows = $db->fetchAll($db->select()->from($table, ['validator_id', 'revision', 'host'])
            ->where('mode <> ?', 'disabled')
            ->where('expires_at IS NULL OR expires_at <= ?', gmdate('Y-m-d H:i:s', time() + 90)));
        $answers = [];
        foreach ($rows as $row) {
            $host = $row['host'];
            $answers[$host] ??= $this->resolve($host);
            $db->update($table, $answers[$host], [
                'validator_id = ?' => $row['validator_id'], 'revision = ?' => $row['revision'],
            ]);
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - 604800);
        $ids = $db->fetchCol($db->select()->from($this->storage->decisions, 'id')
            ->where('created_at < ?', $cutoff)->order('created_at ASC')->limit(5000));
        if ($ids) {
            $db->delete($this->storage->decisions, ['id IN (?)' => $ids, 'created_at < ?' => $cutoff]);
        }
    }
}
