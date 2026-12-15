<?php

namespace App\Mcp\Figures;

use App\Enums\InsuranceLineItemKind;
use App\Models\HealthComparison;
use App\Models\InsuranceScenario;
use App\Services\HealthPlanCostCalculator;
use App\Services\InsuranceNeedsProjector;
use App\Support\HealthComparisonResult;
use App\Support\HealthPlanWarning;
use App\Support\HealthVerdict;
use App\Support\InsuranceProjectionPools;
use App\Support\Money;
use App\Support\UnknownName;
use Illuminate\Support\Collection;

/**
 * The two insurance answers an assistant may read, each from the engine its
 * page uses, with that page's inputs (BuildsInsuranceContext,
 * BuildsHealthContext): a scenario or comparison asked for by name, and the
 * page's own default — the first by name, the newest plan year — when none is.
 *
 * The life-insurance need is restated as its headline and one row per year,
 * not the line-item grid; the health comparison as each plan's net cost at
 * each level, never the per-claim receipt. Both are what the Overview tabs
 * show. The simulation and the curves stay out (ROADMAP "LLM access").
 */
class InsuranceFigures
{
    /** @return array<string, mixed>|null null when the user has no scenario */
    public function lifeNeed(?string $name): ?array
    {
        $scenario = $this->named(
            InsuranceScenario::forUser()->with(['insured', 'policyPlan'])->orderBy('name')->get(), $name, 'scenario',
        );

        if ($scenario === null) {
            return null;
        }

        $pools = InsuranceProjectionPools::build();
        $p = app(InsuranceNeedsProjector::class)->project(
            $scenario, $scenario->lineItems()->with('yearOverrides')->get(), $pools['plans'], $pools['debts'],
            $pools['retirementAccounts'], $pools['accounts'], null, $pools['retirementPlan'],
        );
        $s = $p['summary'];
        $year = $s['current_year'];

        return [
            'scenario' => $scenario->name,
            'insured' => $s['insured_name'],
            'active_plan' => $s['active_plan_name'],
            'current_year' => $year,
            'need' => Money::plain($s['current_need']),
            // Added after the tool shipped, beside `need` rather than in place
            // of it: the recurring years undiscounted, and the rate between.
            'need_in_future_dollars' => Money::plain($s['current_need_future']),
            'payout_return_pct' => Money::plain($s['payout_return_pct']),
            'coverage' => Money::plain($s['current_coverage']),
            'gap' => Money::plain($s['current_gap']),
            'peak_need' => Money::plain($s['peak_need']),
            'peak_need_year' => $s['peak_year'],
            'self_insured_from' => $s['self_insured_year'],
            'first_gap_year' => $s['first_gap_year'],
            'last_gap_year' => $s['last_gap_year'],
            'peak_gap' => Money::plain($s['peak_gap']),
            'peak_gap_year' => $s['peak_gap_year'],
            'annual_premiums' => Money::plain($s['annual_premiums']),
            'need_this_year_by_kind' => collect(InsuranceLineItemKind::cases())->map(fn (InsuranceLineItemKind $kind) => [
                'kind' => $kind->label(),
                'amount' => Money::plain($p['totals'][$kind->value][$year] ?? 0),
                'subtracted' => $kind->isSubtracted(),
            ])->values()->all(),
            'by_year' => array_map(fn (int $y) => [
                'year' => $y,
                'need' => Money::plain($p['insurance_needed'][$y]),
                'need_in_future_dollars' => Money::plain($p['insurance_needed_future'][$y]),
                'coverage' => Money::plain($p['coverage'][$y]),
                'gap' => Money::plain($p['gap'][$y]),
            ], $p['years']),
        ];
    }

    /** @return array<string, mixed>|null null when the user has no comparison */
    public function healthCosts(?string $name): ?array
    {
        $comparison = $this->named(
            HealthComparison::forUser()->orderByDesc('plan_year')->orderBy('name')->get(), $name, 'comparison',
        );

        if ($comparison === null) {
            return null;
        }

        $comparison->load(['plans', 'members.needs.prices', 'coverageOptions.assignments']);
        $result = app(HealthPlanCostCalculator::class)->compare($comparison);
        $verdict = $result->isEmpty() ? null : HealthVerdict::make($result);

        return [
            'comparison' => $comparison->name,
            'plan_year' => $comparison->plan_year,
            'people' => $result->memberCount,
            // Added after the tool shipped. Null rates are unanswered, not 0%:
            // until both are set the costs count no income-tax saving.
            'federal_rate_pct' => $comparison->federal_rate_pct === null ? null : Money::plain((float) $comparison->federal_rate_pct),
            'state_rate_pct' => $comparison->state_rate_pct === null ? null : Money::plain((float) $comparison->state_rate_pct),
            'tax_rates_set' => ! $comparison->taxRatesUnanswered(),
            'verdict' => $verdict === null ? null : trim($verdict->headline.' '.$verdict->detail),
            'choices' => collect($result->choices)->map(fn ($choice, int $id) => [
                'name' => $choice->name,
                'valid' => $choice->isValid(),
                ...collect(HealthComparisonResult::COLUMNS)->mapWithKeys(fn (string $column) => [$column => [
                    'net_cost' => Money::plain($result->estimate($id, $column)->net()),
                    'out_of_pocket' => Money::plain($result->estimate($id, $column)->careCost()),
                    'cheapest' => $result->isCheapest($id, $column),
                ]])->all(),
                'warnings' => array_map(fn (HealthPlanWarning $w) => $w->message, $result->warnings[$id] ?? []),
            ])->values()->all(),
        ];
    }

    /**
     * The record asked for by name, or the page's default when none is.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $records
     * @return T|null
     */
    private function named($records, ?string $name, string $kind)
    {
        if ($name === null || $name === '') {
            return $records->first();
        }

        return $records->first(fn ($r) => mb_strtolower($r->name) === mb_strtolower($name))
            ?? throw new UnknownName($kind, $name, $records->pluck('name')->all());
    }
}
