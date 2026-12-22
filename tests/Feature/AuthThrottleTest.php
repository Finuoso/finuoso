<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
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

    public function test_one_account_guessed_from_many_addresses_is_throttled_per_account(): void
    {
        // The attack both per-address limits are blind to: every attempt from a
        // fresh address, all of them on one account.
        config()->set('finuoso.limits.login_per_account_per_hour', 30);

        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($i + 1)])
                ->post('/login', ['email' => 'Victim@example.test', 'password' => "guess-{$i}"])
                ->assertStatus(302);
        }

        // Case-folded like the other keys, so a capital letter is no fresh bucket.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/login', ['email' => 'victim@example.test', 'password' => 'guess-final'])
            ->assertStatus(429);

        // Another account from the same address is untouched.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/login', ['email' => 'someone-else@example.test', 'password' => 'x'])
            ->assertStatus(302);
    }

    public function test_rotating_addresses_inside_one_ipv6_64_is_one_address(): void
    {
        // One subscriber may use any address in its /64, so the per-address
        // limit counts the block: the 21st attempt is refused however the
        // low 64 bits move.
        for ($i = 0; $i < 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => sprintf('2001:db8:1:2::%x', $i + 1)])
                ->post('/login', ['email' => "victim{$i}@example.test", 'password' => 'p'])
                ->assertStatus(302);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:ffff:ffff:ffff:ffff'])
            ->post('/login', ['email' => 'victim-final@example.test', 'password' => 'p'])
            ->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])
            ->post('/login', ['email' => 'victim-final@example.test', 'password' => 'p'])
            ->assertStatus(302);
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

    public function test_a_sign_in_ignores_the_case_of_the_address(): void
    {
        $user = User::factory()->create(['email' => 'person@example.test', 'password' => Hash::make('correct-horse')]);

        $this->post('/login', ['email' => 'Person@Example.test', 'password' => 'correct-horse'])->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_an_address_only_the_database_reads_as_the_same_never_signs_in(): void
    {
        // MySQL's collation ignores a zero-width space and folds an accent, so
        // each of these finds the account while the limiter counts it as a
        // fresh address: unlimited guesses at one password. SQLite compares
        // bytes and never finds it, so the MySQL leg is what gives this teeth.
        User::factory()->create(['email' => 'person@example.test', 'password' => Hash::make('correct-horse')]);

        foreach (["per\u{200B}son@example.test", "pers\u{00F6}n@example.test"] as $variant) {
            $this->post('/login', ['email' => $variant, 'password' => 'correct-horse'])
                ->assertSessionHasErrors('email');

            $this->assertGuest();
        }
    }

    public function test_every_failed_sign_in_costs_exactly_one_hash(): void
    {
        // Hashing is nearly all of a sign-in's time, so an address that skipped
        // it answered sooner, and said that no password account is behind it.
        User::factory()->create(['email' => 'person@example.test', 'password' => Hash::make('correct-horse')]);
        User::factory()->create(['email' => 'google-only@example.test'])->forceFill(['password' => null])->save();

        $hashes = 0;
        $mock = Hash::partialMock();
        $mock->shouldReceive('check')->andReturnUsing(function () use (&$hashes): bool {
            $hashes++;

            return false;
        });
        $mock->shouldReceive('make')->andReturnUsing(function () use (&$hashes): string {
            $hashes++;

            return 'unused';
        });

        foreach (['person@example.test', 'google-only@example.test', 'nobody@example.test'] as $email) {
            $hashes = 0;
            $this->post('/login', ['email' => $email, 'password' => 'a-wrong-guess'])->assertSessionHasErrors('email');

            $this->assertSame(1, $hashes, $email);
        }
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

    public function test_forgot_password_answers_the_same_for_an_unknown_address(): void
    {
        // It used to say "We can't find a user with that email address", which
        // told anyone with a list which addresses have an account here.
        Notification::fake();
        $user = User::factory()->create(['email' => 'real@example.test']);

        $known = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'real@example.test']);
        $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@example.test']);
        // A second ask for the real one meets the broker's own throttle, which
        // only an existing address can trip.
        $again = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'real@example.test']);

        foreach ([$known, $unknown, $again] as $response) {
            $response->assertRedirect('/forgot-password')
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', trans('passwords.sent'));
        }
        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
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
