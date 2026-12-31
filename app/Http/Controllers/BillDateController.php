<?php

namespace App\Http\Controllers;

use App\Bills\BillMatcher;
use App\Enums\BillDateStatus;
use App\Models\Bill;
use App\Models\BillDate;
use App\Services\GuidanceEvaluator;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\UserClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * What became of one of a bill's due dates: paid, skipped, or due on another
 * day or for another amount this once. The date is named by its day on the
 * schedule, which is the only thing about it that never changes.
 */
class BillDateController extends Controller
{
    public function __construct(private readonly BillMatcher $matcher, private readonly GuidanceEvaluator $guidance) {}

    public function update(Request $request, Bill $bill, string $day): RedirectResponse
    {
        $row = $this->row($bill, $day);
        $scheduled = $row->due_on;

        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));
        $today = UserClock::today();

        $data = $request->validate([
            'status' => ['required', Rule::enum(BillDateStatus::class)],
            'amount' => ['exclude_if:status,skipped', 'required', 'numeric', 'min:0', 'max:999999999'],
            'paid_on' => [
                'exclude_unless:status,paid', 'required', 'date_format:Y-m-d',
                'after:1999-12-31', 'before_or_equal:'.$today->toDateString(),
            ],
            // A year either side is far more than any bill slips, and keeps a
            // mistyped year from hiding the date for good.
            'moved_to' => [
                'exclude_unless:status,changed', 'required', 'date_format:Y-m-d',
                'after:'.$scheduled->copy()->subYear()->toDateString(),
                'before:'.$scheduled->copy()->addYear()->toDateString(),
            ],
        ], [
            'paid_on.before_or_equal' => $bill->isPaycheck() ? 'The day it arrived is in the future.' : 'The day it was paid is in the future.',
        ], [
            'paid_on' => 'day it was paid',
            'moved_to' => 'new due date',
        ]);

        $status = BillDateStatus::from($data['status']);

        if ($status === BillDateStatus::Changed) {
            $moved = Carbon::parse($data['moved_to']);
            $row->moved_to = $moved->isSameDay($scheduled) ? null : $moved;
            $row->amount = round((float) $data['amount'], 2) === (float) $bill->amount ? null : $data['amount'];

            // Changed back to what the schedule already says, so there is
            // nothing to store about it.
            if ($row->moved_to === null && $row->amount === null) {
                $this->clear($row);

                return redirect()->route('bills.index')->with('status', 'Due date updated.');
            }
        } else {
            $row->amount = $data['amount'] ?? null;
        }

        $row->status = $status;
        $row->paid_on = $data['paid_on'] ?? null;
        $row->save();
        $matched = $this->matcher->markedByHand($bill, $row);
        // Marking it is the answer to a reminder: the guidance cache rule.
        $this->guidance->forget($request->user());

        return redirect()->route('bills.index')->with('status', match ($status) {
            BillDateStatus::Paid => ($bill->isPaycheck() ? 'Marked received.' : 'Marked paid.')
                .($matched === null ? '' : " Matched to {$matched->payee} on {$matched->date->format('M j')}."),
            BillDateStatus::Skipped => 'Skipped.',
            BillDateStatus::Changed => 'Due date updated.',
        });
    }

    /** Undo an answer. A date that had been moved goes back to waiting on its new day. */
    public function destroy(Bill $bill, string $day): RedirectResponse
    {
        $row = $this->row($bill, $day);
        abort_unless($row->exists, 404);

        // A match undone is kept as a date only the reader may answer, or the
        // next import would make it again.
        if ($row->transaction_id !== null) {
            $row->forceFill(['by_hand' => true, 'amount' => null]);
        }

        if ($row->moved_to !== null && $row->status->isAnswer()) {
            $row->forceFill(['status' => BillDateStatus::Changed, 'paid_on' => null, 'transaction_id' => null])->save();
        } else {
            $this->clear($row);
        }

        return redirect()->route('bills.index')->with('status', 'Undone.');
    }

    /** Back to what the schedule says, which needs a row only to remember an undone match. */
    private function clear(BillDate $row): void
    {
        if ($row->by_hand) {
            $row->forceFill(['status' => BillDateStatus::Changed, 'moved_to' => null, 'amount' => null, 'paid_on' => null, 'transaction_id' => null])->save();
        } elseif ($row->exists) {
            $row->delete();
        }
    }

    /** The stored row for this day, or a new one for a day the schedule holds. */
    private function row(Bill $bill, string $day): BillDate
    {
        abort_unless($bill->user_id === CurrentUser::id(), 404);
        [$year, $month, $dayOfMonth] = array_map(intval(...), explode('-', $day));
        abort_unless(checkdate($month, $dayOfMonth, $year), 404);

        $date = Carbon::parse($day);
        $row = $bill->dates->first(fn (BillDate $row) => $row->due_on->isSameDay($date));

        if ($row === null) {
            abort_unless($bill->schedule()->includes($date), 404);
            $row = $bill->dates()->make(['due_on' => $date]);
        }

        return $row;
    }
}
