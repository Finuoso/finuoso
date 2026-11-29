<?php

namespace Tests\Feature;

use App\Mail\AbuseSuspensionMail;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The throttle-strike rule: an account refused minute after minute is
 * suspended, its operator is mailed, and its addresses are written where the
 * finuoso-abuse jail will ban them.
 *
 * Driven through real 429s from the real limiters rather than by calling
 * ThrottleStrikes directly, because the thing most likely to break is the
 * wiring — the middleware's place in the web group, and the response-status
 * reading that has to see the simulation limiter's HttpResponseException too.
 */
class ThrottleStrikesTest extends TestCase
{
    use RefreshDatabase;

    private string $authLog;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config()->set('finuoso.alerts.email', 'ops@example.test');

        // The line the jail reads, captured in a file of this test's own rather
        // than the daily-rotated auth log.
        $this->authLog = storage_path('logs/throttle-strikes-test.log');
        File::delete($this->authLog);
        config()->set('logging.channels.auth', [
            'driver' => 'single',
            'path' => $this->authLog,
            'level' => 'info',
        ]);

        // One request a minute, so the second in any minute is a 429.
        RateLimiter::for('web', fn (Request $request) => Limit::perMinute(1)
            ->by($request->user()?->id ?: $request->ip()));
    }

    protected function tearDown(): void
    {
        File::delete($this->authLog);
        parent::tearDown();
    }

    /** Draw one 429 in each of the next $minutes minutes, starting at $from. */
    private function strike(int $minutes, int $from = 0, string $url = '/dashboard'): void
    {
        for ($i = 0; $i < $minutes; $i++) {
            $this->travelTo(now()->startOfDay()->addHours(12)->addMinutes($from + $i));
            $this->get($url);
            $this->get($url)->assertStatus(429);
        }
    }

    private function authLog(): string
    {
        return File::exists($this->authLog) ? File::get($this->authLog) : '';
    }

    public function test_nine_throttled_minutes_is_not_enough(): void
    {
        $user = $this->signIn();

        $this->strike(9);

        $this->assertNull($user->fresh()->suspended_at);
        Mail::assertNothingQueued();
    }

    public function test_the_tenth_throttled_minute_suspends_the_account(): void
    {
        $user = $this->signIn();
        $user->forceFill(['remember_token' => 'before'])->save();
        DB::table('sessions')->insert([
            'id' => 'elsewhere', 'user_id' => $user->id, 'ip_address' => '198.51.100.7',
            'user_agent' => 'x', 'payload' => '', 'last_activity' => time(),
        ]);

        $this->strike(10);

        $user->refresh();
        $this->assertNotNull($user->suspended_at);
        $this->assertNotSame('before', $user->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'elsewhere']);

        // The exact string the hosting operator's fail2ban jails
        // matches, and the address it bans on.
        $this->assertMatchesRegularExpression(
            '/\.WARNING: Account auto-suspended .*"ip":"127\.0\.0\.1"/',
            $this->authLog(),
        );

        Mail::assertQueued(AbuseSuspensionMail::class, fn (AbuseSuspensionMail $mail) => $mail->suspended
            && $mail->userId === $user->id
            && $mail->ips === ['127.0.0.1']);
        Mail::assertQueuedCount(1);

        // And the account is turned away from here on.
        $this->travel(2)->minutes();
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_strikes_outside_the_window_do_not_add_up(): void
    {
        $user = $this->signIn();

        $this->strike(9);
        $this->strike(1, from: 40);

        $this->assertNull($user->fresh()->suspended_at);
    }

    public function test_one_burst_is_one_strike_however_many_refusals_it_holds(): void
    {
        $user = $this->signIn();
        $this->travelTo(now()->startOfDay()->addHours(12));

        $this->get('/dashboard');
        for ($i = 0; $i < 50; $i++) {
            $this->get('/dashboard')->assertStatus(429);
        }

        $this->assertNull($user->fresh()->suspended_at);
    }

    public function test_an_administrator_is_alerted_and_never_suspended(): void
    {
        $admin = $this->signInAsAdmin();

        $this->strike(10);

        $this->assertNull($admin->fresh()->suspended_at);
        // No ban line either: banning the operator's own address is the same
        // lockout the suspension exemption exists to avoid.
        $this->assertStringNotContainsString('Account auto-suspended', $this->authLog());
        Mail::assertQueued(AbuseSuspensionMail::class, fn (AbuseSuspensionMail $mail) => ! $mail->suspended);
    }

    public function test_the_simulation_limiters_refusal_counts_too(): void
    {
        // That limiter answers through a ->response() callback, which throws
        // HttpResponseException rather than ThrottleRequestsException. The
        // middleware reads the status so this still counts.
        RateLimiter::for('web', fn (Request $request) => Limit::none());
        config()->set('finuoso.limits.simulation_per_minute', 1);
        config()->set('finuoso.retirement.monte_carlo.trials', 5);

        $user = $this->signIn();
        RetirementPlan::factory()->for($user)->create([
            'birth_date' => '1986-01-15', 'target_retirement_age' => 65, 'life_expectancy' => 90,
        ]);
        RetirementAccount::factory()->for($user)->create(['balance' => 250000]);

        $url = '/retirement/simulation?'.http_build_query([
            'course' => 'current', 'monthly_contribution' => 1200, 'retirement_spend_monthly' => 4000,
        ]);

        for ($i = 0; $i < 10; $i++) {
            $this->travelTo(now()->startOfDay()->addHours(12)->addMinutes($i));
            $this->getJson($url);
            $this->getJson($url)->assertStatus(429);
        }

        $this->assertNotNull($user->fresh()->suspended_at);
    }

    public function test_it_can_be_switched_off(): void
    {
        config()->set('finuoso.limits.abuse.enabled', false);
        $user = $this->signIn();

        $this->strike(10);

        $this->assertNull($user->fresh()->suspended_at);
    }

    public function test_both_alert_variants_render(): void
    {
        foreach ([true, false] as $suspended) {
            $html = (new AbuseSuspensionMail(
                appName: 'Finuoso',
                userId: 7,
                email: 'someone@example.test',
                reason: 'Rate-limited in 10 of the last 15 minutes',
                ips: ['203.0.113.9', '198.51.100.4'],
                suspended: $suspended,
                occurredAt: 'now',
            ))->render();

            $this->assertStringContainsString('203.0.113.9, 198.51.100.4', $html);
        }
    }

    /**
     * Draw one 429 at a bearer-token endpoint in each of the next $minutes
     * minutes, through the API's own per-token limiter held to one a minute.
     * `/mcp` for an assistant's token, `/api/v1/me` for the phone's.
     */
    private function bearerStrike(string $token, int $minutes, int $from = 0, bool $assistant = true): void
    {
        config()->set('finuoso.mcp.enabled', true);
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(1)
            ->by('token:'.$request->user()?->token()?->oauth_access_token_id));

        for ($i = 0; $i < $minutes; $i++) {
            $this->travelTo(now()->startOfDay()->addHours(12)->addMinutes($from + $i));

            foreach ([200, 429] as $status) {
                app('auth')->forgetGuards();
                $request = $this->withHeader('Authorization', 'Bearer '.$token);
                ($assistant
                    ? $request->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                    : $request->getJson('/api/v1/me'))->assertStatus($status);
            }
        }
    }

    public function test_an_assistant_rate_limited_persistently_is_disconnected_and_its_owner_kept(): void
    {
        [$user, $phone] = $this->apiToken();
        $assistant = $this->mcpToken($user);

        $this->bearerStrike($assistant, 10);

        // The owner is untouched: not suspended, no operator alert, and the
        // phone — another client — still signed in.
        $this->assertNull($user->fresh()->suspended_at);
        Mail::assertNothingQueued();
        app('auth')->forgetGuards();
        $this->travel(2)->minutes();
        $this->withHeader('Authorization', 'Bearer '.$phone)->getJson('/api/v1/me')->assertOk();

        // The assistant is disconnected, and only a person approving the consent
        // screen again brings it back.
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$assistant)
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized();

        // Logged for the operator, and never as a ban line: the addresses are the
        // assistant vendor's shared egress, and banning them would cut off every
        // user of that assistant.
        $log = $this->authLog();
        $this->assertStringContainsString('Assistant disconnected after persistent rate limiting', $log);
        $this->assertStringNotContainsString('Account auto-suspended', $log);
        $this->assertStringNotContainsString('"ip"', $log);
    }

    public function test_an_assistants_strikes_never_add_to_its_owners(): void
    {
        [$user, $phone] = $this->apiToken();
        $assistant = $this->mcpToken($user);

        // Nine of the phone's minutes and five of the assistant's, inside one
        // window: fourteen struck minutes for the account if they were pooled.
        $this->bearerStrike($phone, 9, assistant: false);
        $this->bearerStrike($assistant, 5, from: 9);

        $this->assertNull($user->fresh()->suspended_at);
        $this->assertStringNotContainsString('Assistant disconnected', $this->authLog());
    }

    public function test_the_phone_is_still_counted_as_a_person(): void
    {
        [$user, $phone] = $this->apiToken();

        $this->bearerStrike($phone, 10, assistant: false);

        $this->assertNotNull($user->fresh()->suspended_at);
        $this->assertStringContainsString('Account auto-suspended', $this->authLog());
    }

    public function test_an_administrators_assistant_is_disconnected_too(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $assistant = $this->mcpToken($admin);

        $this->bearerStrike($assistant, 10);

        $this->assertNull($admin->fresh()->suspended_at);
        $this->assertSame(0, $admin->tokens()->where('revoked', false)->count());
    }

    public function test_a_blank_alert_address_still_suspends(): void
    {
        config()->set('finuoso.alerts.email', '');
        $user = User::factory()->create();
        $this->signIn($user);

        $this->strike(10);

        $this->assertNotNull($user->fresh()->suspended_at);
        Mail::assertNothingQueued();
    }
}
