<?php

namespace Tests\Feature;

use App\BankSync\SuggestionReview;
use App\Enums\RuleMatchField;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\DismissedSuggestion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The category review's manual run (the suggestion-review rule in
 * docs/bank-sync-rules.md): the ledger's Review categories link classifies
 * every uncategorized row — imported and hand-entered, not only synced — on
 * request, and opens the same review on the answer. It needs no bank sync,
 * and nothing is classified on an ordinary page load.
 */
class LedgerCategoryReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $ledger;

    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', false);

        $this->user = $this->signIn();
        $this->ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $this->groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
    }

    /** One visit filed by hand, then a year of imports from before the history existed. */
    private function importedGrocerVisits(): void
    {
        $this->row('2026-01-05', 'Corner Grocer', -20.00, TransactionSource::Manual, $this->groceries->id);
        $this->row('2026-02-12', 'CORNER GROCER #101', -42.50, TransactionSource::Import);
        $this->row('2026-02-14', 'CORNER GROCER #202', -18.25, TransactionSource::Import);
        $this->row('2026-02-15', 'Zzyzx Unknowable Payee', -9.00, TransactionSource::Import);
    }

    private function row(string $date, string $payee, float $amount, TransactionSource $source, ?int $categoryId = null): void
    {
        $this->ledger->transactions()->create([
            'date' => $date, 'payee' => $payee, 'amount' => $amount,
            'source' => $source, 'category_id' => $categoryId,
        ]);
    }

    private function ledgerUrl(string $query = ''): string
    {
        return "/accounts/{$this->ledger->id}/ledger".$query;
    }

    public function test_an_ordinary_page_load_classifies_nothing_and_offers_the_run(): void
    {
        $this->importedGrocerVisits();

        $page = $this->get($this->ledgerUrl())->assertOk();

        $page->assertSee('3 uncategorized')
            ->assertSee('categorize=1', false)
            ->assertDontSee('id="suggestionsModal"', false);
    }

    public function test_the_run_offers_imported_rows_by_merchant_and_opens_by_itself(): void
    {
        $this->importedGrocerVisits();

        $html = $this->get($this->ledgerUrl('?categorize=1'))->assertOk()
            ->assertSee('Review categories')
            ->assertSee('imported and entered by hand as well as synced')
            ->assertSee('You have filed this payee here before')
            ->assertSee('From now on, file any payee containing')
            ->getContent();

        $this->assertMatchesRegularExpression('/id="suggestionsModal"[^>]*data-auto-open/', $html);
        $this->assertStringContainsString('name="scan" value="1"', $html);
        $this->assertSame(1, substr_count($html, 'data-suggestion-group>'));
        // Offered, not applied.
        $this->assertSame(3, $this->ledger->transactions()->awaitingCategory()->count());
    }

    public function test_the_run_draws_an_answer_even_when_it_finds_nothing(): void
    {
        $this->row('2026-02-15', 'Zzyzx Unknowable Payee', -9.00, TransactionSource::Import);

        $html = $this->get($this->ledgerUrl('?categorize=1'))->assertOk()
            ->assertSee('data-review-empty', false)
            ->assertSee('Nothing to suggest')
            ->getContent();

        // Nothing to post, so the dialog offers no Save (the controller requires groups).
        preg_match('/id="suggestionsModal".*?<\/form>/s', $html, $modal);
        $this->assertStringNotContainsString('type="submit"', $modal[0]);
    }

    public function test_answering_the_run_files_the_rows_and_lands_without_the_flag(): void
    {
        $this->importedGrocerVisits();
        $token = app(SuggestionReview::class)->groups($this->ledger, scan: true)->sole()->token;

        $this->from($this->ledgerUrl('?category=&categorize=1&page=1'))
            ->post("/accounts/{$this->ledger->id}/suggestions", [
                'scan' => '1',
                'groups' => [$token => ['action' => 'use']],
            ])
            ->assertRedirect($this->ledgerUrl('?category=&page=1'))
            ->assertSessionHas('status', 'Categorized 2 transactions.');

        $this->assertSame(1, $this->ledger->transactions()->awaitingCategory()->count());
    }

    public function test_the_stored_review_still_needs_bank_sync(): void
    {
        $this->importedGrocerVisits();
        $token = app(SuggestionReview::class)->groups($this->ledger, scan: true)->sole()->token;

        $this->post("/accounts/{$this->ledger->id}/suggestions", ['groups' => [$token => ['action' => 'use']]])
            ->assertNotFound();
    }

    public function test_a_rule_written_after_the_import_is_offered_rather_than_applied(): void
    {
        $this->row('2026-02-12', 'SHELL OIL 5721', -40.00, TransactionSource::Import);
        $fuel = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        CategoryRule::createAppended(['pattern' => 'SHELL', 'match_field' => RuleMatchField::Payee, 'category_id' => $fuel->id]);

        $group = app(SuggestionReview::class)->groups($this->ledger, scan: true)->sole();
        $this->assertSame([$fuel->id, SuggestionReview::VIA_RULE, null], [$group->category->id, $group->via, $group->pattern]);

        $this->get($this->ledgerUrl('?categorize=1'))
            ->assertSee('One of your payee rules matches it')
            ->assertDontSee('From now on, file any payee containing');
        $this->assertSame(1, $this->ledger->transactions()->awaitingCategory()->count());
    }

    /** Filed under Fuel by hand three times over two months, and no rule holds it. */
    private function fuelHabit(): Category
    {
        $fuel = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        $this->row('2026-01-04', 'SHELL OIL 5721', -40.00, TransactionSource::Manual, $fuel->id);
        $this->row('2026-01-18', 'SHELL OIL 1180', -38.00, TransactionSource::Manual, $fuel->id);
        $this->row('2026-02-09', 'SHELL OIL 5721', -41.00, TransactionSource::Import, $fuel->id);

        return $fuel;
    }

    private function proposalToken(): string
    {
        $review = app(SuggestionReview::class);

        return $review->proposals($this->ledger, $review->groups($this->ledger, scan: true))->sole()->token;
    }

    public function test_the_run_offers_to_remember_a_habit_and_starts_on_not_now(): void
    {
        $fuel = $this->fuelHabit();

        $html = $this->get($this->ledgerUrl('?categorize=1'))->assertOk()
            ->assertSee('Remember these?')
            ->assertSee('Filed here 3 times over 2 months')
            ->getContent();
        $this->assertSame(1, substr_count($html, 'data-remember-group>'));
        $this->assertMatchesRegularExpression('/checked\s+name="remember\[[0-9a-f]{16}\]\[action\]" value="skip"/', $html);

        // Never on an ordinary page load.
        $this->get($this->ledgerUrl())->assertDontSee('Remember these?');
        $this->assertSame($fuel->id, (int) Category::query()->where('name', 'Fuel')->value('id'));
    }

    public function test_remember_writes_the_rule_and_is_not_offered_again(): void
    {
        $fuel = $this->fuelHabit();

        $this->post("/accounts/{$this->ledger->id}/suggestions", [
            'scan' => '1', 'reviewed_through' => now()->toIso8601String(),
            'remember' => [$this->proposalToken() => ['action' => 'use']],
        ])->assertSessionHas('status', 'Added 1 rule.');

        $rule = CategoryRule::query()->sole();
        $this->assertSame(['SHELL OIL', $fuel->id], [$rule->pattern, $rule->category_id]);
        // A rule now holds the merchant, so there is nothing left to propose.
        $review = app(SuggestionReview::class);
        $this->assertTrue($review->proposals($this->ledger, collect())->isEmpty());
    }

    public function test_never_refuses_the_rule_but_not_the_suggestion(): void
    {
        $fuel = $this->fuelHabit();

        $this->post("/accounts/{$this->ledger->id}/suggestions", [
            'scan' => '1', 'reviewed_through' => now()->toIso8601String(),
            'remember' => [$this->proposalToken() => ['action' => 'dismiss']],
        ])->assertSessionHas('status', 'Dismissed 1 suggestion.');

        $this->assertSame(DismissedSuggestion::KIND_RULE, DismissedSuggestion::query()->sole()->kind);
        $this->assertSame(0, CategoryRule::query()->count());
        $this->assertTrue(app(SuggestionReview::class)->proposals($this->ledger, collect())->isEmpty());

        // The next visit is still suggested under Fuel.
        $this->row('2026-03-02', 'SHELL OIL 9090', -39.00, TransactionSource::Import);
        $group = app(SuggestionReview::class)->groups($this->ledger, scan: true)->sole();
        $this->assertSame($fuel->id, $group->category->id);

        $this->get('/settings/import-mappings')->assertSee('As a rule');
    }

    public function test_a_waiting_row_leaves_the_rule_to_its_suggestion_line(): void
    {
        $this->fuelHabit();
        $this->row('2026-03-02', 'SHELL OIL 9090', -39.00, TransactionSource::Import);

        $review = app(SuggestionReview::class);
        $groups = $review->groups($this->ledger, scan: true);

        // The suggestion line carries the same offer, ticked: one question, not two.
        $this->assertTrue($groups->sole()->alwaysByDefault());
        $this->assertTrue($review->proposals($this->ledger, $groups)->isEmpty());
    }

    public function test_what_is_not_yet_a_habit_is_not_proposed(): void
    {
        $fuel = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        $other = Category::factory()->for($this->user)->create(['name' => 'Travel']);
        // Three in one month: a busy weekend, not a habit.
        foreach (['2026-01-04', '2026-01-05', '2026-01-06'] as $date) {
            $this->row($date, 'SHELL OIL 5721', -40.00, TransactionSource::Manual, $fuel->id);
        }
        // Split between two categories: no single answer to remember.
        foreach (['2026-01-04' => $fuel, '2026-02-04' => $other, '2026-03-04' => $fuel] as $date => $category) {
            $this->row($date, 'EXXON 4410', -30.00, TransactionSource::Manual, $category->id);
        }
        // Already held by a rule.
        foreach (['2026-01-04', '2026-02-04', '2026-03-04'] as $date) {
            $this->row($date, 'CHEVRON 77', -30.00, TransactionSource::Manual, $fuel->id);
        }
        CategoryRule::createAppended(['pattern' => 'CHEVRON', 'match_field' => RuleMatchField::Payee, 'category_id' => $fuel->id]);

        $this->assertTrue(app(SuggestionReview::class)->proposals($this->ledger, collect())->isEmpty());
    }

    public function test_remember_answers_outside_the_run_are_ignored(): void
    {
        config()->set('finuoso.bank_sync.enabled', true);
        $this->fuelHabit();

        $this->post("/accounts/{$this->ledger->id}/suggestions", [
            'reviewed_through' => now()->toIso8601String(),
            'remember' => [$this->proposalToken() => ['action' => 'use']],
        ]);
        $this->assertSame(0, CategoryRule::query()->count());
    }

    public function test_page_links_leave_the_run_behind(): void
    {
        foreach (range(1, 55) as $i) {
            $this->row('2026-02-01', 'Payee '.$i, -1.00, TransactionSource::Import);
        }

        $html = $this->get($this->ledgerUrl('?categorize=1'))->assertOk()->getContent();

        $this->assertStringContainsString('page=2', $html);
        $this->assertDoesNotMatchRegularExpression('/href="[^"]*page=2[^"]*categorize/', $html);
        $this->assertDoesNotMatchRegularExpression('/href="[^"]*categorize[^"]*page=2/', $html);
    }
}
