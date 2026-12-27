<?php

namespace Tests\Unit;

use App\Enums\LifeStage;
use App\Enums\MilestoneAnchor;
use App\Enums\RetirementTaxTreatment;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Retirement\MilestoneContext;
use App\Retirement\MilestoneRegistry;
use App\Retirement\MilestoneTimeline;
use App\Services\RetirementProjector;
use App\Support\RetirementAssumptions;
use App\Support\RetirementBasis;
use App\Support\RetirementOutlook;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The decumulation half of the engine, and the identity the browser rests on.
 *
 * simulate() is the reference: an ordinary month-by-month walk anyone can read.
 * basis() restates it as three coefficient series so the chart can recompose a
 * curve on every slider drag without a round trip. The first test below is the
 * load-bearing one — if the two ever disagree, the chart is drawing something
 * the server would not have produced, and no other test in the suite would
 * notice.
 */
class RetirementDrawdownTest extends TestCase
{
    private RetirementProjector $projector;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projector = new RetirementProjector;
        $this->today = Carbon::create(2026, 7, 6);
    }

    private function plan(array $attributes = []): RetirementPlan
    {
        return (new RetirementPlan)->forceFill($attributes + [
            'birth_date' => '1986-07-06', // exactly 40 on $this->today
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'target_amount' => 1000000,
            'spend_growth_pct' => 2.5,
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function accounts(array $rows): Collection
    {
        return collect($rows)->map(fn (array $row, int $i) => (new RetirementAccount)->forceFill($row + [
            'id' => $i + 1,
            'name' => 'Account '.($i + 1),
            'balance' => 0,
            'monthly_contribution' => 0,
            'employer_match_monthly' => 0,
            'expected_return_pct' => 6,
        ]));
    }

    /**
     * A transient milestone — no database, the way PaymentAxis builds transient
     * debt plans so the projector cannot tell a hypothetical from a stored one.
     *
     * @param  array<string, mixed>  $params
     */
    private function milestone(
        string $type,
        array $params,
        MilestoneAnchor $anchor = MilestoneAnchor::Age,
        int $offset = 70,
        int $sort = 0,
        int $id = 1,
    ): RetirementMilestone {
        return (new RetirementMilestone)->forceFill([
            'id' => $id,
            'user_id' => 1,
            'strategy_id' => null,
            'type' => $type,
            'anchor' => $anchor,
            'anchor_offset' => $offset,
            'sort_order' => $sort,
            'params' => $params,
        ]);
    }

    /** @param  list<RetirementMilestone>  $milestones */
    private function timeline(
        RetirementPlan $plan,
        RetirementAssumptions $assumptions,
        array $milestones,
    ): MilestoneTimeline {
        return MilestoneTimeline::build(
            collect($milestones),
            app(MilestoneRegistry::class),
            new MilestoneContext($this->today, $plan, $assumptions),
        );
    }

    private function assumptions(array $overrides = []): RetirementAssumptions
    {
        return RetirementAssumptions::make(
            monthsToRetirement: $overrides['months'] ?? 300,
            horizonMonths: $overrides['horizon'] ?? 600,
            returnPct: $overrides['return'] ?? null,
            postRetirementReturnPct: $overrides['post'] ?? 4.5,
            spendGrowthPct: $overrides['growth'] ?? 2.5,
        );
    }

    /**
     * The fourth coefficient, and the one the target is derived through.
     *
     * k[t] is what $1 held at the retirement date is worth in year t: nothing
     * before the date, because a dollar cannot be held at a date that has not
     * arrived; exactly itself on the day; and compounding at the drawdown rate
     * after. Dividing a shortfall at the horizon by k gives the shortfall at
     * retirement, which is how RetirementOutlook turns "you end $400k under"
     * into "you needed $1.84M".
     */
    public function test_the_retirement_dollar_coefficient_anchors_at_the_date(): void
    {
        $accounts = $this->accounts([
            ['balance' => 100000, 'monthly_contribution' => 500, 'expected_return_pct' => 6],
        ]);

        // 300 months out, so the anchor lands exactly on year 25.
        $basis = $this->projector->basis($accounts, $this->assumptions());

        $this->assertSame(0.0, $basis['k'][0]);
        $this->assertSame(0.0, $basis['k'][24]);
        $this->assertSame(1.0, $basis['k'][25]);
        $this->assertGreaterThan(1.0, $basis['k'][26]);

        // 4.5% a year for the 25 years from retirement to the horizon.
        $this->assertEqualsWithDelta(pow(1 + 0.045 / 12, 300), $basis['k'][50], 0.01);
    }

    /**
     * The pot at retirement is picked up where the walk arrives, not at the
     * nearest January.
     *
     * simulate() has always captured it exactly; basis() now returns the same
     * moment as an (a, b) pair, and the health score's numerator is that pair.
     * A retirement date that is not a year boundary is the ordinary case, so
     * this is run on one: 306 months is 25 years and six.
     */
    public function test_the_at_retirement_pair_matches_the_walk(): void
    {
        $accounts = $this->accounts([
            ['balance' => 120000, 'monthly_contribution' => 600, 'employer_match_monthly' => 250, 'expected_return_pct' => 7],
            ['balance' => 38000, 'monthly_contribution' => 200, 'expected_return_pct' => 4.25],
        ]);

        $assumptions = $this->assumptions(['months' => 306]);

        foreach ([0.0, 450.0, 1200.0] as $contribution) {
            $walk = $this->projector->simulate($accounts, $assumptions, $contribution, 48000);
            $basis = $this->projector->basis($accounts, $assumptions);

            $this->assertEqualsWithDelta(
                $walk['at_retirement'],
                RetirementBasis::at($basis, $contribution)['a_at_retirement']
                    + $contribution * RetirementBasis::at($basis, $contribution)['b_at_retirement'],
                0.01,
                'the pair must name the same pot the walk stopped at',
            );
        }
    }

    /**
     * The guard. Compose the three coefficient series at a spread of slider
     * positions and demand the answer the month-by-month walk gives, to the
     * cent, in every year of the horizon.
     *
     * Deliberately run over accounts with *different* return rates and unequal
     * contributions, since a single-account portfolio would pass even if the
     * per-account weighting were wrong.
     */
    public function test_basis_composes_to_the_simulated_balance(): void
    {
        $accounts = $this->accounts([
            ['balance' => 120000, 'monthly_contribution' => 600, 'employer_match_monthly' => 250, 'expected_return_pct' => 7],
            ['balance' => 38000, 'monthly_contribution' => 200, 'employer_match_monthly' => 0, 'expected_return_pct' => 4.25],
            ['balance' => 9500, 'monthly_contribution' => 0, 'employer_match_monthly' => 0, 'expected_return_pct' => 2],
        ]);

        $assumptions = $this->assumptions();
        $basis = $this->projector->basis($accounts, $assumptions);

        foreach ([0.0, 250.0, 800.0, 2400.0] as $contribution) {
            foreach ([0.0, 24000.0, 60000.0, 145000.0] as $annualSpend) {
                $walk = $this->projector->simulate($accounts, $assumptions, $contribution, $annualSpend);

                foreach ($walk['years'] as $k => $expected) {
                    $piece = RetirementBasis::at($basis, $contribution);
                    $composed = max(0.0, $piece['a'][$k] + $contribution * $piece['b'][$k] - $annualSpend * $piece['d'][$k]);

                    $this->assertEqualsWithDelta(
                        $expected,
                        round($composed, 2),
                        0.01,
                        "year index {$k} at contribution {$contribution}, spend {$annualSpend}",
                    );
                }
            }
        }
    }

    /**
     * The same guard for accounts whose rate is **derived from a stated mix**
     * rather than typed.
     *
     * This is the load-bearing check on the allocation feature. The affine-basis
     * rule permits a time-varying per-account return, and an allocation-derived
     * rate is just a rate — resolved once, constant thereafter — so the identity
     * should survive untouched. If it ever does not, the module "must stop
     * composing and start asking", and this is where that would be found out
     * rather than on somebody's chart.
     */
    public function test_basis_composes_for_accounts_whose_rate_comes_from_a_mix(): void
    {
        $accounts = $this->accounts([
            [
                'balance' => 120000, 'monthly_contribution' => 600, 'employer_match_monthly' => 250,
                'expected_return_pct' => null,
                'allocation' => ['stocks' => 90, 'bonds' => 10, 'cash' => 0],
            ],
            [
                'balance' => 38000, 'monthly_contribution' => 200, 'employer_match_monthly' => 0,
                'expected_return_pct' => null,
                'allocation' => ['stocks' => 50, 'bonds' => 50, 'cash' => 0],
            ],
            // Mixed: one account still carrying a typed override beside two
            // derived ones, which is the state a half-migrated portfolio is in.
            [
                'balance' => 9500, 'monthly_contribution' => 0, 'employer_match_monthly' => 0,
                'expected_return_pct' => 2,
            ],
        ]);

        $assumptions = $this->assumptions();
        $basis = $this->projector->basis($accounts, $assumptions);

        foreach ([0.0, 250.0, 800.0, 2400.0] as $contribution) {
            foreach ([0.0, 24000.0, 60000.0, 145000.0] as $annualSpend) {
                $walk = $this->projector->simulate($accounts, $assumptions, $contribution, $annualSpend);

                foreach ($walk['years'] as $k => $expected) {
                    $piece = RetirementBasis::at($basis, $contribution);
                    $composed = max(0.0, $piece['a'][$k] + $contribution * $piece['b'][$k] - $annualSpend * $piece['d'][$k]);

                    $this->assertEqualsWithDelta(
                        $expected,
                        round($composed, 2),
                        0.01,
                        "year index {$k} at contribution {$contribution}, spend {$annualSpend}",
                    );
                }
            }
        }
    }

    /**
     * A derived account and one typed at the figure its mix blends to are the
     * same account as far as the engine is concerned. If these ever diverge,
     * some read site is still going to the raw column.
     */
    public function test_a_derived_rate_projects_identically_to_the_same_rate_typed(): void
    {
        $derived = $this->accounts([[
            'balance' => 120000, 'monthly_contribution' => 600, 'employer_match_monthly' => 0,
            'expected_return_pct' => null,
            'allocation' => ['stocks' => 50, 'bonds' => 50, 'cash' => 0],
        ]]);

        $typed = $this->accounts([[
            'balance' => 120000, 'monthly_contribution' => 600, 'employer_match_monthly' => 0,
            'expected_return_pct' => 6.5,
        ]]);

        $assumptions = $this->assumptions();

        $this->assertEqualsWithDelta(
            $this->projector->simulate($typed, $assumptions, 600.0, 48000.0)['years'],
            $this->projector->simulate($derived, $assumptions, 600.0, 48000.0)['years'],
            0.01,
        );
    }

    /**
     * The same guard with a **milestone-carrying timeline**, and the reason
     * basis() walks month by month instead of evaluating a closed form.
     *
     * Every kind is in play at once and two of them stack on one account, so a
     * handler that reached for a clamp, a min/max between two state values, or
     * anything else that is not an affine map would show up here as a
     * divergence rather than as a chart that is quietly wrong. This is the test
     * the affine-basis rule points at.
     */
    public function test_basis_composes_to_the_simulated_balance_with_milestones(): void
    {
        $accounts = $this->accounts([
            ['balance' => 320000, 'monthly_contribution' => 900, 'employer_match_monthly' => 300, 'expected_return_pct' => 8],
            ['balance' => 64000, 'monthly_contribution' => 300, 'employer_match_monthly' => 0, 'expected_return_pct' => 3.5],
        ]);

        $plan = $this->plan();
        $assumptions = $this->assumptions();

        $timeline = $this->timeline($plan, $assumptions, [
            // Two on one account, at different dates.
            $this->milestone('allocation_shift', [
                'from_account_id' => 1, 'to_account_id' => 2, 'percent' => 40,
            ], MilestoneAnchor::Age, 55, id: 1),
            $this->milestone('allocation_shift', [
                'from_account_id' => 1, 'to_name' => 'Short bonds', 'to_return_pct' => 2.5, 'percent' => 30,
            ], MilestoneAnchor::Retirement, -2, id: 2),

            $this->milestone('return_change', ['account_id' => null, 'return_pct' => 3.25],
                MilestoneAnchor::Retirement, 10, id: 3),

            $this->milestone('one_off', ['amount' => 180000, 'inflate' => true],
                MilestoneAnchor::Year, 2038, id: 4),
            $this->milestone('one_off', ['amount' => -42000, 'inflate' => false, 'account_id' => 2],
                MilestoneAnchor::Age, 58, id: 5),

            $this->milestone('income_stream', ['monthly_amount' => 2800, 'growth_pct' => 2.5],
                MilestoneAnchor::Age, 67, id: 6),
            $this->milestone('income_stream', [
                'monthly_amount' => 1500, 'growth_pct' => 0,
                'end_anchor' => 'age', 'end_offset' => 72,
            ], MilestoneAnchor::Age, 66, id: 7),

            $this->milestone('income_stream', ['monthly_amount' => 700, 'rises' => 'inflation'],
                MilestoneAnchor::Year, 2054, id: 13),

            $this->milestone('spend_change', ['mode' => 'share', 'share_pct' => 85],
                MilestoneAnchor::Age, 75, id: 8),
            $this->milestone('spend_change', ['mode' => 'amount', 'amount_monthly' => 600],
                MilestoneAnchor::Age, 82, id: 9),

            // A raise, then a stop: the factor scales b's accrual and the match
            // follows the stop, and the identity has to survive both.
            $this->milestone('contribution_change', ['percent' => 150],
                MilestoneAnchor::Age, 50, id: 10),
            $this->milestone('contribution_change', ['percent' => 0],
                MilestoneAnchor::Age, 60, id: 11),
            // After the 2038 inheritance's age (52) and before the stop, so a
            // one-off lands while the factor is raised.
            $this->milestone('contribution_change', ['percent' => 40],
                MilestoneAnchor::Age, 56, id: 12),
        ]);

        $basis = $this->projector->basis($accounts, $assumptions, $timeline);

        foreach ([0.0, 250.0, 1200.0, 3000.0] as $contribution) {
            foreach ([0.0, 30000.0, 72000.0, 160000.0] as $annualSpend) {
                $walk = $this->projector->simulate($accounts, $assumptions, $contribution, $annualSpend, $timeline);

                foreach ($walk['years'] as $k => $expected) {
                    $piece = RetirementBasis::at($basis, $contribution);
                    $composed = max(0.0, $piece['a'][$k] + $contribution * $piece['b'][$k] - $annualSpend * $piece['d'][$k]);

                    $this->assertEqualsWithDelta(
                        $expected,
                        round($composed, 2),
                        0.01,
                        "year index {$k} at contribution {$contribution}, spend {$annualSpend}",
                    );
                }
            }
        }
    }

    /**
     * The retirement tax keeps the identity: it is a per-account factor applied
     * once, where the accounts merge, so every coefficient carries it alike.
     *
     * Mixed treatments, and an allocation shift into a brand-new fund before
     * the merge, which inherits the treatment of the account it came from.
     */
    public function test_basis_composes_with_the_retirement_tax(): void
    {
        $accounts = $this->accounts([
            ['balance' => 210000, 'monthly_contribution' => 700, 'employer_match_monthly' => 200, 'expected_return_pct' => 7],
            ['balance' => 45000, 'monthly_contribution' => 300, 'expected_return_pct' => 5, 'tax_treatment' => RetirementTaxTreatment::Roth],
        ]);

        $plan = $this->plan();
        $assumptions = RetirementAssumptions::make(
            monthsToRetirement: 300,
            horizonMonths: 600,
            returnPct: null,
            postRetirementReturnPct: 4.5,
            spendGrowthPct: 2.5,
            retirementTaxPct: 18,
        );

        $timeline = $this->timeline($plan, $assumptions, [
            $this->milestone('allocation_shift', [
                'from_account_id' => 1, 'to_name' => 'Stable value', 'to_return_pct' => 3, 'percent' => 50,
            ], MilestoneAnchor::Retirement, -5, id: 1),
        ]);

        $basis = $this->projector->basis($accounts, $assumptions, $timeline);

        foreach ([0.0, 600.0, 2500.0] as $contribution) {
            foreach ([0.0, 48000.0, 120000.0] as $annualSpend) {
                $walk = $this->projector->simulate($accounts, $assumptions, $contribution, $annualSpend, $timeline);

                foreach ($walk['years'] as $k => $expected) {
                    $piece = RetirementBasis::at($basis, $contribution);
                    $composed = max(0.0, $piece['a'][$k] + $contribution * $piece['b'][$k] - $annualSpend * $piece['d'][$k]);

                    $this->assertEqualsWithDelta($expected, round($composed, 2), 0.01, "year index {$k}");
                }
            }
        }

        // And the tax does bite: untaxed, the same plan ends with more.
        $untaxed = $this->projector->basis($accounts, $this->assumptions(), $timeline);
        $this->assertLessThan(end($untaxed['a']), end($basis['a']));
    }

    /**
     * An empty timeline is the old engine, to the cent.
     *
     * basis() gave up two closed-form annuities and a growing-annuity factor to
     * gain a month-by-month walk; this is what says the trade cost nothing.
     * Hand-computed rather than compared against simulate(), so it would still
     * fail if *both* walks drifted together.
     */
    public function test_an_empty_timeline_reproduces_the_closed_form(): void
    {
        $accounts = $this->accounts([
            ['balance' => 100000, 'monthly_contribution' => 500, 'employer_match_monthly' => 100, 'expected_return_pct' => 6],
        ]);

        $assumptions = $this->assumptions(['months' => 120, 'horizon' => 240, 'post' => 4.5, 'growth' => 2.5]);
        // The piece the account's own $500 sits in: past $100, where the
        // dollar-for-dollar match reaches its $100 cap and becomes a constant.
        $basis = RetirementBasis::at($this->projector->basis($accounts, $assumptions), 500.0);

        $i = 0.06 / 12;
        $annuity = (pow(1 + $i, 120) - 1) / $i;

        // a at retirement: the balance compounded plus the match's annuity.
        $this->assertEqualsWithDelta(100000 * pow(1 + $i, 120) + 100 * $annuity, $basis['a'][10], 0.01);
        // b at retirement: one dollar a month, all of it landing in the one account.
        $this->assertEqualsWithDelta($annuity, $basis['b'][10], 0.01);
        // d is zero right up to the retirement date, and only then starts.
        $this->assertSame(0.0, $basis['d'][10]);
        $this->assertGreaterThan(0.0, $basis['d'][11]);
    }

    /**
     * The same identity where the drawdown return and the spend growth rate are
     * exactly equal — the removable singularity in the growing-annuity closed
     * form. Both default to plausible mid single digits, so a band edge landing
     * here is not exotic.
     */
    public function test_basis_holds_when_growth_equals_the_drawdown_return(): void
    {
        $accounts = $this->accounts([
            ['balance' => 250000, 'monthly_contribution' => 500, 'expected_return_pct' => 6],
        ]);

        $assumptions = $this->assumptions(['post' => 4.5, 'growth' => 4.5]);
        $basis = $this->projector->basis($accounts, $assumptions);
        $walk = $this->projector->simulate($accounts, $assumptions, 500.0, 48000.0);

        foreach ($walk['years'] as $k => $expected) {
            $piece = RetirementBasis::at($basis, 500.0);
            $composed = max(0.0, $piece['a'][$k] + 500.0 * $piece['b'][$k] - 48000.0 * $basis['d'][$k]);
            $this->assertEqualsWithDelta($expected, round($composed, 2), 0.01, "year index {$k}");
        }
    }

    /**
     * A zero return rate is a real setting — retirement_accounts defaults
     * expected_return_pct to 0, and the guidance catalog's 2.7 exists because
     * users leave it there. The annuity has its own branch for it in both
     * implementations, so the identity has to be checked on that branch too.
     */
    public function test_basis_holds_at_a_zero_return(): void
    {
        $accounts = $this->accounts([
            ['balance' => 50000, 'monthly_contribution' => 400, 'employer_match_monthly' => 100, 'expected_return_pct' => 0],
        ]);

        $assumptions = $this->assumptions(['post' => 0.0, 'growth' => 0.0]);
        $basis = $this->projector->basis($accounts, $assumptions);
        $walk = $this->projector->simulate($accounts, $assumptions, 400.0, 12000.0);

        foreach ($walk['years'] as $k => $expected) {
            $piece = RetirementBasis::at($basis, 400.0);
            $composed = max(0.0, $piece['a'][$k] + 400.0 * $piece['b'][$k] - 12000.0 * $basis['d'][$k]);
            $this->assertEqualsWithDelta($expected, round($composed, 2), 0.01, "year index {$k}");
        }
    }

    /**
     * Someone already retired: contributions never run, and the very first
     * withdrawal comes out of the opening balance.
     */
    public function test_basis_holds_when_already_retired(): void
    {
        $accounts = $this->accounts([
            ['balance' => 900000, 'monthly_contribution' => 0, 'expected_return_pct' => 5],
        ]);

        $assumptions = $this->assumptions(['months' => 0, 'horizon' => 300, 'post' => 4.0]);
        $basis = $this->projector->basis($accounts, $assumptions);
        $walk = $this->projector->simulate($accounts, $assumptions, 0.0, 54000.0);

        $this->assertSame(900000.0, $walk['years'][0]);

        foreach ($walk['years'] as $k => $expected) {
            $piece = RetirementBasis::at($basis, 0.0);
            $composed = max(0.0, $piece['a'][$k] + 0.0 * $piece['b'][$k] - 54000.0 * $basis['d'][$k]);
            $this->assertEqualsWithDelta($expected, round($composed, 2), 0.01, "year index {$k}");
        }
    }

    public function test_spending_more_than_the_pot_earns_depletes_it(): void
    {
        $accounts = $this->accounts([
            ['balance' => 400000, 'monthly_contribution' => 0, 'expected_return_pct' => 4],
        ]);

        $assumptions = $this->assumptions(['months' => 0, 'horizon' => 360, 'post' => 4.0]);
        $walk = $this->projector->simulate($accounts, $assumptions, 0.0, 80000.0);

        $this->assertNotNull($walk['depleted_month'], 'a pot drawn at 20% a year must run out');
        $this->assertSame(0.0, end($walk['years']));
    }

    public function test_a_pot_drawn_below_its_growth_never_depletes(): void
    {
        $accounts = $this->accounts([
            ['balance' => 2000000, 'monthly_contribution' => 0, 'expected_return_pct' => 5],
        ]);

        // 1% of a pot growing at 5%, with spending flat, cannot exhaust it.
        $assumptions = $this->assumptions(['months' => 0, 'horizon' => 360, 'post' => 5.0, 'growth' => 0.0]);
        $walk = $this->projector->simulate($accounts, $assumptions, 0.0, 20000.0);

        $this->assertNull($walk['depleted_month']);
        $this->assertGreaterThan(2000000, end($walk['years']));
    }

    /**
     * Spend is entered in today's money, so a retirement thirty years out
     * withdraws visibly more than the figure typed in. Without this the plan
     * understates the need by whatever inflation does over a working life.
     */
    public function test_spend_is_inflated_to_the_retirement_date(): void
    {
        $accounts = $this->accounts([
            ['balance' => 1000000, 'monthly_contribution' => 0, 'expected_return_pct' => 0],
        ]);

        $flat = $this->assumptions(['months' => 120, 'horizon' => 132, 'post' => 0.0, 'growth' => 0.0]);
        $inflating = $this->assumptions(['months' => 120, 'horizon' => 132, 'post' => 0.0, 'growth' => 3.0]);

        $flatWalk = $this->projector->simulate($accounts, $flat, 0.0, 60000.0);
        $inflatedWalk = $this->projector->simulate($accounts, $inflating, 0.0, 60000.0);

        // Ten years of 3% growth on the spending figure, drawn for one year.
        $this->assertLessThan(end($flatWalk['years']), end($inflatedWalk['years']));
    }

    /**
     * The match is worked out from the contribution: rate × contribution, up
     * to the cap. Below the threshold part of it is left unclaimed; above it
     * the cap holds whatever goes in.
     */
    public function test_employer_match_follows_the_contribution_up_to_its_cap(): void
    {
        $accounts = $this->accounts([
            ['balance' => 0, 'monthly_contribution' => 500, 'employer_match_monthly' => 200,
                'employer_match_rate_pct' => 50, 'expected_return_pct' => 0],
        ]);

        $assumptions = $this->assumptions(['months' => 12, 'horizon' => 12, 'post' => 0.0, 'growth' => 0.0]);

        // Nothing in, nothing matched.
        $walk = $this->projector->simulate($accounts, $assumptions, 0.0, 0.0);
        $this->assertSame(0.0, end($walk['years']));

        // $100/mo at 50% earns $50/mo of match, under the $200 cap.
        $walk = $this->projector->simulate($accounts, $assumptions, 100.0, 0.0);
        $this->assertSame(1800.0, end($walk['years']));

        // The threshold is $400/mo; past it the match stays at $200.
        $walk = $this->projector->simulate($accounts, $assumptions, 1000.0, 0.0);
        $this->assertSame(14400.0, end($walk['years']));
    }

    /**
     * The guard for the match: compose at contributions either side of every
     * break point, with a raise and a cut that each move the break point, and
     * demand the walk's answer to the cent. Two matched accounts at different
     * rates and caps, so the pieces interleave.
     */
    public function test_a_piecewise_basis_composes_to_the_walk_across_the_match_caps(): void
    {
        $accounts = $this->accounts([
            ['balance' => 40000, 'monthly_contribution' => 600, 'employer_match_monthly' => 300,
                'employer_match_rate_pct' => 50, 'expected_return_pct' => 7],
            ['balance' => 15000, 'monthly_contribution' => 200, 'employer_match_monthly' => 100,
                'employer_match_rate_pct' => 100, 'expected_return_pct' => 5],
            ['balance' => 9000, 'monthly_contribution' => 200, 'expected_return_pct' => 4],
        ]);

        $plan = $this->plan();
        $assumptions = $this->assumptions();
        $timeline = $this->timeline($plan, $assumptions, [
            $this->milestone('contribution_change', ['percent' => 150], MilestoneAnchor::Age, 50, id: 1),
            $this->milestone('contribution_change', ['percent' => 60], MilestoneAnchor::Age, 58, id: 2),
        ]);

        $basis = $this->projector->basis($accounts, $assumptions, $timeline);

        // Weights 0.6 / 0.2 / 0.2. Caps reached at 300 ÷ (0.5·0.6·f) and
        // 100 ÷ (1·0.2·f) for f in {1, 1.5, 0.6}: six break points.
        $this->assertCount(7, $basis['pieces']);
        $this->assertEqualsWithDelta(1000.0, $basis['pieces'][5]['from'], 0.001);

        foreach ([0.0, 300.0, 499.0, 500.0, 666.0, 900.0, 1000.0, 1400.0, 1700.0, 4000.0] as $contribution) {
            $piece = RetirementBasis::at($basis, $contribution);

            foreach ([0.0, 60000.0] as $annualSpend) {
                $walk = $this->projector->simulate($accounts, $assumptions, $contribution, $annualSpend, $timeline);

                foreach ($walk['years'] as $k => $expected) {
                    $composed = max(0.0, $piece['a'][$k] + $contribution * $piece['b'][$k] - $annualSpend * $piece['d'][$k]);
                    $this->assertEqualsWithDelta($expected, round($composed, 2), 0.01, "year {$k} at {$contribution}");
                }

                $this->assertEqualsWithDelta(
                    $walk['at_retirement'],
                    $piece['a_at_retirement'] + $contribution * $piece['b_at_retirement'],
                    0.01,
                );
            }
        }
    }

    /**
     * The required contribution is solved piece by piece, so a minimum below
     * the threshold no longer assumes the full match: the walk at the quoted
     * figure lands on zero.
     */
    public function test_the_required_contribution_is_solved_across_the_match_pieces(): void
    {
        $accounts = $this->accounts([
            ['balance' => 20000, 'monthly_contribution' => 300, 'employer_match_monthly' => 400,
                'employer_match_rate_pct' => 100, 'expected_return_pct' => 6],
        ]);

        $assumptions = $this->assumptions();
        $basis = $this->projector->basis($accounts, $assumptions);

        foreach ([12000.0, 20000.0, 45000.0, 90000.0] as $annualSpend) {
            $required = RetirementBasis::requiredContribution($basis, $annualSpend);
            $walk = $this->projector->simulate($accounts, $assumptions, $required, $annualSpend);

            $ending = RetirementBasis::at($basis, $required);
            $last = count($ending['a']) - 1;
            $this->assertEqualsWithDelta(
                0.0,
                $ending['a'][$last] + $required * $ending['b'][$last] - $annualSpend * $ending['d'][$last],
                0.5,
                "at spend {$annualSpend}",
            );
            $this->assertLessThan($annualSpend / 12, abs(end($walk['years'])));
        }

        // At this spend the answer sits below the $400 threshold, where the
        // match is only what goes in. The fixed-match reading — the last
        // piece, with all $400 counted at every contribution — quotes less,
        // and that is the minimum this replaced.
        $required = RetirementBasis::requiredContribution($basis, 12000.0);
        $this->assertLessThan(400.0, $required);
        $this->assertGreaterThan(0.0, $required);

        $full = end($basis['pieces']);
        $last = count($full['a']) - 1;
        $assumingFullMatch = (12000.0 * $basis['d'][$last] - $full['a'][$last]) / $full['b'][$last];
        $this->assertLessThan($required, $assumingFullMatch);
    }

    public function test_contribution_splits_by_current_weight(): void
    {
        $accounts = $this->accounts([
            ['balance' => 0, 'monthly_contribution' => 750, 'expected_return_pct' => 0],
            ['balance' => 0, 'monthly_contribution' => 250, 'expected_return_pct' => 0],
        ]);

        $assumptions = $this->assumptions(['months' => 12, 'horizon' => 12, 'post' => 0.0, 'growth' => 0.0]);
        $walk = $this->projector->simulate($accounts, $assumptions, 400.0, 0.0);

        // 75/25 of $400 for twelve months, and the split does not change the total.
        $this->assertSame(4800.0, end($walk['years']));
    }

    /**
     * With no contribution anywhere there is no shape to preserve, and the
     * slider must still do something — an even split rather than a refusal.
     */
    public function test_contribution_splits_evenly_when_nothing_is_contributed(): void
    {
        $accounts = $this->accounts([
            ['balance' => 0, 'monthly_contribution' => 0, 'expected_return_pct' => 0],
            ['balance' => 0, 'monthly_contribution' => 0, 'expected_return_pct' => 0],
        ]);

        $assumptions = $this->assumptions(['months' => 12, 'horizon' => 12, 'post' => 0.0, 'growth' => 0.0]);
        $walk = $this->projector->simulate($accounts, $assumptions, 600.0, 0.0);

        $this->assertSame(7200.0, end($walk['years']));
    }

    public function test_months_to_death_and_life_stage(): void
    {
        $plan = $this->plan();

        // 40 today, life expectancy 90 -> fifty years.
        $this->assertSame(600, $this->projector->monthsToDeath($plan, $this->today));
        $this->assertSame(LifeStage::Accumulating, $this->projector->lifeStage($plan, $this->today));

        $near = $this->plan(['target_retirement_age' => 44]);
        $this->assertSame(LifeStage::Approaching, $this->projector->lifeStage($near, $this->today));

        $done = $this->plan(['target_retirement_age' => 38]);
        $this->assertSame(LifeStage::Retired, $this->projector->lifeStage($done, $this->today));
        $this->assertSame(0, $this->projector->monthsToDeath($this->plan(['life_expectancy' => 30]), $this->today));
    }

    public function test_blended_return_weights_by_balance(): void
    {
        $accounts = $this->accounts([
            ['balance' => 300000, 'expected_return_pct' => 7],
            ['balance' => 100000, 'expected_return_pct' => 3],
        ]);

        $this->assertEqualsWithDelta(6.0, $this->projector->blendedReturn($accounts), 0.0001);

        // With nothing invested there is no weight, so the plain average stands.
        $empty = $this->accounts([
            ['balance' => 0, 'expected_return_pct' => 8],
            ['balance' => 0, 'expected_return_pct' => 4],
        ]);
        $this->assertEqualsWithDelta(6.0, $this->projector->blendedReturn($empty), 0.0001);

        $this->assertSame(0.0, $this->projector->blendedReturn(collect()));
    }

    /**
     * The two cancellations the browser's tracking markers rest on.
     *
     * "Makes the money last" appears on both sliders, and each tick is a fact
     * about the *opposing* handle — which is why each goes quietly wrong when
     * that handle moves, and why retirement-chart.js recomputes them instead of
     * letting them stand. Substituting `ending` into RetirementOutlook::from():
     *
     *     requiredContribution    = max(0, (W*d[last] - a[last]) / b[last])
     *     sustainableSpendMonthly = max(0, (a[last] + C*b[last]) / d[last]) / 12
     *
     * C is absent from the first and W from the second. These are the property
     * tests for exactly that, and they are what licenses a third evaluator of
     * this arithmetic living in JavaScript: an outlook change that broke either
     * independence would fail here rather than showing up as a tick drifting
     * away from the curve it points at.
     */
    public function test_the_required_contribution_does_not_depend_on_the_contribution(): void
    {
        $accounts = $this->accounts([['balance' => 250000, 'expected_return_pct' => 6]]);
        $basis = $this->projector->basis($accounts, $this->assumptions());

        $required = [];

        foreach ([0, 250, 900, 4000] as $contribution) {
            $required[] = RetirementOutlook::from($basis, (float) $contribution, 60000.0)
                ->requiredContribution;
        }

        foreach ($required as $answer) {
            $this->assertNotNull($answer);
            $this->assertEqualsWithDelta($required[0], $answer, 0.02);
        }

        // ...and it does move with the spend, which is the other half of the
        // claim: a marker that never moved at all would pass the loop above.
        $this->assertGreaterThan(
            $required[0],
            RetirementOutlook::from($basis, 900.0, 90000.0)->requiredContribution,
        );
    }

    public function test_the_sustainable_spend_does_not_depend_on_the_spend(): void
    {
        $accounts = $this->accounts([['balance' => 250000, 'expected_return_pct' => 6]]);
        $basis = $this->projector->basis($accounts, $this->assumptions());

        $sustainable = [];

        foreach ([0, 12000, 60000, 250000] as $annualSpend) {
            $sustainable[] = RetirementOutlook::from($basis, 900.0, (float) $annualSpend)
                ->sustainableSpendMonthly;
        }

        foreach ($sustainable as $answer) {
            $this->assertNotNull($answer);
            $this->assertEqualsWithDelta($sustainable[0], $answer, 0.02);
        }

        $this->assertGreaterThan(
            $sustainable[0],
            RetirementOutlook::from($basis, 3000.0, 60000.0)->sustainableSpendMonthly,
        );
    }
}
