<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use KramKit\Webhooks\Model\Http\DeliveryOptions;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

class Queue
{
    private const LEASE_SECONDS = 180;
    private const MAINTENANCE_LIMIT = 10;
    private const RESULT_FIELDS = ['route_version', 'policy', 'failures', 'retry_after_until'];

    /**
     * Initialize the Queue services.
     *
     * @param Storage $storage Injected Storage service.
     * @param RetryPolicy $policy Injected RetryPolicy service.
     * @param Settings $settings Injected Settings service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly RetryPolicy $policy,
        private readonly Settings $settings
    ) {
    }

    /**
     * Build the update fields for a canceled delivery.
     *
     * @param string $reason Cancellation reason code.
     * @return array
     */
    public function cancellation(string $reason): array
    {
        return [
            'status' => 'canceled',
            'payload' => null,
            'replay_until' => null,
            'lease_token' => null,
            'error_code' => $reason,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * Select one ready lane per destination without scanning other backlogs.
     *
     * @param ?int $only Optional endpoint identifier to restrict processing.
     * @param ?string $queuedBefore Latest allowed broker dispatch time in UTC.
     * @return array
     */
    public function lanes(?int $only = null, ?string $queuedBefore = null): array
    {
        $db = $this->storage->db();
        $date = gmdate('Y-m-d H:i:s');
        $ready = [];
        foreach (['pending', 'retry', 'sending'] as $status) {
            $due = $db->select()->from(['d' => $this->storage->deliveries], 'id')
                ->where('d.endpoint_id = e.endpoint_id')->where('d.status = ?', $status)
                ->where('d.available_at <= ?', $date)->limit(1);
            $ready[$status] = 'EXISTS (' . $due . ')';
        }
        // A paused destination must still be able to recover expired leases.
        $query = $db->select()->from(['e' => $this->storage->endpoints], ['endpoint_id'])
            ->where($ready['sending'] . ' OR (' . $this->storage->dispatchCondition($date)
                . ' AND (' . $ready['pending'] . ' OR ' . $ready['retry'] . '))')
            ->order(['e.last_claim ASC', 'e.endpoint_id ASC']);
        if ($only !== null) {
            $query->where('e.endpoint_id = ?', $only);
        }
        if ($queuedBefore !== null) {
            $query->where('e.last_queued IS NULL OR e.last_queued <= ?', $queuedBefore);
        }
        return array_map('intval', $db->fetchCol($query));
    }

    /**
     * Claim one due delivery under the endpoint lock.
     *
     * @param ?int $only Optional endpoint identifier to restrict processing.
     * @return ?array
     */
    public function claim(?int $only = null): ?array
    {
        $lanes = $only === null ? $this->lanes() : [$only];
        for ($pass = 0; $lanes && $pass < self::MAINTENANCE_LIMIT; $pass++) {
            $recheck = [];
            foreach ($lanes as $id) {
                $result = $this->storage->atomic(fn (AdapterInterface $db) => $this->claimOne($db, $id));
                if (is_array($result)) {
                    return $result;
                }
                if ($result) {
                    $recheck[] = $id;
                }
            }
            // Reacquire the lock and read fresh circuit and quota state after maintenance.
            $lanes = $recheck;
        }
        return null;
    }

    /**
     * Claim under an endpoint lock or report whether maintenance made progress.
     *
     * @param AdapterInterface $db Transactional connection.
     * @param int $id Endpoint identifier.
     * @return array|bool A claimed row, true after cleanup, or false when idle.
     */
    private function claimOne(AdapterInterface $db, int $id): array|bool
    {
        $endpoint = $this->storage->endpoint($id, true, [
            ...self::RESULT_FIELDS, 'enabled', 'blocked_until', 'rate_window', 'rate_used', 'connection',
        ]);
        if (!$endpoint) {
            return false;
        }
        $now = time();
        $date = gmdate('Y-m-d H:i:s', $now);
        $table = $this->storage->deliveries;
        $state = $this->laneState($id, $date);
        if ($state['expires'] !== null && $state['expires'] <= $date) {
            $expired = $db->fetchRow($db->select()->from($table, [
                'id', 'attempts', 'cycle_attempts', 'lease_token', 'endpoint_id', 'route_version',
                'first_delivered_at', 'replay_until',
            ])->where('endpoint_id = ?', $id)->where('status = ?', 'sending')
                ->where('available_at <= ?', $date)->order(['available_at ASC', 'id ASC'])->limit(1)->forUpdate());
            return $expired && $this->record($expired, $endpoint, 0, 'lease_expired', 0, 0);
        }
        if (!(int)$endpoint['enabled'] || (string)$endpoint['blocked_until'] > $date
            || (string)$endpoint['retry_after_until'] > $date) {
            return false;
        }
        $policy = $this->settings->read($endpoint);
        $window = intdiv($now, 60);
        $used = $window === (int)$endpoint['rate_window'] ? (int)$endpoint['rate_used'] : 0;
        if ($policy['rate'] && $used >= $policy['rate']) {
            return false;
        }
        $ids = array_filter([$state['pending'], $state['retry']]);
        if (!$ids || (int)$state['active'] >= $policy['parallel']) {
            return false;
        }
        // At most two primary keys. Prefer a retry when both are due at the same time.
        $next = $db->select()->from($table)->where('id IN (?)', $ids)->where('endpoint_id = ?', $id)
            ->where('status IN (?)', ['pending', 'retry'])->where('available_at <= ?', $date);
        if (count($ids) > 1) {
            $next->order(['available_at ASC', 'status DESC'])->limit(1);
        }
        $row = $db->fetchRow($next->forUpdate());
        if (!$row) {
            return false;
        }
        if ((int)$row['route_version'] !== (int)$endpoint['route_version']) {
            $db->update($table, $this->cancellation('route_changed'), ['id = ?' => $row['id']]);
            return true;
        }
        if ($row['first_delivered_at'] !== null && (string)$row['replay_until'] <= $date) {
            $this->forget(['id = ?' => $row['id']]);
            return true;
        }
        $lease = [
            'status' => 'sending', 'attempts' => (int)$row['attempts'] + 1,
            'cycle_attempts' => (int)$row['cycle_attempts'] + 1,
            'lease_token' => bin2hex(random_bytes(16)),
            'available_at' => gmdate('Y-m-d H:i:s', $now + self::LEASE_SECONDS), 'updated_at' => $date,
        ];
        $db->update($this->storage->endpoints, [
            'last_claim' => (int)(microtime(true) * 1000000),
            'rate_window' => $window, 'rate_used' => $used + 1,
        ], ['endpoint_id = ?' => $id]);
        $db->update($table, $lease, ['id = ?' => $row['id']]);
        return $lease + $row + [
            'connection' => $endpoint['connection'],
            'replay_hours' => $policy['replay_hours'],
            'transport' => array_intersect_key($policy, DeliveryOptions::DEFAULTS),
        ];
    }

    /**
     * Read lease statistics and one indexed candidate per due state under the endpoint lock.
     *
     * @param int $id Locked endpoint identifier.
     * @param string $date UTC eligibility cutoff.
     * @return array
     */
    private function laneState(int $id, string $date): array
    {
        $db = $this->storage->db();
        $table = $this->storage->deliveries;
        $due = $db->select()->from($table, 'id')->where('endpoint_id = ?', $id)
            ->where('available_at <= ?', $date)->order(['available_at ASC', 'id ASC'])->limit(1);
        $columns = ['active' => 'COUNT(*)', 'expires' => 'MIN(available_at)'];
        foreach (['pending', 'retry'] as $status) {
            $columns[$status] = new Expression('(' . (clone $due)->where('status = ?', $status) . ')');
        }
        // A caller-owned transaction may already have a snapshot from before the endpoint lock.
        return $db->fetchRow($db->select()->from($table, $columns)
            ->where('endpoint_id = ?', $id)->where('status = ?', 'sending')
            ->forUpdate($db->getTransactionLevel() > 1));
    }

    /**
     * Record the result of a claimed delivery.
     *
     * @param array $job Claimed delivery row.
     * @param array $result Delivery result fields.
     * @param int $durationMs Attempt duration in milliseconds.
     * @return bool
     */
    public function finish(#[\SensitiveParameter] array $job, array $result, int $durationMs): bool
    {
        return $this->storage->atomic(function (AdapterInterface $db) use ($job, $result, $durationMs) {
            $endpoint = $this->storage->endpoint((int)$job['endpoint_id'], true, self::RESULT_FIELDS);
            if (!$endpoint) {
                return false;
            }
            return $this->record(
                $job,
                $endpoint,
                $result['status'],
                $result['error'],
                $result['retry_after'],
                $durationMs
            );
        });
    }

    /**
     * Persist the attempt and update endpoint failure metrics.
     *
     * @param array $job Claimed delivery row.
     * @param array $endpoint Stored endpoint row.
     * @param int $status Delivery HTTP status.
     * @param string $error Fixed error code.
     * @param int $retryAfter Requested retry delay in seconds.
     * @param int $durationMs Attempt duration in milliseconds.
     * @return bool
     */
    private function record(
        #[\SensitiveParameter] array $job,
        #[\SensitiveParameter] array $endpoint,
        int $status,
        string $error,
        int $retryAfter,
        int $durationMs
    ): bool {
        $db = $this->storage->db();
        $now = time();
        $date = gmdate('Y-m-d H:i:s', $now);
        $policy = $this->settings->read($endpoint);
        $changes = [
            'http_status' => $status,
            'error_code' => $error,
            'updated_at' => $date,
            'available_at' => $date,
            'lease_token' => null,
        ];
        $success = $status >= 200 && $status < 300;
        $redelivery = !empty($job['first_delivered_at']);
        $sameRoute = (int)$endpoint['route_version'] === (int)$job['route_version'];
        if ($redelivery) {
            // A manual redelivery is a single attempt. Its result never revokes the original acceptance.
            $changes['status'] = 'delivered';
            if (!$sameRoute || !$policy['replay_hours'] || (string)$job['replay_until'] <= $date) {
                $changes['replay_until'] = null;
                $changes['payload'] = null;
            }
        } elseif ($success) {
            $changes['status'] = 'delivered';
            // A longer window enabled during transmission only applies to future claims.
            $hours = min($policy['replay_hours'], $job['replay_hours'] ?? 0);
            if ($sameRoute && $hours > 0) {
                $changes['first_delivered_at'] = $date;
                $changes['replay_until'] = gmdate('Y-m-d H:i:s', $now + 3600 * $hours);
            } else {
                $changes['payload'] = null;
            }
        } elseif (!$sameRoute) {
            $changes = $this->cancellation('route_changed') + $changes;
        } else {
            $delay = $this->policy->delay(
                (int)$job['cycle_attempts'],
                $status,
                $error,
                $retryAfter,
                $policy['attempt_limit']
            );
            if ($delay !== null) {
                $delay += random_int(0, min(30, intdiv($delay, 10)));
            }
            $changes['status'] = $delay === null ? 'failed' : 'retry';
            $changes['available_at'] = gmdate('Y-m-d H:i:s', $now + ($delay ?? 0));
        }
        $updated = $db->update($this->storage->deliveries, $changes, [
            'id = ?' => $job['id'],
            'status = ?' => 'sending',
            'lease_token = ?' => $job['lease_token'],
        ]);
        if (!$updated) {
            return false;
        }
        if ($sameRoute) {
            $failures = $success ? 0 : (int)$endpoint['failures'] + 1;
            $metrics = ['failures' => $failures];
            if ($retryAfter > 0 && in_array($status, [429, 503], true)) {
                // Other in-flight responses can arrive out of order. Never shorten a receiver's pause.
                $until = gmdate('Y-m-d H:i:s', $now + min(3600, $retryAfter));
                if ($until > (string)$endpoint['retry_after_until']) {
                    $metrics['retry_after_until'] = $until;
                }
            }
            if ($success) {
                $metrics += ['blocked_until' => null, 'last_success' => $date];
            } elseif ($policy['threshold'] && $failures >= $policy['threshold']) {
                $metrics['blocked_until'] = gmdate('Y-m-d H:i:s', $now + $policy['cooldown']);
            }
            $db->update($this->storage->endpoints, $metrics, ['endpoint_id = ?' => $job['endpoint_id']]);
        }
        $db->insert($this->storage->attempts, [
            'delivery_row_id' => $job['id'],
            'attempt_no' => $job['attempts'],
            'redelivery' => (int)$redelivery,
            'http_status' => $status,
            'error_code' => $error,
            'duration_ms' => $durationMs,
            'created_at' => $date,
        ]);
        return true;
    }

    /**
     * Shorten existing replay windows under the endpoint lock. They can never be extended.
     *
     * @param int $endpointId
     * @param int $hours
     * @return void
     */
    public function restrictReplay(int $endpointId, int $hours): void
    {
        $where = ['endpoint_id = ?' => $endpointId, 'replay_until IS NOT NULL'];
        if (!$hours) {
            $this->forget($where);
            return;
        }
        $seconds = min(168, max(0, $hours)) * 3600;
        $limit = "DATE_ADD(first_delivered_at, INTERVAL $seconds SECOND)";
        $this->storage->db()->update($this->storage->deliveries, [
            'replay_until' => new Expression("LEAST(replay_until, $limit)"),
        ], $where);
        $this->forget($where + ['replay_until <= ?' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Purge expired ciphertext in bounded, indexed batches, including paused destinations.
     *
     * @return int
     */
    public function purgeReplays(): int
    {
        $db = $this->storage->db();
        $date = gmdate('Y-m-d H:i:s');
        $ids = $db->fetchCol($db->select()->from($this->storage->deliveries, 'id')
            ->where('replay_until <= ?', $date)->order('replay_until ASC')->limit(5000));
        return $ids ? $this->forget(['id IN (?)' => $ids, 'replay_until <= ?' => $date]) : 0;
    }

    /**
     * Withdraw unsent replays while preserving the original success and any in-flight lease.
     *
     * @param array $where
     * @return int
     */
    private function forget(array $where): int
    {
        return (int)$this->storage->db()->update($this->storage->deliveries, [
            'payload' => null, 'replay_until' => null,
            'status' => new Expression("IF(status = 'pending', 'delivered', status)"),
        ], $where);
    }

    /**
     * Delete expired delivery history in bounded batches.
     *
     * @return int
     */
    public function clean(): int
    {
        $db = $this->storage->db();
        $total = 0;
        foreach ([30 => ['delivered', 'canceled'], 90 => ['failed']] as $days => $statuses) {
            $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
            // Bound each index scan before merging delivery states, even after a long cron outage.
            $queries = [];
            foreach ($statuses as $status) {
                $oldest = $db->select()->from($this->storage->deliveries, ['id', 'updated_at'])
                    ->where('status = ?', $status)->where('updated_at < ?', $cutoff)
                    ->order(['updated_at ASC', 'id ASC'])->limit(2000);
                $queries[] = '(' . $oldest . ')';
            }
            $candidates = $db->select()->union($queries, Select::SQL_UNION_ALL);
            $ids = $db->fetchCol($db->select()->from(['expired' => $candidates], 'id')
                ->order(['updated_at ASC', 'id ASC'])->limit(2000));
            if ($ids) {
                $total += $db->delete($this->storage->deliveries, [
                    'id IN (?)' => $ids,
                    'status IN (?)' => $statuses,
                    'updated_at < ?' => $cutoff,
                ]);
            }
        }
        return $total;
    }
}
