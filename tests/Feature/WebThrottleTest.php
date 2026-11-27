<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class WebThrottleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Re-declare the limiter at a size a test can actually reach. The production
     * ceiling is 300/min (AppServiceProvider); what matters here is the keying,
     * not the number.
     */
    private function limitTo(int $perMinute): void
    {
        RateLimiter::for('web', fn (Request $request) => Limit::perMinute($perMinute)
            ->by($request->user()?->id ?: $request->ip()));
    }

    public function test_web_routes_are_throttled(): void
    {
        $this->limitTo(3);
        $this->signIn();

        for ($i = 0; $i < 3; $i++) {
            $this->get('/dashboard')->assertOk();
        }

        $this->get('/dashboard')->assertStatus(429);
    }

    public function test_signed_in_users_do_not_share_a_bucket(): void
    {
        // The whole point of keying on user id: a household behind one NAT address
        // must not exhaust each other's allowance, and the autosaving money grids
        // fire one request per debounced cell.
        $this->limitTo(2);

        $first = $this->signIn();
        $this->get('/dashboard')->assertOk();
        $this->get('/dashboard')->assertOk();
        $this->get('/dashboard')->assertStatus(429);

        $second = $this->signIn();
        $this->assertNotSame($first->id, $second->id);
        $this->get('/dashboard')->assertOk();
    }

    public function test_the_health_endpoint_is_not_throttled(): void
    {
        // /up is polled by the nginx healthcheck and gated on by deploy.sh; a 429
        // there would read as an unhealthy stack and fail a deploy.
        $this->limitTo(1);

        for ($i = 0; $i < 5; $i++) {
            $this->get('/up')->assertOk();
        }
    }
}
