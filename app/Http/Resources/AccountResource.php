<?php

namespace App\Http\Resources;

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
        ];
    }
}
