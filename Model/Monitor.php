<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\AdminNotification\Model\Inbox;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Monitor
{
    /**
     * Initialize the Monitor services.
     *
     * @param Storage $storage Injected Storage service.
     * @param Inbox $inbox Injected Inbox service.
     * @param Settings $settings Injected Settings service.
     * @param AlertEmail $email Injected transactional email service.
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Inbox $inbox,
        private readonly Settings $settings,
        private readonly AlertEmail $email
    ) {
    }

    /**
     * Record a task heartbeat.
     *
     * @param string $task Scheduled task name.
     * @param string $note Optional heartbeat note.
     */
    public function beat(string $task, string $note = ''): void
    {
        $this->storage->db()->insertOnDuplicate($this->storage->heartbeat, [
            'task' => $task, 'last_seen' => gmdate('Y-m-d H:i:s'), 'note' => $note,
        ], ['last_seen', 'note']);
    }

    /**
     * Retrieve the latest heartbeat for each task.
     *
     * @return array
     */
    public function heartbeats(): array
    {
        $db = $this->storage->db();
        return $db->fetchAssoc($db->select()->from($this->storage->heartbeat));
    }

    /**
     * Check whether a task heartbeat has expired.
     *
     * @param string $task Scheduled task name.
     * @param int $seconds Maximum heartbeat age in seconds.
     * @return bool
     */
    public function stale(string $task, int $seconds): bool
    {
        $beat = $this->heartbeats()[$task]['last_seen'] ?? '';
        return $beat < gmdate('Y-m-d H:i:s', time() - $seconds);
    }

    /**
     * Find the age of the oldest due delivery.
     *
     * @return int
     */
    public function oldestAge(): int
    {
        $db = $this->storage->db();
        $eligible = $this->storage->dispatchCondition(gmdate('Y-m-d H:i:s'));
        $oldest = $db->fetchOne($db->select()->from(['d' => $this->storage->deliveries], ['MIN(d.available_at)'])
            ->join(['e' => $this->storage->endpoints], 'e.endpoint_id=d.endpoint_id', [])
            ->where("d.status = 'sending' OR (d.status IN ('pending', 'retry') AND " . $eligible . ')'));
        return $oldest ? max(0, time() - strtotime($oldest . ' UTC')) : 0;
    }

    /**
     * Summarize delivery health for enabled endpoints.
     *
     * @return array
     */
    public function health(): array
    {
        $db = $this->storage->db();
        $rows = $db->fetchAll($db->select()->from(['e' => $this->storage->endpoints], [
            'endpoint_id', 'name', 'failures', 'blocked_until', 'retry_after_until',
            'last_alert', 'last_success', 'policy',
        ])->joinLeft(
            ['d' => $this->storage->deliveries],
            "d.endpoint_id=e.endpoint_id AND d.status IN ('pending','retry','sending','failed')",
            [
                'failed' => "SUM(CASE WHEN d.status='failed' THEN 1 ELSE 0 END)",
                'oldest' => "MIN(CASE WHEN d.status <> 'failed' THEN d.available_at END)",
            ]
        )->where('e.enabled = 1')->group('e.endpoint_id'));
        $beats = $this->heartbeats();
        $now = gmdate('Y-m-d H:i:s');
        foreach ($rows as &$row) {
            $row['age'] = $row['oldest'] ? max(0, time() - strtotime($row['oldest'] . ' UTC')) : 0;
            $row['issues'] = [];
            if ((string)$row['blocked_until'] > $now) {
                $row['issues'][] = (string)__('Automatic pause until %1 UTC', $row['blocked_until']);
            }
            if ((string)$row['retry_after_until'] > $now) {
                $row['issues'][] = (string)__('Receiver requested a pause until %1 UTC', $row['retry_after_until']);
            }
            if ((int)$row['failed']) {
                $row['issues'][] = (string)__('%1 failed deliveries', $row['failed']);
            }
            if ($row['age'] >= 300) {
                $row['issues'][] = (string)__('Oldest due delivery is %1 minutes late', (int)($row['age'] / 60));
                if (($beats['dispatch']['last_seen'] ?? '') < gmdate('Y-m-d H:i:s', time() - 300)) {
                    $row['issues'][] = (string)__('Dispatch cron heartbeat missing');
                }
            }
            if (!empty($beats['dispatch']['note'])) {
                $row['issues'][] = (string)__('Broker fallback active. Check the consumer and queue connection.');
            }
        }
        return $rows;
    }

    /**
     * Notify administrators about endpoint health issues.
     */
    public function notify(): void
    {
        $this->beat('monitor');
        $now = time();
        $cutoff = gmdate('Y-m-d H:i:s', $now - 3600);
        foreach ($this->health() as $row) {
            if (!$this->settings->read($row)['alert'] || !$row['issues']
                || (string)$row['last_alert'] > $cutoff) {
                continue;
            }
            $endpointId = (int)$row['endpoint_id'];
            $summary = implode('. ', $row['issues']) . '.';
            $recorded = $this->storage->atomic(
                function (AdapterInterface $db) use ($endpointId, $summary, $cutoff, $now): bool {
                    // Claim the shared cooldown before filing the notice so concurrent runs cannot duplicate it.
                    $updated = $db->update($this->storage->endpoints, [
                        'last_alert' => gmdate('Y-m-d H:i:s', $now),
                    ], [
                        'endpoint_id = ?' => $endpointId,
                        'enabled = ?' => 1,
                        '(last_alert IS NULL OR last_alert <= ?)' => $cutoff,
                    ]);
                    if (!$updated) {
                        return false;
                    }
                    $this->inbox->addMajor(
                        (string)__('KramKit Webhooks needs attention for endpoint #%1', $endpointId),
                        $summary . ' ' . (string)__('Open System > Tools > KramKit Webhooks.')
                    );
                    return true;
                }
            );
            if ($recorded) {
                $this->email->send($endpointId, $summary);
            }
        }
    }

    /**
     * Aggregate delivery attempts over the selected period.
     *
     * @param int $endpointId Endpoint identifier.
     * @param int $days Number of days to include.
     * @return array
     */
    public function analytics(int $endpointId = 0, int $days = 7): array
    {
        $db = $this->storage->db();
        $days = max(1, min(30, $days));
        $from = gmdate('Y-m-d 00:00:00', time() - ($days - 1) * 86400);
        $base = $db->select()->from(['a' => $this->storage->attempts], [])
            ->where('a.created_at >= ?', $from);
        if ($endpointId > 0) {
            $base->join(['d' => $this->storage->deliveries], 'a.delivery_row_id=d.id', [])
                ->where('d.endpoint_id = ?', $endpointId);
        }
        $daily = $db->fetchAssoc((clone $base)->columns([
            'day' => 'DATE(a.created_at)', 'total' => 'COUNT(*)',
            'ok' => 'SUM(CASE WHEN a.http_status BETWEEN 200 AND 299 THEN 1 ELSE 0 END)',
            'avg_ms' => 'ROUND(AVG(a.duration_ms))',
        ])->group('day')->order('day'));
        $volume = array_sum(array_column($daily, 'total'));
        $success = array_sum(array_column($daily, 'ok'));
        // Nearest rank from the high end skips only floor(N / 20) rows.
        $p95 = $volume ? (int)$db->fetchOne((clone $base)->columns(['duration_ms' => 'a.duration_ms'])
            ->order('a.duration_ms DESC')->limit(1, intdiv((int)$volume, 20))) : 0;
        return [
            'days' => $daily, 'total' => $volume, 'success' => $success,
            'rate' => $volume ? round(100 * $success / $volume, 2) : null, 'p95' => $p95,
        ];
    }
}
