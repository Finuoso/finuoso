<?php

namespace Tests\Unit;

use App\Enums\InsuranceLineItemKind;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuranceYearOverride;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Services\DebtPayoffCalculator;
use App\Services\InsuranceNeedsProjector;
use App\Services\RetirementProjector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class InsuranceNeedsProjectorTest extends TestCase
{
    private InsuranceNeedsProjector $projector;

    private Carbon $today;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projector = new InsuranceNeedsProjector(new DebtPayoffCalculator, new RetirementProjector);
        $this->today = Carbon::create(2026, 7, 12);
    }

    /**
     * A zero return on the payout unless a test asks for one: most of these
     * pin suffix sums, windows and overrides, whose arithmetic reads plainly
     * undiscounted. The discounting tests below pass the real default.
     */
    private function scenario(int $startYear = 2026, int $endYear = 2030, float $payoutReturn = 0.0): InsuranceScenario
    {
        return (new InsuranceScenario)->forceFill([
            'id' => 1, 'name' => 'Test', 'start_year' => $startYear, 'end_year' => $endYear,
            'payout_return_pct' => $payoutReturn,
        ]);
    }

    /** @param array<int, ?float|array{?float, ?string}> $overrides year => amount, or year => [amount, note] */
    private function item(InsuranceLineItemKind $kind, array $attributes = [], array $overrides = []): InsuranceLineItem
    {
        $id = $this->nextId++;
        $item = (new InsuranceLineItem)->forceFill($attributes + [
            'id' => $id, 'scenario_id' => 1, 'name' => 'Item '.$id, 'kind' => $kind->value,
            'base_amount' => 0, 'growth_pct' => 0, 'sort_order' => $id,
        ]);

        $item->setRelation('yearOverrides', collect($overrides)->map(function ($value, int $year) {
            [$amount, $note] = is_array($value) ? $value : [$value, null];

            return (new InsuranceYearOverride)->forceFill([
                'line_item_id' => 0, 'year' => $year, 'amount' => $amount, 'note' => $note,
            ]);
        })->values());

        return $item;
    }

    /** Ledger account stub with a fixed balance (currentBalance() normally queries the DB). */
    private function account(int $id, float $balance): Account
    {
        $account = new class extends Account
        {
            public float $stubBalance = 0.0;

            public function currentBalance(): float
            {
                return $this->stubBalance;
            }
        };
        $account->forceFill(['id' => $id, 'name' => 'Account '.$id]);
        $account->stubBalance = $balance;

        return $account;
    }

    private function project(
        InsuranceScenario $scenario,
        array $items,
        array $policies = [],
        ?Collection $debts = null,
        ?Collection $retirementAccounts = null,
        ?Collection $accounts = null,
        ?RetirementPlan $retirementPlan = null,
    ): array {
        // These tests are about coverage *math*, not plan or insured bookkeeping,
        // so the loose policies are wrapped as the scenario's one active plan and
        // everything is written on its one insured. Relations are set rather than
        // saved: nothing here touches the database.
        $plans = collect();
        if ($policies !== []) {
            $person = (new InsuredPerson)->forceFill(['id' => 1, 'name' => 'Insured']);
            $plan = (new InsurancePolicyPlan)->forceFill(['id' => 1, 'name' => 'Active plan']);
            $plan->setRelation('policies', collect($policies)->each(
                fn (InsurancePolicy $policy) => $policy->forceFill(['insured_id' => 1]),
            ));
            $plans = collect([$plan]);
            $scenario->policy_plan_id = 1;
            $scenario->insured_id = 1;
            $scenario->setRelation('insured', $person);
            $scenario->setRelation('policyPlan', $plan);
        }

        return $this->projector->project(
            $scenario, collect($items), $plans,
            $debts ?? collect(), $retirementAccounts ?? collect(), $accounts ?? collect(), $this->today,
            $retirementPlan,
        );
    }

    /**
     * Retiring in 2036 — ten years past `today`, which is July 2026. Untaxed
     * unless a test says otherwise, so the timing tests read round figures;
     * the retirement-tax tests pass their own rate.
     */
    private function retirementPlan(int $retireInYears = 10, float $taxPct = 0.0): RetirementPlan
    {
        return (new RetirementPlan)->forceFill([
            'id' => 1,
            'birth_date' => $this->today->copy()->subYears(50),
            'target_retirement_age' => 50 + $retireInYears,
            'target_amount' => 1000000,
            'retirement_tax_rate_pct' => $taxPct,
        ]);
    }

    public function test_growth_chain_compounds_from_base_amount(): void
    {
        $item = $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 14000, 'growth_pct' => 2]);

        $result = $this->project($this->scenario(), [$item]);

        foreach (range(0, 4) as $k) {
            $this->assertEqualsWithDelta(14000 * 1.02 ** $k, $result['rows'][0]['values'][2026 + $k], 0.01);
        }
    }

    public function test_override_rebases_subsequent_years(): void
    {
        $item = $this->item(
            InsuranceLineItemKind::OngoingCost,
            ['base_amount' => 60000, 'growth_pct' => 2],
            [2028 => 48000.0],
        );

        $result = $this->project($this->scenario(), [$item]);
        $row = $result['rows'][0];

        $this->assertSame(48000.0, $row['values'][2028]);
        // 48,000 × 1.02 — not 60,000 × 1.02³
        $this->assertEqualsWithDelta(48960.0, $row['values'][2029], 0.01);
        $this->assertEqualsWithDelta(49939.2, $row['values'][2030], 0.01);
        $this->assertSame(
            [2026 => 'computed', 2027 => 'computed', 2028 => 'override', 2029 => 'computed', 2030 => 'computed'],
            $row['sources'],
        );
    }

    public function test_note_only_override_keeps_computed_value(): void
    {
        $item = $this->item(
            InsuranceLineItemKind::OngoingCost,
            ['base_amount' => 60000, 'growth_pct' => 2],
            [2027 => [null, 'Budget reset planned']],
        );

        $result = $this->project($this->scenario(), [$item]);
        $row = $result['rows'][0];

        $this->assertEqualsWithDelta(61200.0, $row['values'][2027], 0.01);
        $this->assertSame('computed', $row['sources'][2027]);
        $this->assertSame('Budget reset planned', $row['notes'][2027]);
    }

    public function test_cumulative_kinds_are_suffix_summed(): void
    {
        $item = $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 10000]);

        $result = $this->project($this->scenario(2026, 2029), [$item]);
        $row = $result['rows'][0];

        $this->assertSame(
            [2026 => 40000.0, 2027 => 30000.0, 2028 => 20000.0, 2029 => 10000.0],
            $row['cumulative'],
        );
        $this->assertSame($row['cumulative'], $result['totals']['ongoing_cost']);
        $this->assertSame($row['cumulative'], $result['insurance_needed']);
    }

    /**
     * The payout is paid once, at the death, and earns while the family draws
     * on it, so each later year of a recurring cost needs less than a dollar
     * at the death: $10,000 a year for three years at 4% needs 10,000 +
     * 10,000/1.04 + 10,000/1.04² = $28,860.95, not $30,000.
     */
    public function test_recurring_kinds_are_discounted_by_the_return_on_the_payout(): void
    {
        $item = $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 10000]);

        $result = $this->project($this->scenario(2026, 2028, 4.0), [$item]);

        $this->assertSame([2026 => 28860.95, 2027 => 19615.38, 2028 => 10000.0], $result['insurance_needed']);
        // The undiscounted sum rides beside it, in the dollars each year is spent in.
        $this->assertSame([2026 => 30000.0, 2027 => 20000.0, 2028 => 10000.0], $result['insurance_needed_future']);
        $this->assertSame(28860.95, $result['summary']['current_need']);
        $this->assertSame(30000.0, $result['summary']['current_need_future']);
        $this->assertSame(4.0, $result['summary']['payout_return_pct']);
    }

    /** cost × (1+growth)^t ÷ (1+return)^t: growth equal to the return cancels it. */
    public function test_growth_and_the_payout_return_offset_each_other(): void
    {
        $item = $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 10000, 'growth_pct' => 4]);

        $result = $this->project($this->scenario(2026, 2028, 4.0), [$item]);

        $this->assertSame(30000.0, $result['insurance_needed'][2026]);
        $this->assertSame(31216.0, $result['insurance_needed_future'][2026]);
    }

    /**
     * Only the recurring kinds are discounted, and on both sides: a survivor's
     * income in later years is worth less at the death too. A cost at death, a
     * debt and an asset are each one amount in the death year.
     */
    public function test_one_time_needs_are_never_discounted_and_income_is(): void
    {
        $items = [
            $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 15000]),
            $this->item(InsuranceLineItemKind::Liability, ['base_amount' => 200000]),
            $this->item(InsuranceLineItemKind::Asset, ['base_amount' => 50000]),
            $this->item(InsuranceLineItemKind::AlternateIncome, ['base_amount' => 10000]),
        ];

        $result = $this->project($this->scenario(2026, 2027, 4.0), $items);

        $this->assertSame(15000.0, $result['totals']['cost_at_death'][2026]);
        $this->assertSame(200000.0, $result['totals']['liability'][2026]);
        $this->assertSame(50000.0, $result['totals']['asset'][2026]);
        $this->assertSame(19615.38, $result['totals']['alternate_income'][2026]);
        $this->assertSame(145384.62, $result['insurance_needed'][2026]);
        $this->assertSame(145000.0, $result['insurance_needed_future'][2026]);
    }

    public function test_point_in_time_kinds_count_only_their_own_year(): void
    {
        $items = [
            $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 5000]),
            $this->item(InsuranceLineItemKind::Asset, ['base_amount' => 1000]),
        ];

        $result = $this->project($this->scenario(2026, 2028), $items);

        $this->assertNull($result['rows'][0]['cumulative']);
        $this->assertSame([2026 => 4000.0, 2027 => 4000.0, 2028 => 4000.0], $result['insurance_needed']);
    }

    /**
     * Rising with inflation and being charged once are independent properties. A funeral
     * is a one-off cost in whichever year the death falls, and it still costs more in
     * 2030 than in 2026 — so a cost at death grows year over year, an override re-bases
     * the chain from there forward, and none of it is ever suffix-summed. The modal used
     * to hide the growth field for this kind, which made the second half unreachable.
     */
    public function test_a_cost_at_death_grows_and_rebases_without_ever_accumulating(): void
    {
        $item = $this->item(
            InsuranceLineItemKind::CostAtDeath,
            ['base_amount' => 20000, 'growth_pct' => 3],
            [2028 => 25000.0],
        );

        $result = $this->project($this->scenario(2026, 2030), [$item]);
        $row = $result['rows'][0];

        $this->assertEqualsWithDelta(20600.0, $row['values'][2027], 0.01);
        $this->assertSame(25000.0, $row['values'][2028]);
        // 25,000 × 1.03, not 20,000 × 1.03³ — the override re-bases the chain.
        $this->assertEqualsWithDelta(25750.0, $row['values'][2029], 0.01);
        $this->assertEqualsWithDelta(26522.5, $row['values'][2030], 0.01);

        // Still a one-off: each year's total is that year's value alone.
        $this->assertNull($row['cumulative']);
        $this->assertSame($row['values'], $result['totals']['cost_at_death']);
    }

    public function test_full_needs_equation_composes_all_kinds(): void
    {
        $items = [
            $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 100000]),
            $this->item(InsuranceLineItemKind::Liability, ['base_amount' => 30000]),
            $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 10000]),
            $this->item(InsuranceLineItemKind::Asset, ['base_amount' => 20000]),
            $this->item(InsuranceLineItemKind::AlternateIncome, ['base_amount' => 5000]),
        ];

        $result = $this->project($this->scenario(2026, 2028), $items);

        // needed[y] = 100,000 + 30,000 + ongoing suffix − 20,000 − income suffix
        $this->assertSame(
            [2026 => 125000.0, 2027 => 120000.0, 2028 => 115000.0],
            $result['insurance_needed'],
        );
    }

    public function test_need_clamps_at_zero_and_reports_self_insured_year(): void
    {
        $items = [
            $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 10000]),
            $this->item(InsuranceLineItemKind::Asset, [], [2028 => 1000000.0]),
        ];

        $result = $this->project($this->scenario(2026, 2029), $items);

        $this->assertSame(0.0, $result['insurance_needed'][2028]);
        $this->assertSame(0.0, $result['insurance_needed'][2029]);
        $this->assertSame(2028, $result['summary']['self_insured_year']);
    }

    public function test_self_insured_year_requires_zero_through_the_horizon(): void
    {
        // Assets vanish again in 2029, so the need pops back positive
        $items = [
            $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 10000]),
            $this->item(InsuranceLineItemKind::Asset, [], [2028 => 1000000.0, 2029 => 0.0]),
        ];

        $result = $this->project($this->scenario(2026, 2029), $items);

        $this->assertSame(0.0, $result['insurance_needed'][2028]);
        $this->assertGreaterThan(0, $result['insurance_needed'][2029]);
        $this->assertNull($result['summary']['self_insured_year']);
    }

    public function test_standalone_liability_amortizes_its_own_schedule(): void
    {
        // Same math as a linked debt: $12,000 at 0%, $1,000/mo from July
        $item = $this->item(InsuranceLineItemKind::Liability, [
            'base_amount' => 12000, 'apr_pct' => 0, 'monthly_payment' => 1000,
        ]);

        $result = $this->project($this->scenario(2026, 2029), [$item]);
        $row = $result['rows'][0];

        $this->assertSame([2026 => 12000.0, 2027 => 6000.0, 2028 => 0.0, 2029 => 0.0], $row['values']);
        $this->assertSame('computed', $row['sources'][2026]);
        $this->assertNull($row['cumulative']); // counts in the death year only
        $this->assertSame($row['values'], $result['insurance_needed']);
    }

    public function test_liability_without_terms_falls_back_to_growth_chain(): void
    {
        $item = $this->item(InsuranceLineItemKind::Liability, ['base_amount' => 5000]);

        $result = $this->project($this->scenario(2026, 2028), [$item]);

        $this->assertSame([2026 => 5000.0, 2027 => 5000.0, 2028 => 5000.0], $result['rows'][0]['values']);
    }

    /** A liability never grows, even when a writer other than the modal stored a rate on it. */
    public function test_liability_ignores_a_stored_growth_rate(): void
    {
        $item = $this->item(InsuranceLineItemKind::Liability, ['base_amount' => 5000, 'growth_pct' => 5]);

        $result = $this->project($this->scenario(2026, 2028), [$item]);

        $this->assertSame([2026 => 5000.0, 2027 => 5000.0, 2028 => 5000.0], $result['rows'][0]['values']);
    }

    public function test_override_beats_amortized_liability_for_its_own_year_only(): void
    {
        $item = $this->item(
            InsuranceLineItemKind::Liability,
            ['base_amount' => 12000, 'apr_pct' => 0, 'monthly_payment' => 1000],
            [2027 => 7500.0],
        );

        $result = $this->project($this->scenario(2026, 2028), [$item]);
        $row = $result['rows'][0];

        $this->assertSame([2026 => 12000.0, 2027 => 7500.0, 2028 => 0.0], $row['values']);
        $this->assertSame('override', $row['sources'][2027]);
    }

    public function test_account_linked_liability_carries_owed_balance_flat(): void
    {
        // A credit card owing $1,250 (negative ledger balance)
        $item = $this->item(InsuranceLineItemKind::Liability, [
            'linked_type' => 'account', 'linked_id' => 3, 'base_amount' => 99999,
        ]);

        $result = $this->project(
            $this->scenario(2026, 2028), [$item], [],
            null, null, collect([$this->account(3, -1250.0)]),
        );
        $row = $result['rows'][0];

        $this->assertSame([2026 => 1250.0, 2027 => 1250.0, 2028 => 1250.0], $row['values']);
        $this->assertSame('linked', $row['sources'][2026]);
        $this->assertFalse($row['link_broken']);
    }

    public function test_account_linked_liability_clamps_positive_balances_to_zero_owed(): void
    {
        $item = $this->item(InsuranceLineItemKind::Liability, [
            'linked_type' => 'account', 'linked_id' => 3,
        ]);

        $result = $this->project(
            $this->scenario(2026, 2027), [$item], [],
            null, null, collect([$this->account(3, 400.0)]),
        );

        $this->assertSame([2026 => 0.0, 2027 => 0.0], $result['rows'][0]['values']);
    }

    public function test_broken_account_link_falls_back_to_growth_and_is_flagged(): void
    {
        $item = $this->item(InsuranceLineItemKind::Liability, [
            'linked_type' => 'account', 'linked_id' => 42, 'base_amount' => 2000,
        ]);

        $result = $this->project($this->scenario(2026, 2027), [$item]);

        $this->assertTrue($result['rows'][0]['link_broken']);
        $this->assertSame(2000.0, $result['rows'][0]['values'][2026]);
    }

    public function test_linked_debt_row_follows_payoff_schedule(): void
    {
        // $12,000 at 0%, $1,000/mo from July: Jan 2027 = 6,000, paid off mid-2027
        $debt = (new DebtAccount)->forceFill([
            'id' => 7, 'name' => 'Mortgage', 'balance' => 12000, 'apr_pct' => 0, 'minimum_payment' => 1000,
        ]);
        $item = $this->item(InsuranceLineItemKind::Liability, [
            'linked_type' => 'debt_account', 'linked_id' => 7, 'base_amount' => 99999, 'growth_pct' => 5,
        ]);

        $result = $this->project($this->scenario(2026, 2029), [$item], [], collect([$debt]));
        $row = $result['rows'][0];

        $this->assertSame([2026 => 12000.0, 2027 => 6000.0, 2028 => 0.0, 2029 => 0.0], $row['values']);
        $this->assertSame('linked', $row['sources'][2026]);
        $this->assertSame('linked', $row['sources'][2029]); // growth never resumes post-payoff
        $this->assertFalse($row['link_broken']);
    }

    public function test_override_beats_link_for_its_own_year_only(): void
    {
        $debt = (new DebtAccount)->forceFill([
            'id' => 7, 'name' => 'Mortgage', 'balance' => 12000, 'apr_pct' => 0, 'minimum_payment' => 1000,
        ]);
        $item = $this->item(
            InsuranceLineItemKind::Liability,
            ['linked_type' => 'debt_account', 'linked_id' => 7],
            [2027 => 9999.0],
        );

        $result = $this->project($this->scenario(2026, 2028), [$item], [], collect([$debt]));
        $row = $result['rows'][0];

        $this->assertSame([2026 => 12000.0, 2027 => 9999.0, 2028 => 0.0], $row['values']);
        $this->assertSame('override', $row['sources'][2027]);
        $this->assertSame('linked', $row['sources'][2028]);
    }

    public function test_broken_link_falls_back_to_growth_and_is_flagged(): void
    {
        $item = $this->item(InsuranceLineItemKind::Asset, [
            'linked_type' => 'account', 'linked_id' => 42, 'base_amount' => 1000, 'growth_pct' => 10,
        ]);
        // A liability's fallback carries flat: it never grows, linked or not.
        $liability = $this->item(InsuranceLineItemKind::Liability, [
            'linked_type' => 'debt_account', 'linked_id' => 42, 'base_amount' => 1000, 'growth_pct' => 10,
        ]);

        $result = $this->project($this->scenario(2026, 2028), [$item, $liability]);
        $rows = collect($result['rows'])->keyBy('name');
        $row = $rows[$item->name];
        $liabilityRow = $rows[$liability->name];

        $this->assertTrue($row['link_broken']);
        $this->assertEqualsWithDelta(1210.0, $row['values'][2028], 0.01);
        $this->assertSame('computed', $row['sources'][2026]);
        $this->assertTrue($liabilityRow['link_broken']);
        $this->assertSame(1000.0, $liabilityRow['values'][2028]);
    }

    public function test_linked_retirement_total_matches_future_value(): void
    {
        // Roth, so no retirement tax applies and the series is the plain
        // future value; the tax has its own tests below.
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => 'Roth IRA', 'balance' => 100000, 'monthly_contribution' => 500,
            'employer_match_monthly' => 0, 'expected_return_pct' => 6, 'tax_treatment' => 'roth',
        ]);
        $item = $this->item(InsuranceLineItemKind::Asset, ['linked_type' => 'retirement_total']);

        $result = $this->project($this->scenario(2026, 2028), [$item], [], null, collect([$account]));
        $row = $result['rows'][0];

        $retirement = new RetirementProjector;
        $this->assertSame(100000.0, $row['values'][2026]); // month offset 0 = balance
        // Jan 1 2027 is 6 months from July 2026
        $this->assertEqualsWithDelta(round($retirement->futureValue($account, 6), 2), $row['values'][2027], 0.01);
        $this->assertEqualsWithDelta(round($retirement->futureValue($account, 18), 2), $row['values'][2028], 0.01);
    }

    public function test_account_linked_asset_reads_the_positive_balance(): void
    {
        // The mirror of the liability case: an asset reads what is *in* the
        // account. Before the link matrix this pairing was refused outright, so
        // cash on hand could not be linked at all.
        $item = $this->item(InsuranceLineItemKind::Asset, [
            'linked_type' => 'account', 'linked_id' => 3, 'base_amount' => 99999,
        ]);

        $result = $this->project(
            $this->scenario(2026, 2027), [$item], [],
            null, null, collect([$this->account(3, 8400.0)]),
        );

        $this->assertSame([2026 => 8400.0, 2027 => 8400.0], $result['rows'][0]['values']);
        $this->assertFalse($result['rows'][0]['link_broken']);
    }

    public function test_one_account_linked_as_both_sides_does_not_share_a_cached_series(): void
    {
        // The link cache is keyed by kind as well as by target for exactly this:
        // an overdrawn account read as a liability and as an asset in the same
        // projection must not answer each other's question.
        $owed = $this->item(InsuranceLineItemKind::Liability, [
            'linked_type' => 'account', 'linked_id' => 3,
        ]);
        $held = $this->item(InsuranceLineItemKind::Asset, [
            'linked_type' => 'account', 'linked_id' => 3,
        ]);

        $result = $this->project(
            $this->scenario(2026, 2026), [$owed, $held], [],
            null, null, collect([$this->account(3, -1250.0)]),
        );

        $rows = collect($result['rows'])->keyBy('kind');
        $this->assertSame(1250.0, $rows['liability']['values'][2026]);
        $this->assertSame(0.0, $rows['asset']['values'][2026]);
    }

    public function test_a_pairing_outside_the_matrix_reads_as_a_broken_link(): void
    {
        // A row saved before the matrix existed: an alternate income drawing a
        // retirement *balance*, which the suffix sum would count once per
        // remaining year. It falls back to base x growth and is flagged.
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 500000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0,
        ]);
        $item = $this->item(InsuranceLineItemKind::AlternateIncome, [
            'linked_type' => 'retirement_total', 'base_amount' => 1000,
        ]);

        $result = $this->project(
            $this->scenario(2026, 2028), [$item], [], null, collect([$account]),
            null, $this->retirementPlan(),
        );

        $this->assertTrue($result['rows'][0]['link_broken']);
        $this->assertSame(1000.0, $result['rows'][0]['values'][2026]);
        // Three years of $1,000, not three years of $500,000
        $this->assertSame(3000.0, $result['rows'][0]['cumulative'][2026]);
    }

    public function test_retirement_drawdown_pays_nothing_until_the_retirement_year(): void
    {
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 400000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0,
        ]);
        $item = $this->item(InsuranceLineItemKind::AlternateIncome, [
            'linked_type' => 'retirement_income', 'withdrawal_pct' => 4,
        ]);

        // Retires in 2036; the horizon straddles it.
        $result = $this->project(
            $this->scenario(2034, 2038), [$item], [], null, collect([$account]),
            null, $this->retirementPlan(),
        );
        $row = $result['rows'][0];

        $this->assertSame(0.0, $row['values'][2034]);
        $this->assertSame(0.0, $row['values'][2035]);
        $this->assertEqualsWithDelta(16000.0, $row['values'][2036], 0.01);
        $this->assertEqualsWithDelta(16000.0, $row['values'][2038], 0.01);

        // Cumulative from a death year *before* retirement still counts only the
        // years that actually pay: 2036, 2037, 2038.
        $this->assertEqualsWithDelta(48000.0, $row['cumulative'][2034], 0.01);
        $this->assertEqualsWithDelta(16000.0, $row['cumulative'][2038], 0.01);
    }

    public function test_retirement_drawdown_defaults_to_four_percent(): void
    {
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 250000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0,
        ]);
        $item = $this->item(InsuranceLineItemKind::AlternateIncome, ['linked_type' => 'retirement_income']);

        $result = $this->project(
            $this->scenario(2040, 2040), [$item], [], null, collect([$account]),
            null, $this->retirementPlan(),
        );

        $this->assertEqualsWithDelta(10000.0, $result['rows'][0]['values'][2040], 0.01);
    }

    public function test_retirement_drawdown_without_a_plan_is_broken(): void
    {
        // No plan means no retirement year, so there is no answer to when the
        // drawdown starts — better flagged than silently paying from year one.
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 400000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0,
        ]);
        $item = $this->item(InsuranceLineItemKind::AlternateIncome, [
            'linked_type' => 'retirement_income', 'base_amount' => 500,
        ]);

        $result = $this->project($this->scenario(2026, 2027), [$item], [], null, collect([$account]));

        $this->assertTrue($result['rows'][0]['link_broken']);
        $this->assertSame(500.0, $result['rows'][0]['values'][2026]);
    }

    public function test_retirement_asset_stops_contributing_at_retirement(): void
    {
        // Contributions used to run for every horizon year, which had the user
        // paying into a 401(k) decades after retiring. They stop at the
        // retirement year; the balance keeps compounding.
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 100000, 'monthly_contribution' => 1000,
            'employer_match_monthly' => 0, 'expected_return_pct' => 6,
        ]);
        $item = $this->item(InsuranceLineItemKind::Asset, ['linked_type' => 'retirement_total']);
        $plan = $this->retirementPlan();

        $result = $this->project(
            $this->scenario(2046, 2046), [$item], [], null, collect([$account]),
            null, $plan,
        );

        $retirement = new RetirementProjector;
        $contributing = $retirement->monthsToRetirement($plan, $this->today);
        // Jan 1 2046 is 234 months from July 2026, well past the 2036 retirement
        $months = (2046 - 2026) * 12 - 6;

        $this->assertEqualsWithDelta(
            $retirement->valueAt($account, $months, $contributing),
            $result['rows'][0]['values'][2046],
            0.01,
        );
        // Strictly less than paying in the whole time, which is the defect fixed
        $this->assertLessThan(
            $retirement->futureValue($account, $months),
            $result['rows'][0]['values'][2046],
        );
    }

    public function test_retirement_links_count_pre_tax_accounts_after_the_retirement_tax(): void
    {
        // The retirement page counts a pre-tax pot after the plan's retirement
        // tax, since that is what can be spent. Both insurance links read the
        // same accounts, so they must agree with it, or the need is understated
        // by the tax.
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 400000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0, 'tax_treatment' => 'pre_tax',
        ]);
        $total = $this->item(InsuranceLineItemKind::Asset, ['linked_type' => 'retirement_total']);
        $income = $this->item(InsuranceLineItemKind::AlternateIncome, [
            'linked_type' => 'retirement_income', 'withdrawal_pct' => 4,
        ]);

        $result = $this->project(
            $this->scenario(2036, 2036), [$total, $income], [], null, collect([$account]),
            null, $this->retirementPlan(taxPct: 20),
        );
        $rows = collect($result['rows'])->keyBy('kind');

        $this->assertEqualsWithDelta(320000.0, $rows['asset']['values'][2036], 0.01);
        $this->assertEqualsWithDelta(12800.0, $rows['alternate_income']['values'][2036], 0.01);
    }

    public function test_retirement_tax_leaves_roth_and_taxable_accounts_whole(): void
    {
        $roth = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => 'Roth IRA', 'balance' => 100000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0, 'tax_treatment' => 'roth',
        ]);
        $taxable = (new RetirementAccount)->forceFill([
            'id' => 2, 'name' => 'Brokerage', 'balance' => 50000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0, 'tax_treatment' => 'taxable',
        ]);
        $preTax = (new RetirementAccount)->forceFill([
            'id' => 3, 'name' => '401(k)', 'balance' => 200000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0, 'tax_treatment' => 'pre_tax',
        ]);
        $item = $this->item(InsuranceLineItemKind::Asset, ['linked_type' => 'retirement_total']);

        $result = $this->project(
            $this->scenario(2030, 2030), [$item], [], null, collect([$roth, $taxable, $preTax]),
            null, $this->retirementPlan(taxPct: 25),
        );

        // 100,000 + 50,000 whole, and 200,000 x 0.75
        $this->assertEqualsWithDelta(300000.0, $result['rows'][0]['values'][2030], 0.01);
    }

    public function test_retirement_total_without_a_plan_taxes_at_the_default_rate(): void
    {
        // No plan means no rate on record; the rate a new plan starts at stands
        // in, so the figure does not jump the day the plan is created.
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 100000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0, 'tax_treatment' => 'pre_tax',
        ]);
        $item = $this->item(InsuranceLineItemKind::Asset, ['linked_type' => 'retirement_total']);

        $result = $this->project($this->scenario(2026, 2026), [$item], [], null, collect([$account]));

        $default = (float) (new RetirementPlan)->retirement_tax_rate_pct;
        $this->assertSame(15.0, $default);
        $this->assertEqualsWithDelta(85000.0, $result['rows'][0]['values'][2026], 0.01);
    }

    public function test_year_window_masks_the_row_outside_its_years(): void
    {
        $item = $this->item(InsuranceLineItemKind::OngoingCost, [
            'base_amount' => 10000, 'growth_pct' => 0,
            'start_year' => 2028, 'end_year' => 2029,
        ]);

        $result = $this->project($this->scenario(2026, 2030), [$item]);
        $row = $result['rows'][0];

        $this->assertSame(
            [2026 => 0.0, 2027 => 0.0, 2028 => 10000.0, 2029 => 10000.0, 2030 => 0.0],
            $row['values'],
        );
        $this->assertSame('out_of_window', $row['sources'][2026]);
        $this->assertSame('computed', $row['sources'][2028]);
        // Suffix sums see the masked years as zero, so a death in 2026 still
        // funds both windowed years and a death in 2030 funds none.
        $this->assertSame(20000.0, $row['cumulative'][2026]);
        $this->assertSame(0.0, $row['cumulative'][2030]);
    }

    public function test_year_window_keeps_growth_running_from_today(): void
    {
        // The mask is applied after the growth chain, so a cost charged in 2028
        // has inflated from today rather than starting fresh at start_year.
        $item = $this->item(InsuranceLineItemKind::CostAtDeath, [
            'base_amount' => 10000, 'growth_pct' => 10, 'start_year' => 2028,
        ]);

        $result = $this->project($this->scenario(2026, 2028), [$item]);

        $this->assertEqualsWithDelta(12100.0, $result['rows'][0]['values'][2028], 0.01);
    }

    public function test_year_window_beats_an_override(): void
    {
        // Outside its window the row does not exist, so a stale override must
        // not resurrect it — which is also why the grid draws no editor there.
        $item = $this->item(
            InsuranceLineItemKind::CostAtDeath,
            ['base_amount' => 1000, 'start_year' => 2028],
            [2026 => 5000.0],
        );

        $result = $this->project($this->scenario(2026, 2028), [$item]);

        $this->assertSame(0.0, $result['rows'][0]['values'][2026]);
        $this->assertSame('out_of_window', $result['rows'][0]['sources'][2026]);
    }

    public function test_a_link_that_owns_its_timing_ignores_the_year_window(): void
    {
        $account = (new RetirementAccount)->forceFill([
            'id' => 1, 'name' => '401(k)', 'balance' => 400000, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 0,
        ]);
        $item = $this->item(InsuranceLineItemKind::AlternateIncome, [
            'linked_type' => 'retirement_income', 'withdrawal_pct' => 4,
            // Stored years the controller would have cleared; the projector must
            // ignore them rather than intersect, so one question has one answer.
            'start_year' => 2050, 'end_year' => 2050,
        ]);

        $result = $this->project(
            $this->scenario(2036, 2037), [$item], [], null, collect([$account]),
            null, $this->retirementPlan(),
        );

        $this->assertEqualsWithDelta(16000.0, $result['rows'][0]['values'][2036], 0.01);
        $this->assertSame('linked', $result['rows'][0]['sources'][2036]);
    }

    public function test_retirement_link_with_no_accounts_is_broken(): void
    {
        $item = $this->item(InsuranceLineItemKind::Asset, [
            'linked_type' => 'retirement_total', 'base_amount' => 5000,
        ]);

        $result = $this->project($this->scenario(2026, 2027), [$item]);

        $this->assertTrue($result['rows'][0]['link_broken']);
        $this->assertSame(5000.0, $result['rows'][0]['values'][2026]);
    }

    public function test_policy_coverage_sums_overlaps_and_terms_are_inclusive(): void
    {
        $policies = [
            (new InsurancePolicy)->forceFill([
                'id' => 1, 'name' => 'Term A',
                'coverage_amount' => 100000, 'start_year' => 2026, 'end_year' => 2027,
            ]),
            (new InsurancePolicy)->forceFill([
                'id' => 2, 'name' => 'Term B',
                'coverage_amount' => 50000, 'start_year' => 2027, 'end_year' => 2029,
            ]),
        ];
        $item = $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 120000]);

        $result = $this->project($this->scenario(2026, 2029), [$item], $policies);

        $this->assertSame(
            [2026 => 100000.0, 2027 => 150000.0, 2028 => 50000.0, 2029 => 50000.0],
            $result['coverage'],
        );
        $this->assertSame(
            [2026 => 20000.0, 2027 => 0.0, 2028 => 70000.0, 2029 => 70000.0],
            $result['gap'],
        );
    }

    /**
     * Group term life through an employer is entered with a blank end year:
     * level cover from its start through the whole horizon, summed with any
     * dated term beside it, and its premium counted while it is in force.
     */
    public function test_a_term_policy_with_no_end_year_covers_every_year_from_its_start(): void
    {
        $policies = [
            (new InsurancePolicy)->forceFill([
                'id' => 1, 'name' => 'Employer Group Term', 'type' => 'term',
                'coverage_amount' => 250000, 'start_year' => 2027, 'end_year' => null,
                'annual_premium' => 120,
            ]),
            (new InsurancePolicy)->forceFill([
                'id' => 2, 'name' => 'Term 20', 'type' => 'term',
                'coverage_amount' => 100000, 'start_year' => 2026, 'end_year' => 2028,
            ]),
        ];
        $item = $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 300000]);

        $result = $this->project($this->scenario(2026, 2030), [$item], $policies);

        $this->assertSame(
            [2026 => 100000.0, 2027 => 350000.0, 2028 => 350000.0, 2029 => 250000.0, 2030 => 250000.0],
            $result['coverage'],
        );
        $this->assertSame(
            [2026 => 200000.0, 2027 => 0.0, 2028 => 0.0, 2029 => 50000.0, 2030 => 50000.0],
            $result['gap'],
        );
        // Not in force in 2026, so its premium is not yet counted.
        $this->assertSame(0.0, $result['plans'][0]['annual_premiums']);
    }

    public function test_whole_life_coverage_compounds_from_its_as_of_year_and_never_ends(): void
    {
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Whole Life', 'type' => 'whole_life',
            'coverage_amount' => 100000, 'start_year' => 2020, 'end_year' => null,
            'annual_increase_pct' => 2, 'coverage_as_of_year' => 2027,
        ]);
        $item = $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 120000]);

        $result = $this->project($this->scenario(2026, 2029), [$item], [$policy]);

        // Flat at the locked-in amount through the as-of year, then compounding
        $this->assertSame(
            [2026 => 100000.0, 2027 => 100000.0, 2028 => 102000.0, 2029 => 104040.0],
            $result['coverage'],
        );
    }

    public function test_whole_life_without_increase_rate_or_as_of_year_is_level_from_start(): void
    {
        $flat = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'WL flat', 'type' => 'whole_life',
            'coverage_amount' => 50000, 'start_year' => 2027, 'end_year' => null,
        ]);
        $growing = (new InsurancePolicy)->forceFill([
            'id' => 2, 'name' => 'WL no as-of', 'type' => 'whole_life',
            'coverage_amount' => 10000, 'start_year' => 2027, 'end_year' => null,
            'annual_increase_pct' => 10,
        ]);
        $item = $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 1000]);

        $result = $this->project($this->scenario(2026, 2028), [$item], [$flat, $growing]);

        // Neither covers 2026 (before start); without an as-of year the
        // increase compounds from the start year
        $this->assertSame(
            [2026 => 0.0, 2027 => 60000.0, 2028 => 61000.0],
            $result['coverage'],
        );
    }

    public function test_summary_reports_current_year_peak_and_premiums(): void
    {
        $items = [
            $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 10000]),
        ];
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Term', 'coverage_amount' => 25000,
            'start_year' => 2026, 'end_year' => 2030, 'annual_premium' => 480,
        ]);

        $result = $this->project($this->scenario(2026, 2029), $items, [$policy]);
        $summary = $result['summary'];

        $this->assertSame(2026, $summary['current_year']);
        $this->assertSame(40000.0, $summary['current_need']);
        $this->assertSame(25000.0, $summary['current_coverage']);
        $this->assertSame(15000.0, $summary['current_gap']);
        $this->assertSame(40000.0, $summary['peak_need']);
        $this->assertSame(2026, $summary['peak_year']);
        $this->assertSame(480.0, $summary['annual_premiums']);
        $this->assertSame('underinsured', $summary['status']);
        $this->assertNull($summary['self_insured_year']);
    }

    public function test_status_is_covered_when_coverage_meets_the_current_need(): void
    {
        $items = [$this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 10000])];
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Term', 'coverage_amount' => 10000,
            'start_year' => 2026, 'end_year' => 2030,
        ]);

        $result = $this->project($this->scenario(), $items, [$policy]);

        $this->assertSame('covered', $result['summary']['status']);
    }

    // ------------------------------------------------------ the coverage cliff

    public function test_a_term_ending_before_the_need_does_reports_the_cliff(): void
    {
        // $10,000 needed every year; a term that stops paying after 2027.
        $items = [$this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 10000])];
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Term', 'coverage_amount' => 10000,
            'start_year' => 2026, 'end_year' => 2027,
        ]);

        $summary = $this->project($this->scenario(2026, 2030), $items, [$policy])['summary'];

        // Covered today, and that is exactly what used to be the whole answer.
        $this->assertSame(0.0, $summary['current_gap']);
        $this->assertSame('coverage_runs_out', $summary['status']);
        $this->assertSame(2028, $summary['first_gap_year']);
        // Runs off the end of the horizon, so there is no closing year to name.
        $this->assertSame(2030, $summary['last_gap_year']);
        $this->assertSame(2030, $summary['end_year']);
        $this->assertSame(10000.0, $summary['peak_gap']);
    }

    public function test_a_shortfall_that_closes_again_names_its_last_year(): void
    {
        // Uncovered 2028-2029, then an asset clears the need from 2030.
        $items = [
            $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 10000]),
            $this->item(InsuranceLineItemKind::Asset, [], [2030 => 1000000.0]),
        ];
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Term', 'coverage_amount' => 10000,
            'start_year' => 2026, 'end_year' => 2027,
        ]);

        $summary = $this->project($this->scenario(2026, 2030), $items, [$policy])['summary'];

        $this->assertSame(2028, $summary['first_gap_year']);
        $this->assertSame(2029, $summary['last_gap_year']);
        $this->assertLessThan($summary['end_year'], $summary['last_gap_year']);
        // The window closing is the same fact the self-insured year states from
        // the need's side, and both are on the card at once.
        $this->assertSame(2030, $summary['self_insured_year']);
    }

    public function test_the_peak_gap_is_the_widest_year_not_the_first_or_the_last(): void
    {
        // A need that rises and falls again against level cover.
        $items = [$this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 10000], [
            2028 => 15000.0, 2029 => 40000.0, 2030 => 20000.0,
        ])];
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Term', 'coverage_amount' => 10000,
            'start_year' => 2026, 'end_year' => 2030,
        ]);

        $summary = $this->project($this->scenario(2026, 2030), $items, [$policy])['summary'];

        $this->assertSame(2028, $summary['first_gap_year']);
        $this->assertSame(2030, $summary['last_gap_year']);
        $this->assertSame(2029, $summary['peak_gap_year']);
        $this->assertSame(30000.0, $summary['peak_gap']);
    }

    public function test_cover_ending_after_the_need_does_is_not_a_cliff(): void
    {
        // The non-event, and the reason first_gap_year and self_insured_year can
        // share the Outlook tile: an asset clears the need from 2028 and the
        // term stops in 2029, so nothing is ever uncovered.
        $items = [
            $this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 10000]),
            $this->item(InsuranceLineItemKind::Asset, [], [2028 => 1000000.0]),
        ];
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Term', 'coverage_amount' => 10000,
            'start_year' => 2026, 'end_year' => 2029,
        ]);

        $summary = $this->project($this->scenario(2026, 2030), $items, [$policy])['summary'];

        $this->assertSame('covered', $summary['status']);
        $this->assertNull($summary['first_gap_year']);
        $this->assertNull($summary['last_gap_year']);
        $this->assertNull($summary['peak_gap_year']);
        $this->assertSame(0.0, $summary['peak_gap']);
        $this->assertSame(2028, $summary['self_insured_year']);
    }

    public function test_a_gap_open_today_reports_the_current_year_as_its_first(): void
    {
        // covers_through goes null here; first_gap_year stays meaningful, which
        // is why the summary states the fact from this side.
        $items = [$this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 40000])];
        $policy = (new InsurancePolicy)->forceFill([
            'id' => 1, 'name' => 'Term', 'coverage_amount' => 25000,
            'start_year' => 2026, 'end_year' => 2030,
        ]);

        $result = $this->project($this->scenario(2026, 2030), $items, [$policy]);

        $this->assertSame('underinsured', $result['summary']['status']);
        $this->assertSame(2026, $result['summary']['first_gap_year']);
        $this->assertNull($result['plans'][0]['covers_through']);
    }

    public function test_the_no_coverage_baseline_reports_the_whole_need_as_the_shortfall(): void
    {
        // No plan at all: gap is the need, so this is underinsured rather than a
        // cliff, and the cliff keys still describe the same series.
        $items = [$this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 10000])];

        $summary = $this->project($this->scenario(2026, 2028), $items)['summary'];

        $this->assertSame('underinsured', $summary['status']);
        $this->assertSame(2026, $summary['first_gap_year']);
        $this->assertSame(2028, $summary['last_gap_year']);
        $this->assertSame(10000.0, $summary['peak_gap']);
    }

    public function test_no_line_items_reports_no_items_status(): void
    {
        $result = $this->project($this->scenario(2026, 2027), []);

        $this->assertSame([], $result['rows']);
        $this->assertSame([2026 => 0.0, 2027 => 0.0], $result['insurance_needed']);
        $this->assertSame('no_items', $result['summary']['status']);
        $this->assertNull($result['summary']['peak_year']);
    }

    public function test_an_empty_scenario_is_never_self_insured(): void
    {
        // Its need is $0 in every year only because nothing has been entered,
        // which used to read as "Self-insured from 2026" beside a "Covered" tile
        // for a household nobody had described yet.
        $result = $this->project($this->scenario(2026, 2030), []);

        $this->assertNull($result['summary']['self_insured_year']);
        $this->assertNull($result['summary']['first_gap_year']);
    }

    public function test_zero_and_negative_growth(): void
    {
        $flat = $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 500]);
        $declining = $this->item(InsuranceLineItemKind::OngoingCost, ['base_amount' => 1000, 'growth_pct' => -10]);

        $result = $this->project($this->scenario(2026, 2028), [$flat, $declining]);

        $this->assertSame([2026 => 500.0, 2027 => 500.0, 2028 => 500.0], $result['rows'][0]['values']);
        $this->assertEqualsWithDelta(810.0, $result['rows'][1]['values'][2028], 0.01);
    }

    public function test_rows_are_grouped_by_kind_in_display_order(): void
    {
        $items = [
            $this->item(InsuranceLineItemKind::AlternateIncome),
            $this->item(InsuranceLineItemKind::CostAtDeath),
            $this->item(InsuranceLineItemKind::Liability),
            $this->item(InsuranceLineItemKind::Asset),
            $this->item(InsuranceLineItemKind::OngoingCost),
        ];

        $result = $this->project($this->scenario(2026, 2027), $items);

        $this->assertSame(
            ['cost_at_death', 'liability', 'ongoing_cost', 'asset', 'alternate_income'],
            array_column($result['rows'], 'kind'),
        );
    }

    public function test_current_year_clamps_to_the_horizon(): void
    {
        // Horizon entirely in the past relative to "today"
        $result = $this->project(
            $this->scenario(2019, 2024),
            [$this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 1000])],
        );

        $this->assertSame(2024, $result['summary']['current_year']);
    }

    /**
     * A plan whose policies are all on somebody else is reported at zero and
     * flagged, not dropped: the scenario's *active* plan can be exactly such a
     * plan, and the UI needs a row for its Active badge. It surrenders its chart
     * slot, so it still draws no line — and, crucially, it must not make the
     * top-level coverage/gap figures claim coverage that is not in force.
     */
    public function test_a_plan_covering_someone_else_is_reported_at_zero_rather_than_dropped(): void
    {
        $scenario = $this->scenario(2026, 2027);
        $insured = (new InsuredPerson)->forceFill(['id' => 1, 'name' => 'Insured']);
        $elsewhere = (new InsurancePolicyPlan)->forceFill(['id' => 7, 'name' => 'Partner only']);
        $elsewhere->setRelation('policies', collect([
            (new InsurancePolicy)->forceFill([
                'id' => 1, 'insured_id' => 2, 'type' => 'term', 'coverage_amount' => 900000,
                'start_year' => 2026, 'end_year' => 2027, 'annual_premium' => 1200,
            ]),
        ]));

        // That plan is the scenario's active one — the case the flag exists for.
        $scenario->insured_id = 1;
        $scenario->policy_plan_id = 7;
        $scenario->setRelation('insured', $insured);
        $scenario->setRelation('policyPlan', $elsewhere);

        $result = $this->projector->project(
            $scenario,
            collect([$this->item(InsuranceLineItemKind::CostAtDeath, ['base_amount' => 500000])]),
            collect([$elsewhere]),
            collect(), collect(), collect(), $this->today,
        );

        $plan = $result['plans'][0];
        $this->assertSame('Partner only', $plan['name']);
        $this->assertFalse($plan['covers_insured']);
        $this->assertNull($plan['slot']);
        $this->assertSame(0, $plan['policy_count']);
        $this->assertSame(0.0, $plan['current_coverage']);
        $this->assertSame(0.0, $plan['annual_premiums']);

        // Present in the list, but contributing nothing: the top-level figures
        // still read as no coverage in force, and Outlook is told as much.
        $this->assertSame(0.0, $result['coverage'][2026]);
        $this->assertSame($result['insurance_needed'], $result['gap']);
        $this->assertSame(0.0, $result['summary']['current_coverage']);
        $this->assertFalse($result['summary']['active_plan_covers_insured']);
        // The name still resolves, so Outlook can say *which* plan holds nothing.
        $this->assertSame('Partner only', $result['summary']['active_plan_name']);
    }
}
