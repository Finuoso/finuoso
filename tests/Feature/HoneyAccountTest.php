<?php

namespace Tests\Feature;

use App\Console\Commands\HoneyAccount;
use App\Mail\HoneyAccountMail;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\PendingCommand;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * App\Listeners\AlertOnHoneyAccount and finuoso:honey-account. The property that
 * matters is the reverse of AuthAlertTest's: there is no threshold, so the very
 * first touch has to be heard. The log line has to be written every time, because
 * fail2ban's finuoso-honey jail bans on it.
 */
class HoneyAccountTest extends TestCase
{
    use RefreshDatabase;

    private const HONEY = 'dana.whitfield@example.test';

    private const PROMPT = 'Honey address (a plausible one on a domain you control, forwarded to you; not echoed)';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config([
            'finuoso.alerts.email' => 'operator@example.test',
            'finuoso.alerts.honey_emails' => [self::HONEY],
        ]);

        User::factory()->create(['email' => self::HONEY]);
    }

    public function test_a_single_failed_sign_in_on_the_honey_address_alerts(): void
    {
        $this->post('/login', ['email' => self::HONEY, 'password' => 'guess'])
            ->assertSessionHasErrors('email');

        Mail::assertQueued(HoneyAccountMail::class, fn (HoneyAccountMail $mail) => $mail->trigger === 'failed sign-in'
            && $mail->email === self::HONEY
            && $mail->ip === '127.0.0.1');
    }

    public function test_the_match_ignores_case_and_whitespace(): void
    {
        // A copied address is often retyped, and email matching elsewhere in the
        // app is case-insensitive in practice (MySQL's collation), so an attacker
        // typing it in capitals must not slip past.
        event(new Failed('web', null, ['email' => '  Dana.Whitfield@Example.TEST ']));

        Mail::assertQueuedCount(1);
    }

    public function test_it_writes_the_line_the_fail2ban_jail_matches(): void
    {
        $auth = Mockery::spy();
        Log::shouldReceive('channel')->with('auth')->andReturn($auth);

        event(new Failed('web', null, ['email' => self::HONEY]));

        // The literal message is load-bearing: filter.d/finuoso-honey.conf matches it,
        // and so is the key order, which that regex spells out to stay unforgeable.
        $auth->shouldHaveReceived('warning')->with('Honey account touched', Mockery::on(
            fn (array $context) => array_keys($context) === ['trigger', 'email', 'ip']
                && $context['ip'] === '127.0.0.1' && $context['email'] === self::HONEY,
        ))->once();
    }

    public function test_every_touch_is_logged_but_mail_is_rate_limited_per_address(): void
    {
        $auth = Mockery::spy();
        Log::shouldReceive('channel')->with('auth')->andReturn($auth);

        for ($i = 0; $i < 5; $i++) {
            event(new Failed('web', null, ['email' => self::HONEY]));
        }

        $auth->shouldHaveReceived('warning')->with('Honey account touched', Mockery::any())->times(5);
        Mail::assertQueuedCount(1);

        $this->app->instance('request', Request::create('/login', 'POST', server: [
            'REMOTE_ADDR' => '203.0.113.55',
        ]));

        event(new Failed('web', null, ['email' => self::HONEY]));

        Mail::assertQueuedCount(2);
    }

    public function test_a_successful_sign_in_and_a_reset_request_both_alert(): void
    {
        $honey = User::query()->where('email', self::HONEY)->firstOrFail();

        event(new Login('web', $honey, false));
        $this->app->instance('request', Request::create('/forgot-password', 'POST', server: [
            'REMOTE_ADDR' => '203.0.113.56',
        ]));
        event(new PasswordResetLinkSent($honey));

        Mail::assertQueued(HoneyAccountMail::class, fn (HoneyAccountMail $mail) => $mail->trigger === 'signed in');
        Mail::assertQueued(HoneyAccountMail::class, fn (HoneyAccountMail $mail) => $mail->trigger === 'password reset requested');
    }

    public function test_a_reset_request_through_the_real_route_alerts(): void
    {
        $this->post('/forgot-password', ['email' => self::HONEY]);

        Mail::assertQueued(HoneyAccountMail::class, fn (HoneyAccountMail $mail) => $mail->trigger === 'password reset requested');
    }

    public function test_an_ordinary_account_is_untouched(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correct-horse')]);

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        $this->post('/login', ['email' => $user->email, 'password' => 'correct-horse']);

        Mail::assertNotQueued(HoneyAccountMail::class);
    }

    public function test_it_is_inert_when_no_honey_address_is_configured(): void
    {
        config(['finuoso.alerts.honey_emails' => []]);

        $this->post('/login', ['email' => self::HONEY, 'password' => 'guess']);

        Mail::assertNotQueued(HoneyAccountMail::class);
    }

    public function test_a_mail_failure_never_breaks_the_sign_in_page(): void
    {
        // A probe that could turn /login into a 500 would give the prober a way to
        // tell the tripwire exists, and a way to break sign-in for everyone.
        Mail::shouldReceive('to')->andThrow(new RuntimeException('Resend is down'));

        $this->post('/login', ['email' => self::HONEY, 'password' => 'guess'])
            ->assertRedirect()
            ->assertSessionHasErrors('email');
    }

    public function test_the_alert_never_carries_the_submitted_password(): void
    {
        event(new Failed('web', null, ['email' => self::HONEY, 'password' => 'hunter2-almost']));

        Mail::assertQueued(HoneyAccountMail::class, fn (HoneyAccountMail $mail) => ! str_contains($mail->render(), 'hunter2-almost'));
    }

    public function test_the_right_password_still_cannot_sign_in(): void
    {
        // Whoever holds the honey mailbox can reset its password. That must still
        // not buy a session, and the attempt must read as a wrong password.
        User::query()->where('email', self::HONEY)->firstOrFail()
            ->forceFill(['password' => Hash::make('reset-by-attacker')])->save();

        $this->post('/login', ['email' => self::HONEY, 'password' => 'reset-by-attacker'])
            ->assertSessionHasErrors(['email' => trans('auth.failed')]);

        $this->assertGuest();
        Mail::assertQueued(HoneyAccountMail::class, fn (HoneyAccountMail $mail) => $mail->trigger === 'failed sign-in');
    }

    public function test_the_command_creates_an_unusable_verified_ordinary_account(): void
    {
        $this->honeyCommand('Morgan.Reyes@Example.test')
            ->expectsOutputToContain('It is not armed yet')
            ->assertSuccessful();

        $user = User::query()->where('email', 'morgan.reyes@example.test')->firstOrFail();

        $this->assertSame('Morgan Reyes', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->password);
        $this->assertFalse((bool) $user->is_admin);
        $this->assertNull($user->suspended_at);
    }

    public function test_the_command_leaves_the_invitation_an_acceptance_would_have(): void
    {
        // Every real account arrives through an accepted invitation, so a user with
        // none behind it is the decoy in a full dump. The row must read as sent
        // first and accepted the moment the user appeared.
        $this->honeyCommand('morgan.reyes@example.test')->assertSuccessful();

        $user = User::query()->where('email', 'morgan.reyes@example.test')->firstOrFail();
        $invitation = Invitation::query()->where('email', 'morgan.reyes@example.test')->sole();

        $this->assertTrue($invitation->created_at->lt($invitation->accepted_at));
        $this->assertTrue($invitation->accepted_at->lt($invitation->expires_at));
        $this->assertTrue($invitation->accepted_at->equalTo($user->created_at));
        $this->assertTrue($invitation->accepted_at->equalTo($user->email_verified_at));
        $this->assertTrue($invitation->updated_at->equalTo($invitation->accepted_at));
        $this->assertSame(64, strlen($invitation->token));
        $this->assertFalse(Invitation::query()->valid()->where('email', 'morgan.reyes@example.test')->exists());
    }

    public function test_the_invitation_copies_the_sender_of_the_latest_one(): void
    {
        $admin = $this->admin();

        [$sent] = Invitation::issue('first@example.test', $admin);
        $this->honeyCommand('morgan.reyes@example.test')->assertSuccessful();

        // A console invite has no sender, and the table is what the row copies.
        Invitation::issue('second@example.test');
        $this->honeyCommand('alex.chen@example.test')->assertSuccessful();

        $this->assertSame($admin->id, Invitation::query()->where('email', 'morgan.reyes@example.test')->value('invited_by'));
        $this->assertNull(Invitation::query()->where('email', 'alex.chen@example.test')->value('invited_by'));
        $this->assertSame($admin->id, $sent->invited_by);
    }

    public function test_with_no_invitations_the_sender_is_the_oldest_admin(): void
    {
        $oldest = $this->admin();
        $this->admin();

        $this->honeyCommand('morgan.reyes@example.test')->assertSuccessful();

        $this->assertSame($oldest->id, Invitation::query()->where('email', 'morgan.reyes@example.test')->value('invited_by'));
    }

    public function test_the_invitation_is_never_dated_before_the_latest_one(): void
    {
        // Ids rise with dates in a real table. A backdated row that sorted before an
        // invitation with a lower id would be a tell of its own.
        $this->travelTo(now()->subHour());
        [$latest] = Invitation::issue('recent@example.test');
        $this->travelBack();

        $this->honeyCommand('morgan.reyes@example.test')->assertSuccessful();

        $honey = Invitation::query()->where('email', 'morgan.reyes@example.test')->sole();

        $this->assertGreaterThan($latest->id, $honey->id);
        $this->assertTrue($honey->created_at->gte($latest->created_at));
        $this->assertTrue($honey->created_at->lte($honey->accepted_at));
    }

    public function test_an_armed_honey_account_without_an_invitation_is_recreated(): void
    {
        // A decoy made before the command wrote invitations. It holds no data, so the
        // repair is a fresh row with the invitation behind it.
        $old = User::query()->where('email', self::HONEY)->firstOrFail();

        $this->honeyCommand(self::HONEY)
            ->expectsConfirmation('That address is an armed honey account with no invitation behind it, which singles it out '
                .'in a full database dump. Delete it and create it again?', 'yes')
            ->expectsOutputToContain('Honey account recreated')
            ->doesntExpectOutputToContain('not armed yet')
            ->assertSuccessful();

        $new = User::query()->where('email', self::HONEY)->sole();

        $this->assertNotSame($old->id, $new->id);
        $this->assertSame($old->name, $new->name);
        $this->assertTrue(Invitation::query()->where('email', self::HONEY)->whereNotNull('accepted_at')->exists());
    }

    public function test_declining_the_recreate_leaves_the_row_alone(): void
    {
        $old = User::query()->where('email', self::HONEY)->firstOrFail();

        $this->honeyCommand(self::HONEY)
            ->expectsConfirmation('That address is an armed honey account with no invitation behind it, which singles it out '
                .'in a full database dump. Delete it and create it again?', 'no')
            ->assertFailed();

        $this->assertSame($old->id, User::query()->where('email', self::HONEY)->sole()->id);
        $this->assertFalse(Invitation::query()->where('email', self::HONEY)->exists());
    }

    public function test_the_command_refuses_an_address_that_belongs_to_a_person(): void
    {
        // Unarmed: an ordinary user, whatever their row looks like.
        $person = User::factory()->create(['email' => 'person@example.test']);
        $this->honeyCommand('person@example.test')->assertFailed();

        // Armed but an administrator: never deleted, whatever the config says.
        $admin = $this->admin('admin@example.test');

        // Armed and already invited: a honey account this command already finished.
        $this->honeyCommand('morgan.reyes@example.test')->assertSuccessful();

        config(['finuoso.alerts.honey_emails' => [self::HONEY, 'person@example.test', 'admin@example.test', 'morgan.reyes@example.test']]);
        Invitation::issue('person@example.test')[0]->update(['accepted_at' => now()]);

        foreach (['person@example.test', 'admin@example.test', 'morgan.reyes@example.test'] as $address) {
            $this->honeyCommand($address)->expectsOutput('A user with that address already exists.')->assertFailed();
        }

        $this->assertModelExists($person);
        $this->assertModelExists($admin);
    }

    public function test_the_alert_names_no_host_path(): void
    {
        // The mail goes to every install's operator, so its first step has to work
        // on any layout rather than only on the hosted instance's.
        $html = (new HoneyAccountMail('Finuoso', 'failed sign-in', self::HONEY, '127.0.0.1', 'now'))->render();

        $this->assertStringContainsString('storage/logs/auth*.log', $html);
        $this->assertStringNotContainsString('/srv/', $html);
    }

    public function test_the_command_takes_no_address_argument(): void
    {
        // An argument would reach shell history, `ps` and the watchdog's docker
        // exec push. The prompt is the only way in, and this pins it.
        $this->assertFalse(
            $this->app->make(HoneyAccount::class)->getDefinition()->hasArgument('email'),
        );
    }

    private function honeyCommand(string $address): PendingCommand
    {
        return $this->artisan('finuoso:honey-account')->expectsQuestion(self::PROMPT, $address);
    }

    private function admin(?string $email = null): User
    {
        return tap(User::factory()->create($email ? ['email' => $email] : []),
            fn (User $user) => $user->forceFill(['is_admin' => true])->save());
    }
}
