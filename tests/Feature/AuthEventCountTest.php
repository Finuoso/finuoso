<?php

namespace Tests\Feature;

use App\Enums\AuthEventKind;
use App\Models\User;
use App\Services\AuthEventCounter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The counter's wiring, which only a request can prove: CountAuthEvent is
 * registered by hand in AppServiceProvider (it type-hints `object`, so listener
 * discovery cannot find it), and a unit test of the service would pass happily
 * with the listener unregistered.
 */
class AuthEventCountTest extends TestCase
{
    use RefreshDatabase;

    private function counter(): AuthEventCounter
    {
        return app(AuthEventCounter::class);
    }

    private function user(string $email = 'person@example.com'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make('correct-horse-battery'),
        ]);
    }

    public function test_a_successful_login_is_counted(): void
    {
        $this->user();

        $this->post('/login', [
            'email' => 'person@example.com',
            'password' => 'correct-horse-battery',
        ]);

        $this->assertAuthenticated();
        $this->assertSame(1, $this->counter()->forDate(AuthEventKind::Login));
        $this->assertSame(1, $this->counter()->forDate(AuthEventKind::DistinctLogin));
    }

    public function test_a_failed_login_is_counted_separately(): void
    {
        $this->user();

        $this->post('/login', [
            'email' => 'person@example.com',
            'password' => 'wrong',
        ]);

        $this->assertGuest();
        $this->assertSame(1, $this->counter()->forDate(AuthEventKind::FailedLogin));
        $this->assertSame(0, $this->counter()->forDate(AuthEventKind::Login));
        // A failure is nobody signing in, so it must not move the people count.
        $this->assertSame(0, $this->counter()->forDate(AuthEventKind::DistinctLogin));
    }

    /**
     * The distinction the whole design exists for: sign-ins count visits,
     * distinct sign-ins count people. One person signing in twice is two visits
     * and one person.
     *
     * Both logins happen inside this one test method deliberately —
     * TestCase::setUp() flushes the cache between tests, and the marker that
     * makes the second login not count a second person lives there.
     */
    public function test_one_person_signing_in_twice_is_two_visits_and_one_person(): void
    {
        $this->user();

        foreach ([1, 2] as $ignored) {
            $this->post('/login', [
                'email' => 'person@example.com',
                'password' => 'correct-horse-battery',
            ]);
            $this->post('/logout');
        }

        $this->assertSame(2, $this->counter()->forDate(AuthEventKind::Login));
        $this->assertSame(1, $this->counter()->forDate(AuthEventKind::DistinctLogin));
    }

    public function test_two_people_signing_in_are_two_visits_and_two_people(): void
    {
        $this->user('one@example.com');
        $this->user('two@example.com');

        foreach (['one@example.com', 'two@example.com'] as $email) {
            $this->post('/login', ['email' => $email, 'password' => 'correct-horse-battery']);
            $this->post('/logout');
        }

        $this->assertSame(2, $this->counter()->forDate(AuthEventKind::Login));
        $this->assertSame(2, $this->counter()->forDate(AuthEventKind::DistinctLogin));
    }

    /**
     * The privacy rule, pinned as a schema fact rather than left as prose.
     *
     * storage/logs/auth.log already records user_id, email and ip for every
     * login, and the sessions table holds user_id, ip_address and user_agent
     * for every live session. This table deliberately holds none of it: the
     * operator's page needs counts, and a count is not a record of anybody.
     * Adding a user column here would be a change in kind, not a refinement,
     * and it should have to delete this test to happen.
     */
    public function test_the_counter_table_stores_no_identity(): void
    {
        foreach (['user_id', 'email', 'ip', 'ip_address', 'user_agent'] as $column) {
            $this->assertFalse(
                Schema::hasColumn('auth_event_counts', $column),
                "auth_event_counts must not carry a {$column} column — see the counts-never-rows rule.",
            );
        }

        $this->assertSame(
            ['id', 'on_date', 'kind', 'total', 'created_at', 'updated_at'],
            Schema::getColumnListing('auth_event_counts'),
        );
    }
}
