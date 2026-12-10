<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\api;

/**
 * Whether a request to an IP address can only reach the public internet (SSRF check of URLs of users): private,
 * loopback, link-local, shared (carrier-grade NAT), documentation, benchmark, multicast and reserved ranges are not
 * public, and neither are IPv6 addresses that embed such an IPv4 address (IPv4-mapped, NAT64, 6to4).
 */
final class PublicIpAddress
{
    /** Network and prefix length of the ranges that the `filter_var()` flags do not cover in every PHP version */
    private const array BLOCKED_RANGES = [
        ['0.0.0.0', 8],
        ['100.64.0.0', 10],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
        ['::', 128],
        ['::1', 128],
        ['100::', 64],
        ['2001:db8::', 32],
        ['fc00::', 7],
        ['fe80::', 10],
        ['fec0::', 10],
        ['ff00::', 8],
    ];

    /** IPv6 prefixes whose last 32 bits are an IPv4 address (IPv4-mapped, NAT64) */
    private const array EMBEDDING_PREFIXES = [['::ffff:0:0', 96], ['64:ff9b::', 96], ['64:ff9b:1::', 48]];

    public static function isPublic(string $ipAddress): bool
    {
        $packed = filter_var(value: $ipAddress, filter: FILTER_VALIDATE_IP) === false
            ? false
            : inet_pton(ip: $ipAddress);
        if ($packed === false) {
            return false;
        }
        if (strlen(string: $packed) === 16) {
            $embedded = PublicIpAddress::findEmbeddedIpv4(packed: $packed);
            if ($embedded !== null) {
                return PublicIpAddress::isPublic(ipAddress: $embedded);
            }
        }
        if (
            filter_var(
                value: $ipAddress,
                filter: FILTER_VALIDATE_IP,
                options: FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) === false
        ) {
            return false;
        }
        foreach (PublicIpAddress::BLOCKED_RANGES as [$network, $prefixLength]) {
            if (PublicIpAddress::isInRange(packed: $packed, network: $network, prefixLength: $prefixLength)) {
                return false;
            }
        }

        return true;
    }

    private static function findEmbeddedIpv4(string $packed): ?string
    {
        foreach (PublicIpAddress::EMBEDDING_PREFIXES as [$network, $prefixLength]) {
            if (PublicIpAddress::isInRange(packed: $packed, network: $network, prefixLength: $prefixLength)) {
                return (string) inet_ntop(ip: substr(string: $packed, offset: 12, length: 4));
            }
        }
        // 6to4: bits 16 to 48
        if (PublicIpAddress::isInRange(packed: $packed, network: '2002::', prefixLength: 16)) {
            return (string) inet_ntop(ip: substr(string: $packed, offset: 2, length: 4));
        }

        return null;
    }

    private static function isInRange(string $packed, string $network, int $prefixLength): bool
    {
        $packedNetwork = (string) inet_pton(ip: $network);
        if (strlen(string: $packedNetwork) !== strlen(string: $packed)) {
            return false;
        }
        $fullBytes = intdiv(num1: $prefixLength, num2: 8);
        if (substr(string: $packed, offset: 0, length: $fullBytes) !== substr(string: $packedNetwork, offset: 0, length: $fullBytes)) {
            return false;
        }
        $remainingBits = $prefixLength % 8;
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord(character: $packed[$fullBytes]) & $mask) === (ord(character: $packedNetwork[$fullBytes]) & $mask);
    }
}
