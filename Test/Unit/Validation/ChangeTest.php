<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Validation;

use KramKit\Webhooks\Model\Validation\Decision;
use KramKit\Webhooks\Model\Validation\Rules;
use PHPUnit\Framework\TestCase;

class ChangeTest extends TestCase
{
    private const ID = 'ca4b5d4b12694cd497e26c9bbd38c100';

    /**
     * Sign a fixture independently, including the action, field and value.
     *
     * @param string $event
     * @param string $field
     * @param int|string $value
     * @return array
     */
    private function reply(string $event, string $field, int|string $value): array
    {
        $message = "kramkit.modify.v1\n" . self::ID . "\n$event\n$field\n$value";
        return [
            'request_id' => self::ID, 'decision' => 'modify', 'field' => $field, 'value' => $value,
            'signature' => 'v1=' . hash_hmac('sha256', $message, 'fixture'),
        ];
    }

    public function testOnlyStrictAuthenticatedReductionsCanChangeTheAddition(): void
    {
        $decision = new Decision();
        $ok = $this->reply(Rules::CART, 'requested_qty', 2);
        $rule = ['change_field' => 'requested_qty'];
        $read = static fn (array $body, array $policy = [], int|float $qty = 3): array => $decision->review(
            ['status' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)],
            self::ID,
            Rules::CART,
            $policy,
            ['requested_qty' => $qty],
            'fixture'
        );
        self::assertSame(['modify', ['requested_qty' => 2]], $read($ok, $rule));
        self::assertSame(['change_forbidden', []], $read($ok));
        self::assertSame(['change_forbidden', []], $read($ok, $rule, 2));
        self::assertSame(['change_forbidden', []], $read($ok, $rule, 2.5));
        self::assertSame(['bad_signature', []], $read(['value' => 1] + $ok, $rule));
        self::assertSame(['bad_signature', []], $read($this->reply(Rules::ORDER, 'requested_qty', 1), $rule));
        foreach ([true, null, 0, -1, 3, 4, 2.0, '2', [], '2e0', "\n"] as $invalid) {
            self::assertSame([], $read(['value' => $invalid] + $ok, $rule)[1]);
        }
        foreach (['price', 'status', 'payment_method', 'grand_total', 'customer_group_id', 'sku'] as $field) {
            self::assertSame([], $read($this->reply(Rules::CART, $field, 1), ['change_field' => $field])[1]);
        }
        foreach ([['request_id' => 'old'], ['code' => 'stock'], ['extra' => 0], ['signature' => []]] as $bad) {
            self::assertSame(['invalid_response', []], $read($bad + $ok, $rule));
        }
        $json = json_encode($ok, JSON_THROW_ON_ERROR);
        $response = ['status' => 200, 'body' => $json];
        self::assertSame('invalid_response', $decision->parse($response, self::ID));
        $response['body'] = str_replace('"value":2', '"value":8,"value":2', $json);
        self::assertSame(['invalid_response', []], $decision->review(
            $response,
            self::ID,
            Rules::CART,
            $rule,
            ['requested_qty' => 5],
            'fixture'
        ));
    }

    public function testOnlyExactLocalRoutesAreAccepted(): void
    {
        $decision = new Decision();
        $rule = ['change_field' => 'fulfillment_route', 'route_codes' => 'east,west-2'];
        foreach (['west-2', 'east', 'EAST', 'west', 'unknown', 'east ', 'east,west-2', "east\n"] as $code) {
            $body = $this->reply(Rules::ORDER, 'fulfillment_route', $code);
            $result = $decision->review(
                ['status' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR)],
                self::ID,
                Rules::ORDER,
                $rule,
                [],
                'fixture'
            );
            $allowed = in_array($code, ['east', 'west-2'], true);
            self::assertSame($allowed ? ['fulfillment_route' => $code] : [], $result[1]);
        }
    }
}
