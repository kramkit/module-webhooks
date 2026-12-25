<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Http;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\Curl;
use SensitiveParameter;
use ValueError;

class Sender
{
    private const CONNECT_TIMEOUT_MS = 3000;
    private const MAX_VALIDATION_TIMEOUT_MS = 3000;
    private const MAX_HEADER_BYTES = 32768;
    private const MAX_RETRY_AFTER = 3600;
    private const MAX_TOKEN_RESPONSE_BYTES = 32768;
    private const MAX_VALIDATION_RESPONSE_BYTES = 4096;
    private const MAX_TOKEN_CACHE_ENTRIES = 32;
    private const MAX_TOKEN_CACHE_SECONDS = 300;
    private const TOKEN_EXPIRY_MARGIN = 15;

    /** @var AuthConfig */
    private readonly AuthConfig $auth;

    /** @var array<string, array{token: string, expiry: int}> Process-local only. */
    private array $tokenCache = [];

    /**
     * Apply the same hostname policy to webhook and token requests.
     *
     * @param EndpointPolicy $policy
     * @param DnsResolver $dns
     */
    public function __construct(
        private readonly EndpointPolicy $policy,
        private readonly DnsResolver $dns
    ) {
        $this->auth = new AuthConfig($this->policy);
    }

    /**
     * Deliver a signed payload using the original optional Bearer credential.
     *
     * @param string $url
     * @param string $secret
     * @param string $bearer
     * @param string $deliveryId
     * @param string $topic
     * @param string $body
     * @return array{status: int, error: string, retry_after: int}
     */
    public function send(
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] string $secret,
        #[SensitiveParameter] string $bearer,
        string $deliveryId,
        string $topic,
        #[SensitiveParameter] string $body
    ): array {
        return $this->deliver([
            'url' => $url,
            'secret' => $secret,
            'auth_type' => $bearer !== '' ? 'bearer' : 'none',
            'bearer' => $bearer,
        ], $deliveryId, $topic, $body);
    }

    /**
     * Send a queued request with the active delivery and authentication settings.
     *
     * @param array $config
     * @param string $deliveryId
     * @param string $topic
     * @param string $body
     * @return array{status: int, error: string, retry_after: int}
     */
    public function sendConfigured(
        #[SensitiveParameter] array $config,
        string $deliveryId,
        string $topic,
        #[SensitiveParameter] string $body
    ): array {
        try {
            $transport = DeliveryOptions::normalize($config);
        } catch (LocalizedException) {
            return $this->result(error: 'invalid_request');
        }
        $type = $config['auth_type'] ?? (($config['bearer'] ?? '') !== '' ? 'bearer' : 'none');
        $bearer = $type === 'none' ? '' : ($config['bearer'] ?? null);
        if (in_array($type, ['none', 'bearer'], true) && ($config['custom_headers'] ?? []) === []
            && is_string($config['url'] ?? null) && is_string($config['secret'] ?? null) && is_string($bearer)
            && ($type === 'none' || $bearer !== '')
            && $transport === DeliveryOptions::DEFAULTS && ($config['redelivery'] ?? false) !== true
        ) {
            return $this->send($config['url'], $config['secret'], $bearer, $deliveryId, $topic, $body);
        }

        return $this->deliver($config, $deliveryId, $topic, $body, transport: $transport);
    }

    /**
     * Send a validation request using a fresh DNS snapshot and a single HTTPS deadline.
     *
     * @param array $config Includes a current resolved_addresses list bound to the configured hostname by the caller.
     * @param string $requestId
     * @param string $topic
     * @param string $body
     * @param int $timeoutMs
     * @return array{status: int, error: string, retry_after: int, body?: string}
     */
    public function validateAction(
        #[SensitiveParameter] array $config,
        string $requestId,
        string $topic,
        #[SensitiveParameter] string $body,
        int $timeoutMs
    ): array {
        $deadline = hrtime(true) + max(1, min($timeoutMs, self::MAX_VALIDATION_TIMEOUT_MS)) * 1_000_000;
        if (!in_array($config['auth_type'] ?? 'none', ['none', 'bearer'], true)) {
            return $this->result(error: 'unsupported_auth');
        }

        $addresses = $config['resolved_addresses'] ?? null;
        if (!is_array($addresses) || $addresses === [] || !array_is_list($addresses)) {
            return $this->result(error: 'dns_failure');
        }

        return $this->deliver($config, $requestId, $topic, $body, $deadline);
    }

    /**
     * Validate the destination, prepare authorization and sign the exact transmitted bytes.
     *
     * @param array $config
     * @param string $deliveryId
     * @param string $topic
     * @param string $body
     * @param int|null $deadline Absolute monotonic time in nanoseconds for validation.
     * @param array $transport
     * @phpstan-param array{http_method: string, payload_format: string, timeout_ms: int} $transport
     * @return array{status: int, error: string, retry_after: int, body?: string}
     */
    private function deliver(
        #[SensitiveParameter] array $config,
        string $deliveryId,
        string $topic,
        #[SensitiveParameter] string $body,
        ?int $deadline = null,
        array $transport = DeliveryOptions::DEFAULTS
    ): array {
        try {
            $endpoint = $this->policy->parse(is_string($config['url'] ?? null) ? $config['url'] : '');
        } catch (InvalidArgumentException) {
            return $this->result(error: 'invalid_endpoint');
        }

        $secret = $config['secret'] ?? null;
        if (!is_string($secret) || $secret === ''
            || !preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/', $deliveryId)
            || !preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/', $topic)
        ) {
            return $this->result(error: 'invalid_request');
        }

        try {
            $auth = $this->auth->normalize($config);
        } catch (LocalizedException) {
            return $this->result(error: 'invalid_request');
        }

        $contentType = 'application/json';
        if ($transport['payload_format'] === 'form') {
            try {
                $body = DeliveryOptions::formBody($body);
            } catch (JsonException) {
                return $this->result(error: 'invalid_json');
            }
            $contentType = 'application/x-www-form-urlencoded';
        }

        $destination = $this->pin($endpoint['host'], $deadline === null ? null : $config['resolved_addresses']);
        if (isset($destination['error'])) {
            return $this->result(error: $destination['error']);
        }

        $authHeader = match ($auth['auth_type']) {
            'bearer' => 'Authorization: Bearer ' . $auth['bearer'],
            'basic' => 'Authorization: Basic ' . base64_encode($auth['basic_username'] . ':' . $auth['basic_password']),
            'api_key' => $auth['api_key_header'] . ': ' . $auth['api_key'],
            default => '',
        };
        if ($auth['auth_type'] === 'oauth2') {
            $cacheKey = hash('sha256', json_encode([
                $endpoint['url'],
                $auth['oauth_token_url'],
                $auth['oauth_client_id'],
                $auth['oauth_client_secret'],
                $auth['oauth_scope'],
                $auth['oauth_client_auth'],
            ], JSON_THROW_ON_ERROR));
            $token = $this->token($auth, $cacheKey);
            if (!isset($token['token'])) {
                return $token;
            }
            $authHeader = 'Authorization: Bearer ' . $token['token'];
        }

        $timestamp = time();
        $headers = [
            'Content-Type: ' . $contentType,
            'Expect:',
            'X-KramKit-Timestamp: ' . $timestamp,
            'X-KramKit-Signature: v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret),
            'X-KramKit-Delivery: ' . $deliveryId,
            'Idempotency-Key: ' . $deliveryId,
            'X-KramKit-Event: ' . $topic,
        ];
        if ($deadline === null && ($config['redelivery'] ?? false) === true) {
            $headers[] = 'X-KramKit-Redelivery: 1';
        }
        if ($authHeader !== '') {
            $headers[] = $authHeader;
        }
        foreach ($auth['custom_headers'] as $header) {
            $headers[] = $header['name'] . ': ' . $header['value'];
        }

        $result = $this->request(
            $endpoint['url'],
            $destination['pin'],
            $headers,
            $body,
            $deadline === null ? 0 : self::MAX_VALIDATION_RESPONSE_BYTES,
            $deadline,
            $transport['http_method'],
            $transport['timeout_ms']
        );
        if (isset($cacheKey) && $result['status'] === 401) {
            unset($this->tokenCache[$cacheKey]);
        }
        return $result;
    }

    /**
     * Validate every address from a DNS lookup or a previously resolved snapshot before pinning.
     *
     * @param string $host
     * @param list<mixed>|null $addresses
     * @return array{pin: string}|array{error: string}
     */
    private function pin(string $host, ?array $addresses = null): array
    {
        if (!extension_loaded('curl') || !defined('CURL_SSLVERSION_TLSv1_2') || !defined('CURLOPT_PATH_AS_IS')) {
            return ['error' => 'transport_unavailable'];
        }

        $supplied = $addresses !== null;
        $addresses ??= $this->dns->resolve($host);
        if (!$addresses) {
            return ['error' => 'dns_failure'];
        }

        // PHP exposes this option when built with libcurl 7.59 or later.
        $multiple = defined('CURLOPT_HAPPY_EYEBALLS_TIMEOUT_MS');
        $ipv4 = [];
        $ipv6 = [];
        foreach ($addresses as $address) {
            if ($supplied && (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false)) {
                return ['error' => 'dns_failure'];
            }
            if (!$this->policy->isPublicAddress($address)) {
                return ['error' => 'blocked_address'];
            }
            if (str_contains($address, ':')) {
                $ipv6[$address] = $multiple ? '[' . $address . ']' : $address;
            } else {
                $ipv4[$address] = $address;
            }
        }

        $pins = array_values(array_merge($ipv4, $ipv6));
        if (!$pins) {
            return ['error' => 'network_error'];
        }
        // libcurl 7.59 added support for multiple addresses in a resolve entry.
        $addressList = $multiple ? implode(',', $pins) : $pins[0];
        return ['pin' => $host . ':443:' . $addressList];
    }

    /**
     * Reuse a short-lived client token or exchange credentials at a separately pinned endpoint.
     *
     * @param array $auth
     * @param string $cacheKey
     * @return array{token: string}|array{status: int, error: string, retry_after: int}
     */
    private function token(#[SensitiveParameter] array $auth, string $cacheKey): array
    {
        $now = time();
        $cached = $this->tokenCache[$cacheKey] ?? null;
        if ($cached !== null && $cached['expiry'] > $now) {
            return ['token' => $cached['token']];
        }
        unset($this->tokenCache[$cacheKey]);

        $endpoint = $this->policy->parse($auth['oauth_token_url']);
        $tokenDestination = $this->pin($endpoint['host']);
        if (isset($tokenDestination['error'])) {
            return $this->result(error: 'oauth_' . $tokenDestination['error']);
        }

        $headers = ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json', 'Expect:'];
        $fields = ['grant_type' => 'client_credentials'];
        if ($auth['oauth_scope'] !== '') {
            $fields['scope'] = $auth['oauth_scope'];
        }
        if ($auth['oauth_client_auth'] === 'client_secret_basic') {
            $headers[] = 'Authorization: Basic ' . base64_encode(
                urlencode($auth['oauth_client_id']) . ':' . urlencode($auth['oauth_client_secret'])
            );
        } else {
            $fields['client_id'] = $auth['oauth_client_id'];
            $fields['client_secret'] = $auth['oauth_client_secret'];
        }
        $response = $this->request(
            $endpoint['url'],
            $tokenDestination['pin'],
            $headers,
            http_build_query($fields, '', '&'),
            self::MAX_TOKEN_RESPONSE_BYTES
        );
        if ($response['error'] !== '') {
            $error = match (true) {
                $response['status'] === 0 => 'oauth_' . $response['error'],
                $response['status'] === 429 => 'oauth_rate_limited',
                $response['status'] === 408 => 'oauth_timeout',
                $response['status'] === 425 || $response['status'] >= 500 => 'oauth_unavailable',
                in_array($response['status'], [400, 401, 403], true) => 'oauth_client_rejected',
                $response['status'] >= 300 && $response['status'] < 400 => 'oauth_redirect',
                default => 'oauth_http_error',
            };
            return $this->result(error: $error, retryAfter: $response['retry_after']);
        }

        try {
            $data = json_decode($response['body'], true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->result(error: 'oauth_invalid_json');
        }

        if (!is_array($data) || !is_string($data['access_token'] ?? null)
            || !$this->auth->isBearerToken($data['access_token'], 4096)
            || !is_string($data['token_type'] ?? null) || strcasecmp($data['token_type'], 'Bearer') !== 0
        ) {
            return $this->result(error: 'oauth_invalid_response');
        }

        $expiry = $data['expires_in'] ?? 0;
        if (is_string($expiry) && preg_match('/\A[0-9]{1,10}\z/', $expiry)) {
            $expiry = (int)$expiry;
        }
        if (is_int($expiry) && $expiry > self::TOKEN_EXPIRY_MARGIN) {
            if (count($this->tokenCache) >= self::MAX_TOKEN_CACHE_ENTRIES) {
                array_shift($this->tokenCache);
            }
            $this->tokenCache[$cacheKey] = [
                'token' => $data['access_token'],
                'expiry' => $now + min(self::MAX_TOKEN_CACHE_SECONDS, $expiry - self::TOKEN_EXPIRY_MARGIN),
            ];
        }
        return ['token' => $data['access_token']];
    }

    /**
     * Limit response headers and optionally read a bounded body on HTTP 200.
     *
     * @param string $url
     * @param string $resolve
     * @param list<string> $headers
     * @param string $body
     * @param int $maxResponseBytes
     * @param int|null $deadline Absolute monotonic time in nanoseconds for validation.
     * @param string $method
     * @param int $timeoutMs
     * @return array{status: int, error: string, retry_after: int, body?: string}
     */
    private function request(
        #[SensitiveParameter] string $url,
        string $resolve,
        #[SensitiveParameter] array $headers,
        #[SensitiveParameter] string $body,
        int $maxResponseBytes,
        ?int $deadline = null,
        string $method = 'POST',
        int $timeoutMs = DeliveryOptions::MAX_TIMEOUT_MS
    ): array {
        $status = 0;
        $currentStatus = 0;
        $retryAfter = null;
        $headerBytes = 0;
        $responseBody = '';
        $bodyTooLarge = false;
        $captureBody = $maxResponseBytes > 0;
        $options = [
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_USERAGENT => 'KramKit-Webhooks/2.0',
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(self::CONNECT_TIMEOUT_MS, $timeoutMs),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function (
                $handle,
                string $line
            ) use (
                &$status,
                &$currentStatus,
                &$retryAfter,
                &$headerBytes,
                $captureBody
            ): int {
                $length = strlen($line);
                $headerBytes += $length;
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    return 0;
                }

                if (preg_match('/\AHTTP\/[0-9.]+ ([1-5][0-9]{2})(?:[ \r\n]|\z)/', $line, $match)) {
                    $currentStatus = (int)$match[1];
                    $retryAfter = null;
                } elseif (strncasecmp($line, 'Retry-After:', 12) === 0) {
                    $retryAfter ??= trim(substr($line, 12), " \t\r\n");
                } elseif (($currentStatus >= 200 || $currentStatus === 101) && ($line === "\r\n" || $line === "\n")) {
                    $status = $currentStatus;
                    return $captureBody && $status === 200 ? $length : 0;
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function (
                $handle,
                string $chunk
            ) use (
                $captureBody,
                $maxResponseBytes,
                &$status,
                &$responseBody,
                &$bodyTooLarge
            ): int {
                if (!$captureBody || $status !== 200) {
                    return 0;
                }
                $length = strlen($chunk);
                if (strlen($responseBody) + $length > $maxResponseBytes) {
                    $bodyTooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;
                return $length;
            },
        ];
        if ($method !== 'POST') {
            $options[CURLOPT_CUSTOMREQUEST] = $method;
        }
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[constant('CURLOPT_PROTOCOLS_STR')] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        if ($deadline !== null) {
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                return $this->result(error: 'timeout');
            }
            $remainingMs = max(1, (int)($remaining / 1_000_000));
            $options[CURLOPT_TIMEOUT_MS] = $remainingMs;
            $options[CURLOPT_CONNECTTIMEOUT_MS] = $remainingMs;
        }

        $errno = $this->execute($url, $options);
        if ($deadline !== null && hrtime(true) >= $deadline) {
            return $this->result(error: 'timeout');
        }
        if ($headerBytes > self::MAX_HEADER_BYTES || $bodyTooLarge) {
            return $this->result(error: 'response_too_large');
        }
        if ($captureBody && $status === 200 && $errno === CURLE_OK) {
            return $this->result($status) + ['body' => $responseBody];
        }
        if (!$captureBody && $status >= 200 && $status < 300) {
            return $this->result($status);
        }
        if ($status !== 0 && (!$captureBody || $status !== 200)) {
            return $this->result($status, 'http_error', $this->retryDelay($retryAfter));
        }

        $error = match ($errno) {
            null => 'transport_unavailable',
            CURLE_OPERATION_TIMEDOUT => 'timeout',
            CURLE_COULDNT_RESOLVE_HOST => 'dns_failure',
            CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT,
            CURLE_SSL_CACERT_BADFILE => 'tls_error',
            default => 'network_error'
        };
        return $this->result(error: $error);
    }

    /**
     * Send with Magento’s HTTP client and return only a transport code or a configuration failure.
     *
     * @param string $url
     * @param array $options
     * @return int|null
     */
    protected function execute(#[SensitiveParameter] string $url, #[SensitiveParameter] array $options): ?int
    {
        // A fresh client prevents connection reuse across validated DNS snapshots.
        $client = new Curl();
        $client->setOptions($options);
        try {
            $client->post($url, $options[CURLOPT_POSTFIELDS]);
            return CURLE_OK;
        } catch (ValueError) {
            return null;
        } catch (Exception $exception) {
            // Magento exposes only the transport message. Never persist it or the request URL.
            $message = strtolower($exception->getMessage());
            return match (true) {
                str_contains($message, 'timed out'), str_contains($message, 'timeout') => CURLE_OPERATION_TIMEDOUT,
                str_contains($message, 'resolve host') => CURLE_COULDNT_RESOLVE_HOST,
                str_contains($message, 'ssl'), str_contains($message, 'tls'),
                str_contains($message, 'certificate') => CURLE_SSL_CONNECT_ERROR,
                default => CURLE_COULDNT_CONNECT,
            };
        }
    }

    /**
     * Convert Retry-After seconds or an HTTP date to a bounded delay.
     *
     * @param string|null $value
     * @return int
     */
    private function retryDelay(?string $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (preg_match('/\A[0-9]+\z/', $value)) {
            return min((int)$value, self::MAX_RETRY_AFTER);
        }
        if (strlen($value) !== 29 || preg_match('/[^a-zA-Z0-9,: ]/', $value)) {
            return 0;
        }

        $format = 'D, d M Y H:i:s \G\M\T';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('GMT'));
        if ($date === false || $date->format($format) !== $value) {
            return 0;
        }
        return max(0, min($date->getTimestamp() - time(), self::MAX_RETRY_AFTER));
    }

    /**
     * Build a delivery outcome that contains no request or response content.
     *
     * @param int $status
     * @param string $error
     * @param int $retryAfter
     * @return array{status: int, error: string, retry_after: int}
     */
    private function result(int $status = 0, string $error = '', int $retryAfter = 0): array
    {
        return ['status' => $status, 'error' => $error, 'retry_after' => $retryAfter];
    }
}
