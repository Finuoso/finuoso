<?php

namespace Tests\Feature;

use App\Enums\EmailList;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The link at the foot of every email a user can stop: the unsubscribe rule in
 * docs/architecture.md. Opening it asks, posting it writes, and it touches only
 * its own list's column.
 */
class EmailUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    /** The link as a request path, the way a mail client would open it. */
    private function link(User $user, EmailList $list): string
    {
        return parse_url($list->unsubscribeUrl($user), PHP_URL_PATH).'?'.parse_url($list->unsubscribeUrl($user), PHP_URL_QUERY);
    }

    public function test_opening_the_link_asks_and_writes_nothing(): void
    {
        $user = User::factory()->create();

        $this->get($this->link($user, EmailList::Release))
            ->assertOk()
            ->assertSee('Stop emailing you release notes?')
            ->assertSee('Unsubscribe');

        // A mail scanner that follows the link must not have unsubscribed anyone.
        $this->assertFalse(UserSetting::query()->where('user_id', $user->id)->exists());
        $this->assertTrue($user->fresh()->settings->release_emails);
    }

    public function test_posting_turns_off_that_list_alone_and_creates_the_row(): void
    {
        $user = User::factory()->create();

        $this->post($this->link($user, EmailList::Digest))
            ->assertOk()
            ->assertSee("You're unsubscribed", false)
            ->assertSee('Resubscribe');

        $settings = $user->fresh()->settings;
        $this->assertTrue($settings->exists);
        $this->assertFalse($settings->digest_emails);
        $this->assertTrue($settings->release_emails);
        $this->assertTrue($settings->bank_emails);
    }

    public function test_it_leaves_the_rest_of_an_existing_row_alone(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        UserSetting::query()->create(['landing_page' => 'budget', 'release_emails' => true, 'bank_emails' => false]);
        auth()->logout();

        $this->post($this->link($user, EmailList::Release))->assertOk();

        $settings = $user->fresh()->settings;
        $this->assertFalse($settings->release_emails);
        $this->assertFalse($settings->bank_emails);
        $this->assertTrue($settings->digest_emails);
        $this->assertSame('budget', $settings->landing_page);
    }

    public function test_resubscribe_undoes_it(): void
    {
        $user = User::factory()->create();
        $this->post($this->link($user, EmailList::Bank))->assertOk();

        $this->get($this->link($user, EmailList::Bank))->assertOk()->assertSee('Already unsubscribed');
        $this->post($this->link($user, EmailList::Bank), ['resubscribe' => '1'])
            ->assertOk()
            ->assertSee("You're subscribed again", false);

        $this->assertTrue($user->fresh()->settings->bank_emails);
    }

    /** A mail client's own Unsubscribe button (RFC 8058) posts with no session and no token. */
    public function test_the_one_click_post_works_and_is_not_held_to_a_csrf_token(): void
    {
        $user = User::factory()->create();

        $this->post($this->link($user, EmailList::Release), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertFalse($user->fresh()->settings->release_emails);

        // The forgery check stands down under tests (ErrorPagesTest's csp-report
        // test says why), so this reads the exclusion itself.
        $this->assertContains('email/unsubscribe/*', $this->app->make(PreventRequestForgery::class)->getExcludedPaths());
    }

    public function test_a_tampered_link_is_refused_with_a_page(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $link = $this->link($user, EmailList::Release);

        // Another user's id, another list, or no signature at all.
        foreach ([
            str_replace("/{$user->id}/", "/{$other->id}/", $link),
            str_replace('/release?', '/digest?', $link),
            strtok($link, '?'),
        ] as $forged) {
            $this->get($forged)->assertForbidden()->assertSee("This link doesn't work", false);
            $this->post($forged)->assertForbidden();
        }

        $this->assertTrue($user->fresh()->settings->release_emails);
        $this->assertTrue($other->fresh()->settings->release_emails);
        $this->assertTrue($user->fresh()->settings->digest_emails);
    }

    public function test_a_link_for_a_deleted_account_is_refused(): void
    {
        $user = User::factory()->create();
        $link = $this->link($user, EmailList::Release);
        $user->delete();

        $this->post($link)->assertForbidden();
    }

    public function test_an_unknown_list_is_not_found(): void
    {
        $user = User::factory()->create();

        $this->get("/email/unsubscribe/{$user->id}/marketing")->assertNotFound();
    }
}
