<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Http;

use InvalidArgumentException;
use JsonException;
use Magento\Framework\Exception\LocalizedException;
use SensitiveParameter;

class AuthConfig
{
    public const FIELDS = [
        'auth_type', 'bearer', 'clear_bearer', 'basic_username', 'basic_password', 'api_key_header', 'api_key',
        'oauth_token_url', 'oauth_client_id', 'oauth_client_secret', 'oauth_scope', 'clear_oauth_scope',
        'oauth_client_auth', 'custom_headers', 'clear_custom_headers',
    ];
    public const MAX_CUSTOM_HEADERS = 5;

    private const AUTH_FIELDS = [
        'none' => [],
        'bearer' => ['bearer'],
        'basic' => ['basic_username', 'basic_password'],
        'api_key' => ['api_key_header', 'api_key'],
        'oauth2' => ['oauth_token_url', 'oauth_client_id', 'oauth_client_secret', 'oauth_scope', 'oauth_client_auth'],
    ];
    private const SENSITIVE_FIELDS = ['bearer', 'basic_password', 'api_key', 'oauth_client_secret'];
    private const RESERVED_HEADERS = [
        'authorization', 'connection', 'content-encoding', 'content-length', 'content-type', 'cookie', 'expect',
        'forwarded', 'host', 'idempotency-key', 'keep-alive', 'origin', 'range', 'referer', 'set-cookie', 'te',
        'trailer', 'transfer-encoding', 'upgrade', 'via', 'true-client-ip', 'x-client-ip', 'x-cluster-client-ip',
        'x-host', 'x-method-override', 'x-real-ip', 'x-remote-addr', 'x-remote-ip',
    ];
    private const RESERVED_PREFIXES = [
        'access-control-', 'cf-', 'content-', 'forwarded-', 'if-', 'proxy-', 'sec-', 'x-envoy-', 'x-forwarded-',
        'x-http-method', 'x-kramkit-', 'x-original-', 'x-rewrite-',
    ];

    /**
     * Use the delivery URL policy for OAuth token endpoints as well.
     *
     * @param EndpointPolicy $policy
     */
    public function __construct(private readonly EndpointPolicy $policy)
    {
    }

    /**
     * Retain blank write-only fields and discard credentials from previously selected modes.
     *
     * @param array $input
     * @param array $prior
     * @param bool $changedUrl
     * @return array
     */
    public function merge(
        #[SensitiveParameter] array $input,
        #[SensitiveParameter] array $prior,
        bool $changedUrl
    ): array {
        foreach (self::FIELDS as $field) {
            if ($field !== 'custom_headers' && array_key_exists($field, $input)
                && !is_string($input[$field]) && !is_int($input[$field]) && !is_bool($input[$field])
            ) {
                throw new LocalizedException(__('Check the authentication fields.'));
            }
        }

        $previous = $this->normalize($prior);
        $type = (string)($input['auth_type'] ?? $previous['auth_type']);
        if (!isset($input['auth_type']) && $type === 'none' && (string)($input['bearer'] ?? '') !== '') {
            $type = 'bearer';
        }
        if ($type === 'bearer' && (string)($input['clear_bearer'] ?? '') === '1') {
            $type = 'none';
        }
        if (!isset(self::AUTH_FIELDS[$type])) {
            throw new LocalizedException(__('Choose an available webhook authentication method.'));
        }

        $candidate = ['auth_type' => $type];
        $matching = $previous['auth_type'] === $type ? $previous : [];
        foreach (self::AUTH_FIELDS[$type] as $field) {
            $replacement = (string)($input[$field] ?? '');
            $candidate[$field] = $replacement !== '' ? $replacement : ($matching[$field] ?? '');
        }
        if ($type === 'oauth2' && (string)($input['clear_oauth_scope'] ?? '') === '1') {
            $candidate['oauth_scope'] = '';
        }
        $candidate['custom_headers'] = (string)($input['clear_custom_headers'] ?? '') === '1'
            ? [] : $this->mergeHeaders($input['custom_headers'] ?? null, $previous['custom_headers']);
        $candidate = $this->normalize($candidate);

        if ($changedUrl) {
            $priorValues = array_merge(
                array_intersect_key($previous, array_flip(self::SENSITIVE_FIELDS)),
                array_column($previous['custom_headers'], 'value')
            );
            $nextValues = array_merge(
                array_intersect_key($candidate, array_flip(self::SENSITIVE_FIELDS)),
                array_column($candidate['custom_headers'], 'value')
            );
            foreach ($nextValues as $value) {
                if ($value !== '' && in_array($value, $priorValues, true)) {
                    throw new LocalizedException(__(
                        'Remove or replace saved authentication credentials and custom header values when '
                        . 'changing the delivery URL.'
                    ));
                }
            }
        }
        if ($type === 'api_key' && $matching
            && strcasecmp($matching['api_key_header'], $candidate['api_key_header']) !== 0
            && $matching['api_key'] === $candidate['api_key']
        ) {
            throw new LocalizedException(__('Replace the API key when changing its header name.'));
        }
        if ($type === 'oauth2' && $matching
            && ($matching['oauth_token_url'] !== $candidate['oauth_token_url']
                || $matching['oauth_client_id'] !== $candidate['oauth_client_id'])
            && $matching['oauth_client_secret'] === $candidate['oauth_client_secret']
        ) {
            throw new LocalizedException(__(
                'Replace the OAuth client secret when changing the token URL or client ID.'
            ));
        }

        return $candidate;
    }

    /**
     * Validate decrypted connection settings, including the original bearer-only format.
     *
     * @param array $config
     * @return array
     */
    public function normalize(#[SensitiveParameter] array $config): array
    {
        $type = $config['auth_type'] ?? (($config['bearer'] ?? '') !== '' ? 'bearer' : 'none');
        if (!is_string($type) || !isset(self::AUTH_FIELDS[$type])) {
            throw new LocalizedException(__('Choose an available webhook authentication method.'));
        }
        $result = ['auth_type' => $type, 'bearer' => ''];
        foreach (self::AUTH_FIELDS[$type] as $field) {
            $value = $config[$field] ?? '';
            if (!is_string($value)) {
                throw new LocalizedException(__('Check the authentication fields.'));
            }
            $result[$field] = $value;
        }

        switch ($type) {
            case 'bearer':
                if (!$this->isBearerToken($result['bearer'], 1024)) {
                    throw new LocalizedException(__(
                        'Enter a valid bearer token up to 1024 characters, without the Bearer prefix.'
                    ));
                }
                break;
            case 'basic':
                if (!$this->isCredential($result['basic_username'], 256)
                    || str_contains($result['basic_username'], ':')
                    || !$this->isCredential($result['basic_password'], 1024)
                ) {
                    throw new LocalizedException(__(
                        'Enter a Basic username without a colon and a password. Use up to 256 bytes for the '
                        . 'username and 1024 bytes for the password.'
                    ));
                }
                break;
            case 'api_key':
                $this->validateHeader($result['api_key_header'], $result['api_key']);
                break;
            case 'oauth2':
                $result = $this->validateOAuth($result);
                break;
        }

        $used = $type === 'api_key' ? [strtolower($result['api_key_header']) => true] : [];
        $result['custom_headers'] = [];
        foreach ($this->headerRows($config['custom_headers'] ?? []) as $row) {
            $this->validateHeader($row['name'], $row['value']);
            $name = strtolower($row['name']);
            if (isset($used[$name])) {
                throw new LocalizedException(__('Use distinct API key and custom header names.'));
            }
            $used[$name] = true;
            $result['custom_headers'][] = $row;
        }

        return $result;
    }

    /**
     * Describe the selected authentication without credentials or header values.
     *
     * @param array $config
     * @return array{auth_type: string, has_bearer: bool, oauth_client_auth: string, header_count: int}
     */
    public function summary(#[SensitiveParameter] array $config): array
    {
        $auth = $this->normalize($config);
        return [
            'auth_type' => $auth['auth_type'],
            'has_bearer' => $auth['auth_type'] === 'bearer',
            'oauth_client_auth' => $auth['oauth_client_auth'] ?? 'client_secret_basic',
            'header_count' => count($auth['custom_headers']),
        ];
    }

    /**
     * Check the token alphabet and byte limit before building the Authorization header.
     *
     * @param string $value
     * @param int $maxLength
     * @return bool
     */
    public function isBearerToken(#[SensitiveParameter] string $value, int $maxLength): bool
    {
        return strlen($value) <= $maxLength && preg_match('~\A[a-zA-Z0-9._\x7e+/-]+=*\z~', $value) === 1;
    }

    /**
     * Validate the provider URL, client credentials, scope and client authentication method.
     *
     * @param array $oauth
     * @return array
     */
    private function validateOAuth(#[SensitiveParameter] array $oauth): array
    {
        try {
            $oauth['oauth_token_url'] = $this->policy->parse($oauth['oauth_token_url'])['url'];
        } catch (InvalidArgumentException) {
            throw new LocalizedException(__('Enter an OAuth token URL with a public HTTPS hostname on port 443.'));
        }
        if (!$this->isCredential($oauth['oauth_client_id'], 512)
            || !$this->isCredential($oauth['oauth_client_secret'], 1024)
        ) {
            throw new LocalizedException(__(
                'Enter an OAuth client ID and client secret. Use up to 512 bytes for the ID and 1024 bytes for '
                . 'the secret.'
            ));
        }
        $scope = $oauth['oauth_scope'];
        if ($scope !== '' && (strlen($scope) > 1024
            || !preg_match('/\A[\x21\x23-\x5b\x5d-\x7e]+(?: [\x21\x23-\x5b\x5d-\x7e]+)*\z/', $scope))
        ) {
            throw new LocalizedException(__(
                'Enter OAuth scope names separated by single spaces, up to 1024 characters.'
            ));
        }
        $oauth['oauth_client_auth'] = $oauth['oauth_client_auth'] !== ''
            ? $oauth['oauth_client_auth']
            : 'client_secret_basic';
        if (!in_array($oauth['oauth_client_auth'], ['client_secret_basic', 'client_secret_post'], true)) {
            throw new LocalizedException(__('Choose an available OAuth client authentication method.'));
        }
        return $oauth;
    }

    /**
     * Reject empty credentials, control characters and values exceeding the byte limit.
     *
     * @param string $value
     * @param int $maxLength
     * @return bool
     */
    private function isCredential(#[SensitiveParameter] string $value, int $maxLength): bool
    {
        return $value !== '' && strlen($value) <= $maxLength && preg_match('/\A[^\p{Cc}]+\z/u', $value) === 1;
    }

    /**
     * Keep merchant headers separate from routing, signing and transport headers.
     *
     * @param string $name
     * @param string $value
     * @return void
     */
    private function validateHeader(#[SensitiveParameter] string $name, #[SensitiveParameter] string $value): void
    {
        $lower = strtolower($name);
        if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9-]{0,63}\z/', $name) || in_array($lower, self::RESERVED_HEADERS, true)) {
            throw new LocalizedException(__(
                'Enter a header name of up to 64 letters, digits or hyphens and avoid reserved names.'
            ));
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                throw new LocalizedException(__(
                    'Enter a header name of up to 64 letters, digits or hyphens and avoid reserved names.'
                ));
            }
        }
        if (strlen($value) > 1024 || !preg_match('/\A[\x21-\x7e](?:[\x20-\x7e]*[\x21-\x7e])?\z/', $value)) {
            throw new LocalizedException(__(
                'Enter a header value of up to 1024 printable ASCII characters without leading or trailing spaces.'
            ));
        }
    }

    /**
     * Restore unchanged write-only values only when their header names still match.
     *
     * @param mixed $input
     * @param array $previous
     * @return list<array{name: string, value: string}>
     */
    private function mergeHeaders(#[SensitiveParameter] mixed $input, #[SensitiveParameter] array $previous): array
    {
        if ($input === null || $input === '') {
            return $previous;
        }
        if (is_string($input) && strlen($input) <= 16384) {
            try {
                $input = json_decode($input, true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new LocalizedException(__('Enter valid JSON for custom headers.'));
            }
        }

        $headers = [];
        foreach ($this->headerRows($input, true) as $index => $row) {
            if (($row['remove'] ?? '') === '1') {
                continue;
            }
            $old = $previous[$index] ?? ['name' => '', 'value' => ''];
            $name = $row['name'] !== '' ? $row['name'] : $old['name'];
            $value = $row['value'] !== '' ? $row['value'] : $old['value'];
            if ($name === '' && $value === '') {
                continue;
            }
            if ($old['value'] !== '' && strcasecmp($old['name'], $name) !== 0 && $old['value'] === $value) {
                throw new LocalizedException(__('Replace the custom header value when changing its name.'));
            }
            $headers[] = ['name' => $name, 'value' => $value];
        }
        return $headers;
    }

    /**
     * Validate the number and shape of custom header rows.
     *
     * @param mixed $rows
     * @param bool $editable
     * @return array
     */
    private function headerRows(#[SensitiveParameter] mixed $rows, bool $editable = false): array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_CUSTOM_HEADERS) {
            throw new LocalizedException(__('Enter up to five custom header rows.'));
        }
        $allowedKeys = $editable ? ['name', 'value', 'remove'] : ['name', 'value'];
        foreach ($rows as $row) {
            if (!is_array($row) || array_diff(array_keys($row), $allowedKeys) || !is_string($row['name'] ?? null)
                || !is_string($row['value'] ?? null) || (isset($row['remove']) && !is_string($row['remove']))
            ) {
                throw new LocalizedException(__('Enter a name and value for each custom header.'));
            }
        }
        return $rows;
    }
}
