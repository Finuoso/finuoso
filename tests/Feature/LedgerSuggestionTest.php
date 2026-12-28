<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\BankSync\SuggestionReview;
use App\Enums\BankConnectionStatus;
use App\Enums\RuleMatchField;
use App\Enums\TransactionSource;
use App\Guidance\Rules\LedgerReviewOverdueRule;
use App\Import\ImportCategoryResolver;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\DismissedSuggestion;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\User;
use App\Support\MerchantSuggestion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The suggestion-review rule in docs/bank-sync-rules.md: what a sync guessed
 * for a ledger's uncategorized rows is one banner and a review a merchant at a
 * time — never a button on the row — and each group is used, left, or refused
 * for good. Nothing is applied by offering it, and a rule is only ever written
 * behind its own tick.
 */
class LedgerSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private BankConnection $connection;

    private Account $ledger;

    private RemoteAccount $remote;

    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);

        $this->fake = new FakeBankProvider;
        $this->fake->account('ACT-1', 'Everyday Checking');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));

        $this->user = $this->signIn();
        $this->connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $this->connection->credentials = ['token' => 'tok'];
        $this->connection->forceFill(['user_id' => $this->user->id])->save();
        $this->remote = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id,
            'external_id' => 'ACT-1', 'name' => 'Everyday Checking',
        ]);
        $this->ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $this->groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
    }

    /**
     * The user has filed Corner Grocer under Groceries once by hand; a sync then
     * brings two more visits to two of its stores and one payee nobody knows.
     * The history tier suggests Groceries for the pair and nothing for the third.
     */
    private function syncTwoGrocerVisits(): void
    {
        $this->ledger->transactions()->create([
            'date' => '2026-02-01', 'payee' => 'Corner Grocer', 'amount' => -20.00,
            'source' => TransactionSource::Manual, 'category_id' => $this->groceries->id,
        ]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -42.50, 'CORNER GROCER #101');
        $this->fake->posted('T2', 'ACT-1', '2026-03-14', -18.25, 'CORNER GROCER #202');
        $this->fake->posted('T3', 'ACT-1', '2026-03-15', -9.00, 'Zzyzx Unknowable Payee');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);
    }

    private function token(): string
    {
        return app(SuggestionReview::class)->groups($this->ledger)->sole()->token;
    }

    private function ledgerUrl(): string
    {
        return "/accounts/{$this->ledger->id}/ledger";
    }

    public function test_a_sync_records_which_tier_made_its_suggestion(): void
    {
        $this->syncTwoGrocerVisits();

        $row = RemoteTransaction::query()->where('external_id', 'T1')->firstOrFail();
        $this->assertSame($this->groceries->id, (int) $row->suggested_category_id);
        $this->assertSame(MerchantSuggestion::VIA_HISTORY, $row->suggested_via);
        $this->assertNull(RemoteTransaction::query()->where('external_id', 'T3')->value('suggested_via'));
    }

    public function test_the_ledger_offers_its_suggestions_as_one_banner_and_a_review_by_merchant(): void
    {
        $this->syncTwoGrocerVisits();

        $page = $this->get($this->ledgerUrl())->assertOk();

        $page->assertSee('a category suggestion for')
            ->assertSee('2 transactions')
            ->assertSee('Review suggestions')
            // One line for both stores, with why and the rule it could become.
            ->assertSee('You have filed this payee here before')
            ->assertSee('From now on, file any payee containing')
            // And nothing on the rows themselves.
            ->assertDontSee('suggest-category', false);
        $html = $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-suggestion-group>'));
        $this->assertMatchesRegularExpression('/<form[^>]*\bdata-modal-form\b[^>]*id="suggestionsForm"/', $html);

        // The banner speaks for the whole ledger, so a filter that hides the
        // rows does not hide it.
        $this->get($this->ledgerUrl().'?q=nothing-matches-this')->assertSee('Review suggestions');

        // Nothing was applied by offering it.
        $this->assertSame(3, $this->ledger->transactions()->needsCategory()->count());
    }

    public function test_a_banks_category_is_matched_by_meaning_and_a_card_payment_is_left_alone(): void
    {
        foreach (['Taxes', 'Credit Cards', 'Transfer to Savings', 'Dining Out'] as $name) {
            Category::factory()->for($this->user)->create(['name' => $name]);
        }
        $rides = Category::factory()->for($this->user)->create(['name' => 'Transportation']);
        $this->fake->posted('U', 'ACT-1', '2026-03-12', -6.33, 'Zoomride', 'Taxis and ride shares');
        $this->fake->posted('P', 'ACT-1', '2026-03-13', 2078.50, 'AUTOMATIC PAYMENT - THANK', 'Other payment');
        $this->fake->posted('C', 'ACT-1', '2026-03-14', -25.00, 'CREDIT CARD 3333 PAYMENT *//', 'Credit card payment');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);

        // The stored half and the manual run agree: the ride, and nothing else.
        foreach ([false, true] as $scan) {
            $group = app(SuggestionReview::class)->groups($this->ledger, $scan)->sole();
            $this->assertSame(['Zoomride', $rides->id], [$group->payee, $group->category->id]);
            $this->assertSame('Matches the category your bank gave it', $group->reason());
        }
    }

    public function test_a_ledger_with_nothing_suggested_shows_no_banner(): void
    {
        $this->fake->posted('T3', 'ACT-1', '2026-03-15', -9.00, 'Zzyzx Unknowable Payee');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);

        $this->get($this->ledgerUrl())->assertOk()
            ->assertSee('1 needs a category')
            ->assertDontSee('Review suggestion')
            ->assertDontSee('suggestionsModal', false);
    }

    public function test_using_a_suggestion_files_every_row_of_the_group_and_writes_no_rule_unasked(): void
    {
        $this->syncTwoGrocerVisits();

        $this->from($this->ledgerUrl())
            ->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => ['action' => 'use']]])
            ->assertRedirect($this->ledgerUrl())
            ->assertSessionHas('status', 'Categorized 2 transactions.');

        $this->assertSame(
            [$this->groceries->id, $this->groceries->id],
            $this->ledger->transactions()->whereIn('external_id', ['T1', 'T2'])->pluck('category_id')->all(),
        );
        $this->assertSame(1, $this->ledger->transactions()->needsCategory()->count());
        $this->assertSame(0, CategoryRule::query()->count());
        $this->get($this->ledgerUrl())->assertDontSee('Review suggestion');
    }

    public function test_ticking_always_writes_one_rule_that_every_row_of_the_group_matches(): void
    {
        $this->syncTwoGrocerVisits();
        $answer = ['groups' => [$this->token() => ['action' => 'use', 'always' => '1']]];

        $this->post("/accounts/{$this->ledger->id}/suggestions", $answer)
            ->assertSessionHas('status', 'Categorized 2 transactions · added 1 rule.');

        $rule = CategoryRule::query()->sole();
        $this->assertSame(['CORNER GROCER', RuleMatchField::Payee, $this->groceries->id], [$rule->pattern, $rule->match_field, $rule->category_id]);

        // Which is what files the next visit without asking: a rule resolves.
        $next = ImportCategoryResolver::forUser($this->user->id, hasCategoryNames: false)
            ->resolve('CORNER GROCER #303', null, '', -30.0);
        $this->assertSame([$this->groceries->id, 'rule'], [$next['category_id'], $next['resolved_via']]);

        // A second post names a group that is gone, and is inert.
        $this->post("/accounts/{$this->ledger->id}/suggestions", $answer)->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(1, CategoryRule::query()->count());
    }

    /** The bank calls one merchant's rows by different categories, so only some are suggested. */
    private function syncThreeVisitsOneSuggested(): Category
    {
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        $this->fake->posted('D', 'ACT-1', '2026-03-15', -89.40, 'Zparkfun', 'Online marketplaces');
        $this->fake->posted('N', 'ACT-1', '2026-03-10', -89.40, 'Zparkfun', 'Gifts and novelties');
        $this->fake->posted('O', 'ACT-1', '2026-03-05', -89.40, 'ZPARKFUN ELECTRONICS', 'Gifts and novelties');
        $this->fake->posted('X', 'ACT-1', '2026-03-05', -5.00, 'Zzyzx Unknowable Payee');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);

        return $shopping;
    }

    public function test_ticking_always_also_files_the_waiting_rows_the_rule_matches_and_says_how_many(): void
    {
        $shopping = $this->syncThreeVisitsOneSuggested();
        $this->assertSame(1, app(SuggestionReview::class)->groups($this->ledger)->sole()->count);
        $this->get($this->ledgerUrl())->assertSeeText('Also files 2 other uncategorized transactions it matches in this account.');

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => ['action' => 'use', 'always' => '1']]])
            ->assertSessionHas('status', 'Categorized 3 transactions · added 1 rule.');

        $this->assertSame(3, $this->ledger->transactions()->where('category_id', $shopping->id)->count());
        $this->assertNull($this->ledger->transactions()->where('external_id', 'X')->sole()->category_id);
    }

    public function test_without_the_tick_only_the_lines_own_rows_are_filed(): void
    {
        $this->syncThreeVisitsOneSuggested();

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => ['action' => 'use']]])
            ->assertSessionHas('status', 'Categorized 1 transaction.');

        $this->assertSame(3, $this->ledger->transactions()->whereNull('category_id')->count());
    }

    public function test_a_waiting_row_one_of_the_users_rules_matches_is_left_to_that_rule(): void
    {
        $this->syncThreeVisitsOneSuggested();
        CategoryRule::createAppended(['pattern' => 'electronics', 'match_field' => RuleMatchField::Payee, 'category_id' => $this->groceries->id]);

        $this->assertCount(1, app(SuggestionReview::class)->groups($this->ledger)->sole()->waitingIds);
    }

    public function test_punctuation_in_a_merchants_name_reaches_the_line_and_its_rule_whole(): void
    {
        // "trader joe s" is not a substring of "TRADER JOE'S", and a literal
        // search used to cut the line, and the rule ticked from it, at the
        // apostrophe: "TRADER JOE", or "WAL" for WAL-MART.
        $this->ledger->transactions()->create([
            'date' => '2026-02-01', 'payee' => "Trader Joe's", 'amount' => -20.00,
            'source' => TransactionSource::Manual, 'category_id' => $this->groceries->id,
        ]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -42.50, "TRADER JOE'S #552");
        $this->fake->posted('T2', 'ACT-1', '2026-03-14', -18.25, "Trader Joe's #101");
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);

        $group = app(SuggestionReview::class)->groups($this->ledger)->sole();
        $this->assertSame(2, $group->count);
        // Spelled as the newest row writes it; a rule matches case-insensitively.
        $this->assertSame("Trader Joe's", $group->payee);
        $this->assertSame("Trader Joe's", $group->pattern);

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$group->token => ['action' => 'use', 'always' => '1']]]);
        $this->assertSame("Trader Joe's", CategoryRule::query()->sole()->pattern);
    }

    public function test_change_files_the_group_elsewhere_and_records_no_dismissal(): void
    {
        $this->syncTwoGrocerVisits();
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);

        // The picker is empty in the markup and filled in the browser, so the
        // page carries no further copy of the grouped option labels.
        $this->get($this->ledgerUrl())
            ->assertSee('Change category')
            ->assertSee('data-suggested="'.$this->groceries->id.'"', false);

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => [
            'action' => 'use', 'category_id' => (string) $household->id,
        ]]])->assertSessionHas('status', 'Categorized 2 transactions.');

        $this->assertSame(
            [$household->id, $household->id],
            $this->ledger->transactions()->whereIn('external_id', ['T1', 'T2'])->pluck('category_id')->all(),
        );
        // The old guess is not refused for good — the filing outvotes it.
        $this->assertSame(0, DismissedSuggestion::query()->count());
        $this->assertSame(0, CategoryRule::query()->count());
    }

    public function test_change_with_always_writes_the_rule_under_the_chosen_category(): void
    {
        $this->syncTwoGrocerVisits();
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => [
            'action' => 'use', 'always' => '1', 'category_id' => $household->id,
        ]]])->assertSessionHas('status', 'Categorized 2 transactions · added 1 rule.');

        $this->assertSame($household->id, CategoryRule::query()->sole()->category_id);
    }

    public function test_change_to_another_users_category_is_refused(): void
    {
        $this->syncTwoGrocerVisits();
        $theirs = Category::factory()->create();

        $this->postJson("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => [
            'action' => 'use', 'category_id' => $theirs->id,
        ]]])->assertStatus(422);
        $this->assertSame(3, $this->ledger->transactions()->needsCategory()->count());
    }

    /** A rule already files Corner Grocer, so the sync writes both visits categorized. */
    private function syncFiledByRule(): void
    {
        CategoryRule::createAppended(['pattern' => 'CORNER GROCER', 'match_field' => RuleMatchField::Payee, 'category_id' => $this->groceries->id]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -42.50, 'CORNER GROCER #101');
        $this->fake->posted('T2', 'ACT-1', '2026-03-14', -18.25, 'CORNER GROCER #202');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);
    }

    public function test_a_sync_records_which_tier_filed_a_row_and_the_review_shows_it(): void
    {
        $this->syncFiledByRule();

        $this->assertSame(['rule', 'rule'], RemoteTransaction::query()->orderBy('external_id')->pluck('resolved_via')->all());
        $this->assertSame(2, $this->ledger->transactions()->where('category_id', $this->groceries->id)->count());

        $html = $this->get($this->ledgerUrl())->assertOk()
            ->assertSee('automatically since you last looked')
            ->assertSee('Filed by one of your payee rules')
            ->assertSee('Mark as seen')
            ->getContent();
        $this->assertSame(1, substr_count($html, 'data-filed-group>'));
        $this->assertSame(0, substr_count($html, 'data-suggestion-group>'));
    }

    public function test_the_banner_names_suggestions_and_filed_rows_together(): void
    {
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);
        CategoryRule::createAppended(['pattern' => 'HOME DEPOT', 'match_field' => RuleMatchField::Payee, 'category_id' => $household->id]);
        $this->fake->posted('T5', 'ACT-1', '2026-03-16', -88.00, 'HOME DEPOT 4410');
        $this->syncTwoGrocerVisits();

        $page = $this->get($this->ledgerUrl())->assertOk();
        preg_match('/id="suggestionsBanner".*?<button/s', $page->getContent(), $banner);
        $text = preg_replace('/\s+/', ' ', strip_tags($banner[0] ?? ''));

        // Found in the browser: an inline directive glued to a word printed as text.
        $this->assertStringNotContainsString('@', $text);
        $this->assertStringContainsString('suggestion for 2 transactions in this ledger, and filed 1 automatically since you last looked.', $text);
    }

    public function test_saving_the_review_moves_the_checkpoint_and_only_newer_rows_return(): void
    {
        $this->syncFiledByRule();

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['reviewed_through' => now()->toIso8601String()])
            ->assertSessionHas('status', 'Marked as reviewed.');
        $this->assertTrue($this->ledger->fresh()->categories_reviewed_at->equalTo(now()));
        $this->get($this->ledgerUrl())->assertDontSee('id="suggestionsBanner"', false);

        // A later sync files one more visit, and only that one is shown.
        $this->travel(1)->days();
        $this->fake->posted('T4', 'ACT-1', '2026-03-20', -11.00, 'CORNER GROCER #303');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertSame(1, app(SuggestionReview::class)->autoFiled($this->ledger->fresh())->sole()->count);
    }

    public function test_the_checkpoint_never_moves_past_now_or_backwards(): void
    {
        $this->syncFiledByRule();

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['reviewed_through' => now()->addYear()->toIso8601String()]);
        $this->assertTrue($this->ledger->fresh()->categories_reviewed_at->equalTo(now()));

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['reviewed_through' => now()->subMonth()->toIso8601String()])
            ->assertSessionHas('status', 'Nothing changed.');
        $this->assertTrue($this->ledger->fresh()->categories_reviewed_at->equalTo(now()));
    }

    public function test_changing_a_filed_line_moves_only_rows_still_where_it_said(): void
    {
        $this->syncFiledByRule();
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);
        $dining = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $token = app(SuggestionReview::class)->autoFiled($this->ledger)->sole()->token;
        // Moved by hand after the dialog was drawn.
        $this->ledger->transactions()->where('external_id', 'T2')->update(['category_id' => $dining->id]);

        $this->post("/accounts/{$this->ledger->id}/suggestions", [
            'reviewed_through' => now()->toIso8601String(),
            'filed' => [$token => ['category_id' => $household->id]],
        ])->assertSessionHas('status', 'Moved 1 transaction.');

        $this->assertSame(
            ['T1' => $household->id, 'T2' => $dining->id],
            $this->ledger->transactions()->orderBy('external_id')->pluck('category_id', 'external_id')->all(),
        );
    }

    public function test_a_filed_line_cannot_move_rows_to_another_users_category(): void
    {
        $this->syncFiledByRule();
        $token = app(SuggestionReview::class)->autoFiled($this->ledger)->sole()->token;

        $this->postJson("/accounts/{$this->ledger->id}/suggestions", [
            'reviewed_through' => now()->toIso8601String(),
            'filed' => [$token => ['category_id' => Category::factory()->create()->id]],
        ])->assertStatus(422);
        $this->assertNull($this->ledger->fresh()->categories_reviewed_at);
    }

    public function test_the_overdue_nudge_ages_rows_from_when_they_entered_the_ledger(): void
    {
        $rule = new LedgerReviewOverdueRule;
        // A first sync's rows are posted weeks ago but entered today: not overdue.
        $this->syncTwoGrocerVisits();
        $this->assertNull($rule->evaluate($this->user));

        $this->travel(31)->days();
        $nudge = $rule->evaluate($this->user);

        $this->assertSame('3 bank transactions have waited over 30 days for a look', $nudge->title);
        $this->assertStringContainsString("/accounts/{$this->ledger->id}/ledger?categorize=1&review=1", $nudge->ctaUrl);

        // Categorizing the rows clears it.
        $this->ledger->transactions()->update(['category_id' => $this->groceries->id]);
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_the_overdue_nudge_counts_filed_rows_until_the_ledger_is_reviewed(): void
    {
        $rule = new LedgerReviewOverdueRule;
        $this->syncFiledByRule();
        $this->travel(31)->days();

        $this->assertSame(2, $rule->evaluate($this->user)->context['overdue']);

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['reviewed_through' => now()->toIso8601String()]);
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_the_overdue_nudge_is_silent_while_bank_sync_is_off(): void
    {
        $this->syncTwoGrocerVisits();
        $this->travel(31)->days();
        config()->set('finuoso.bank_sync.enabled', false);

        $rule = new LedgerReviewOverdueRule;
        $this->assertNull($rule->evaluate($this->user));
        $this->assertSame('once bank sync is available on this server', $rule->dormantReason($this->user));
    }

    public function test_always_beside_any_other_answer_writes_nothing(): void
    {
        $this->syncTwoGrocerVisits();

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => ['action' => 'skip', 'always' => '1']]])
            ->assertSessionHas('status', 'Nothing changed.');

        $this->assertSame(0, CategoryRule::query()->count());
        $this->assertSame(3, $this->ledger->transactions()->needsCategory()->count());
        $this->get($this->ledgerUrl())->assertSee('Review suggestions');
    }

    public function test_never_drops_the_suggestion_keeps_the_rows_and_is_not_made_again(): void
    {
        $this->syncTwoGrocerVisits();

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => ['action' => 'dismiss']]])
            ->assertSessionHas('status', 'Dismissed 1 suggestion.');

        // The rows are still there and still uncategorized; only the offer went.
        $this->assertSame(3, $this->ledger->transactions()->needsCategory()->count());
        $this->get($this->ledgerUrl())->assertDontSee('Review suggestion');
        $dismissal = DismissedSuggestion::query()->sole();
        $this->assertSame(['corner grocer', $this->groceries->id, $this->user->id], [$dismissal->merchant_key, $dismissal->category_id, $dismissal->user_id]);

        // The next sync of that merchant is offered nothing, and neither is a file.
        $this->travel(7)->hours();
        $this->fake->posted('T4', 'ACT-1', '2026-03-18', -11.00, 'CORNER GROCER #404');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertNotNull($this->ledger->transactions()->where('external_id', 'T4')->first());
        $this->assertNull(RemoteTransaction::query()->where('external_id', 'T4')->value('suggested_category_id'));
        $this->get($this->ledgerUrl())->assertDontSee('Review suggestion');

        // Import Memory lists it, and forgetting it lets the guess be made again.
        $this->get('/settings/import-mappings')->assertOk()->assertSee('Dismissed Suggestions')->assertSee('CORNER GROCER');
        $this->delete("/dismissed-suggestions/{$dismissal->id}")->assertRedirect('/settings/import-mappings');
        $again = ImportCategoryResolver::forUser($this->user->id, hasCategoryNames: false)
            ->resolve('CORNER GROCER #505', null, '', -30.0);
        $this->assertSame($this->groceries->id, $again['suggested_id']);
    }

    public function test_a_dismissal_never_overrules_one_of_the_users_own_rules(): void
    {
        DismissedSuggestion::query()->forceCreate([
            'user_id' => $this->user->id, 'category_id' => $this->groceries->id,
            'merchant_key' => 'corner grocer', 'payee' => 'CORNER GROCER',
        ]);
        CategoryRule::factory()->for($this->user)->for($this->groceries)->create([
            'pattern' => 'CORNER GROCER', 'match_field' => RuleMatchField::Payee,
        ]);

        $answer = ImportCategoryResolver::forUser($this->user->id, hasCategoryNames: false)
            ->resolve('CORNER GROCER #101', null, '', -30.0);

        $this->assertSame([$this->groceries->id, 'rule'], [$answer['category_id'], $answer['resolved_via']]);
    }

    public function test_another_users_ledger_and_dismissals_are_out_of_reach(): void
    {
        $this->syncTwoGrocerVisits();
        $token = $this->token();
        $theirs = DismissedSuggestion::query()->forceCreate([
            'user_id' => User::factory()->create()->id, 'category_id' => Category::factory()->create()->id,
            'merchant_key' => 'x', 'payee' => 'X',
        ]);
        $this->delete("/dismissed-suggestions/{$theirs->id}")->assertNotFound();

        $this->signIn();
        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$token => ['action' => 'use']]])->assertNotFound();
        $this->assertSame(3, $this->ledger->transactions()->needsCategory()->count());
    }

    public function test_an_answer_the_review_does_not_offer_is_refused(): void
    {
        $this->syncTwoGrocerVisits();

        $this->postJson("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$this->token() => ['action' => 'everything']]])
            ->assertStatus(422);
    }
}
