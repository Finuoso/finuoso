<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The client API's gate as an install that never turned it on sees it.
 *
 * Its own file because /oauth is decided once, at boot (AppServiceProvider::
 * register() says why it cannot be a middleware), so the application has to be
 * rebuilt with the variable off — and the static that decision lands in has to
 * be put back afterwards, or every later test runs without Passport's routes.
 */
class ApiGateTest extends TestCase
{
    private function setGate(string $value): void
    {
        putenv("FINUOSO_API_ENABLED={$value}");
        $_ENV['FINUOSO_API_ENABLED'] = $_SERVER['FINUOSO_API_ENABLED'] = $value;
    }

    public function test_with_the_gate_off_oauth_is_never_registered_and_needs_no_keys(): void
    {
        $this->setGate('false');

        try {
            $this->refreshApplication();
            // No signing key at all, as on a fresh self-hosted install.
            config(['passport.private_key' => null, 'passport.public_key' => null]);

            $this->assertFalse(Route::has('passport.token'));
            $this->assertFalse(Route::has('passport.authorizations.authorize'));
            $this->postJson('/oauth/token', ['grant_type' => 'authorization_code'])->assertNotFound();
            $this->getJson('/api/v1/me')->assertNotFound();
        } finally {
            $this->setGate('true');
            Passport::$registersRoutes = true;
        }
    }
}
