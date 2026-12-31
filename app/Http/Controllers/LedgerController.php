<?php

namespace App\Http\Controllers;

use App\BankSync\BankBalance;
use App\BankSync\HeldReview;
use App\BankSync\SuggestionReview;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\RemoteAccount;
use App\Models\Transaction;
use App\Services\CardPaymentPairing;
use App\Support\CategoryRuleMatcher;
use App\Support\CurrentUser;
use App\Support\DayRange;
use App\Support\LedgerFilter;
use App\Support\Money;
use App\Support\UserClock;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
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
            $account->transactions()->with(['category', 'transferPeer.account', 'transferPeer.category', 'splits.category'])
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
            // Card payments recorded on both sides and not yet linked, for the
            // same banner and review (the card-payment rule in
            // docs/transfer-rules.md). Not a bank-sync feature: two imported or
            // hand-entered rows pair as well as two synced ones.
            'payments' => app(CardPaymentPairing::class)->offers($account),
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
            // The payee rule that matches each row on this page, for the edit
            // dialog's "Your rule … files this payee" line and its Edit rule
            // button (the ledger-rule rule in docs/csv-import-rules.md).
            'rowRules' => $this->rowRules($transactions->items()),
            'opening' => $filter->isActive() || $transactions->hasMorePages()
                ? null
                : $this->openingLine($account, $transactions->items()),
            'currentBalance' => $account->currentBalance(),
            'clearedBalance' => $account->clearedBalance(),
            // Where a feed's bank disagrees with that figure (the drift-notice rule).
            'bankDrift' => BankBalance::driftNote($account),
            'categories' => Category::forUser()->ordered()->get(),
            // For the split editor's "Use my paycheck", and which of them each
            // deposit on the page already answered (the paycheck rule in
            // docs/bills-rules.md).
            'paychecks' => Bill::forUser()->incoming()->whereNull('paused_at')->with(['lines', 'dates'])->orderBy('name')->get()
                ->reject(fn (Bill $bill) => $bill->hasEnded())->values(),
            // *Record payment* on the bills page, which opens the form filled in.
            'recording' => $this->recording($request, $account),
            'answeredBy' => BillDate::forUser()->whereIn('transaction_id', $transactions->modelKeys())->pluck('bill_id', 'transaction_id'),
            'accounts' => Account::forUser()->where('active', true)
                ->ordered()->get(),
        ]);
    }

    /** @return array<string, string>|null the Add Transaction form's fields for a bill of this account */
    private function recording(Request $request, Account $account): ?array
    {
        $bill = $request->filled('bill')
            ? Bill::forUser()->outgoing()->where('account_id', $account->id)->find($request->integer('bill'))
            : null;
        $due = $bill?->agenda()->current();
        if ($due === null) {
            return null;
        }

        $today = UserClock::today();

        return [
            'bill' => (string) $bill->id,
            // What the bank would print, where that is known, so the next one matches.
            'payee' => $bill->merchant_key === null ? $bill->name : Str::title($bill->merchant_key),
            'amount' => Money::plain($due->amount),
            'date' => ($due->on->greaterThan($today) ? $today : $due->on)->toDateString(),
            'category' => (string) $bill->category_id,
        ];
    }

    /**
     * The balance the ledger starts from, for the line under its oldest row: the
     * figure every running balance above it is built on, which nothing on the
     * page used to say. Drawn, never written: a transaction would count as
     * income in every report. The date is left off when rows older than it
     * exist (history imported behind a later start), where it would read as out
     * of order.
     *
     * @param  list<Transaction>  $pageItems  the last page, newest first
     * @return array{amount: float, date: ?CarbonInterface}|null
     */
    private function openingLine(Account $account, array $pageItems): ?array
    {
        $oldest = end($pageItems);

        return $oldest === false ? null : [
            'amount' => (float) $account->starting_balance,
            'date' => $account->started_on->lessThanOrEqualTo($oldest->date) ? $account->started_on : null,
        ];
    }

    /**
     * The first of the user's rules that matches each row, the one that would
     * file it, keyed by transaction id. A rule match is unbadged everywhere,
     * so this is the only place the ledger names it.
     *
     * Re-matched as the page is drawn rather than stored, because no column
     * says which rule filed a row (`remote_transactions.resolved_via` keeps
     * only the tier, and imported and hand-entered rows keep nothing), and
     * because what the reader needs is the rule to edit *now*. So the dialog
     * says "files" or "would file", never "filed". Fifty rows against the
     * rule list in memory is substring checks, no query per row. Transfer legs
     * and split rows are left out: a rule never files either.
     *
     * @param  list<Transaction>  $pageItems
     * @return array<int, CategoryRule>
     */
    private function rowRules(array $pageItems): array
    {
        $rules = CategoryRule::forUser()->with('category')->ordered()->orderBy('id')->get();
        if ($rules->isEmpty()) {
            return [];
        }

        $matcher = new CategoryRuleMatcher($rules);
        $found = [];
        foreach ($pageItems as $transaction) {
            if ($transaction->transfer_id !== null || $transaction->splits->isNotEmpty()) {
                continue;
            }
            $rule = $matcher->match((string) $transaction->payee, $transaction->memo);
            if ($rule !== null) {
                $found[$transaction->id] = $rule;
            }
        }

        return $found;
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
                        $q->where(DayRange::on('date', $oldest->date))->where('id', '<', $oldest->id);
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
