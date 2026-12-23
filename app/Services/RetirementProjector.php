<?php

namespace App\Services;

use App\Enums\AssetClass;
use App\Enums\LifeStage;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Retirement\MilestoneContext;
use App\Retirement\MilestoneRegistry;
use App\Retirement\MilestoneTimeline;
use App\Retirement\ProjectionState;
use App\Support\PortfolioAllocation;
use App\Support\RetirementAssumptions;
use App\Support\RetirementOutlook;
use App\Support\ReturnSequence;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class RetirementProjector
{
    /**
     * The Overview's headline row, and the answer to *is this enough*.
     *
     * Everything judgemental here — the score, the status, the contribution
     * needed — comes from outlook() below, which walks the drawdown. It used to
     * come from a ratio of the projected pot to a target amount the user typed,
     * and that is the defect this shape exists to close: a target is a fact
     * about a text box, so a pot could hit it, be declared 200% healthy, and run
     * dry at 71 on the very same screen. See docs/retirement-rules.md.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  Collection<int, RetirementMilestone>|null  $milestones
     */
    public function project(
        RetirementPlan $plan,
        Collection $accounts,
        ?Carbon $today = null,
        ?Collection $milestones = null,
    ): array {
        $today ??= UserClock::today();

        $months = $this->monthsToRetirement($plan, $today);
        $outlook = $this->outlook($plan, $accounts, $milestones, $today);

        // Still the milestone-free closed form, because this is the *Accounts
        // tab's* per-row figure and a row is one account. A milestone that
        // moves a fraction of one holding into another has no per-account
        // answer to give — after retirement the accounts are one pot — so
        // asking the walk for it would invent a split it does not model.
        $perAccount = $accounts->map(fn (RetirementAccount $account) => [
            'id' => $account->id,
            'name' => $account->name,
            'future_value' => round($this->futureValue($account, $months), 2),
        ])->values();

        return [
            'months_to_retirement' => $months,
            'retirement_year' => $this->retirementYear($plan, $today),
            // The figure the score divides by: the user's own target where they
            // set one, the pot the drawdown needs where they did not.
            'target_amount' => $outlook->target(),
            'required_pot' => $outlook->requiredPot,
            'has_own_target' => $outlook->hasOwnTarget(),
            // The walk's answer, not the closed form's, so the headline pot and
            // the score that judges it come from one engine.
            'projected_total' => $outlook->projectedPot,
            'per_account' => $perAccount,
            'health_score' => $outlook->score(),
            'status' => $outlook->status(),
            'required_monthly_contribution' => $outlook->requiredContribution,
            'sustainable_spend_monthly' => $outlook->sustainableSpendMonthly,
            'depleted_year' => $outlook->depletedIndex === null
                ? null
                : $today->year + $outlook->depletedIndex,
            'outlook' => $outlook,
        ];
    }

    /**
     * Whether the money lasts, on the current course, as it stands today.
     *
     * The single place the retirement half of the app asks that question: the
     * Overview, the dashboard widget and four guidance rules all come through
     * here, so none of them can arrive at a different answer than the chart
     * they sit beside. It walks the same basis() the browser recomposes on
     * every slider drag, at the contribution the accounts actually receive and
     * the spend the user actually stated.
     *
     * Milestones are passed as models rather than as a built timeline because
     * every caller has the models and none of them wants the ceremony; the
     * registry is resolved rather than injected so `new RetirementProjector()`
     * keeps working, which several unit tests depend on.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  Collection<int, RetirementMilestone>|null  $milestones
     */
    public function outlook(
        RetirementPlan $plan,
        Collection $accounts,
        ?Collection $milestones = null,
        ?Carbon $today = null,
    ): RetirementOutlook {
        $today ??= UserClock::today();

        $assumptions = RetirementAssumptions::forCurrentCourse(
            $plan,
            $this->monthsToRetirement($plan, $today),
            $this->monthsToDeath($plan, $today),
            $this->blendedReturn($accounts),
        );

        $timeline = MilestoneTimeline::build(
            $milestones ?? new Collection,
            app(MilestoneRegistry::class),
            new MilestoneContext($today, $plan, $assumptions),
        );

        return RetirementOutlook::from(
            $this->basis($accounts, $assumptions, $timeline),
            (float) $accounts->sum('monthly_contribution'),
            $plan->annualSpend(),
            $plan->target_amount === null ? null : (float) $plan->target_amount,
        );
    }

    /**
     * Months from today until the plan's target retirement age, floored at 0.
     *
     * Extracted because the insurance needs projector has to ask the same
     * question — a retirement drawdown starts here, and contributions stop
     * here — and two derivations of one date is how they come to disagree.
     */
    public function monthsToRetirement(RetirementPlan $plan, ?Carbon $today = null): int
    {
        $today ??= UserClock::today();
        $ageMonths = (int) $plan->birth_date->diffInMonths($today);

        return max(0, $plan->target_retirement_age * 12 - $ageMonths);
    }

    public function retirementYear(RetirementPlan $plan, ?Carbon $today = null): int
    {
        $today ??= UserClock::today();

        return $today->copy()->addMonths($this->monthsToRetirement($plan, $today))->year;
    }

    public function futureValue(RetirementAccount $account, int $months): float
    {
        return $this->valueAt($account, $months, $months);
    }

    /**
     * Account value $months from now, with contributions running for only the
     * first $contributingMonths of them and the balance compounding throughout.
     *
     * The retirement page never needs the distinction — it projects to the
     * retirement date and stops. The insurance needs analysis does: it asks
     * what the accounts are worth in a death year that may be decades past
     * retirement, and paying in every month until then would have the user
     * contributing to a 401(k) at 95. Contributions stop at retirement; growth
     * does not.
     *
     * Withdrawals are deliberately not netted out here — a row that models
     * drawdown income says so with a retirement_income link, and subtracting
     * the same withdrawals from the balance as well would count them twice in
     * opposite directions. The two ways to count retirement are alternatives,
     * which is what the modal's double-count note says.
     */
    public function valueAt(RetirementAccount $account, int $months, int $contributingMonths): float
    {
        $i = $account->resolvedReturn() / 100 / 12;
        $p = (float) $account->monthly_contribution + $account->matchOn();
        $balance = (float) $account->balance;

        $paying = max(0, min($months, $contributingMonths));
        $coasting = max(0, $months - $paying);

        if ($i <= 0) {
            return $balance + $p * $paying;
        }

        $growth = pow(1 + $i, $paying);
        $atRetirement = $balance * $growth + $p * ($growth - 1) / $i;

        return $coasting === 0 ? $atRetirement : $atRetirement * pow(1 + $i, $coasting);
    }

    /**
     * The balance-weighted average expected return across the accounts, as a
     * nominal annual percentage.
     *
     * Weighted rather than averaged because a $400k account at 6% and a $2k
     * account at 1% do not describe a portfolio earning 3.5%. Falls back to the
     * plain average when there is no balance to weight by — a set of empty
     * accounts still states what the money *would* earn — and to zero when
     * there are no accounts at all.
     */
    public function blendedReturn(Collection $accounts): float
    {
        $totalBalance = (float) $accounts->sum('balance');

        if ($totalBalance > 0) {
            return $accounts->sum(
                fn (RetirementAccount $a) => $a->resolvedReturn() * (float) $a->balance,
            ) / $totalBalance;
        }

        return (float) ($accounts->avg(fn (RetirementAccount $a) => $a->resolvedReturn()) ?? 0);
    }

    /**
     * The whole portfolio as one stocks/bonds/cash mix, or null when it cannot
     * honestly be stated as one.
     *
     * Null unless **every** account states a mix, and that is deliberately
     * all-or-nothing rather than a best effort. A portfolio half described and
     * half assumed is not a portfolio anybody can reason about: treating the
     * silent accounts as cash would understate the risk, and dropping them from
     * the weighting would overstate it by describing only the part that
     * happened to be filled in. One unanswered account means the app does not
     * know the mix, and saying so is what the null is for — the caller then
     * falls back to the return-implied curve, which is exactly what every
     * account did before allocations existed.
     *
     * Balance-weighted, for the same reason blendedReturn() is: a $400k account
     * and a $2k account do not each contribute half of the portfolio's risk.
     * Falls back to weighting evenly when there is no balance to weight by.
     */
    public function blendedAllocation(Collection $accounts): ?PortfolioAllocation
    {
        if ($accounts->isEmpty() || $accounts->contains(fn (RetirementAccount $a) => $a->mix === null)) {
            return null;
        }

        $totalBalance = (float) $accounts->sum('balance');

        $weights = [];

        foreach (AssetClass::cases() as $class) {
            $weights[$class->value] = $accounts->sum(function (RetirementAccount $a) use ($class, $totalBalance) {
                $weight = $totalBalance > 0 ? (float) $a->balance / $totalBalance : 1.0;

                return $a->mix->weight($class) * $weight;
            });
        }

        return PortfolioAllocation::fromArray($weights);
    }

    /**
     * Months from today until the plan's life expectancy, floored at 0.
     *
     * The far end of the horizon, and the number that makes a drawdown answer
     * the only question worth asking of it. ROADMAP records this input as the
     * blocker for a real decumulation model; it is a column now.
     */
    public function monthsToDeath(RetirementPlan $plan, ?Carbon $today = null): int
    {
        $today ??= UserClock::today();
        $ageMonths = (int) $plan->birth_date->diffInMonths($today);

        return max(0, (int) $plan->life_expectancy * 12 - $ageMonths);
    }

    public function lifeStage(RetirementPlan $plan, ?Carbon $today = null): LifeStage
    {
        return LifeStage::fromMonths($this->monthsToRetirement($plan, $today));
    }

    /**
     * The reference implementation: a month-by-month walk of the whole
     * trajectory, contributions in and withdrawals out, clamped at zero.
     *
     * This is the honest engine, and it walks **money**. basis() below walks
     * the affine coefficients of the same trajectory, and
     * RetirementDrawdownTest asserts the two agree to the cent — which is what
     * lets the browser compose a curve from three arrays without a second copy
     * of the arithmetic being a second copy of the *rules*. The two loops are
     * deliberately kept separate rather than one being derived from the other,
     * because a guard test only proves something when the thing it checks
     * against was arrived at independently.
     *
     * What they *do* share is ProjectionState and every milestone handler: a
     * milestone only ever performs affine operations, and those degenerate to
     * plain money the moment the b coefficients are left at zero. So a
     * milestone kind is written once and both walks obey it. See
     * App\Retirement\ProjectionState.
     *
     * Contributions are split across accounts by their current weights, so
     * raising the slider funds each account in the proportion it is funded
     * today. The employer match follows each account's share of it, at the
     * account's match rate, up to its cap (ProjectionState::matchAt()), so a
     * contribution below the threshold collects only part of the match and a
     * contribution_change milestone moves the match with it.
     *
     * At retirement the accounts stop being separate. The pot is drawn down as
     * one balance, because a withdrawal order across accounts is a tax question
     * this app does not model, and inventing one would make the number look
     * more precise than it is. The one tax it does model is flat: a pre-tax
     * account enters the pot net of the retirement tax rate (ProjectionState::
     * merge()), which is pro rata by construction. The rate it earns is no longer a constant — a
     * milestone may step it, which is how "I moved to something safer at 75" is
     * said on this side of the line.
     *
     * A `$sequence` turns this walk into **one simulated market** rather than
     * the expected one: it supplies an additive monthly shock which is applied
     * *after* the timeline has run, so it rides on top of whatever rate is
     * current rather than replacing it and every milestone keeps meaning what it
     * said. Null — the default, and what every deterministic caller passes — is
     * byte-for-byte the behavior this method has always had, which is what
     * leaves RetirementDrawdownTest's oracle property untouched. See
     * App\Services\RetirementMonteCarlo and the Monte Carlo rule in
     * docs/retirement-rules.md.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array{years: list<float>, depleted_month: int|null, at_retirement: float}
     */
    public function simulate(
        Collection $accounts,
        RetirementAssumptions $assumptions,
        float $monthlyContribution,
        float $annualSpend,
        ?MilestoneTimeline $timeline = null,
        ?ReturnSequence $sequence = null,
    ): array {
        $timeline ??= MilestoneTimeline::empty();

        $months = $assumptions->yearCount() * 12 - 12;
        $retireAt = $assumptions->monthsToRetirement;

        $state = ProjectionState::seed($accounts, $assumptions, $this->contributionWeights($accounts));

        $growth = $assumptions->spendGrowthPct / 100;
        $monthlyGrowth = $growth <= -1 ? 0.0 : pow(1 + $growth, 1 / 12) - 1;

        // The figure entered is what retirement costs in *today's* money — the
        // estimator seeds it from what the user spends now — so it is inflated
        // to the retirement date before the first withdrawal is taken.
        $toRetirement = pow(1 + $growth, $retireAt / 12);

        if ($retireAt === 0) {
            $state->merge();
        }

        $timeline->applyAt(0, $state);

        $pot = $state->portfolioA();
        $atRetirement = $pot;
        $depletedAt = null;
        $years = [round($pot, 2)];

        for ($m = 1; $m <= $months; $m++) {
            // At the top of the month, so a rate set at 60 is the rate the
            // sixtieth year earns rather than the one after it.
            $timeline->applyAt($m, $state);

            // After the timeline, so a milestone sets the rate and the market
            // moves around it. The floor is -1: a month cannot lose more than
            // everything. Note it is *not* the max(0.0, ...) the old band edges
            // used — a losing year is the whole point of drawing a sequence.
            $shock = $sequence?->at($m) ?? 0.0;

            if ($m <= $retireAt) {
                foreach ($state->indexes() as $i) {
                    $state->a[$i] = $state->a[$i] * (1 + max(-1.0, $state->rates[$i] + $shock))
                        + $state->weights[$i] * $monthlyContribution * $state->contributionFactor
                        + $state->matchAt($i, $monthlyContribution);
                }

                $pot = array_sum($state->a);

                if ($m === $retireAt) {
                    $state->merge();
                    $atRetirement = $pot = $state->poolA;
                }
            } else {
                $inflated = $toRetirement * pow(1 + $monthlyGrowth, $m - $retireAt - 1);

                $withdrawal = ($annualSpend / 12 * $state->spendFactor + $state->spendDelta) * $inflated
                    - $state->incomeAt($m);

                $pot = $state->poolA * (1 + max(-1.0, $state->drawdownRate + $shock)) - $withdrawal;
                $state->poolA = $pot;

                if ($pot <= 0 && $depletedAt === null) {
                    $depletedAt = $m;
                }
            }

            if ($m % 12 === 0) {
                $years[] = round(max(0.0, $pot), 2);
            }
        }

        return [
            'years' => $years,
            'depleted_month' => $depletedAt,
            'at_retirement' => round($atRetirement, 2),
        ];
    }

    /**
     * The same trajectory as three year-by-year coefficient series, so that
     * balance(t) = a[t] + contribution * b[t] - annualSpend * d[t].
     *
     * The identity is exact rather than an approximation. Compounding is linear
     * in the money put in, and the drawdown recurrence
     * bal(k) = bal(k-1) * (1+j) - withdrawal is linear in the pot it starts
     * from and in the withdrawal it takes, so the whole path is affine in both
     * sliders at once. The browser evaluates that one line on every drag and
     * gets a figure the server would have produced, without a round trip and
     * without interpolating between samples.
     *
     * **This walks month by month rather than evaluating a closed form**, and
     * that is what milestones cost. The old spelling used two annuity formulas
     * and a growing-annuity factor with a removable singularity in it; neither
     * can express a rate that changes at 60, a fraction of one account moving
     * into another, or a pension starting at 67. A walk can express all three
     * and stays exactly affine while doing it, because every step is an affine
     * map: scale by (1+r), add a constant, move a fraction. The cost is
     * arithmetic — around 720 months by a handful of accounts per course — and
     * it is pure float work with no queries behind it.
     *
     * The old form's one genuine subtlety is preserved by construction rather
     * than by care: the accumulation pair is picked up at *exactly* the
     * retirement month rather than at the nearest year boundary, because the
     * walk simply arrives there. A retirement date is rarely a year boundary,
     * and rounding it to one used to threaten a kink up to six months from
     * where the person actually stops working.
     *
     * What it still costs: the clamp at zero is *not* in these coefficients,
     * because max(0, ...) is not affine. Whoever composes them applies it, and
     * the first year the composed value crosses zero is the depletion year.
     * That is the one rule the browser owns, and it is one line.
     *
     * `k` is the fourth coefficient and it answers the inverse question: what
     * $1 held at the retirement date is worth in year t. Dividing a shortfall
     * at the horizon by k[T] converts it back into a figure at the retirement
     * date, which is how RetirementOutlook derives the pot the plan actually
     * needs. It is zero before retirement — a dollar cannot be held at a date
     * that has not arrived.
     *
     * **Piecewise, because of the employer match.** A match is min(rate × C,
     * cap), and min() is not affine, so the identity holds one piece at a time:
     * between two contributions at which some account's match reaches its cap
     * (one per matched account per contribution factor the timeline sets) the
     * set of capped matches is fixed and the path is affine again. The
     * top-level a/b/a_at_retirement/b_at_retirement are the first piece, from
     * $0; `pieces` lists every piece with the contribution it starts `from`
     * and is present only when there is more than one. d and k do not depend
     * on the match and are shared. RetirementBasis::at() picks the piece for
     * a contribution, and the browser's pieceAt() mirrors it.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array{a: list<float>, b: list<float>, d: list<float>, k: list<float>, a_at_retirement: float, b_at_retirement: float, pieces?: list<array{from: float, a: list<float>, b: list<float>, a_at_retirement: float, b_at_retirement: float}>}
     */
    public function basis(
        Collection $accounts,
        RetirementAssumptions $assumptions,
        ?MilestoneTimeline $timeline = null,
    ): array {
        $timeline ??= MilestoneTimeline::empty();
        $weights = $this->contributionWeights($accounts);

        $breaks = $this->matchBreakpoints($accounts, $assumptions, $timeline, $weights);

        if ($breaks === []) {
            return $this->walkBasis($accounts, $assumptions, $timeline, $weights, 0.0);
        }

        $starts = [0.0, ...$breaks];
        $pieces = [];
        $first = null;

        foreach ($starts as $p => $from) {
            // A point strictly inside the piece decides which matches are
            // capped; past the last break, anything above it does.
            $inside = isset($starts[$p + 1]) ? ($from + $starts[$p + 1]) / 2 : $from * 2 + 1;
            $walk = $this->walkBasis($accounts, $assumptions, $timeline, $weights, $inside);

            $pieces[] = ['from' => $from] + array_intersect_key($walk, array_flip(['a', 'b', 'a_at_retirement', 'b_at_retirement']));
            $first ??= $walk;
        }

        return $first + ['pieces' => $pieces];
    }

    /**
     * Every contribution at which some account's match reaches its cap, over
     * the contributing months: sorted, distinct, positive.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  array<int, float>  $weights
     * @return list<float>
     */
    private function matchBreakpoints(
        Collection $accounts,
        RetirementAssumptions $assumptions,
        MilestoneTimeline $timeline,
        array $weights,
    ): array {
        $state = ProjectionState::seed($accounts, $assumptions, $weights);
        $points = [];

        for ($m = 0; $m <= $assumptions->monthsToRetirement; $m++) {
            $timeline->applyAt($m, $state);

            if ($m === 0) {
                continue;
            }

            foreach ($state->matchBreakpoints() as $point) {
                if (is_finite($point) && $point > 0) {
                    $points[(string) round($point, 6)] = round($point, 6);
                }
            }
        }

        $points = array_values($points);
        sort($points);

        return $points;
    }

    /**
     * One affine piece of the basis: the walk with each account's match
     * decided as capped or not by where $pieceAt sits.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  array<int, float>  $weights
     * @return array{a: list<float>, b: list<float>, d: list<float>, k: list<float>, a_at_retirement: float, b_at_retirement: float}
     */
    private function walkBasis(
        Collection $accounts,
        RetirementAssumptions $assumptions,
        MilestoneTimeline $timeline,
        array $weights,
        float $pieceAt,
    ): array {

        $months = $assumptions->yearCount() * 12 - 12;
        $retireAt = $assumptions->monthsToRetirement;

        $state = ProjectionState::seed($accounts, $assumptions, $weights);

        $growth = $assumptions->spendGrowthPct / 100;
        $monthlyGrowth = $growth <= -1 ? 0.0 : pow(1 + $growth, 1 / 12) - 1;
        $toRetirement = pow(1 + $growth, $retireAt / 12);

        if ($retireAt === 0) {
            $state->merge();
        }

        $timeline->applyAt(0, $state);

        $a = [$state->portfolioA()];
        $b = [$state->portfolioB()];
        $d = [$state->poolD];
        $k = [$state->poolK];

        // The pot at the *exact* retirement month, as its own (a, b) pair.
        // Every year-boundary figure above is read at a January, and a
        // retirement date almost never is one — so the target the health
        // score divides by is picked up here, where the walk actually arrives,
        // rather than at the nearest year. This is the same subtlety the
        // accumulation pair has always been careful about; it is now returned
        // instead of only being passed through.
        $atRetirement = null;

        if ($retireAt === 0) {
            $atRetirement = [$state->poolA, $state->poolB];
        }

        for ($m = 1; $m <= $months; $m++) {
            $timeline->applyAt($m, $state);

            if ($m <= $retireAt) {
                foreach ($state->indexes() as $i) {
                    $rate = 1 + $state->rates[$i];

                    // a carries the balances and a match already at its cap —
                    // everything that happens whether or not another cent goes
                    // in. b carries one dollar of monthly contribution, plus
                    // the match it earns while under the cap. Which of the two
                    // a match is in is fixed for the whole piece, which is
                    // what keeps the piece affine in C.
                    $capped = $state->matchCapped($i, $pieceAt);

                    $state->a[$i] = $state->a[$i] * $rate + ($capped ? $state->matchCap[$i] : 0.0);
                    $state->b[$i] = $state->b[$i] * $rate + $state->weights[$i] * $state->contributionFactor
                        + ($capped ? 0.0 : $state->matchSlope($i));
                }

                if ($m === $retireAt) {
                    $state->merge();
                    $atRetirement = [$state->poolA, $state->poolB];
                }
            } else {
                $inflated = $toRetirement * pow(1 + $monthlyGrowth, $m - $retireAt - 1);
                $carry = 1 + $state->drawdownRate;

                // A flat spend change and an income stream are constants, so
                // they belong to a; the share of the stated spend is the only
                // W-dependent term and so is the only one that touches d.
                $state->poolA = $state->poolA * $carry - $state->spendDelta * $inflated + $state->incomeAt($m);
                $state->poolB = $state->poolB * $carry;
                $state->poolD = $state->poolD * $carry + $state->spendFactor * $inflated / 12;
                // k rides the same carry and nothing else: it is one dollar
                // left in the pot, spending nothing and receiving nothing.
                $state->poolK = $state->poolK * $carry;
            }

            if ($m % 12 === 0) {
                $a[] = $state->portfolioA();
                $b[] = $state->portfolioB();
                $d[] = $state->poolD;
                $k[] = $state->poolK;
            }
        }

        $atRetirement ??= [$state->portfolioA(), $state->portfolioB()];

        return [
            'a' => $a,
            'b' => $b,
            'd' => $d,
            'k' => $k,
            'a_at_retirement' => $atRetirement[0],
            'b_at_retirement' => $atRetirement[1],
        ];
    }

    /**
     * How a dollar of monthly contribution is split across the accounts.
     *
     * By what each already receives, so moving the slider funds the portfolio
     * in the shape the user has already chosen. Evenly when nothing is being
     * contributed anywhere, since there is no shape to preserve and refusing to
     * answer would make the slider do nothing on exactly the accounts that most
     * need it.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array<int, float>
     */
    public function contributionWeights(Collection $accounts): array
    {
        $values = $accounts->values();
        $count = $values->count();

        if ($count === 0) {
            return [];
        }

        $total = (float) $values->sum('monthly_contribution');

        if ($total <= 0) {
            return array_fill(0, $count, 1 / $count);
        }

        return $values
            ->map(fn (RetirementAccount $a) => (float) $a->monthly_contribution / $total)
            ->all();
    }
}
