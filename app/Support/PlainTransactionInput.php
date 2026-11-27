<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What a plain transaction — not a transfer, not a split — is made of when it
 * arrives from a person, validated once for both of the places one can: the
 * ledger's Add/Edit form and `POST /api/v1/accounts/{account}/transactions`.
 * Two copies of these rules would drift, and the drift would be a phone that
 * accepts what the web app refuses.
 *
 * The amount arrives always positive beside a direction, and leaves signed
 * (inflows positive, outflows negative), the storage convention.
 */
final class PlainTransactionInput
{
    /** @return array{date: string, payee: string, memo: ?string, amount: float, category_id: ?int} */
    public static function validated(Request $request): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));

        $validated = $request->validate([
            'date' => ['required', 'date'],
            'payee' => ['required', 'string', 'max:120'],
            'memo' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'direction' => ['required', Rule::in(['inflow', 'outflow'])],
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ],
        ]);

        $validated['amount'] = $validated['direction'] === 'outflow'
            ? -$validated['amount']
            : $validated['amount'];
        $validated['category_id'] ??= null;
        unset($validated['direction']);

        return $validated;
    }
}
