<?php

namespace App\Http\Resources;

use App\Models\Account;
use App\Models\RemoteTransaction;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A bank row that is not in the ledger as its own transaction: held for its
 * owner, dismissed, or paired. Its id is the bank row's, never a transaction's,
 * and `account_id` is the ledger the bank account feeds. The provider's own ids
 * stay out, for TransactionResource's reason.
 *
 * @mixin RemoteTransaction
 */
class HeldTransactionResource extends JsonResource
{
    private ?Account $account = null;

    public function in(Account $account): static
    {
        $this->account = $account;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account?->id,
            'date' => $this->posted_on->toDateString(),
            'payee' => $this->payee,
            'memo' => $this->memo,
            'amount' => Money::plain($this->amount),
        ];
    }
}
