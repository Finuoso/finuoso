<?php

namespace App\Http\Controllers;

use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Support\CurrentUser;
use App\Support\HealthCoverageChoice;
use App\Support\HealthEnrollment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A stored mix of plans — who is on which — written whole from the Plans
 * tab's one modal, which posts a plan for every person every time. Refused
 * here, for the reasons HealthCoverageChoice::problems() states: someone left
 * off every plan, an employer plan without its employee, and a healthcare FSA
 * beside the other plan's HSA. Everyone on one plan is refused too, since that
 * choice is already compared as the plan itself. See the coverage-option rule
 * in docs/health-insurance-rules.md.
 */
class HealthCoverageOptionController extends Controller
{
    public function store(Request $request, HealthComparison $comparison): RedirectResponse
    {
        abort_unless($comparison->user_id === CurrentUser::id(), 404);
        [$data, $plans] = $this->validated($request, $comparison);

        DB::transaction(function () use ($comparison, $data, $plans) {
            $option = HealthCoverageOption::query()->create($data + [
                'comparison_id' => $comparison->id,
                'sort_order' => (int) $comparison->coverageOptions()->max('sort_order') + 1,
            ]);
            $this->assign($option, $plans);
        });

        return redirect()->back()->with('status', 'Coverage option added.');
    }

    public function update(Request $request, HealthCoverageOption $option): RedirectResponse
    {
        abort_unless($option->user_id === CurrentUser::id(), 404);
        [$data, $plans] = $this->validated($request, $option->comparison, $option);

        DB::transaction(function () use ($option, $data, $plans) {
            $option->update($data);
            $option->assignments()->delete();
            $this->assign($option, $plans);
        });

        return redirect()->back()->with('status', 'Coverage option updated.');
    }

    public function destroy(HealthCoverageOption $option): RedirectResponse
    {
        abort_unless($option->user_id === CurrentUser::id(), 404);
        $option->delete();

        return redirect()->back()->with('status', 'Coverage option removed.');
    }

    /** @param array<int, int> $plans member id => plan id */
    private function assign(HealthCoverageOption $option, array $plans): void
    {
        foreach ($plans as $memberId => $planId) {
            HealthCoverageAssignment::query()->create(['option_id' => $option->id, 'member_id' => $memberId, 'plan_id' => $planId]);
        }
    }

    /** @return array{0: array{name: string, note: ?string}, 1: array<int, int>} */
    private function validated(Request $request, HealthComparison $comparison, ?HealthCoverageOption $option = null): array
    {
        $comparison->load(['plans', 'members']);
        $members = $comparison->members;
        $plans = $comparison->plans->keyBy('id');

        $rules = [
            'name' => ['required', 'string', 'max:60', Rule::unique('health_coverage_options', 'name')
                ->where('comparison_id', $comparison->id)->ignore($option?->id)],
            'note' => ['nullable', 'string', 'max:2000'],
            'plans' => ['required', 'array'],
        ];
        foreach ($members as $member) {
            $rules["plans.{$member->id}"] = ['required', 'integer', Rule::in($plans->keys()->all())];
        }

        $validator = validator($request->all(), $rules, [
            'name.unique' => 'This comparison already has a coverage option by that name.',
            'plans.*.required' => 'Choose a plan for this person.',
            'plans.*.in' => 'Choose one of this comparison\'s plans.',
        ]);

        $validator->after(function (Validator $v) use ($request, $members, $plans) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $chosen = collect($request->input('plans'))->only($members->pluck('id')->all())->map(fn ($id) => (int) $id);

            if ($members->isNotEmpty() && $chosen->unique()->count() === 1) {
                $v->errors()->add('plans', 'Everyone on '.$plans[$chosen->first()]->name.' is already compared as that plan. Put someone on a different plan.');

                return;
            }

            $enrollments = $plans->map(fn ($plan) => $members->filter(fn (HealthMember $m) => $chosen[$m->id] === $plan->id))
                ->filter(fn ($on) => $on->isNotEmpty())
                ->map(fn ($on, int $planId) => HealthEnrollment::of($plans[$planId], $on))
                ->values()->all();
            foreach (HealthCoverageChoice::problems($enrollments, $members->all()) as $problem) {
                $v->errors()->add('plans', $problem);
            }
        });

        $data = $validator->validate();

        return [
            ['name' => $data['name'], 'note' => $data['note'] ?? null],
            collect($data['plans'])->only($members->pluck('id')->all())->map(fn ($id) => (int) $id)->all(),
        ];
    }
}
