<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * `/oauth/token` under the `oauth-token` limiter rather than Passport's bare
 * `throttle` (AppServiceProvider says why, and docs/api-rules.md's per-token
 * limiter rule). One address carries many callers — a hosted assistant's
 * shared egress, a carrier's CGNAT — so it must not refuse them all for one
 * caller's loop.
 *
 * Every request here is refused by Passport as an unknown client: a limiter
 * counts the hit before the route answers, so what the route then says is
 * beside the point, and only 429 means the limiter spoke.
 */
class OAuthTokenLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'finuoso.api.token_requests_per_minute' => 3,
            'finuoso.api.token_requests_per_ip_per_minute' => 100,
        ]);
    }

    private function exchange(mixed $clientId, string $ip = '160.79.104.10'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/oauth/token', [
                'grant_type' => 'refresh_token',
                'client_id' => $clientId,
                'refresh_token' => 'not-a-real-token',
            ]);
    }

    public function test_the_route_carries_the_named_limiter_and_nothing_else(): void
    {
        // If a Passport upgrade renames the route, the swap finds nothing and
        // the route keeps the bare 60-a-minute-per-address limit: this fails.
        $this->assertSame(['throttle:oauth-token'], Route::getRoutes()->getByName('passport.token')->middleware());
    }

    public function test_one_address_serving_many_clients_is_not_refused(): void
    {
        // Seventy connections behind one vendor address, each refreshing once:
        // past the sixty a minute Passport's bare throttle allowed an address,
        // under the backstop.
        foreach (range(1, 70) as $n) {
            $this->assertNotSame(429, $this->exchange("client-{$n}")->getStatusCode(), "client {$n} was refused");
        }
    }

    public function test_one_client_hammering_is_refused_and_its_neighbours_are_not(): void
    {
        foreach (range(1, 3) as $n) {
            $this->assertNotSame(429, $this->exchange('runaway')->getStatusCode());
        }

        $this->exchange('runaway')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertNotSame(429, $this->exchange('neighbour')->getStatusCode());
    }

    public function test_the_same_client_at_another_address_has_its_own_allowance(): void
    {
        // The phone app is one client for every phone, so a phone looping
        // behind one carrier address must not refuse phones elsewhere.
        foreach (range(1, 4) as $n) {
            $this->exchange('phone-app', '203.0.113.5');
        }

        $this->exchange('phone-app', '203.0.113.5')->assertStatus(429);
        $this->assertNotSame(429, $this->exchange('phone-app', '198.51.100.7')->getStatusCode());
    }

    public function test_a_flood_varying_its_client_id_meets_the_address_backstop(): void
    {
        config(['finuoso.api.token_requests_per_ip_per_minute' => 30]);

        foreach (range(1, 30) as $n) {
            $this->assertNotSame(429, $this->exchange("forged-{$n}")->getStatusCode());
        }

        $this->exchange('forged-31')->assertStatus(429);
        $this->assertNotSame(429, $this->exchange('forged-32', '198.51.100.7')->getStatusCode());
    }

    public function test_a_client_id_that_is_not_a_string_is_limited_not_a_server_error(): void
    {
        $this->assertLessThan(500, $this->exchange(['an', 'array'])->getStatusCode());
    }
}
