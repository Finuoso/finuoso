<?php

namespace App\Import;

use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Transaction;
use App\Support\RowQuota;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Writes rows an importer has already decided on into one account's ledger,
 * in one database transaction. Deciding is the caller's business — which rows,
 * which category — and so is what the rows came from: this only stamps the
 * provenance it is told (`source`, `status`, `external_id`) and the owner.
 */
final class LedgerWriter
{
    /**
     * @param  array<int|string, array{date: string, payee: string, memo: ?string, amount: float, category_id: ?int, external_id?: ?string}>  $rows
     * @param  (Closure(Transaction, int|string): void)|null  $afterEach  run inside the same database transaction for each written row, with the row's key
     * @return array<int|string, Transaction> keyed as $rows was
     */
    public function write(
        Account $account,
        array $rows,
        TransactionSource $source,
        TransactionStatus $status = TransactionStatus::Cleared,
        ?Closure $afterEach = null,
    ): array {
        // The row-quota rule, asked for the whole batch up front. Each row's own
        // creating hook would refuse at the ceiling too, and the transaction
        // below would roll that back — this only spares writing two thousand
        // rows in order to throw them away.
        app(RowQuota::class)->ensureRoom(Transaction::class, $account->user_id, count($rows));

        return DB::transaction(function () use ($account, $rows, $source, $status, $afterEach) {
            $written = [];
            foreach ($rows as $key => $row) {
                // forceFill for the owner: `user_id` is out of $fillable (see
                // BelongsToUser) and an imported row belongs to the account's
                // owner, which is what the writer is given rather than a session —
                // a queued sync has no session at all.
                $transaction = $account->transactions()->make([
                    'date' => $row['date'],
                    'payee' => $row['payee'],
                    'memo' => $row['memo'],
                    'amount' => $row['amount'],
                    'category_id' => $row['category_id'],
                    'status' => $status,
                    'source' => $source,
                    'external_id' => $row['external_id'] ?? null,
                    'imported_at' => now(),
                ]);
                $transaction->forceFill(['user_id' => $account->user_id])->save();

                if ($afterEach !== null) {
                    $afterEach($transaction, $key);
                }
                $written[$key] = $transaction;
            }

            return $written;
        });
    }
}
