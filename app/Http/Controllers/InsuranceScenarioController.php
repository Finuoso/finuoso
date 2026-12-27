<?php

namespace App\Http\Controllers;

use App\Guidance\Arrival;
use App\Guidance\FollowThrough;
use App\Http\Controllers\Concerns\BuildsInsuranceContext;
use App\Models\InsuranceScenario;
use App\Services\GuidanceEvaluator;
use App\Services\InsuranceNeedsProjector;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InsuranceScenarioController extends Controller
{
    // Composes ResolvesInsuredPerson, which the scenario modal's insured picker needs.
    use BuildsInsuranceContext;

    /**
     * The manage screen: every scenario side by side, so they can be compared
     * without switching between them, and the only place a scenario is created,
     * renamed or removed. Reached from the "Manage Scenarios" item at the foot of
     * the scenario switcher, the way the ledger reaches Manage Accounts.
     *
     * Stats only, no charts — the pools are fetched once and every scenario is
     * projected against them, so the page costs a fixed number of queries.
     */
    public function index(Request $request, InsuranceNeedsProjector $projector, GuidanceEvaluator $evaluator): View
    {
        $scenarios = InsuranceScenario::forUser()
            ->with(['lineItems.yearOverrides', 'insured', 'policyPlan'])
            ->orderBy('name')->get();

        $pools = $this->projectionPools();

        return view('insurance.scenarios', [
            'rows' => $scenarios->map(fn (InsuranceScenario $scenario) => [
                'scenario' => $scenario,
                'summary' => $projector->project(
                    $scenario, $scenario->lineItems, $pools['plans'], $pools['debts'],
                    $pools['retirementAccounts'], $pools['accounts'],
                    null, $pools['retirementPlan'],
                )['summary'],
            ]),
            'insuredPeople' => $insuredPeople = $this->insuredPeople(),
            'insuredSuggestions' => $this->insuredSuggestions($insuredPeople),
            'arrival' => Arrival::fromRequest($request, $evaluator, ['insured']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scenario = InsuranceScenario::query()->create($this->validated($request));

        return redirect()->route('life-insurance.index', $scenario)->with('status', 'Scenario added.');
    }

    public function update(Request $request, InsuranceScenario $scenario, FollowThrough $followThrough): RedirectResponse
    {
        $this->authorizeScenario($scenario);
        $scenario->update($this->validated($request, $scenario));

        // Edit is reached from the manage screen, so back() keeps the reader on
        // the list rather than bouncing them into the scenario after a rename.
        return redirect()->back()->with('status', $followThrough->status($request, 'Scenario updated.'));
    }

    /** Point the scenario at the policy plan its coverage is compared against. */
    public function selectPlan(Request $request, InsuranceScenario $scenario): RedirectResponse
    {
        $this->authorizeScenario($scenario);
        // The "No coverage" baseline posts an empty value. Normalize it here
        // rather than leaning on ConvertEmptyStringsToNull: since the baseline
        // became a choice the user makes, this is load-bearing.
        $request->merge(['policy_plan_id' => $request->input('policy_plan_id') ?: null]);
        $validated = $request->validate([
            'policy_plan_id' => [
                'nullable', 'integer',
                Rule::exists('insurance_policy_plans', 'id')->where('user_id', CurrentUser::id()),
            ],
        ]);
        $scenario->update(['policy_plan_id' => $validated['policy_plan_id'] ?? null]);

        // Posted from the plans page's "Make active" button, so back() keeps the
        // reader where they were rather than bouncing them to the planner.
        return redirect()->back()->with('status', 'Active plan updated.');
    }

    public function destroy(InsuranceScenario $scenario): RedirectResponse
    {
        $this->authorizeScenario($scenario);
        $scenario->delete();

        return redirect()->route('insurance.scenarios.index')->with('status', 'Scenario removed.');
    }

    private function validated(Request $request, ?InsuranceScenario $scenario = null): array
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('insurance_scenarios', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($scenario?->id),
            ],
            'start_year' => ['required', 'integer', 'min:1900', 'max:2100'],
            'end_year' => [
                'required', 'integer', 'min:1900', 'max:2100', 'gte:start_year',
                function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                    if ((int) $value - (int) $request->input('start_year') > 60) {
                        $fail('The horizon may span at most 60 years.');
                    }
                },
            ],
            'payout_return_pct' => ['sometimes', 'numeric', 'min:0', 'max:20'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        // A scenario models one person's death, so it always has an insured;
        // resolveInsuredId() creates the person when the modal named a new one.
        return $data + ['insured_id' => $this->resolveInsuredId($request)];
    }

    private function authorizeScenario(InsuranceScenario $scenario): void
    {
        abort_unless($scenario->user_id === CurrentUser::id(), 404);
    }
}
