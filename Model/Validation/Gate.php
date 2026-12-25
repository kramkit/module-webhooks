<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Validation;

use KramKit\Webhooks\Model\Http\Sender;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class Gate implements ResetAfterRequestInterface
{
    private const BUDGET_MS = [Rules::CART => 1500, Rules::ORDER => 2500];

    /** @var array<string, int> Validation time already consumed by this request, in nanoseconds. */
    private array $spent = [];

    /**
     * Reset accumulated budgets for the next application request.
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->spent = [];
    }

    /**
     * Apply synchronous checks before Magento mutates the cart or submits the quote.
     *
     * @param Rules $rules
     * @param Sender $sender
     * @param Decision $decision
     * @param Journal $journal
     */
    public function __construct(
        private readonly Rules $rules,
        private readonly Sender $sender,
        private readonly Decision $decision,
        private readonly Journal $journal
    ) {
    }

    /**
     * Send a labeled synthetic request without involving a shopper, quote or payment.
     *
     * @param int $id
     * @param int $revision
     * @return string
     */
    public function test(int $id, int $revision): string
    {
        $rule = $this->rules->testRule($id, $revision);
        $event = $rule['event'];
        $start = hrtime(true);
        $deadline = $start + self::BUDGET_MS[$event] * 1_000_000;
        $sku = $rule['sku_prefix'] ?: 'SAMPLE-1';
        $data = ['customer_is_guest' => true, 'customer_group_id' => 0, 'currency' => 'USD'];
        $qty = ($rule['change_field'] ?? '') === 'requested_qty' ? 3 : 1;
        $data += $event === Rules::CART
            ? ['items' => [], 'requested_sku' => $sku, 'requested_qty' => $qty]
            : [
                'items' => [['sku' => $sku, 'qty' => 1]], 'grand_total' => '15.00',
                'shipping_country' => 'US', 'shipping_method' => 'flatrate_flatrate',
            ];
        $request = [
            'request_id' => bin2hex(random_bytes(16)), 'event' => $event, 'store_id' => (int)$rule['store_id'],
        ];
        [$reason, $status] = $this->evaluate($rule, $request + ['test' => true], $data, $deadline);
        $outcome = match ($this->decision->outcome('observe', $reason)) {
            'observe_allow' => 'test_allow',
            'would_deny' => 'test_deny',
            'would_modify' => 'test_modify',
            default => 'test_error',
        };
        $this->journal->record($rule, $request + [
            'outcome' => $outcome, 'reason' => $reason, 'http_status' => $status,
            'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
        ], 0);
        return $outcome;
    }

    /**
     * Build a single snapshot lazily and share a monotonic time budget across the action.
     *
     * @param string $event
     * @param int $storeId
     * @param callable $snapshot
     * @param ?string $requestedSku
     * @param bool $canModify Whether the current product request supports adjustment.
     * @return array Approved changes after every enforcing rule has passed.
     * @throws LocalizedException When the action must stop.
     */
    public function check(
        string $event,
        int $storeId,
        callable $snapshot,
        ?string $requestedSku = null,
        bool $canModify = true
    ): array {
        $start = hrtime(true);
        $rules = $this->rules->active($event, $storeId);
        if (!$rules) {
            return [];
        }
        if (!$canModify) {
            foreach ($rules as $index => $rule) {
                $rules[$index]['change_field'] = '';
            }
        }
        $spent = $this->spent[$event] ?? 0;
        $deadline = $start + self::BUDGET_MS[$event] * 1_000_000 - $spent;
        try {
            return $this->enforce($rules, $event, $storeId, $snapshot, $requestedSku, $deadline);
        } finally {
            $this->spent[$event] = $spent + hrtime(true) - $start;
        }
    }

    /**
     * Honor the same deadline for every applicable destination, including observations.
     *
     * @param array $rules
     * @param string $event
     * @param int $storeId
     * @param callable $snapshot
     * @param ?string $requestedSku
     * @param int $deadline
     * @return array
     */
    private function enforce(
        #[\SensitiveParameter] array $rules,
        string $event,
        int $storeId,
        callable $snapshot,
        ?string $requestedSku,
        int $deadline
    ): array {
        $changes = [];
        $data = null;
        foreach ($rules as $rule) {
            $start = hrtime(true);
            $prefix = $rule['sku_prefix'];
            if ($requestedSku !== null && !str_starts_with($requestedSku, $prefix)) {
                continue;
            }
            if ($data === null) {
                try {
                    $data = $snapshot();
                } catch (\Throwable) {
                    $data = false;
                }
            }
            if (is_array($data) && $event === Rules::ORDER && $prefix !== ''
                && !$this->matches($data['items'], $prefix)) {
                continue;
            }
            $id = bin2hex(random_bytes(16));
            $request = ['request_id' => $id, 'event' => $event, 'store_id' => $storeId];
            [$reason, $status, $retryAfter, $proposal] = $this->evaluate($rule, $request, $data, $deadline);
            if ($proposal && $rule['mode'] !== 'observe') {
                if (isset($proposal['requested_qty'])) {
                    $previous = $changes['requested_qty'] ?? PHP_INT_MAX;
                    $changes['requested_qty'] = min($previous, $proposal['requested_qty']);
                } elseif ($changes && $changes !== $proposal) {
                    $reason = 'route_conflict';
                } else {
                    $changes = $proposal;
                }
            }
            $outcome = $this->decision->outcome($rule['mode'], $reason);
            $this->journal->record($rule, $request + [
                'outcome' => $outcome, 'reason' => $reason, 'http_status' => $status,
                'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
            ], $retryAfter);
            if (in_array($outcome, ['deny', 'fail_closed'], true)) {
                throw new LocalizedException($this->decision->message($reason));
            }
        }
        return $changes;
    }

    /**
     * Match visible order lines and configurable selections.
     *
     * @param array $items
     * @param string $prefix
     * @return bool
     */
    private function matches(array $items, string $prefix): bool
    {
        foreach ($items as $item) {
            foreach ([$item['sku'], ...($item['selected_skus'] ?? [])] as $sku) {
                if (str_starts_with($sku, $prefix)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Perform one decision request with no automatic retries.
     *
     * @param array $rule
     * @param array $request
     * @param array|false $data
     * @param int $deadline
     * @return array{string, int, int, array}
     */
    private function evaluate(
        #[\SensitiveParameter] array $rule,
        array $request,
        #[\SensitiveParameter] array|false $data,
        int $deadline
    ): array {
        $now = gmdate('Y-m-d H:i:s');
        if ($data === false) {
            return ['snapshot', 0, 0, []];
        }
        if ((string)$rule['blocked_until'] > $now) {
            return ['paused', 0, 0, []];
        }
        if ((string)$rule['expires_at'] <= $now || !$rule['addresses']) {
            return ['dns_expired', 0, 0, []];
        }
        try {
            $config = $this->rules->connection($rule);
            $config['resolved_addresses'] = json_decode($rule['addresses'], true, 4, JSON_THROW_ON_ERROR);
            if (!empty($rule['change_field'])) {
                $request['change_field'] = $rule['change_field'];
            }
            $body = json_encode($request + ['data' => $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($body) > 65536) {
                return ['snapshot', 0, 0, []];
            }
            $timeout = min((int)$rule['timeout_ms'], intdiv($deadline - hrtime(true), 1_000_000));
            if ($timeout < 1) {
                return ['budget', 0, 0, []];
            }
            $result = $this->sender->validateAction(
                $config,
                $request['request_id'],
                $request['event'],
                $body,
                $timeout
            );
            [$reason, $change] = $this->decision->review(
                $result,
                $request['request_id'],
                $request['event'],
                $rule,
                $data,
                $config['secret']
            );
            return [$reason, (int)$result['status'], (int)$result['retry_after'], $change];
        } catch (\Throwable) {
            return ['configuration', 0, 0, []];
        }
    }
}
