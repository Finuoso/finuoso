<?php

namespace App\Http\Controllers;

use App\Enums\MilestoneAnchor;
use App\Http\Controllers\Concerns\BuildsRetirementContext;
use App\Models\RetirementMilestone;
use App\Models\RetirementStrategy;
use App\Retirement\MilestoneRegistry;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The changes a retirement plan makes to itself along the way.
 *
 * Every kind validates itself: the controller asks the registry for the handler
 * named by `type` and applies its rules() to the posted `params`, so adding a
 * milestone kind needs nothing here. The DebtPlanActionController shape, and the
 * same division — **this controller names no kind-specific field**, and the one
 * place it knows anything about them is a sanitization allowlist.
 *
 * What it *does* own is the timing, because `anchor` and `anchor_offset` are
 * columns rather than params: a milestone kind has no opinion about when it
 * happens, and the anchor's own bounds are what a year, an age and an offset
 * from retirement each need.
 *
 * Two owners, hence two create routes. Posting to /retirement/milestones makes
 * a **fact** on the situation, seen by every course; posting to
 * /retirement-strategies/{strategy}/milestones makes a **proposal** on that
 * strategy. Update and delete are flat, because the id already says which.
 */
class RetirementMilestoneController extends Controller
{
    use BuildsRetirementContext;

    /** Money and rate fields any milestone might post, sanitized before validation. */
    private const NUMERIC_PARAMS = [
        'percent', 'to_return_pct', 'return_pct', 'amount', 'monthly_amount',
        'growth_pct', 'share_pct', 'amount_monthly',
    ];

    public function store(Request $request, MilestoneRegistry $registry): RedirectResponse
    {
        return $this->create($request, $registry, null);
    }

    public function storeForStrategy(
        Request $request,
        RetirementStrategy $strategy,
        MilestoneRegistry $registry,
    ): RedirectResponse {
        $this->ownedStrategy($strategy);

        return $this->create($request, $registry, $strategy);
    }

    public function update(
        Request $request,
        RetirementMilestone $milestone,
        MilestoneRegistry $registry,
    ): RedirectResponse {
        $this->ownedMilestone($milestone);

        // Re-validated against the *stored* type, which cannot change — which is
        // why the modal's Kind picker is disabled in edit mode.
        $milestone->update($this->validatedTiming($request) + [
            'params' => $this->validatedParams($request, $registry, (string) $milestone->type),
            'note' => $this->validatedNote($request),
        ]);

        return redirect()->back()->with('status', 'Milestone updated.');
    }

    public function destroy(RetirementMilestone $milestone): RedirectResponse
    {
        $this->ownedMilestone($milestone);
        $milestone->delete();

        return redirect()->back()->with('status', 'Milestone removed.');
    }

    /**
     * The note, as the modal's field allows it (maxlength 2000). It was written
     * unvalidated: the column is `text`, so one account could store megabytes a
     * row, and an array posted as `note` was a 500.
     */
    private function validatedNote(Request $request): ?string
    {
        return $request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null;
    }

    private function create(
        Request $request,
        MilestoneRegistry $registry,
        ?RetirementStrategy $strategy,
    ): RedirectResponse {
        $type = $request->validate([
            'type' => ['required', 'string', Rule::in($registry->keys())],
        ])['type'];

        $timing = $this->validatedTiming($request);

        RetirementMilestone::create($timing + [
            'strategy_id' => $strategy?->id,
            'type' => $type,
            'sort_order' => $this->nextSortOrder($strategy),
            'params' => $this->validatedParams($request, $registry, $type),
            'note' => $this->validatedNote($request),
        ]);

        return redirect()->back()->with('status', 'Milestone added.');
    }

    /**
     * When it happens. The offset's bounds come from the anchor itself — an age
     * and a calendar year are not remotely the same range, and validating both
     * against one span would accept "at age 2038".
     *
     * @return array{anchor: string, anchor_offset: int}
     */
    private function validatedTiming(Request $request): array
    {
        $anchor = $request->validate([
            'anchor' => ['required', Rule::enum(MilestoneAnchor::class)],
        ])['anchor'];

        $bounds = MilestoneAnchor::from($anchor)->bounds();

        return [
            'anchor' => $anchor,
            'anchor_offset' => (int) $request->validate([
                'anchor_offset' => ['required', 'integer', 'min:'.$bounds['min'], 'max:'.$bounds['max']],
            ])['anchor_offset'],
        ];
    }

    /**
     * Run the handler's own rules over the posted params. Keys are validated
     * under a `params.` prefix so the error bag matches the field names, then
     * the prefix is stripped for storage.
     */
    private function validatedParams(Request $request, MilestoneRegistry $registry, string $type): array
    {
        $request->merge([
            'params' => NumericInput::sanitizeFields(
                (array) $request->input('params', []),
                self::NUMERIC_PARAMS,
            ),
        ]);

        $handler = $registry->get($type);

        $rules = [];
        foreach ($handler->rules() as $key => $rule) {
            $rules["params.{$key}"] = $rule;
        }

        $messages = [];
        foreach ($handler->messages() as $key => $message) {
            $messages["params.{$key}"] = $message;
        }

        return $request->validate($rules, $messages)['params'] ?? [];
    }

    /**
     * Append-order within one owner. Ties on the same month are broken by this,
     * so "sell the house" stays ahead of "move the proceeds" if that is the
     * order they were entered in.
     */
    private function nextSortOrder(?RetirementStrategy $strategy): int
    {
        return (int) RetirementMilestone::forUser()
            ->where('strategy_id', $strategy?->id)
            ->max('sort_order') + 1;
    }

    private function ownedMilestone(RetirementMilestone $milestone): void
    {
        abort_if($milestone->user_id !== CurrentUser::id(), 404);
    }
}
