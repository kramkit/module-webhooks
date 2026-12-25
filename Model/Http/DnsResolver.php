<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Http;

use Egulias\EmailValidator\Validation\DNSGetRecordWrapper;

class DnsResolver
{
    /**
     * Use a DNS lookup that distinguishes a resolver failure from an empty answer.
     *
     * @param DNSGetRecordWrapper $lookup
     */
    public function __construct(private readonly DNSGetRecordWrapper $lookup)
    {
    }

    /**
     * Collect IPv4 and IPv6 records from a single absolute hostname lookup.
     *
     * @param string $host
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        if (!function_exists('dns_get_record')) {
            return [];
        }

        // The final dot makes the lookup absolute on systems with a DNS search list.
        $response = $this->lookup->getRecords($host . '.', DNS_A | DNS_AAAA);
        if ($response->withError()) {
            return [];
        }

        $addresses = [];
        foreach ($response->getRecords() as $record) {
            if ($record['type'] === 'A') {
                $addresses[] = $record['ip'];
            } elseif ($record['type'] === 'AAAA') {
                $addresses[] = $record['ipv6'];
            }
        }
        return $addresses;
    }
}
