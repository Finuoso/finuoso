<?php

namespace Tests\Feature;

use App\Http\Controllers\EmailChangeController;
use App\Mail\EmailChangedNotice;
use App\Mail\EmailChangeMail;
use App\Models\EmailChange;
use App\Models\Invitation;
use App\Models\User;
use App\Services\EmailChanger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Settings → Security's Email address card: ask behind a recent sign-in, confirm
 * from the new inbox while signed in, tell the old one. See the email-change
 * rule in docs/user-accounts.md.
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private string $authLog;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->authLog = storage_path('logs/email-change-test.log');
        File::delete($this->authLog);
        config()->set('logging.channels.auth', ['driver' => 'single', 'path' => $this->authLog, 'level' => 'debug']);
    }

    protected function tearDown(): void
    {
        File::delete($this->authLog);
        parent::tearDown();
    }

    private function signInFresh(array $attributes = ['email' => 'old@example.com']): User
    {
        $user = $this->signIn(User::factory()->create($attributes));
        $this->withSession(['auth.password_confirmed_at' => time()]);

        return $user;
    }

    /** Ask for a change and return the confirmation URL that was mailed. */
    private function requestChange(string $email = 'new@example.com'): string
    {
        $this->from(route('settings.security'))
            ->post(route('settings.security.email.store'), ['email' => $email])
            ->assertRedirect(route('settings.security'))
            ->assertSessionHas('status', EmailChangeController::SENT);

        $url = null;
        Mail::assertQueued(EmailChangeMail::class, function (EmailChangeMail $mail) use (&$url, $email) {
            $url = $mail->confirmUrl;

            return $mail->hasTo(EmailChanger::normalize($email));
        });

        return $url;
    }

    public function test_the_card_shows_the_current_address(): void
    {
        $this->signInFresh();

        $this->get(route('settings.security'))->assertOk()
            ->assertSee('Email address')
            ->assertSee('old@example.com')
            ->assertSee(route('settings.security.email.store'), false);
    }

    public function test_asking_needs_a_recent_sign_in(): void
    {
        $this->signIn(User::factory()->create(['email' => 'old@example.com']));

        $this->post(route('settings.security.email.store'), ['email' => 'new@example.com'])
            ->assertRedirect(route('password.confirm'));

        $passwordless = $this->signIn(User::factory()->create(['password' => null]));
        $this->post(route('settings.security.email.store'), ['email' => 'other@example.com'])
            ->assertRedirect(route('settings.security'))
            ->assertSessionHasErrors('email');

        Mail::assertNothingOutgoing();
        $this->assertSame(0, EmailChange::query()->count());
        $this->assertNotSame('other@example.com', $passwordless->refresh()->email);
    }

    public function test_asking_mails_a_link_to_the_new_address_and_stores_only_its_hash(): void
    {
        $user = $this->signInFresh();

        $url = $this->requestChange('  New@Example.com ');

        $change = EmailChange::query()->sole();
        $this->assertSame($user->id, $change->user_id);
        $this->assertSame('new@example.com', $change->email);
        $token = basename(parse_url($url, PHP_URL_PATH));
        $this->assertSame(hash('sha256', $token), $change->token);
        Mail::assertQueuedCount(1);
        $this->assertSame('old@example.com', $user->refresh()->email);

        $this->get(route('settings.security'))->assertSee('Waiting for you to confirm');
    }

    public function test_an_address_already_in_use_answers_the_same_and_sends_nothing(): void
    {
        User::factory()->create(['email' => 'Taken@Example.com']);
        Invitation::issue('invited@example.com');
        config(['finuoso.alerts.honey_emails' => ['honey@example.com']]);
        $this->signInFresh();

        foreach (['taken@example.com', 'invited@example.com', 'honey@example.com'] as $address) {
            $this->post(route('settings.security.email.store'), ['email' => $address])
                ->assertRedirect(route('settings.security'))
                ->assertSessionHas('status', EmailChangeController::SENT)
                ->assertSessionHasNoErrors();
        }

        Mail::assertNothingOutgoing();
        $this->assertSame(0, EmailChange::query()->count());
    }

    public function test_the_current_address_or_a_malformed_one_is_refused(): void
    {
        $this->signInFresh();

        $this->post(route('settings.security.email.store'), ['email' => 'OLD@example.com'])
            ->assertSessionHasErrorsIn('updateEmail', ['email']);
        $this->post(route('settings.security.email.store'), ['email' => 'not an address'])
            ->assertSessionHasErrorsIn('updateEmail', ['email']);

        Mail::assertNothingOutgoing();
    }

    public function test_opening_the_link_asks_and_writes_nothing(): void
    {
        $user = $this->signInFresh();
        $url = $this->requestChange();

        $this->get($url)->assertOk()
            ->assertSee('Confirm your new email address')
            ->assertSee('new@example.com');

        $this->assertSame('old@example.com', $user->refresh()->email);
        $this->assertSame(1, EmailChange::query()->count());
    }

    public function test_confirming_moves_the_account_and_tells_the_old_address(): void
    {
        $user = $this->signInFresh();
        $user->forceFill(['email_verified_at' => null])->save();
        DB::table('password_reset_tokens')->insert(['email' => 'old@example.com', 'token' => 'x', 'created_at' => now()]);
        $url = $this->requestChange();

        $this->put($url)->assertRedirect(route('settings.security'))
            ->assertSessionHas('status', 'Your email address is now new@example.com.');

        $user->refresh();
        $this->assertSame('new@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'old@example.com')->count());
        $this->assertSame(0, EmailChange::query()->count());
        Mail::assertQueued(EmailChangedNotice::class, fn (EmailChangedNotice $mail) => $mail->hasTo('old@example.com')
            && $mail->maskedEmail === 'ne***@example.com');

        $messages = collect(preg_split('/\R/', trim(File::get($this->authLog))))
            ->map(fn (string $line) => preg_match('/\w+\.(\w+): ([^{]+) \{/', $line, $m) ? $m[1].' '.trim($m[2]) : $line)
            ->all();
        $this->assertSame(['INFO Email change requested', 'INFO Email changed'], $messages);
        $this->assertStringContainsString('"previous_email":"old@example.com"', File::get($this->authLog));

        // The link is spent.
        $this->put($url)->assertSessionHasErrorsIn('updateEmail', ['email']);
    }

    public function test_the_new_address_signs_in_and_the_old_one_does_not(): void
    {
        $this->signInFresh();
        $this->put($this->requestChange())->assertRedirect();
        $this->post('/logout');

        $this->post('/login', ['email' => 'old@example.com', 'password' => 'password']);
        $this->assertGuest();
        $this->post('/login', ['email' => 'new@example.com', 'password' => 'password']);
        $this->assertAuthenticated();
    }

    public function test_another_account_cannot_use_the_link(): void
    {
        $owner = $this->signInFresh();
        $url = $this->requestChange();

        $stranger = $this->signIn(User::factory()->create(['email' => 'stranger@example.com']));
        $this->get($url)->assertRedirect(route('settings.security'));
        $this->put($url)->assertRedirect(route('settings.security'))->assertSessionHasErrorsIn('updateEmail', ['email']);

        $this->assertSame('old@example.com', $owner->refresh()->email);
        $this->assertSame('stranger@example.com', $stranger->refresh()->email);
    }

    public function test_an_expired_or_unknown_link_changes_nothing(): void
    {
        $user = $this->signInFresh();
        $url = $this->requestChange();

        $this->put(route('settings.security.email.update', 'not-a-token'))->assertSessionHasErrorsIn('updateEmail', ['email']);

        $this->travel(EmailChange::LIFETIME_HOURS + 1)->hours();
        $this->put($url)->assertSessionHasErrorsIn('updateEmail', ['email']);

        $this->assertSame('old@example.com', $user->refresh()->email);
    }

    public function test_an_address_taken_after_the_link_went_out_is_refused(): void
    {
        $user = $this->signInFresh();
        $url = $this->requestChange();
        User::factory()->create(['email' => 'new@example.com']);

        $this->put($url)->assertRedirect(route('settings.security'))->assertSessionHasErrorsIn('updateEmail', ['email']);

        $this->assertSame('old@example.com', $user->refresh()->email);
        $this->assertSame(0, EmailChange::query()->count());
        Mail::assertNotQueued(EmailChangedNotice::class);
    }

    public function test_asking_again_replaces_the_pending_change_and_cancel_removes_it(): void
    {
        $user = $this->signInFresh();
        $first = $this->requestChange('first@example.com');
        $this->requestChange('second@example.com');

        $this->assertSame(['second@example.com'], EmailChange::query()->pluck('email')->all());
        $this->put($first)->assertSessionHasErrorsIn('updateEmail', ['email']);

        $this->delete(route('settings.security.email.destroy'))->assertRedirect(route('settings.security'));
        $this->assertSame(0, EmailChange::query()->count());
        $this->assertSame('old@example.com', $user->refresh()->email);
    }

    public function test_the_mask_keeps_the_domain_and_a_little_of_the_name(): void
    {
        $this->assertSame('ne***@example.com', EmailChanger::mask('newname@example.com'));
        $this->assertSame('a***@example.com', EmailChanger::mask('ab@example.com'));
        $this->assertSame('a***@example.com', EmailChanger::mask('a@example.com'));
    }
}
