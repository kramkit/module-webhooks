<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Plugin;

use KramKit\Webhooks\Model\Event\OutboxCapture;

class CaptureImportCompletion
{
    private const TOPIC = 'import.completed';

    /**
     * Initialize the outbox capture for import summaries.
     *
     * @param OutboxCapture $capture
     */
    public function __construct(private readonly OutboxCapture $capture)
    {
    }

    /**
     * Publish counters for a successful Magento import and preserve its result.
     *
     * @param \Magento\ImportExport\Model\Import $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterImportSource(object $subject, mixed $result): mixed
    {
        if ($result !== true || !$this->capture->hasSubscribers([self::TOPIC], 0)) {
            return $result;
        }
        $errors = $subject->getErrorAggregator();
        $this->capture->publish(self::TOPIC, 0, [
            'entity' => (string) $subject->getEntity(),
            'behavior' => (string) $subject->getData('behavior'),
            'row_count' => (int) $subject->getProcessedRowsCount(),
            'entity_count' => (int) $subject->getProcessedEntitiesCount(),
            'invalid_row_count' => (int) $errors->getInvalidRowsCount(),
            'error_count' => (int) $errors->getErrorsCount(),
        ]);
        return $result;
    }
}
