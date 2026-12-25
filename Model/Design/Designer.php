<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Design;

use Magento\Framework\Exception\LocalizedException;

class Designer
{
    /**
     * Initialize the field catalog, condition evaluator and payload mapper.
     *
     * @param Fields $fields
     * @param Rules $rules
     * @param Mapping $mapping
     */
    public function __construct(
        private readonly Fields $fields,
        private readonly Rules $rules,
        private readonly Mapping $mapping
    ) {
    }

    /**
     * Validate and normalize endpoint rules, payload mapping and privacy settings.
     *
     * @param array<string,mixed> $design
     * @param string[] $topics
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    public function normalize(array $design, array $topics = []): array
    {
        $fields = $this->fields->list($topics);
        $normalized = [];
        if (isset($design['rules'])) {
            $remaining = 80;
            $normalized['rules'] = $this->rules->normalize($design['rules'], $fields, 0, $remaining);
        }
        if (isset($design['mapping'])) {
            $remaining = 150;
            $mapping = $this->mapping->normalize($design['mapping'], $fields, 0, $remaining);
            if ($mapping['type'] !== 'object' || !$mapping['entries']) {
                throw new LocalizedException(__('Add at least one field to the top-level JSON object.'));
            }
            $normalized['mapping'] = $mapping;
        }
        if (isset($design['privacy'])) {
            $privacy = $design['privacy'];
            if (!is_array($privacy)) {
                throw new LocalizedException(__('Choose privacy settings from the available fields.'));
            }
            foreach ($privacy as $path => $mode) {
                if (!isset($fields[$path]) || !str_starts_with($path, 'data.')
                    || !in_array($mode, ['mask', 'omit'], true)
                ) {
                    throw new LocalizedException(__('Choose mask or omit for each selected event field.'));
                }
            }
            if ($privacy) {
                ksort($privacy);
                $normalized['privacy'] = $privacy;
            }
        }
        if (strlen(json_encode($normalized, JSON_THROW_ON_ERROR)) > 48000) {
            throw new LocalizedException(__('Reduce the size of the webhook design to 48 KB or less.'));
        }
        return $normalized;
    }

    /**
     * Evaluate a normalized endpoint design for one event.
     *
     * Rules use the allowlisted source. The standard envelope and custom payload share the protected data.
     *
     * @param array<string,mixed> $design
     * @param string $topic
     * @param int $storeId
     * @param array<string,mixed> $data
     * @param array<string,mixed> $envelope
     * @param bool $explain
     * @return array{matched: bool, reason: string, data: array, payload: ?array, checks: array}
     */
    public function evaluate(
        array $design,
        string $topic,
        int $storeId,
        array $data,
        array $envelope = [],
        bool $explain = false
    ): array {
        $fields = isset($design['rules']) ? $this->fields->list([$topic]) : [];
        $data = $this->fields->data($topic, $data);
        $event = ['event' => $topic, 'store_id' => $storeId, 'data' => $data] + $envelope;
        $matched = !isset($design['rules']) || $this->rules->matches($design['rules'], $event, $fields);
        if (!$matched && !$explain) {
            return ['matched' => false, 'checks' => [], 'reason' => 'conditions', 'data' => [], 'payload' => null];
        }
        $checks = $explain && isset($design['rules']) ? $this->rules->explain($design['rules'], $event, $fields) : [];
        $privacy = $design['privacy'] ?? [];
        $safe = $this->fields->mask($data, $privacy);
        $event['data'] = $safe;
        return [
            'matched' => $matched, 'checks' => $checks,
            'reason' => $matched ? 'matched' : 'conditions',
            'data' => $safe,
            'payload' => isset($design['mapping'])
                ? $this->mapping->render($design['mapping'], $event, $privacy)
                : null,
        ];
    }
}
