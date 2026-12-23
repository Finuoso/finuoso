<?php

namespace App\Http\Controllers;

use App\Enums\PayFrequency;
use App\Http\Controllers\Concerns\BuildsHealthContext;
use App\Http\Controllers\Concerns\ValidatesAllocations;
use App\Models\HealthComparison;
use App\Models\Situation;
use App\Services\HealthComparisonCopier;
use App\Services\HealthPlanCostCalculator;
use App\Support\CurrentUser;
use App\Support\HealthVerdict;
use App\Support\NumericInput;
use App\Support\UserClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Comparisons themselves: the manage screen (the only place one is created,
 * renamed, copied or removed — the life-insurance manage-scenarios shape), and
 * the Overview's Settings modal, which holds the tax and payroll facts that
 * turn a premium into what it really costs.
 */
class HealthComparisonController extends Controller
{
    use BuildsHealthContext, ValidatesAllocations;

    /** Every comparison side by side, each with its headline answer. */
    public function index(HealthPlanCostCalculator $calculator): View
    {
        $comparisons = HealthComparison::forUser()
            ->with(['plans', 'members.needs.prices'])
            ->orderByDesc('plan_year')->orderBy('name')->get();

        return view('health-insurance.comparisons', [
            'rows' => $comparisons->map(function (HealthComparison $comparison) use ($calculator) {
                $result = $calculator->compare($comparison);

                return [
                    'comparison' => $comparison,
                    'result' => $result,
                    'verdict' => HealthVerdict::make($result),
                ];
            }),
            'comparisons' => $comparisons,
            'situation' => Situation::current(),
        ]);
    }

    public function store(Request $request, HealthComparisonCopier $copier): RedirectResponse
    {
        $data = $this->validated($request);
        $copyFrom = $request->validate([
            'copy_from' => ['nullable', 'integer', Rule::exists('health_comparisons', 'id')->where('user_id', CurrentUser::id())],
        ])['copy_from'] ?? null;

        // Asked for on a blank comparison; a copy carries its source's. Blank
        // is allowed and stored as null, unanswered, which the Overview then
        // asks about rather than reading as 0%.
        $rates = $copyFrom === null ? $this->validatedRates($request, required: false) : [];

        if ($copyFrom === null) {
            Situation::rememberIfBlank($rates);
        }

        $comparison = $copyFrom === null
            // The catch-up starts at 55, counted to the end of the plan year. A
            // starting answer from the reader's own birth date: the Settings
            // modal still says whose HSA it is.
            ? HealthComparison::query()->create($data + $rates + [
                'hsa_catch_up' => Situation::current()->reachesAgeBy(55, (int) $data['plan_year']) ?? false,
            ])
            : $copier->copy(HealthComparison::forUser()->findOrFail($copyFrom), $data['name'], $data['plan_year'], $data['note'] ?? null);

        return redirect()->route('health-insurance.index', $comparison)
            ->with('status', $copyFrom === null ? 'Comparison added.' : 'Comparison copied.');
    }

    public function update(Request $request, HealthComparison $comparison): RedirectResponse
    {
        $this->ownedComparison($comparison);
        $comparison->update($this->validated($request, $comparison));

        return redirect()->back()->with('status', 'Comparison updated.');
    }

    /** The Overview's Settings modal: plan year, tax rates, how often pay arrives and how the HSA is invested. */
    public function updateSettings(Request $request, HealthComparison $comparison): RedirectResponse
    {
        $this->ownedComparison($comparison);
        $request->merge(NumericInput::sanitizeFields($request->all(), ['federal_rate_pct', 'state_rate_pct']));

        $validator = Validator::make($request->all(), [
            'plan_year' => $this->planYearRule(),
            'federal_rate_pct' => ['required', 'numeric', 'min:0', 'max:50'],
            'state_rate_pct' => ['required', 'numeric', 'min:0', 'max:20'],
            'pay_periods' => ['required', Rule::enum(PayFrequency::class)],
        ] + $this->allocationRules('hsa_allocation'));

        // How the HSA is invested, for the multi-year chart: the same three
        // shares and the same blank-means-cash rule as a retirement account.
        $validator->after(fn ($validator) => $this->checkAllocationSum(
            $validator,
            $request->input('hsa_allocation'),
            'hsa_allocation',
            'The stocks, bonds and cash shares must add up to 100%.',
        ));

        $data = $this->normalizedAllocation($validator->validate(), 'hsa_allocation');

        $comparison->update($data + [
            'fica_applies' => $request->boolean('fica_applies'),
            'hsa_catch_up' => $request->boolean('hsa_catch_up'),
        ]);

        Situation::rememberIfBlank(['federal_rate_pct' => $data['federal_rate_pct'], 'state_rate_pct' => $data['state_rate_pct']]);

        return redirect()->back()->with('status', 'Settings saved.');
    }

    public function destroy(HealthComparison $comparison): RedirectResponse
    {
        $this->ownedComparison($comparison);
        $comparison->delete();

        return redirect()->route('health-insurance.comparisons.index')->with('status', 'Comparison removed.');
    }

    private function validated(Request $request, ?HealthComparison $comparison = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('health_comparisons', 'name')->where('user_id', CurrentUser::id())->ignore($comparison?->id),
            ],
            'plan_year' => $this->planYearRule(),
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /** @return array{federal_rate_pct?: float|null, state_rate_pct?: float|null} */
    private function validatedRates(Request $request, bool $required): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['federal_rate_pct', 'state_rate_pct']));
        $presence = $required ? 'required' : 'nullable';

        return $request->validate([
            'federal_rate_pct' => [$presence, 'numeric', 'min:0', 'max:50'],
            'state_rate_pct' => [$presence, 'numeric', 'min:0', 'max:20'],
        ]);
    }

    private function planYearRule(): array
    {
        return ['required', 'integer', 'min:2000', 'max:'.(UserClock::today()->year + 2)];
    }
}
