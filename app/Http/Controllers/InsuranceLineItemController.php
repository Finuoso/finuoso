<?php

namespace App\Http\Controllers;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\InsuranceLineItem;
use App\Models\InsuranceScenario;
use App\Models\InsuranceYearOverride;
use App\Services\InsuranceNeedsProjector;
use App\Support\CurrentUser;
use App\Support\InsuranceLineItemInput;
use App\Support\NumericInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InsuranceLineItemController extends Controller
{
    // For projectionPools() — an override save re-projects the whole scenario,
    // and it must read the same pools the tabs do.
    use Concerns\BuildsInsuranceContext;

    public function store(Request $request, InsuranceScenario $scenario): RedirectResponse
    {
        $this->authorize($scenario);
        $data = $this->validated($request);
        // A new row joins the end of its kind's section; dragging it is how it moves.
        $data['sort_order'] = $scenario->nextLineItemPosition(InsuranceLineItemKind::from($data['kind']));
        $scenario->lineItems()->create($data);

        return $this->backToGrid($scenario->id, 'Line item added.');
    }

    public function update(Request $request, InsuranceLineItem $item): RedirectResponse
    {
        $this->authorize($item);
        $data = $this->validated($request);
        // A row whose kind changed has moved to another section, where its old
        // position means nothing; it goes to the end there, as a new row would.
        $kind = InsuranceLineItemKind::from($data['kind']);
        if ($kind !== $item->kind) {
            $data['sort_order'] = $item->scenario->nextLineItemPosition($kind);
        }
        $item->update($data);

        return $this->backToGrid($item->scenario_id, 'Line item updated.');
    }

    /**
     * Reorder one kind's section of the needs grid, from a drag. The ids must be
     * exactly that section's rows: the grid draws one section per kind and the
     * drag cannot leave it, so anything else is a page out of date with the
     * scenario rather than a request to honour in part.
     */
    public function order(Request $request, InsuranceScenario $scenario): JsonResponse
    {
        $this->authorize($scenario);
        $validated = $request->validate([
            'kind' => ['required', Rule::enum(InsuranceLineItemKind::class)],
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $ids = array_map('intval', $validated['ids']);
        $section = InsuranceLineItem::query()
            ->where('scenario_id', $scenario->id)
            ->where('kind', $validated['kind'])
            ->pluck('id')->all();

        if (count($ids) !== count($section) || array_diff($ids, $section) !== []) {
            throw ValidationException::withMessages([
                'ids' => 'The line items are out of date — reload the page.',
            ]);
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids as $position => $id) {
                InsuranceLineItem::query()->whereKey($id)->update(['sort_order' => $position]);
            }
        });

        return response()->json(['ids' => $ids]);
    }

    public function destroy(InsuranceLineItem $item): RedirectResponse
    {
        $this->authorize($item);
        $item->delete();

        return $this->backToGrid($item->scenario_id, 'Line item removed.');
    }

    /**
     * Line items are only ever edited from the needs grid, so that is where a
     * save returns. No fragment: the grid is the top of its own tab now, so
     * there is nothing to scroll past — and without one, modal-form.js takes its
     * bare-reload() path, which restores the scroll position instead of jumping
     * to the card header. On a grid this wide that is the difference between
     * landing where you were editing and landing at the start of the row.
     */
    private function backToGrid(int $scenarioId, string $status): RedirectResponse
    {
        return redirect()
            ->to(route('life-insurance.needs', $scenarioId))
            ->with('status', $status);
    }

    /**
     * Save one grid cell (amount override and/or note) and return the fully
     * recomputed projection — an override re-bases every later ghost, so the
     * client repaints from this response.
     */
    public function upsertOverride(
        Request $request,
        InsuranceNeedsProjector $projector,
        InsuranceLineItem $item,
        int $year,
    ): JsonResponse {
        $this->authorize($item);
        $scenario = $item->scenario;
        abort_unless($year >= $scenario->start_year && $year <= $scenario->end_year, 404);
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));

        $validated = $request->validate([
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $override = InsuranceYearOverride::query()->firstOrNew([
            'line_item_id' => $item->id, 'year' => $year,
        ]);
        if (array_key_exists('amount', $validated)) {
            $override->amount = $validated['amount'];
        }
        if (array_key_exists('note', $validated)) {
            $override->note = $validated['note'];
        }

        // A cell exists only while it carries an override or a note
        if ($override->amount === null && $override->note === null) {
            if ($override->exists) {
                $override->delete();
            }
            $amount = null;
            $note = null;
        } else {
            $override->user_id = $item->user_id;
            $override->save();
            $amount = $override->amount === null ? null : number_format((float) $override->amount, 2, '.', '');
            $note = $override->note;
        }

        // The same pools every other projection reads, rather than a second
        // hand-rolled list of them — one place to add a pool to, which is how
        // the retirement plan came to be missing from a re-listing here.
        $pools = $this->projectionPools();

        return response()->json([
            'amount' => $amount,
            'note' => $note,
            'projection' => $projector->project(
                $scenario,
                $scenario->lineItems()->with('yearOverrides')->get(),
                $pools['plans'],
                $pools['debts'],
                $pools['retirementAccounts'],
                $pools['accounts'],
                null,
                $pools['retirementPlan'],
            ),
        ]);
    }

    private function validated(Request $request): array
    {
        $kind = InsuranceLineItemKind::tryFrom((string) $request->input('kind'));
        $linkType = InsuranceLineItemLink::tryFrom((string) $request->input('linked_type'));
        $request->merge(NumericInput::sanitizeFields($request->all(), [
            'base_amount', 'growth_pct', 'apr_pct', 'monthly_payment', 'withdrawal_pct',
        ]));

        // Which sources this kind may draw from, straight off the link matrix,
        // so the rules and the picker cannot disagree about what is on offer.
        // An account link is out entirely once the user has turned the ledger
        // off — the picker hides it, and so must the rules. An unrecognized kind
        // leaves the list empty, which the enum rule below rejects anyway.
        $allowedLinks = $kind === null ? [] : InsuranceLineItemLink::forKind($kind);
        if (! CurrentUser::accountsEnabled()) {
            $allowedLinks = array_values(array_filter(
                $allowedLinks,
                fn (InsuranceLineItemLink $link) => $link !== InsuranceLineItemLink::Account,
            ));
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'kind' => ['required', Rule::enum(InsuranceLineItemKind::class)],
            'base_amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            // Blank means no growth, which is what 0 already stores — the column
            // is NOT NULL default 0 and stays that way, so a cleared box is
            // filled below rather than rejected. That is what makes the field's
            // "(optional)" marker true.
            'growth_pct' => ['nullable', 'numeric', 'min:-50', 'max:50'],
            'apr_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'monthly_payment' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            // A blank rate means the default share, not a zero one — a stored 0
            // would model a drawdown that never pays out.
            'withdrawal_pct' => ['nullable', 'numeric', 'min:0', 'max:20'],
            // Deliberately not YearParam's clamp: its current+2 ceiling is right
            // for a budget year and far too tight for a forty-year horizon.
            'start_year' => ['nullable', 'integer', 'min:1900', 'max:2200'],
            'end_year' => ['nullable', 'integer', 'min:1900', 'max:2200', 'gte:start_year'],
            // `prohibited` rather than `->only([])` for a kind no source serves:
            // Rule\Enum::isDesirable() guards its whitelist with `! empty($only)`,
            // so an empty one falls through to allowing *everything* — the
            // kinds that may link to nothing would accept every link there is.
            'linked_type' => $allowedLinks === []
                ? ['nullable', 'prohibited']
                : ['nullable', Rule::enum(InsuranceLineItemLink::class)->only($allowedLinks)],
            'linked_id' => match ($linkType) {
                InsuranceLineItemLink::DebtAccount => [
                    'required', 'integer',
                    Rule::exists('debt_accounts', 'id')->where('user_id', CurrentUser::id()),
                ],
                InsuranceLineItemLink::Account => [
                    'required', 'integer',
                    Rule::exists('accounts', 'id')->where('user_id', CurrentUser::id()),
                ],
                default => ['exclude'],
            },
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        // The post-validation rules live in App\Support\InsuranceLineItemInput
        // because the guided setup writes line items too, and every one of them
        // fails *silently* if the two writers drift — a field the kind or the
        // link makes meaningless is nulled here rather than ignored on the way
        // out, so the stored row says what it means.
        return InsuranceLineItemInput::normalize($data, $kind, $linkType);
    }

    private function authorize(InsuranceScenario|InsuranceLineItem $model): void
    {
        abort_unless($model->user_id === CurrentUser::id(), 404);
    }
}
