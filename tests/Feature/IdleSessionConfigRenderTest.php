<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The other half of resources/js/idle-session.js's contract:
 * resources/views/components/idle-session-config.blade.php, rendered by every
 * authenticated page. Pins the two things the JS module reads off it, the
 * same way PageExpiredTest pins the login page's <x-session-expiry-warning>.
 */
class IdleSessionConfigRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_ordinary_signed_in_page_carries_the_armed_config(): void
    {
        $this->signIn();

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('id="idleSessionConfig"', false)
            ->assertSee('data-lifetime-minutes="120"', false)
            ->assertSee('data-armed="1"', false);
    }

    public function test_a_remember_me_browser_is_suppressed(): void
    {
        // Presence alone is what matters — see the component's own comment
        // on why Auth::viaRemember() is the wrong check here (it only
        // reflects the current request's own auth resolution, not whether
        // this browser is carrying an unused remember cookie).
        $user = $this->signIn();
        $recallerName = auth()->guard('web')->getRecallerName();

        $this->withUnencryptedCookie($recallerName, "{$user->id}|token|hash")
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('data-armed="0"', false);
    }
}
