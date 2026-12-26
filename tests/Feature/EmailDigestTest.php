<?php

namespace Tests\Feature;

use App\Enums\EmailList;
use App\Mail\DigestMail;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Models\UserNudge;
use App\Models\UserPrompt;
use App\Models\UserSetting;
use App\Services\GuidanceEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The email digest: finuoso:send-digest gathering what guidance and the
 * sign-in prompts would say to a reader who has gone quiet. See the email
 * section of docs/prompt-rules.md.
 *
 * Two real sources stand in for the rest: `track-last-month` (guidance, a
 * monthly rule that lists Email) and `month-review` (a prompt that lists it).
 */
class EmailDigestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // June: plan-next-year (which also lists Email) is still dormant, so
        // each test hears only the source it sets up.

        $this->travelTo(Carbon::create(2026, 6, 9, 12));
        config(['finuoso.digest.enabled' => true, 'finuoso.prompts.enabled' => true]);
        Mail::fake();
    }

    /** An account a year old whose last sign-in was a fortnight ago. */
    private function quietUser(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['created_at' => now()->subYear(), 'last_sign_in_at' => now()->subDays(30)]);
    }

    /** A user with a category and nothing tracked for May: track-last-month speaks. */
    private function untracked(User $user): void
    {
        Category::factory()->for($user)->create();
    }

    /** A user with May tracked: month-review is due. */
    private function tracked(User $user): void
    {
        $category = Category::factory()->for($user)->create();
        TrackingEntry::factory()->for($user)->create(['category_id' => $category->id, 'year' => 2026, 'month' => 5, 'amount' => 90]);
    }

    private function send(array $options = []): void
    {
        $this->artisan('finuoso:send-digest', $options)->assertSuccessful();
        app(GuidanceEvaluator::class)->forget();
    }

    private function sentTo(User $user): ?DigestMail
    {
        return Mail::queued(DigestMail::class, fn (DigestMail $mail) => $mail->hasTo($user->email))->first();
    }

    public function test_a_quiet_reader_is_mailed_what_guidance_and_prompts_would_say_once(): void
    {
        $guided = $this->quietUser();
        $this->untracked($guided);
        $prompted = $this->quietUser();
        $this->tracked($prompted);

        $this->send();

        $this->assertSame(['Track your May 2026 spending'], array_column($this->sentTo($guided)->items, 'title'));
        $this->assertSame(['May is tracked. Review it?'], array_column($this->sentTo($prompted)->items, 'title'));
        $mail = $this->sentTo($prompted);
        $this->assertSame('May is tracked. Review it?', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('Walk through May', $html);
        $this->assertStringContainsString(e(route('reports.budget.walkthrough', ['year' => 2026, 'month' => 5])), $html);
        $this->assertStringContainsString(route('settings.general'), $html);
        $this->assertSame(EmailList::Digest->unsubscribeUrl($prompted), $mail->unsubscribeUrl);
        $this->assertStringContainsString(e($mail->unsubscribeUrl), $html);
        $this->assertNotNull(UserNudge::query()->where('user_id', $guided->id)->where('key', 'track-last-month')->value('emailed_at'));
        $this->assertNotNull(UserPrompt::query()->where('user_id', $prompted->id)->where('key', 'month-review')->value('emailed_at'));

        // The next week has nothing new to say.
        Mail::fake();
        $this->travel(7)->days();
        $this->send();
        Mail::assertNothingQueued();
    }

    public function test_using_the_app_counts_as_being_here_and_an_assistant_does_not(): void
    {
        $phone = $this->quietUser();
        $this->untracked($phone);
        $this->apiToken($phone);
        // Signed in to the app once, and not opened it for longer than the quiet span.
        $lapsed = $this->quietUser();
        $this->untracked($lapsed);
        $this->travel(-23)->days();
        $this->apiToken($lapsed);
        $this->travelTo(Carbon::create(2026, 6, 9, 12));
        // An assistant refreshes on its own, so it says nothing about its owner.
        $assisted = $this->quietUser();
        $this->untracked($assisted);
        $this->mcpToken($assisted);

        $this->send();

        $this->assertNull($this->sentTo($phone));
        $this->assertNotNull($this->sentTo($lapsed));
        $this->assertNotNull($this->sentTo($assisted));
    }

    public function test_a_monthly_rule_is_mailed_again_in_its_next_period(): void
    {
        $user = $this->quietUser();
        $this->untracked($user);
        $this->send();

        Mail::fake();
        $this->travelTo(Carbon::create(2026, 7, 7, 12));
        $this->send();

        $this->assertSame(['Track your June 2026 spending'], array_column($this->sentTo($user)->items, 'title'));
    }

    public function test_someone_signing_in_opted_out_suspended_or_new_is_not_mailed(): void
    {
        $recent = $this->quietUser(['last_sign_in_at' => now()->subDays(21)]);
        $optedOut = $this->quietUser();
        UserSetting::query()->forceCreate(['user_id' => $optedOut->id, 'digest_emails' => false]);
        $suspended = $this->quietUser(['suspended_at' => now()]);
        $new = User::factory()->create(['last_sign_in_at' => null]);
        foreach ([$recent, $optedOut, $suspended, $new] as $user) {
            $this->untracked($user);
        }

        $this->send();

        Mail::assertNothingQueued();
        $this->assertSame(0, UserNudge::query()->whereNotNull('emailed_at')->count());
    }

    public function test_a_dismissed_nudge_and_guidance_turned_off_are_not_mailed(): void
    {
        $dismissed = $this->quietUser();
        $this->untracked($dismissed);
        UserNudge::query()->forceCreate(['user_id' => $dismissed->id, 'key' => 'track-last-month', 'state' => UserNudge::STATE_DISMISSED]);

        $off = $this->quietUser();
        $this->untracked($off);
        UserSetting::query()->forceCreate(['user_id' => $off->id, 'view_preferences' => ['guidance.enabled' => false]]);

        $this->send();

        Mail::assertNothingQueued();
    }

    public function test_the_gate_off_and_a_dry_run_compose_or_record_nothing(): void
    {
        $user = $this->quietUser();
        $this->untracked($user);

        config(['finuoso.digest.enabled' => false]);
        $this->artisan('finuoso:send-digest')->expectsOutputToContain('FINUOSO_DIGEST_ENABLED is off')->assertSuccessful();
        // The gate off never evaluates guidance, so not even a showing is stamped.
        $this->assertSame(0, UserNudge::query()->count());

        $this->artisan('finuoso:send-digest', ['--dry-run' => true])->expectsOutputToContain('would queue 1 digest of 1 quiet account')->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(0, UserNudge::query()->whereNotNull('emailed_at')->count());
    }

    public function test_a_mailed_prompt_still_shows_at_the_next_sign_in(): void
    {
        $user = $this->quietUser();
        $this->tracked($user);
        $this->send();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
        $this->get(route('dashboard'))->assertSee('May is tracked. Review it?');
    }

    public function test_a_web_sign_in_stamps_the_last_sign_in(): void
    {
        $user = $this->quietUser();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

        $this->assertTrue($user->fresh()->last_sign_in_at->isSameMinute(now()));
    }

    public function test_the_opt_out_is_offered_and_saved_only_while_the_digest_is_on(): void
    {
        $user = $this->signIn();

        $this->get(route('settings.general'))->assertSee('id="digest_emails"', false);
        $this->putJson(route('settings.general.update'), [
            'landing_page' => 'dashboard', 'accounts_enabled' => true, 'cash_flow_terms' => 'cash_in_out', 'digest_emails' => false,
        ])->assertOk()->assertJson(['digest_emails' => false]);
        $this->assertFalse($user->fresh()->settings->digest_emails);

        config(['finuoso.digest.enabled' => false]);
        $this->get(route('settings.general'))->assertDontSee('id="digest_emails"', false);
    }
}
