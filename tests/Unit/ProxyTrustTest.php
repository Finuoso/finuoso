<?php

namespace Tests\Unit;

use App\Support\ProxyTrust;
use App\Support\ThrottleKey;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * TRUSTED_PROXIES=* means this stack's own nginx decided the client address, so
 * a forwarded address is never believed on top of it — the hole that let a
 * client reaching HTTP_PORT directly name a fresh address per request.
 */
class ProxyTrustTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], 0);
        TrustProxies::flushState();
        parent::tearDown();
    }

    /** A request as the app sees it after TrustProxies, configured exactly as bootstrap/app.php does. */
    private function through(string $proxies, string $remote, array $headers): Request
    {
        $server = ['REMOTE_ADDR' => $remote];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create('http://finuoso.test/login', 'POST', [], [], [], $server);

        TrustProxies::at(ProxyTrust::at($proxies));
        TrustProxies::withHeaders(ProxyTrust::headers($proxies));

        return (new TrustProxies)->handle($request, fn (Request $r) => $r);
    }

    public function test_the_wildcard_ignores_a_forwarded_address_but_keeps_the_scheme(): void
    {
        $request = $this->through('*', '172.18.0.5', ['X-Forwarded-For' => '6.6.6.6', 'X-Forwarded-Proto' => 'https']);

        $this->assertSame('172.18.0.5', $request->ip(), 'nginx set REMOTE_ADDR; nobody else names it');
        $this->assertTrue($request->secure());
    }

    public function test_a_listed_proxy_is_believed_about_the_client(): void
    {
        $from = $this->through('203.0.113.10, 203.0.113.11', '203.0.113.10', ['X-Forwarded-For' => '198.51.100.7', 'X-Forwarded-Proto' => 'https']);

        $this->assertSame('198.51.100.7', $from->ip());
        $this->assertTrue($from->secure());

        $other = $this->through('203.0.113.10, 203.0.113.11', '198.51.100.99', ['X-Forwarded-For' => '6.6.6.6']);
        $this->assertSame('198.51.100.99', $other->ip(), 'an unlisted peer is not a proxy');
    }

    public function test_ipv6_is_keyed_by_its_64(): void
    {
        $this->assertSame('2001:db8:1:2::/64', ThrottleKey::forAddress('2001:db8:1:2:abcd:ef01:2345:6789'));
        $this->assertSame('2001:db8:1:2::/64', ThrottleKey::forAddress('2001:db8:1:2::1'));
        $this->assertSame('203.0.113.4', ThrottleKey::forAddress('203.0.113.4'));
        $this->assertSame('203.0.113.4', ThrottleKey::forAddress('::ffff:203.0.113.4'), 'a mapped IPv4 client is its IPv4 address');
        $this->assertSame('', ThrottleKey::forAddress(''));
    }
}
