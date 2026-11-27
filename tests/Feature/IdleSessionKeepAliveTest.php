<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * SessionKeepAliveController — both halves of resources/js/idle-session.js's
 * "are you still there?" flow (the "Stay signed in" click and the T-0 confirm
 * if the warning was ignored) hit this same endpoint. Its whole job is to be
 * a real session write, so a signed-in caller's idle clock actually advances,
 * and to answer with the framework's ordinary 401 the moment auth is gone —
 * see bootstrap/app.php's shouldRenderJsonWhen, which already covers this
 * without any change there.
 */
class IdleSessionKeepAliveTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_gets_the_ordinary_401_json(): void
    {
        $this->postJson('/session/keep-alive')
            ->assertStatus(401);
    }

    public function test_a_signed_in_user_gets_a_successful_json_response(): void
    {
        $this->signIn();

        $this->postJson('/session/keep-alive')
            ->assertOk()
            ->assertJson([]);
    }

    public function test_it_is_reachable_regardless_of_a_remember_me_cookie(): void
    {
        // The server side of the remember-me exemption is entirely in the
        // config element (see IdleSessionConfigRenderTest) — the endpoint
        // itself does not gate on the cookie, since it is harmless for a
        // remember-me browser's JS to hit it too (it simply never arms).
        $user = $this->signIn();
        $recallerName = auth()->guard('web')->getRecallerName();

        $this->withUnencryptedCookie($recallerName, "{$user->id}|token|hash")
            ->postJson('/session/keep-alive')
            ->assertOk();
    }

    public function test_a_touch_actually_advances_the_stored_session(): void
    {
        // Feature tests otherwise run with SESSION_DRIVER=array
        // (phpunit.xml), which never persists a row for a real "did the
        // clock move" assertion — force the database driver for this one
        // test, the same driver dev and production actually run under.
        config(['session.driver' => 'database']);

        $this->signIn();
        $before = now()->subMinutes(5)->timestamp;
        DB::table('sessions')->update(['last_activity' => $before]);

        $this->postJson('/session/keep-alive')->assertOk();

        $this->assertTrue(
            DB::table('sessions')->value('last_activity') > $before,
            'expected the touch to advance last_activity',
        );
    }
}
