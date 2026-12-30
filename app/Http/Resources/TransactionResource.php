<?php

namespace App\Http\Resources;

use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * One ledger row as the client API states it — listed field by field, as
 * AccountResource explains. The fingerprint and the provider's external id are
 * left out: they are dedupe machinery, and nothing a client could do with them
 * is something it should.
 *
 * `editable_category` says whether the inline category write will take this
 * row, the same two refusals TransactionController::category() makes (a
 * transfer's inflow leg, a split), so the phone can grey the picker rather
 * than learn it from a 422. `editable` says the same for the whole row: a
 * transfer is changed and deleted on the web.
 *
 * @mixin Transaction
 */
class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $split = $this->relationLoaded('splits') ? $this->splits->isNotEmpty() : $this->isSplit();

        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'date' => $this->date->toDateString(),
            'payee' => $this->payee,
            'memo' => $this->memo,
            'amount' => Money::plain($this->amount),
            'status' => Str::snake($this->status->name),
            'status_label' => $this->status->label(),
            'source' => Str::snake($this->source->name),
            'category_id' => $split ? null : $this->category_id,
            'split' => $split,
            'transfer' => $this->transfer_id !== null,
            'editable' => $this->transfer_id === null,
            'editable_category' => ! $split && ! ($this->transfer_id !== null && (float) $this->amount >= 0),
        ];
    }
}
