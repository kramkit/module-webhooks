<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Http;

use KramKit\Webhooks\Model\Http\DnsResolver;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use KramKit\Webhooks\Model\Http\Sender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfiguredSenderTest extends TestCase
{
    private const DESTINATION = ['url' => 'https://receiver.example.org/hook', 'secret' => 'signing-secret'];
    private const OAUTH = [
        'auth_type' => 'oauth2', 'oauth_token_url' => 'https://auth.example.org/token',
        'oauth_client_id' => 'client:id', 'oauth_client_secret' => 'example+secret', 'oauth_scope' => 'events send',
    ];

    public function testKeepsSigningWithBasicAndASeparateCustomHeader(): void
    {
        $sender = $this->sender();
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options): int {
                self::assertSame(self::DESTINATION['url'], $url);
                $headers = $options[CURLOPT_HTTPHEADER];
                self::assertContains('Authorization: Basic ' . base64_encode('username:password:123'), $headers);
                self::assertContains('X-Channel: orders', $headers);
                self::assertContains('Idempotency-Key: delivery-id', $headers);
                self::assertStringContainsString('X-KramKit-Signature: v1=', implode("\n", $headers));
                return self::respond($options, 204);
            }
        );
        $result = $sender->sendConfigured(self::DESTINATION + [
            'auth_type' => 'basic', 'basic_username' => 'username', 'basic_password' => 'password:123',
            'custom_headers' => [['name' => 'X-Channel', 'value' => 'orders']],
        ], 'delivery-id', 'order.created', '{}');
        self::assertSame(['status' => 204, 'error' => '', 'retry_after' => 0], $result);
    }

    public function testSendsApiKeyAndPreservesExistingSenderOverrides(): void
    {
        $sender = $this->sender();
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options): int {
                self::assertContains('x-api-key: key-value', $options[CURLOPT_HTTPHEADER]);
                self::assertStringNotContainsString('Authorization:', implode("\n", $options[CURLOPT_HTTPHEADER]));
                return self::respond($options, 204);
            }
        );
        $result = $sender->sendConfigured(self::DESTINATION + [
            'auth_type' => 'api_key', 'api_key_header' => 'x-api-key', 'api_key' => 'key-value',
        ], 'delivery-id', 'order.created', '{}');
        self::assertSame(204, $result['status']);

        $legacy = new class extends Sender {
            public function __construct()
            {
            }

            public function send(
                string $url,
                string $secret,
                string $bearer,
                string $deliveryId,
                string $topic,
                string $body
            ): array {
                return [$url, $secret, $bearer, $deliveryId, $topic, $body];
            }
        };
        $destination = self::DESTINATION + ['bearer' => 'legacy'];
        $request = $legacy->sendConfigured($destination, 'delivery-id', 'order.created', '{}');
        self::assertSame([
            self::DESTINATION['url'], self::DESTINATION['secret'], 'legacy', 'delivery-id', 'order.created', '{}',
        ], $request);
    }

    public function testSignsEncodedFormBytesAndUsesTheSelectedMethodAndTimeout(): void
    {
        $sender = $this->sender();
        $body = '{"city":"São Paulo & Porto","items":[{"id":7}],"empty":{},"active":true,"optional":null}';
        $encoded = 'city=S%C3%A3o+Paulo+%26+Porto&items=%5B%7B%22id%22%3A7%7D%5D&empty=%7B%7D'
            . '&active=true&optional=null';
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options) use ($encoded): int {
                self::assertSame(self::DESTINATION['url'], $url);
                self::assertSame('PUT', $options[CURLOPT_CUSTOMREQUEST]);
                self::assertSame(1250, $options[CURLOPT_TIMEOUT_MS]);
                self::assertSame(1250, $options[CURLOPT_CONNECTTIMEOUT_MS]);
                self::assertSame($encoded, $options[CURLOPT_POSTFIELDS]);
                self::assertSame(['receiver.example.org:443:8.8.8.8'], $options[CURLOPT_RESOLVE]);
                self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
                self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
                $headers = $options[CURLOPT_HTTPHEADER];
                self::assertContains('Content-Type: application/x-www-form-urlencoded', $headers);
                self::assertContains('Authorization: Bearer legacy', $headers);
                self::assertNotContains('X-KramKit-Redelivery: 1', $headers);
                self::assertSame(1, preg_match('/^X-KramKit-Timestamp: (\d+)$/m', implode("\n", $headers), $match));
                $signature = hash_hmac('sha256', $match[1] . '.' . $encoded, self::DESTINATION['secret']);
                self::assertContains(
                    'X-KramKit-Signature: v1=' . $signature,
                    $headers
                );
                return self::respond($options, 204);
            }
        );
        $result = $sender->sendConfigured(self::DESTINATION + [
            'bearer' => 'legacy', 'http_method' => 'PUT', 'payload_format' => 'form', 'timeout_ms' => '1250',
        ], 'delivery-id', 'order.created', $body);
        self::assertSame(204, $result['status']);
    }

    public function testMarksRedeliveryWithDefaultTransportSettings(): void
    {
        $sender = $this->sender();
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options): int {
                self::assertArrayNotHasKey(CURLOPT_CUSTOMREQUEST, $options);
                self::assertTrue($options[CURLOPT_POST]);
                self::assertSame(10000, $options[CURLOPT_TIMEOUT_MS]);
                self::assertContains('Content-Type: application/json', $options[CURLOPT_HTTPHEADER]);
                self::assertContains('X-KramKit-Redelivery: 1', $options[CURLOPT_HTTPHEADER]);
                return self::respond($options, 204);
            }
        );
        $result = $sender->sendConfigured(self::DESTINATION + ['redelivery' => true], 'delivery-id', 'event', '{}');
        self::assertSame(204, $result['status']);
    }

    #[DataProvider('invalidTransport')]
    public function testRejectsInvalidTransportSettingsAndFormBodiesBeforeDns(
        array $config,
        string $body,
        string $error
    ): void {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::never())->method('resolve');
        $sender = $this->sender($dns);
        $sender->expects(self::never())->method('execute');
        $result = $sender->sendConfigured(self::DESTINATION + $config, 'delivery-id', 'order.created', $body);
        self::assertSame(['status' => 0, 'error' => $error, 'retry_after' => 0], $result);
    }

    public static function invalidTransport(): iterable
    {
        yield 'destructive method' => [['http_method' => 'DELETE'], '{}', 'invalid_request'];
        yield 'method injection' => [['http_method' => "POST\r\n"], '{}', 'invalid_request'];
        yield 'unrecognized encoding' => [['payload_format' => 'multipart'], '{}', 'invalid_request'];
        yield 'array encoding' => [['payload_format' => ['json']], '{}', 'invalid_request'];
        yield 'timeout too long' => [['timeout_ms' => 10001], '{}', 'invalid_request'];
        yield 'timeout too short' => [['timeout_ms' => '0'], '{}', 'invalid_request'];
        yield 'boolean timeout' => [['timeout_ms' => true], '{}', 'invalid_request'];
        yield 'decimal timeout' => [['timeout_ms' => 1.5], '{}', 'invalid_request'];
        yield 'null timeout' => [['timeout_ms' => null], '{}', 'invalid_request'];
        yield 'form from JSON list' => [['payload_format' => 'form'], '[]', 'invalid_json'];
        yield 'form from incomplete JSON' => [['payload_format' => 'form'], '{', 'invalid_json'];
    }

    public function testPinsTokenRequestAndDiscardsCachedTokenAfterReceiverUnauthorized(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturnMap([
            ['auth.example.org', ['8.8.4.4']], ['receiver.example.org', ['8.8.8.8']],
        ]);
        $sender = $this->sender($dns);
        $events = [];
        $sender->expects(self::exactly(5))->method('execute')->willReturnCallback(
            static function (string $url, array $options) use (&$events): int {
                $events[] = $url;
                $headers = $options[CURLOPT_HTTPHEADER];
                self::assertSame('', $options[CURLOPT_PROXY]);
                self::assertSame('*', $options[CURLOPT_NOPROXY]);
                self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
                self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
                self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
                if ($url === self::OAUTH['oauth_token_url']) {
                    self::assertSame(['auth.example.org:443:8.8.4.4'], $options[CURLOPT_RESOLVE]);
                    self::assertArrayNotHasKey(CURLOPT_CUSTOMREQUEST, $options);
                    self::assertTrue($options[CURLOPT_POST]);
                    self::assertSame(10000, $options[CURLOPT_TIMEOUT_MS]);
                    self::assertNotContains('X-KramKit-Redelivery: 1', $headers);
                    self::assertSame('grant_type=client_credentials&scope=events+send', $options[CURLOPT_POSTFIELDS]);
                    $credentials = base64_encode('client%3Aid:example%2Bsecret');
                    self::assertContains('Authorization: Basic ' . $credentials, $headers);
                    self::assertStringNotContainsString('X-Channel:', implode("\n", $headers));
                    $token = count($events) === 1 ? 'first' : 'replacement';
                    $body = '{"access_token":"' . $token . '","token_type":"bearer","expires_in":3600}';
                    return self::respond($options, 200, $body);
                }

                self::assertSame(['receiver.example.org:443:8.8.8.8'], $options[CURLOPT_RESOLVE]);
                self::assertSame('PATCH', $options[CURLOPT_CUSTOMREQUEST]);
                self::assertSame(4000, $options[CURLOPT_TIMEOUT_MS]);
                self::assertSame(3000, $options[CURLOPT_CONNECTTIMEOUT_MS]);
                self::assertContains('X-KramKit-Redelivery: 1', $headers);
                self::assertContains('X-Channel: test', $headers);
                $expectedToken = count($events) < 4 ? 'first' : 'replacement';
                self::assertContains('Authorization: Bearer ' . $expectedToken, $headers);
                return self::respond($options, count($events) === 3 ? 401 : 204);
            }
        );
        $config = self::DESTINATION + self::OAUTH + [
            'custom_headers' => [['name' => 'X-Channel', 'value' => 'test']],
            'http_method' => 'PATCH', 'timeout_ms' => 4000, 'redelivery' => true,
        ];
        foreach ([204, 401, 204] as $status) {
            self::assertSame($status, $sender->sendConfigured($config, 'delivery-id', 'order.created', '{}')['status']);
        }
        self::assertSame([
            self::OAUTH['oauth_token_url'], self::DESTINATION['url'], self::DESTINATION['url'],
            self::OAUTH['oauth_token_url'], self::DESTINATION['url'],
        ], $events);
    }

    #[DataProvider('tokenFailures')]
    public function testReturnsFixedTokenErrorsBeforeContactingReceiver(
        int $status,
        string $body,
        string $error,
        int $retryAfter
    ): void {
        $sender = $this->sender();
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options) use ($status, $body, $retryAfter): int {
                self::assertSame(self::OAUTH['oauth_token_url'], $url);
                parse_str($options[CURLOPT_POSTFIELDS], $form);
                self::assertSame(['grant_type' => 'client_credentials', 'scope' => 'events send',
                    'client_id' => 'client:id', 'client_secret' => 'example+secret'], $form);
                self::assertStringNotContainsString('Authorization:', implode("\n", $options[CURLOPT_HTTPHEADER]));
                return self::respond($options, $status, $body, $retryAfter ? ['Retry-After: ' . $retryAfter] : []);
            }
        );
        $config = self::DESTINATION + self::OAUTH + ['oauth_client_auth' => 'client_secret_post'];
        $result = $sender->sendConfigured($config, 'delivery-id', 'order.created', '{}');
        self::assertSame(['status' => 0, 'error' => $error, 'retry_after' => $retryAfter], $result);
    }

    public static function tokenFailures(): iterable
    {
        yield 'rate limited' => [429, 'private response', 'oauth_rate_limited', 60];
        yield 'credential failure' => [401, 'private response', 'oauth_client_rejected', 0];
        yield 'redirect refused' => [303, 'private response', 'oauth_redirect', 0];
        yield 'server failure' => [503, 'private response', 'oauth_unavailable', 45];
        yield 'invalid JSON' => [200, '{"provider_error":"private response"', 'oauth_invalid_json', 0];
        yield 'oversize response' => [200, str_repeat('s', 32769), 'oauth_response_too_large', 0];
        yield 'header-injection token' => [
            200, '{"access_token":"x\r\nInjected: true","token_type":"Bearer"}', 'oauth_invalid_response', 0,
        ];
    }

    public function testBlocksPrivateTokenAddressesBeforeCurl(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturnMap([
            ['receiver.example.org', ['8.8.8.8']], ['auth.example.org', ['8.8.4.4', '127.0.0.1']],
        ]);
        $sender = $this->sender($dns);
        $sender->expects(self::never())->method('execute');
        $result = $sender->sendConfigured(self::DESTINATION + self::OAUTH, 'id', 'topic', '{}');
        self::assertSame('oauth_blocked_address', $result['error']);
    }

    private function sender(?DnsResolver $dns = null): Sender
    {
        if ($dns === null) {
            $dns = $this->createStub(DnsResolver::class);
            $dns->method('resolve')->willReturn(['8.8.8.8']);
        }
        return $this->getMockBuilder(Sender::class)->setConstructorArgs([new EndpointPolicy(), $dns])
            ->onlyMethods(['execute'])->getMock();
    }

    private static function respond(array $options, int $status, string $body = '', array $headers = []): int
    {
        foreach (["HTTP/2 {$status}", ...$headers, ''] as $line) {
            if ($options[CURLOPT_HEADERFUNCTION](null, $line . "\r\n") === 0) {
                return CURLE_WRITE_ERROR;
            }
        }
        if ($body !== '' && $options[CURLOPT_WRITEFUNCTION](null, $body) === 0) {
            return CURLE_WRITE_ERROR;
        }
        return CURLE_OK;
    }
}
