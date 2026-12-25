<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Http;

use KramKit\Webhooks\Model\Http\DnsResolver;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use KramKit\Webhooks\Model\Http\Sender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SenderTest extends TestCase
{
    public function testRejectsInvalidDestinationAndUnsafeHeaderValuesBeforeDns(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::never())->method('resolve');
        $sender = $this->getMockBuilder(Sender::class)
            ->setConstructorArgs([new EndpointPolicy(), $dns])->onlyMethods(['execute'])->getMock();
        $sender->expects(self::never())->method('execute');

        $result = $sender->send('http://notify.example.com', 'secret', '', 'id', 'event', '{}');
        self::assertSame('invalid_endpoint', $result['error']);
        foreach ([
            ['', '', 'id', 'event'],
            ['secret', "a\r\nb", 'id', 'event'],
            ['secret', str_repeat('a', 1025), 'id', 'event'],
            ['secret', '', "id\r\n", 'event'],
            ['secret', '', 'id', "event\n"]
        ] as [$secret, $bearer, $id, $topic]) {
            $result = $sender->send('https://notify.example.com/', $secret, $bearer, $id, $topic, '{}');
            self::assertSame('invalid_request', $result['error']);
        }
    }

    public function testAnUnusableOrMixedDnsAnswerPreventsTheConnection(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::exactly(3))->method('resolve')->with('notify.example.com')->willReturnOnConsecutiveCalls(
            [],
            ['8.8.8.8', '127.0.0.1'],
            ['2606:4700:4700::1111', 'fc00::1']
        );
        $sender = $this->getMockBuilder(Sender::class)
            ->setConstructorArgs([new EndpointPolicy(), $dns])->onlyMethods(['execute'])->getMock();
        $sender->expects(self::never())->method('execute');

        foreach (['dns_failure', 'blocked_address', 'blocked_address'] as $error) {
            self::assertSame(
                ['status' => 0, 'error' => $error, 'retry_after' => 0],
                $sender->send('https://notify.example.com/', 'secret', '', 'id', 'event', '{}')
            );
        }
    }

    public function testSignsExactPayloadAndConfiguresPinnedHttpsTransport(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::once())->method('resolve')->with('notify.example.com')
            ->willReturn(['2606:4700:4700::1111', '8.8.8.8', '8.8.8.8']);
        $sender = $this->getMockBuilder(Sender::class)
            ->setConstructorArgs([new EndpointPolicy(), $dns])->onlyMethods(['execute'])->getMock();

        $body = "{\n  \"city\": \"München\"\n}\n";
        $secret = 'test-signing-secret';
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options) use ($body, $secret): int {
                self::assertSame('https://notify.example.com/hooks?route=west', $url);
                $curlVersion = curl_version();
                $pin = $curlVersion['version_number'] >= 0x073b00 && ($curlVersion['features'] & CURL_VERSION_IPV6)
                    ? '8.8.8.8,[2606:4700:4700::1111]'
                    : '8.8.8.8';
                self::assertSame(['notify.example.com:443:' . $pin], $options[CURLOPT_RESOLVE]);
                self::assertSame('KramKit-Webhooks/2.0', $options[CURLOPT_USERAGENT]);
                self::assertSame('', $options[CURLOPT_PROXY]);
                self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
                self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
                self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
                self::assertSame(CURL_SSLVERSION_TLSv1_2, $options[CURLOPT_SSLVERSION]);
                self::assertSame(3000, $options[CURLOPT_CONNECTTIMEOUT_MS]);
                self::assertSame(10000, $options[CURLOPT_TIMEOUT_MS]);
                self::assertTrue($options[CURLOPT_POST]);
                self::assertSame($body, $options[CURLOPT_POSTFIELDS]);
                if (defined('CURLOPT_PROTOCOLS_STR')) {
                    self::assertSame('https', $options[constant('CURLOPT_PROTOCOLS_STR')]);
                } else {
                    self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
                }

                $headers = implode("\n", $options[CURLOPT_HTTPHEADER]);
                self::assertSame(1, preg_match('/^X-KramKit-Timestamp: ([0-9]+)$/m', $headers, $match));
                self::assertEqualsWithDelta(time(), (int)$match[1], 2);
                self::assertSame([
                    'Content-Type: application/json',
                    'Expect:',
                    'X-KramKit-Timestamp: ' . $match[1],
                    'X-KramKit-Signature: v1=' . hash_hmac('sha256', $match[1] . '.' . $body, $secret),
                    'X-KramKit-Delivery: sample-delivery',
                    'Idempotency-Key: sample-delivery',
                    'X-KramKit-Event: order.created',
                    'Authorization: Bearer test-token'
                ], $options[CURLOPT_HTTPHEADER]);

                $receive = $options[CURLOPT_HEADERFUNCTION];
                $statusLine = "HTTP/2 202\r\n";
                self::assertSame(strlen($statusLine), $receive(null, $statusLine));
                self::assertSame(0, $receive(null, "\r\n"));
                self::assertSame(0, $options[CURLOPT_WRITEFUNCTION](null, 'Ignored response body.'));
                return CURLE_WRITE_ERROR;
            }
        );

        $result = $sender->send(
            'HTTPS://Notify.Example.com:443/hooks?route=west',
            $secret,
            'test-token',
            'sample-delivery',
            'order.created',
            $body
        );
        self::assertSame(['status' => 202, 'error' => '', 'retry_after' => 0], $result);
    }

    #[DataProvider('responses')]
    public function testClassifiesFinalStatusAndRetryDelay(array $headers, array $expected): void
    {
        $this->assertResponse($headers, CURLE_WRITE_ERROR, $expected);
    }

    public static function responses(): iterable
    {
        yield 'redirect stays at original endpoint' => [
            ["HTTP/1.1 307 Temporary Redirect\r\n", "Location: https://other.example.com/\r\n", "\r\n"],
            ['status' => 307, 'error' => 'http_error', 'retry_after' => 0]
        ];
        yield 'retry seconds' => [
            ["HTTP/1.1 429 Too Many Requests\r\n", "retry-after: 95\r\n", "\r\n"],
            ['status' => 429, 'error' => 'http_error', 'retry_after' => 95]
        ];
        $future = gmdate('D, d M Y H:i:s \G\M\T', time() + 7200);
        yield 'retry time is capped' => [
            ["HTTP/1.1 503 Unavailable\r\n", 'Retry-After: ' . $future . "\r\n", "\r\n"],
            ['status' => 503, 'error' => 'http_error', 'retry_after' => 3600]
        ];
        yield 'past retry time' => [
            ["HTTP/1.1 503 Unavailable\r\n", "Retry-After: Sun, 06 Nov 1994 08:49:37 GMT\r\n", "\r\n"],
            ['status' => 503, 'error' => 'http_error', 'retry_after' => 0]
        ];
        yield 'invalid retry time' => [
            ["HTTP/1.1 503 Unavailable\r\n", "Retry-After: Sun, 06 Nov 2099 08:49:37 GM\0\r\n", "\r\n"],
            ['status' => 503, 'error' => 'http_error', 'retry_after' => 0]
        ];
        yield 'interim status and headers do not affect final output' => [
            ["HTTP/2 103\r\n", "Retry-After: 75\r\n", "\r\n", "HTTP/2 500\r\n", "\r\n"],
            ['status' => 500, 'error' => 'http_error', 'retry_after' => 0]
        ];
        yield 'response header bytes are bounded' => [
            ["HTTP/2 204\r\n", 'X-Large: ' . str_repeat('x', 32768) . "\r\n", "\r\n"],
            ['status' => 0, 'error' => 'response_too_large', 'retry_after' => 0]
        ];
    }

    public function testReturnsStableErrorCodesForTransportFailures(): void
    {
        foreach ([
            [null, 'transport_unavailable'], [CURLE_OPERATION_TIMEDOUT, 'timeout'], [CURLE_SSL_CACERT, 'tls_error'],
            [CURLE_COULDNT_CONNECT, 'network_error']
        ] as [$errno, $error]) {
            $this->assertResponse([], $errno, ['status' => 0, 'error' => $error, 'retry_after' => 0]);
        }
    }

    private function assertResponse(array $headers, ?int $errno, array $expected): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['8.8.8.8']);
        $sender = $this->getMockBuilder(Sender::class)
            ->setConstructorArgs([new EndpointPolicy(), $dns])->onlyMethods(['execute'])->getMock();
        $sender->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $url, array $options) use ($headers, $errno): ?int {
                self::assertStringNotContainsString('Authorization:', implode("\n", $options[CURLOPT_HTTPHEADER]));
                foreach ($headers as $line) {
                    if ($options[CURLOPT_HEADERFUNCTION](null, $line) === 0) {
                        break;
                    }
                }
                return $errno;
            }
        );
        self::assertSame($expected, $sender->send('https://notify.example.com/', 'secret', '', 'id', 'event', '{}'));
    }
}
