<?php

namespace App\Http\Controllers;

use App\Enums\HealthService;
use App\Models\HealthComparison;
use App\Models\HealthScenario;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What-if events on a comparison, written whole from one modal: the person,
 * the items and the optional yearly chance. The items are a list the modal
 * posts in full every time, so an edit replaces them rather than patching. See
 * the what-if rule in docs/health-insurance-rules.md.
 */
class HealthScenarioController extends Controller
{
    public function store(Request $request, HealthComparison $comparison): RedirectResponse
    {
        abort_unless($comparison->user_id === CurrentUser::id(), 404);

        HealthScenario::query()->create($this->validated($request, $comparison) + [
            'comparison_id' => $comparison->id,
            'sort_order' => (int) HealthScenario::forUser()->where('comparison_id', $comparison->id)->max('sort_order') + 1,
        ]);

        return redirect()->back()->with('status', 'What-if added.');
    }

    public function update(Request $request, HealthScenario $scenario): RedirectResponse
    {
        abort_unless($scenario->user_id === CurrentUser::id(), 404);
        $scenario->update($this->validated($request, $scenario->comparison, $scenario));

        return redirect()->back()->with('status', 'What-if updated.');
    }

    public function destroy(HealthScenario $scenario): RedirectResponse
    {
        abort_unless($scenario->user_id === CurrentUser::id(), 404);
        $scenario->delete();

        return redirect()->back()->with('status', 'What-if removed.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, HealthComparison $comparison, ?HealthScenario $scenario = null): array
    {
        $input = NumericInput::sanitizeFields($request->all(), ['chance_pct']);
        foreach ((array) ($input['items'] ?? []) as $i => $item) {
            if (is_array($item)) {
                $input['items'][$i]['unit_cost'] = NumericInput::sanitize($item['unit_cost'] ?? null);
            }
        }
        $request->replace($input);

        $data = $request->validate([
            'member_id' => ['required', 'integer', Rule::exists('health_members', 'id')->where('comparison_id', $comparison->id)],
            'name' => ['required', 'string', 'max:60', Rule::unique('health_scenarios', 'name')
                ->where('comparison_id', $comparison->id)->ignore($scenario?->id)],
            'chance_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.name' => ['required', 'string', 'max:60'],
            'items.*.service' => ['required', Rule::enum(HealthService::class)],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'items.*.count' => ['required', 'integer', 'min:1', 'max:366'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'member_id.exists' => 'Choose someone in this comparison.',
            'name.unique' => 'This comparison already has a what-if by that name.',
            'items.required' => 'Add at least one kind of care.',
            'items.*.unit_cost.required' => 'Enter what this is billed at.',
        ]);

        $data['items'] = array_values(array_map(fn (array $item) => [
            'name' => $item['name'],
            'service' => $item['service'],
            'unit_cost' => round((float) $item['unit_cost'], 2),
            'count' => (int) $item['count'],
        ], $data['items']));
        $data['chance_pct'] = isset($data['chance_pct']) && $data['chance_pct'] !== '' ? (float) $data['chance_pct'] : null;

        return $data;
    }
}
