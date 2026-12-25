<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Http;

class Diagnostics
{
    /**
     * Translate the recorded outcome into an actionable message without exposing response data.
     *
     * @param string $error
     * @param int $status
     * @return string
     */
    public function explain(string $error, int $status): string
    {
        $message = match ($error) {
            'invalid_endpoint' => __('Enter the receiver’s public HTTPS URL on port 443.'),
            'invalid_request' =>
                __('Review the endpoint signing secret, authentication method and configured headers.'),
            'invalid_json', 'invalid_mapping', 'mapping_error', 'mapping_invalid_json', 'invalid_mapping_json' =>
                __('Review the payload mapping, correct the JSON or event fields, and preview the mapped payload.'),
            'blocked_address' =>
                __('The receiver hostname resolved to a private or special-use address. Check its public DNS records.'),
            'dns_failure' =>
                __(
                    'Confirm that the receiver hostname has public A or AAAA records and that the Magento '
                    . 'server can resolve it.'
                ),
            'tls_error' => __('Check the receiver’s certificate chain, hostname and TLS 1.2 or newer configuration.'),
            'timeout', 'network_error' =>
                __(
                    'Check that the Magento server can reach the receiver on port 443 and that the receiver '
                    . 'responds promptly.'
                ),
            'transport_unavailable' => __('Check that the Magento worker has PHP cURL with HTTPS and TLS 1.2 support.'),
            'response_too_large' => __('Reduce the size of the response headers returned by the receiver.'),
            'oauth_blocked_address' =>
                __(
                    'The OAuth token hostname resolved to a private or special-use address. Check its public '
                    . 'DNS records.'
                ),
            'oauth_dns_failure' =>
                __(
                    'Confirm that the OAuth token hostname has public A or AAAA records and that the Magento '
                    . 'server can resolve it.'
                ),
            'oauth_tls_error' =>
                __('Check the OAuth token server’s certificate chain, hostname and TLS 1.2 or newer configuration.'),
            'oauth_timeout', 'oauth_network_error' =>
                __(
                    'Check that the Magento server can reach the OAuth token server on port 443 and that it '
                    . 'responds promptly.'
                ),
            'oauth_transport_unavailable' =>
                __('Check that the Magento worker has PHP cURL with HTTPS and TLS 1.2 support for the token exchange.'),
            'oauth_response_too_large' =>
                __('Check that the OAuth token server returns a compact JSON token response and small headers.'),
            'oauth_client_rejected' =>
                __(
                    'Check the OAuth client ID, secret, client authentication method, scope and permission to '
                    . 'use the client credentials grant.'
                ),
            'oauth_rate_limited' =>
                __(
                    'The OAuth token server is rate limiting requests. Check its request limits and wait for '
                    . 'the scheduled retry.'
                ),
            'oauth_unavailable' => __('Check the OAuth token service for an outage and review its response logs.'),
            'oauth_redirect' =>
                __('Replace the OAuth token URL with the final HTTPS URL served directly by the provider.'),
            'oauth_http_error' =>
                __('Check the OAuth token endpoint URL and confirm it accepts a client credentials request.'),
            'oauth_invalid_json' =>
                __('Check that the OAuth token endpoint returns valid JSON with a successful token response.'),
            'oauth_invalid_response' =>
                __('Check that the OAuth token endpoint returns an access token and the Bearer token type.'),
            'route_changed' =>
                __('The endpoint destination or subscription changed. Check the current endpoint settings.'),
            'lease_expired' =>
                __('A worker stopped during the attempt. Check the receiver for the delivery ID before retrying.'),
            'processing_error' => __('Check the Magento worker and saved endpoint settings, then retry the delivery.'),
            default => $this->explainStatus($status),
        };
        return (string)$message;
    }

    /**
     * Describe HTTP failures for which no more specific transport error is available.
     *
     * @param int $status
     * @return \Magento\Framework\Phrase|string
     */
    private function explainStatus(int $status): \Magento\Framework\Phrase|string
    {
        return match (true) {
            $status === 401 => __('Check the receiver’s required authentication method and credentials.'),
            $status === 403 => __('Check the receiver’s credential permissions, OAuth scope or access rules.'),
            $status === 404 => __('Check the HTTPS URL path and confirm that the webhook route accepts POST requests.'),
            $status === 429 =>
                __(
                    'The receiver is rate limiting requests. Check its request limits and wait for the scheduled retry.'
                ),
            $status >= 500 && $status < 600 =>
                __('Check the receiver or its upstream service for errors before retrying.'),
            $status >= 300 && $status < 400 =>
                __('Use the receiver’s final HTTPS URL so it accepts the webhook directly.'),
            $status >= 400 && $status < 500 =>
                __('Check the receiver’s expected webhook headers, payload format and access requirements.'),
            default => '',
        };
    }
}
