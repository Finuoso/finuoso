<?php

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Support\LedgerFilter;
use App\Support\Money;
use App\Support\Qif\QifRecord;
use App\Support\Qif\QifSplit;
use Generator;
use Illuminate\Support\LazyCollection;

/**
 * Rows for the ledger export, in either format, from one query.
 *
 * Two things here are rules rather than choices:
 *
 *  - **Oldest first.** The ledger *screen* is newest-first, and this is
 *    deliberately the other way round. A running balance means nothing in any
 *    other order, and every spreadsheet and importer expects ascending dates.
 *  - **Nothing is loaded whole.** A ledger has no upper bound and production is
 *    a 2 GB box, so the query is walked with lazyById() inside a generator and
 *    handed straight to a streaming writer.
 */
class LedgerExportService
{
    /**
     * @return Generator<int, list<string>>
     */
    public function csvRows(Account $account, LedgerFilter $filter, LedgerExportOptions $options): Generator
    {
        yield $options->header();

        $running = (float) $account->starting_balance;

        foreach ($this->transactions($account, $filter) as $transaction) {
            $running = round($running + (float) $transaction->amount, 2);
            $splits = $options->splitRows ? $transaction->splits : collect();

            if ($splits->isEmpty()) {
                yield $this->row($transaction, $options, $options->balance ? $running : null);

                continue;
            }

            // A split transaction expands into one row per split, so the
            // category detail is not lost to a single "— Split —" line. The
            // balance lands on the row that *completes* the transaction and is
            // blank on the others: intermediate figures would be balances the
            // account never actually held.
            $last = $splits->count() - 1;
            foreach ($splits->values() as $i => $split) {
                yield $this->splitRow(
                    $transaction,
                    $split,
                    $options,
                    $options->balance && $i === $last ? $running : null,
                );
            }
        }
    }

    /**
     * @return Generator<int, QifRecord>
     */
    public function qifRecords(Account $account, LedgerFilter $filter): Generator
    {
        foreach ($this->transactions($account, $filter) as $transaction) {
            $splits = $transaction->splits;
            $sign = (float) $transaction->amount < 0 ? -1 : 1;

            yield new QifRecord(
                date: $transaction->date->toDateString(),
                amount: Money::plain($transaction->amount),
                payee: (string) $transaction->payee,
                memo: $transaction->memo,
                cleared: $transaction->status === TransactionStatus::Cleared,
                // QIF's own Group:Name subcategory syntax, which is exactly the
                // shape Finuoso's group_name + name already has. The CSV writes
                // the bare name instead — see categoryName().
                category: $this->qifCategory($transaction),
                transfer: $transaction->isTransfer()
                    ? $transaction->transferPeer?->account?->name
                    : null,
                // QIF splits are native, so they are always written; the CSV's
                // split-rows toggle has no counterpart here.
                splits: $splits->map(fn (TransactionSplit $split) => new QifSplit(
                    amount: Money::plain($sign * (float) $split->amount),
                    category: $split->category
                        ? $this->qualified($split->category->group_name, $split->category->name)
                        : null,
                    memo: $split->memo,
                ))->all(),
            );
        }
    }

    /**
     * @return LazyCollection<int, Transaction>
     */
    private function transactions(Account $account, LedgerFilter $filter): LazyCollection
    {
        return $filter->apply(
            $account->transactions()->with(['category', 'splits.category', 'transferPeer.account'])
        )
            ->orderBy('date')->orderBy('id')
            // lazy(), not lazyById(): lazyById chunks on `where id > last seen`,
            // which is only sound when id is also the sort. Under a date sort it
            // silently drops any row whose id is lower than the previous chunk's
            // highest — a later-dated row entered earlier. lazy() pages by offset,
            // keeps this ordering, and still eager-loads per chunk.
            ->lazy(500);
    }

    /** @return list<string> */
    private function row(Transaction $transaction, LedgerExportOptions $options, ?float $balance): array
    {
        return $this->compose(
            $transaction,
            $options,
            $balance,
            category: $this->categoryName($transaction),
            memo: (string) $transaction->memo,
            amount: (float) $transaction->amount,
        );
    }

    /** @return list<string> */
    private function splitRow(
        Transaction $transaction,
        TransactionSplit $split,
        LedgerExportOptions $options,
        ?float $balance,
    ): array {
        // A split row is stored in its parent's direction, so the parent's sign
        // is applied here. A paycheck's deduction is stored negative and must
        // keep it: abs() would export the rows adding up to more than was paid.
        $sign = (float) $transaction->amount < 0 ? -1 : 1;

        return $this->compose(
            $transaction,
            $options,
            $balance,
            category: $split->category?->name ?? '',
            // A split without its own memo falls back to the parent's rather
            // than exporting blank — the note is still about this money.
            memo: (string) ($split->memo ?: $transaction->memo),
            amount: $sign * (float) $split->amount,
        );
    }

    /** @return list<string> */
    private function compose(
        Transaction $transaction,
        LedgerExportOptions $options,
        ?float $balance,
        string $category,
        string $memo,
        float $amount,
    ): array {
        return array_merge(
            [
                $transaction->date->toDateString(),
                (string) $transaction->payee,
                $category,
                $memo,
            ],
            $options->debitCredit
                // Two columns, each a positive magnitude in its own direction —
                // the shape the ledger's own >=992px view uses and the one the
                // ledger importer reads back as directional columns.
                ? [
                    $amount < 0 ? Money::plain(abs($amount)) : '',
                    $amount > 0 ? Money::plain($amount) : '',
                ]
                : [Money::plain($amount)],
            [
                $transaction->status->label(),
                $transaction->isTransfer()
                    ? (string) ($transaction->transferPeer?->account?->name ?? '')
                    : '',
            ],
            $balance === null ? [] : [Money::plain($balance)],
        );
    }

    /**
     * The CSV writes the bare category name, not `Group:Name`, because that is
     * what CategoryMatcher resolves against when the file is imported back —
     * qualifying it here would break the round trip the export exists to serve.
     */
    private function categoryName(Transaction $transaction): string
    {
        if ($transaction->splits->isNotEmpty()) {
            // The stored category_id survives splitting untouched and stops
            // being the operative fact, so a collapsed split row must not
            // present it as this transaction's category.
            return '— Split —';
        }

        return (string) ($transaction->category?->name ?? '');
    }

    private function qifCategory(Transaction $transaction): ?string
    {
        if ($transaction->isTransfer() || $transaction->splits->isNotEmpty()) {
            return null;
        }

        return $transaction->category
            ? $this->qualified($transaction->category->group_name, $transaction->category->name)
            : null;
    }

    private function qualified(?string $group, string $name): string
    {
        return $group ? $group.':'.$name : $name;
    }
}
