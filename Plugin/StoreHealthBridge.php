<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;

class StoreHealthBridge
{
    private const TOPIC = 'kramkit.health_scan_recorded';

    /**
     * Initialize the outbox capture for store health scans.
     *
     * @param OutboxCapture $capture
     */
    public function __construct(private readonly OutboxCapture $capture)
    {
    }

    /**
     * Capture the origin and severity counts of a saved health scan.
     *
     * @param object $subject
     * @param callable $proceed
     * @param array<string,mixed> $report
     * @return int
     */
    public function aroundSave(object $subject, callable $proceed, array $report): int
    {
        if (!$this->capture->hasSubscribers([self::TOPIC], 0)) {
            return $proceed($report);
        }
        return $this->capture->transaction(function () use ($proceed, $report): int {
            $id = $proceed($report);
            $origin = $report['origin'] ?? null;
            $this->capture->publish(self::TOPIC, 0, [
                'entity_id' => $id,
                'origin' => in_array($origin, ['cron', 'cli', 'admin'], true) ? $origin : null,
                'critical' => (int) ($report['critical'] ?? 0), 'warning' => (int) ($report['warning'] ?? 0),
                'unknown' => (int) ($report['unknown'] ?? 0), 'passed' => (int) ($report['passed'] ?? 0),
            ]);
            return $id;
        });
    }
}
