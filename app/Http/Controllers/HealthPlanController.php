<?php

namespace App\Http\Controllers;

use App\Enums\CostShareRule;
use App\Enums\FsaKind;
use App\Enums\HealthMemberRole;
use App\Enums\HealthPlanType;
use App\Enums\HealthPremiumPeriod;
use App\Enums\HealthService;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;
use App\Support\CurrentUser;
use App\Support\HealthBenefits;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A plan on offer, written from the Plans tab's one modal. Every write goes
 * back() to that tab.
 *
 * Two combinations are refused outright, because no plan document can make
 * them true: HSA money on a plan that is not HSA-eligible, and a
 * general-purpose FSA beside an HSA. Everything else the IRS has an opinion on
 * is advisory (App\Support\HealthPlanChecks), since the employer's plan
 * document is the authority and a bundled table is not.
 */
class HealthPlanController extends Controller
{
    private const MONEY = [
        'premium_per_period', 'premium_employee_spouse', 'premium_employee_children', 'premium_family',
        'spousal_surcharge_per_period', 'deductible_individual', 'deductible_family', 'deductible_embedded_individual',
        'oop_max_individual', 'oop_max_family',
        'coinsurance_pct', 'oon_deductible_individual', 'oon_deductible_family', 'oon_oop_max_individual',
        'oon_oop_max_family', 'oon_coinsurance_pct', 'hsa_employee', 'hsa_employer', 'fsa_election',
        'fsa_employer', 'fsa_carryover', 'hra_amount',
    ];

    public function store(Request $request, HealthComparison $comparison): RedirectResponse
    {
        $this->authorizeComparison($comparison);
        $data = $this->validated($request, $comparison);

        HealthPlan::query()->create($data + [
            'comparison_id' => $comparison->id,
            'sort_order' => (int) $comparison->plans()->max('sort_order') + 1,
        ]);

        return redirect()->back()->with('status', 'Plan added.');
    }

    public function update(Request $request, HealthPlan $plan): RedirectResponse
    {
        $this->authorizeComparison($plan->comparison);
        $plan->update($this->validated($request, $plan->comparison, $plan));

        return redirect()->back()->with('status', 'Plan updated.');
    }

    /** A copy to edit: most plans an employer offers differ in a handful of rows. */
    public function duplicate(HealthPlan $plan): RedirectResponse
    {
        $comparison = $plan->comparison;
        $this->authorizeComparison($comparison);

        DB::transaction(function () use ($plan, $comparison) {
            $copy = $plan->replicate(['user_id']);
            $copy->name = $this->copyName($comparison, $plan->name);
            $copy->sort_order = (int) $comparison->plans()->max('sort_order') + 1;
            $copy->save();

            HealthNeedPrice::forUser()->where('plan_id', $plan->id)->get()->each(
                fn (HealthNeedPrice $price) => HealthNeedPrice::query()->create([
                    'need_id' => $price->need_id, 'plan_id' => $copy->id, 'unit_cost' => $price->unit_cost,
                ])
            );
        });

        return redirect()->back()->with('status', 'Plan duplicated.');
    }

    public function destroy(HealthPlan $plan): RedirectResponse
    {
        $this->authorizeComparison($plan->comparison);
        $plan->delete();

        return redirect()->back()->with('status', 'Plan removed.');
    }

    private function validated(Request $request, HealthComparison $comparison, ?HealthPlan $plan = null): array
    {
        $input = NumericInput::sanitizeFields($request->all(), self::MONEY);
        foreach ((array) ($input['benefits'] ?? []) as $key => $row) {
            if (is_array($row)) {
                $input['benefits'][$key] = NumericInput::sanitizeFields($row, ['copay', 'coinsurance_pct']);
            }
        }
        $request->replace($input);

        $money = ['nullable', 'numeric', 'min:0', 'max:1000000'];
        $percent = ['nullable', 'numeric', 'min:0', 'max:100'];
        $medical = array_map(fn (HealthService $s) => $s->value, HealthService::medical());

        // The picker's "New person…" row posts no id; the name box carries the
        // person instead (the select is disabled while it is live).
        $request->merge(['new_sponsor_name' => trim((string) $request->input('new_sponsor_name')) ?: null]);

        $validator = validator($request->all(), [
            'new_sponsor_name' => [
                'nullable', 'string', 'max:60',
                Rule::unique('health_members', 'name')->where('comparison_id', $comparison->id),
            ],
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('health_plans', 'name')->where('comparison_id', $comparison->id)->ignore($plan?->id),
            ],
            'plan_type' => ['required', Rule::enum(HealthPlanType::class)],
            'premium_per_period' => ['required', 'numeric', 'min:0', 'max:100000'],
            'premium_employee_spouse' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'premium_employee_children' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'premium_family' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'spousal_surcharge_per_period' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'premium_period' => ['nullable', Rule::enum(HealthPremiumPeriod::class)],
            // Only someone in this comparison can be the employee a plan is
            // offered through; another comparison's person is not a choice.
            'sponsor_member_id' => [
                'nullable', 'integer',
                Rule::exists('health_members', 'id')->where('comparison_id', $comparison->id),
            ],
            'deductible_individual' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'deductible_family' => ['required', 'numeric', 'min:0', 'max:1000000', 'gte:deductible_individual'],
            // An embedded figure of its own sits between the two above it.
            'deductible_embedded_individual' => ['nullable', 'numeric', 'min:0', 'max:1000000',
                'gte:deductible_individual', 'lte:deductible_family'],
            'oop_max_individual' => ['required', 'numeric', 'min:1', 'max:1000000', 'gte:deductible_individual'],
            'oop_max_family' => ['required', 'numeric', 'min:1', 'max:1000000', 'gte:oop_max_individual', 'gte:deductible_family'],
            'coinsurance_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'oon_deductible_individual' => $money,
            'oon_deductible_family' => $money,
            'oon_oop_max_individual' => $money,
            'oon_oop_max_family' => $money,
            'oon_coinsurance_pct' => $percent,
            'hsa_employee' => $money,
            'hsa_employer' => $money,
            'fsa_kind' => ['required', Rule::enum(FsaKind::class)],
            'fsa_election' => $money,
            'fsa_employer' => $money,
            'fsa_carryover' => $money,
            'hra_amount' => $money,
            'benefits' => ['nullable', 'array:'.implode(',', $medical)],
            'benefits.*.rule' => ['required', Rule::enum(CostShareRule::class)],
            'benefits.*.copay' => $money,
            'benefits.*.coinsurance_pct' => $percent,
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'new_sponsor_name.unique' => 'Someone in this comparison already has that name.',
            'sponsor_member_id.exists' => 'Choose someone in this comparison.',
            'deductible_family.gte' => 'The family deductible cannot be less than the individual one.',
            'deductible_embedded_individual.gte' => 'The per-person deductible under family coverage cannot be less than the per-person one.',
            'deductible_embedded_individual.lte' => 'The per-person deductible under family coverage cannot be more than the family one.',
            'oop_max_individual.gte' => 'The out-of-pocket maximum cannot be less than the deductible.',
            'oop_max_family.gte' => 'The family maximum cannot be less than the individual maximum or the family deductible.',
        ], [
            'oop_max_individual' => 'individual out-of-pocket maximum',
            'oop_max_family' => 'family out-of-pocket maximum',
        ]);

        $validator->after(function (Validator $v) use ($request) {
            $hsaMoney = (float) $request->input('hsa_employee') > 0 || (float) $request->input('hsa_employer') > 0;

            if ($hsaMoney && ! $request->boolean('hsa_eligible')) {
                $v->errors()->add('hsa_employee', 'Only an HSA-eligible plan can carry HSA contributions.');
            }
            if ($hsaMoney && $request->input('fsa_kind') === FsaKind::General->value) {
                $v->errors()->add('fsa_kind', 'A healthcare FSA cannot sit beside an HSA. Choose a limited-purpose FSA, or none.');
            }
            foreach ((array) $request->input('benefits', []) as $key => $row) {
                $rule = CostShareRule::tryFrom((string) ($row['rule'] ?? ''));
                if ($rule?->usesCopay() && ! is_numeric($row['copay'] ?? null)) {
                    $v->errors()->add("benefits.{$key}.copay", 'Enter the copay.');
                }
            }
        });

        $data = $validator->validate();
        $fsaKind = FsaKind::from($data['fsa_kind']);

        foreach (['spousal_surcharge_per_period', 'hsa_employee', 'hsa_employer', 'fsa_election', 'fsa_employer', 'fsa_carryover', 'hra_amount'] as $field) {
            $data[$field] = (float) ($data[$field] ?? 0);
        }
        if ($fsaKind === FsaKind::None) {
            $data['fsa_election'] = $data['fsa_employer'] = $data['fsa_carryover'] = 0.0;
        }

        // Absent reads as the unit every plan had before there was a choice.
        $data['premium_period'] ??= HealthPremiumPeriod::Paycheck->value;
        $data['sponsor_member_id'] = isset($data['sponsor_member_id']) ? (int) $data['sponsor_member_id'] : null;
        if (isset($data['new_sponsor_name'])) {
            // Typed in place of picking: a new adult, the plan's employee.
            $data['sponsor_member_id'] = HealthMember::query()->create([
                'comparison_id' => $comparison->id,
                'name' => $data['new_sponsor_name'],
                'role' => HealthMemberRole::Adult,
                'sort_order' => (int) $comparison->members()->max('sort_order') + 1,
            ])->id;
        }
        unset($data['new_sponsor_name']);
        foreach (['premium_employee_spouse', 'premium_employee_children', 'premium_family'] as $field) {
            $data[$field] = isset($data[$field]) ? (float) $data[$field] : null;
        }
        // Only an embedded deductible has a per-person figure inside family
        // coverage; an aggregate one keeps none, so ticking it back starts blank.
        $data['deductible_embedded_individual'] = $request->boolean('deductible_embedded') && isset($data['deductible_embedded_individual'])
            ? (float) $data['deductible_embedded_individual'] : null;

        return [
            'premium_pre_tax' => $request->boolean('premium_pre_tax'),
            'hsa_eligible' => $request->boolean('hsa_eligible'),
            'deductible_embedded' => $request->boolean('deductible_embedded'),
            'hsa_via_payroll' => $request->boolean('hsa_via_payroll'),
            'benefits' => HealthBenefits::fromArray($data['benefits'] ?? null)->toArray(),
        ] + $data;
    }

    private function copyName(HealthComparison $comparison, string $name): string
    {
        $taken = $comparison->plans()->pluck('name')->all();
        $base = mb_substr($name, 0, 52).' (copy';

        for ($n = 1; ; $n++) {
            $candidate = $base.($n === 1 ? ')' : " {$n})");
            if (! in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }
    }

    private function authorizeComparison(HealthComparison $comparison): void
    {
        abort_unless($comparison->user_id === CurrentUser::id(), 404);
    }
}
