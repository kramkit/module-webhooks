<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Http;

use InvalidArgumentException;
use SensitiveParameter;

class EndpointPolicy
{
    private const MAX_URL_BYTES = 2048;
    private const INVALID_URL_MESSAGE = 'Enter an HTTPS URL with a public DNS hostname on port 443.';
    private const NON_PUBLIC_SUFFIXES = [
        'alt', 'arpa', 'corp', 'example', 'home', 'internal', 'invalid', 'lan', 'local', 'localdomain', 'localhost',
        'onion', 'test'
    ];

    /**
     * Reject destinations that cannot be used for a secure delivery.
     *
     * @param string $url
     * @return void
     */
    public function validate(#[SensitiveParameter] string $url): void
    {
        $this->parse($url);
    }

    /**
     * Validate an HTTPS destination and separate its canonical host from the full request URL.
     *
     * @param string $url
     * @return array{host: string, url: string}
     */
    public function parse(#[SensitiveParameter] string $url): array
    {
        $pattern = '~\Ahttps://([a-z0-9.-]+)(?::443)?([/?](?:[a-z0-9._!$&\'()*+,;=:@/?\x7e-]|%[a-f0-9]{2})*)?\z~i';
        if (strlen($url) > self::MAX_URL_BYTES || !preg_match($pattern, $url, $parts)) {
            throw new InvalidArgumentException(self::INVALID_URL_MESSAGE);
        }

        $host = strtolower($parts[1]);
        $resource = $parts[2] ?? '/';
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (strlen($host) > 253
            || !preg_match('/\A(?:' . $label . '\.)+([a-z](?:[a-z0-9-]{0,61}[a-z0-9])?)\z/', $host, $labels)
            || in_array($labels[1], self::NON_PUBLIC_SUFFIXES, true)
            || preg_match('/%(?:[01][a-f0-9]|5c|7f)/i', $resource)
        ) {
            throw new InvalidArgumentException(self::INVALID_URL_MESSAGE);
        }

        return ['host' => $host, 'url' => 'https://' . $host . $resource];
    }

    /**
     * Allow global unicast addresses and exclude special-purpose ranges.
     *
     * @param string $address
     * @return bool
     */
    public function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($address);
        if ($packed === false) {
            return false;
        }

        // Exclude multicast and special-purpose services even when their addresses are globally reachable.
        if (strlen($packed) === 4) {
            $subnet = substr($address, 0, (int)strrpos($address, '.'));
            return ord($packed[0]) < 224
                && !in_array($subnet, ['192.0.0', '192.31.196', '192.52.193', '192.88.99', '192.175.48'], true)
                && $address !== '168.63.129.16';
        }

        // Read the first three IPv6 groups in network byte order.
        $first = (ord($packed[0]) << 8) | ord($packed[1]);
        $second = (ord($packed[2]) << 8) | ord($packed[3]);
        $third = (ord($packed[4]) << 8) | ord($packed[5]);
        return ($first & 0xe000) === 0x2000
            && !($first === 0x2001 && ($second < 0x0200 || $second === 0x0db8))
            && !in_array($first, [0x2002, 0x3ffe], true)
            && !($first === 0x3fff && $second < 0x1000)
            && !($first === 0x2620 && $second === 0x004f && $third === 0x8000);
    }
}
