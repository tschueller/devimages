<?php
/** Tests for the client address behind proxies ("protection.trusted_proxies"). */
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Config\ConfigValidator;
use Tschueller\DevImages\Controller\ClientIp;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The address the rate limit counts for: X-Forwarded-For must count only when a trusted proxy sent it. */
final class ClientIpTest extends TestCase
{
    /** @return array<string, array{0: string, 1: ?string, 2: list<string>, 3: string}> */
    public static function requests(): array
    {
        $proxy = '10.0.0.1';
        return [
            'no trusted proxy: the header is ignored' => ['203.0.113.7', '198.51.100.1', [], '203.0.113.7'],
            'unknown sender cannot choose its address' => ['203.0.113.7', '198.51.100.1', [$proxy], '203.0.113.7'],
            'trusted proxy names the client' => [$proxy, '198.51.100.1', [$proxy], '198.51.100.1'],
            'entries the client invented stay unused' => [$proxy, '192.0.2.99, 198.51.100.1', [$proxy], '198.51.100.1'],
            'chain of two trusted proxies' => [$proxy, '198.51.100.1, 10.0.0.2', [$proxy, '10.0.0.2'], '198.51.100.1'],
            'IPv6 proxy and client' => ['::1', '2001:db8::5', ['::1'], '2001:db8::5'],
            'trusted proxy without header' => [$proxy, null, [$proxy], $proxy],
            'header without an address' => [$proxy, 'unknown', [$proxy], $proxy],
            'header naming only proxies' => [$proxy, '10.0.0.2', [$proxy, '10.0.0.2'], $proxy],
            'no peer address at all' => ['', '198.51.100.1', [$proxy], '0.0.0.0'],
        ];
    }

    /** @param list<string> $trusted */
    #[DataProvider('requests')]
    public function testResolvesTheClientAddress(string $peer, ?string $forwardedFor, array $trusted, string $expected): void
    {
        $headers = $forwardedFor === null ? [] : ['x-forwarded-for' => $forwardedFor];
        $request = new Request('GET', '/', [], '/', $headers, $peer);
        $this->assertSame($expected, ClientIp::resolve($request, $trusted));
    }

    public function testProxyListAcceptsSingleAddressesOnly(): void
    {
        $defaults = require TestEnv::root() . '/config/config.defaults.php';
        [$values, $warnings] = ConfigValidator::merge($defaults, ['protection' => ['trusted_proxies' => ['10.0.0.0/8']]]);
        $this->assertSame([], $values['protection']['trusted_proxies'], 'ranges are not supported');
        $this->assertNotSame([], $warnings);
    }
}
