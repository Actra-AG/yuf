<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\api;

use actra\yuf\api\PublicHostResolver;
use actra\yuf\api\PublicIpAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicIpAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addressProvider(): iterable
    {
        yield 'public IPv4' => ['93.184.215.14', true];
        yield 'public IPv6' => ['2a00:1450:4001:80b::200e', true];
        yield 'loopback' => ['127.0.0.1', false];
        yield 'private 10/8' => ['10.1.2.3', false];
        yield 'private 172.16/12' => ['172.31.255.1', false];
        yield 'private 192.168/16' => ['192.168.0.10', false];
        yield 'link-local, cloud metadata' => ['169.254.169.254', false];
        yield 'carrier-grade NAT' => ['100.64.0.1', false];
        yield 'this network' => ['0.0.0.0', false];
        yield 'benchmark' => ['198.18.0.1', false];
        yield 'documentation' => ['203.0.113.5', false];
        yield 'multicast' => ['224.0.0.1', false];
        yield 'broadcast' => ['255.255.255.255', false];
        yield 'IPv6 loopback' => ['::1', false];
        yield 'IPv6 unspecified' => ['::', false];
        yield 'IPv6 unique local' => ['fd00::1', false];
        yield 'IPv6 link-local' => ['fe80::1', false];
        yield 'IPv6 multicast' => ['ff02::1', false];
        yield 'IPv6 documentation' => ['2001:db8::1', false];
        yield 'IPv4-mapped loopback' => ['::ffff:127.0.0.1', false];
        yield 'IPv4-mapped public' => ['::ffff:93.184.215.14', true];
        yield 'NAT64 of a private address' => ['64:ff9b::a00:1', false];
        yield '6to4 of a private address' => ['2002:c0a8:1::1', false];
        yield 'no address' => ['localhost', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('addressProvider')]
    public function testIsPublic(string $address, bool $expected): void
    {
        $this->assertSame($expected, PublicIpAddress::isPublic(ipAddress: $address));
    }

    public function testResolverTakesAnIpAddressAsItIs(): void
    {
        $resolver = new PublicHostResolver();

        $this->assertSame(['93.184.215.14'], $resolver->resolve(host: '93.184.215.14'));
        $this->assertSame(['2a00:1450:4001:80b::200e'], $resolver->resolve(host: '[2a00:1450:4001:80b::200e]'));
        $this->assertSame([], $resolver->resolve(host: '[::1]'));
        $this->assertSame([], $resolver->resolve(host: '10.0.0.1'));
    }

    public function testUnknownHostHasNoAddress(): void
    {
        $this->assertSame([], new PublicHostResolver()->resolve(host: 'unknown.invalid'));
    }
}
