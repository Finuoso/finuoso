<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The rate limits guarding the unauthenticated surface. WebThrottleTest covers the
 * 300/min global backstop; these are the endpoints worth attacking specifically,
 * and every case here answered 200 forever before this suite existed.
 */
class AuthThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A failed login fires App\Listeners\AlertOnAuthAnomaly. It is not what is
        // under test here, and it must not turn these into mail assertions.
        Mail::fake();
    }

    public function test_password_spray_across_many_accounts_is_throttled_by_address(): void
    {
        // The attack the per-email limiter cannot see: one password, many accounts.
        // Every attempt lands in a different bucket there, so before the per-IP
        // limit was added this ran until the 300/min global caught it.
        for ($i = 0; $i < 20; $i++) {
            $this->post('/login', [
                'email' => "victim{$i}@example.test",
                'password' => 'the-one-password',
            ])->assertStatus(302);
        }

        $this->post('/login', [
            'email' => 'victim-final@example.test',
            'password' => 'the-one-password',
        ])->assertStatus(429);
    }

    public function test_repeated_attempts_on_one_account_still_trip_the_per_email_limit(): void
    {
        // The pre-existing limit, kept: adding the second one must not have widened
        // the first. Five is well inside the 20/min address budget, so this can only
        // be the email+IP key doing the work.
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => 'victim@example.test',
                'password' => "guess-{$i}",
            ])->assertStatus(302);
        }

        $this->post('/login', [
            'email' => 'victim@example.test',
            'password' => 'guess-final',
        ])->assertStatus(429);
    }

    public function test_a_real_sign_in_still_works(): void
    {
        // The limits are worthless if they are tight enough to catch a person.
        $user = User::factory()->create(['password' => Hash::make('correct-horse')]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'correct-horse',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        // Unthrottled before this change — its only middleware was `guest`. Each
        // request queues an email to whatever address it names, so the loose limit
        // was a mail relay aimed at strangers.
        Notification::fake();

        User::factory()->create(['email' => 'real@example.test']);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/forgot-password', ['email' => "probe{$i}@example.test"])
                ->assertStatus(302);
        }

        $this->post('/forgot-password', ['email' => 'probe-final@example.test'])
            ->assertStatus(429);
    }

    public function test_reset_password_shares_the_forgot_password_budget(): void
    {
        // Both resolve to the same `pw:<ip>` key on purpose: they are two halves of
        // one flow, and an attacker who has exhausted one should not simply move to
        // the other.
        Notification::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/forgot-password', ['email' => "probe{$i}@example.test"])
                ->assertStatus(302);
        }

        $this->post('/reset-password', [
            'token' => 'whatever',
            'email' => 'probe@example.test',
            'password' => 'new-password-here',
            'password_confirmation' => 'new-password-here',
        ])->assertStatus(429);
    }

    public function test_the_social_callback_is_throttled(): void
    {
        // Unauthenticated, takes attacker-supplied state, and reaches out to Google
        // on each hit.
        for ($i = 0; $i < 10; $i++) {
            $this->get('/auth/google/callback');
        }

        $this->get('/auth/google/callback')->assertStatus(429);
    }
}
