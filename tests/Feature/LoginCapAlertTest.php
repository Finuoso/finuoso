<?php

namespace Tests\Feature;

use App\Mail\AuthAnomalyMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The login limiter's per-account cap (login_per_account_per_hour) is the only
 * defence against one account guessed from many addresses, and it is the one
 * trip AlertOnAuthAnomaly's per-address count cannot see. Its Limit carries a
 * response callback that alerts, once an hour per account and only for an
 * account that exists, and then throws the limiter's own default 429.
 */
class LoginCapAlertTest extends TestCase
{
    use RefreshDatabase;

    private const BAN_MESSAGES = ['Failed login', 'Login throttled', '2FA challenge failed'];

    private string $authLog;

    private int $address = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config()->set('finuoso.limits.login_per_account_per_hour', 30);
        config()->set('finuoso.alerts.email', 'operator@example.test');

        $this->authLog = storage_path('logs/login-cap-alert-test.log');
        File::delete($this->authLog);
        config()->set('logging.channels.auth', [
            'driver' => 'single',
            'path' => $this->authLog,
            'level' => 'debug',
        ]);
    }

    protected function tearDown(): void
    {
        File::delete($this->authLog);
        parent::tearDown();
    }

    /** One sign-in attempt from an address no earlier attempt used. */
    private function tryLogin(string $email, ?string $ip = null, bool $json = false): TestResponse
    {
        $this->address++;
        $ip ??= sprintf('198.51.%d.%d', intdiv($this->address, 250), $this->address % 250 + 1);
        $request = $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        $body = ['email' => $email, 'password' => 'guess-'.$this->address];

        return $json ? $request->postJson('/login', $body) : $request->post('/login', $body);
    }

    /** Spend the account's hour from rotating addresses, short of the cap. */
    private function exhaust(string $email): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->tryLogin($email)->assertStatus(302);
        }
    }

    /** @return list<array{level: string, message: string, context: array}> */
    private function capLines(): array
    {
        if (! File::exists($this->authLog)) {
            return [];
        }

        $lines = [];
        foreach (preg_split('/\R/', trim(File::get($this->authLog))) as $line) {
            if (preg_match('/^\[[^]]+\] \w+\.(\w+): (.*?) (\{.*\})(?: \[\])?\s*$/', $line, $m)
                && $m[2] === 'Account login cap reached') {
                $lines[] = ['level' => $m[1], 'message' => $m[2], 'context' => json_decode($m[3], true)];
            }
        }

        return $lines;
    }

    private function capMails(): int
    {
        return Mail::queued(AuthAnomalyMail::class, fn (AuthAnomalyMail $m) => $m->reason === 'account_cap')->count();
    }

    public function test_the_trip_on_an_existing_account_writes_one_line_and_queues_one_mail(): void
    {
        User::factory()->create(['email' => 'victim@example.test']);

        $this->exhaust('Victim@example.test');
        $this->assertSame([], $this->capLines());

        $this->tryLogin('victim@example.test', '203.0.113.9')->assertStatus(429);

        $lines = $this->capLines();
        $this->assertCount(1, $lines);
        $this->assertSame('WARNING', $lines[0]['level']);
        foreach (self::BAN_MESSAGES as $banned) {
            $this->assertStringNotContainsString($banned, $lines[0]['message']);
        }
        $this->assertSame([
            'email' => 'victim@example.test',
            'ip' => '203.0.113.9',
            'limit' => 30,
        ], $lines[0]['context']);

        $this->assertSame(1, $this->capMails());
        Mail::assertQueued(AuthAnomalyMail::class, fn (AuthAnomalyMail $m) => $m->reason === 'account_cap'
            && $m->email === 'victim@example.test'
            && $m->ip === '203.0.113.9'
            && $m->attempts === 30);
    }

    public function test_the_mail_renders_the_account_cap_wording(): void
    {
        $mail = new AuthAnomalyMail(
            appName: 'Finuoso',
            reason: 'account_cap',
            ip: '203.0.113.9',
            email: 'victim@example.test',
            attempts: 30,
            windowMinutes: 60,
            cooldownMinutes: 60,
            occurredAt: 'now',
        );

        $mail->assertHasSubject('[Finuoso] Security: one account reached its sign-in cap from 203.0.113.9');
        $this->assertMatchesRegularExpression('/reached its cap of <strong[^>]*>30<\/strong> password/', $mail->render());
        $mail->assertSeeInText('Further alerts about this account');
        // It must not tell the operator to ban what may be the owner's address.
        $mail->assertDontSeeInText('fail2ban-client');
    }

    public function test_further_trips_within_the_hour_write_nothing(): void
    {
        User::factory()->create(['email' => 'victim@example.test']);

        $this->exhaust('victim@example.test');
        for ($i = 0; $i < 5; $i++) {
            $this->tryLogin('victim@example.test')->assertStatus(429);
        }

        $this->assertCount(1, $this->capLines());
        $this->assertSame(1, $this->capMails());

        // A new hour is a new run of guessing, and is heard again.
        $this->travel(61)->minutes();
        $this->exhaust('victim@example.test');
        $this->tryLogin('victim@example.test')->assertStatus(429);

        $this->assertCount(2, $this->capLines());
        $this->assertSame(2, $this->capMails());
    }

    public function test_an_unknown_address_writes_nothing(): void
    {
        // Otherwise a spray of invented addresses becomes a log flood.
        $this->exhaust('nobody@example.test');
        $this->tryLogin('nobody@example.test')->assertStatus(429);
        $this->tryLogin('nobody@example.test')->assertStatus(429);

        $this->assertSame([], $this->capLines());
        $this->assertSame(0, $this->capMails());
    }

    public function test_the_mail_shares_the_hourly_cap_on_anomaly_mail(): void
    {
        User::factory()->create(['email' => 'a@example.test']);
        User::factory()->create(['email' => 'b@example.test']);
        config()->set('finuoso.alerts.auth.max_mails_per_hour', 1);

        $this->exhaust('a@example.test');
        $this->tryLogin('a@example.test')->assertStatus(429);
        $this->exhaust('b@example.test');
        $this->tryLogin('b@example.test')->assertStatus(429);

        // Both trips are logged; only the first is mailed.
        $this->assertCount(2, $this->capLines());
        $this->assertSame(1, $this->capMails());
    }

    public function test_the_429_is_the_limiters_own_whether_or_not_the_account_exists(): void
    {
        // Frozen, so the two accounts' buckets age identically and their
        // Retry-After can be compared to the second.
        $this->freezeTime();
        User::factory()->create(['email' => 'victim@example.test']);

        $this->exhaust('victim@example.test');
        $this->exhaust('nobody@example.test');

        $known = $this->tryLogin('victim@example.test', '203.0.113.20');
        $unknown = $this->tryLogin('nobody@example.test', '203.0.113.21');

        // The default 429 the other limits throw, for comparison: the per-address
        // limit, which carries no callback.
        for ($i = 0; $i < 20; $i++) {
            $this->tryLogin("spray{$i}@example.test", '192.0.2.77');
        }
        $default = $this->tryLogin('spray-final@example.test', '192.0.2.77');

        $strip = fn (TestResponse $r) => preg_replace('/(name="csrf-token" content=")[^"]*/', '$1', $r->getContent());
        // The per-address limit decays in a minute rather than an hour, and the
        // page prints how long is left, so that one number is set aside.
        $withoutWait = fn (TestResponse $r) => preg_replace('/Try again in about\s+\d+/', 'Try again in about N', $strip($r));

        foreach ([$known, $unknown, $default] as $response) {
            $response->assertStatus(429)
                ->assertHeader('Retry-After')
                ->assertHeader('X-RateLimit-Limit')
                ->assertHeader('X-RateLimit-Remaining', '0');
        }

        $this->assertSame($strip($known), $strip($unknown));
        $this->assertSame($known->headers->get('Retry-After'), $unknown->headers->get('Retry-After'));
        $this->assertSame($withoutWait($default), $withoutWait($known));
        $this->assertSame('30', $known->headers->get('X-RateLimit-Limit'));

        // The page still reads the wait off the exception, which a callback
        // returning its own response would have lost.
        $known->assertHeader('Retry-After', '3600');
        $this->assertMatchesRegularExpression('/Try again in about\s+3600\s+seconds/', $known->getContent());

        // The JSON path answers as it does for any other limiter.
        $this->tryLogin('victim@example.test', '203.0.113.22', json: true)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', 'Too Many Attempts.');
    }
}
