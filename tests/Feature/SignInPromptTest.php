<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Models\UserPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sign-in prompt framework end to end, through the welcome prompt: a real
 * form sign-in (so the Login listener runs), the first page that renders, and
 * the answer endpoint. See docs/prompt-rules.md.
 */
class SignInPromptTest extends TestCase
{
    use RefreshDatabase;

    /** The welcome prompt's title for an account with no categories yet. */
    private const WELCOME = 'Your setup is still waiting';

    protected function setUp(): void
    {
        parent::setUp();

        config(['finuoso.prompts.enabled' => true]);
    }

    private function signInThroughTheForm(User $user): void
    {
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    }

    private function signOut(): void
    {
        $this->post('/logout');
    }

    public function test_an_unfinished_setup_is_offered_on_the_first_page_after_signing_in_and_no_other(): void
    {
        $user = User::factory()->create();

        $this->signInThroughTheForm($user);

        $this->get(route('dashboard'))->assertOk()->assertSee(self::WELCOME)->assertSee('data-prompt="welcome"', false);
        $this->get(route('dashboard'))->assertOk()->assertDontSee(self::WELCOME);

        $row = UserPrompt::query()->where('user_id', $user->id)->sole();
        $this->assertSame('welcome', $row->key);
        $this->assertSame('', $row->occurrence);
        $this->assertSame(1, $row->shown_count);
        $this->assertNull($row->answer);
    }

    public function test_an_unfinished_setup_offers_not_now_and_a_started_account_offers_dismiss(): void
    {
        $user = User::factory()->create();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))
            ->assertSeeInOrder(['Start setup', 'data-prompt-action="later">Not now'], false)
            ->assertDontSee('data-prompt-action="dismiss"', false);
        $this->signOut();

        Category::factory()->for($user)->create();
        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))
            ->assertSeeInOrder(['New here?', 'Read Getting started', 'data-prompt-action="dismiss">Dismiss'], false)
            ->assertDontSee('data-prompt-action="later"', false);
    }

    public function test_nothing_is_shown_or_answerable_while_the_feature_is_off(): void
    {
        config(['finuoso.prompts.enabled' => false]);
        $user = User::factory()->create();

        $this->signInThroughTheForm($user);

        $this->get(route('dashboard'))->assertOk()->assertDontSee(self::WELCOME);
        $this->putJson('/prompts/welcome', ['action' => 'dismiss'])->assertNotFound();
        $this->assertSame(0, UserPrompt::query()->count());
    }

    public function test_signing_in_by_other_means_than_a_sign_in_shows_nothing(): void
    {
        // actingAs fires no Login: being authenticated is not the occasion.
        $this->signIn();

        $this->get(route('dashboard'))->assertOk()->assertDontSee(self::WELCOME);
    }

    public function test_an_account_older_than_the_window_is_not_welcomed(): void
    {
        $user = User::factory()->create(['created_at' => now()->subDays(config('finuoso.prompts.welcome_days') + 1)]);

        $this->signInThroughTheForm($user);

        $this->get(route('dashboard'))->assertOk()->assertDontSee(self::WELCOME);
    }

    public function test_an_ignored_prompt_returns_at_the_next_sign_in(): void
    {
        $user = User::factory()->create();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertSee(self::WELCOME);
        $this->signOut();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertSee(self::WELCOME);

        $this->assertSame(2, UserPrompt::query()->sole()->shown_count);
    }

    public function test_a_dismissed_prompt_never_returns(): void
    {
        $user = User::factory()->create();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'));
        $this->putJson('/prompts/welcome', ['action' => 'dismiss'])->assertOk()->assertJson(['answer' => 'dismissed']);
        $this->signOut();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertDontSee(self::WELCOME);
    }

    public function test_following_the_link_counts_as_an_answer(): void
    {
        $user = User::factory()->create();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'));
        $this->putJson('/prompts/welcome', ['action' => 'acted'])->assertOk()->assertJson(['answer' => 'acted']);
        $this->signOut();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertDontSee(self::WELCOME);
    }

    public function test_remind_me_later_holds_the_prompt_back_until_its_date(): void
    {
        $user = User::factory()->create();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'));
        $this->putJson('/prompts/welcome', ['action' => 'later'])->assertOk()->assertJson(['answer' => null]);
        $this->signOut();

        $this->travel(config('finuoso.prompts.remind_days') - 1)->days();
        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertDontSee(self::WELCOME);
        $this->signOut();

        $this->travel(2)->days();
        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertSee(self::WELCOME);
    }

    public function test_the_answer_endpoint_validates_its_input(): void
    {
        $this->signIn();

        $this->putJson('/prompts/no-such-prompt', ['action' => 'dismiss'])->assertNotFound();
        $this->putJson('/prompts/welcome', ['action' => 'snooze'])->assertUnprocessable();
    }

    public function test_an_answer_with_nothing_due_records_nothing(): void
    {
        $this->signIn(User::factory()->create(['created_at' => now()->subYear()]));

        $this->putJson('/prompts/welcome', ['action' => 'dismiss'])->assertOk()->assertJson(['answer' => null]);
        $this->assertSame(0, UserPrompt::query()->count());
    }

    private function track(User $user, int $year, int $month): void
    {
        $category = Category::factory()->for($user)->create();
        TrackingEntry::factory()->for($user)->create([
            'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => 120,
        ]);
    }

    public function test_a_tracked_month_that_has_closed_is_offered_as_a_walk_through_once(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 4));
        $user = User::factory()->create(['created_at' => now()->subYear()]);
        $this->track($user, 2026, 10);

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('October is tracked. Review it?')
            ->assertSee(route('reports.budget.walkthrough', ['year' => 2026, 'month' => 10]), false);
        $this->putJson('/prompts/month-review', ['action' => 'acted'])->assertOk();
        $this->signOut();

        $this->signInThroughTheForm($user);
        $this->get(route('dashboard'))->assertDontSee('October is tracked');

        $this->assertSame('2026-10', UserPrompt::query()->where('key', 'month-review')->sole()->occurrence);
    }

    public function test_an_untracked_month_is_not_offered_and_a_new_account_is_welcomed_first(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 4));
        $old = User::factory()->create(['created_at' => now()->subYear()]);
        $this->track($old, 2026, 9);

        $this->signInThroughTheForm($old);
        $this->get(route('dashboard'))->assertDontSee('is tracked. Review it?');
        $this->signOut();

        $new = User::factory()->create();
        $this->track($new, 2026, 10);

        $this->signInThroughTheForm($new);
        $this->get(route('dashboard'))->assertSee('New here?')->assertDontSee('October is tracked');
    }
}
