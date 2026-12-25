<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

class RetryPolicy
{
    private const DELAYS = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];

    /**
     * Calculate the retry delay or end the delivery cycle.
     *
     * @param int $attempt Current attempt number.
     * @param int $status Delivery HTTP status.
     * @param string $error Fixed error code.
     * @param int $retryAfter Requested retry delay in seconds.
     * @param int $limit Maximum attempts or deliveries.
     * @return ?int
     */
    public function delay(int $attempt, int $status, string $error, int $retryAfter, int $limit = 5): ?int
    {
        $transient = $status === 0
            ? in_array($error, ['timeout', 'network_error', 'dns_failure', 'lease_expired', 'transport_unavailable',
                'oauth_timeout', 'oauth_network_error', 'oauth_dns_failure', 'oauth_transport_unavailable',
                'oauth_rate_limited', 'oauth_unavailable'], true)
            : in_array($status, [408, 425, 429], true) || ($status >= 500 && $status <= 599);
        if (!$transient || $attempt < 1 || $attempt >= $limit) {
            return null;
        }
        return max(self::DELAYS[$attempt] ?? 3600, min(3600, $retryAfter));
    }
}
