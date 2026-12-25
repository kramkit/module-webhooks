<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;

class ProductFeedBridge
{
    /**
     * Initialize the outbox capture for feed run outcomes.
     *
     * @param OutboxCapture $capture
     */
    public function __construct(private readonly OutboxCapture $capture)
    {
    }

    /**
     * Capture publication or attention events for subscribed feed runs.
     *
     * @param object $subject
     * @param callable $proceed
     * @param int $id
     * @param int $runId
     * @param string $status
     * @param array<string,mixed> $summary
     * @return void
     */
    public function aroundFinish(
        object $subject,
        callable $proceed,
        int $id,
        int $runId,
        string $status,
        array $summary
    ): void {
        $topic = match ($status) {
            'published' => 'kramkit.feed_published',
            'blocked', 'failed' => 'kramkit.feed_attention',
            default => null,
        };
        if ($topic === null || !$this->capture->hasSubscribers([$topic], null)) {
            $proceed($id, $runId, $status, $summary);
            return;
        }
        $storeId = (int) $subject->get($id)['definition']['store_id'];
        if (!$this->capture->hasSubscribers([$topic], $storeId)) {
            $proceed($id, $runId, $status, $summary);
            return;
        }
        $this->capture->transaction(function () use ($proceed, $id, $runId, $status, $summary, $topic, $storeId): void {
            $proceed($id, $runId, $status, $summary);
            $this->capture->publish($topic, $storeId, [
                'entity_id' => $runId, 'profile_id' => $id, 'status' => $status,
                'scanned' => (int) ($summary['counts']['scanned'] ?? 0),
                'eligible' => (int) ($summary['counts']['eligible'] ?? 0),
            ]);
        });
    }
}
