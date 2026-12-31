<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Replaces a transaction's split rows with a final set in one pass — rows that
 * carry an id are updated, the rest are created, and any stored row missing
 * from the set is deleted. The split editor posts the whole set with the
 * transaction's own form, so there is no per-row endpoint: an over-allocation
 * reached mid-edit while rebalancing two rows is never seen by the server, and
 * the limit check runs once against what the reader actually saved.
 *
 * The transaction's amount is a bank fact and is never written here — splits
 * only allocate into it (see TransactionController::validatedSplits()).
 */
class TransactionSplitWriter
{
    /**
     * @param  array<int, array{id: int|null, category_id: int|null, amount: float}>  $rows
     */
    public function replace(Transaction $transaction, array $rows): void
    {
        $keep = array_filter(array_column($rows, 'id'));
        $transaction->splits()->whereNotIn('id', $keep)->delete();

        foreach (array_values($rows) as $sortOrder => $row) {
            $attributes = [
                'category_id' => $row['category_id'],
                'amount' => $row['amount'],
                'sort_order' => $sortOrder,
            ];

            if ($row['id']) {
                $transaction->splits()->whereKey($row['id'])->update($attributes);
            } else {
                $transaction->splits()->create($attributes);
            }
        }
    }

    /**
     * The mirror of the split editor's over-allocation check: that one refuses a
     * split that allocates past the amount, this one refuses an amount edited
     * down below what is already allocated. Without it an edit that leaves the
     * split alone could store a transaction whose allocated total exceeds its
     * own amount, which nothing on the ledger row surfaces. For the ledger form
     * posted with no split_mode, and the client API's edit. It refuses turning a
     * broken-down paycheck into a payment for the same reason: its deductions
     * are negative rows, which only a deposit can hold.
     */
    public function refuseAmountBelowSplits(Transaction $transaction, float $amount): void
    {
        if ($amount < 0 && $transaction->splits()->where('amount', '<', 0)->exists()) {
            throw ValidationException::withMessages([
                'amount' => 'This deposit is broken down into pay and deductions, so it has to stay a deposit. Remove the split first.',
            ]);
        }

        $allocated = $transaction->allocatedSplitTotal();

        if (round(abs($amount), 2) >= $allocated) {
            return;
        }

        $count = $transaction->splits()->count();

        throw ValidationException::withMessages([
            'amount' => 'This is less than the '.Number::currency($allocated).' already allocated across '
                .$count.' '.Str::plural('split', $count).'. Adjust the split first.',
        ]);
    }

    /** Un-splitting: category_id was never touched, so it is simply operative again. */
    public function clear(Transaction $transaction): void
    {
        $transaction->splits()->delete();
    }
}
