<?php

namespace App\Services;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class InsuranceNeedsProjector
{
    public function __construct(
        private DebtPayoffCalculator $debtCalculator,
        private RetirementProjector $retirementProjector,
    ) {}

    /**
     * Needs analysis over the scenario horizon, where every year is a
     * candidate death year:
     *
     *   needed[y] = max(0,  Σ costAtDeath[y]
     *                     + Σ liability[y]
     *                     + Σ ongoingCost[t]     ÷ (1+r)^(t−y) for t = y..end
     *                     − Σ asset[y]
     *                     − Σ alternateIncome[t] ÷ (1+r)^(t−y) for t = y..end )
     *
     * where r is the scenario's return on the payout: the death benefit is paid
     * once, in year y, and earns r while the family draws on it, so a dollar
     * needed t − y years later costs 1/(1+r)^(t−y) of a dollar at the death.
     * Only the recurring (cumulative) kinds are discounted, and on both sides,
     * since a survivor's income arriving in 2040 is worth less at the death as
     * surely as a 2040 bill costs less. A cost at death, a liability and an
     * asset are each one amount *in* year y and are never discounted. The
     * undiscounted sum is kept beside it as `insurance_needed_future`: the same
     * years in the dollars they will be spent in.
     *
     * Per-row per-year values resolve override > series > base×growth, where
     * the series is the linked record's projection or — for a standalone
     * liability with payoff terms — the item's own amortization schedule.
     * Growth compounds from the previous year's *resolved* value — an
     * override re-bases the chain for the years after it. A liability never
     * grows, whatever its row says — its shape comes from being paid down, so a
     * termless one carries flat. On a series row an
     * override wins only its own year; the series takes back over the next.
     * A row's start_year/end_year window is applied *after* all of that and
     * beats every part of it, override included: outside its years the row does
     * not exist, so there is nothing to override. Applying it last is also what
     * keeps growth honest — tuition at 3% starting in 2042 has inflated from
     * today by the time it is charged, not from 2042.
     *
     * Every plan the user owns is projected, so they can be compared side by
     * side; the scenario's `policy_plan_id` names the *active* one, and that is
     * the plan `coverage`, `gap` and the summary speak for — the numbers that
     * are meant to describe reality rather than a quote.
     *
     * @param  Collection<int, InsuranceLineItem>  $lineItems  with yearOverrides loaded
     * @param  Collection<int, InsurancePolicyPlan>  $plans  with policies loaded
     * @param  Collection<int, DebtAccount>  $debts  link-resolution pool
     * @param  Collection<int, RetirementAccount>  $retirementAccounts  link-resolution pool
     * @param  Collection<int, Account>  $accounts  link-resolution pool
     * @param  RetirementPlan|null  $retirementPlan  supplies the retirement year the
     *                                               two retirement links turn on
     */
    public function project(
        InsuranceScenario $scenario,
        Collection $lineItems,
        Collection $plans,
        Collection $debts,
        Collection $retirementAccounts,
        Collection $accounts,
        ?Carbon $today = null,
        ?RetirementPlan $retirementPlan = null,
    ): array {
        $today ??= UserClock::today();
        $years = $scenario->years();

        $kindOrder = array_flip(array_column(InsuranceLineItemKind::cases(), 'value'));
        $sorted = $lineItems
            ->sortBy([
                fn (InsuranceLineItem $a, InsuranceLineItem $b) => $kindOrder[$a->kind->value] <=> $kindOrder[$b->kind->value],
                ['sort_order', 'asc'],
                ['name', 'asc'],
            ])
            ->values();

        $totals = [];
        foreach (InsuranceLineItemKind::cases() as $kind) {
            $totals[$kind->value] = array_fill_keys($years, 0.0);
        }
        $totalsFuture = $totals;
        $discount = 1 + (float) $scenario->payout_return_pct / 100;

        $rows = [];
        $linkCache = [];
        foreach ($sorted as $item) {
            $overrides = $item->yearOverrides->keyBy('year');
            [$series, $linkBroken] = $this->resolveSeries(
                $item, $debts, $retirementAccounts, $accounts, $years, $today, $retirementPlan, $linkCache,
            );

            // Resolve the raw (unrounded) value chain
            $values = [];
            $sources = [];
            $notes = [];
            $previous = null;
            // Read from the kind, not only the row: normalize() zeroes it on the
            // way in, and this is what holds for a row any other writer made.
            $growth = $item->kind === InsuranceLineItemKind::Liability ? 0.0 : (float) $item->growth_pct;
            foreach ($years as $year) {
                $override = $overrides->get($year);
                if ($override?->note !== null) {
                    $notes[$year] = $override->note;
                }

                if ($override?->amount !== null) {
                    $values[$year] = (float) $override->amount;
                    $sources[$year] = 'override';
                } elseif ($series !== null) {
                    $values[$year] = $series[$year];
                    $sources[$year] = $item->isLinked() ? 'linked' : 'computed';
                } elseif ($previous === null) {
                    $values[$year] = (float) $item->base_amount;
                    $sources[$year] = 'computed';
                } else {
                    $values[$year] = $previous * (1 + $growth / 100);
                    $sources[$year] = 'computed';
                }
                $previous = $values[$year];
            }

            // The year window, applied last so it beats the override too: a row
            // outside its years does not apply at all, and a stale override
            // must not resurrect it. The growth chain above already ran across
            // every year, so a windowed figure arrives inflated to the year it
            // is charged in rather than starting fresh at start_year.
            foreach ($years as $year) {
                if (! $item->appliesInYear($year)) {
                    $values[$year] = 0.0;
                    $sources[$year] = 'out_of_window';
                }
            }

            // Suffix sums for kinds the death benefit funds year-after-year:
            // discounted to the death year (what the payout must be), and
            // undiscounted (what those years add up to in their own dollars).
            $cumulative = null;
            $future = null;
            if ($item->kind->isCumulative()) {
                $cumulative = [];
                $future = [];
                $running = 0.0;
                $nominal = 0.0;
                foreach (array_reverse($years) as $year) {
                    $running = $values[$year] + $running / $discount;
                    $nominal += $values[$year];
                    $cumulative[$year] = round($running, 2);
                    $future[$year] = round($nominal, 2);
                }
                ksort($cumulative);
                ksort($future);
            }

            foreach ($years as $year) {
                $totals[$item->kind->value][$year] += $cumulative[$year] ?? $values[$year];
                $totalsFuture[$item->kind->value][$year] += $future[$year] ?? $values[$year];
            }

            $rows[] = [
                'id' => $item->id,
                'name' => $item->name,
                'kind' => $item->kind->value,
                'values' => array_map(fn (float $v) => round($v, 2), $values),
                'cumulative' => $cumulative,
                'sources' => $sources,
                'notes' => $notes,
                'link_broken' => $linkBroken,
            ];
        }

        $needed = [];
        $neededFuture = [];
        foreach ($years as $year) {
            $need = 0.0;
            $needFuture = 0.0;
            foreach (InsuranceLineItemKind::cases() as $kind) {
                $sign = $kind->isSubtracted() ? -1 : 1;
                $totals[$kind->value][$year] = round($totals[$kind->value][$year], 2);
                $need += $sign * $totals[$kind->value][$year];
                $needFuture += $sign * round($totalsFuture[$kind->value][$year], 2);
            }

            $needed[$year] = max(0.0, round($need, 2));
            $neededFuture[$year] = max(0.0, round($needFuture, 2));
        }

        $currentYear = min(max($today->year, $scenario->start_year), $scenario->end_year);
        $planSeries = $this->projectPlans(
            $plans, $scenario->policy_plan_id, $scenario->insured_id, $needed, $years, $currentYear,
        );

        // Absent from $planSeries means no plan is active — the "No coverage"
        // baseline, which is a choice rather than a gap in the data. An active
        // plan holding nothing for this insured is now *present* here, but its
        // own coverage is all-zero and its gap is the need, so both branches
        // report the same figures.
        $active = collect($planSeries)->firstWhere('active', true);
        $coverage = $active['coverage'] ?? array_fill_keys($years, 0.0);
        $gap = $active['gap'] ?? $needed;

        return [
            'years' => $years,
            'rows' => $rows,
            'totals' => $totals,
            'insurance_needed' => $needed,
            // The same need with nothing discounted: the recurring years summed
            // in the dollars they will be spent in. Context beside the need,
            // never compared with coverage, which pays out at the death.
            'insurance_needed_future' => $neededFuture,
            // The active plan's series, kept at the top level because the grid
            // footer, the Outlook card and the chart's headline all mean "the
            // plan I actually hold".
            'coverage' => $coverage,
            'gap' => $gap,
            'plans' => $planSeries,
            'summary' => $this->summarize($scenario, $sorted, $active, $needed, $coverage, $gap, $currentYear)
                + ['current_need_future' => $neededFuture[$currentYear], 'payout_return_pct' => (float) $scenario->payout_return_pct],
        ];
    }

    /**
     * One coverage/gap series per plan, so the chart can draw them together and
     * the planner can tabulate them.
     *
     * Only policies on *this scenario's insured* count: a policy on somebody
     * else pays out on their death, not this one. A plan holding nothing for
     * them is reported at zero and flagged `covers_insured => false` rather than
     * dropped: it surrenders its chart slot, so it draws no line and takes no
     * legend entry, but it still has to be *listed* — the scenario's active plan
     * may be exactly such a plan, and its Active badge needs a row to sit on.
     * Absent from the chart, present in the list.
     *
     * The chart color slot is assigned by position in the user's full
     * (name-ordered) plan list, so a plan surrendering its slot shifts nobody:
     * color follows the plan, not its rank in whatever subset is on screen.
     * Slot 1 is the need line's; slots run out at 8; see the palette note in
     * app.scss.
     */
    private function projectPlans(
        Collection $plans,
        ?int $activePlanId,
        ?int $insuredId,
        array $needed,
        array $years,
        int $currentYear,
    ): array {
        $series = [];
        foreach ($plans->values() as $index => $plan) {
            $policies = $insuredId === null
                ? $plan->policies->take(0)
                : $plan->policies->where('insured_id', $insuredId);
            $coversInsured = $policies->isNotEmpty();

            $coverage = [];
            $gap = [];
            foreach ($years as $year) {
                $coverage[$year] = round($policies->sum(
                    fn (InsurancePolicy $p) => $p->coverageForYear($year),
                ), 2);
                $gap[$year] = max(0.0, round($needed[$year] - $coverage[$year], 2));
            }

            $series[] = [
                'id' => $plan->id,
                'name' => $plan->name,
                'active' => $plan->id === $activePlanId,
                'covers_insured' => $coversInsured,
                // Surrendered when the plan holds nothing for this insured: no
                // slot, no series, no legend entry — but the row still renders.
                'slot' => $coversInsured && $index + 2 <= 8 ? $index + 2 : null,
                'coverage' => $coverage,
                'gap' => $gap,
                'policy_count' => $policies->count(),
                'current_coverage' => $coverage[$currentYear],
                'current_gap' => $gap[$currentYear],
                'covers_through' => $this->coversThrough($gap, $years, $currentYear),
                'annual_premiums' => round($policies->sum(
                    fn (InsurancePolicy $p) => $p->coversYear($currentYear) ? (float) ($p->annual_premium ?? 0) : 0,
                ), 2),
            ];
        }

        return $series;
    }

    /**
     * The last year, counting forward from today, that this plan still meets
     * the need without a break. Null when it already falls short today — the
     * distinction the planner reports as "not today" rather than a year.
     */
    private function coversThrough(array $gap, array $years, int $currentYear): ?int
    {
        $through = null;
        foreach ($years as $year) {
            if ($year < $currentYear) {
                continue;
            }
            if ($gap[$year] > 0) {
                break;
            }
            $through = $year;
        }

        return $through;
    }

    private function summarize(
        InsuranceScenario $scenario,
        Collection $lineItems,
        ?array $activePlan,
        array $needed,
        array $coverage,
        array $gap,
        int $currentYear,
    ): array {
        $peakNeed = max($needed);
        $peakYear = array_search($peakNeed, $needed, true);

        // First year from which the need stays at zero through the horizon.
        // Never for a scenario with no line items: its need is zero only
        // because nothing has been entered, and "self-insured from 2027" read
        // as a finding about a household nobody had described yet.
        $selfInsuredYear = null;
        foreach ($lineItems->isEmpty() ? [] : array_reverse(array_keys($needed)) as $year) {
            if ($needed[$year] > 0) {
                break;
            }
            $selfInsuredYear = $year;
        }

        // The shortfall ahead, read off the active plan's own gap series from
        // today forward. Three separate facts, because each answers a different
        // question a reader actually has: when does what I hold stop being
        // enough, does the shortfall ever close again, and how short do I get.
        $firstGapYear = null;
        $lastGapYear = null;
        $peakGap = 0.0;
        $peakGapYear = null;
        foreach (array_keys($gap) as $year) {
            if ($year < $currentYear || $gap[$year] <= 0) {
                continue;
            }
            $firstGapYear ??= $year;
            $lastGapYear = $year;
            if ($gap[$year] > $peakGap) {
                $peakGap = $gap[$year];
                $peakGapYear = $year;
            }
        }

        $endYear = (int) array_key_last($gap);

        return [
            'current_year' => $currentYear,
            // The horizon's last year, so a partial handed only this summary can
            // tell a shortfall that closes from one that runs off the end.
            'end_year' => $endYear,
            'current_need' => $needed[$currentYear],
            'current_coverage' => $coverage[$currentYear],
            'current_gap' => $gap[$currentYear],
            'peak_need' => $peakNeed,
            'peak_year' => $peakNeed > 0 ? $peakYear : null,
            'self_insured_year' => $selfInsuredYear,
            // The summary's counterpart to plans[]'s covers_through, and stated
            // from the other side on purpose: covers_through goes null the
            // moment the gap opens today, while this stays meaningful there
            // (it is simply current_year). Both are kept — covers_through is
            // per-plan, and is what the coverage table's "through 2031" column
            // reads. covers_through has never been on summary.
            'first_gap_year' => $firstGapYear,
            // Null together with first_gap_year. Equal to end_year when the
            // shortfall runs off the end of the horizon; earlier when it
            // closes again, which is the case worth naming — a gap from 2031
            // through 2035 is a five-year rider, not a thirty-year policy.
            'last_gap_year' => $lastGapYear,
            // The figure a reader shops with. Today's gap is $0 in every case
            // this pair of keys exists for, so it cannot be the one quoted.
            'peak_gap' => round($peakGap, 2),
            'peak_gap_year' => $peakGapYear,
            'annual_premiums' => $activePlan['annual_premiums'] ?? 0.0,
            // Who the scenario is about, and so whose policies were counted.
            'insured_id' => $scenario->insured_id,
            'insured_name' => $scenario->insured?->name,
            // Which plan the coverage/gap figures describe. The name is read off
            // the scenario rather than off $activePlan, which stays defensive for
            // the callers that project against a partial plan list.
            'active_plan_id' => $scenario->policy_plan_id,
            'active_plan_name' => $scenario->policyPlan?->name,
            // Not `$activePlan !== null` — since a policy-less plan stopped being
            // dropped from plans[], that would be true for a plan holding nothing
            // and Outlook would claim coverage over a $0 tile.
            'active_plan_covers_insured' => (bool) ($activePlan['covers_insured'] ?? false),
            // 'coverage_runs_out' narrows what 'covered' claims. It used to
            // be a statement about the current year wearing the clothes of a
            // statement about the horizon: a plan that meets the need today and
            // falls $400k short next year reported as covered, with nothing on
            // any surface saying otherwise. A cliff *after* the self-insured
            // year cannot reach this arm — need is zero from there on, so the
            // gap is too — which is why this is not the same question as
            // self_insured_year and why the two share the Outlook tile rather
            // than competing for it.
            'status' => match (true) {
                $lineItems->isEmpty() => 'no_items',
                $gap[$currentYear] > 0 => 'underinsured',
                $firstGapYear !== null => 'coverage_runs_out',
                default => 'covered',
            },
        ];
    }

    /**
     * Per-year value series a row follows — the linked record's projection,
     * or a standalone liability's own amortization schedule — or null (with
     * a broken flag) when a link's target no longer resolves.
     *
     * @return array{0: ?array<int, float>, 1: bool}
     */
    private function resolveSeries(
        InsuranceLineItem $item,
        Collection $debts,
        Collection $retirementAccounts,
        Collection $accounts,
        array $years,
        Carbon $today,
        ?RetirementPlan $retirementPlan,
        array &$cache,
    ): array {
        if (! $item->isLinked()) {
            if ($item->amortizes()) {
                // Amortize the item itself as a one-off debt: balance today,
                // fixed rate, fixed payment.
                $schedule = $this->debtCalculator->yearStartBalances(new DebtAccount([
                    'balance' => (float) $item->base_amount,
                    'apr_pct' => (float) ($item->apr_pct ?? 0),
                    'minimum_payment' => (float) ($item->monthly_payment ?? 0),
                ]), $today);

                return [$this->scheduleValues($schedule, (float) $item->base_amount, $years, $today), false];
            }

            return [null, false];
        }

        // A pairing outside the link matrix reads as a *broken* link rather
        // than resolving: the row falls back to base_amount and wears the badge
        // the grid already draws for a link whose target is gone. That is the
        // whole treatment for rows saved before the matrix existed — no data
        // migration rewrites anything, the wrong arithmetic simply stops and
        // the row asks to be re-pointed. Returned before the cache, since the
        // answer is about this row's kind, not about the shared source.
        if (! $item->linked_type->servesKind($item->kind)) {
            return [null, true];
        }

        // The kind belongs in the key: an account link resolves two ways, so
        // two rows on one account — a card as a liability, a current account as
        // an asset — must not answer each other's question.
        $key = $item->kind->value.':'.$item->linked_type->value.':'.($item->linked_id ?? 'all');
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        if ($item->linked_type === InsuranceLineItemLink::DebtAccount) {
            $debt = $debts->firstWhere('id', $item->linked_id);
            if ($debt === null) {
                return $cache[$key] = [null, true];
            }

            $schedule = $this->debtCalculator->yearStartBalances($debt, $today);

            return $cache[$key] = [$this->scheduleValues($schedule, (float) $debt->balance, $years, $today), false];
        }

        if ($item->linked_type === InsuranceLineItemLink::Account) {
            $account = $accounts->firstWhere('id', $item->linked_id);
            if ($account === null) {
                return $cache[$key] = [null, true];
            }

            // A ledger account has no payoff terms to project, so its balance
            // today is carried flat across the horizon; overrides refine from
            // there. The kind picks which side of the balance is read — see
            // InsuranceLineItem::accountValue().
            $value = $item->accountValue($account);

            return $cache[$key] = [array_fill_keys($years, $value), false];
        }

        // Both retirement links need a plan: it is where the retirement year
        // comes from, and without one there is no answer to when contributions
        // stop or when a drawdown starts.
        if ($retirementAccounts->isEmpty()) {
            return $cache[$key] = [null, true];
        }

        $contributing = $retirementPlan === null
            // No plan, no retirement age: contributions cannot be capped, so
            // the pre-existing uncapped behavior stands rather than silently
            // freezing every balance at today.
            ? PHP_INT_MAX
            : $this->retirementProjector->monthsToRetirement($retirementPlan, $today);

        // What the family could actually spend: a pre-tax account is worth its
        // balance less the retirement tax, the same factor the retirement page
        // applies (RetirementAccount::spendableShare()). Without a plan there
        // is no rate on record, so the rate a new plan starts at stands in,
        // and the figure does not jump the day the plan is created.
        $taxPlan = $retirementPlan ?? new RetirementPlan;
        $spendable = fn (RetirementAccount $account, int $months) => $this->retirementProjector
            ->valueAt($account, $months, $contributing) * $account->spendableShare($taxPlan);

        if ($item->linked_type === InsuranceLineItemLink::RetirementIncome) {
            if ($retirementPlan === null) {
                return $cache[$key] = [null, true];
            }

            // The pot at retirement, drawn down at a fixed share each year. It
            // is one figure, not a per-year one: what varies is *whether* it is
            // being drawn yet, which is what makes this a flow an alternate
            // income can legitimately suffix-sum.
            $atRetirement = $retirementAccounts->sum(fn ($account) => $spendable($account, $contributing));
            $rate = (float) ($item->withdrawal_pct ?? InsuranceLineItem::DEFAULT_WITHDRAWAL_PCT);
            $drawdown = $atRetirement * $rate / 100;
            $startsIn = $this->retirementProjector->retirementYear($retirementPlan, $today);

            $values = [];
            foreach ($years as $year) {
                $values[$year] = $year < $startsIn ? 0.0 : $drawdown;
            }

            return $cache[$key] = [$values, false];
        }

        // RetirementTotal: combined spendable value of every account at Jan 1,
        // with contributions stopping at retirement and the balance compounding on.
        $values = [];
        foreach ($years as $year) {
            $months = max(0, ($year - $today->year) * 12 - ($today->month - 1));
            $values[$year] = $retirementAccounts->sum(fn ($account) => $spendable($account, $months));
        }

        return $cache[$key] = [$values, false];
    }

    /**
     * Map a Jan-1 payoff schedule onto the horizon. History can't be
     * reconstructed: past years read as today's balance; years after payoff
     * read as zero.
     *
     * @return array<int, float>
     */
    private function scheduleValues(array $schedule, float $todayBalance, array $years, Carbon $today): array
    {
        $values = [];
        foreach ($years as $year) {
            $values[$year] = $schedule[$year] ?? ($year < $today->year ? $todayBalance : 0.0);
        }

        return $values;
    }
}
