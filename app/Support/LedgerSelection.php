<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * A ledger selection, as the bulk bar posts it: ticked ids, or `all` plus the
 * page's filter. Shared by the bulk edit (TransactionBulkController) and the
 * rule it can derive from the same rows (LedgerRuleController::derive()), so
 * "the rows a rule was made from" and "the rows the batch wrote" are one
 * reading of one request.
 */
final class LedgerSelection
{
    /**
     * Exactly one of the two selection modes. `accepted` on `all` rather than
     * `boolean` so `all: false` is a malformed request instead of a silent
     * no-op that reports "Nothing to change": the caller is stating a mode, not
     * answering a question.
     *
     * @return array<string, array<int, mixed>|string>
     */
    public static function rules(): array
    {
        return [
            'ids' => ['required_without:all', 'array', 'max:10000'],
            'ids.*' => ['integer'],
            'all' => ['sometimes', 'accepted'],
            'filter' => ['sometimes', 'array'],
            ...Arr::prependKeysWith(LedgerFilter::rules(), 'filter.'),
        ];
    }

    /**
     * Turn either selection mode into a plain id list, so that nothing
     * downstream ever sees a builder it could mutate.
     *
     * Both modes start from the *same seed* LedgerController::index() and
     * LedgerExportService::transactions() use (this account's rows, this
     * user's rows), which is what makes "the rows written" and "the rows the
     * page showed" one sentence rather than two that can drift.
     *
     * `all` cannot widen anything: every LedgerFilter clause is a `where`, so a
     * hand-built filter naming another user's category matches nothing rather
     * than reaching across, and there is no parameter that could add rows. Ids
     * take the same seed, so a foreign or stale id simply does not match: no
     * per-id 404, and a row deleted in another tab costs a count rather than a
     * 500. Either way the reported figure is what actually happened.
     *
     * @return Collection<int, int>
     */
    public static function ids(Request $request, Account $account): Collection
    {
        $query = Transaction::query()->forUser()->where('account_id', $account->id);

        return $request->boolean('all')
            ? LedgerFilter::fromArray($request->input('filter', []))->apply($query)->pluck('id')
            : $query->whereIn('id', $request->input('ids', []))->pluck('id');
    }
}
