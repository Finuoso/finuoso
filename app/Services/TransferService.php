<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Category;
use App\Models\RefusedTransferPair;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A transfer is two ordinary transactions that point at each other: an outflow
 * in one account and an inflow in another. The amount is the one fact they
 * share. Each side keeps its own date, payee, memo and cleared mark, because a
 * bank dates and words its own side. The transfer rules are in
 * docs/transfer-rules.md.
 */
class TransferService
{
    /**
     * Both legs, written together. The payees are only a starting name.
     *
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
            ]);
            $out->forceFill(['user_id' => $from->user_id])->save();

            $in = $to->transactions()->make([
                'date' => $attrs['date'],
                'payee' => 'Transfer from '.$from->name,
                'memo' => $attrs['memo'] ?? null,
                'amount' => $amount,
            ]);
            $in->forceFill(['user_id' => $to->user_id])->save();

            $out->transfer_id = $in->id;
            $in->transfer_id = $out->id;
            self::placeCategory($out, $in, self::category($attrs['category_id'] ?? null));
            $out->save();
            $in->save();

            return $out;
        });
    }

    /**
     * Whether a bank or a file stated either side. Then the amount is locked,
     * and a delete takes only the side it was asked for.
     */
    public static function hasBankRecord(Transaction $leg): bool
    {
        return $leg->isBankRecord() || (bool) $leg->transferPeer?->isBankRecord();
    }

    /**
     * Update one side. The other follows in the amount always, and in the date
     * and memo only where this edit changed them and `change_peer` asks for it
     * (the default), so a side that already differs is not overwritten by an
     * edit about something else. With a bank record on either side the amount
     * is refused and the other side is never touched.
     *
     * `transfer_account_id`, when given, moves the other side to that account,
     * which a bank record refuses too: it belongs in the ledger its bank feeds.
     *
     * @param  array{date: string, amount: float|string, payee?: ?string, memo?: ?string, category_id?: ?int, transfer_account_id?: ?int, change_peer?: bool}  $attrs
     */
    public function update(Transaction $leg, array $attrs): void
    {
        DB::transaction(function () use ($leg, $attrs) {
            $peer = $leg->transferPeer;
            $outgoing = (float) $leg->amount < 0;
            $amount = abs((float) $attrs['amount']);
            $locked = self::hasBankRecord($leg);

            if ($locked && round($amount, 2) !== round(abs((float) $leg->amount), 2)) {
                throw ValidationException::withMessages([
                    'amount' => 'This amount came from a bank or a file. Unlink the transfer first to change it.',
                ]);
            }

            $leg->date = $attrs['date'];
            $leg->memo = $attrs['memo'] ?? null;
            if (filled($attrs['payee'] ?? null)) {
                $leg->payee = $attrs['payee'];
            }

            if (! $locked) {
                $leg->amount = $outgoing ? -$amount : $amount;
                $peer->amount = $outgoing ? $amount : -$amount;

                if ($attrs['change_peer'] ?? true) {
                    foreach (['date', 'memo'] as $field) {
                        if ($leg->isDirty($field)) {
                            $peer->{$field} = $leg->{$field};
                        }
                    }
                }
            }

            if (! empty($attrs['transfer_account_id']) && (int) $attrs['transfer_account_id'] !== (int) $peer->account_id) {
                $this->movePeer($leg, $peer, (int) $attrs['transfer_account_id'], $outgoing);
            }

            if (array_key_exists('category_id', $attrs)) {
                [$out, $in] = $outgoing ? [$leg, $peer] : [$peer, $leg];
                self::placeCategory($out, $in, self::category($attrs['category_id']));
            }

            $leg->save();
            $peer->save();
        });
    }

    /**
     * Remove a side. Two hand-entered sides are one act, so both go. Where a
     * bank or a file stated either one, only the side asked for goes and the
     * other becomes an ordinary row: it is a real record in its own ledger,
     * and a sync would not write it again.
     *
     * @return bool whether the other side went too
     */
    public function delete(Transaction $leg): bool
    {
        return DB::transaction(function () use ($leg) {
            $peer = $leg->transferPeer;
            $both = $peer !== null && ! self::hasBankRecord($leg);

            if ($both) {
                $peer->delete();
            } elseif ($peer !== null) {
                $peer->update(['transfer_id' => null]);
            }
            $leg->delete();

            return $both;
        });
    }

    /** Give the transfer a category, or none, from either side. */
    public function categorize(Transaction $leg, ?Category $category): void
    {
        DB::transaction(function () use ($leg, $category) {
            $peer = $leg->transferPeer;
            [$out, $in] = (float) $leg->amount < 0 ? [$leg, $peer] : [$peer, $leg];
            self::placeCategory($out, $in, $category);
            $out->save();
            $in->save();
        });
    }

    /**
     * A transfer has at most one category, on the side where the worksheet's
     * signs read it correctly, so nobody has to know there are sides. That is
     * the everyday account's when exactly one side is one, whatever the
     * category: money leaving it is spent or saved, and money coming back takes
     * away from the same line. With no such side, income is what arrived and
     * anything else is what left.
     *
     * Cash drawn from savings is the exception for spending. It was taken out
     * to be spent, not put back.
     */
    private static function placeCategory(Transaction $out, Transaction $in, ?Category $category): void
    {
        $from = $out->account->type;
        $to = $in->account->type;

        $onIncoming = match (true) {
            $category === null => false,
            $category->cash_flow === CashFlow::Expense && $to === AccountType::Cash => false,
            $from->isEveryday() !== $to->isEveryday() => $to->isEveryday(),
            default => $category->cash_flow === CashFlow::Income,
        };

        $out->category_id = $onIncoming ? null : $category?->id;
        $in->category_id = $onIncoming ? $category->id : null;
    }

    private static function category(int|string|null $id): ?Category
    {
        return $id === null ? null : Category::query()->findOrFail($id);
    }

    /**
     * Make two rows that already exist into a transfer, exactly as they read.
     * The paying side's category stays and the other's goes, or both go when
     * they are the same one (CardPaymentOffer says why). Checked again under a
     * lock, since the pair was worked out from an earlier read.
     *
     * @return bool false when the two can no longer be one transfer
     */
    public function link(Transaction $out, Transaction $in): bool
    {
        return DB::transaction(function () use ($out, $in) {
            $rows = Transaction::query()->whereIn('id', [$out->id, $in->id])->lockForUpdate()->get()->keyBy('id');
            $out = $rows->get($out->id);
            $in = $rows->get($in->id);

            if ($out === null || $in === null
                || $out->user_id !== $in->user_id || $out->account_id === $in->account_id
                || $out->transfer_id !== null || $in->transfer_id !== null
                || (float) $out->amount >= 0 || round((float) $out->amount + (float) $in->amount, 2) !== 0.0
                || $out->isSplit() || $in->isSplit()) {
                return false;
            }

            if ($out->category_id === $in->category_id) {
                $out->category_id = null;
            }
            $in->category_id = null;
            $out->transfer_id = $in->id;
            $in->transfer_id = $out->id;
            $out->save();
            $in->save();

            return true;
        });
    }

    /**
     * Take the link away and keep both rows, exactly as they read now. A
     * payment to a card is remembered as two, or the ledger's review would
     * offer the same pair back on the next page.
     */
    public function unlink(Transaction $leg): void
    {
        DB::transaction(function () use ($leg) {
            $peer = $leg->transferPeer;
            if ($peer !== null) {
                [$out, $in] = (float) $leg->amount < 0 ? [$leg, $peer] : [$peer, $leg];
                if ($in->account->type === AccountType::CreditCard) {
                    RefusedTransferPair::remember($out, $in);
                }
                $peer->update(['transfer_id' => null]);
            }
            $leg->update(['transfer_id' => null]);
        });
    }

    /** The name create() gave this side is redrawn for the new account; one somebody wrote is kept. */
    private function movePeer(Transaction $leg, Transaction $peer, int $accountId, bool $outgoing): void
    {
        if ($peer->isBankRecord()) {
            throw ValidationException::withMessages([
                'transfer_account_id' => 'The other side came from a bank or a file, so it stays in its account. Unlink the transfer first.',
            ]);
        }

        $prefix = $outgoing ? 'Transfer to ' : 'Transfer from ';
        $generated = $leg->payee === $prefix.$peer->account->name;

        $peer->account_id = $accountId;
        $peer->unsetRelation('account');

        if ($generated) {
            $leg->payee = $prefix.$peer->account()->firstOrFail()->name;
        }
    }
}
