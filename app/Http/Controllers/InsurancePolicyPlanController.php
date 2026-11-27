<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsInsuranceContext;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Services\InsuranceNeedsProjector;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InsurancePolicyPlanController extends Controller
{
    use BuildsInsuranceContext;

    /**
     * Scenario-scoped, even though plans themselves are not: this is the third
     * life-insurance screen, so it carries the same switcher, Outlook and chart
     * as the other two, and it is where a plan is made the scenario's active one.
     * The scenario is optional so the page still works before any exists.
     */
    public function index(InsuranceNeedsProjector $projector, ?InsuranceScenario $scenario = null): View
    {
        return view('insurance.plans', [
            ...$this->insuranceContext($projector, $this->ownedScenario($scenario)),
            'plans' => InsurancePolicyPlan::forUser()
                ->with(['policies', 'scenarios' => fn ($query) => $query->orderBy('name')])
                ->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $scenarioId = $request->validate([
            'scenario_id' => [
                'nullable', 'integer',
                Rule::exists('insurance_scenarios', 'id')->where('user_id', CurrentUser::id()),
            ],
        ])['scenario_id'] ?? null;

        // Whether this is the user's first plan has to be asked before the insert.
        $isFirstPlan = InsurancePolicyPlan::forUser()->doesntExist();

        $plan = InsurancePolicyPlan::query()->create($data);

        // A user's very first plan is what they hold, so adopting it is what
        // creating it means — otherwise the planner reports a full gap until they
        // find the "Make active" button, which is not intuitive.
        //
        // Gated on it being the *first* plan, not merely on the scenario having
        // none: a null policy_plan_id is also the deliberate "No coverage"
        // baseline, and adding a quote to compare must not silently un-park a
        // scenario from it. whereNull keeps the write a no-op rather than a
        // repoint, with no read-then-write window.
        if ($scenarioId !== null && $isFirstPlan) {
            InsuranceScenario::forUser()->whereKey($scenarioId)
                ->whereNull('policy_plan_id')->update(['policy_plan_id' => $plan->id]);
        }

        return $this->backToPlans('Policy plan added.');
    }

    public function update(Request $request, InsurancePolicyPlan $plan): RedirectResponse
    {
        $this->authorize($plan);
        $plan->update($this->validated($request, $plan));

        return $this->backToPlans('Policy plan updated.');
    }

    public function destroy(InsurancePolicyPlan $plan): RedirectResponse
    {
        $this->authorize($plan);
        // Policies cascade; scenarios that made this plan active fall back to
        // "no coverage" via the null-on-delete FK.
        $plan->delete();

        return $this->backToPlans('Policy plan removed.');
    }

    /**
     * back() rather than a named route, so a plan edited from a scenario's page
     * returns to that scenario — the route now carries one.
     */
    private function backToPlans(string $status): RedirectResponse
    {
        return redirect()->back()->with('status', $status);
    }

    private function validated(Request $request, ?InsurancePolicyPlan $plan = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('insurance_policy_plans', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($plan?->id),
            ],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    private function authorize(InsurancePolicyPlan $plan): void
    {
        abort_unless($plan->user_id === CurrentUser::id(), 404);
    }
}
