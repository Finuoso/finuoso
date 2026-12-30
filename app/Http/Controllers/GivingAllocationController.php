<?php

namespace App\Http\Controllers;

use App\Enums\GivingAllocationMode;
use App\Enums\GivingCadence;
use App\Giving\GivingPlanCalculator;
use App\Giving\GivingYear;
use App\Models\GivingAllocation;
use App\Models\GivingCause;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * One cause's share of one year, written by the Causes grid's autosaving cell
 * and its $/%, cadence and budget line selects. Answers with the year recomputed by
 * GivingPlanCalculator, so the page repaints the server's figures and never
 * works a total out for itself (the health care tab's arrangement).
 *
 * Going over the plan is accepted like any other save — the over-plan rule.
 * An emptied cell deletes the year's allocation; the cause stays.
 */
class GivingAllocationController extends Controller
{
    public function update(Request $request, int $year, GivingCause $cause): JsonResponse
    {
        abort_unless($cause->user_id === CurrentUser::id(), 404);
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        $request->merge(NumericInput::sanitizeFields($request->all(), ['value']));

        $existing = GivingAllocation::forUser()->where('giving_cause_id', $cause->id)->where('year', $year)->first();
        $mode = GivingAllocationMode::tryFrom((string) $request->input('mode')) ?? $existing?->mode ?? GivingAllocationMode::Amount;

        $data = $request->validate([
            'value' => ['sometimes', 'nullable', 'numeric', 'min:0', $mode === GivingAllocationMode::Percent ? 'max:100' : 'max:999999999'],
            'mode' => ['sometimes', Rule::enum(GivingAllocationMode::class)],
            'cadence' => ['sometimes', Rule::enum(GivingCadence::class)],
            'line' => ['sometimes', 'required', 'string'],
        ], [
            'value.max' => $mode === GivingAllocationMode::Percent ? 'A share of the plan is at most 100%.' : 'That amount is too large.',
        ]);

        if (isset($data['line'])) {
            $data = $this->chosenLine($data['line'], $year) + $data;
            unset($data['line']);
        }

        // Switching $ ↔ % without a new value keeps what the row comes to over the
        // year: $500 a year of a $2,000 plan becomes 25%, not 500%.
        if ($existing && isset($data['mode']) && ! array_key_exists('value', $data)
            && $existing->mode !== GivingAllocationMode::from($data['mode'])) {
            $data += $this->converted($existing, GivingAllocationMode::from($data['mode']), $year);
        }

        if (array_key_exists('value', $data) && $data['value'] === null) {
            $existing?->delete();
            $existing = null;
        } else {
            $existing = GivingAllocation::query()->updateOrCreate(
                ['giving_cause_id' => $cause->id, 'year' => $year],
                $data + [
                    'mode' => $existing?->mode ?? GivingAllocationMode::Amount,
                    'value' => $existing?->value ?? 0,
                    'cadence' => $existing?->cadence ?? GivingCadence::Annual,
                ],
            );
        }

        $giving = GivingYear::load($year);

        return response()->json([
            'allocation' => $existing ? [
                'mode' => $existing->mode->value,
                'value' => $existing->value,
                'cadence' => $existing->cadence->value,
                'line' => $giving->lineChoice($cause),
            ] : null,
            'summary' => $giving->summary->toArray(),
            'lines' => $giving->lines->toArray(),
        ]);
    }

    /**
     * The Comes out of picker's answer as columns: one of the plan's lines, or
     * GivingYear::OFF_LINE. The main line is stored as null, so the cause follows
     * it if the plan's main line changes.
     *
     * @return array{category_id: int|null, off_line: bool}
     */
    private function chosenLine(string $choice, int $year): array
    {
        if ($choice === GivingYear::OFF_LINE) {
            return ['category_id' => null, 'off_line' => true];
        }

        $line = GivingYear::load($year)->lines->find((int) $choice);
        if ($line === null) {
            throw ValidationException::withMessages(['line' => 'That budget line is not part of this plan.']);
        }

        return ['category_id' => $line->isMain ? null : $line->category->id, 'off_line' => false];
    }

    /** @return array{value: float, cadence?: string} */
    private function converted(GivingAllocation $allocation, GivingAllocationMode $to, int $year): array
    {
        $pool = (float) (GivingYear::load($year)->plan?->pool_amount ?? 0);
        $annual = app(GivingPlanCalculator::class)->annual($allocation, $pool);

        if ($to === GivingAllocationMode::Percent) {
            return ['value' => $pool > 0 ? min(100.0, round($annual / $pool * 100, 2)) : 0.0];
        }

        return ['value' => $annual, 'cadence' => GivingCadence::Annual->value];
    }
}
