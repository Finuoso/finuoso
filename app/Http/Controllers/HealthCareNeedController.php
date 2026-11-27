<?php

namespace App\Http\Controllers;

use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthNeedPrice;
use App\Services\HealthPlanCostCalculator;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The care a household expects, one need per person and kind of care.
 *
 * The modal writes the whole need (and its per-plan prices) and redirects; the
 * grid's count cells autosave through counts(), which answers with the
 * recomputed comparison so the results strip repaints from the server's own
 * arithmetic — the browser never works out a cost. See the one-engine rule in
 * docs/health-insurance-rules.md.
 */
class HealthCareNeedController extends Controller
{
    public function store(Request $request, HealthComparison $comparison): RedirectResponse
    {
        abort_unless($comparison->user_id === CurrentUser::id(), 404);
        [$data, $prices] = $this->validated($request, $comparison);

        DB::transaction(function () use ($data, $prices, $comparison) {
            $need = HealthCareNeed::query()->create($data + [
                'sort_order' => (int) HealthCareNeed::forUser()->where('member_id', $data['member_id'])->max('sort_order') + 1,
            ]);
            $this->writePrices($need, $comparison, $prices);
        });

        return redirect()->back()->with('status', 'Care need added.');
    }

    public function update(Request $request, HealthCareNeed $need): RedirectResponse
    {
        $comparison = $this->ownedComparison($need);
        [$data, $prices] = $this->validated($request, $comparison);

        DB::transaction(function () use ($need, $data, $prices, $comparison) {
            $need->update($data);
            $this->writePrices($need, $comparison, $prices);
        });

        return redirect()->back()->with('status', 'Care need updated.');
    }

    public function destroy(HealthCareNeed $need): RedirectResponse
    {
        $this->ownedComparison($need);
        $need->delete();

        return redirect()->back()->with('status', 'Care need removed.');
    }

    /** One count cell's autosave. Answers with the need's counts and the whole recomputed comparison. */
    public function counts(Request $request, HealthCareNeed $need, HealthPlanCostCalculator $calculator): JsonResponse
    {
        $comparison = $this->ownedComparison($need);
        $rules = [];
        foreach (HealthUsageLevel::cases() as $level) {
            $rules[$level->countColumn()] = ['sometimes', 'required', 'integer', 'min:0', 'max:366'];
        }
        $data = $request->validate($rules, [
            '*.integer' => 'Enter a whole number of times.',
            '*.max' => 'At most 366 times a year.',
        ]);
        $need->update($data);

        $comparison->load(['plans', 'members.needs.prices', 'coverageOptions.assignments']);

        return response()->json([
            'need' => $need->only(array_keys($rules)),
            'results' => $calculator->compare($comparison)->toArray(),
        ]);
    }

    /** @return array{0: array<string, mixed>, 1: array<int, float|null>} the need's fields, and plan id => price (null = none) */
    private function validated(Request $request, HealthComparison $comparison): array
    {
        $input = NumericInput::sanitizeFields($request->all(), ['unit_cost']);
        foreach ((array) ($input['prices'] ?? []) as $planId => $price) {
            $input['prices'][$planId] = NumericInput::sanitize($price);
        }
        $request->replace($input);

        $count = ['required', 'integer', 'min:0', 'max:366'];
        $data = $request->validate([
            'member_id' => ['required', 'integer', Rule::exists('health_members', 'id')->where('comparison_id', $comparison->id)],
            'name' => ['required', 'string', 'max:60'],
            'service' => ['required', Rule::enum(HealthService::class)],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'low_count' => $count,
            'medium_count' => $count,
            'high_count' => $count,
            'prices' => ['nullable', 'array'],
            'prices.*' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['member_id.exists' => 'Choose someone in this comparison.']);

        $planIds = $comparison->plans()->pluck('id')->all();
        $prices = [];
        foreach ((array) ($data['prices'] ?? []) as $planId => $price) {
            if (! in_array((int) $planId, $planIds, true)) {
                throw ValidationException::withMessages(['prices' => 'One of those plans is not in this comparison.']);
            }
            $prices[(int) $planId] = $price === null || $price === '' ? null : (float) $price;
        }
        unset($data['prices']);

        return [$data, $prices];
    }

    /** A blank price removes the override; the need's own price then applies to that plan. */
    private function writePrices(HealthCareNeed $need, HealthComparison $comparison, array $prices): void
    {
        foreach ($comparison->plans()->pluck('id') as $planId) {
            $price = $prices[$planId] ?? null;
            $existing = HealthNeedPrice::forUser()->where('need_id', $need->id)->where('plan_id', $planId)->first();

            if ($price === null) {
                $existing?->delete();
            } elseif ($existing) {
                $existing->update(['unit_cost' => $price]);
            } else {
                HealthNeedPrice::query()->create(['need_id' => $need->id, 'plan_id' => $planId, 'unit_cost' => $price]);
            }
        }
    }

    private function ownedComparison(HealthCareNeed $need): HealthComparison
    {
        abort_unless($need->user_id === CurrentUser::id(), 404);

        return $need->member->comparison;
    }
}
