<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Http;

use InvalidArgumentException;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EndpointPolicyTest extends TestCase
{
    public function testAcceptsPublicDnsSyntaxAndPreservesEscapedResource(): void
    {
        $policy = new EndpointPolicy();
        $url = 'HTTPS://XN--BCHER-KVA.Example.COM:443/notify/%E8%8D%B7%E7%89%A9?route=europe%2Fwest&flag';
        $policy->validate($url);
        self::assertSame([
            'host' => 'xn--bcher-kva.example.com',
            'url' => 'https://xn--bcher-kva.example.com/notify/%E8%8D%B7%E7%89%A9?route=europe%2Fwest&flag'
        ], $policy->parse($url));
        self::assertSame('https://notify.example.com/', $policy->parse('https://notify.example.com')['url']);
    }

    #[DataProvider('invalidUrls')]
    public function testRejectsInvalidUrlWithSafeMessage(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Enter an HTTPS URL with a public DNS hostname on port 443.');
        (new EndpointPolicy())->validate($url);
    }

    public static function invalidUrls(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['//notify.example.com/'];
        yield 'http' => ['http://notify.example.com/'];
        yield 'alternate port' => ['https://notify.example.com:8443/'];
        yield 'ambiguous port' => ['https://notify.example.com:00443/'];
        yield 'empty port' => ['https://notify.example.com:/'];
        yield 'credential' => ['https://user:password@notify.example.com/'];
        yield 'fragment' => ['https://notify.example.com/hooks#orders'];
        yield 'backslash' => ['https://notify.example.com\\hooks'];
        yield 'encoded backslash' => ['https://notify.example.com/hooks%5Corders'];
        yield 'encoded newline' => ['https://notify.example.com/hooks?route=%0a'];
        yield 'unescaped space' => ['https://notify.example.com/hooks orders'];
        yield 'incomplete escape' => ['https://notify.example.com/hooks%'];
        yield 'encoded host separator' => ['https://notify%2Eexample.com/hooks'];
        yield 'trailing hostname dot' => ['https://notify.example.com./'];
        yield 'empty label' => ['https://notify..example.com/'];
        yield 'long label' => ['https://' . str_repeat('a', 64) . '.example.com/'];
        yield 'long url' => ['https://notify.example.com/' . str_repeat('a', 2048)];
        yield 'local DNS' => ['https://notify.internal/hooks'];
        yield 'localhost' => ['https://localhost/'];
        yield 'mDNS' => ['https://notify.local/'];
        yield 'IPv4 literal' => ['https://8.8.8.8/'];
        yield 'short IPv4' => ['https://127.1/'];
        yield 'hex IPv4 parts' => ['https://0x7f.0x00.0x00.0x01/'];
        yield 'IPv6 literal' => ['https://[2606:4700::1111]/'];
    }

    public function testAcceptsPublicUnicastAddressesAndRejectsSpecialUseSpace(): void
    {
        $policy = new EndpointPolicy();
        foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111', '2001:4860:4860::8888'] as $address) {
            self::assertTrue($policy->isPublicAddress($address), $address);
        }
        foreach ([
            'invalid', '0.1.2.3', '10.0.0.1', '100.64.0.1', '127.0.0.1', '168.63.129.16', '169.254.169.254',
            '172.16.0.1', '192.0.0.9', '192.0.2.1', '192.31.196.1', '192.52.193.1', '192.88.99.1', '192.168.0.1',
            '192.175.48.1', '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '240.0.0.1', '255.255.255.255',
            '::', '::1', '::ffff:8.8.8.8', '64:ff9b::a00:1', '100:0:0:1::1', '2001:1::1', '2001:db8::1',
            '2002:0808:0808::1', '2620:4f:8000::1', '3ffe::1', '3fff::1', '5f00::1', 'fc00::1', 'fe80::1%eth0',
            'fec0::1', 'ff02::1'
        ] as $address) {
            self::assertFalse($policy->isPublicAddress($address), $address);
        }
    }
}
