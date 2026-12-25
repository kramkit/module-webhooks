<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Http;

use Egulias\EmailValidator\Validation\DNSGetRecordWrapper;
use Egulias\EmailValidator\Validation\DNSRecords;
use KramKit\Webhooks\Model\Http\DnsResolver;
use PHPUnit\Framework\TestCase;

class DnsResolverTest extends TestCase
{
    public function testReturnsEveryAddressForPolicyValidationAndIgnoresAliases(): void
    {
        $lookup = $this->createMock(DNSGetRecordWrapper::class);
        $lookup->expects(self::once())->method('getRecords')
            ->with('notify.example.org.', DNS_A | DNS_AAAA)
            ->willReturn(new DNSRecords([
                ['type' => 'CNAME', 'target' => 'alias.example.org'],
                ['type' => 'A', 'ip' => '8.8.8.8'],
                ['type' => 'AAAA', 'ipv6' => '::1'],
            ]));
        self::assertSame(['8.8.8.8', '::1'], (new DnsResolver($lookup))->resolve('notify.example.org'));
    }

    public function testLookupFailureDiscardsPartialAnswers(): void
    {
        $lookup = $this->createStub(DNSGetRecordWrapper::class);
        $lookup->method('getRecords')->willReturn(new DNSRecords([['type' => 'A', 'ip' => '8.8.8.8']], true));
        self::assertSame([], (new DnsResolver($lookup))->resolve('notify.example.org'));
    }
}
