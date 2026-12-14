<?php

namespace Tests\Unit;

use App\Enums\FundingGap;
use App\Enums\PaymentTier;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\BudgetSummaryService;
use App\Services\DebtBudgetReconciler;
use App\Services\DebtPayoffCalculator;
use App\Services\PaymentCapacityService;
use App\Services\RetirementBudgetReconciler;
use App\Support\PaymentCapacity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PaymentCapacityServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private PaymentCapacityService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new PaymentCapacityService(
            new DebtBudgetReconciler(new BudgetSummaryService, new DebtPayoffCalculator),
            new RetirementBudgetReconciler(new BudgetSummaryService),
            new BudgetSummaryService,
        );
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function category(string $name, float $annual, string $flow = 'expense'): Category
    {
        $factory = Category::factory()->for($this->user);
        $factory = match ($flow) {
            'income' => $factory->income(),
            'transfer' => $factory->transfer(),
            default => $factory,
        };

        $category = $factory->create(['name' => $name]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => $annual,
        ]);

        return $category;
    }

    private function debt(array $attributes): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create($attributes + [
            'balance' => 2000, 'apr_pct' => 20, 'minimum_payment' => 70,
        ]);
    }

    private function capacity(?iterable $scope = null): PaymentCapacity
    {
        return $this->service->for(
            DebtAccount::forUser()->get(),
            $scope === null ? null : collect($scope),
            2026,
            $this->today,
        );
    }

    private function retirementAccount(array $attributes): RetirementAccount
    {
        return RetirementAccount::factory()->for($this->user)->create($attributes + [
            'balance' => 50000, 'expected_return_pct' => 6,
        ]);
    }

    private function contributionCapacity(): PaymentCapacity
    {
        return $this->service->forContributions(
            RetirementAccount::forUser()->get(),
            2026,
            $this->today,
        );
    }

    /**
     * The contribution floor is zero — contributing nothing is always available
     * — so the lowest band is not a minimum but the whole of what the budget
     * line carries, and `committed` is 0.
     */
    public function test_the_contribution_axis_bands_from_zero_to_the_budgeted_figure(): void
    {
        $this->category('Salary', 84000, 'income');       // $7,000/mo in
        $this->category('Everything else', 54000);        // $4,500/mo out
        $toRetirement = $this->category('To Retirement', 6000, 'transfer'); // $500/mo
        $this->retirementAccount(['monthly_contribution' => 400, 'category_id' => $toRetirement->id]);

        $capacity = $this->contributionCapacity();

        $this->assertSame(0.0, $capacity->committed);
        $this->assertSame(500.0, $capacity->debtBudget);
        $this->assertSame(500.0, $capacity->budgetCeiling());
        // $7,000 in less $4,500 of expense and $500 of transfer = $2,000 spare,
        // and the $400 going in is fully covered by the $500 line.
        $this->assertSame(2000.0, $capacity->unallocated);
        $this->assertSame(2500.0, $capacity->fundedCeiling());
    }

    /**
     * The defect this whole arrangement exists to fix. `committed` used to be
     * the current contribution, so `fundedCeiling()` climbed by whatever was
     * committed — deciding to save $200 more reported $200 more affordable
     * headroom. Both terms of the ceiling are now facts about the budget, so
     * committing moves the handle *within* the bands and moves nothing else.
     */
    public function test_committing_a_contribution_does_not_move_a_single_band(): void
    {
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 54000);
        $toRetirement = $this->category('To Retirement', 6000, 'transfer'); // $500/mo
        $account = $this->retirementAccount([
            'monthly_contribution' => 400, 'category_id' => $toRetirement->id,
        ]);

        $before = $this->contributionCapacity();

        $account->update(['monthly_contribution' => 900]);

        $after = $this->contributionCapacity();

        $this->assertSame($before->budgetCeiling(), $after->budgetCeiling());
        $this->assertSame($before->fundedCeiling(), $after->fundedCeiling());
        $this->assertSame(2500.0, $after->fundedCeiling());
        // What *does* change is which band the reader is standing in, and the
        // reconciler's shortfall is how the page says so in words.
        $this->assertSame(PaymentTier::DebtBudget, $before->tierAt(400, 240));
        $this->assertSame(PaymentTier::Unallocated, $after->tierAt(900, 240));
        $this->assertSame(400.0, $after->shortfall);
    }

    /**
     * The retirement twin of the tagging invariant. Moving money into the
     * budget line raises the budgeted band by exactly what it takes out of
     * BudgetRemaining — transfers are subtracted there — so the ceiling holds
     * and only which band pays changes.
     */
    public function test_budgeting_a_contribution_moves_it_between_bands_not_the_ceiling(): void
    {
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 54000);
        $toRetirement = $this->category('To Retirement', 2400, 'transfer'); // $200/mo
        $this->retirementAccount(['monthly_contribution' => 600, 'category_id' => $toRetirement->id]);

        $thin = $this->contributionCapacity();

        // Raise the line to cover the whole contribution. Expense-side money
        // out grows by $400/mo, so BudgetRemaining falls by the same.
        Budget::where('category_id', $toRetirement->id)->update(['amount' => 7200]);

        $full = $this->contributionCapacity();

        $this->assertSame($thin->fundedCeiling(), $full->fundedCeiling());
        $this->assertSame(200.0, $thin->debtBudget);
        $this->assertSame(600.0, $full->debtBudget);
        // The dark band grew by exactly what the pale one lost.
        $this->assertSame(400.0, round($thin->unallocated - $full->unallocated, 2));
    }

    /**
     * An unlinked account is not assumed to be funded out of budgeted income:
     * a pre-tax payroll deduction never touches take-home pay, so netting it
     * would understate spare income for the commonest retirement account there
     * is. This is the one place the two reconcilers deliberately differ.
     */
    public function test_an_unlinked_contribution_is_not_netted_out_of_spare_income(): void
    {
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 54000);
        $this->retirementAccount(['monthly_contribution' => 900]);

        $capacity = $this->contributionCapacity();

        $this->assertNull($capacity->debtBudget);
        $this->assertSame(2500.0, $capacity->unallocated);
        $this->assertSame(2500.0, $capacity->fundedCeiling());
        $this->assertSame(FundingGap::Unlinked, $capacity->fundingGap());
    }

    /**
     * Linked to a category carrying no budget is null-with-a-reason, never a
     * confident $0 — the failure the payment-capacity rule records, reachable
     * here by linking one account.
     */
    public function test_a_linked_but_unbudgeted_category_leaves_the_band_null(): void
    {
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 54000);
        $bare = Category::factory()->for($this->user)->transfer()->create(['name' => 'To Retirement']);
        $this->retirementAccount(['monthly_contribution' => 300, 'category_id' => $bare->id]);

        $capacity = $this->contributionCapacity();

        $this->assertNull($capacity->debtBudget);
        $this->assertSame(FundingGap::LinkedUnbudgeted, $capacity->fundingGap());
        $this->assertNotNull($capacity->missingReason(PaymentTier::DebtBudget));
    }

    public function test_the_two_budget_tiers_are_disjoint_and_stack(): void
    {
        // $600/mo budgeted to debt against $150 of minimums leaves $450 there,
        // and $1,200/mo of income budgeted to nothing at all is separate money:
        // the debt category sits *inside* the $6,000 of expense, so adding the
        // two double-counts nothing.
        $cards = $this->category('Credit Cards', 7200);
        $this->category('Salary', 84000, 'income');   // $7,000/mo in
        $this->category('Everything else', 61200);    // $5,100/mo out, incl. the $600 above
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        $capacity = $this->capacity();

        $this->assertSame(150.0, $capacity->committed);
        $this->assertSame(450.0, $capacity->debtBudget);
        $this->assertSame(600.0, $capacity->budgetCeiling());
        // 84000 - 7200 - 61200 = 15600/yr = $1,300/mo unallocated
        $this->assertSame(1300.0, $capacity->unallocated);
        $this->assertSame(1900.0, $capacity->fundedCeiling());
        $this->assertFalse($capacity->blind());
    }

    public function test_the_reconciler_is_asked_about_the_whole_portfolio(): void
    {
        // The scope trap. One "Credit Cards" line pays three cards; analyzing
        // the Visa alone must not report that whole line's budget against the
        // Visa's minimum, or the surplus comes out roughly treble.
        $cards = $this->category('Credit Cards', 7200); // $600/mo
        $visa = $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);
        $this->debt(['name' => 'Amex', 'category_id' => $cards->id, 'minimum_payment' => 60]);
        $this->debt(['name' => 'Store', 'category_id' => $cards->id, 'minimum_payment' => 90]);

        $capacity = $this->capacity([$visa]);

        // Portfolio-wide: 600 - (150 + 60 + 90) = 300, never 600 - 150 = 450.
        $this->assertSame(300.0, $capacity->debtBudget);
        // The scope supplies only the floor.
        $this->assertSame(150.0, $capacity->committed);
    }

    public function test_each_missing_tier_names_itself(): void
    {
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        $capacity = $this->capacity();

        $this->assertNull($capacity->debtBudget);
        $this->assertNull($capacity->unallocated);
        $this->assertNull($capacity->savings);
        $this->assertStringContainsString('linked', $capacity->missingReason(PaymentTier::DebtBudget));
        $this->assertStringContainsString('2026', $capacity->missingReason(PaymentTier::Unallocated));
        $this->assertStringContainsString(
            'savings goals',
            $capacity->missingReason(PaymentTier::SavingsPastTarget),
        );
        $this->assertStringContainsString(
            'savings goals',
            $capacity->missingReason(PaymentTier::SavingsInGoals),
        );
        $this->assertTrue($capacity->blind(), 'no budget of either kind is blind, not zero');
    }

    public function test_a_debt_budget_alone_is_not_blind(): void
    {
        $cards = $this->category('Credit Cards', 7200);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        // A budget exists, so unallocated resolves too — the point here is that
        // one visible tier is enough to draw bands from.
        $this->assertFalse($this->capacity()->blind());
    }

    public function test_tagging_a_debt_does_not_move_the_funded_ceiling(): void
    {
        // The complaint this whole netting exists for. Tagging a debt changes
        // which pool pays its minimum; it does not change how much money there
        // is, so fundedCeiling() must not move. It used to drop by the debt's
        // own minimum, because `committed` counted the payment and the raw
        // BudgetRemaining counted it a second time.
        //
        // Untagged: $7,000 in, $4,500 budgeted out, and the Visa's $150 in
        // neither — so it is coming out of the $2,500 the budget assigns to
        // nothing, which is precisely why that $2,500 is not all spare.
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 54000);
        $visa = $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        $untagged = $this->capacity();

        $this->assertNull($untagged->debtBudget);
        $this->assertSame(2350.0, $untagged->unallocated, '$2,500 raw, less the $150 nothing covers');
        $this->assertSame(2500.0, $untagged->fundedCeiling());

        // Now budget for the card: a $600/mo line, which Expense grows by and
        // BudgetRemaining falls by. Nothing about the user's money changed.
        $cards = $this->category('Credit Cards', 7200);
        $visa->update(['category_id' => $cards->id]);

        $tagged = $this->capacity();

        $this->assertSame(450.0, $tagged->debtBudget);
        $this->assertSame(1900.0, $tagged->unallocated, 'fully covered, so nothing to net out');
        $this->assertSame(2500.0, $tagged->fundedCeiling(), 'the same money, so the same ceiling');
    }

    public function test_piling_debts_onto_one_line_does_not_move_the_ceiling_either(): void
    {
        // The user's second case. One "Credit Cards" line pays three cards, so
        // tagging the second and third leaves the budget where it is while the
        // linked minimums treble — the surplus collapses and used to drag the
        // whole funded ceiling down with it, which is what stopped the axis ever
        // reaching a savings band.
        $cards = $this->category('Credit Cards', 7200);   // $600/mo
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 54000);
        $visa = $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);
        $amex = $this->debt(['name' => 'Amex', 'minimum_payment' => 60]);
        $store = $this->debt(['name' => 'Store', 'minimum_payment' => 90]);

        $one = $this->capacity()->fundedCeiling();

        $amex->update(['category_id' => $cards->id]);
        $store->update(['category_id' => $cards->id]);

        $three = $this->capacity();

        $this->assertSame($one, $three->fundedCeiling());
        // 600 budgeted - 300 of minimums; the other two were already committed.
        $this->assertSame(300.0, $three->debtBudget);
        $this->assertSame(300.0, $three->committed);
        // $1,900 the budget assigns to nothing, plus the $600 it assigns to
        // debt — which is all fundedCeiling() is, once the netting is right.
        $this->assertSame(2500.0, $three->fundedCeiling());
    }

    public function test_a_line_budgeted_under_its_minimums_reports_the_shortfall(): void
    {
        // max(0, ...) renders "no room left" and "does not even cover the
        // minimums" identically, and stacking debts on one line is how a user
        // reaches the second. The shortfall is the half that used to vanish.
        $cards = $this->category('Credit Cards', 3600);   // $300/mo
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 54000);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 250]);
        $this->debt(['name' => 'Amex', 'category_id' => $cards->id, 'minimum_payment' => 200]);

        $capacity = $this->capacity();

        $this->assertSame(0.0, $capacity->debtBudget, 'no headroom is a real zero, not a missing tier');
        $this->assertSame(150.0, $capacity->shortfall, '$450 of minimums against a $300 line');
        // $2,200 raw, less the $150 of minimums the line does not cover — that
        // part is being paid out of unallocated income, so it is not spare.
        $this->assertSame(2050.0, $capacity->unallocated);
        $this->assertSame(2500.0, $capacity->fundedCeiling(), 'raw remaining plus what is budgeted to debt');
    }

    public function test_tagging_a_debt_to_an_unbudgeted_category_stays_blind(): void
    {
        // The reconciler answers as soon as a debt names a category, budget row
        // or not, and its surplus then came back a confident $0.00 — enough to
        // make blind() false and start claiming every payment above the
        // minimums is unfunded. That is this feature's failure mode inverted,
        // reachable by tagging one debt.
        $cards = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        $capacity = $this->capacity();

        $this->assertNull($capacity->debtBudget, 'linked but unbudgeted is not a $0 headroom');
        $this->assertStringContainsString('no 2026 budget', $capacity->missingReason(PaymentTier::DebtBudget));
        $this->assertTrue($capacity->blind());
    }

    public function test_an_over_budgeted_year_carries_its_negative_through(): void
    {
        // Budgeting more out than in is a real state and the copy should be able
        // to say so, so the raw figure survives even though the ceiling clamps.
        $this->category('Salary', 60000, 'income');   // $5,000/mo
        $this->category('Everything', 72000);         // $6,000/mo
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        $capacity = $this->capacity();

        // -$1,000 raw, less the $150 minimum no debt category covers.
        $this->assertSame(-1150.0, $capacity->unallocated);
        $this->assertSame(150.0, $capacity->fundedCeiling(), 'a negative tier adds nothing to the ceiling');
    }

    public function test_transfers_leave_the_budget_the_way_expenses_do(): void
    {
        // BudgetRemaining subtracts Transfer as well as Expense, and this is the
        // figure being reused rather than a second definition of surplus.
        $this->category('Salary', 60000, 'income');
        $this->category('Savings transfer', 12000, 'transfer');
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        // $5,000 in less $1,000 transferred out is $4,000, less the $150 the
        // untagged Visa already takes out of it.
        $this->assertSame(3850.0, $this->capacity()->unallocated);
    }

    public function test_savings_is_null_without_goals_and_summed_with_them(): void
    {
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        $this->assertNull($this->capacity()->savings);

        // No linked accounts, so this exercises the stored current_amount
        // fallback — the reason the read needs no accounts-enabled gate.
        SavingsGoal::factory()->for($this->user)->create(['current_amount' => 3000]);
        SavingsGoal::factory()->for($this->user)->ongoing()->create(['current_amount' => 1200]);

        $this->assertSame(4200.0, $this->capacity()->savings);
    }

    public function test_the_service_splits_the_stock_at_each_goals_target(): void
    {
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        // Half-funded: nothing spare. Over target by $500: that much is spare.
        SavingsGoal::factory()->for($this->user)
            ->create(['current_amount' => 3000, 'target_amount' => 6000]);
        SavingsGoal::factory()->for($this->user)
            ->create(['current_amount' => 1700, 'target_amount' => 1200]);

        $capacity = $this->capacity();

        $this->assertSame(4700.0, $capacity->savings);
        $this->assertSame(500.0, $capacity->savingsPastTarget);
        $this->assertSame(4200.0, $capacity->savingsInGoals());
    }

    public function test_a_goal_with_no_target_holds_nothing_spare(): void
    {
        // max(0, current - 0) would call the whole balance spare, which is
        // backwards: money set aside with no stated finish line is not money
        // the goal is done with. Agrees with actualProgress()'s own 0.0 here.
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        SavingsGoal::factory()->for($this->user)
            ->create(['current_amount' => 2500, 'target_amount' => 0]);

        $capacity = $this->capacity();

        $this->assertSame(2500.0, $capacity->savings);
        $this->assertSame(0.0, $capacity->savingsPastTarget);
    }

    public function test_the_tiers_step_down_in_order(): void
    {
        // $4,200 saved, $1,000 of it past a target.
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 4200, 1000);

        // committed 150 + debtBudget 240 = 390; + unallocated 150 = 540.
        $this->assertSame(PaymentTier::DebtBudget, $capacity->tierAt(390, 12));
        $this->assertSame(PaymentTier::Unallocated, $capacity->tierAt(540, 12));
        // $60/mo drawn for 12 months is $720 — inside the $1,000 spare.
        $this->assertSame(PaymentTier::SavingsPastTarget, $capacity->tierAt(600, 12));
        // $100/mo for 12 months is $1,200 — past the spare part, inside the total.
        $this->assertSame(PaymentTier::SavingsInGoals, $capacity->tierAt(640, 12));
        // $360/mo drawn for 24 months is $8,640 — more than there is.
        $this->assertSame(PaymentTier::Unfunded, $capacity->tierAt(900, 24));
    }

    public function test_savings_with_nothing_past_a_target_is_all_goal_money(): void
    {
        // The ordinary case, and the one the old single tier got wrong: every
        // dollar is still funding a goal, so no level is ever "spare money".
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 4200, 0.0);

        $this->assertSame(PaymentTier::SavingsInGoals, $capacity->tierAt(600, 12));
        $this->assertSame(0, $capacity->goalFreeMonths(600));
    }

    public function test_the_two_halves_always_sum_to_the_stock(): void
    {
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 4200, 1000);

        $this->assertSame(1000.0, $capacity->savingsPastTarget);
        $this->assertSame(3200.0, $capacity->savingsInGoals());
        $this->assertSame(
            $capacity->savings,
            round($capacity->savingsPastTarget + $capacity->savingsInGoals(), 2),
        );
    }

    public function test_a_past_target_figure_cannot_exceed_the_stock_it_is_part_of(): void
    {
        // Clamped rather than trusted: a spare figure above the total would let
        // tierAt() promise money drawAt() cannot find.
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 1000, 9999);

        $this->assertSame(1000.0, $capacity->savingsPastTarget);
        $this->assertSame(0.0, $capacity->savingsInGoals());
    }

    public function test_the_pair_is_null_together_when_there_are_no_goals(): void
    {
        // Null means "no goals", which is a different statement from a zero,
        // and a lone null half would make that state two states.
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, null, 500);

        $this->assertNull($capacity->savings);
        $this->assertNull($capacity->savingsPastTarget);
        $this->assertNull($capacity->savingsInGoals());
        $this->assertNull($capacity->goalFreeMonths(600));
    }

    public function test_the_goal_free_runway_is_shorter_than_the_whole_one(): void
    {
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 4200, 1200);

        $this->assertSame(180.0, $capacity->drawAt(720));
        $this->assertSame(23, $capacity->runwayMonths(720), 'the whole stock');
        $this->assertSame(6, $capacity->goalFreeMonths(720), 'before it costs a goal');
    }

    public function test_a_payment_that_never_clears_is_never_savings_funded(): void
    {
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 4200);

        // Null months means the balance never clears, so the draw never stops
        // and no finite balance covers it however small the monthly draw is.
        $this->assertSame(PaymentTier::Unfunded, $capacity->tierAt(545, null));
    }

    public function test_without_savings_everything_above_the_funded_ceiling_is_unfunded(): void
    {
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, null);

        $this->assertSame(PaymentTier::Unallocated, $capacity->tierAt(540, 12));
        $this->assertSame(PaymentTier::Unfunded, $capacity->tierAt(541, 12));
        $this->assertNull($capacity->runwayMonths(600));
    }

    public function test_the_runway_is_whole_months_of_the_draw(): void
    {
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 4200);

        $this->assertSame(180.0, $capacity->drawAt(720));
        $this->assertSame(23, $capacity->runwayMonths(720));
        $this->assertNull($capacity->runwayMonths(500), 'nothing drawn, so no runway to report');
    }

    public function test_a_lump_sum_cannot_also_fund_the_monthly_payment(): void
    {
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 4200);
        $after = $capacity->withSavingsReserved(3000);

        $this->assertSame(1200.0, $after->savings);
        $this->assertSame(4200.0, $capacity->savings, 'the original is untouched');
        $this->assertSame(0.0, $after->savingsPastTarget, 'nothing spare survives a $3,000 lump');
        // $180/mo for 12 months is $2,160 — covered by $4,200, not by $1,200.
        $this->assertSame(PaymentTier::SavingsInGoals, $capacity->tierAt(720, 12));
        $this->assertSame(PaymentTier::Unfunded, $after->tierAt(720, 12));
    }

    public function test_reserving_against_no_savings_changes_nothing(): void
    {
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, null);

        $this->assertNull($capacity->withSavingsReserved(3000)->savings);
    }

    public function test_reserving_savings_keeps_the_link_flag(): void
    {
        // withSavingsReserved() rebuilds the object field by field, so a new
        // field silently defaults there and the analyzer's banner flips to the
        // wrong instruction the moment a lump sum is entered.
        $capacity = PaymentCapacity::make(2026, 150, null, 150, 4200, 0.0, [], 0.0, true);

        $this->assertSame(
            FundingGap::LinkedUnbudgeted,
            $capacity->withSavingsReserved(1000)->fundingGap(),
        );
    }

    public function test_reserving_savings_keeps_the_unlinked_minimums(): void
    {
        $capacity = PaymentCapacity::make(2026, 448, null, 134, 4200, 0.0, [], 0.0, false, 448);

        $this->assertSame(448.0, $capacity->withSavingsReserved(1000)->unlinkedMinimums);
    }

    public function test_an_unlinked_line_that_pays_the_debts_is_not_presumed(): void
    {
        // The starter-wizard persona: a Student Loans line at $448/mo, $582/mo
        // budgeted to nothing, and three loans whose minimums come to $448 that
        // name no category. Nothing tells that line apart from any other
        // unlinked expense, so the netting stays conservative and the ceiling
        // is $582 until the loans are linked, when it is $1,030. Presuming the
        // line instead would overstate the ceiling for a debt in no line at
        // all — see the unlinked-line rule. What changed is that the capacity
        // now reports what the conservative reading assumed, for the copy.
        $loans = $this->category('Student Loans', 5376);   // $448/mo
        $this->category('Salary', 60000, 'income');         // $5,000/mo
        $this->category('Everything else', 47640);          // $3,970/mo
        $debts = collect([150, 150, 148])->map(
            fn (int $min, int $i) => $this->debt(['name' => 'Loan '.($i + 1), 'minimum_payment' => $min]),
        );

        $unlinked = $this->capacity();

        $this->assertSame(582.0, $unlinked->fundedCeiling());
        $this->assertSame(448.0, $unlinked->unlinkedMinimums);
        $this->assertSame(FundingGap::Unlinked, $unlinked->fundingGap());

        $debts->each(fn (DebtAccount $debt) => $debt->update(['category_id' => $loans->id]));

        $linked = $this->capacity();

        $this->assertSame(1030.0, $linked->fundedCeiling());
        $this->assertSame(0.0, $linked->unlinkedMinimums);
    }

    public function test_no_budget_means_no_unlinked_minimums_to_report(): void
    {
        // The figure describes a netting out of unallocated income, and with no
        // budget there is no unallocated income to net it out of.
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        $this->assertSame(0.0, $this->capacity()->unlinkedMinimums);
    }

    public function test_no_budget_and_no_link_asks_for_a_budget_first(): void
    {
        // A budget is the first step and a link is optional: a budget alone
        // already bands the chart out of unallocated income, while a link alone
        // bands nothing.
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        $this->assertSame(FundingGap::NoBudget, $this->capacity()->fundingGap());
    }

    public function test_a_linked_debt_with_no_budget_at_all_is_the_warned_state(): void
    {
        $cards = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        $capacity = $this->capacity();

        $this->assertTrue($capacity->blind());
        $this->assertSame(FundingGap::LinkedNoBudget, $capacity->fundingGap());
    }

    public function test_a_linked_but_unbudgeted_category_still_reports_once_the_year_is_budgeted(): void
    {
        // The state that used to report nothing at all: the reader named a line
        // to pay these debts, funded it with nothing, and the bands quietly paid
        // them out of unallocated income instead.
        $cards = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 61200);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        $capacity = $this->capacity();

        $this->assertFalse($capacity->blind(), 'the bands are drawn here');
        $this->assertSame(FundingGap::LinkedUnbudgeted, $capacity->fundingGap());
    }

    public function test_a_budgeted_year_with_no_link_is_the_gentle_state(): void
    {
        $this->category('Salary', 84000, 'income');
        $this->category('Everything else', 61200);
        $this->debt(['name' => 'Visa', 'minimum_payment' => 150]);

        $this->assertSame(FundingGap::Unlinked, $this->capacity()->fundingGap());
    }

    public function test_a_funded_linked_category_has_nothing_to_report(): void
    {
        $cards = $this->category('Credit Cards', 7200);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        $this->assertNull($this->capacity()->fundingGap());
    }
}
