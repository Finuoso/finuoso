<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\MilestoneAnchor;
use App\Enums\PaymentTier;
use App\Enums\PayrollPart;
use App\Enums\RiskProfile;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Retirement\MilestoneContext;
use App\Retirement\MilestoneRegistry;
use App\Retirement\MilestoneTimeline;
use App\Support\MarketAssumptions;
use App\Support\PaymentCapacity;
use App\Support\RetirementAssumptions;
use App\Support\RetirementBasis;
use App\Support\RetirementCourse;
use App\Support\RetirementOutlook;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "What would contributing $C a month and spending $W a year actually buy?" —
 * the retirement counterpart of PaymentAxis, and named to match because it
 * plays the same role for the same reason.
 *
 * Read PaymentAxis's class docblock first; three of its four load-bearing
 * decisions carry over unchanged, and the fourth is the interesting difference.
 *
 * **Carried over.** Every course is drawn at the same monthly figure, so a
 * strategy's own suggested contribution is a *marker* on the axis and never a
 * lock on its series — two curves at different contributions are not a
 * comparison of strategies, they are a comparison of contributions. Figures
 * that get printed are inserted as exact samples rather than rounded onto a
 * neighboring step. And the funding bands come from PaymentCapacity, whose
 * blind() state draws no bands at all rather than guessing.
 *
 * **The difference: this axis does not sample its answer, it factors it.**
 * PaymentAxis runs a real simulation at every one of 64 payments because a debt
 * payoff is not a closed form. A retirement balance is: it is affine in both
 * the contribution and the spend at once, so one call to
 * RetirementProjector::basis() yields three coefficient series per course and
 * the browser composes any point on either axis exactly, with no round trip and
 * nothing interpolated. That is what makes *two* sliders affordable, where
 * sampling a two-dimensional grid of full balance curves would not be.
 *
 * The payload is therefore small and the grids below exist only to quantize the
 * sliders and place the bands and markers — they are not the shape of the
 * answer, which is continuous. RetirementDrawdownTest is what holds the
 * factoring honest; see the note there.
 */
class RetirementAxis
{
    /**
     * Slots 2..8 for strategies, matching the debt comparison table's palette
     * so a strategy keeps one color across the chart and the table. Slot 1 is
     * always the current course.
     */
    public const MAX_STRATEGY_SLOTS = 7;

    /**
     * The axis step ladder, shared with PaymentAxis for the same reason it
     * exists there: $25 and $250 read as monthly money and $2.50 does not.
     */
    private const STEPS = [5, 10, 25, 50, 100, 250, 500, 1000, 2500];

    public function __construct(
        private RetirementProjector $projector,
        private BudgetSummaryService $budgets,
        private MilestoneRegistry $milestoneTypes,
    ) {}

    /**
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  Collection<int, RetirementStrategy>  $strategies
     * @param  Collection<int, RetirementMilestone>|null  $milestones
     * @return array<string, mixed>
     */
    public function build(
        RetirementPlan $plan,
        Collection $accounts,
        Collection $strategies,
        PaymentCapacity $capacity,
        ?Collection $milestones = null,
        ?Carbon $today = null,
    ): array {
        $today ??= UserClock::today();
        $milestones ??= new Collection;

        $monthsToRetirement = $this->projector->monthsToRetirement($plan, $today);
        $horizon = $this->projector->monthsToDeath($plan, $today);
        $stage = $this->projector->lifeStage($plan, $today);

        $currentContribution = round(
            (float) $accounts->sum('monthly_contribution'),
            2,
        );

        $series = $this->series($plan, $accounts, $strategies, $milestones, $monthsToRetirement, $horizon, $today);
        $yearCount = $series === [] ? 1 : count($series[0]['a']);

        // The current course is always slot one, so its coefficients are right
        // here — which is why nothing on this page asks the projector for a
        // second opinion. It used to: contributionAxis() ran a whole extra
        // projection just to place one marker, and the two could in principle
        // have disagreed about the very figure the marker points at.
        $outlook = RetirementOutlook::from(
            $series[0],
            $currentContribution,
            $plan->annualSpend(),
            $plan->target_amount === null ? null : (float) $plan->target_amount,
        );

        // Where the spend handle opens, resolved before either axis is built,
        // because each axis needs a marker computed at the *other* one's
        // opening position and something has to be settled first.
        $spendOpening = $this->spendOpening($plan, $today);

        // A second outlook, at the handles' opening positions rather than at
        // the stored course. The two agree whenever a spend has been stored —
        // the handle opens on it — and differ only when none has, where this
        // one is the better answer: the handle still sits somewhere, so there
        // is a real requirement to state, while the stored outlook answers null
        // because nobody has *said* what retirement costs.
        //
        // Reusing RetirementOutlook rather than writing its two inverses out
        // again here is the point: this call is what the browser mirrors as the
        // handles move, so there is one arithmetic with two evaluators, the
        // arrangement compose() already has.
        $markerOutlook = RetirementOutlook::from(
            $series[0],
            $currentContribution,
            $spendOpening * 12,
            $plan->target_amount === null ? null : (float) $plan->target_amount,
        );

        // The timelines are working state, not payload: the whole $curve array
        // is handed to the browser through @js(), and a MilestoneTimeline
        // serializes to nothing anyone wants. Ticks are what survives.
        $ticks = $this->ticks($series, $today);

        foreach ($series as $i => $course) {
            unset($series[$i]['timeline']);
        }

        return [
            'years' => range($today->year, $today->year + $yearCount - 1),
            // The plan owner's birth year alone, not an age per year: the
            // chart's own x-axis tick labels are what turn this into "Age: xx"
            // under each year, so the two never disagree about which year they
            // mean.
            'birth_year' => $plan->birth_date->year,
            'stage' => $stage->value,
            // The line the curve has to clear: the pot the drawdown needs, or a
            // figure the reader set instead. Zero when there is no spend to
            // derive one from, which the chart already reads as "draw nothing".
            'target_amount' => round($outlook->target() ?? 0.0, 2),
            // The honest figure, always — so an override that undercuts it
            // never makes the true bar disappear from the chart. Equal to
            // target_amount whenever there is no override. See the
            // derived-target rule in docs/retirement-rules.md.
            'required_pot' => round($outlook->requiredPot ?? 0.0, 2),
            'retirement_year' => $this->projector->retirementYear($plan, $today),
            'contribution' => $this->contributionAxis($accounts, $strategies, $capacity, $currentContribution, $monthsToRetirement, $markerOutlook),
            'spend' => $this->spendAxis($plan, $monthsToRetirement, $today, $spendOpening, $markerOutlook),
            'series' => $series,
            // Where the trajectory changes, for the ticks under the x axis.
            'milestones' => $ticks,
        ];
    }

    /**
     * Every course on the chart, resolved but not yet projected: the current
     * course first, then every strategy.
     *
     * The one definition of what a course *is*. Both the payload below and the
     * simulation endpoint build from this, which is what keeps the per-course
     * timeline rule — a strategy that moves the retirement age moves every
     * retirement-anchored milestone with it — enforced in a single place.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  Collection<int, RetirementStrategy>  $strategies
     * @param  Collection<int, RetirementMilestone>  $milestones
     * @return list<RetirementCourse>
     */
    public function courses(
        RetirementPlan $plan,
        Collection $accounts,
        Collection $strategies,
        Collection $milestones,
        int $monthsToRetirement,
        int $horizon,
        Carbon $today,
    ): array {
        $blended = $this->projector->blendedReturn($accounts);

        // The whole portfolio as one mix, when every account has stated one.
        // Null is the ordinary state for anyone who has not filled them in, and
        // it is what keeps this course behaving exactly as it did before
        // allocations existed.
        $mix = $this->projector->blendedAllocation($accounts);

        // A fact on the situation is inherited by every course, exactly as the
        // one retirement-spend figure is: a pension the reader will draw is
        // true whichever way they invest, and leaving it off the strategies
        // would make the comparison between them dishonest.
        $situational = $milestones->filter(fn ($m) => $m->strategy_id === null)->values();

        $current = RetirementAssumptions::forCurrentCourse($plan, $monthsToRetirement, $horizon, $blended);

        // The current course states no risk profile — it is the accounts as
        // they stand — so its σ is read off the preset curve at its own blended
        // return. It gets a fan even though it never got a band, and the
        // reversal is deliberate: a spread around a rate the user typed as fact
        // invented an uncertainty they had not expressed, but market volatility
        // is not an assumption of theirs to express. Their real money bounces
        // whether or not they said so, and this is the one line on the chart
        // drawn from it. See the Monte Carlo rule in docs/retirement-rules.md.
        //
        // Once the portfolio states a mix, that σ is read from the mix instead.
        // It is the better answer for the same reason the mix is: the curve
        // infers risk from a return, which cannot tell a bond-heavy account
        // from a stock-heavy one that happens to be assumed at the same rate.
        //
        // The *drawdown* σ is the same question asked of the other side of the
        // retirement date, and it gets the same two answers. The accounts' own
        // mixes cannot be reused for it — they describe how the money is
        // invested now and say nothing about what it moves to — so the situation
        // states that separately, and without one this falls back to the curve
        // exactly as it always did.
        $drawdownMix = $plan->drawdownMix;

        $courses = [new RetirementCourse(
            key: 'current',
            label: 'Current course',
            slot: 1,
            assumptions: $current,
            timeline: $this->timeline($situational, $plan, $current, $today),
            returnPct: round($blended, 2),
            volatility: $mix
                ? MarketAssumptions::volatilityFor($mix)
                : RiskProfile::volatilityForReturn($blended),
            drawdownVolatility: $drawdownMix
                ? MarketAssumptions::volatilityFor($drawdownMix)
                : RiskProfile::volatilityForReturn($current->postRetirementReturnPct),
            mix: $mix,
            drawdownMix: $drawdownMix,
        )];

        foreach ($strategies->take(self::MAX_STRATEGY_SLOTS)->values() as $i => $strategy) {
            // A strategy that moves the retirement age moves its own kink, so
            // each course carries its own offset rather than sharing the page's.
            $months = RetirementAssumptions::monthsToAge($plan, $strategy->retirementAge($plan), $today);

            $assumptions = RetirementAssumptions::forStrategy($strategy, $plan, $months, $horizon, $blended);
            $keeps = $strategy->risk_profile->keepsCurrentMix();

            // Where this course sits on the glide path. Its own retirement age,
            // not the situation's — a strategy that retires five years early is
            // five years further along the path, and holds the safer mix that
            // implies from the day it is proposed.
            $years = $months / 12;

            // Its own proposals layered on the situation's facts, and resolved
            // against *this* course's retirement date — which is the whole
            // reason a timeline is built per series rather than once per page.
            $own = $situational->concat(
                $milestones->filter(fn ($m) => (int) $m->strategy_id === (int) $strategy->id)->values(),
            );

            $courses[] = new RetirementCourse(
                key: 'strategy-'.$strategy->id,
                label: (string) $strategy->name,
                slot: $i + 2,
                assumptions: $assumptions,
                timeline: $this->timeline($own, $plan, $assumptions, $today),
                returnPct: round($strategy->expectedReturn($years) ?? $blended, 2),
                // "Keep my current mix" is the current course's investments at
                // this course's own date, so every risk figure is that course's.
                volatility: $keeps ? $courses[0]->volatility : $strategy->volatility($years),
                drawdownVolatility: $keeps ? $courses[0]->drawdownVolatility : $strategy->drawdownVolatility($years),
                mix: $keeps ? $mix : $strategy->mix ?? $strategy->risk_profile->allocation($years),
                drawdownMix: $keeps ? $drawdownMix : $strategy->drawdownMix ?? $strategy->risk_profile->drawdownAllocation(),
            );
        }

        return $courses;
    }

    /**
     * One course by the key the browser named it with, or null if there is no
     * such course.
     *
     * Null is what the simulation endpoint turns into a 404, so a strategy
     * belonging to another user is refused by simply never appearing in this
     * list — there is no second whitelist to keep in step.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  Collection<int, RetirementStrategy>  $strategies
     * @param  Collection<int, RetirementMilestone>  $milestones
     */
    public function course(
        string $key,
        RetirementPlan $plan,
        Collection $accounts,
        Collection $strategies,
        Collection $milestones,
        int $monthsToRetirement,
        int $horizon,
        Carbon $today,
    ): ?RetirementCourse {
        foreach ($this->courses($plan, $accounts, $strategies, $milestones, $monthsToRetirement, $horizon, $today) as $course) {
            if ($course->key === $key) {
                return $course;
            }
        }

        return null;
    }

    /**
     * One payload entry per course — the affine coefficients the browser
     * recomposes on every slider drag, plus the labels the comparison table
     * prints.
     *
     * There is no band here any more. It used to be two extra basis() calls per
     * strategy at expected ± spread, and the Monte Carlo fan replaced it; a
     * percentile is not affine in either slider, so it cannot ride along as
     * coefficients and is fetched on demand instead.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  Collection<int, RetirementStrategy>  $strategies
     * @return list<array<string, mixed>>
     */
    private function series(
        RetirementPlan $plan,
        Collection $accounts,
        Collection $strategies,
        Collection $milestones,
        int $monthsToRetirement,
        int $horizon,
        Carbon $today,
    ): array {
        $series = [];

        foreach ($this->courses($plan, $accounts, $strategies, $milestones, $monthsToRetirement, $horizon, $today) as $course) {
            $series[] = [
                'key' => $course->key,
                'label' => $course->label,
                'slot' => $course->slot,
                'retirement_offset' => $course->assumptions->retirementOffset(),
                // The calendar year this course retires in, counted the way
                // RetirementProjector::retirementYear() counts it for the
                // Outlook: today plus the months to retirement. The table used
                // to add the *rounded* offset to this year instead, which reads
                // 28 months from December as two years on — one year earlier
                // than the Outlook named for the same plan.
                'retirement_year' => $today->copy()->addMonths($course->assumptions->monthsToRetirement)->year,
                // What the comparison table prints beside each course. Carried
                // on the series rather than re-derived in the view, so the
                // figure named in the table is the figure the curve was drawn
                // from.
                'return_pct' => $course->returnPct,
                'timeline' => $course->timeline,
            ] + $this->projector->basis($accounts, $course->assumptions, $course->timeline);
        }

        return $series;
    }

    /**
     * @param  Collection<int, RetirementMilestone>  $milestones
     */
    private function timeline(
        Collection $milestones,
        RetirementPlan $plan,
        RetirementAssumptions $assumptions,
        Carbon $today,
    ): MilestoneTimeline {
        return MilestoneTimeline::build(
            $milestones,
            $this->milestoneTypes,
            new MilestoneContext($today, $plan, $assumptions),
        );
    }

    /**
     * The x-axis ticks, one per milestone per year it actually lands on.
     *
     * A situational milestone anchored to an age or a year resolves to the same
     * year on every course, so it collapses to **one** neutral tick — drawing
     * the same fact eight times over would say something about the strategies
     * that is not true. One anchored to *retirement* does not: a course that
     * retires at 62 moves it, so it keeps a tick per course, tinted to that
     * course's slot. The dedupe is therefore on (milestone, year) rather than
     * on the milestone alone, which is what makes both cases fall out.
     *
     * @param  list<array<string, mixed>>  $series
     * @return list<array<string, mixed>>
     */
    private function ticks(array $series, Carbon $today): array
    {
        $byMilestone = [];
        $offsets = [];
        $labels = [];

        foreach ($series as $course) {
            foreach ($course['timeline']->entries() as $entry) {
                $milestone = $entry['milestone'];
                $id = (int) $milestone->id;

                // Rounded, not floored. A milestone 239 months out is 19.9
                // years away, and flooring labeled it 2045 while the kink it
                // points at shows up at the *next* year sample — the notch and
                // the bend a year apart, which is worse than no notch. The
                // fractional offset goes along for the placement, the same
                // arrangement retirement_offset already has with its own marker.
                //
                // A calendar year is the exception, because the reader named
                // it: January 2030 is 37 months from a December, which rounds
                // to 2029. One already past fires now, so it reads as this year.
                $year = $milestone->anchor === MilestoneAnchor::Year
                    ? max($today->year, (int) $milestone->anchor_offset)
                    : $today->year + (int) round($entry['month'] / 12);

                $byMilestone[$id][$year][] = $course;
                $offsets[$id][$year] = $entry['month'] / 12;

                // A note is what the reader wrote about this milestone, so it
                // beats the kind's generic label wherever there is one.
                $labels[$id] ??= trim((string) $milestone->note) !== ''
                    ? trim((string) $milestone->note)
                    : ($this->milestoneTypes->has((string) $milestone->type)
                        ? $this->milestoneTypes->get((string) $milestone->type)->label()
                        : 'Milestone');
            }
        }

        $ticks = [];

        foreach ($byMilestone as $id => $years) {
            $agreed = count($years) === 1 && count(reset($years)) === count($series);

            foreach ($years as $year => $courses) {
                $ticks[] = [
                    'year' => $year,
                    'offset' => round($offsets[$id][$year], 3),
                    'label' => $labels[$id],
                    // A null slot says every course puts this in the same year,
                    // so it is a fact about the person rather than one
                    // strategy's own proposal, and it is drawn neutral.
                    'slot' => $agreed ? null : $courses[0]['slot'],
                    'key' => $agreed ? null : $courses[0]['key'],
                ];
            }
        }

        usort($ticks, fn (array $a, array $b) => [$a['year'], $a['label']] <=> [$b['year'], $b['label']]);

        return $ticks;
    }

    /**
     * The horizontal axis: how much goes in each month.
     *
     * The floor is zero, which is the one place this differs from the payment
     * axis in kind rather than degree — a debt has a contractual minimum below
     * which the course does not exist, and contributing nothing is always
     * available and is what a great many people are doing.
     *
     * $outlook here is the **marker** outlook, taken at the handles' opening
     * positions rather than at the stored course, because the "Makes the money
     * last" tick it places is a fact about wherever the *spend* handle is
     * sitting. The browser recomputes it from the same arithmetic as that
     * handle moves; this is only where it starts.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  Collection<int, RetirementStrategy>  $strategies
     * @return array<string, mixed>
     */
    private function contributionAxis(
        Collection $accounts,
        Collection $strategies,
        PaymentCapacity $capacity,
        float $current,
        int $monthsToRetirement,
        RetirementOutlook $outlook,
    ): array {
        $required = $outlook->requiredContribution;
        $match = $this->matchTerms($accounts);
        $unlinked = $accounts->whereNull('category_id');

        $anchors = array_filter([
            $current,
            $match['threshold'],
            $capacity->fundedCeiling(),
            $required,
            ...$strategies->map(fn (RetirementStrategy $s) => $s->suggestedContribution())->all(),
        ], fn ($v) => $v !== null && $v > 0);

        // A quarter clear of the highest thing anyone needs to point at, so the
        // most interesting marker is never pinned against the right edge.
        $top = max(200.0, ($anchors === [] ? 200.0 : max($anchors)) * 1.25);

        ['points' => $points, 'step' => $step] = $this->grid(0.0, $anchors, $top);
        [$zones, $tiers] = $this->zones($points, $capacity, $monthsToRetirement);

        $markers = [];

        if ($current > 0) {
            $markers[] = ['key' => 'current', 'payment' => $current, 'label' => 'What you contribute now'];
        }

        // Its position depends on the spend and not at all on the contribution
        // — C cancels out of the inverse — so it is the one marker on this axis
        // that the handle beside it never invalidates, and the one the *other*
        // handle always does. See the retirement-axis rule.
        if ($required !== null && $required > 0 && $required <= $top) {
            $markers[] = ['key' => 'required', 'payment' => round($required, 2), 'label' => 'Min to support spend'];
        }

        // Where the last account's match reaches its cap at today's split. Below
        // it some match is left unclaimed, and the line under the slider says
        // how much.
        if ($match['threshold'] !== null && $match['threshold'] <= $top) {
            $markers[] = ['key' => 'match', 'payment' => round($match['threshold'], 2), 'label' => 'Full employer match'];
        }

        if (! $capacity->blind() && $capacity->fundedCeiling() > 0 && $capacity->fundedCeiling() <= $top) {
            $markers[] = [
                'key' => 'funded',
                'payment' => round($capacity->fundedCeiling(), 2),
                'label' => 'What your budget covers',
            ];
        }

        foreach ($strategies->take(self::MAX_STRATEGY_SLOTS) as $strategy) {
            $suggested = $strategy->suggestedContribution();

            if ($suggested !== null && $suggested > 0 && $suggested <= $top) {
                $markers[] = [
                    'key' => 'strategy-'.$strategy->id,
                    'payment' => round($suggested, 2),
                    'label' => $strategy->name.' suggests',
                ];
            }
        }

        return [
            'floor' => 0.0,
            'top' => $points[count($points) - 1],
            'step' => $step,
            'points' => $points,
            'current' => $current,
            'selected' => $this->nearestIndex($points, $current),
            'zones' => $zones,
            'tiers' => array_map(fn (PaymentTier $t) => $t->value, $tiers),
            // Up to here the handle describes money already going in from
            // outside the budget, so no pool is paying for it. Null when a
            // linked line pays for some of it: the split is not known.
            'unbudgeted_to' => $current > 0 && $unlinked->count() === $accounts->count() ? $current : null,
            'markers' => $markers,
            'capacity' => $capacity->toArray(),
            // Per matched account, what a dollar on the slider adds in match
            // until the cap, so the browser can state the match left unclaimed
            // at any handle position: Σ max(0, cap − slope × C).
            'match' => $match,
            // The bands mean something different here than on a debt payment,
            // so the labels travel with the payload rather than being read off
            // PaymentTier — the same arrangement PaymentAxis uses for its
            // readout copy. The lowest band is not "your debt budget" but the
            // budget line that funds these accounts, and it starts at $0
            // because the contribution floor does.
            //
            // It used to read "What you already contribute", spanning $0 to the
            // current contribution — which the `current` marker two lines below
            // already states, in words, with a tick. A band that repeats a
            // marker is not a second reading of the axis; it is the same
            // reading twice, and it cost the light band its meaning as well.
            'tier_labels' => [
                PaymentTier::DebtBudget->value => 'Budgeted for retirement',
                // A verb the app cannot know is true once an account draws on no
                // budget line: a payroll deduction leaves before the income
                // this band measures. The band says what would fit there, not
                // what is being spent.
                PaymentTier::Unallocated->value => $unlinked->isEmpty()
                    ? 'Uses unallocated income'
                    : 'Fits within unallocated income',
                PaymentTier::SavingsPastTarget->value => 'Savings past your goal targets',
                PaymentTier::SavingsInGoals->value => 'Money inside your savings goals',
                PaymentTier::Unfunded->value => 'Beyond what we can see funding',
            ],
        ];
    }

    /**
     * The employer match as the contribution slider sees it: each matched
     * account's slope (its match rate × its share of a slider dollar) and cap,
     * and the slider figure at which every match is full. Today's terms; a
     * contribution_change milestone moves them later, in the walk.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array{terms: list<array{slope: float, cap: float}>, threshold: float|null}
     */
    private function matchTerms(Collection $accounts): array
    {
        $weights = $this->projector->contributionWeights($accounts);
        $terms = [];
        $threshold = null;

        foreach ($accounts->values() as $i => $account) {
            $slope = max(0.0, (float) $account->employer_match_rate_pct) / 100 * ($weights[$i] ?? 0.0);
            $cap = max(0.0, (float) $account->employer_match_monthly);

            if ($slope > 0 && $cap > 0) {
                $terms[] = ['slope' => round($slope, 8), 'cap' => $cap];
                $threshold = max($threshold ?? 0.0, $cap / $slope);
            }
        }

        return ['terms' => $terms, 'threshold' => $threshold === null ? null : round($threshold, 2)];
    }

    /**
     * Today's monthly expense budget, the figure the spend axis is anchored on.
     */
    private function budgetedMonthly(Carbon $today): float
    {
        $cashFlows = $this->budgets->totalsForYear($today->year)['cashFlows'];

        // Tax marked as coming out of a paycheck is not a cost of living, and
        // stops with the pay. Marked only, never by name, so a budget nobody
        // marked reads as it always has.
        $tax = (float) Budget::forUser()->where('year', $today->year)
            ->whereIn('category_id', Category::forUser()->where('payroll_part', PayrollPart::Tax)->select('id'))
            ->sum('amount');

        return round(max(0.0, (float) ($cashFlows[CashFlow::Expense->value] ?? 0) - $tax) / 12, 2);
    }

    /**
     * Where the spend handle opens: the stored figure, or today's budget.
     *
     * **Today's budget, because the axis is in today's money.** It used to open
     * on that budget *grown to the retirement year*, which is a figure in a
     * different currency to the one the slider measures — and pressing Save
     * then stored an already-inflated number that the projector inflated a
     * second time. On a $5,000 budget twenty-five years out at 2.5% that is a
     * plan to spend $17,183 a month in retirement-year dollars where the reader
     * meant $9,269, and every figure downstream — the required pot, the health
     * score, the deficit line, the depletion nudge — inherited the 1.85x.
     *
     * The grown figure is still worth showing and is still shipped, as
     * `inflation_factor`, for the live readout beside the handle. It is a fact
     * about the plan; it was never a position on this axis.
     */
    private function spendOpening(RetirementPlan $plan, Carbon $today): float
    {
        return $plan->retirement_spend_monthly === null
            ? $this->budgetedMonthly($today)
            : round((float) $plan->retirement_spend_monthly, 2);
    }

    /**
     * The vertical axis: what a year of retirement costs, **in today's money**.
     *
     * That unit is the whole of this method's difficulty and is worth stating
     * plainly, because nothing on the page said it for a long time and a marker
     * in the wrong currency sat here unnoticed as a result. The reader enters
     * what retirement costs *at today's prices*; `RetirementProjector` inflates
     * it to the retirement date and onward through retirement, per course, so
     * one figure compares honestly across strategies that stop at different
     * ages. See the spend rule in docs/retirement-rules.md for why storing a
     * retirement-date figure instead was rejected.
     *
     * Two markers, both real positions on that axis. Today's budget is what the
     * reader spends now, which is the most useful thing to plan against and the
     * one anchor they can actually judge. The sustainable figure is the exact
     * twin of the contribution axis's "Makes the money last" tick, and like it
     * is recomputed in the browser as the *opposing* handle moves — see the
     * retirement-axis rule.
     *
     * Everything here is *monthly*, matching the figure the user enters and the
     * budget it is seeded from. The projector works in annual spend, so the
     * page multiplies by twelve on its way in — one conversion, at the edge.
     *
     * @return array<string, mixed>
     */
    private function spendAxis(
        RetirementPlan $plan,
        int $monthsToRetirement,
        Carbon $today,
        float $current,
        RetirementOutlook $outlook,
    ): array {
        $budgetedMonthly = $this->budgetedMonthly($today);

        $growth = (float) $plan->spend_growth_pct / 100;

        $chosen = $plan->retirement_spend_monthly === null
            ? null
            : round((float) $plan->retirement_spend_monthly, 2);

        $sustainable = $outlook->sustainableSpendMonthly;

        $anchors = array_filter(
            [$budgetedMonthly, $chosen, $current, $sustainable],
            fn ($v) => $v !== null && $v > 0,
        );

        // 1.4x the highest thing worth pointing at. The grown budget used to be
        // one of those things and is not any more, which also stops the axis
        // reserving 85% more room than anything on it needs.
        $top = max(500.0, ($anchors === [] ? 500.0 : max($anchors)) * 1.4);

        ['points' => $points, 'step' => $step] = $this->grid(0.0, $anchors, $top);

        $markers = [];

        if ($budgetedMonthly > 0) {
            $markers[] = ['key' => 'today', 'payment' => $budgetedMonthly, 'label' => "Today's budget"];
        }

        if ($sustainable !== null && $sustainable > 0 && $sustainable <= $top) {
            $markers[] = [
                'key' => 'sustainable',
                'payment' => round($sustainable, 2),
                'label' => 'Max funding supports',
            ];
        }

        return [
            'floor' => 0.0,
            'top' => $points[count($points) - 1],
            'step' => $step,
            'points' => $points,
            'current' => $current,
            'chosen' => $chosen,
            'today_budget' => $budgetedMonthly,
            // What a dollar of today's spending costs by the retirement year.
            // The browser multiplies the handle by this to print the "about $X
            // a month by 2051" line beside it — the figure that used to be a
            // marker, restored to being a statement about the plan rather than
            // a place on the axis.
            'inflation_factor' => round(pow(1 + $growth, $monthsToRetirement / 12), 6),
            'selected' => $this->nearestIndex($points, $current),
            'markers' => $markers,
        ];
    }

    /**
     * An evenly stepped grid from $floor to at least $top, with every anchor
     * re-inserted as an exact sample.
     *
     * Lifted in shape from PaymentAxis::grid() and kept separate rather than
     * shared: that one caps at "pay the whole balance off in one month", a
     * ceiling with no retirement meaning, and threading a nullable cap through
     * a shared helper would make one method answer two questions. The step
     * ladder is the part worth keeping identical.
     *
     * @param  array<int, float>  $anchors
     * @return array{points: list<float>, step: float}
     */
    private function grid(float $floor, array $anchors, float $top): array
    {
        $top = max($top, $floor + 1);
        $span = $top - $floor;

        $step = null;

        foreach (self::STEPS as $candidate) {
            if ($span / $candidate <= 63) {
                $step = (float) $candidate;

                break;
            }
        }

        $step ??= ceil($span / 63);

        $points = [];

        for ($value = $floor; $value <= $top + 0.005; $value += $step) {
            $points[] = round($value, 2);
        }

        foreach ($anchors as $anchor) {
            $anchor = round((float) $anchor, 2);

            if ($anchor >= $floor && $anchor <= $top) {
                $points[] = $anchor;
            }
        }

        $points = array_values(array_unique($points, SORT_NUMERIC));
        sort($points);

        return ['points' => $points, 'step' => $step];
    }

    /**
     * Contiguous funding bands over the contribution grid.
     *
     * Same collapse rule as the payment axis: once a point is Unfunded every
     * point above it is forced Unfunded too. There the reason was that draw ×
     * months is not monotone; here the savings tier's test is draw × months to
     * retirement, which *is* monotone, so the forcing is belt-and-braces rather
     * than load-bearing — and it stays, because a striped band would misread
     * either way and the rule costs one line.
     *
     * One thing is this axis's own. The contribution floor is zero, so with
     * nothing linked to the budget `budgetCeiling()` is zero too and
     * `tierAt(0.0)` still answers the budgeted tier — which would put a
     * zero-width band at the left edge and a "Budgeted for retirement" row in
     * the key strip for a budget line the user does not have. A band that is
     * absent has to be absent everywhere, so the tier is folded into its
     * neighbor rather than the zone being filtered afterwards: the chip reads
     * the same array, and a chip naming a band nobody can see is the same wrong
     * answer one step further on.
     *
     * @param  array<int, float>  $points
     * @return array{0: list<array<string, mixed>>, 1: list<PaymentTier>}
     */
    private function zones(array $points, PaymentCapacity $capacity, int $monthsToRetirement): array
    {
        if ($capacity->blind()) {
            return [[], array_fill(0, count($points), PaymentTier::DebtBudget)];
        }

        $tiers = [];
        $unfunded = false;

        foreach ($points as $point) {
            $tier = $unfunded
                ? PaymentTier::Unfunded
                : $capacity->tierAt($point, max(1, $monthsToRetirement));

            if ($tier === PaymentTier::DebtBudget && $capacity->debtBudget === null) {
                $tier = PaymentTier::Unallocated;
            }

            if ($tier === PaymentTier::Unfunded) {
                $unfunded = true;
            }

            $tiers[] = $tier;
        }

        $zones = [];

        foreach ($tiers as $i => $tier) {
            $last = $zones === [] ? null : count($zones) - 1;

            if ($last !== null && $zones[$last]['tier'] === $tier->value) {
                $zones[$last]['to'] = $points[$i];

                continue;
            }

            $zones[] = [
                'tier' => $tier->value,
                'from' => $i === 0 ? $points[0] : $points[$i - 1],
                'to' => $points[$i],
            ];
        }

        return [$zones, $tiers];
    }

    /**
     * Evaluate one course's coefficient series at a contribution and a spend.
     *
     * balance(t) = a[t] + contribution * b[t] - annualSpend * d[t], clamped at
     * zero, with the first crossing reported as the depletion year.
     *
     * The clamp is deliberately *not* folded into the coefficients, because
     * max(0, ...) is not affine and folding it in would break the identity that
     * makes the whole payload work. Whoever composes applies it — this method
     * for anything rendered on the server, resources/js/retirement-chart.js for
     * anything the sliders repaint. Those are the only two places, they are one
     * line each, and RetirementDrawdownTest is what holds the coefficients
     * themselves honest.
     *
     * Zero is a crossing only once the pot has held money (or is drawn below
     * nothing): see RetirementOutlook::depletion(). `funded` is whether it ever
     * did.
     *
     * @param  array<string, mixed>  $series  one entry from build()['series']
     * @return array{balances: list<float>, depleted_index: int|null, funded: bool, at_retirement: float, peak: float}
     */
    public function compose(array $series, float $contribution, float $annualSpend): array
    {
        // The piece of a match-split basis this contribution sits in.
        $series = RetirementBasis::at($series, $contribution);

        $balances = [];
        $depleted = null;
        $held = false;

        foreach ($series['a'] as $k => $a) {
            $value = $a + $contribution * $series['b'][$k] - $annualSpend * $series['d'][$k];

            if ($k > 0 && $depleted === null && ($value < 0 || ($held && $value <= 0))) {
                $depleted = $k;
            }

            $held = $held || $value > 0;

            $balances[] = round(max(0.0, $value), 2);
        }

        // The pot at the *exact* retirement month, from the pair basis() picked
        // up where the walk actually arrived. This used to read the nearest
        // year boundary instead, which put the figure up to six months from the
        // date it claims to describe — and now that the same quantity is the
        // numerator of the health score, the table and the badge would have
        // been quoting two different pots on one screen.
        return [
            'balances' => $balances,
            'depleted_index' => $depleted,
            'funded' => $held,
            'at_retirement' => round(
                $series['a_at_retirement'] + $contribution * $series['b_at_retirement'],
                2,
            ),
            'peak' => $balances === [] ? 0.0 : max($balances),
        ];
    }

    /**
     * The nearest sampled point to a requested figure. Nothing between two
     * samples is a slider position the handle may rest on, so a stored value
     * snaps rather than sitting between ticks.
     *
     * @param  array<int, float>  $points
     */
    public function nearestIndex(array $points, ?float $value): int
    {
        if ($value === null || $points === []) {
            return 0;
        }

        $best = 0;
        $bestGap = abs($points[0] - $value);

        foreach ($points as $i => $point) {
            $gap = abs($point - $value);

            if ($gap < $bestGap) {
                $best = $i;
                $bestGap = $gap;
            }
        }

        return $best;
    }
}
