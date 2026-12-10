<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\api;

/**
 * Resolves the host of a URL of a user once (A and AAAA) for `AbstractCurlRequest::pinToIpAddresses()`: all addresses
 * if every one is public (`PublicIpAddress::isPublic()`), none if one is not (a DNS name that answers an internal
 * address next to a public one is refused) or the host cannot be resolved.
 */
final readonly class PublicHostResolver
{
    /**
     * @param string $host A host name or an IP address (IPv6 with or without brackets)
     *
     * @return list<string> Empty: do not send the request
     */
    public function resolve(string $host): array
    {
        $host = trim(string: $host, characters: '[]');
        if (filter_var(value: $host, filter: FILTER_VALIDATE_IP) !== false) {
            return PublicIpAddress::isPublic(ipAddress: $host) ? [$host] : [];
        }
        // An unknown host is an answer, not a warning; a trailing dot keeps the resolver from appending a search domain
        set_error_handler(callback: static fn(): bool => true);
        try {
            $records = dns_get_record(hostname: rtrim(string: $host, characters: '.') . '.', type: DNS_A | DNS_AAAA);
        } finally {
            restore_error_handler();
        }
        if ($records === false) {
            return [];
        }
        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (!is_string(value: $address)) {
                continue;
            }
            if (!PublicIpAddress::isPublic(ipAddress: $address)) {
                return [];
            }
            $addresses[] = $address;
        }

        return array_values(array: array_unique(array: $addresses));
    }
}
