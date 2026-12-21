<?php

namespace Tests\Feature;

use App\Enums\EmailList;
use App\Mail\ReleaseNotesMail;
use App\Models\ReleaseAnnouncement;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReleaseAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A version the changelog fixture below owns, chosen so these tests never
     * depend on what config/finuoso.php currently ships — the whole point of
     * SettingsTest reading the config rather than naming a version.
     */
    private const VERSION = '9.9.9';

    private function announcing(bool $on = true): void
    {
        config([
            'finuoso.release_notes.announce' => $on,
            'finuoso.about.version' => self::VERSION,
            'finuoso.about.changelog' => [
                ['version' => self::VERSION, 'notes' => ['Note one', 'Note two']],
                ['version' => '9.9.8', 'notes' => ['An older note']],
            ],
        ]);
    }

    public function test_it_queues_one_email_per_user_and_records_the_version(): void
    {
        Mail::fake();
        $this->announcing();
        User::factory()->count(3)->create();

        $this->artisan('finuoso:announce-release')->assertSuccessful();

        Mail::assertQueuedCount(3);
        Mail::assertQueued(ReleaseNotesMail::class, fn ($mail) => $mail->version === self::VERSION
            && $mail->notes === ['Note one', 'Note two']);
        $first = User::query()->orderBy('id')->first();
        Mail::assertQueued(ReleaseNotesMail::class, fn ($mail) => $mail->hasTo($first->email)
            && $mail->unsubscribeUrl === EmailList::Release->unsubscribeUrl($first));

        $row = ReleaseAnnouncement::query()->where('version', self::VERSION)->sole();
        $this->assertSame(2, $row->notes_count);
        $this->assertSame(3, $row->recipients);
        $this->assertNotNull($row->announced_at);
    }

    public function test_a_second_run_sends_nothing(): void
    {
        $this->announcing();
        User::factory()->count(2)->create();

        $this->artisan('finuoso:announce-release')->assertSuccessful();

        Mail::fake();
        $this->artisan('finuoso:announce-release')->assertSuccessful();

        Mail::assertNothingOutgoing();
        $this->assertSame(1, ReleaseAnnouncement::query()->where('version', self::VERSION)->count());
    }

    public function test_force_sends_again_without_duplicating_the_row(): void
    {
        $this->announcing();
        User::factory()->count(2)->create();
        $this->artisan('finuoso:announce-release')->assertSuccessful();

        Mail::fake();
        $this->artisan('finuoso:announce-release', ['--force' => true])->assertSuccessful();

        Mail::assertQueuedCount(2);
        $this->assertSame(1, ReleaseAnnouncement::query()->where('version', self::VERSION)->count());
    }

    public function test_a_user_who_opted_out_is_skipped_and_one_with_no_settings_row_is_not(): void
    {
        Mail::fake();
        $this->announcing();

        $optedOut = User::factory()->create();
        UserSetting::query()->forceCreate(['user_id' => $optedOut->id, 'release_emails' => false]);

        // No settings row at all — the withDefault() case, which is opt-in.
        $included = User::factory()->create();

        $this->artisan('finuoso:announce-release')->assertSuccessful();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ReleaseNotesMail::class, fn ($mail) => $mail->hasTo($included->email));
        Mail::assertNotQueued(ReleaseNotesMail::class, fn ($mail) => $mail->hasTo($optedOut->email));

        $this->assertSame(1, ReleaseAnnouncement::query()->where('version', self::VERSION)->sole()->recipients);
    }

    public function test_a_honey_account_is_never_mailed(): void
    {
        Mail::fake();
        $this->announcing();
        // Stored lowercase, as EmailChanger and the honey command both store it;
        // the config value is lowercased by config/finuoso.php.
        config(['finuoso.alerts.honey_emails' => ['morgan.reyes@example.test']]);

        $honey = User::factory()->create(['email' => 'morgan.reyes@example.test']);
        $included = User::factory()->create();

        $this->artisan('finuoso:announce-release')->assertSuccessful();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ReleaseNotesMail::class, fn ($mail) => $mail->hasTo($included->email));
        Mail::assertNotQueued(ReleaseNotesMail::class, fn ($mail) => $mail->hasTo($honey->email));
        $this->assertSame(1, ReleaseAnnouncement::query()->where('version', self::VERSION)->sole()->recipients);
    }

    public function test_the_gate_being_off_sends_nothing_and_records_nothing(): void
    {
        Mail::fake();
        $this->announcing(false);
        User::factory()->create();

        $this->artisan('finuoso:announce-release')
            ->expectsOutputToContain('ANNOUNCE_RELEASES is off')
            ->assertSuccessful();

        Mail::assertNothingOutgoing();
        // Recording here would mean turning the gate on later never sends this version.
        $this->assertFalse(ReleaseAnnouncement::query()->where('version', self::VERSION)->exists());
    }

    public function test_dry_run_sends_nothing_and_records_nothing(): void
    {
        Mail::fake();
        $this->announcing();
        User::factory()->count(2)->create();

        $this->artisan('finuoso:announce-release', ['--dry-run' => true])
            ->expectsOutputToContain('would queue 2 emails')
            ->assertSuccessful();

        Mail::assertNothingOutgoing();
        $this->assertFalse(ReleaseAnnouncement::query()->where('version', self::VERSION)->exists());
    }

    public function test_a_version_with_no_changelog_entry_is_not_a_failure(): void
    {
        Mail::fake();
        $this->announcing();
        // What a sha-<short> build deployed between releases looks like.
        config(['finuoso.about.version' => '9.9.7-dev']);
        User::factory()->create();

        $this->artisan('finuoso:announce-release')
            ->expectsOutputToContain('nothing to announce')
            ->assertSuccessful();

        Mail::assertNothingOutgoing();
        $this->assertFalse(ReleaseAnnouncement::query()->where('version', '9.9.7-dev')->exists());
    }

    public function test_the_backfill_marks_every_shipped_version_but_not_the_current_one(): void
    {
        // RefreshDatabase has already run the create migration against the real
        // config, so this asserts what a production upgrade would actually record.
        $current = config('finuoso.about.version');
        $shipped = collect(config('finuoso.about.changelog'))->pluck('version');

        // A release commit's version has its entry; between releases the version is
        // the next one with -dev on it (config/finuoso.php's version rule) and has none.
        if (str_contains($current, '-')) {
            $this->assertFalse($shipped->contains($current), 'an unreleased -dev version has no changelog entry');
        } else {
            $this->assertTrue($shipped->contains($current), 'the shipped changelog should describe the shipped version');
        }
        $this->assertFalse(ReleaseAnnouncement::query()->where('version', $current)->exists());

        foreach ($shipped->reject(fn ($version) => $version === $current) as $version) {
            $row = ReleaseAnnouncement::query()->where('version', $version)->sole();
            $this->assertNull($row->announced_at, "{$version} was backfilled, not emailed");
        }
    }

    public function test_the_mailable_renders_the_version_and_its_notes(): void
    {
        $mail = new ReleaseNotesMail('0.1.4', ['Something changed'], 'https://finuoso.test/email/unsubscribe/7/release?signature=abc');

        $mail->assertHasSubject("What's new in Finuoso 0.1.4");
        // The subject names the app for the inbox list; the heading, read once the mail is open, does not.
        $mail->assertSeeInHtml("What's new in 0.1.4", false);
        $mail->assertDontSeeInHtml("What's new in Finuoso", false);
        $mail->assertSeeInHtml('Something changed');
        $mail->assertSeeInOrderInHtml(['Click here to unsubscribe', 'Change your preferences under', 'Settings → General'], false);
        // The CSS inliner gives the strong its own style attribute, so its tags are matched by their names.
        $mail->assertSeeInOrderInHtml(['Don\'t want these? <strong', 'Click here to unsubscribe</a>.</strong>'], false);
        // No sign-off: the opt-out is the last thing in the body, nothing after it but the footer.
        $mail->assertDontSeeInHtml('Thanks,', false);
        $mail->assertDontSeeInText('Thanks,');
        $mail->assertSeeInText('Unsubscribe: https://finuoso.test/email/unsubscribe/7/release?signature=abc');
        $this->assertSame([
            'List-Unsubscribe' => '<https://finuoso.test/email/unsubscribe/7/release?signature=abc>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ], $mail->headers()->text);
    }
}
