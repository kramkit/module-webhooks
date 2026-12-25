<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Http;

use KramKit\Webhooks\Model\Http\DnsResolver;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use KramKit\Webhooks\Model\Http\Sender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ValidationSenderTest extends TestCase
{
    private const CONFIG = ['url' => 'https://notify.example.com/validate', 'secret' => 'validation-secret'];
    private const SNAPSHOT = ['resolved_addresses' => ['8.8.8.8']];

    public function testSignsAndPostsTheExactBytesToThePinnedEndpoint(): void
    {
        $sender = $this->sender();
        $body = "{\n  \"city\": \"München\"\n}\n";
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options) use ($body): int {
                self::assertSame(self::CONFIG['url'], $url);
                self::assertSame(['notify.example.com:443:8.8.8.8'], $options[CURLOPT_RESOLVE]);
                self::assertSame('', $options[CURLOPT_PROXY]);
                self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
                self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
                self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
                self::assertSame(CURL_SSLVERSION_TLSv1_2, $options[CURLOPT_SSLVERSION]);
                self::assertArrayNotHasKey(CURLOPT_CUSTOMREQUEST, $options);
                self::assertTrue($options[CURLOPT_POST]);
                self::assertGreaterThan(1, $options[CURLOPT_TIMEOUT_MS]);
                self::assertSame($body, $options[CURLOPT_POSTFIELDS]);
                if (defined('CURLOPT_PROTOCOLS_STR')) {
                    self::assertSame('https', $options[constant('CURLOPT_PROTOCOLS_STR')]);
                } else {
                    self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
                }

                $headers = $options[CURLOPT_HTTPHEADER];
                self::assertContains('Content-Type: application/json', $headers);
                self::assertNotContains('X-KramKit-Redelivery: 1', $headers);
                self::assertSame(1, preg_match('/^X-KramKit-Timestamp: (\d+)$/m', implode("\n", $headers), $match));
                self::assertContains(
                    'X-KramKit-Signature: v1=' . hash_hmac('sha256', $match[1] . '.' . $body, self::CONFIG['secret']),
                    $headers
                );
                self::assertContains('X-KramKit-Delivery: request-1', $headers);
                self::assertContains('Idempotency-Key: request-1', $headers);
                self::assertContains('X-KramKit-Event: checkout.validate', $headers);
                self::assertContains('Authorization: Bearer validation-token', $headers);

                $response = '{"decision":"allow"}';
                $receive = $options[CURLOPT_HEADERFUNCTION];
                $receive(null, "HTTP/2 200\r\n");
                self::assertSame(2, $receive(null, "\r\n"));
                self::assertSame(strlen($response), $options[CURLOPT_WRITEFUNCTION](null, $response));
                return CURLE_OK;
            }
        );

        self::assertSame(
            ['status' => 200, 'error' => '', 'retry_after' => 0, 'body' => '{"decision":"allow"}'],
            $sender->validateAction(
                [
                    'bearer' => 'validation-token', 'http_method' => 'PATCH', 'payload_format' => 'form',
                    'timeout_ms' => 1, 'redelivery' => true,
                ] + self::SNAPSHOT + self::CONFIG,
                'request-1',
                'checkout.validate',
                $body,
                3000
            )
        );
    }

    #[DataProvider('unusableConfig')]
    public function testRejectsUnusableConfigurationWithoutDnsOrTransport(array $overrides, string $error): void
    {
        $sender = $this->sender();
        $sender->expects(self::never())->method('execute');

        self::assertSame(
            ['status' => 0, 'error' => $error, 'retry_after' => 0],
            $sender->validateAction($overrides + self::CONFIG, 'request-1', 'checkout.validate', '{}', 3000)
        );
    }

    public static function unusableConfig(): iterable
    {
        yield 'missing snapshot' => [[], 'dns_failure'];
        yield 'empty snapshot' => [['resolved_addresses' => []], 'dns_failure'];
        yield 'non-list snapshot' => [['resolved_addresses' => ['host' => '8.8.8.8']], 'dns_failure'];
        yield 'non-string address' => [['resolved_addresses' => [123]], 'dns_failure'];
        yield 'malformed address' => [['resolved_addresses' => ['8.8.8.8:443']], 'dns_failure'];
        yield 'mixed public and loopback addresses' => [
            ['resolved_addresses' => ['8.8.8.8', '127.0.0.1']],
            'blocked_address',
        ];
        yield 'unsafe IPv6 address' => [['resolved_addresses' => ['fc00::1']], 'blocked_address'];
        yield 'OAuth token exchange' => [['auth_type' => 'oauth2'] + self::SNAPSHOT, 'unsupported_auth'];
        yield 'unsafe bearer' => [['bearer' => "token\r\n"] + self::SNAPSHOT, 'invalid_request'];
        yield 'non-HTTPS endpoint' => [['url' => 'http://notify.example.com/'] + self::SNAPSHOT, 'invalid_endpoint'];
    }

    public function testChargesSetupTimeToTheCappedTimeout(): void
    {
        $sender = $this->sender($this->slowPolicy());
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options): int {
                self::assertGreaterThan(0, $options[CURLOPT_TIMEOUT_MS]);
                self::assertLessThanOrEqual(2980, $options[CURLOPT_TIMEOUT_MS]);
                self::assertSame($options[CURLOPT_TIMEOUT_MS], $options[CURLOPT_CONNECTTIMEOUT_MS]);
                return CURLE_OPERATION_TIMEDOUT;
            }
        );

        self::assertSame(
            ['status' => 0, 'error' => 'timeout', 'retry_after' => 0],
            $sender->validateAction(self::CONFIG + self::SNAPSHOT, 'request-1', 'checkout.validate', '{}', 10000)
        );
    }

    public function testSkipsTransportWhenTheDeadlinePassedDuringSetup(): void
    {
        $sender = $this->sender($this->slowPolicy());
        $sender->expects(self::never())->method('execute');

        self::assertSame(
            ['status' => 0, 'error' => 'timeout', 'retry_after' => 0],
            $sender->validateAction(self::CONFIG + self::SNAPSHOT, 'request-1', 'checkout.validate', '{}', 0)
        );
    }

    public function testDiscardsACompleteButLateResponse(): void
    {
        $sender = $this->sender();
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options): int {
                usleep(120000);
                $options[CURLOPT_HEADERFUNCTION](null, "HTTP/2 200\r\n");
                $options[CURLOPT_HEADERFUNCTION](null, "\r\n");
                $options[CURLOPT_WRITEFUNCTION](null, '{}');
                return CURLE_OK;
            }
        );

        self::assertSame(
            ['status' => 0, 'error' => 'timeout', 'retry_after' => 0],
            $sender->validateAction(self::CONFIG + self::SNAPSHOT, 'request-1', 'checkout.validate', '{}', 100)
        );
    }

    #[DataProvider('responses')]
    public function testCapturesOnlyComplete200sWithinTheBodyLimit(
        array $headers,
        array $chunks,
        int $errno,
        array $expected
    ): void {
        $sender = $this->sender();
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options) use ($headers, $chunks, $errno): int {
                foreach ($headers as $header) {
                    if ($options[CURLOPT_HEADERFUNCTION](null, $header) === 0) {
                        return CURLE_WRITE_ERROR;
                    }
                }
                foreach ($chunks as $chunk) {
                    if ($options[CURLOPT_WRITEFUNCTION](null, $chunk) !== strlen($chunk)) {
                        return CURLE_WRITE_ERROR;
                    }
                }
                return $errno;
            }
        );

        self::assertSame(
            $expected,
            $sender->validateAction(self::CONFIG + self::SNAPSHOT, 'request-1', 'checkout.validate', '{}', 3000)
        );
    }

    public static function responses(): iterable
    {
        $ok = ["HTTP/2 200\r\n", "\r\n"];
        $chunk = str_repeat('x', 2048);
        yield 'exactly 4096 bytes' => [
            $ok,
            [$chunk, $chunk],
            CURLE_OK,
            ['status' => 200, 'error' => '', 'retry_after' => 0, 'body' => $chunk . $chunk],
        ];
        yield 'body limit exceeded after multiple chunks' => [
            $ok,
            [$chunk, $chunk, 'x'],
            CURLE_OK,
            ['status' => 0, 'error' => 'response_too_large', 'retry_after' => 0],
        ];
        yield 'transport reports a truncated response with a valid JSON prefix' => [
            $ok,
            ['{"decision":"allow"}'],
            CURLE_PARTIAL_FILE,
            ['status' => 0, 'error' => 'network_error', 'retry_after' => 0],
        ];
        yield '204 is an HTTP failure for validation' => [
            ["HTTP/2 204\r\n", "\r\n"],
            [],
            CURLE_OK,
            ['status' => 204, 'error' => 'http_error', 'retry_after' => 0],
        ];
        yield 'interim status and rate limit' => [
            ["HTTP/2 103\r\n", "\r\n", "HTTP/2 429\r\n", "Retry-After: 10\r\n", "\r\n"],
            [],
            CURLE_OK,
            ['status' => 429, 'error' => 'http_error', 'retry_after' => 10],
        ];
    }

    private function sender(?EndpointPolicy $policy = null): Sender&MockObject
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::never())->method('resolve');
        return $this->getMockBuilder(Sender::class)
            ->setConstructorArgs([$policy ?? new EndpointPolicy(), $dns])->onlyMethods(['execute'])->getMock();
    }

    private function slowPolicy(): EndpointPolicy
    {
        $policy = $this->getMockBuilder(EndpointPolicy::class)->onlyMethods(['isPublicAddress'])->getMock();
        $policy->expects(self::once())->method('isPublicAddress')->with('8.8.8.8')->willReturnCallback(
            static function (string $address): bool {
                usleep(20000);
                return (new EndpointPolicy())->isPublicAddress($address);
            }
        );
        return $policy;
    }
}
