<?php

namespace App\Http\Controllers;

use App\BankSync\BankBalance;
use App\BankSync\OpeningBalance;
use App\Models\Account;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\NumericInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The ledger's "Doesn't match your bank?" dialog: what it compares, and the
 * write (the set-from-bank rule in docs/bank-sync-rules.md).
 */
class LedgerBalanceController extends Controller
{
    /**
     * Read as the dialog opens rather than drawn into the page, because ticking
     * a row cleared moves these figures without a reload, and ticking the rows
     * the bank already shows is what the dialog asks for.
     */
    public function show(Account $account): JsonResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        $at = BankBalance::for($account);

        return response()->json([
            'day' => $at->day->format('M j'),
            'cleared' => Money::plain($at->cleared),
            'later' => Money::plain($at->later),
            'uncleared' => $at->uncleared,
            'reported' => $at->reported === null ? null : Money::plain($at->reported),
            'held' => $at->held,
            'needs_sync' => $at->needsSync,
        ]);
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        $request->merge(NumericInput::sanitizeFields($request->all(), ['bank_balance']));
        $posted = $request->validate([
            'bank_balance' => ['required', 'numeric', 'min:-999999999', 'max:999999999'],
            'cleared' => ['required', 'numeric'],
        ]);
        // What is owed on a card or a loan is entered positive, as it is in Edit
        // Account, and stored negative.
        $balance = (float) $posted['bank_balance'] * ($account->type->isLiability() ? -1 : 1);

        DB::transaction(function () use ($account, $balance, $posted) {
            $ledger = Account::query()->lockForUpdate()->findOrFail($account->id);
            $at = BankBalance::for($ledger);
            $this->refuseUnseenChange($at, (float) $posted['cleared']);
            OpeningBalance::stateFromBank($ledger, $balance, $at->day);
        });

        return redirect()->route('ledger.index', $account)->with('status', 'Balance updated.');
    }

    /**
     * The dialog said what would change, worked out from the cleared balance it
     * opened with. A sync or another tab since then makes that sentence untrue.
     */
    private function refuseUnseenChange(BankBalance $at, float $seen): void
    {
        $message = match (true) {
            $at->needsSync => 'Your bank has not reported a balance lately. Sync it first.',
            Money::plain($at->cleared) !== Money::plain($seen) => 'This ledger has changed since you opened this. Close it and open it again.',
            default => null,
        };
        if ($message !== null) {
            throw ValidationException::withMessages(['bank_balance' => $message]);
        }
    }
}
