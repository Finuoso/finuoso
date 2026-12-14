<?php

namespace App\Http\Controllers;

use App\Enums\InsurancePolicyType;
use App\Http\Controllers\Concerns\ResolvesInsuredPerson;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InsurancePolicyController extends Controller
{
    use ResolvesInsuredPerson;

    public function store(Request $request, InsurancePolicyPlan $plan): RedirectResponse
    {
        $this->authorize($plan);
        $plan->policies()->create($this->validated($request));

        return redirect()->back()->with('status', 'Policy added.');
    }

    public function update(Request $request, InsurancePolicy $policy): RedirectResponse
    {
        $this->authorize($policy);
        $policy->update($this->validated($request));

        return redirect()->back()->with('status', 'Policy updated.');
    }

    public function destroy(InsurancePolicy $policy): RedirectResponse
    {
        $this->authorize($policy);
        $policy->delete();

        return redirect()->back()->with('status', 'Policy removed.');
    }

    private function validated(Request $request): array
    {
        $isWholeLife = $request->input('type') === InsurancePolicyType::WholeLife->value;
        $request->merge(NumericInput::sanitizeFields($request->all(), [
            'coverage_amount', 'annual_increase_pct', 'annual_premium',
        ]));

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'type' => ['required', Rule::enum(InsurancePolicyType::class)],
            'coverage_amount' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'start_year' => ['required', 'integer', 'min:1900', 'max:2100'],
            // Blank on a term policy is cover with no fixed end, such as group
            // life through an employer: it counts for every year from its start.
            'end_year' => $isWholeLife
                ? ['exclude']
                : ['nullable', 'integer', 'min:1900', 'max:2100', 'gte:start_year'],
            'annual_increase_pct' => $isWholeLife
                ? ['nullable', 'numeric', 'min:0', 'max:100']
                : ['exclude'],
            'coverage_as_of_year' => $isWholeLife
                ? ['required', 'integer', 'min:1900', 'max:2100', 'gte:start_year']
                : ['exclude'],
            'annual_premium' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        // Excluded fields must still be written so switching a policy's type
        // clears the other type's terms instead of leaving them behind.
        return $data + [
            'insured_id' => $this->resolveInsuredId($request),
            'end_year' => null,
            'annual_increase_pct' => null,
            'coverage_as_of_year' => null,
        ];
    }

    private function authorize(InsurancePolicyPlan|InsurancePolicy $model): void
    {
        abort_unless($model->user_id === CurrentUser::id(), 404);
    }
}
