<?php

namespace App\Http\Resources;

use App\BankSync\FeedFreshness;
use App\Models\Account;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * One ledger account as the client API states it. Every field is listed here
 * by name, never `parent::toArray()` — a model's columns are not a contract,
 * and a column added next year must not reach a phone by default. Money is
 * Money::plain() strings, the app's own plain form for JSON.
 *
 * @mixin Account
 */
class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => Str::snake($this->type->name),
            'type_label' => $this->type->label(),
            'institution' => $this->institution,
            'active' => (bool) $this->active,
            'balance' => Money::plain($this->currentBalance()),
            'cleared_balance' => Money::plain($this->clearedBalance()),
            'bank' => $this->bank(),
        ];
    }

    /**
     * How fresh the feed that writes here is, as the Accounts page's Status
     * column reads it. Null when none does, or while bank sync is off.
     *
     * @return array{status: string, status_label: string, as_of: ?string, stale: bool}|null
     */
    private function bank(): ?array
    {
        if (! config('finuoso.bank_sync.enabled') || $this->bankFeed === null) {
            return null;
        }

        $feed = FeedFreshness::of($this->bankFeed);

        return [
            'status' => $feed->status->value,
            'status_label' => $feed->status->label(),
            'as_of' => $feed->asOf?->toDateString(),
            'stale' => $feed->stale,
        ];
    }
}
