<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * A transfer is two cross-linked transactions: an outflow in the source
 * account and an inflow in the destination. Both legs are written together;
 * editing or deleting either leg keeps the pair consistent. Payees are always
 * derived ("Transfer to/from {account}"), and an optional category lives on
 * the outflow leg only — that is what feeds the tracking worksheet's
 * "Transfers" section without double counting.
 */
class TransferService
{
    /**
     * @param  array{date: string, amount: float|string, memo?: ?string, category_id?: ?int}  $attrs
     */
    public function create(Account $from, Account $to, array $attrs): Transaction
    {
        $amount = abs((float) $attrs['amount']);

        return DB::transaction(function () use ($from, $to, $attrs, $amount) {
            // forceFill for the owner throughout this file: `user_id` is out of
            // every $fillable (see BelongsToUser), and a transfer's legs belong to
            // whoever owns the accounts rather than to whoever happens to be
            // signed in — which is also what lets this service be unit-tested with
            // no session at all.
            $out = $from->transactions()->make([
                'date' => $attrs['date'],
                'payee' => 'Transfer to '.$to->name,
                'memo' => $attrs['memo'] ?? null,
                'amount' => -$amount,
                'category_id' => $attrs['category_id'] ?? null,
            ]);
            $out->forceFill(['user_id' => $from->user_id])->save();

            $in = $to->transactions()->make([
                'date' => $attrs['date'],
                'payee' => 'Transfer from '.$from->name,
                'memo' => $attrs['memo'] ?? null,
                'amount' => $amount,
            ]);
            $in->forceFill(['user_id' => $to->user_id])->save();

            $out->update(['transfer_id' => $in->id]);
            $in->update(['transfer_id' => $out->id]);

            return $out;
        });
    }

    /**
     * Update either leg; date, amount, and memo sync to the peer. A category
     * always lands on the outflow leg. `transfer_account_id`, when given,
     * moves the peer leg to that account.
     *
     * @param  array{date: string, amount: float|string, memo?: ?string, category_id?: ?int, transfer_account_id?: ?int}  $attrs
     */
    public function update(Transaction $leg, array $attrs): void
    {
        $peer = $leg->transferPeer;
        $amount = abs((float) $attrs['amount']);
        $sign = (float) $leg->amount < 0 ? -1 : 1;

        DB::transaction(function () use ($leg, $peer, $attrs, $amount, $sign) {
            if (! empty($attrs['transfer_account_id']) && (int) $attrs['transfer_account_id'] !== $peer->account_id) {
                $peer->account_id = (int) $attrs['transfer_account_id'];
            }

            [$out, $in] = $sign < 0 ? [$leg, $peer] : [$peer, $leg];

            foreach ([$leg, $peer] as $transaction) {
                $transaction->date = $attrs['date'];
                $transaction->memo = $attrs['memo'] ?? null;
            }
            $out->amount = -$amount;
            $in->amount = $amount;
            $out->category_id = $attrs['category_id'] ?? null;
            $in->category_id = null;
            $out->payee = 'Transfer to '.$in->account()->firstOrFail()->name;
            $in->payee = 'Transfer from '.$out->account()->firstOrFail()->name;

            $leg->save();
            $peer->save();
        });
    }

    public function delete(Transaction $leg): void
    {
        DB::transaction(function () use ($leg) {
            $leg->transferPeer?->delete();
            $leg->delete();
        });
    }
}
