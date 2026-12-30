<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetPlannerReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The next-year budget wizard: planning 2027 from 2026, line by line, through
 * the shared wizard engine. See the next-year wizard rule in
 * docs/budget-planner-rules.md and docs/wizard-rules.md.
 */
class BudgetPlanWizardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $salary;

    private Category $groceries;

    private Category $gym;

    private Category $books;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01');
        $this->user = $this->signIn();

        $this->salary = Category::factory()->for($this->user)->create(['name' => 'Salary', 'group_name' => 'Pay', 'cash_flow' => CashFlow::Income]);
        $this->groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        $this->gym = Category::factory()->for($this->user)->create(['name' => 'Gym', 'group_name' => 'Health', 'cash_flow' => CashFlow::Expense]);
        // Tracked but never budgeted: the line a plain copy leaves at zero.
        $this->books = Category::factory()->for($this->user)->create(['name' => 'Books', 'group_name' => 'Fun', 'cash_flow' => CashFlow::Expense]);

        Budget::factory()->for($this->user)->for($this->salary)->create(['year' => 2026, 'amount' => 60000, 'note' => 'After tax']);
        Budget::factory()->for($this->user)->for($this->groceries)->create(['year' => 2026, 'amount' => 6000]);
        $gym = Budget::factory()->for($this->user)->for($this->gym)->create(['year' => 2026, 'amount' => 600]);
        BudgetItem::factory()->create(['budget_id' => $gym->id, 'name' => 'Membership', 'amount' => 600, 'sort_order' => 1]);

        foreach (range(1, 11) as $month) {
            foreach ([[$this->salary, 5000], [$this->groceries, 600], [$this->books, 40]] as [$category, $amount]) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $amount,
                ]);
            }
        }
    }

    private function suggestionFor(Category $category): float
    {
        $report = app(BudgetPlannerReportService::class)->report(2026);

        return (float) collect($report['sections'])->flatten(2)
            ->firstWhere('category_id', $category->id)->suggested;
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function create(array $rows = [])
    {
        return $this->post(route('budget.plan.save', 2027), ['rows' => $rows]);
    }

    public function test_the_intro_names_the_year_and_counts_every_screen(): void
    {
        // Intro, the two sections this user has lines in, the review.
        $this->get(route('budget.plan.start', 2027))
            ->assertOk()
            ->assertSee('Planning 2027')
            ->assertSee('Step 1 of 4')
            ->assertSee('Next: '.mb_strtolower(CashFlow::Income->sectionHeading()));
    }

    public function test_a_section_offers_the_budget_the_suggestion_with_its_sentence_and_an_own_figure(): void
    {
        $response = $this->post(route('budget.plan.step', 2027), ['step' => 2]);

        $response->assertOk()
            ->assertSee('Groceries')
            ->assertSee('Keep the 2026 budget')
            ->assertSee('Use the suggestion')
            ->assertSee('My own figure for the year')
            // The Gym line is built from items, so it offers no choice at all.
            ->assertSee('Carried with its 1 item', false)
            ->assertDontSee('name="rows['.$this->gym->id.'][amount]"', false)
            // The section shortcuts, hidden until budget-plan.js shows them.
            ->assertSee('data-plan-all="suggested"', false)
            ->assertSee('Keep every 2026 budget');
    }

    public function test_pressing_next_all_the_way_through_writes_the_same_budget_a_copy_would(): void
    {
        $this->create()->assertRedirect(route('budget.index', 2027));

        $written = Budget::forUser()->where('year', 2027)->get()->keyBy('category_id');

        $this->assertCount(4, $written, 'every category gets a row, as a blank year makes one');
        $this->assertSame('60000.00', $written[$this->salary->id]->amount);
        $this->assertSame('After tax', $written[$this->salary->id]->note);
        $this->assertSame('6000.00', $written[$this->groceries->id]->amount);
        $this->assertSame('0.00', $written[$this->books->id]->amount);
        $this->assertSame('600.00', $written[$this->gym->id]->amount);
        $this->assertSame(['Membership'], $written[$this->gym->id]->items()->pluck('name')->all());
    }

    public function test_the_suggestion_and_an_own_figure_are_written_as_chosen(): void
    {
        $this->create([
            $this->groceries->id => ['choice' => 'suggested'],
            $this->books->id => ['choice' => 'own', 'amount' => '$1,234.50'],
        ])->assertRedirect();

        $written = Budget::forUser()->where('year', 2027)->pluck('amount', 'category_id');

        $this->assertEquals($this->suggestionFor($this->groceries), (float) $written[$this->groceries->id]);
        $this->assertSame('1234.50', $written[$this->books->id]);
    }

    public function test_an_itemized_line_cannot_be_given_a_figure_and_a_bad_choice_falls_back(): void
    {
        $this->create([
            $this->gym->id => ['choice' => 'own', 'amount' => '9999'],
            $this->groceries->id => ['choice' => 'items'],
            $this->salary->id => ['choice' => 'nonsense'],
        ])->assertRedirect();

        $written = Budget::forUser()->where('year', 2027)->get()->keyBy('category_id');

        $this->assertSame('600.00', $written[$this->gym->id]->amount);
        $this->assertSame(1, $written[$this->gym->id]->items()->count());
        $this->assertSame('6000.00', $written[$this->groceries->id]->amount);
        $this->assertSame(0, $written[$this->groceries->id]->items()->count());
        $this->assertSame('60000.00', $written[$this->salary->id]->amount);
    }

    public function test_an_own_choice_left_blank_writes_zero_and_a_negative_figure_is_floored(): void
    {
        $this->create([
            $this->groceries->id => ['choice' => 'own', 'amount' => ''],
            $this->books->id => ['choice' => 'own', 'amount' => '-50'],
        ]);

        $written = Budget::forUser()->where('year', 2027)->pluck('amount', 'category_id');

        $this->assertSame('0.00', $written[$this->groceries->id]);
        $this->assertSame('0.00', $written[$this->books->id]);
    }

    public function test_the_review_shows_the_totals_budget_remaining_and_every_change(): void
    {
        $this->post(route('budget.plan.step', 2027), [
            'step' => 99,
            'rows' => [$this->books->id => ['choice' => 'own', 'amount' => '480']],
        ])
            ->assertOk()
            ->assertSee('Step 4 of 4')
            ->assertSee('Left over in 2027 as planned')
            // 60,000 in − 6,000 − 600 − 480 out.
            ->assertSee('$52,920.00')
            ->assertSee('1 line change from 2026')
            ->assertSee('Books')
            ->assertSee('Create the 2027 budget');
    }

    public function test_going_back_keeps_what_was_chosen(): void
    {
        // On the expense screen, choose an own figure and press Back to income…
        $income = $this->post(route('budget.plan.step', 2027), [
            'step' => 1,
            'rows' => [$this->books->id => ['choice' => 'own', 'amount' => '480']],
        ])->assertOk();

        // …which carries it as hidden fields, and forward again shows it.
        $income->assertSee('name="rows['.$this->books->id.'][amount]" value="480"', false);

        $this->post(route('budget.plan.step', 2027), [
            'step' => 2,
            'rows' => [$this->books->id => ['choice' => 'own', 'amount' => '480']],
        ])->assertSee('value="480" data-plan-own', false);
    }

    public function test_enter_presses_a_nameless_forward_button_that_comes_before_back(): void
    {
        // A browser's Enter clicks the form's first submit button. That must be
        // the nameless one, which posts only the hidden "next" step, and never
        // Back (docs/wizard-rules.md). Markup order is all a feature test can see.
        $this->post(route('budget.plan.step', 2027), ['step' => 2])
            ->assertSeeInOrder([
                '<input type="hidden" name="step" value="3">',
                '<button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">',
                'name="step" value="1">Back</button>',
            ], false);
    }

    public function test_a_year_that_already_has_a_budget_is_refused_and_nothing_is_written(): void
    {
        Budget::factory()->for($this->user)->for($this->salary)->create(['year' => 2027, 'amount' => 1]);

        $this->get(route('budget.plan.start', 2027))->assertRedirect(route('budget.index', 2027));
        $this->create()->assertRedirect(route('budget.index', 2027))->assertSessionHas('status');

        $this->assertSame(1, Budget::forUser()->where('year', 2027)->count());
    }

    public function test_an_account_with_no_categories_is_sent_to_set_them_up(): void
    {
        $this->signIn(User::factory()->create());

        $this->get(route('budget.plan.start', 2027))->assertRedirect(route('budget.index'));
    }

    public function test_a_year_outside_the_range_is_not_found(): void
    {
        $this->get(route('budget.plan.start', 2099))->assertNotFound();
        $this->get(route('budget.plan.start', 1900))->assertNotFound();
    }

    public function test_another_users_budget_is_never_read_or_written(): void
    {
        $stranger = User::factory()->create();
        $theirs = Category::factory()->for($stranger)->create(['name' => 'Not Yours']);
        Budget::factory()->for($stranger)->for($theirs)->create(['year' => 2027, 'amount' => 5]);

        $this->post(route('budget.plan.step', 2027), ['step' => 2])->assertOk()->assertDontSee('Not Yours');
        $this->create([$theirs->id => ['choice' => 'own', 'amount' => '1']])->assertRedirect(route('budget.index', 2027));

        $this->assertSame(4, Budget::forUser()->where('year', 2027)->count());
        $this->assertSame(1, Budget::query()->where('category_id', $theirs->id)->count());
    }

    public function test_the_doors_in_are_offered_only_where_the_wizard_takes_the_year(): void
    {
        $this->get(route('budget.manage'))->assertOk()->assertSee('Plan it step by step');
        $this->get(route('reports.budget.planner', 2026))->assertOk()->assertSee('Plan 2027 step by step');

        Budget::factory()->for($this->user)->for($this->salary)->create(['year' => 2027, 'amount' => 1]);

        $this->get(route('reports.budget.planner', 2026))->assertOk()->assertDontSee('Plan 2027 step by step');
    }

    /** The setup's untouched placeholders for 2027, one per line. */
    private function placeholders(): void
    {
        foreach ([[$this->salary, 48000], [$this->groceries, 7200], [$this->gym, 0], [$this->books, 0]] as [$category, $amount]) {
            Budget::factory()->for($this->user)->for($category)->create(['year' => 2027, 'amount' => $amount, 'placeholder' => true]);
        }
    }

    /** The placeholder rule: a year of setup guesses is planned as if it had no budget. */
    public function test_a_year_of_setup_placeholders_is_planned_and_replaced(): void
    {
        $this->placeholders();

        $this->get(route('reports.budget.planner', 2026))->assertOk()->assertSee('Plan 2027 step by step');
        $this->get(route('budget.plan.start', 2027))->assertOk()->assertSee('typical-month figures you entered at setup');
        $this->post(route('budget.plan.step', 2027), ['step' => 2])
            ->assertOk()
            ->assertSee('Keep the starting budget')
            ->assertDontSee('Keep the 2026 budget');

        $this->create([$this->books->id => ['choice' => 'suggested']])
            ->assertRedirect(route('budget.index', 2027))
            ->assertSessionHas('status', '2027 budget saved from your plan.');

        $rows = Budget::forUser()->where('year', 2027)->get()->keyBy('category_id');
        $this->assertCount(4, $rows);
        // Every line starts on its placeholder, so a line left alone keeps it.
        $this->assertEquals(48000, $rows[$this->salary->id]->amount);
        $this->assertEquals(7200, $rows[$this->groceries->id]->amount);
        $this->assertEquals($this->suggestionFor($this->books), (float) $rows[$this->books->id]->amount);
        $this->assertFalse($rows->contains('placeholder', true), 'the plan writes ordinary figures');
    }

    /** A note leaves a row a placeholder, so replacing the year must not lose it. */
    public function test_replacing_placeholders_keeps_the_notes_added_to_them(): void
    {
        $this->placeholders();
        Budget::forUser()->where('year', 2026)->where('category_id', $this->groceries->id)->firstOrFail()->update(['note' => 'From 2026']);
        Budget::forUser()->where('year', 2027)->where('category_id', $this->groceries->id)->firstOrFail()->update(['note' => 'Costco run']);

        $this->create()->assertRedirect(route('budget.index', 2027));

        $rows = Budget::forUser()->where('year', 2027)->get()->keyBy('category_id');
        $this->assertSame('Costco run', $rows[$this->groceries->id]->note);
        $this->assertSame('After tax', $rows[$this->salary->id]->note, 'with none of its own, a line carries the 2026 note as a copy does');
    }

    public function test_a_placeholder_year_with_one_figure_changed_is_a_budget_again(): void
    {
        $this->placeholders();
        Budget::forUser()->where('year', 2027)->where('category_id', $this->groceries->id)->firstOrFail()->update(['amount' => 7500]);

        $this->get(route('budget.plan.start', 2027))->assertRedirect(route('budget.index', 2027));
        $this->get(route('reports.budget.planner', 2026))->assertOk()->assertDontSee('Plan 2027 step by step');
        $this->create()->assertRedirect(route('budget.index', 2027));

        $this->assertEquals(7500, Budget::forUser()->where('year', 2027)->where('category_id', $this->groceries->id)->value('amount'));
    }
}
