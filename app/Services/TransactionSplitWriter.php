<?php

namespace App\Services;

use App\Models\Transaction;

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

    /** Un-splitting: category_id was never touched, so it is simply operative again. */
    public function clear(Transaction $transaction): void
    {
        $transaction->splits()->delete();
    }
}
