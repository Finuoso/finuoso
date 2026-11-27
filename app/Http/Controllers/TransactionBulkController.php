<?php

namespace App\Http\Controllers;

use App\Enums\BulkAction;
use App\Models\Account;
use App\Models\Transaction;
use App\Services\TransactionBulkEditor;
use App\Support\CurrentUser;
use App\Support\LedgerFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The ledger's bulk edit: one action applied to many rows.
 *
 * Its own controller rather than a ninth method on TransactionController, which
 * is already eight actions of single-row work. The split is not size but kind:
 * every endpoint there takes a route-bound Transaction and this one takes a
 * *selection*, which is the only interesting thing about it.
 *
 * Validation is two passes because the payload depends on the action — there is
 * no rule set that is right for both "set this category" and "delete these" —
 * and BulkAction::rules() is where each action states its own.
 */
class TransactionBulkController extends Controller
{
    public function __construct(private readonly TransactionBulkEditor $editor) {}

    public function __invoke(Request $request, Account $account): JsonResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        $request->validate([
            'action' => ['required', Rule::enum(BulkAction::class)],
            // Exactly one of the two selection modes. `accepted` on `all` rather
            // than `boolean` so `all: false` is a malformed request instead of a
            // silent no-op that reports "Nothing to change" — the caller is
            // stating a mode, not answering a question.
            'ids' => ['required_without:all', 'array', 'max:10000'],
            'ids.*' => ['integer'],
            'all' => ['sometimes', 'accepted'],
            'filter' => ['sometimes', 'array'],
            ...Arr::prependKeysWith(LedgerFilter::rules(), 'filter.'),
        ]);

        $action = BulkAction::from((string) $request->input('action'));
        $payload = $request->validate($action->rules());

        return response()->json(
            $this->editor->apply($account, $this->select($request, $account), $action, $payload)->toArray()
        );
    }

    /**
     * Turn either selection mode into a plain id list, and do it here so that
     * nothing downstream ever sees a builder it could mutate.
     *
     * Both modes start from the *same seed* LedgerController::index() and
     * LedgerExportService::transactions() use — this account's rows, this user's
     * rows — which is what makes "the rows written" and "the rows the page
     * showed" one sentence rather than two that can drift.
     *
     * `all` cannot widen anything: every LedgerFilter clause is a `where`, so a
     * hand-built filter naming another user's category matches nothing rather
     * than reaching across, and there is no parameter that could add rows. Ids
     * take the same seed, so a foreign or stale id simply does not match — no
     * per-id 404, and a row deleted in another tab costs a count rather than a
     * 500. Either way the reported figure is what actually happened.
     *
     * @return Collection<int, int>
     */
    private function select(Request $request, Account $account): Collection
    {
        $query = Transaction::query()->forUser()->where('account_id', $account->id);

        return $request->boolean('all')
            ? LedgerFilter::fromArray($request->input('filter', []))->apply($query)->pluck('id')
            : $query->whereIn('id', $request->input('ids', []))->pluck('id');
    }
}
