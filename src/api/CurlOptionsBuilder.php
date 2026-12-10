<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\api;

use actra\yuf\core\RequestMethodEnum;
use CurlHandle;

/**
 * Translates a request into cURL options. The security settings are set here and nowhere else: only http and https
 * (also for redirects, which are never followed), the certificate and the host name of the server are verified, TLS
 * 1.2 or newer, the transfer has timeouts and a size limit. A pinned request connects only to its addresses.
 *
 * @internal
 */
final class CurlOptionsBuilder
{
    private const string ALLOWED_PROTOCOLS = 'http,https';

    /**
     * @return array<int, bool|int|string|list<string>|callable(CurlHandle, string): int|callable(CurlHandle, string, string, int, int): int>
     */
    public static function build(AbstractCurlRequest $request, CurlResponseCollector $collector): array
    {
        $options = [
            CURLOPT_URL => $request->getUrl(),
            CURLOPT_PROTOCOLS_STR => CurlOptionsBuilder::ALLOWED_PROTOCOLS,
            CURLOPT_REDIR_PROTOCOLS_STR => CurlOptionsBuilder::ALLOWED_PROTOCOLS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_CONNECTTIMEOUT => $request->getConnectTimeoutInSeconds(),
            CURLOPT_TIMEOUT => $request->getRequestTimeoutInSeconds(),
            CURLOPT_MAXFILESIZE => $request->getMaxResponseSizeInBytes(),
            CURLOPT_HEADERFUNCTION => static fn(CurlHandle $handle, string $line): int => $collector->appendHeaderLine(
                line: $line,
            ),
            CURLOPT_WRITEFUNCTION => static fn(CurlHandle $handle, string $chunk): int => $collector->appendBody(
                chunk: $chunk,
            ),
            CURLOPT_HTTPHEADER => CurlOptionsBuilder::buildHeaderLines(request: $request),
        ];
        foreach (CurlOptionsBuilder::buildMethodOptions(method: $request->getMethod()) as $option => $value) {
            $options[$option] = $value;
        }
        $body = $request->getBody();
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        foreach (CurlOptionsBuilder::buildPinOptions(request: $request) as $option => $value) {
            $options[$option] = $value;
        }
        $authentication = $request->getAuthentication();
        if ($authentication?->method === CurlAuthenticationMethodEnum::BASIC) {
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD] = $authentication->getSecret();
        }
        if ($authentication?->method === CurlAuthenticationMethodEnum::BEARER) {
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BEARER;
            $options[CURLOPT_XOAUTH2_BEARER] = $authentication->getSecret();
        }

        return $options;
    }

    /**
     * The pinned addresses replace the name resolution for the host and port of the URL (never with the "+" prefix:
     * the pin must win over a cached entry). No connection is reused or kept, no DNS entry is cached. Before the
     * request is sent, the address cURL connected to is checked (`CURLOPT_PREREQFUNCTION`): another one (cURL read the
     * host differently and resolved it, or a proxy of the environment) aborts the transfer.
     *
     * @return array<int, bool|int|string|list<string>|callable(CurlHandle, string, string, int, int): int>
     */
    private static function buildPinOptions(AbstractCurlRequest $request): array
    {
        $addresses = $request->getPinnedIpAddresses();
        if ($addresses === []) {
            return [];
        }
        $options = [
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_DNS_CACHE_TIMEOUT => 0,
            // No proxy from the environment (`https_proxy`): it would connect instead of the pinned addresses
            CURLOPT_PROXY => '',
            CURLOPT_PREREQFUNCTION => static fn(
                CurlHandle $handle,
                string $connectedIpAddress,
                string $localIpAddress,
                int $connectedPort,
                int $localPort,
            ): int => CurlOptionsBuilder::isPinnedAddress(address: $connectedIpAddress, pinnedAddresses: $addresses)
                ? CURL_PREREQFUNC_OK
                : CURL_PREREQFUNC_ABORT,
        ];
        $targetUrl = $request->getTargetUrl();
        // A URL with an IP address is not resolved: the pin is that address (see pinToIpAddresses())
        if ($targetUrl->getIpAddress() === null) {
            $options[CURLOPT_RESOLVE] = [
                $targetUrl->host . ':' . $targetUrl->port . ':' . implode(
                    separator: ',',
                    array: array_map(
                        callback: static fn(string $address): string => str_contains(haystack: $address, needle: ':')
                            ? '[' . $address . ']'
                            : $address,
                        array: $addresses,
                    ),
                ),
            ];
        }

        return $options;
    }

    /**
     * Whether the address is one of the pinned ones, compared in binary form (`2001:DB8::1` is `2001:db8::1`).
     *
     * @param list<string> $pinnedAddresses
     */
    public static function isPinnedAddress(string $address, array $pinnedAddresses): bool
    {
        $binaryAddress = inet_pton(ip: trim(string: $address, characters: '[]'));
        if ($binaryAddress === false) {
            return false;
        }
        foreach ($pinnedAddresses as $pinnedAddress) {
            if (inet_pton(ip: $pinnedAddress) === $binaryAddress) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, bool|string>
     */
    private static function buildMethodOptions(RequestMethodEnum $method): array
    {
        return match ($method) {
            RequestMethodEnum::GET => [CURLOPT_HTTPGET => true],
            RequestMethodEnum::POST => [CURLOPT_POST => true],
            RequestMethodEnum::HEAD => [CURLOPT_NOBODY => true],
            RequestMethodEnum::PUT,
            RequestMethodEnum::PATCH,
            RequestMethodEnum::DELETE,
            RequestMethodEnum::OPTIONS => [CURLOPT_CUSTOMREQUEST => $method->value],
        };
    }

    /**
     * @return list<string>
     */
    private static function buildHeaderLines(AbstractCurlRequest $request): array
    {
        $lines = [];
        foreach ($request->getHttpHeaders() as $header) {
            $lines[] = $header->toLine();
        }

        return $lines;
    }
}
