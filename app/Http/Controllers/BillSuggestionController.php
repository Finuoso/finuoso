<?php

namespace App\Http\Controllers;

use App\Bills\BillFinder;
use App\Bills\BillSuggestion;
use App\Bills\PaycheckRecorder;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\RefusedBillSuggestion;
use App\Models\Transaction;
use App\Support\CurrentUser;
use App\Support\UserClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Answers to what the ledger suggests on /bills. A bill is added through the
 * ordinary Add Bill dialog, filled in, so only the other answers come here:
 * keeping a paycheck, and turning a suggestion down.
 */
class BillSuggestionController extends Controller
{
    /** How long Not now lasts. */
    private const LATER_DAYS = 90;

    public function __construct(private readonly BillFinder $finder) {}

    /** A paycheck out of the latest deposit, as that deposit was filed. */
    public function paycheck(Request $request, PaycheckRecorder $recorder): RedirectResponse
    {
        $suggestion = $this->suggestion($request, BillDirection::In);
        if ($suggestion === null) {
            return $this->gone();
        }

        $deposit = Transaction::forUser()->with('splits')->findOrFail($suggestion->lastTransactionId);
        $lines = $deposit->splits->map(fn ($split) => ['category_id' => $split->category_id, 'amount' => (float) $split->amount])->all();
        // A paycheck's lines come to its deposit; one not split, or not all of
        // the way, is a single line until the reader breaks one down.
        if (round(array_sum(array_column($lines, 'amount')), 2) !== round((float) $deposit->amount, 2)) {
            $lines = [['category_id' => $deposit->category_id, 'amount' => (float) $deposit->amount]];
        }

        DB::transaction(function () use ($recorder, $deposit, $lines, $suggestion) {
            $paycheck = $recorder->create($deposit, $lines, $suggestion->frequency(), $suggestion->days[1] ?? null);
            $paycheck->forceFill([
                'name' => $suggestion->charge->name,
                'merchant_key' => $suggestion->merchantKey,
                'anchor_on' => $suggestion->anchorOn(),
            ])->save();
            $recorder->markReceived($paycheck, $deposit);
        });

        return redirect()->route('bills.index')->with('status', 'Paycheck added.');
    }

    public function refuse(Request $request): RedirectResponse
    {
        $suggestion = $this->suggestion($request);
        $never = $request->validate(['answer' => ['required', Rule::in(['later', 'never'])]])['answer'] === 'never';
        if ($suggestion === null) {
            return $this->gone();
        }

        RefusedBillSuggestion::updateOrCreate([
            'user_id' => CurrentUser::id(),
            'merchant_key' => $suggestion->merchantKey,
            'direction' => $suggestion->direction,
            'frequency' => $suggestion->frequency(),
        ], [
            'name' => $suggestion->charge->name,
            'until' => $never ? null : UserClock::today()->addDays(self::LATER_DAYS),
        ]);

        return redirect()->route('bills.index')->with('status', $never
            ? $suggestion->charge->name.' will not be suggested again. You can undo this in Settings, under Import Memory.'
            : $suggestion->charge->name.' is put off for now.');
    }

    public function destroy(RefusedBillSuggestion $refusal): RedirectResponse
    {
        abort_unless($refusal->user_id === CurrentUser::id(), 404);
        $refusal->delete();

        return redirect()->route('settings.import-mappings')
            ->with('status', 'Forgotten. "'.$refusal->name.'" can be suggested on the bills page again.');
    }

    private function suggestion(Request $request, ?BillDirection $direction = null): ?BillSuggestion
    {
        $data = $request->validate([
            'merchant' => ['required', 'string', 'max:191'],
            'direction' => [$direction === null ? 'required' : 'nullable', Rule::enum(BillDirection::class)],
            'frequency' => ['required', Rule::enum(BillFrequency::class)],
        ]);

        return $this->finder->find($data['merchant'], $direction ?? BillDirection::from($data['direction']), BillFrequency::from($data['frequency']));
    }

    /** Answered in another tab, or the ledger has moved on. */
    private function gone(): RedirectResponse
    {
        return redirect()->route('bills.index')->with('status', 'That suggestion is no longer there.');
    }
}
