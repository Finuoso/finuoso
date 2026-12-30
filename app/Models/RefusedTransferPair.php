<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "These two are not the same payment." Written by Never in the ledger's
 * review and by unlinking a payment to a card, read by
 * App\Services\CardPaymentPairing, and forgotten from Settings → Import Memory.
 * See the card-payment rule in docs/transfer-rules.md.
 */
class RefusedTransferPair extends Model
{
    use BelongsToUser;

    protected $fillable = ['out_transaction_id', 'in_transaction_id'];

    public function out(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'out_transaction_id');
    }

    public function in(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'in_transaction_id');
    }

    /** Owned by whoever owns the transactions, not by whoever is signed in. */
    public static function remember(Transaction $out, Transaction $in): void
    {
        $pair = self::query()->firstOrNew(['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id]);
        $pair->forceFill(['user_id' => $out->user_id])->save();
    }
}
