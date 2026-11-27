<?php

namespace Tests\Unit;

use App\DebtPlanning\ActionRegistry;
use App\Enums\PaymentTier;
use App\Models\DebtAccount;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use App\Services\PaymentAxis;
use App\Support\PaymentCapacity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The axis itself, asked the questions the Overview's card asks it — a whole
 * portfolio on one course, rather than the offer analyzer's one debt against
 * two. OfferAnalyzerTest already pins the band *shape* rules (contiguous,
 * ordered, gapless, no stripes); what is here is which band exists at all, and
 * why, since that is the half a reader notices going missing.
 */
class PaymentAxisTest extends TestCase
{
    private PaymentAxis $axis;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->axis = new PaymentAxis(
            new DebtPlanProjector(new DebtPayoffCalculator, new ActionRegistry(app())),
        );
        $this->today = Carbon::create(2026, 7, 1);
    }

    /** @return Collection<int, DebtAccount> */
    private function debts(array ...$overrides): Collection
    {
        $rows = $overrides === [] ? [[]] : $overrides;

        return collect($rows)->values()->map(fn (array $attributes, int $i) => (new DebtAccount)->forceFill(
            $attributes + [
                'id' => $i + 1,
                'name' => 'Debt '.($i + 1),
                'balance' => 6000,
                'apr_pct' => 18,
                'promo_apr_pct' => null,
                'promo_ends_on' => null,
                'deferred_interest' => false,
                'minimum_payment' => 150,
                'balance_target' => null,
                'pay_by_date' => null,
            ],
        ));
    }

    /** @param  array<int, array<string, mixed>>  $extraCourses */
    private function build(
        PaymentCapacity $capacity,
        array $options = [],
        array $extraCourses = [],
        ?Collection $debts = null,
    ): array {
        $courses = array_merge(
            [['key' => 'course', 'label' => 'Current course', 'slot' => 1, 'actions' => []]],
            $extraCourses,
        );

        $debts ??= $this->debts();

        return $this->axis->build(
            $debts,
            $courses,
            $capacity,
            round((float) $debts->sum(fn (DebtAccount $d) => (float) $d->balance), 2),
            $options,
            $this->today,
        );
    }

    /** @return array<int, string> */
    private function tiers(array $curve): array
    {
        return collect($curve['zones'])->pluck('tier')->all();
    }

    public function test_savings_draws_its_own_band_when_it_covers_the_draw(): void
    {
        // Committed $150, $240 of debt-line headroom, $150 unallocated: the
        // funded ceiling is $540 and the axis reaches past it. $12,000 saved is
        // enough to carry the draw for the whole payoff, so the tier exists.
        // $600 of the $12,000 is past a goal target, so both savings tiers are
        // reachable and the band splits where the spare money runs out. The
        // figure has to sit inside what the axis actually costs — this axis
        // tops out around $670/mo, i.e. a draw x months of roughly $1,300 — or
        // the spare pool covers every point and the deeper band never appears.
        $curve = $this->build(PaymentCapacity::make(2026, 150, 240, 150, 12000, 600));
        $tiers = $this->tiers($curve);

        $this->assertContains(PaymentTier::SavingsPastTarget->value, $tiers);
        $this->assertContains(PaymentTier::SavingsInGoals->value, $tiers);
    }

    public function test_savings_all_inside_goals_draws_only_the_deeper_band(): void
    {
        // The ordinary case: money is saved, none of it is spare. There is a
        // savings band and none of it claims to be money no goal wants.
        $curve = $this->build(PaymentCapacity::make(2026, 150, 240, 150, 12000, 0.0));
        $tiers = $this->tiers($curve);

        $this->assertContains(PaymentTier::SavingsInGoals->value, $tiers);
        $this->assertNotContains(PaymentTier::SavingsPastTarget->value, $tiers);
    }

    public function test_the_savings_band_is_absent_when_there_is_nothing_to_draw_on(): void
    {
        // Not the same statement as "you cannot afford this" — the copy on the
        // readout is what has to tell those apart, and it reads the null.
        $curve = $this->build(PaymentCapacity::make(2026, 150, 240, 150, null));

        $this->assertSame(
            [],
            array_filter($this->tiers($curve), fn (string $t) => PaymentTier::from($t)->fromSavings()),
        );
        $this->assertContains(PaymentTier::Unfunded->value, $this->tiers($curve));
        $this->assertNull($curve['capacity']['savings']);
        $this->assertNull($curve['capacity']['savings_past_target']);
    }

    public function test_a_savings_balance_the_payoff_outlasts_is_unfunded_not_savings(): void
    {
        // draw x months, not draw alone. $10/mo over the payoff is trivially
        // affordable at $12,000 saved and out of reach at $50, and no threshold
        // on the payment by itself can tell those two readers apart — which is
        // the whole reason tierAt() takes a month count.
        $curve = $this->build(PaymentCapacity::make(2026, 150, 240, 150, 50));

        $this->assertSame(
            [],
            array_filter($this->tiers($curve), fn (string $t) => PaymentTier::from($t)->fromSavings()),
        );
    }

    public function test_the_savings_pair_never_steps_back_up(): void
    {
        // The striping case, at the exact point it happens. draw x months is
        // not monotone in the payment: on this axis $650/mo costs $1,210 of
        // savings and $660/mo costs $1,200, because the extra payment buys a
        // whole month off the payoff. With $1,205 spare the honest per-point
        // answer is in-goals, then past-target, then in-goals — a striped band
        // no reader can act on. PaymentTier::rank() is what clamps it.
        $curve = $this->build(PaymentCapacity::make(2026, 150, 240, 150, 12000, 1205));
        $tiers = $this->tiers($curve);

        $previous = -1;
        foreach ($tiers as $tier) {
            $rank = PaymentTier::from($tier)->rank();
            $this->assertGreaterThanOrEqual($previous, $rank, 'the band stepped back up');
            $previous = $rank;
        }

        $this->assertContains(PaymentTier::SavingsInGoals->value, $tiers);
    }

    public function test_a_blind_capacity_draws_no_bands_at_all(): void
    {
        $curve = $this->build(PaymentCapacity::make(2026, 150, null, null, 12000));

        $this->assertSame([], $curve['zones']);
        $this->assertTrue($curve['capacity']['blind']);
    }

    public function test_the_ceilings_are_sampled_exactly_and_end_their_bands(): void
    {
        $curve = $this->build(PaymentCapacity::make(2026, 150, 240, 150, 12000));
        $byTier = collect($curve['zones'])->keyBy('tier');

        $this->assertContains(390.0, $curve['points'], 'the budget ceiling must be a real sample');
        $this->assertContains(540.0, $curve['points'], 'and so must the funded ceiling');
        $this->assertSame(390.0, $byTier[PaymentTier::DebtBudget->value]['to']);
        $this->assertSame(540.0, $byTier[PaymentTier::Unallocated->value]['to']);
    }

    public function test_todays_payment_is_sampled_exactly_not_snapped(): void
    {
        // 217.37 does not fall on any round step of this axis's grid, so
        // without anchoring it exactly, current_index would point at the
        // nearest sampled point instead — visibly apart from the "What you
        // pay now" marker drawn at the real, unsnapped figure beside it.
        $curve = $this->build(
            PaymentCapacity::make(2026, 150, 240, 150, 12000),
            ['current_payment' => 217.37],
        );

        $this->assertContains(217.37, $curve['points'], 'today\'s payment must be a real sample');
        $this->assertSame(217.37, $curve['points'][$curve['current_index']]);
    }

    public function test_a_course_carries_its_own_rollover_switch(): void
    {
        // The gap this closed: every course was simulated with rollover forced
        // on, so a plan's switch moved its comparison-table row and not its
        // line on the same page — and the baseline ignored the reader's own
        // course settings, so the impact row and the current-course card quoted
        // different month counts for one payment. Two debts, because a freed
        // payment needs somewhere to cascade *to* before the switch means
        // anything.
        $debts = $this->debts(['balance' => 6000], ['balance' => 2000]);

        $curve = $this->build(
            PaymentCapacity::make(2026, 300, 240, 150, 12000),
            [],
            [[
                'key' => 'no-rollover',
                'label' => 'Freed payments leave',
                'slot' => 2,
                'actions' => [],
                'settings' => ['rollover' => false],
            ]],
            $debts,
        );

        [$on, $off] = $curve['series'];

        $this->assertSame(
            $on['available_from'],
            $off['available_from'],
            'the floor is the committed total, which rollover cannot move',
        );

        $worse = 0;
        foreach ($curve['points'] as $i => $payment) {
            if ($on['values'][$i] === null || $off['values'][$i] === null) {
                continue;
            }

            $this->assertGreaterThanOrEqual(
                $on['values'][$i]['months'],
                $off['values'][$i]['months'],
                'a payment that leaves the plan can never pay the debts off sooner',
            );

            $worse = max($worse, $off['values'][$i]['months'] - $on['values'][$i]['months']);
        }

        $this->assertGreaterThan(0, $worse, 'the switch has to actually move the curve');
    }

    public function test_a_course_that_says_nothing_still_rolls_payments_over(): void
    {
        // The offer analyzer's two courses name no settings at all, so the
        // default is its whole contract with this method — pinned rather than
        // assumed, since the defaults live in project()'s signature where a
        // change would look local.
        $debts = $this->debts(['balance' => 6000], ['balance' => 2000]);

        $curve = $this->build(
            PaymentCapacity::make(2026, 300, 240, 150, 12000),
            [],
            [[
                'key' => 'explicit',
                'label' => 'Explicitly rolling',
                'slot' => 2,
                'actions' => [],
                'settings' => ['rollover' => true, 'min_cascade_apr' => 0],
            ]],
            $debts,
        );

        [$silent, $explicit] = $curve['series'];

        $this->assertSame($silent['values'], $explicit['values']);
    }

    public function test_an_opt_in_plan_series_does_not_repaint_the_bands(): void
    {
        // debt.axis_plans decides what is *drawn*, never what is affordable. Its
        // series can be slower than the current course, and zones() takes the
        // longest payoff among the courses it bands over — so without
        // band_series, flicking a display toggle moves the savings band.
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 12000);
        $lumpSum = [[
            'key' => 'plan-1',
            'label' => 'A plan',
            'slot' => 2,
            'actions' => [['type' => 'lump_sum', 'params' => ['debt_id' => 1, 'amount' => 1000]]],
        ]];

        $alone = $this->build($capacity, ['band_series' => [0]]);
        $withPlan = $this->build($capacity, ['band_series' => [0]], $lumpSum);

        $this->assertCount(2, $withPlan['series'], 'the plan is still drawn');
        $this->assertSame($alone['zones'], $withPlan['zones']);
        $this->assertSame($alone['tiers'], $withPlan['tiers']);
    }

    public function test_banding_over_every_course_stays_the_default(): void
    {
        // The analyzer's two courses are the two answers the reader is choosing
        // between, so its background has to be honest about both. Only the
        // Overview opts out.
        $capacity = PaymentCapacity::make(2026, 150, 240, 150, 12000);
        $slower = [[
            'key' => 'slower',
            'label' => 'Slower',
            'slot' => 2,
            'actions' => [['type' => 'lump_sum', 'params' => ['debt_id' => 1, 'amount' => -1000]]],
        ]];

        $banded = $this->build($capacity, [], $slower);
        $restricted = $this->build($capacity, ['band_series' => [0]], $slower);

        $this->assertCount(2, $banded['series']);
        $this->assertNotEmpty($banded['zones']);
        // Not an assertion about which is *larger* — only that the option is
        // read, and that leaving it off bands over the second course too.
        $this->assertSame($banded['zones'], $this->build($capacity, ['band_series' => [0, 1]], $slower)['zones']);
        $this->assertNotSame([], $restricted['zones']);
    }

    public function test_several_debts_sharing_one_capacity_still_band_from_the_floor(): void
    {
        // The portfolio shape the Overview asks about: the floor is the
        // engine's own committed figure across every debt, and the first band
        // starts there rather than at any one debt's minimum.
        $debts = $this->debts(
            ['minimum_payment' => 150],
            ['minimum_payment' => 60, 'balance' => 2400],
            ['minimum_payment' => 90, 'balance' => 3600],
        );

        $curve = $this->build(
            PaymentCapacity::make(2026, 300, 300, 1900, 12000),
            [],
            [],
            $debts,
        );

        $this->assertSame(300.0, $curve['floor']);
        $this->assertSame(PaymentTier::DebtBudget->value, $curve['zones'][0]['tier']);
        $this->assertSame(300.0, $curve['zones'][0]['from']);
    }
}
