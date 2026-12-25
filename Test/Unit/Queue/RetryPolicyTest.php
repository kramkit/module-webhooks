<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Queue;

use KramKit\Webhooks\Model\RetryPolicy;
use PHPUnit\Framework\TestCase;

class RetryPolicyTest extends TestCase
{
    public function testBackoffAndExhaustion(): void
    {
        $policy = new RetryPolicy();
        foreach ([1 => 60, 2 => 300, 3 => 900, 4 => 3600, 5 => null, 6 => null] as $attempt => $delay) {
            self::assertSame($delay, $policy->delay($attempt, 503, 'http_error', 0));
            self::assertSame($delay, $policy->delay($attempt, 0, 'timeout', 0));
        }
        self::assertSame(120, $policy->delay(1, 429, 'http_error', 120));
        self::assertSame(3600, $policy->delay(1, 429, 'http_error', 9000));
        self::assertSame(900, $policy->delay(3, 408, 'http_error', 5));
        self::assertSame(60, $policy->delay(1, 425, 'http_error', 0));
    }

    public function testPermanentFailuresAndInterruptedDeliveries(): void
    {
        $policy = new RetryPolicy();
        foreach ([301, 307, 400, 401, 403, 404, 409, 422] as $status) {
            self::assertNull($policy->delay(1, $status, 'http_error', 120));
        }
        foreach (['tls_error', 'blocked_address', 'invalid_request', 'invalid_endpoint', 'processing_error'] as $code) {
            self::assertNull($policy->delay(1, 0, $code, 0));
        }
        foreach (['lease_expired', 'dns_failure', 'network_error', 'transport_unavailable'] as $code) {
            self::assertSame(60, $policy->delay(1, 0, $code, 0));
        }
    }
}
