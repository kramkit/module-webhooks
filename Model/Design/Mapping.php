<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Design;

use Magento\Framework\Exception\LocalizedException;

class Mapping
{
    /**
     * Initialize the field resolver shared by mapping validation and rendering.
     *
     * @param Fields $fields
     */
    public function __construct(private readonly Fields $fields)
    {
    }

    /**
     * Validate and normalize a mapping node within its current depth and collection scope.
     *
     * @param mixed $node
     * @param array $fields
     * @param int $depth
     * @param int $remaining Shared node budget, decremented as nodes are processed.
     * @param string $scope
     * @return array
     * @throws LocalizedException
     */
    public function normalize(mixed $node, array $fields, int $depth, int &$remaining, string $scope = ''): array
    {
        if (!is_array($node) || --$remaining < 0 || $depth > 9) {
            throw new LocalizedException(__('Use at most 150 payload elements, with up to nine nested levels.'));
        }
        $type = $node['type'] ?? null;
        return match ($type) {
            'object' => $this->normalizeObject($node, $fields, $depth, $remaining, $scope),
            'array' => $this->normalizeArray($node, $fields, $depth, $remaining, $scope),
            'each' => $this->normalizeCollection($node, $fields, $depth, $remaining, $scope),
            'field' => ['type' => 'field', 'field' => $this->field($node, $fields, $scope)],
            'literal' => ['type' => 'literal', 'value' => $this->literal($node['value'] ?? null)],
            'text' => $this->normalizeText($node, $fields, $remaining, $scope),
            default => throw new LocalizedException(__('Choose a payload element type from the list.')),
        };
    }

    /**
     * Render the top-level mapping object using protected event data.
     *
     * @param array $root Normalized object node.
     * @param array<string,mixed> $event
     * @param array<string,string> $privacy
     * @return array<string, mixed>
     */
    public function render(array $root, array $event, array $privacy): array
    {
        return $this->renderObject($root, $event, $privacy, '', []);
    }

    /**
     * Validate unique object keys and normalize their child mapping nodes.
     *
     * @param array $node
     * @param array $fields
     * @param int $depth
     * @param int $remaining
     * @param string $scope
     * @return array{type: string, entries: list<array{key: string, node: array}>}
     */
    private function normalizeObject(array $node, array $fields, int $depth, int &$remaining, string $scope): array
    {
        $values = [];
        $keys = [];
        foreach ($this->elements($node, 'entries') as $entry) {
            $key = $entry['key'] ?? null;
            if (!is_string($key) || trim($key) === '' || is_numeric($key) || strlen($key) > 100
                || preg_match('/[\x00-\x1f\x7f]/u', $key) !== 0
                || in_array($key, ['__proto__', 'constructor', 'prototype'], true) || isset($keys[$key])
            ) {
                throw new LocalizedException(__('Give each object field a unique text key up to 100 bytes.'));
            }
            $keys[$key] = true;
            $values[] = [
                'key' => $key,
                'node' => $this->normalize($entry['node'] ?? null, $fields, $depth + 1, $remaining, $scope),
            ];
        }
        return ['type' => 'object', 'entries' => $values];
    }

    /**
     * Normalize each mapping node in an explicit JSON list.
     *
     * @param array $node
     * @param array $fields
     * @param int $depth
     * @param int $remaining
     * @param string $scope
     * @return array{type: string, items: list<array>}
     */
    private function normalizeArray(array $node, array $fields, int $depth, int &$remaining, string $scope): array
    {
        $values = [];
        foreach ($this->elements($node, 'items') as $item) {
            $values[] = $this->normalize($item, $fields, $depth + 1, $remaining, $scope);
        }
        return ['type' => 'array', 'items' => $values];
    }

    /**
     * Validate a collection and normalize its repeated item within that collection scope.
     *
     * @param array $node
     * @param array $fields
     * @param int $depth
     * @param int $remaining
     * @param string $scope
     * @return array{type: string, field: string, item: array}
     */
    private function normalizeCollection(array $node, array $fields, int $depth, int &$remaining, string $scope): array
    {
        $field = $node['field'] ?? null;
        if (!is_string($field) || ($fields[$field]['type'] ?? null) !== 'collection' || $scope !== '') {
            throw new LocalizedException(__('Choose an available collection to repeat as an array.'));
        }
        return [
            'type' => 'each',
            'field' => $field,
            'item' => $this->normalize($node['item'] ?? null, $fields, $depth + 1, $remaining, $field),
        ];
    }

    /**
     * Validate and normalize fixed text segments and scalar field references.
     *
     * @param array $node
     * @param array $fields
     * @param int $remaining
     * @param string $scope
     * @return array{type: string, parts: list<array>}
     */
    private function normalizeText(array $node, array $fields, int &$remaining, string $scope): array
    {
        $parts = [];
        foreach ($this->elements($node, 'parts') as $part) {
            if (!is_array($part) || --$remaining < 0) {
                throw new LocalizedException(__('Use at most 150 payload elements, including text segments.'));
            }
            if (($part['type'] ?? null) === 'field') {
                $path = $this->field($part, $fields, $scope);
                if (in_array($fields[$path]['type'], ['numbers', 'strings', 'collection'], true)) {
                    throw new LocalizedException(__('Choose a single value for each text segment.'));
                }
                $parts[] = ['type' => 'field', 'field' => $path];
            } elseif (($part['type'] ?? null) === 'literal' && is_string($part['value'] ?? null)) {
                $parts[] = ['type' => 'literal', 'value' => $this->literal($part['value'])];
            } else {
                throw new LocalizedException(__('Use plain text or an event field in a text segment.'));
            }
        }
        return ['type' => 'text', 'parts' => $parts];
    }

    /**
     * Validate a JSON scalar or a bounded UTF-8 string.
     *
     * @param mixed $value
     * @return string|int|float|bool|null
     */
    private function literal(mixed $value): mixed
    {
        if (is_string($value) && strlen($value) <= 2048 && preg_match('//u', $value) === 1) {
            return $value;
        }
        if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }
        throw new LocalizedException(__('Use a JSON scalar or a fixed text value up to 2048 bytes.'));
    }

    /**
     * Read a bounded list of child elements from the supplied mapping node.
     *
     * @param array $node
     * @param string $key
     * @return list<mixed>
     */
    private function elements(array $node, string $key): array
    {
        if (!isset($node[$key]) || !is_array($node[$key]) || !array_is_list($node[$key]) || count($node[$key]) > 100) {
            throw new LocalizedException(__('Use at most 100 elements in a single payload element.'));
        }
        return $node[$key];
    }

    /**
     * Validate a field path against the topic schema and active collection scope.
     *
     * @param array $node
     * @param array $fields
     * @param string $scope
     * @return string
     */
    private function field(array $node, array $fields, string $scope): string
    {
        $path = $node['field'] ?? null;
        if (!is_string($path) || !isset($fields[$path]) || $fields[$path]['type'] === 'collection'
            || (str_contains($path, '.*.') && ($scope === '' || !str_starts_with($path, $scope . '.*.')))
        ) {
            throw new LocalizedException(__('Choose a field available to the selected events and collection.'));
        }
        return $path;
    }

    /**
     * Render key-value pairs while skipping mappings to omitted fields.
     *
     * @param array $node
     * @param array $event
     * @param array $privacy
     * @param string $scope
     * @param array $item
     * @return array<string, mixed>
     */
    private function renderObject(array $node, array $event, array $privacy, string $scope, array $item): array
    {
        $object = [];
        foreach ($node['entries'] as $entry) {
            $value = $entry['node'];
            if (!$this->omitted($value, $privacy)) {
                $object[$entry['key']] = $this->value($value, $event, $privacy, $scope, $item);
            }
        }
        return $object;
    }

    /**
     * Render list elements, skipping direct references to omitted fields.
     *
     * @param array $node
     * @param array $event
     * @param array $privacy
     * @param string $scope
     * @param array $item
     * @return list<mixed>
     */
    private function renderArray(array $node, array $event, array $privacy, string $scope, array $item): array
    {
        $items = [];
        foreach ($node['items'] as $element) {
            if (!$this->omitted($element, $privacy)) {
                $items[] = $this->value($element, $event, $privacy, $scope, $item);
            }
        }
        return $items;
    }

    /**
     * Render a mapped value for each collection item or preserve its redaction marker.
     *
     * @param array $node
     * @param array $event
     * @param array $privacy
     * @return list<mixed>|string
     */
    private function renderCollection(array $node, array $event, array $privacy): mixed
    {
        $source = $this->fields->value($event, $node['field']);
        if ($source === Fields::REDACTED) {
            return $source;
        }
        $items = [];
        foreach (is_array($source) ? $source : [] as $line) {
            if (!$this->omitted($node['item'], $privacy)) {
                $items[] = $this->value($node['item'], $event, $privacy, $node['field'], $line);
            }
        }
        return $items;
    }

    /**
     * Join literal text and resolved field values, skipping omitted fields.
     *
     * @param array $node
     * @param array $event
     * @param array $privacy
     * @param string $scope
     * @param array $item
     * @return string
     */
    private function renderText(array $node, array $event, array $privacy, string $scope, array $item): string
    {
        $text = '';
        foreach ($node['parts'] as $part) {
            if ($this->omitted($part, $privacy)) {
                continue;
            }
            $value = $this->value($part, $event, $privacy, $scope, $item);
            $text .= is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
        }
        return $text;
    }

    /**
     * Resolve a normalized node against the event or the current collection item.
     *
     * @param array $node
     * @param array $event
     * @param array $privacy
     * @param string $scope
     * @param array $item
     * @return mixed
     */
    private function value(array $node, array $event, array $privacy, string $scope, array $item): mixed
    {
        return match ($node['type']) {
            'object' => (object)$this->renderObject($node, $event, $privacy, $scope, $item),
            'array' => $this->renderArray($node, $event, $privacy, $scope, $item),
            'each' => $this->renderCollection($node, $event, $privacy),
            'literal' => $node['value'],
            'text' => $this->renderText($node, $event, $privacy, $scope, $item),
            'field' => str_contains($node['field'], '.*.')
                ? $this->fields->value($item, substr($node['field'], strlen($scope) + 3))
                : $this->fields->value($event, $node['field']),
            default => throw new LocalizedException(__('Unknown payload element.')),
        };
    }

    /**
     * Check whether a node directly references a field configured for omission.
     *
     * @param array $node
     * @param array<string,string> $privacy
     * @return bool
     */
    private function omitted(array $node, array $privacy): bool
    {
        return isset($node['field']) && ($privacy[$node['field']] ?? '') === 'omit';
    }
}
