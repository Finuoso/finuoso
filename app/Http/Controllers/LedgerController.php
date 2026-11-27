<?php

namespace App\Http\Controllers;

use App\BankSync\HeldReview;
use App\BankSync\SuggestionReview;
use App\Models\Account;
use App\Models\Category;
use App\Models\RemoteAccount;
use App\Models\Transaction;
use App\Support\CurrentUser;
use App\Support\LedgerFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\View\View;

class LedgerController extends Controller
{
    public function index(Request $request, Account $account): View
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        $filter = LedgerFilter::fromRequest($request);

        // A transfer's Payee link carries ?highlight={peerId} so the peer account's
        // ledger can scroll to and flash that row — but it is 50/page, so the row is
        // rarely on page 1. Resolve which page it is actually on, unless an explicit
        // ?page= is already present (a highlight link never carries one itself).
        // `highlight` deliberately stays out of $filters: it names a row to look at,
        // not a narrowing of what is shown, and must not trip $filtered/the Clear link.
        $highlightId = $request->integer('highlight') ?: null;
        $page = null;
        if ($highlightId && ! $request->has('page')) {
            $target = $account->transactions()->find($highlightId);
            if ($target) {
                $newer = $account->transactions()
                    ->where(fn ($q) => $q->where('date', '>', $target->date)
                        ->orWhere(fn ($q) => $q->where('date', $target->date)->where('id', '>', $target->id)))
                    ->count();
                $page = intdiv($newer, 50) + 1;
            }
        }

        // The clauses themselves live on LedgerFilter, because the Export modal
        // runs the same query and two copies would drift.
        $query = $filter->apply(
            $account->transactions()->with(['category', 'transferPeer.account', 'splits.category'])
        );

        // ?categorize runs the category review and opens it (the manual run in
        // the suggestion-review rule). It is an action, not a view of the
        // ledger, so the page links leave it behind rather than re-running the
        // classifier on every page turn.
        $runReview = $request->boolean(LedgerSuggestionController::RUN);

        $transactions = $query
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(50, ['*'], 'page', $page)
            ->appends(Arr::except($request->query(), ['page', LedgerSuggestionController::RUN]));

        $suggestionGroups = app(SuggestionReview::class)->groups($account, scan: $runReview);

        return view('ledger.index', [
            'account' => $account,
            'transactions' => $transactions,
            'filters' => $filter->toArray(),
            'filtered' => $filter->isActive(),
            'filter' => $filter,
            // The Export modal names how many rows each timeframe covers, so
            // "current filter" vs "everything" is a visible difference rather
            // than a guess. The filtered count is the paginator's own total; the
            // other is one count() and is skipped when nothing is filtered,
            // since the two are then the same number.
            'exportCount' => $transactions->total(),
            'exportTotal' => $filter->isActive()
                ? $account->transactions()->count()
                : $transactions->total(),
            'balances' => $filter->isActive() ? [] : $this->runningBalances($account, $transactions->items()),
            // The bank feed writing into this ledger, for the header's "Synced"
            // line. Nothing while bank sync is off, since nothing is syncing.
            'feed' => config('finuoso.bank_sync.enabled')
                ? RemoteAccount::query()->where('account_id', $account->id)->with('connection')->first()
                : null,
            // Rows a sync held back from this ledger as possible duplicates, for
            // the same line's link to the review page (the held-review rule).
            // The review queue's size, for the header's link into it, and what the
            // classifier guessed for this ledger's uncategorized synced rows —
            // the whole ledger's, not this page's, gathered by merchant for the
            // banner and its review modal. Offered and never applied (the
            // suggestion-review rule in docs/bank-sync-rules.md).
            'feedReview' => config('finuoso.bank_sync.enabled')
                ? $account->transactions()->needsCategory()->count()
                : 0,
            'suggestionGroups' => $suggestionGroups,
            // Habits worth a rule ("Remember these?") — only on the manual run,
            // since finding them walks the ledger's history.
            'proposals' => $runReview
                ? app(SuggestionReview::class)->proposals($account, $suggestionGroups)
                : collect(),
            'reviewRun' => $runReview,
            // What a sync filed by itself since this ledger was last reviewed —
            // a query, so cheap enough for the banner to count every load.
            'autoFiled' => app(SuggestionReview::class)->autoFiled($account),
            // Every row that could take a category and has none, whatever its
            // source — what the header's Review categories link speaks for.
            'awaitingCategory' => $account->transactions()->awaitingCategory()->count(),
            'feedHeld' => config('finuoso.bank_sync.enabled')
                ? (app(HeldReview::class)->counts((int) $account->user_id)[$account->id] ?? 0)
                : 0,
            'currentBalance' => $account->currentBalance(),
            'clearedBalance' => $account->clearedBalance(),
            'categories' => Category::forUser()->ordered()->get(),
            'accounts' => Account::forUser()->where('active', true)
                ->orderBy('name')->get(),
        ]);
    }

    /**
     * Running balance for one newest-first page: one aggregate anchors the
     * balance just before the page's oldest row, then the page is walked
     * oldest-to-newest in PHP. Keyed by transaction id.
     *
     * @param  list<Transaction>  $pageItems
     * @return array<int, float>
     */
    private function runningBalances(Account $account, array $pageItems): array
    {
        if ($pageItems === []) {
            return [];
        }

        $oldest = end($pageItems);
        $before = (float) $account->transactions()
            ->where(function ($q) use ($oldest) {
                $q->where('date', '<', $oldest->date->toDateString())
                    ->orWhere(function ($q) use ($oldest) {
                        $q->where('date', $oldest->date->toDateString())->where('id', '<', $oldest->id);
                    });
            })
            ->sum('amount');

        $running = (float) $account->starting_balance + $before;
        $balances = [];
        foreach (array_reverse($pageItems) as $transaction) {
            $running = round($running + (float) $transaction->amount, 2);
            $balances[$transaction->id] = $running;
        }

        return $balances;
    }
}
