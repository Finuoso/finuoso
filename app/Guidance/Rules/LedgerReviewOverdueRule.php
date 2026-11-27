<?php

namespace App\Guidance\Rules;

use App\Enums\BankConnectionStatus;
use App\Enums\TransactionSource;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Http\Controllers\LedgerSuggestionController;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Synced rows that have waited too long for a look: still uncategorized, or
 * filed automatically and not yet seen in a category review.
 *
 * The ledger already says both every time it is opened — "N need a category"
 * and the review banner — which is exactly why this is not a daily alert: a
 * queue the reader works through weekly is fine, and one nobody has opened in
 * a month is the problem. So it is aged, not counted: a row counts only once
 * it has been in the ledger `finuoso.bank_sync.review_after_days` (30) — from
 * when it **entered the ledger**, never its posted date, or a first sync of
 * ninety days of history would be overdue the day it arrived. See the review
 * checkpoint in the suggestion-review rule, docs/bank-sync-rules.md.
 *
 * Only synced rows: an imported row was shown on its preview before it was
 * written, and a hand-entered one was categorized (or not) by the person
 * typing it. Monthly, like bank-held-review: a backlog cleared and refilled
 * by later syncs is a new fact.
 */
class LedgerReviewOverdueRule extends GuidanceRule
{
    public function key(): string
    {
        return 'ledger-review-overdue';
    }

    public function label(): string
    {
        return 'Bank transactions waiting for a look';
    }

    public function description(): string
    {
        return 'Synced transactions that have sat uncategorized, or filed automatically and unreviewed, for over a month.';
    }

    public function priority(): int
    {
        return 36;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function requiresAccounts(): bool
    {
        return true;
    }

    public function helpKey(): ?string
    {
        return 'bank-sync';
    }

    public function dormantReason(User $user): ?string
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return 'once bank sync is available on this server';
        }

        return BankConnection::forUser()->where('status', '!=', BankConnectionStatus::Disconnected)->doesntExist()
            ? 'once you connect a bank'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return null;
        }

        $overdue = self::overdueByAccount();
        if ($overdue === []) {
            return null;
        }

        // The ledger whose oldest waiting row is oldest is where to start.
        uasort($overdue, fn (array $a, array $b) => $a['oldest'] <=> $b['oldest']);
        $first = array_key_first($overdue);
        $total = array_sum(array_column($overdue, 'count'));
        $ledgers = count($overdue);
        $days = (int) config('finuoso.bank_sync.review_after_days');

        return new Nudge(
            key: $this->key(),
            title: $total === 1
                ? '1 bank transaction has waited over '.$days.' days for a look'
                : "{$total} bank transactions have waited over {$days} days for a look",
            body: ($total === 1 ? 'It is' : 'They are').' uncategorized, or filed automatically and not yet reviewed'
                .($ledgers > 1 ? ", across {$ledgers} accounts" : '')
                .'. Until '.($total === 1 ? 'it is' : 'they are').' looked at, your spending by category may be off.',
            ctaLabel: 'Review categories',
            ctaUrl: route('ledger.index', $first).'?'.http_build_query([
                LedgerSuggestionController::RUN => 1,
                'review' => 1,
            ]),
            severity: Severity::Info,
            context: ['overdue' => $total, 'accounts' => $ledgers],
        );
    }

    /**
     * Overdue rows per active, visible ledger: synced rows still awaiting a
     * category, plus synced rows a tier filed after the ledger's review
     * checkpoint, each counted once it is older than the threshold.
     *
     * @return array<int, array{count: int, oldest: string}>
     */
    public static function overdueByAccount(): array
    {
        $accountIds = Account::visible()->where('active', true)->pluck('id');
        if ($accountIds->isEmpty()) {
            return [];
        }
        $cutoff = now()->subDays((int) config('finuoso.bank_sync.review_after_days'));

        $waiting = Transaction::query()
            ->whereIn('account_id', $accountIds)
            ->needsCategory()
            ->where('created_at', '<', $cutoff)
            ->groupBy('account_id')
            ->get(['account_id', DB::raw('count(*) as n'), DB::raw('min(created_at) as oldest')]);

        $unseen = Transaction::query()
            ->join('remote_transactions', 'remote_transactions.transaction_id', '=', 'transactions.id')
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->whereIn('transactions.account_id', $accountIds)
            ->where('transactions.source', TransactionSource::Sync)
            ->whereNotNull('transactions.category_id')
            ->whereNotNull('remote_transactions.resolved_via')
            ->where('transactions.created_at', '<', $cutoff)
            ->where(fn ($q) => $q->whereNull('accounts.categories_reviewed_at')
                ->orWhereColumn('transactions.created_at', '>', 'accounts.categories_reviewed_at'))
            ->groupBy('transactions.account_id')
            ->get(['transactions.account_id', DB::raw('count(*) as n'), DB::raw('min(transactions.created_at) as oldest')]);

        $overdue = [];
        foreach ([...$waiting, ...$unseen] as $row) {
            $id = (int) $row->account_id;
            $oldest = (string) $row->oldest;
            $overdue[$id] = [
                'count' => ($overdue[$id]['count'] ?? 0) + (int) $row->n,
                'oldest' => isset($overdue[$id]) ? min($overdue[$id]['oldest'], $oldest) : $oldest,
            ];
        }

        return $overdue;
    }
}
