<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;

class OrderExportBridge
{
    private const TOPIC = 'kramkit.order_export_queued';

    /**
     * Initialize the outbox capture for queued export runs.
     *
     * @param OutboxCapture $capture
     */
    public function __construct(private readonly OutboxCapture $capture)
    {
    }

    /**
     * Capture a newly queued export run with its profile and selection counts.
     *
     * @param object $subject
     * @param callable $proceed
     * @param int $profileId
     * @param int $revision
     * @param string $scope
     * @param array<int|string> $orderIds
     * @return int
     */
    public function aroundEnqueue(
        object $subject,
        callable $proceed,
        int $profileId,
        int $revision,
        string $scope,
        array $orderIds = []
    ): int {
        if (!$this->capture->hasSubscribers([self::TOPIC], 0)) {
            return $proceed($profileId, $revision, $scope, $orderIds);
        }
        return $this->capture->transaction(function () use ($proceed, $profileId, $revision, $scope, $orderIds): int {
            $id = $proceed($profileId, $revision, $scope, $orderIds);
            $this->capture->publish(self::TOPIC, 0, [
                'entity_id' => $id, 'profile_id' => $profileId, 'revision' => $revision,
                'scope' => $scope, 'selected_order_count' => count(array_unique($orderIds)),
            ]);
            return $id;
        });
    }
}
