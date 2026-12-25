<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Design;

use Magento\Framework\Exception\LocalizedException;

class Rules
{
    public const OPERATORS = [
        'eq' => ['Equals', ['text', 'number', 'boolean']],
        'neq' => ['Does not equal', ['text', 'number', 'boolean']],
        'in' => ['Is one of', ['text', 'number', 'boolean']],
        'not_in' => ['Is none of', ['text', 'number', 'boolean']],
        'contains' => ['Contains text', ['text']],
        'starts' => ['Starts with', ['text']],
        'ends' => ['Ends with', ['text']],
        'gt' => ['Greater than', ['number']],
        'gte' => ['Greater than or equal to', ['number']],
        'lt' => ['Less than', ['number']],
        'lte' => ['Less than or equal to', ['number']],
        'exists' => ['Has a value', ['text', 'number', 'boolean']],
        'missing' => ['Has no value', ['text', 'number', 'boolean']],
    ];

    /**
     * Initialize the field resolver used by condition evaluation.
     *
     * @param Fields $fields
     */
    public function __construct(private readonly Fields $fields)
    {
    }

    /**
     * Validate a rule tree and normalize its comparison values within the configured limits.
     *
     * @param mixed $rule
     * @param array $fields
     * @param int $depth
     * @param int $remaining Shared rule budget, decremented as nodes are processed.
     * @return array
     * @throws LocalizedException
     */
    public function normalize(mixed $rule, array $fields, int $depth, int &$remaining): array
    {
        if (!is_array($rule) || --$remaining < 0 || $depth > 7) {
            throw new LocalizedException(__('Use at most 80 conditions and groups, with up to seven nested levels.'));
        }
        $type = $rule['type'] ?? '';
        if ($type === 'all' || $type === 'any') {
            $children = $rule['children'] ?? null;
            if (!is_array($children) || !array_is_list($children) || !$children) {
                throw new LocalizedException(__('Add a condition to each group or remove the empty group.'));
            }
            $normalized = [];
            foreach ($children as $child) {
                $normalized[] = $this->normalize($child, $fields, $depth + 1, $remaining);
            }
            return ['type' => $type, 'children' => $normalized];
        }

        $field = $rule['field'] ?? null;
        $operator = $rule['operator'] ?? null;
        if ($type !== 'condition' || !is_string($field) || !isset($fields[$field]) || $fields[$field]['private']) {
            throw new LocalizedException(__('Select an available condition field for the selected events.'));
        }
        $fieldType = $this->scalarType($fields[$field]['type']);
        if (!is_string($operator) || !isset(self::OPERATORS[$operator])
            || !in_array($fieldType, self::OPERATORS[$operator][1], true)
        ) {
            throw new LocalizedException(__('Choose an operator supported by the condition field.'));
        }
        $result = ['type' => 'condition', 'field' => $field, 'operator' => $operator, 'value_type' => $fieldType];
        if ($operator === 'exists' || $operator === 'missing') {
            return $result;
        }
        $value = $rule['value'] ?? null;
        if ($operator === 'in' || $operator === 'not_in') {
            if (!is_array($value) || !array_is_list($value) || !$value || count($value) > 50) {
                throw new LocalizedException(__('Enter between one and 50 values for the list condition.'));
            }
            return $result + ['value' => array_map(fn (mixed $item) => $this->operand($item, $fieldType), $value)];
        }
        $operand = $this->operand($value, $fieldType);
        if ($operand === '' && in_array($operator, ['contains', 'starts', 'ends'], true)) {
            throw new LocalizedException(__('Enter text for the selected comparison.'));
        }
        return $result + ['value' => $operand];
    }

    /**
     * Evaluate the normalized rule against the selected event fields.
     *
     * @param array $rule
     * @param array $event
     * @param array $fields
     * @return bool
     */
    public function matches(array $rule, array $event, array $fields): bool
    {
        if ($rule['type'] === 'all' || $rule['type'] === 'any') {
            $all = $rule['type'] === 'all';
            foreach ($rule['children'] as $child) {
                if ($this->matches($child, $event, $fields) !== $all) {
                    return !$all;
                }
            }
            return $all;
        }

        $field = $rule['field'];
        if (!isset($fields[$field])) {
            return false;
        }
        $values = $this->fields->values($event, $field);
        $operator = $rule['operator'];
        if ($operator === 'exists' || $operator === 'missing') {
            return (bool)$values === ($operator === 'exists');
        }
        if (!$values) {
            return false;
        }
        $type = $rule['value_type'] ?? $this->scalarType($fields[$field]['type']);
        $negative = in_array($operator, ['neq', 'not_in'], true);
        foreach ($values as $value) {
            if ($this->compare($value, $rule['value'], $operator, $type)) {
                return !$negative;
            }
        }
        return $negative;
    }

    /**
     * Report the result and availability of each rule branch without exposing values.
     *
     * @param array $rule
     * @param array $event
     * @param array $fields
     * @param string $position Dot-delimited position of this branch.
     * @return list<array{position: string, matched: bool, field: string, operation: string, available: bool}>
     */
    public function explain(array $rule, array $event, array $fields, string $position = '1'): array
    {
        $group = in_array($rule['type'], ['all', 'any'], true);
        $result = [[
            'position' => $position, 'matched' => $this->matches($rule, $event, $fields),
            'field' => $group ? '' : $rule['field'], 'operation' => $group ? $rule['type'] : $rule['operator'],
            'available' => $group || isset($fields[$rule['field']]),
        ]];
        foreach ($rule['children'] ?? [] as $index => $child) {
            array_push($result, ...$this->explain($child, $event, $fields, $position . '.' . ($index + 1)));
        }
        return $result;
    }

    /**
     * Compare an event value with the configured scalar or list operand.
     *
     * @param mixed $left
     * @param mixed $right
     * @param string $operator
     * @param string $type
     * @return bool
     */
    private function compare(mixed $left, mixed $right, string $operator, string $type): bool
    {
        $left = $this->coerce($left, $type);
        if ($operator === 'in' || $operator === 'not_in') {
            foreach ($right as $value) {
                if ($this->equal($left, $this->coerce($value, $type), $type)) {
                    return true;
                }
            }
            return false;
        }
        $right = $this->coerce($right, $type);
        return match ($operator) {
            'eq', 'neq' => $this->equal($left, $right, $type),
            'contains' => str_contains((string)$left, (string)$right),
            'starts' => str_starts_with((string)$left, (string)$right),
            'ends' => str_ends_with((string)$left, (string)$right),
            'gt' => $left > $right,
            'gte' => $left >= $right,
            'lt' => $left < $right,
            'lte' => $left <= $right,
            default => false,
        };
    }

    /**
     * Validate and normalize the comparison value for the declared field type.
     *
     * @param mixed $value
     * @param string $type
     * @return string|bool
     * @throws LocalizedException
     */
    private function operand(mixed $value, string $type): string|bool
    {
        if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
            throw new LocalizedException(__('Enter a comparison value for each condition.'));
        }
        if ($type === 'boolean') {
            if (!in_array($value, [true, false, 'true', 'false', 1, 0, '1', '0'], true)) {
                throw new LocalizedException(__('Choose true or false for the condition.'));
            }
            return $this->coerce($value, $type);
        }
        $text = (string)$value;
        if (strlen($text) > 256 || preg_match('//u', $text) !== 1) {
            throw new LocalizedException(__('Use condition values up to 256 bytes of valid text.'));
        }
        if ($type === 'number' && (!is_numeric($text) || !is_finite((float)$text))) {
            throw new LocalizedException(__('Enter a valid number for the condition.'));
        }
        return $text;
    }

    /**
     * Compare numeric operands by value and other operands by exact identity.
     *
     * @param string|bool $left
     * @param string|bool $right
     * @param string $type
     * @return bool
     */
    private function equal(string|bool $left, string|bool $right, string $type): bool
    {
        return $type === 'number' ? $left == $right : $left === $right;
    }

    /**
     * Convert an event or configured value to the representation used for comparisons.
     *
     * @param mixed $value
     * @param string $type
     * @return string|bool
     */
    private function coerce(mixed $value, string $type): string|bool
    {
        return match ($type) {
            'boolean' => in_array($value, [true, 1, '1', 'true'], true),
            default => (string)$value,
        };
    }

    /**
     * Get the operand type for a field, including fields with scalar lists.
     *
     * @param string $type
     * @return string
     */
    private function scalarType(string $type): string
    {
        return match ($type) {
            'numbers' => 'number',
            'strings' => 'text',
            default => $type,
        };
    }
}
