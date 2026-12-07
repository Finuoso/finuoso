<?php

namespace Tests\Feature;

use App\Enums\RevocationReason;
use App\Models\User;
use App\Services\UserSuspender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * SessionRevoker's auth.log line, "Signed out elsewhere". It came back once the
 * revoker stopped calling Auth::logoutOtherDevices(), whose event used to write
 * "Other sessions signed out", and it now covers a password change and a reset,
 * which never wrote anything. The reset is the one that matters: if the mailbox
 * was the thing compromised, the line's ip is the attacker's.
 *
 * Beside AuthLogTest because auth.log is read by machines too. The hosting
 * operator's ban jails match three WARNING messages, and a revocation is most
 * often the owner recovering their own account, from their own address. It
 * must never read as one of the three.
 */
class RevocationLogTest extends TestCase
{
    use RefreshDatabase;

    /** What the ban jails match. Nothing a revocation writes may contain them. */
    private const BAN_MESSAGES = ['Failed login', 'Login throttled', '2FA challenge failed'];

    private string $authLog;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->authLog = storage_path('logs/revocation-log-test.log');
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

    /** @return list<array{level: string, message: string, context: array}> */
    private function lines(): array
    {
        if (! File::exists($this->authLog)) {
            return [];
        }

        $lines = [];
        foreach (preg_split('/\R/', trim(File::get($this->authLog))) as $line) {
            if (preg_match('/^\[[^]]+\] \w+\.(\w+): (.*?) (\{.*\})(?: \[\])?\s*$/', $line, $m)) {
                $lines[] = ['level' => $m[1], 'message' => $m[2], 'context' => json_decode($m[3], true)];
            }
        }

        return $lines;
    }

    /** @return list<array{level: string, message: string, context: array}> */
    private function revocations(): array
    {
        return array_values(array_filter($this->lines(), fn ($l) => $l['message'] === 'Signed out elsewhere'));
    }

    private function assertOneRevocation(User $user, RevocationReason $reason, string $ip): array
    {
        $lines = $this->revocations();
        $this->assertCount(1, $lines, 'Expected exactly one "Signed out elsewhere" line.');
        [$line] = $lines;

        $this->assertSame('INFO', $line['level']);
        foreach (self::BAN_MESSAGES as $banned) {
            $this->assertStringNotContainsString($banned, $line['message']);
        }

        $this->assertSame($user->id, $line['context']['user_id']);
        $this->assertSame($user->email, $line['context']['email']);
        $this->assertSame($reason->value, $line['context']['reason']);
        $this->assertSame($ip, $line['context']['ip']);
        $this->assertArrayHasKey('sessions', $line['context']);
        $this->assertArrayHasKey('apps', $line['context']);

        return $line['context'];
    }

    private function otherSessions(User $user, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('sessions')->insert([
                'id' => "other-{$user->id}-{$i}",
                'user_id' => $user->id,
                'ip_address' => '192.0.2.50',
                'user_agent' => 'Elsewhere',
                'payload' => '',
                'last_activity' => now()->timestamp,
            ]);
        }
    }

    public function test_the_owners_sign_out_everywhere_else_writes_its_line(): void
    {
        $user = $this->signIn();
        $this->otherSessions($user, 2);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->delete('/settings/security/other-sessions')
            ->assertRedirect('/settings/security');

        $context = $this->assertOneRevocation($user, RevocationReason::Owner, '198.51.100.7');
        $this->assertSame(2, $context['sessions']);
        $this->assertSame(0, $context['apps']);
    }

    public function test_a_password_change_writes_its_line(): void
    {
        $user = $this->signIn();
        $this->otherSessions($user, 1);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
            ->from('/settings/security')->put('/user/password', [
                'current_password' => 'password',
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])->assertSessionHasNoErrors();

        $context = $this->assertOneRevocation($user, RevocationReason::PasswordChange, '198.51.100.8');
        $this->assertSame(1, $context['sessions']);
    }

    public function test_a_password_reset_writes_its_line_with_the_resetters_address(): void
    {
        $user = User::factory()->create();
        $this->otherSessions($user, 3);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.66'])
            ->post('/reset-password', [
                'token' => Password::broker()->createToken($user),
                'email' => $user->email,
                'password' => 'brand-new-password-1',
                'password_confirmation' => 'brand-new-password-1',
            ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('brand-new-password-1', $user->refresh()->password));
        $context = $this->assertOneRevocation($user, RevocationReason::PasswordReset, '203.0.113.66');
        $this->assertSame(3, $context['sessions']);
    }

    public function test_the_operators_sign_out_everywhere_writes_its_line(): void
    {
        $user = User::factory()->create();
        $this->otherSessions($user, 1);

        app(UserSuspender::class)->revokeSessions($user, RevocationReason::Operator);

        $this->assertSame(RevocationReason::Operator->value, $this->revocations()[0]['context']['reason']);
        $this->assertCount(1, $this->revocations());
    }

    public function test_a_suspension_writes_only_its_own_line(): void
    {
        // UserSuspender logs the act. A second line for the same act would
        // double-count it in any review, so the revoker stays quiet here.
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $this->otherSessions($user, 1);

        app(UserSuspender::class)->suspend($user, $admin);

        $this->assertSame([], $this->revocations());
        $this->assertContains('Account suspended', array_column($this->lines(), 'message'));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_no_revocation_reason_ever_writes_a_line_a_ban_jail_reads(): void
    {
        // Every reason, as one run: whatever the revoker writes is INFO and
        // none of it is worded like the three messages the jails match.
        $user = $this->signIn();
        $this->delete('/settings/security/other-sessions');
        $this->from('/settings/security')->put('/user/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);
        app(UserSuspender::class)->revokeSessions($user, RevocationReason::Operator);

        $this->assertCount(3, $this->revocations());
        foreach ($this->lines() as $line) {
            foreach (self::BAN_MESSAGES as $banned) {
                $this->assertStringNotContainsString($banned, $line['message']);
            }
            $this->assertNotSame('WARNING', $line['level'], "Unexpected WARNING: {$line['message']}");
        }
    }
}
