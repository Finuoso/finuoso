<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_baseline_security_headers_are_present(): void
    {
        $this->signIn();

        $this->get('/dashboard')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_the_opt_out_headers_are_present(): void
    {
        // Three headers that each say "this app does not do that". They cost
        // nothing and are only worth writing down because their absence is what a
        // future injected script or a stray file in public/ would rely on.
        $this->signIn();

        $response = $this->get('/dashboard')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');

        $permissions = $response->headers->get('Permissions-Policy');

        foreach (['camera=()', 'microphone=()', 'geolocation=()', 'payment=()'] as $directive) {
            $this->assertStringContainsString($directive, $permissions);
        }
    }

    public function test_hsts_is_only_sent_over_https(): void
    {
        $this->signIn();

        $this->get('http://localhost/dashboard')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/dashboard')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
